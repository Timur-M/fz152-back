<?php
/**
 * Общий слой ИИ: выбор провайдера (GigaChat или Claude) в Настройках → 152-ФЗ.РУС → «ИИ-анализ».
 * ИИ-анализ отчётов (inc/ai-review.php) и пояснения к изменениям закона (inc/law.php) вызывают только эти функции.
 */

defined( 'ABSPATH' ) || defined( 'FZ152_CORE' ) || exit;

function fz_ai_providers() {
	return array(
		'gigachat' => 'GigaChat (Сбер) — серверы в России',
		'claude'   => 'Claude (Anthropic) — серверы в США',
	);
}

function fz_ai_provider() {
	$p = (string) get_option( 'fz_ai_provider', '' );
	if ( ! isset( fz_ai_providers()[ $p ] ) ) {
		// до появления выбора работал только Claude: если ключ Claude уже введён, не меняем поведение
		$p = fz_claude_enabled() && ! fz_giga_enabled() ? 'claude' : 'gigachat';
	}
	return $p;
}

function fz_llm_enabled() {
	return 'claude' === fz_ai_provider() ? fz_claude_enabled() : fz_giga_enabled();
}

/** Модель, которая будет использована. */
function fz_llm_model() {
	return 'claude' === fz_ai_provider() ? fz_ai_model() : fz_giga_model();
}

/** JSON из текста ответа (на случай, если модель обернула его в ```json … ```). */
function fz_llm_decode( $text ) {
	$text = trim( (string) $text );
	if ( preg_match( '/^```(?:json)?\s*(.*?)\s*```$/s', $text, $m ) ) {
		$text = $m[1];
	}
	return json_decode( $text, true );
}

/**
 * Структурированный ответ по JSON-схеме.
 * $system — постоянная часть (роль, правила, справочник): у Claude кэшируется, у GigaChat идёт первым системным сообщением.
 *
 * $max_out — лимит ответа в токенах (0 — по умолчанию: GigaChat 8000, Claude 16000).
 *
 * @return array|WP_Error array( 'json' => array, 'model' => string, 'usage' => array( in, out, cache_read, cache_write ) )
 */
function fz_llm_json( $system, $prompt, $schema, $timeout = 280, $max_out = 0 ) {
	// Каждый запрос — этап в журнале проверок: если процесс оборвётся во время ответа модели, это будет видно
	$log = function_exists( 'fz_rlog_step' ) && ! empty( $GLOBALS['fz_rlog_cur'] );
	if ( $log ) {
		$what = preg_match( '/только по пунктам чек-листа: ([^.]{0,160})/u', $prompt, $m ) ? 'пункты ' . $m[1] : ( false !== strpos( $prompt, '<report>' ) ? 'вычитка' : 'итог и план' );
		fz_rlog_step( sprintf( 'Запрос к модели (%s, таймаут %d с): %s', fz_ai_provider(), $timeout, $what ) );
	}
	// Один запрос к модели за раз: GigaChat (и лимиты Claude) не любят параллельные запросы, а две проверки
	// в разных процессах cron легко совпадают по времени — вторая получала 429
	$lock = fz_llm_lock( $timeout + 60, $log );
	for ( $try = 1; ; $try++ ) {
		$t   = time();
		$res = fz_llm_json_call( $system, $prompt, $schema, $timeout, $max_out );
		if ( ! is_wp_error( $res ) || 'retry' !== $res->get_error_code() || $try >= 3 ) {
			break;
		}
		$wait = 20 * $try; // временная ошибка (429, 5xx, нет связи) — ждём и повторяем
		if ( $log ) {
			fz_rlog_step( sprintf( 'Модель: временная ошибка за %d с — %s. Повтор %d из 2 через %d с', time() - $t, $res->get_error_message(), $try, $wait ) );
		}
		sleep( $wait );
	}
	fz_llm_unlock( $lock );
	if ( $log ) {
		fz_rlog_step( is_wp_error( $res )
			? sprintf( 'Модель: ошибка за %d с — %s', time() - $t, $res->get_error_message() )
			: sprintf( 'Модель ответила за %d с: вход %d (+%d из кэша), ответ %d токенов', time() - $t, $res['usage']['in'], $res['usage']['cache_read'], $res['usage']['out'] ) );
	}
	return $res;
}

