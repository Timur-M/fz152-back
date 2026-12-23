<?php

namespace App\Controllers;

use App\Models\Jwt as model_jwt;
use App\Models\Email;

class Jwt extends Base
{
    public static function check(){
        $app_conf = self::conf();
        $post = self::post();
        $jwt_arr = model_jwt::decrypt($post['jwt']);
        if($jwt_arr and is_array($jwt_arr)){
            if($jwt_arr['exp'] >= (time() - 5*60)){
                echo json_encode(['status' => 'ok']);
            } else {
                echo json_encode(['status' => 'expired']);
            }
        } else {
            echo json_encode(['status' => 'not_found']);
        }
    }

    public static function refresh(){
        $app_conf = self::conf();
        $post = self::post();
        $jwt_arr = model_jwt::decrypt($post['jwt']);
        $refresh = model_jwt::refresh(['refresh' => $post['refresh'], 'user_id' => $jwt_arr['user_id']]);
        if($refresh){
            $jwt = model_jwt::encrypt(['user_id' => $jwt_arr['user_id'],'exp' => time()]);
            echo json_encode(['jwt' => $jwt]);
        } else {
            echo json_encode(['status' => 'not_found']);
        }
    }

    public static function login(){
        $app_conf = self::conf();
        $post = self::post();
        if(!empty($post['phone'])){
            $result = model_jwt::get_call_number($post);
            if($result and $result['status'] == 'ok'){
                echo json_encode(['status' => 'ok','phone' => $result['phone'], 'check_id' =>$result['check_id']]);
            } else {
                echo json_encode(['status' => 'error']);
            }
        } else {
            $user = model_jwt::get_user($post);
            if($user){
                if(password_verify($post['password'], $user['password'])){
                    self::activate_user(['user_id' => $user['id'],'refresh' => $post['refresh']]);
                } else {
                    echo json_encode(['status' => 'wrong']);
                }
            } else {
                echo json_encode(['status' => 'not_found']);
            }
        }
    }

    public static function activate_user($data){
        $jwt = model_jwt::encrypt(['user_id' => $data['user_id'],'exp' => time()]);
        $refresh = model_jwt::get(['user_id' => $data['user_id']]);
        if(!$refresh){
            if($refresh != $data['refresh']){
                model_jwt::del(['user_id' => $data['user_id']]);
            }
            $refresh = model_jwt::set(['user_id' => $data['user_id']]);
        }
        echo json_encode([
            'status' => 'ok',
            'jwt' => $jwt,
            'refresh' => $refresh,
            ]);
    }

    public static function register(){
        $app_conf = self::conf();
        $post = self::post();
        $post['reg_code'] = uniqid();
        model_jwt::reg_user($post);
        Email::send([
            'email' => $post['email'],
            'subject' => 'Регистрация в сервисе 152-ФЗ',
            'text' => 'Для продолжения регистрации пройдите по ссылке: <a href="https://client.test152.ru/approve/'.$post['reg_code'].'">Перейти</a>',
        ]);
        self::log($post['reg_code'],'main');
        echo json_encode([
            'status' => 'ok',
        ]);
    }

    public static function recover(){
        $app_conf = self::conf();
        $post = self::post();
        $post['reg_code'] = uniqid();
        $user = model_jwt::rcv_user($post);
        //self::log($post['reg_code'],'main');
        Email::send([
            'email' => $post['email'],
            'subject' => 'Восстановление пароля в сервисе 152-ФЗ',
            'text' => 'Для продолжения восстановления пройдите по ссылке: <a href="https://client.test152.ru/approve/'.$post['reg_code'].'">Перейти</a>',
        ]);
        if($user){
            echo json_encode([
                'status' => 'ok',
            ]);
        } else {
            echo json_encode([
                'status' => 'error',
            ]);
        }
    }

    public static function approve(){
        $app_conf = self::conf();
        $post = self::post();
        if(!empty($post['reg_code'])){
            $user = model_jwt::get_user(['reg_code' => $post['reg_code']]);
            if($user){
                if(!empty($user['rec_password'])){
                    model_jwt::rcv_fin_user(['id'=>$user['id']]);
                } else {
                    model_jwt::clr_user(['id'=>$user['id']]);
                }
                $jwt = model_jwt::encrypt(['user_id' => $user['id'],'exp' => time()]);
                $refresh = model_jwt::set(['user_id' => $user['id']]);
                $result = [
                    'status' => 'ok',
                    'jwt' => $jwt,
                    'refresh' => $refresh,
                ];    
            } else {
                $result = ['status' => 'error'];
            }
        } else {
            $result = ['status' => 'error'];
        }
        echo json_encode($result);
    }

    public static function phone_webhook(){
        $app_conf = self::conf();
        $post = self::post();
        self::log($post,'main');
        if(!empty($post['data']) and !empty($post['hash'])){
            $api_id = "A80A01CC-A0F6-F965-3E17-64C21C1D9EF4";
            $hash = "";
            foreach ($post["data"] as $entry) {
                $hash .= $entry;
            }
            if ($post["hash"] == hash("sha256",$api_id.$hash)) {
                // переданные данные верны
            
                foreach ($post["data"] as $entry) {
                    $lines = explode("\n",$entry);
                    if ($lines[0] == 'callcheck_status') {
                        $check_status = $lines[2];
                        if ($check_status == "401") {
                            $check_id = $lines[1];
                            // Авторизация пройдена успешно. Мы получили звонок с номера, который вы нам передавали.
                            // Идентификатор авторизации $check_id (вы должны были сохранить его в вашей базе)
                            model_jwt::phone_fin_user(['reg_code' => $check_id]);
                            
                        } 
                    }
                }
            }
        }
        
        echo "100";
    }

    public static function get_checkphone_status(){
        $post = self::post();
        $user_id = model_jwt::check_phone_user(['reg_code' => $post['check_id']]);
        if($user_id){
            self::activate_user(['user_id' => $user_id,'refresh' => $post['refresh']]);
        } else {
            echo json_encode(['status' => 'no']);
        }
    }
    
}