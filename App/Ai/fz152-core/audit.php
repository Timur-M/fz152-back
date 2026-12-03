<?php
/**
 * Бесплатная экспресс-проверка безопасности сайта (5 параметров).
 * REST: POST /wp-json/fz152/v1/audit  {"url": "example.com"}
 */

defined( 'ABSPATH' ) || defined( 'FZ152_CORE' ) || exit;

define( 'SG_UA', 'Mozilla/5.0 (compatible; 152fz-bot/1.0; +https://xn--152--84d1f.xn--p1acf/)' );
define( 'SG_TIMEOUT', 8 );
define( 'SG_MAX_REDIRECTS', 5 );

class SG_Audit_Exception extends Exception {}

// ---------------------------------------------------------------- utils

function sg_ca_bundle() {
	if ( ! defined( 'WPINC' ) ) {
		return null; // вне WordPress — системный набор сертификатов curl
	}
	$path = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
	return file_exists( $path ) ? $path : null;
}

function sg_normalize_target( $raw ) {
	$raw = trim( (string) $raw );
	if ( '' === $raw ) {
		throw new SG_Audit_Exception( 'Укажите адрес сайта' );
	}
	if ( ! preg_match( '~^https?://~i', $raw ) ) {
		$raw = 'http://' . $raw;
	}
	$host = wp_parse_url( $raw, PHP_URL_HOST );
	if ( ! $host ) {
		throw new SG_Audit_Exception( 'Некорректный адрес сайта' );
	}
	$host = function_exists( 'mb_strtolower' ) ? mb_strtolower( $host, 'UTF-8' ) : strtolower( $host );
	$host = rtrim( $host, '.' );

	// Кириллические домены -> punycode
	if ( preg_match( '/[^\x20-\x7e]/', $host ) ) {
		if ( ! function_exists( 'idn_to_ascii' ) ) {
			throw new SG_Audit_Exception( 'Укажите домен латиницей (punycode)' );
		}
		$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
		if ( ! $ascii ) {
			throw new SG_Audit_Exception( 'Некорректный адрес сайта' );
		}
		$host = $ascii;
	}

	if ( strlen( $host ) > 253 || false === strpos( $host, '.' ) || ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
		throw new SG_Audit_Exception( 'Некорректный адрес сайта' );
	}
	return $host;
}

function sg_is_public_ip( $ip ) {
	if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
		return false;
	}
	// 100.64.0.0/10 (CGNAT) и 0.0.0.0/8 PHP не считает зарезервированными
	if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
		$long = ip2long( $ip );
		if ( ( $long & 0xFFC00000 ) === ( ip2long( '100.64.0.0' ) & 0xFFC00000 ) || ( $long >> 24 ) === 0 ) {
			return false;
		}
	}
	return true;
}

/** Резолвит хост и запрещает внутренние адреса (защита от SSRF). */
function sg_resolve_public_ip( $host ) {
	$ips = array();
	if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
		$ips[] = $host;
	} else {
		foreach ( (array) @dns_get_record( $host, DNS_A ) as $r ) {
			if ( ! empty( $r['ip'] ) ) {
				$ips[] = $r['ip'];
			}
		}
		foreach ( (array) @dns_get_record( $host, DNS_AAAA ) as $r ) {
			if ( ! empty( $r['ipv6'] ) ) {
				$ips[] = $r['ipv6'];
			}
		}
		if ( ! $ips ) {
			$ips = (array) @gethostbynamel( $host );
		}
	}
	$ips = array_filter( $ips );
	if ( ! $ips ) {
		throw new SG_Audit_Exception( 'Домен не найден в DNS' );
	}
	foreach ( $ips as $ip ) {
		if ( ! sg_is_public_ip( $ip ) ) {
			throw new SG_Audit_Exception( 'Проверка внутренних адресов запрещена' );
		}
	}
	return reset( $ips );
}

/**
 * GET с ручным следованием редиректам. Соединение идёт на заранее проверенный IP
 * (CURLOPT_RESOLVE), чтобы исключить подмену DNS между проверкой и запросом.
 *
 * @return array [final_url, status, headers (lowercase name => [values]), chain, body]
 */
