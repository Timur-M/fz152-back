<?php 
error_reporting(E_ALL);
ini_set('display_errors', '1');

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/app_autoload.php';

$router = new \Bramus\Router\Router();

//$router->post('/api/get_users', '\App\Controllers\User@get_users');
$router->post('/jwt_check', '\App\Controllers\Jwt@check');
$router->post('/jwt_refresh', '\App\Controllers\Jwt@refresh');
$router->post('/login', '\App\Controllers\Jwt@login');
$router->post('/register', '\App\Controllers\Jwt@register');
$router->post('/approve', '\App\Controllers\Jwt@approve');
$router->post('/recover', '\App\Controllers\Jwt@recover');

$router->post('/tbank_webhook', '\App\Controllers\Api@tbank_webhook');
$router->post('/get_result', '\App\Controllers\Api@get_result');
$router->post('/api/{version}/{method}', '\App\Controllers\Api@main');
$router->post('/admin_api/{version}/{method}', '\App\Controllers\Admin_api@main');
$router->post('/phone_webhook', '\App\Controllers\Jwt@phone_webhook');
$router->post('/get_checkphone_status', '\App\Controllers\Jwt@get_checkphone_status');


$router->post('/express', '\App\Controllers\Public_api@express');
$router->post('/validator', '\App\Controllers\Public_api@validator');
$router->post('/mailcheck', '\App\Controllers\Public_api@mailcheck');


$router->run();