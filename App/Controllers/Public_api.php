<?php

namespace App\Controllers;

use App\Models\SiteCheck\SiteCheck;
use App\Models\Validator;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

class Public_api extends Base
{
    
    public static function express(){
        $post = self::post();
        $url_json = Validator::extractValidDomain($post['url']);
        if ($url_json) {
            $result = SiteCheck::expressCheck($url_json['utf8']);
            echo json_encode($result,JSON_UNESCAPED_UNICODE);
        } else {
            echo json_encode(['status' => 'error']);
        }
    }

    public static function validator(){
        $post = self::post();
        $result = Validator::extractValidDomain($post['url']);
        echo json_encode($result,JSON_UNESCAPED_UNICODE);
    }
   
    public static function mailcheck(){
        $mail = new PHPMailer(true);

        try {
            $mail->isSMTP();
            $mail->Host       = 'smtp.yandex.ru';
            $mail->SMTPAuth   = true;
            $mail->Username   = 'postadmin@152-фз.рус';
            $mail->Password   = 'вryqeyeuqzycaqxny';
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            $mail->Port       = 465;
            $mail->CharSet    = 'UTF-8';

            // Адрес в setFrom ОБЯЗАТЕЛЬНО должен совпадать с Username
            $mail->setFrom('postadmin@152-фз.рус', 'test152.ru');
            $mail->addAddress('wqs-info@mail.ru');

            $mail->isHTML(true);
            $mail->Subject = 'Заявка с сайта 152';
            $mail->Body    = '<p>Новое сообщение с сайта.</p>';

            $mail->send();
            echo 'Письмо отправлено';
        } catch (Exception $e) {
            echo "Ошибка отправки: {$mail->ErrorInfo}";
        }
    }
}