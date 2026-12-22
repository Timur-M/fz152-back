<?php

namespace App\Controllers;

use App\Models\Admin_site;
use App\Models\Admin_user;
use App\Models\Admin_order;
use App\Models\Admin_price;
use App\Models\Admin_results;
use App\Models\Admin_log;



class admin_api extends Base
{
    
    public static function main($version, $method){
        $user_id = self::check_jwt_get_user_id();
        if($user_id){
            echo json_encode(self::$method(['api_version'=>$version,'user_id'=>$user_id]));
        } else {
            echo json_encode(['status' => 'error','error_text' => 'bad_jwt']);
        }
    }

    public static function get_sites($main_data){
        $post = self::post();
        $result = Admin_site::get_sites($post);
        return ['status' => 'ok', 'result' => $result];
    }

    public static function get_users($main_data){
        $post = self::post();
        $users = Admin_user::get_users($post);
        return ['status' => 'ok', 'result' => $users];
    }

    public static function del_user($main_data){
        $post = self::post();
        $users = Admin_user::del_user($post);
        $post['all'] = true;
        Admin_site::mark_removed($post);
        return ['status' => 'ok'];
    }

    public static function get_orders($main_data){
        $post = self::post();
        $orders = Admin_order::get_orders($post);
        return ['status' => 'ok', 'result' => $orders];
    }

    public static function refund_order($main_data){
        $post = self::post();
        $refund = Admin_order::refund($post);
        return ['status' => 'ok', 'refund' => $refund];
    }

    public static function get_prices_and_discounts($main_data){
        $post = self::post();
        $all = Admin_price::get_all();
        return ['status' => 'ok', 'prices' => $all['prices'], 'discounts' => $all['discounts']];
    }

    public static function update_prices_and_discounts($main_data){
        $post = self::post();
        $all = Admin_price::update_all($post);
        return ['status' => 'ok'];
    }

    public static function del_discount($main_data){
        $post = self::post();
        $all = Admin_price::del_discount($post);
        return ['status' => 'ok'];
    }
    
    public static function get_results($main_data){
        $post = self::post();
        $all = Admin_results::get_results($post);
        return ['status' => 'ok', 'results' => $all];
    }

    public static function get_site($main_data){
        $post = self::post();
        $all = Admin_site::get_site($post);
        return ['status' => 'ok', 'site' => $all];
    }

    public static function del_site($main_data){
        $post = self::post();
        $all = Admin_site::mark_removed($post);
        return ['status' => 'ok'];
    }

    public static function get_log($main_data){
        $post = self::post();
        $all = Admin_log::get_log($post);
        return ['status' => 'ok', 'log' => $all];
    }
   
}