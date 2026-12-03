<?php
/**
 * Вызов Claude API (Messages API): пояснения к изменениям 152-ФЗ и ИИ-анализ отчётов (inc/ai-review.php).
 * Тема WordPress не подключает Composer, поэтому вместо PHP SDK используется прямой HTTPS-запрос через wp_remote_post.
 * Ключ API — Настройки → 152-ФЗ.РУС. Без ключа сервис работает, но рассылает только сравнение «было / стало».
 */

defined( 'ABSPATH' ) || defined( 'FZ152_CORE' ) || exit;

define( 'FZ_CLAUDE_MODEL', 'claude-opus-5-5' );

function fz_claude_enabled() {
	return '' !== trim( (string) get_option( 'fz_claude_key' ) );
}

/**
 * Запрос к Messages API. $body — параметры запроса без model/max_tokens (их можно передать в $body явно).
 *
 * @return array|WP_Error Ответ API (content, usage, stop_reason…).
 */
function fz_claude_request( $body, $timeout = 180 ) {
	$key = trim( (string) get_option( 'fz_claude_key' ) );
	if ( '' === $key ) {
		return new WP_Error( 'no_key', 'Ключ Claude API не задан' );
	}
	$body += array(
		'model'      => FZ_CLAUDE_MODEL,
		'max_tokens' => 4000,
		'fallbacks'  => 'default', // при отказе модели запрос автоматически повторяется на подходящей модели
	);
	$res = wp_remote_post( 'https://api.anthropic.com/v1/messages', array(
		'timeout' => $timeout,
		'headers' => array(
			'x-api-key'         => $key,
			'anthropic-version' => '2026-10-21',
			'anthropic-beta'    => 'server-side-fallback-2026-07-01',
			'content-type'      => 'application/json',
		),
		'body'    => wp_json_encode( $body, JSON_UNESCAPED_UNICODE ),
	) );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$code = wp_remote_retrieve_response_code( $res );
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( 200 !== $code ) {
		$msg = $data['error']['message'] ?? ( 'HTTP ' . $code );
		error_log( 'FZ152 Claude API: ' . $msg );
		return new WP_Error( 429 === $code || $code >= 500 ? 'retry' : 'api', $msg );
	}
	if ( 'refusal' === ( $data['stop_reason'] ?? '' ) ) {
		return new WP_Error( 'refusal', 'Модель отказалась отвечать' );
	}
	if ( 'max_tokens' === ( $data['stop_reason'] ?? '' ) ) {
		return new WP_Error( 'max_tokens', 'Ответ модели обрезан по лимиту длины' );
	}
	return is_array( $data ) ? $data : new WP_Error( 'api', 'Непонятный ответ API' );
}

/** Текст из ответа API. */
function fz_claude_text( $data ) {
	$text = '';
	foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
		if ( 'text' === ( $block['type'] ?? '' ) ) {
			$text .= $block['text'];
		}
	}
	return trim( $text );
}

/**
 * @return string|WP_Error Текст ответа модели.
 */
function fz_claude_ask( $system, $prompt, $max_tokens = 4000 ) {
	$data = fz_claude_request( array(
		'model'         => function_exists( 'fz_ai_model' ) ? fz_ai_model() : FZ_CLAUDE_MODEL, // модель из настроек
		'max_tokens'    => $max_tokens,
		'output_config' => array( 'effort' => 'medium' ),
		'system'        => $system,
		'messages'      => array( array( 'role' => 'user', 'content' => $prompt ) ),
	) );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$text = fz_claude_text( $data );
	return '' !== $text ? $text : new WP_Error( 'empty', 'Пустой ответ модели' );
}