function sg_fetch( $url, $verify = true, $max_body = 65536, $extra_headers = array() ) {
	// Для тестов: фильтр может вернуть готовый ответ [final_url, status, headers, chain, body] без обращения в сеть
	$pre = apply_filters( 'sg_pre_fetch', null, $url, $max_body );
	if ( null !== $pre ) {
		return $pre;
	}
	$chain = array();
	for ( $i = 0; $i <= SG_MAX_REDIRECTS; $i++ ) {
		$p      = wp_parse_url( $url );
		$scheme = isset( $p['scheme'] ) ? strtolower( $p['scheme'] ) : 'http';
		$host   = $p['host'];
		$port   = isset( $p['port'] ) ? (int) $p['port'] : ( 'https' === $scheme ? 443 : 80 );
		$ip     = sg_resolve_public_ip( $host );
		$ip_str = false !== strpos( $ip, ':' ) ? "[$ip]" : $ip;

		$headers = array();
		$size    = 0;
		$body    = '';
		$ch      = curl_init( $url );
		$opts    = array(
			CURLOPT_RESOLVE        => array( "$host:$port:$ip_str" ),
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => SG_TIMEOUT,
			CURLOPT_CONNECTTIMEOUT => 6,
			CURLOPT_USERAGENT      => SG_UA,
			CURLOPT_HTTPHEADER     => array_merge( array( 'Accept: text/html,*/*' ), $extra_headers ),
			CURLOPT_ENCODING       => '', // gzip/br — curl распакует сам
			CURLOPT_SSL_VERIFYPEER => $verify,
			CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
			CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_HEADERFUNCTION => function ( $ch, $line ) use ( &$headers ) {
				$t = trim( $line );
				if ( 0 === strpos( $t, 'HTTP/' ) ) {
					$headers = array(); // новый ответ (например, после 100 Continue)
				} elseif ( '' !== $t && false !== strpos( $t, ':' ) ) {
					list( $k, $v ) = explode( ':', $t, 2 );
					$headers[ strtolower( trim( $k ) ) ][] = trim( $v );
				}
				return strlen( $line );
			},
			CURLOPT_WRITEFUNCTION  => function ( $ch, $data ) use ( &$size, &$body, $max_body ) {
				$size += strlen( $data );
				if ( $size > $max_body ) {
					return 0; // тело дальше лимита не читаем
				}
				$body .= $data;
				return strlen( $data );
			},
		);
		if ( sg_ca_bundle() ) {
			$opts[ CURLOPT_CAINFO ] = sg_ca_bundle();
		}
		curl_setopt_array( $ch, $opts );
		curl_exec( $ch );
		$errno  = curl_errno( $ch );
		$error  = curl_error( $ch );
		$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		//curl_close( $ch );

		if ( $errno && 23 !== $errno ) { // 23 — мы сами прервали чтение тела
			throw new RuntimeException( $error );
		}

		$chain[] = array( 'url' => $url, 'status' => $status );
		if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) && ! empty( $headers['location'][0] ) ) {
			$url = WP_Http::make_absolute_url( $headers['location'][0], $url );
			if ( ! preg_match( '~^https?://~i', $url ) ) {
				break;
			}
			continue;
		}
		return array( $url, $status, $headers, $chain, $body );
	}
	throw new SG_Audit_Exception( 'Слишком много перенаправлений' );
}

function sg_header( $headers, $name ) {
	$name = strtolower( $name );
	return isset( $headers[ $name ][0] ) ? $headers[ $name ][0] : null;
}

function sg_result( $id, $title, $status, $summary, $items, $advice ) {
	return compact( 'id', 'title', 'status', 'summary', 'items', 'advice' );
}

function sg_item( $ok, $text ) {
	return array( 'ok' => $ok, 'text' => $text );
}

// ---------------------------------------------------------------- checks

