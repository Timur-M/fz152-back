<?php

namespace App\Models;

class Admin_order extends Base
{
    public static function get_orders(array $post = []){
        self::connect();
        $conditions = '';
        $order = [];

        if(!empty($post['from'])){
            $conditions .= " AND o.date_create >= '".$post['from']." 00:00:00' AT TIME ZONE 'UTC' ";
        }
        if(!empty($post['to'])){
            $conditions .= " AND o.date_create <= '".$post['to']." 23:59:59' AT TIME ZONE 'UTC' ";
        }
        if(!empty($post['sum_from'])){
            $conditions .= " AND o.amount >= ".(int)$post['sum_from']." ";
        }
        if(!empty($post['sum_to']) and (int)$post['sum_to'] > 0){
            $conditions .= " AND o.amount <= ".(int)$post['sum_to']." ";
        }
        if(!empty($post['date_order']) and $post['date_order'] != 'NONE'){
            $order[] = ' o.date_create '.$post['date_order'];
        }
        if(!empty($post['sum_order']) and $post['sum_order'] != 'NONE'){
            $order[] = ' o.amount '.$post['sum_order'];
        }
        if(!empty($order)){
            $order = implode(',',$order);
        } else {
            $order = 'id';
        }

        $stmt = static::$pdo->prepare("SELECT COUNT(*) as total FROM payment_orders o WHERE 1=1 ".$conditions);
        $stmt->execute([]);
        $count = $stmt->fetch();

        $total = $count['total'];

        $per_page = 5;

        $pages = ceil($total/$per_page);
        $page = 1;
        if(!empty($post['page'])){
            $page = $post['page'];
        }
        $start = $page*$per_page-$per_page;
        $limit = ' LIMIT '.$per_page.' OFFSET '.$start;

        $stmt = static::$pdo->prepare("SELECT o.*,u.email as user_email,
        to_char((o.date_create + interval '3 hours'),'DD-MM-YYYY HH24:MI') as date_create,
        to_char((o.date_update + interval '3 hours'),'DD-MM-YYYY HH24:MI') as date_update
         FROM payment_orders o 
         LEFT JOIN users u on o.user_id = u.id
         WHERE 1=1 ".$conditions."
         ORDER BY ".$order." ".$limit);
        $stmt->execute([]);
         
        //self::log($stmt,'main');

        foreach($stmt->fetchAll() as $o){
            if($o['qtys']) $o['qtys'] = json_decode($o['qtys'],true);
            $result[] = $o; 
        }

        return ['result' => $result, 'total_pages' => $pages];
    }    

}