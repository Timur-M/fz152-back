<?php

namespace App\Models;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

class Email extends Base
{
    public static function send($post){
        $mail = new PHPMailer(true);
        $result = false;
        try {
            $mail->isSMTP();
            $mail->Host       = 'smtp.yandex.ru';
            $mail->SMTPAuth   = true;
            $mail->Username   = 'postadmin@152-фз.рус';
            $mail->Password   = 'ryqeyeuqzycaqxny';
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            $mail->Port       = 465;
            $mail->CharSet    = 'UTF-8';

            // Адрес в setFrom ОБЯЗАТЕЛЬНО должен совпадать с Username
            $mail->setFrom('postadmin@152-фз.рус', '152-фз.рус');
            $mail->addAddress($post['email']);

            $mail->isHTML(true);
            $mail->Subject = $post['subject'];
            $mail->Body    = $post['text'];

            $mail->send();
            $result = true;
        } catch (Exception $e) {
            $result = false; // $mail->ErrorInfo
        }

        return $result;
    }    

    
}