function sg_check_https( $host ) {
	$items    = array();
	$https_ok = false;
	try {
		list( , $status ) = sg_fetch( "https://$host/", false );
		$https_ok         = true;
		$items[]          = sg_item( true, "Сайт отвечает по HTTPS (код $status)" );
	} catch ( Exception $e ) {
		$items[] = sg_item( false, 'Сайт не отвечает по HTTPS' );
	}

	$redirect_ok = false;
	try {
		list( $final, , , $chain ) = sg_fetch( "http://$host/", false );
		$redirect_ok               = 0 === strpos( $final, 'https://' );
		if ( $redirect_ok ) {
			$first   = $chain ? $chain[0]['status'] : '-';
			$items[] = sg_item( true, "HTTP перенаправляет на HTTPS (код $first)" );
		} else {
			$items[] = sg_item( false, 'HTTP-версия открывается без перенаправления на HTTPS' );
		}
	} catch ( Exception $e ) {
		$items[]     = sg_item( null, 'HTTP-версия недоступна (порт 80 закрыт)' );
		$redirect_ok = $https_ok;
	}

	if ( $https_ok && $redirect_ok ) {
		list( $st, $summ ) = array( 'ok', 'Соединение шифруется, HTTP перенаправляется на HTTPS' );
	} elseif ( $https_ok ) {
		list( $st, $summ ) = array( 'warn', 'HTTPS есть, но посетители могут попасть на незащищённую версию' );
	} else {
		list( $st, $summ ) = array( 'fail', 'Данные посетителей передаются без шифрования' );
	}
	return sg_result( 'https', 'HTTPS и перенаправление', $st, $summ, $items,
		'Включите HTTPS и постоянный редирект 301 с http:// на https://.' );
}

function sg_tls_connect( $ip, $host, $verify ) {
	$ssl = array(
		'peer_name'         => $host,
		'SNI_enabled'       => true,
		'verify_peer'       => $verify,
		'verify_peer_name'  => $verify,
		'allow_self_signed' => ! $verify,
		'capture_peer_cert' => true,
	);
	if ( sg_ca_bundle() ) {
		$ssl['cafile'] = sg_ca_bundle();
	}
	$ctx    = stream_context_create( array( 'ssl' => $ssl ) );
	$target = 'ssl://' . ( false !== strpos( $ip, ':' ) ? "[$ip]" : $ip ) . ':443';
	$fp     = @stream_socket_client( $target, $errno, $errstr, SG_TIMEOUT, STREAM_CLIENT_CONNECT, $ctx );
	if ( ! $fp ) {
		return null;
	}
	$params = stream_context_get_params( $fp );
	$meta   = stream_get_meta_data( $fp );
	fclose( $fp );
	return array(
		'cert'     => isset( $params['options']['ssl']['peer_certificate'] ) ? openssl_x509_parse( $params['options']['ssl']['peer_certificate'] ) : null,
		'protocol' => isset( $meta['crypto']['protocol'] ) ? $meta['crypto']['protocol'] : '',
	);
}

function sg_check_certificate( $host ) {
	$ip     = sg_resolve_public_ip( $host );
	$advice = "Установите действительный сертификат (например, бесплатный Let's Encrypt) с полной цепочкой.";
	$conn   = sg_tls_connect( $ip, $host, true );

	if ( ! $conn ) {
		$raw = sg_tls_connect( $ip, $host, false );
		if ( ! $raw ) {
			return sg_result( 'cert', 'SSL-сертификат', 'fail', 'Не удалось установить защищённое соединение',
				array( sg_item( false, 'Порт 443 недоступен или TLS не настроен' ) ),
				'Настройте TLS-сертификат на сервере.' );
		}
		$reason = 'сертификат не доверен браузерами или выдан для другого домена';
		if ( ! empty( $raw['cert']['validTo_time_t'] ) && $raw['cert']['validTo_time_t'] < time() ) {
			$reason = 'срок действия истёк ' . wp_date( 'd.m.Y', $raw['cert']['validTo_time_t'] );
		}
		return sg_result( 'cert', 'SSL-сертификат', 'fail', 'Браузеры покажут предупреждение «Небезопасно»',
			array( sg_item( false, "Сертификат не прошёл проверку: $reason" ) ), $advice );
	}

	$cert      = $conn['cert'];
	$valid_to  = isset( $cert['validTo_time_t'] ) ? (int) $cert['validTo_time_t'] : time();
	$days_left = (int) floor( ( $valid_to - time() ) / DAY_IN_SECONDS );
	$issuer    = $cert['issuer']['O'] ?? ( $cert['issuer']['CN'] ?? 'неизвестно' );
	$proto     = $conn['protocol'] ? $conn['protocol'] : 'неизвестен';
	$modern    = in_array( $proto, array( 'TLSv1.2', 'TLSv1.3' ), true );

	$items = array(
		sg_item( true, "Сертификат действителен, выдан: $issuer" ),
		sg_item( $days_left > 14, 'Истекает ' . wp_date( 'd.m.Y', $valid_to ) . " (осталось $days_left дн.)" ),
		sg_item( $modern, "Протокол соединения: $proto" ),
	);
	if ( $days_left <= 14 || ! $modern ) {
		list( $st, $summ ) = array( 'warn', 'Сертификат скоро истечёт или используется устаревший протокол' );
	} else {
		list( $st, $summ ) = array( 'ok', 'Сертификат действителен и корректно настроен' );
	}
	return sg_result( 'cert', 'SSL-сертификат', $st, $summ, $items,
		'Настройте автопродление сертификата и отключите TLS 1.0/1.1.' );
}

