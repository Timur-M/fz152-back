<?php
/**
 * Вызов GigaChat API (Сбер): ИИ-анализ отчётов и пояснения к изменениям закона, если в настройках выбран GigaChat.
 *
 * 1. Токен доступа: POST https://ngw.devices.sberbank.ru:9443/api/v2/oauth с ключом авторизации (Basic) и scope.
 *    Токен живёт 30 минут — храним во временной опции до истечения.
 * 2. Запрос: POST https://api.giga.chat/v1/chat/completions с Bearer-токеном.
 * Оба сервера подписаны сертификатом Минцифры («Russian Trusted Root CA») — его добавляем к стандартному набору
 * так же, как для Т-Банка (fz_tbank_ca_bundle в inc/billing.php).
 */

defined( 'ABSPATH' ) || defined( 'FZ152_CORE' ) || exit;

define( 'FZ_GIGA_OAUTH', 'https://ngw.devices.sberbank.ru:9443/api/v2/oauth' );
define( 'FZ_GIGA_API', 'https://api.giga.chat/v1' );

/** Модели и цена за 1000 токенов в рублях с НДС (оплата по факту, синхронный режим). */
function fz_giga_models() {
	return array(
		'GigaChat-2-Max' => array( 'GigaChat 2 Max — самая точная (≈ 0,65 ₽ за 1000 токенов)', 0.65 ),
		'GigaChat-2-Pro' => array( 'GigaChat 2 Pro — средняя (≈ 0,5 ₽ за 1000 токенов)', 0.5 ),
		'GigaChat-2'     => array( 'GigaChat 2 Lite — быстрая и дешёвая, для анализа отчётов слабовата (≈ 0,065 ₽)', 0.065 ),
	);
}

function fz_giga_scopes() {
	return array(
		'GIGACHAT_API_CORP' => 'Юрлицо или ИП, оплата по факту (GIGACHAT_API_CORP)',
		'GIGACHAT_API_B2B'  => 'Юрлицо или ИП, пакеты токенов (GIGACHAT_API_B2B)',
		'GIGACHAT_API_PERS' => 'Физическое лицо (GIGACHAT_API_PERS)',
	);
}

function fz_giga_model() {
	$m = (string) get_option( 'fz_giga_model', 'GigaChat-2-Max' );
	return isset( fz_giga_models()[ $m ] ) ? $m : 'GigaChat-2-Max';
}

function fz_giga_enabled() {
	return '' !== trim( (string) get_option( 'fz_giga_key' ) );
}

function fz_giga_http_args( $args ) {
	$args['sslcertificates'] = fz_tbank_ca_bundle();
	$args['headers']        += array( 'User-Agent' => '152fz-wp/' . SG_VERSION );
	return $args;
}

/**
 * Токен доступа (кэшируется до истечения).
 *
 * @return string|WP_Error
 */
function fz_giga_token( $force = false ) {
	$cached = get_transient( 'fz_giga_token' );
	if ( $cached && ! $force ) {
		return $cached;
	}
	$key = trim( (string) get_option( 'fz_giga_key' ) );
	if ( '' === $key ) {
		return new WP_Error( 'no_key', 'Ключ авторизации GigaChat не задан' );
	}
	$scope = (string) get_option( 'fz_giga_scope', 'GIGACHAT_API_PERS' );
	$res   = wp_remote_post( FZ_GIGA_OAUTH, fz_giga_http_args( array(
		'timeout' => 30,
		'headers' => array(
			'Content-Type'  => 'application/x-www-form-urlencoded',
			'Accept'        => 'application/json',
			'RqUID'         => wp_generate_uuid4(),
			'Authorization' => 'Basic ' . preg_replace( '/^Basic\s+/i', '', $key ),
		),
		'body'    => array( 'scope' => isset( fz_giga_scopes()[ $scope ] ) ? $scope : 'GIGACHAT_API_PERS' ),
	) ) );
	if ( is_wp_error( $res ) ) {
		return new WP_Error( 'retry', 'Нет связи с сервером авторизации GigaChat: ' . $res->get_error_message() );
	}
	$code = wp_remote_retrieve_response_code( $res );
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( 200 !== $code || empty( $data['access_token'] ) ) {
		$msg = $data['message'] ?? ( 'HTTP ' . $code );
		error_log( 'FZ152 GigaChat OAuth: ' . $msg );
		return new WP_Error( $code >= 500 || 429 === $code ? 'retry' : 'auth', 'Авторизация GigaChat: ' . $msg . ( in_array( $code, array( 400, 401 ), true ) ? ' (проверьте ключ авторизации и тип доступа)' : '' ) );
	}
	$ttl = isset( $data['expires_at'] ) ? (int) ( $data['expires_at'] / 1000 ) - time() - 60 : 25 * MINUTE_IN_SECONDS; // expires_at — в миллисекундах
	set_transient( 'fz_giga_token', $data['access_token'], max( 60, min( $ttl, 29 * MINUTE_IN_SECONDS ) ) );
	return $data['access_token'];
}

