<?php

namespace App\Models;

class Admin_log extends Base
{
    

    public static function get_log($post){
        self::connect();
        $condition = '';

        $stmt = static::$pdo->prepare("SELECT COUNT(*) as total FROM log WHERE 1=1 ".$condition);
        $stmt->execute([]);
        $count = $stmt->fetch();

        $total = $count['total'];
        $per_page = 10;
        $pages = ceil($total/$per_page);
        $page = 1;
        if(!empty($post['page'])){
            $page = $post['page'];
        }
        $start = $page*$per_page-$per_page;
        $limit = ' LIMIT '.$per_page.' OFFSET '.$start;
        $order = '';

        $stmt = static::$pdo->prepare("SELECT *,
        to_char((date_time + interval '3 hours'),'DD-MM-YYYY HH24:MI') as date_time
         FROM log WHERE 1=1 ".$condition.$order.$limit);
        $stmt->execute([
            'id' => $post['id'],
        ]);
        $result = $stmt->fetchAll();
        return ['log'=>$result,'total_pages'=>$pages];
    }

    public static function insert_log($post){
        self::connect();
        $stmt = static::$pdo->prepare("INSERT INTO log (date_time,type,place,content,user_id,site_id,order_id) 
        VALUES (NOW() AT TIME ZONE 'UTC',:type,:place,:content,:user_id,:site_id,:order_id)");
        $stmt->execute([
            'type' => !empty($post['type']) ? $post['type'] : 'normal',
            'place' => !empty($post['place']) ? $post['place'] : 'all',
            'content' => !empty($post['content']) ? $post['content'] : '-',
            'user_id' => !empty($post['user_id']) ? $post['user_id'] : NULL,
            'site_id' => !empty($post['site_id']) ? $post['site_id'] : NULL,
            'order_id' => !empty($post['order_id']) ? $post['order_id'] : NULL,
        ]);
        return true;
    }
}