function sg_check_headers( $headers ) {
	$list    = array(
		'Strict-Transport-Security' => 'HSTS — запрет открытия сайта по HTTP',
		'Content-Security-Policy'   => 'CSP — защита от XSS и внедрения скриптов',
		'X-Frame-Options'           => 'Защита от кликджекинга (встраивания в iframe)',
		'X-Content-Type-Options'    => 'Запрет подмены MIME-типов',
		'Referrer-Policy'           => 'Контроль утечки адресов страниц',
		'Permissions-Policy'        => 'Ограничение доступа к камере, микрофону, геолокации',
	);
	$items   = array();
	$present = 0;
	foreach ( $list as $name => $desc ) {
		$val = sg_header( $headers, $name );
		if ( 'X-Frame-Options' === $name && ! $val && false !== strpos( (string) sg_header( $headers, 'Content-Security-Policy' ), 'frame-ancestors' ) ) {
			$val = 'frame-ancestors в CSP';
		}
		$ok       = (bool) $val;
		$present += $ok ? 1 : 0;
		$items[]  = sg_item( $ok, "$name: " . ( $ok ? 'есть' : 'отсутствует' ) . " — $desc" );
	}
	$total = count( $list );
	$st    = $present >= 5 ? 'ok' : ( $present >= 3 ? 'warn' : 'fail' );
	return sg_result( 'headers', 'Заголовки безопасности', $st, "Настроено $present из $total ключевых заголовков", $items,
		'Добавьте недостающие заголовки в конфигурацию веб-сервера (nginx/Apache) или CDN.' );
}

function sg_check_disclosure( $headers ) {
	$items = array();
	$leaks = 0;
	foreach ( array( 'Server', 'X-Powered-By', 'X-AspNet-Version', 'X-AspNetMvc-Version', 'X-Generator' ) as $name ) {
		$val = sg_header( $headers, $name );
		if ( ! $val ) {
			continue;
		}
		$has_version = (bool) preg_match( '/\d+\.\d+/', $val );
		$is_leak     = $has_version || 'Server' !== $name;
		$leaks      += $is_leak ? 1 : 0;
		$note        = $has_version ? 'раскрыта версия ПО' : ( $is_leak ? 'раскрыта технология' : 'без версии' );
		$items[]     = sg_item( ! $is_leak, "$name: $val — $note" );
	}
	if ( ! $items ) {
		$items[] = sg_item( true, 'Сервер не сообщает о своём ПО и версиях' );
	}
	$st   = 0 === $leaks ? 'ok' : ( 1 === $leaks ? 'warn' : 'fail' );
	$summ = 0 === $leaks ? 'Версии ПО скрыты' : 'Сервер подсказывает злоумышленникам, какие уязвимости искать';
	return sg_result( 'disclosure', 'Раскрытие информации о сервере', $st, $summ, $items,
		'Скройте версии: server_tokens off (nginx), ServerTokens Prod (Apache), expose_php = Off.' );
}

function sg_check_cookies( $headers, $is_https ) {
	$cookies = isset( $headers['set-cookie'] ) ? $headers['set-cookie'] : array();
	$advice  = 'Добавьте cookie флаги Secure, HttpOnly и SameSite=Lax/Strict — это защищает сессии от кражи.';
	if ( ! $cookies ) {
		return sg_result( 'cookies', 'Безопасность cookie', 'ok', 'На главной странице cookie не устанавливаются',
			array( sg_item( true, 'Сайт не выдаёт cookie при первом заходе' ) ),
			'При появлении cookie выставляйте флаги Secure, HttpOnly и SameSite.' );
	}
	$items = array();
	$bad   = 0;
	foreach ( array_slice( $cookies, 0, 8 ) as $c ) {
		$name    = trim( explode( '=', $c, 2 )[0] );
		$low     = strtolower( $c );
		$missing = array();
		foreach ( array( 'Secure' => '; secure', 'HttpOnly' => '; httponly', 'SameSite' => 'samesite=' ) as $flag => $needle ) {
			if ( false === strpos( $low, $needle ) && ! ( 'Secure' === $flag && ! $is_https ) ) {
				$missing[] = $flag;
			}
		}
		$bad    += $missing ? 1 : 0;
		$items[] = sg_item( ! $missing, "$name: " . ( $missing ? 'нет флагов ' . implode( ', ', $missing ) : 'все флаги на месте' ) );
	}
	$st   = 0 === $bad ? 'ok' : ( $bad < count( $items ) ? 'warn' : 'fail' );
	$summ = $bad ? "Проблемы у $bad из " . count( $items ) . ' cookie' : 'Все cookie защищены флагами';
	return sg_result( 'cookies', 'Безопасность cookie', $st, $summ, $items, $advice );
}

