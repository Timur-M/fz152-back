<?php

namespace App\Controllers;

use App\Models\Site;
use App\Models\Express;
use App\Models\User;
use App\Models\Balance;
use App\Models\Queue;
use App\Models\Result;
use App\Models\Admin_log;


class Api extends Base
{
    
    public static function main($version, $method){
        $user_id = self::check_jwt_get_user_id();
        if($user_id){
            echo json_encode(self::$method(['api_version'=>$version,'user_id'=>$user_id]));
        } else {
            echo json_encode(['status' => 'error','error_text' => 'bad_jwt']);
        }
    }

    public static function add_site($main_data){
        $post = self::post();
        $site_id = Site::add_site([
            'url' => $post['url'],
            'user_id' => $main_data['user_id'],
        ]);
        Admin_log::insert_log([
            'place'=>'sites',
            'user_id'=>$main_data['user_id'],
            'site_id'=>$site_id['id'],
            'content'=>'Добавлен сайт '.$post['url'],
        ]);
        return ['status' => 'ok', 'site_id' => $site_id];
    }

    public static function get_sites($main_data){
        $post = self::post();
        $sites = Site::get_sites([
            'user_id' => $main_data['user_id'],
        ]);
        return ['status' => 'ok', 'sites' => $sites];
    }

    public static function get_site($main_data){
        $post = self::post();
        $site = Site::get_site(['id' => $post['id']]);
        return ['status' => 'ok', 'site' => $site];
    }

    public static function delete_site($main_data){
        $post = self::post();
        $site = Site::delete_site(['id' => $post['id']]);
        Admin_log::insert_log([
            'place'=>'sites',
            'user_id'=>$main_data['user_id'],
            'site_id'=>$post['id'],
            'content'=>'Удален сайт '.$site['url'],
        ]);
        return ['status' => 'ok'];
    }

    public static function update_site($main_data){
        $post = self::post();
        $site = Site::update_site($post['site']);
        Admin_log::insert_log([
            'place'=>'sites',
            'user_id'=>$main_data['user_id'],
            'site_id'=>$post['site']['id'],
            'content'=>'Обновлен сайт '.$post['site']['url'].': '.json_encode($post['site'],JSON_UNESCAPED_UNICODE),
        ]);
        return ['status' => 'ok'];
    }

    public static function check_express(){
        $post = self::post();
        $result = Express::sg_run_pd152($post['url']);
        file_put_contents($_SERVER['DOCUMENT_ROOT'].'/test.log', json_encode($result,JSON_UNESCAPED_UNICODE));
        return ['status' => 'ok'];
    }

    public static function get_user($main_data){
        $user = User::get_user($main_data['user_id']);
        return ['status' => 'ok','user' => $user];
    }

    public static function add_order($main_data){
        $post = self::post();
        $post['user_id'] = $main_data['user_id'];
        $payment = Balance::add_order($post);
        Admin_log::insert_log([
            'place'=>'orders',
            'user_id'=>$main_data['user_id'],
            'site_id'=>!empty($post['site_id']) ? $post['site_id'] : NULL,
            'order_id'=>$payment['id'],
            'content'=>'Создан заказ: '.json_encode($post,JSON_UNESCAPED_UNICODE),
        ]);
        return ['status' => 'ok','PaymentURL' => $payment['url']];
    }

    public static function get_prices($main_data){
        $prices = Balance::get_prices();
        return ['status' => 'ok','prices' => $prices];
    }

    public static function get_discounts($main_data){
        $discounts = Balance::get_discounts();
        return ['status' => 'ok','discounts' => $discounts];
    }



    public static function check_availability($main_data){
        $post = self::post();
        $post['user_id'] = $main_data['user_id'];
        $prices = Balance::get_prices();
        $balance = Balance::calc_balance($main_data['user_id']);
        $check_qty = false;
        $check_amount = false;
        if(!empty($balance['pack_'.$post['check_type']]) and $balance['pack_'.$post['check_type']] > 0){
            $check_qty = true;
        }
        if(!empty($balance['amount']) and $balance['amount'] >= $prices[$post['check_type']]){
            $check_amount = true;
        }
        return ['status' => 'ok', 'check_qty' => $check_qty, 'check_amount' => $check_amount];
    }

    public static function check_set($main_data){
        $post = self::post();
        $post['user_id'] = $main_data['user_id'];
        $return_data = ['status' => 'ok'];
        if($post['action'] == 'qty'){
            self::add_to_check_queue($main_data);
        }
        if($post['action'] == 'amount'){
            $prices = Balance::get_prices();
            $post['amount'] = $prices[$post['check_type']];
            Balance::payment_from_balance($post);
            self::add_to_check_queue($main_data);
        }
        if($post['action'] == 'pay'){
            $prices = Balance::get_prices();
            //$post['amount'] = $prices[$post['check_type']];
            $post['pack_'.$post['check_type']] = 1;
            $post['is_once'] = 1;
            $payment_url = Balance::add_order($post);
            $return_data['PaymentURL'] = $payment_url;
        }
        Balance::calc_balance($main_data['user_id']);
        return $return_data;
    }

    public static function add_to_check_queue($main_data){
        $post = self::post();
        $post['user_id'] = $main_data['user_id'];
        $prices = Balance::get_prices();
        $post['amount'] = $prices[$post['check_type']];
        $post['result'] = '{}';
        $result = Result::add_result($post);
        $post['result_id'] = $result['id'];
        $queue = Queue::add_job($post);
        return ['status' => 'ok'];
    }

    public static function get_result(){
        $post = self::post();
        $result = Result::get_result($post);
        echo json_encode(['status' => 'ok','result' => $result]);
    }

    public static function get_results($main_data){
        $post = self::post();
        $result = Result::get_results($post);
        return ['status' => 'ok','results' => $result];
    }

    public static function update_user($main_data){
        $post = self::post();
        $post = $post['user'];
        $post['user_id'] = $main_data['user_id'];
        $result = User::update_user($post);
        return ['status' => 'ok'];
    }

    public static function get_orders($main_data){
        $post = self::post();
        $post['user_id'] = $main_data['user_id'];
        $result = Balance::get_orders($post);
        return ['status' => 'ok','orders' => $result['orders'],'total_pages' => $result['total_pages']];
    }

    public static function calc_balance($main_data){
        $post = self::post();
        $post['user_id'] = $main_data['user_id'];
        $orders = Balance::calc_balance($main_data['user_id']);
        return ['status' => 'ok'];
    }

    public static function tbank_webhook(){
        $post = self::post();
        $result = Balance::tbank_webhook($post);
        Admin_log::insert_log([
            'type'=>'webhook',
            'place'=>'orders',
            'user_id'=>$result['user_id'],
            'site_id'=>$result['site_id'],
            'order_id'=>$result['id'],
            'content'=>'Ответ банка: '.json_encode($post,JSON_UNESCAPED_UNICODE),
        ]);
        echo 'OK';
    }

    public static function get_result_txt($main_data){
        $post = self::post();
        $post['user_id'] = $main_data['user_id'];
        $url = Result::get_txt($post);
        return ['status' => 'ok', 'url' => $url];
    }
}