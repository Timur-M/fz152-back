<?php

namespace App\Models;

class Admin_results extends Base
{
    

    public static function get_results($post){
        self::connect();
        $stmt = static::$pdo->prepare("SELECT *,
        to_char((date_time + interval '3 hours'),'DD-MM-YYYY HH24:MI') as date_time
         FROM check_results WHERE site_id = :id");
        $stmt->execute([
            'id' => $post['id'],
        ]);
        $result = $stmt->fetchAll();
        return $result;
    }

    
}