function sg_run_audit( $raw_url ) {
	$host = sg_normalize_target( $raw_url );
	sg_resolve_public_ip( $host );

	$started = microtime( true );
	$checks  = array( sg_check_https( $host ), sg_check_certificate( $host ) );

	$headers  = null;
	$final    = null;
	$is_https = false;
	foreach ( array( 'https', 'http' ) as $scheme ) {
		try {
			list( $final, , $headers ) = sg_fetch( "$scheme://$host/", false );
			$is_https                  = 0 === strpos( $final, 'https://' );
			break;
		} catch ( SG_Audit_Exception $e ) {
			throw $e;
		} catch ( Exception $e ) {
			continue;
		}
	}
	if ( null === $headers ) {
		throw new SG_Audit_Exception( 'Сайт не отвечает' );
	}

	$checks[] = sg_check_headers( $headers );
	$checks[] = sg_check_disclosure( $headers );
	$checks[] = sg_check_cookies( $headers, $is_https );

	$points = array( 'ok' => 20, 'warn' => 10, 'fail' => 0 );
	$score  = 0;
	foreach ( $checks as $c ) {
		$score += $points[ $c['status'] ];
	}
	return array(
		'host'       => sg_idn_to_utf8( $host ),
		'finalUrl'   => $final,
		'score'      => $score,
		'checkedAt'  => wp_date( 'd.m.Y H:i' ),
		'durationMs' => (int) ( ( microtime( true ) - $started ) * 1000 ),
		'checks'     => $checks,
	);
}

// ---------------------------------------------------------------- REST

/** Простой лимит запросов на IP через transients. */
function sg_rate_limited( $type, $limit, $window ) {
	$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	$key  = 'sg_rl_' . md5( $type . '|' . $ip );
	$now  = time();
	$hits = array_filter( (array) get_transient( $key ), function ( $t ) use ( $now, $window ) {
		return $now - $t < $window;
	} );
	if ( count( $hits ) >= $limit ) {
		return true;
	}
	$hits[] = $now;
	set_transient( $key, array_values( $hits ), $window );
	return false;
}

function sg_rest_error( $message, $status = 400 ) {
	return new WP_REST_Response( array( 'error' => $message ), $status );
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'fz152/v1', '/audit', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => function ( WP_REST_Request $req ) {
			if ( ! function_exists( 'curl_init' ) ) {
				return sg_rest_error( 'На сервере не установлено расширение PHP cURL', 500 );
			}
			if ( ! fz_free_check_enabled() ) {
				return sg_rest_error( 'Бесплатная проверка сейчас отключена. Подключите автопроверку в личном кабинете.', 403 );
			}
			if ( sg_rate_limited( 'audit', 10, 10 * MINUTE_IN_SECONDS ) ) {
				return sg_rest_error( 'Слишком много проверок. Попробуйте через 10 минут.', 429 );
			}
			try {
				sg_verify_captcha( $req->get_param( 'captcha' ) );
			} catch ( SG_Audit_Exception $e ) {
				return sg_rest_error( $e->getMessage(), 403 );
			}
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 90 );
			}
			try {
				$result = sg_run_audit( $req->get_param( 'url' ) );
				fz_stats_record( 'security', $result['host'], $result );
				fz_an_on_free_check( 'security', $result, $req );
				$res = rest_ensure_response( $result );
				$res->header( 'Cache-Control', 'no-store' );
				return $res;
			} catch ( SG_Audit_Exception $e ) {
				return sg_rest_error( $e->getMessage() );
			} catch ( Throwable $e ) {
				error_log( 'FZ152 audit error: ' . $e->getMessage() );
				return sg_rest_error( 'Не удалось выполнить проверку. Попробуйте позже.', 500 );
			}
		},
	) );
} );
