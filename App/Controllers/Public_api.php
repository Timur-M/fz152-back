<?php

namespace App\Controllers;

use App\Models\SiteCheck\SiteCheck;
use App\Models\Validator;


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
   
}