<?php

namespace App\Models;

class Jwt extends Base
{
    public static function get(array $post): string{
        self::connect();
        $stmt = static::$pdo->prepare("SELECT refresh FROM jwt WHERE user_id=:user_id");
        $stmt->execute(['user_id' => $post['user_id']]);
        $result = $stmt->fetch();
        return $result ? $result['refresh'] : $result;
    }  

    public static function set(array $post): string{
        self::connect();
        $refresh = uniqid();
        $stmt = static::$pdo->prepare("INSERT INTO jwt (refresh,user_id,dt) 
            VALUES (:refresh,:user_id,NOW() AT TIME ZONE 'Europe/Moscow')");
        $stmt->execute(['refresh' => $refresh,'user_id' => $post['user_id']]);
        return $refresh;
    } 

    public static function del(array $post): void{
        self::connect();
        $stmt = static::$pdo->prepare("DELETE FROM jwt WHERE user_id = :user_id");
        $stmt->execute(['user_id' => $post['user_id']]);
    }  

    public static function refresh(array $post){
        self::connect();
        $stmt = static::$pdo->prepare("SELECT id FROM jwt WHERE refresh=:refresh AND user_id=:user_id");
        $stmt->execute(['refresh' => $post['refresh'],'user_id' => $post['user_id']]);
        $result = $stmt->fetch();
        return $result;
    }

    public static function encrypt(array $data): string {
        $app_conf = self::conf();
        $key = $app_conf['jwt_key'];
        $cipher = "aes-256-cbc";
        $ivlen = openssl_cipher_iv_length($cipher);
        $iv = openssl_random_pseudo_bytes($ivlen);
        $ciphertext = openssl_encrypt(json_encode($data), $cipher, $key, 0, $iv);
        return base64_encode($iv . $ciphertext);
    }

    public static function decrypt(string $encryptedData): array {
        $app_conf = self::conf();
        $key = $app_conf['jwt_key'];
        $cipher = "aes-256-cbc";
        $ivlen = openssl_cipher_iv_length($cipher);
        $decoded = base64_decode($encryptedData);
        $iv = substr($decoded, 0, $ivlen);
        $ciphertext = substr($decoded, $ivlen);
        return json_decode(openssl_decrypt($ciphertext, $cipher, $key, 0, $iv),true);
    }

    public static function get_user(array $post) {
        self::connect();
        $cond = ' AND is_removed = 0 ';
        $bind = [];

        if(isset($post['email'])){
            $cond .= ' AND email = :email ';
            $bind['email'] = $post['email'];
        }

        if(isset($post['reg_code'])){
            $cond .= ' AND reg_code = :reg_code ';
            $bind['reg_code'] = $post['reg_code'];
        }

        if(isset($post['admin'])){
            $cond .= ' AND is_admin = 1 ';
        }

        if($cond != ''){
            $stmt = static::$pdo->prepare("SELECT * FROM users WHERE 1=1 ".$cond);
            $stmt->execute($bind);
            $result = $stmt->fetch();
        } else {
            $result = false;
        }
        
        return $result;
    }

    public static function reg_user(array $post) {
        self::connect();
        $stmt = static::$pdo->prepare("INSERT INTO users (email,password,reg_code,date_add,phone,is_phone_check) 
            VALUES (:email,:password,:reg_code,NOW() AT TIME ZONE 'UTC',:phone,:is_phone_check)");
        $stmt->execute([
            'email' => !empty($post['email']) ? $post['email'] : NULL,
            'password' => !empty($post['password']) ? password_hash($post['password'], PASSWORD_DEFAULT) : NULL,
            'reg_code' => !empty($post['reg_code']) ? $post['reg_code'] : NULL,
            'phone' => !empty($post['phone']) ? $post['phone'] : NULL,
            'is_phone_check' => !empty($post['is_phone_check']) ? $post['is_phone_check'] : 0,
        ]);
        return true;
    }

    public static function rcv_user(array $post) {
        self::connect();
        $stmt = static::$pdo->prepare("UPDATE users SET reg_code = :reg_code, rec_password = :rec_password 
        WHERE email = :email AND is_removed = 0 RETURNING id");
        $stmt->execute([
            'email' => $post['email'],
            'rec_password' => password_hash($post['password'], PASSWORD_DEFAULT),
            'reg_code' => $post['reg_code'],
        ]);
        $result = $stmt->fetch();
        return $result ? $result['id'] : false;
    }

    public static function rcv_fin_user(array $post) {
        self::connect();
        $stmt = static::$pdo->prepare("UPDATE users SET reg_code = NULL, password = rec_password, rec_password = NULL WHERE id = :id");
        $stmt->execute([
            'id' => $post['id'],
        ]);
        return true;
    }

    public static function phone_fin_user(array $post) {
        self::connect();
        $stmt = static::$pdo->prepare("UPDATE users SET is_phone_check = 2 WHERE reg_code = :reg_code RETURNING id");
        $stmt->execute([
            'reg_code' => $post['reg_code'],
        ]);
        $result = $stmt->fetch();
        return $result ? $result['id'] : false;
    }

    public static function clr_user(array $post) {
        self::connect();
        $stmt = static::$pdo->prepare("UPDATE users SET reg_code = NULL, rec_password = NULL WHERE id = :id");
        $stmt->execute([
            'id' => $post['id'],
        ]);
        return true;
    }

    public static function get_call_number($post){
        $phone = $post['phone'];
        $ch = curl_init("https://sms.ru/callcheck/add");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_POSTFIELDS, array(
            "api_id" => "A80A01CC-A0F6-F965-3E17-64C21C1D9EF4",
            "phone" => $phone, // Номер телефона, который надо проверить (с которого мы будем ожидать звонок)
            "json" => 1 // Для получения более развернутого ответа от сервера
        ));
        $body = curl_exec($ch);
        $json = json_decode($body);
        if ($json) { // Получен ответ от сервера
            //print_r($json); // Для дебага
            if ($json->status == "OK") { // Запрос выполнился
                //echo "Идентификатор проверки: $json->check_id";
                //echo "Номер, на который пользователю надо позвонить: $json->call_phone"; 
                
                $data = [
                    'phone' => $phone,
                    'reg_code' => $json->check_id,
                    'is_phone_check' => 1,
                ];

                $res = self::upd_phone_user($data);
                if(!$res) {
                    self::reg_user($data);
                } else {
                    if((int)$res['is_removed'] == 1){
                        return ['status' => 'removed'];
                    }
                }

                return ['status' => 'ok', 'phone' => $json->call_phone, 'check_id' => $json->check_id] ;
                // echo "Номер, на который пользователю надо позвонить (в красивом виде): $json->call_phone_pretty"; 
                // if (!empty($json->call_phone2)) { // Запасной номер: покажите его рядом с основным
                //     echo "Если не получается дозвониться, запасной номер: $json->call_phone2_pretty";
                // }

            } else { // Запрос не выполнился (возможно ошибка авторизации, параметрах, итд...)
                // Код ошибки: $json->status_code Текст ошибки: $json->status_text
                return ['status' => 'error'];
            }
        } else { // Запрос не выполнился Не удалось установить связь с сервером
            return ['status' => 'error'];
        }
    }

    public static function upd_phone_user($post) {
        self::connect();
        $stmt = static::$pdo->prepare("UPDATE users SET is_phone_check = 1, reg_code = :reg_code WHERE phone = :phone RETURNING id,is_removed");
        $stmt->execute([
            'reg_code' => $post['reg_code'],
            'phone' => $post['phone'],
        ]);
        $result = $stmt->fetch();
        return $result ? $result : false;
    }

    public static function check_phone_user(array $post) {
        self::connect();
        $stmt = static::$pdo->prepare("UPDATE users SET reg_code = NULL, is_phone_check = 0 WHERE is_phone_check = 2 AND reg_code = :reg_code RETURNING id");
        $stmt->execute([
            'reg_code' => $post['reg_code'],
        ]);
        $result = $stmt->fetch();
        return $result ? $result['id'] : false;
    }
}