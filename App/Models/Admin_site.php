<?php

namespace App\Models;

class Admin_site extends Base
{
    

    public static function get_sites(array $post = []){
        self::connect();

        $conditions = ' AND s.is_removed = 0 ';
        if(!empty($post['search'])){
            $conditions .= " AND (s.url like '%".htmlspecialchars($post['search'])."%' ";
            $conditions .= " OR u.email like '%".htmlspecialchars($post['search'])."%' ) ";
        }
        $order = 'id';

        $stmt = static::$pdo->prepare("SELECT COUNT(*) as total FROM sites s 
        LEFT JOIN users u ON s.user_id = u.id
        WHERE 1=1 ".$conditions);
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

        $stmt = static::$pdo->prepare("SELECT s.*, u.email as user_email,
            to_char((s.date_add + interval '3 hours'),'DD-MM-YYYY HH24:MI') as date_add
            FROM sites s
            LEFT JOIN users u ON s.user_id = u.id
            WHERE 1=1 ".$conditions."
            ORDER BY ".$order." ".$limit);
        $stmt->execute([]);
        
        foreach($stmt->fetchAll() as $s){
            if ($s['last_checks']) {
                $last_checks = json_decode($s['last_checks'],true);
                foreach($last_checks as $lc_k => $lc_v){
                    $date = new \DateTimeImmutable($lc_v);
                    $newDate = $date->modify('+3 hours');
                    $last_checks[$lc_k] = $newDate->format('d-m-Y H:i:s');
                }
                $s['last_checks'] = $last_checks;
            }
            $result[] = $s;
        }
        return ['result' => $result, 'total_pages' => $pages];
    }

    public static function get_site(array $post){
        self::connect();
        $stmt = static::$pdo->prepare("SELECT *,
            to_char((date_add + interval '3 hours'),'DD-MM-YYYY HH24:MI') as date_add 
            FROM sites WHERE id = :id");
        $stmt->execute([
            'id' => $post['id'],
        ]);
        $result = $stmt->fetch();
        return $result;
    }

    public static function mark_removed(array $post){
        self::connect();
        $cond = '';
        $bind = [];
        if(!empty($post['all'])){
            $cond .= ' AND user_id = :user_id ';
            $bind['user_id'] = $post['id'];
        }
        if(!empty($post['id'])){
            $cond .= ' AND id = :id ';
            $bind['id'] = $post['id'];
        }
        $stmt = static::$pdo->prepare("UPDATE sites SET is_removed=1 WHERE 1=1 ".$cond);
        $stmt->execute($bind);
        return true;
    }
    
    public static function get_law_change(){
        self::connect();
        $stmt = static::$pdo->prepare("SELECT id,user_id FROM sites WHERE is_check_law_change = 1 AND is_removed = 0");
        $stmt->execute();
        $result = $stmt->fetchAll();
        return $result;
    }
}