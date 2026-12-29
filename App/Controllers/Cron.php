<?php

namespace App\Controllers;

use App\Models\Queue;
use App\Models\Worker;
use App\Models\Periodic;
use App\Models\Balance;
use App\Models\Email;
use App\Models\User;
use App\Models\Admin_site;

class Cron extends Base
{
    
    public static function work(){
        $jobs = Queue::get_jobs();
        $result = '';
        if(!empty($jobs)){
            $result = Worker::do_jobs($jobs);
        }
        if(!empty($result)) echo $result;
    }

    public static function periodic(){
        $sites_week_152 = Periodic::get_by_week('152');
        $sites_week_sec = Periodic::get_by_week('sec');
        $sites_month_152 = Periodic::get_by_month('152');
        $sites_month_sec = Periodic::get_by_month('sec');
        $arr['152'] = array_merge($sites_month_152,$sites_week_152);
        $arr['sec'] = array_merge($sites_month_sec,$sites_week_sec);
        if(!empty($arr)){
            foreach($arr as $check_type => $sites){
                self::do_check_and_queue($sites,$check_type);
            }
        }
    }

    public static function law_change(){
        $sites = Admin_site::get_law_change();
        self::do_check_and_queue($sites,'152');
    }

    public static function do_check_and_queue($sites,$check_type){
        $prices = Balance::get_prices();
        foreach($sites as $s){
            $b = Balance::calc_balance($s['user_id']);
            if($b['pack_'.$check_type] < 0){
                if($b['amount'] < $prices[$check_type]){
                    $auto = Balance::get_from_autopay();
                    if(!$auto){
                        $user = User::get_user($s['user_id']);
                        if($user['email']){
                            Email::send([
                                'email' => $user['email'],
                                'subject' => 'Нехватка средств для автоматической проверки сайта',
                                'text' => 'Для продолжения действия автоматической проверки сайта пополните баланс привязанной карты',
                            ]);
                        }
                        continue;
                    } 
                } else {
                    Balance::payment_from_balance([
                        'user_id' => $s['user_id'],
                        'amount' => $prices[$check_type],
                        'check_type' => $check_type,
                    ]);
                }
            }
            Queue::add_job([
                'site_id' => $s['id'],
                'check_type' => $check_type,
            ]);
            Balance::calc_balance($s['user_id']);
        }
    }
}