/**
 * Запрос к /chat/completions. $body — параметры без model (по умолчанию — модель из настроек).
 * $session — X-Session-ID: при одинаковом начале запросов GigaChat кэширует его.
 *
 * @return array|WP_Error Ответ API (choices, usage, model).
 */
function fz_giga_request( $body, $timeout = 180, $session = '' ) {
	$body += array( 'model' => fz_giga_model() );
	for ( $try = 0; $try < 2; $try++ ) {
		$token = fz_giga_token( $try > 0 );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$headers = array(
			'Authorization' => 'Bearer ' . $token,
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
			'X-Request-ID'  => wp_generate_uuid4(),
		);
		if ( $session ) {
			$headers['X-Session-ID'] = $session;
		}
		$res = wp_remote_post( FZ_GIGA_API . '/chat/completions', fz_giga_http_args( array(
			'timeout' => $timeout,
			'headers' => $headers,
			'body'    => wp_json_encode( $body, JSON_UNESCAPED_UNICODE ),
		) ) );
		file_put_contents(__DIR__.'../../../../public/main.log','----IN----'.json_encode([
			'to' => $timeout,
			'headers' => $headers,
			'body' => wp_json_encode( $body, JSON_UNESCAPED_UNICODE ),
		],JSON_UNESCAPED_UNICODE)."\r\n",FILE_APPEND);
		file_put_contents(__DIR__.'../../../../public/main.log','----OUT----'.json_encode($res,JSON_UNESCAPED_UNICODE)."\r\n",FILE_APPEND);
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'retry', 'Нет связи с GigaChat: ' . $res->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( 401 === $code && 0 === $try ) {
			delete_transient( 'fz_giga_token' ); // токен истёк раньше срока — получаем новый и повторяем
			continue;
		}
		break;
	}
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( 200 !== $code ) {
		$msg = $data['message'] ?? ( 'HTTP ' . $code );
		if ( 404 === $code ) {
			$msg .= ' (модель недоступна для этого ключа)';
		} elseif ( 422 === $code ) {
			$msg .= ' (запрос отклонён: неверные параметры или слишком длинный текст)';
		}
		error_log( 'FZ152 GigaChat API: ' . $msg );
		return new WP_Error( 429 === $code || $code >= 500 ? 'retry' : 'api', $msg );
	}
	$finish = $data['choices'][0]['finish_reason'] ?? '';
	if ( 'length' === $finish ) {
		return new WP_Error( 'max_tokens', 'Ответ модели обрезан по лимиту длины' );
	}
	if ( 'blacklist' === $finish ) {
		return new WP_Error( 'refusal', 'GigaChat отказался отвечать (сработал фильтр тематик)' );
	}
	if ( 'error' === $finish ) {
		return new WP_Error( 'retry', 'GigaChat вернул ошибку генерации' );
	}
	return is_array( $data ) ? $data : new WP_Error( 'api', 'Непонятный ответ API' );
}

/** Текст ответа. */
function fz_giga_text( $data ) {
	return trim( (string) ( $data['choices'][0]['message']['content'] ?? '' ) );
}
