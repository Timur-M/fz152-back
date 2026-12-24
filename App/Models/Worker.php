<?php



namespace App\Models;
use App\Models\Full_check;
use App\Models\Result;
use App\Models\Balance;
use App\Models\Site;
use App\Models\Email;

use App\Models\SiteCheck\SiteCheck;


//require_once __DIR__ . '../../Ai/fz152-core/standalone.php';

class Worker extends Base
{
    public static function do_jobs($jobs){
        self::connect();
        $work_result = '';

        foreach($jobs as $j){
            $site_ids[] = $j['site_id'];
        }

        $stmt = static::$pdo->prepare("SELECT s.id,s.url,s.user_id,u.inn,u.email FROM sites s
        LEFT JOIN users u ON s.user_id = u.id
        WHERE s.id IN (".implode(',',$site_ids).")");
        $stmt->execute();
        $sites = $stmt->fetchAll();

        foreach($sites as $s){
            $site[$s['id']] = $s;
        }

        $prices = Balance::get_prices();
        //$giga_key = "MDFhMWU5ZDEtOWZiYS03OWMzLThhNzEtY2Y2YTZkNjBkOTFjOmI3NDcyMjYyLWM3OGUtNGJkZC1iOGU5LWIwYzkzNDIxNmYzOQ==";
        // $options = array( 'fz_ai_provider' => 'gigachat', 'fz_giga_key' => $giga_key );
        // file_put_contents(__DIR__.'../../../public/main.log',json_encode($options)."\r\n",FILE_APPEND);
        // $storage_dir = __DIR__ . '../../../public/storage';
        // fz152_init( array(
		// 	'options'     => $options,
		// 	'storage_dir' => $storage_dir ? $storage_dir : __DIR__ . '/var',
		// 	'logger'      => function ( $msg ) { file_put_contents(__DIR__.'../../../public/main.log',$msg."\r\n",FILE_APPEND);},
		// ) );

        foreach($jobs as $j){
            $s = $site[$j['site_id']];
            if($j['check_type'] == '152'){
                //$result = Full_check::fz_run_pd_full($s['url'],$s['inn']);
                $operator = array( 'name' => 'ООО «Ромашка»', 'inn' => $s['inn'] );
                $result = SiteCheck::aiCheck( $s['url'] );
                $amount = $prices['152'];
            }
            if($j['check_type'] == 'sec'){
                //$result = Full_check::fz_run_security_full($s['url']);
                $result = SiteCheck::securityCheck( $s['url'] );
                $amount = $prices['sec'];
            }
            if(!empty($result)){
                Result::update_result([
                    'id' => $j['result_id'],
                    'result' => json_decode($result,true),
                    'status' => 1,
                ]);
                // ok. delete job
                $stmt = static::$pdo->prepare("DELETE FROM check_queue WHERE id=:id");
                $stmt->execute(['id' => $j['id']]);
                $work_result .= 'site-'.$s['id'].', check: '.$j['check_type'].' - ok'.PHP_EOL;
                if(!empty($s['email'])){
                    Email::send([
                        'email' => $s['email'],
                        'subject' => 'Проверка сайта завершена',
                        'text' => 'Проверка сайта '.$s['url'].' по '.($j['check_type'] == '152' ? '152-ФЗ' : 'безопасности').' - завершена. Результат в личном кабинете.',
                    ]);
                }
            } else {
                // error
                $stmt = static::$pdo->prepare("UPDATE check_queue SET status = 2 WHERE id=:id");
                $stmt->execute(['id' => $j['id']]);
                $work_result .= 'site-'.$s['id'].', check: '.$j['check_type'].' - error'.PHP_EOL;
            }
            date_default_timezone_set('UTC');
            Site::update_site([
                'id' => $j['site_id'],
                'worker_last_check' => date('Y-m-d H:i:s'),
                'check_type' => $j['check_type'],
            ]);
        }
        
        return $work_result;
    }

    
    public static function clean_old_results(){
        $stmt = static::$pdo->prepare("WITH ranked AS (
            SELECT id,
                ROW_NUMBER() OVER (
                    PARTITION BY site_id
                    ORDER BY id DESC
                ) AS rn
            FROM check_results
            )
            SELECT id FROM ranked WHERE rn > 2;
        ");
        $stmt->execute();
        $ids_result = $stmt->fetchAll();

        if(!empty($ids_result)){
            foreach($ids_result as $i) $ids[] = $i['id'];
            $stmt = static::$pdo->prepare("DELETE FROM check_results WHERE id IN (".implode(',',$ids).")");
        }
    }
    
}