/**
 * Блокировка «модель занята» между процессами. Строка в wp_options через INSERT IGNORE — атомарно,
 * в отличие от add_option. Значение — «время истечения:токен»: зависшая блокировка снимается сама.
 * Ждём до 15 минут, раз в минуту пишем в журнал, чтобы проверку не сочли зависшей. Возвращает токен или ''.
 */
function fz_llm_lock( $ttl, $log = false ) {
	global $wpdb;
	if ( empty( $wpdb ) ) { // вне WordPress — блокировка файлом (core/standalone.php)
		return function_exists( 'fz152_lock' ) ? fz152_lock( 'llm', 900 ) : '';
	}
	$token = wp_generate_password( 12, false );
	$t0    = time();
	$said  = 0;
	while ( true ) {
		$now = time();
		$cur = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'fz_llm_lock'" );
		if ( null !== $cur && (int) $cur < $now ) { // чужая блокировка просрочена (процесс оборвался) — снимаем её
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = 'fz_llm_lock' AND option_value = %s", $cur ) );
		}
		$ok = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('fz_llm_lock', %s, 'no')", ( $now + (int) $ttl ) . ':' . $token ) );
		if ( false === $ok || ( ! $ok && null === $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'fz_llm_lock'" ) ) ) {
			return ''; // база не поняла запрос (или не вставила строку без причины) — работаем без очереди, а не ждём 15 минут
		}
		if ( $ok ) {
			wp_cache_delete( 'fz_llm_lock', 'options' );
			if ( $said && $log ) {
				fz_rlog_step( sprintf( 'Модель освободилась, ждали %d с', time() - $t0 ) );
			}
			return $token;
		}
		if ( time() - $t0 > 900 ) {
			return ''; // ждём не бесконечно: дальше идём без очереди
		}
		if ( $log && time() - $said >= 60 ) {
			fz_rlog_step( sprintf( 'Ждём модель: она отвечает на запрос другой проверки (%d с)', time() - $t0 ) );
			$said = time();
		}
		sleep( 5 );
	}
}

function fz_llm_unlock( $token ) {
	global $wpdb;
	if ( empty( $wpdb ) ) {
		if ( function_exists( 'fz152_unlock' ) ) {
			fz152_unlock( $token );
		}
		return;
	}
	if ( '' !== (string) $token ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = 'fz_llm_lock' AND option_value LIKE %s", '%:' . $wpdb->esc_like( $token ) ) );
		wp_cache_delete( 'fz_llm_lock', 'options' );
	}
}

function fz_llm_json_call( $system, $prompt, $schema, $timeout, $max_out ) {
	if ( 'claude' === fz_ai_provider() ) {
		$data = fz_claude_request( array(
			'model'         => fz_ai_model(),
			'max_tokens'    => $max_out ? max( 16000, (int) $max_out ) : 16000,
			'output_config' => array(
				'effort' => (string) get_option( 'fz_ai_effort', 'medium' ),
				'format' => array( 'type' => 'json_schema', 'schema' => $schema ),
			),
			'system'        => array( array( 'type' => 'text', 'text' => $system, 'cache_control' => array( 'type' => 'ephemeral' ) ) ),
			'messages'      => array( array( 'role' => 'user', 'content' => $prompt ) ),
		), $timeout );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$u    = (array) ( $data['usage'] ?? array() );
		$json = fz_llm_decode( fz_claude_text( $data ) );
		$out  = array(
			'model' => $data['model'] ?? fz_ai_model(),
			'usage' => array(
				'in'          => (int) ( $u['input_tokens'] ?? 0 ),
				'out'         => (int) ( $u['output_tokens'] ?? 0 ),
				'cache_read'  => (int) ( $u['cache_read_input_tokens'] ?? 0 ),
				'cache_write' => (int) ( $u['cache_creation_input_tokens'] ?? 0 ),
			),
		);
	} else {
		$data = fz_giga_request( array(
			'messages'        => array(
				array( 'role' => 'system', 'content' => $system ),
				array( 'role' => 'user', 'content' => $prompt ),
			),
			'max_tokens'      => $max_out ? (int) $max_out : 8000,
			'temperature'     => 0.2,
			'response_format' => array( 'type' => 'json_schema', 'schema' => $schema, 'strict' => true ),
		), $timeout, 'fz152-' . md5( $system ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$u    = (array) ( $data['usage'] ?? array() );
		$json = fz_llm_decode( fz_giga_text( $data ) );
		$out  = array(
			'model' => $data['model'] ?? fz_giga_model(),
			'usage' => array(
				'in'          => (int) ( $u['prompt_tokens'] ?? 0 ),
				'out'         => (int) ( $u['completion_tokens'] ?? 0 ),
				'cache_read'  => (int) ( $u['precached_prompt_tokens'] ?? 0 ),
				'cache_write' => 0,
			),
		);
	}
	if ( ! is_array( $json ) ) {
		return new WP_Error( 'schema', 'Ответ не по схеме' );
	}
	$out['json']     = $json;
	$out['provider'] = fz_ai_provider();
	return $out;
}

/**
 * Обычный текстовый ответ.
 *
 * @return string|WP_Error
 */
function fz_llm_ask( $system, $prompt, $max_tokens = 4000 ) {
	if ( 'claude' === fz_ai_provider() ) {
		return fz_claude_ask( $system, $prompt, $max_tokens );
	}
	$data = fz_giga_request( array(
		'messages'    => array(
			array( 'role' => 'system', 'content' => $system ),
			array( 'role' => 'user', 'content' => $prompt ),
		),
		'max_tokens'  => $max_tokens,
		'temperature' => 0.3,
	) );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$text = fz_giga_text( $data );
	return '' !== $text ? $text : new WP_Error( 'empty', 'Пустой ответ модели' );
}

/** Ссылка «Проверить связь» для провайдера ($p — gigachat или claude). */
function fz_ai_ping_url( $p ) {
	return wp_nonce_url( admin_url( 'admin-post.php?action=fz_ai_ping&provider=' . $p ), 'fz_ai_ping' );
}

/** «Проверить связь» в настройках: короткий запрос к выбранному провайдеру, даже если он сейчас не основной. */
add_action( 'admin_post_fz_ai_ping', function () {
	if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'fz_ai_ping' ) ) {
		wp_die( 'Нет доступа' );
	}
	$p = sanitize_key( $_GET['provider'] ?? '' );
	if ( isset( fz_ai_providers()[ $p ] ) ) {
		add_filter( 'pre_option_fz_ai_provider', function () use ( $p ) {
			return $p;
		} );
	}
	$name = 'claude' === fz_ai_provider() ? 'Claude' : 'GigaChat';
	$t0   = microtime( true );
	if ( ! fz_llm_enabled() ) {
		$res = new WP_Error( 'no_key', 'ключ не задан' );
	} else {
		$res = fz_llm_ask( 'Отвечай одним словом.', 'Ответь словом «работает».', 20 );
	}
	$who = $name . ', ' . fz_llm_model();
	set_transient( 'fz_ai_ping_msg', array(
		'ok'   => ! is_wp_error( $res ),
		'text' => is_wp_error( $res )
			? 'Связи нет (' . $who . '): ' . $res->get_error_message()
			: 'Связь есть (' . $who . '), ответ за ' . round( microtime( true ) - $t0, 1 ) . ' с: «' . mb_substr( $res, 0, 60 ) . '»',
	), 120 );
	wp_safe_redirect( admin_url( 'options-general.php?page=fz152#fz-ai-' . ( 'claude' === fz_ai_provider() ? 'claude' : 'giga' ) ) );
	exit;
} );
