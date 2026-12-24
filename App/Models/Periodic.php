<?php

namespace App\Models;

class Periodic extends Base
{
    public static function get_by_month($check_type){
        self::connect();
        $current = " now() at time zone 'Europe/Moscow' ";
        $stmt = static::$pdo->prepare("SELECT s.id,s.user_id FROM sites s
            WHERE EXISTS (
                SELECT 1 FROM jsonb_each(s.check_sets) AS item(key, cfg)
                WHERE (cfg->>'hour')::int = EXTRACT(HOUR FROM ".$current.")::int
                    and key = '".$check_type."'
                    AND (cfg->>'minutes')::int = EXTRACT(MINUTE FROM ".$current.")::int
                    AND (cfg->>'period' = 'month' AND (cfg->'days') @> to_jsonb(EXTRACT(DAY FROM ".$current.")::int))
            ) AND is_removed = 0;
        ");
        $stmt->execute();
        $result = $stmt->fetchAll();
        return $result;
    }    

    public static function get_by_week($check_type){
        self::connect();
        $current = " now() at time zone 'Europe/Moscow' ";
        $stmt = static::$pdo->prepare("SELECT s.id,s.user_id FROM sites s
            WHERE EXISTS (
                SELECT 1 FROM jsonb_each(s.check_sets) AS item(key, cfg)
                WHERE (cfg->>'hour')::int = EXTRACT(HOUR FROM ".$current.")::int
                    and key = '".$check_type."'
                    AND (cfg->>'minutes')::int = EXTRACT(MINUTE FROM ".$current.")::int
                    AND (cfg->>'period' = 'week' AND (cfg->'days') @> to_jsonb(EXTRACT(ISODOW FROM ".$current.")::int))
            
            ) and is_removed=0;
        ");
        $stmt->execute();
        $result = $stmt->fetchAll();
        return $result;
    } 
    
}