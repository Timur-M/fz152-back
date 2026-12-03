<?php
/**
 * Точка входа ядра проверок: одна функция на полную проверку сайта.
 * Ею пользуются и тема WordPress (fz_run_check в inc/scheduler.php), и отдельный проект (core/standalone.php).
 *
 * Конвейер:
 *  1. Сбор данных и автоматические выводы: fz_run_pd_full (152-ФЗ) или fz_run_security_full (безопасность).
 *  2. Для 152-ФЗ — Политика и Согласие под сайт: fz_generate_docs.
 *  3. ИИ (если задан ключ GigaChat или Claude):
 *     - режим «ИИ делает выводы» (fz_ai_engine = ai): модель заменяет пункты автоматики своими выводами с цитатами;
 *     - иначе «ИИ-анализ»: заключение к отчёту автоматики (fz_ai_review).
 */

defined( 'ABSPATH' ) || defined( 'FZ152_CORE' ) || exit;

/**
 * Шаги 1–2 и режим «ИИ делает выводы». Ничего не сохраняет.
 *
 * @param string $host     Домен: example.ru или пример.рф (кириллица и punycode — оба варианта).
 * @param string $kind     pd152 | security.
 * @param array  $operator Реквизиты оператора из кабинета (для 152-ФЗ и документов), см. README.
 * @param bool   $use_ai   false — без запросов к ИИ (тест, отладка).
 * @return array {
 *     result: отчёт (checks, score, detected, …),
 *     docs:   Политика и Согласие (только pd152) или null,
 *     src:    исходные тексты сайта для «ИИ-анализа»,
 *     facts:  факты для «ИИ делает выводы» (пусто, если режим выключен),
 *     aiv:    выводы ИИ или null; при отказе причина — в result.ai_error.
 * }
 */
function fz152_collect( $host, $kind, $operator = array(), $use_ai = true ) {
	$t0 = time();
	if ( 'security' === $kind ) {
		$result = fz_run_security_full( $host );
		$docs   = null;
	} else {
		$operator = (array) $operator;
		$result   = fz_run_pd_full( $host, $operator );
		$docs     = fz_generate_docs( $host, $operator, $result['detected'] ?? array() );
	}
	fz_rlog_step( sprintf( 'Данные собраны за %d с, оценка автоматики %d', time() - $t0, (int) ( $result['score'] ?? 0 ) ) );
	$src   = fz_ai_take_src( $result );
	$facts = fz_aiv_take_facts( $result );
	if ( $facts && $use_ai ) {
		fz_rlog_step( 'ИИ делает выводы: отправляем факты и закон в модель' );
	}
	$aiv = ( $facts && $use_ai ) ? fz_aiv_apply( $result, $facts ) : null;
	return array(
		'result' => $result,
		'docs'   => $docs,
		'src'    => $src,
		'facts'  => $facts,
		'aiv'    => $aiv,
	);
}

/**
 * Полная проверка сайта под ключ. Ничего не сохраняет: результат — массив, его можно положить в свою базу как JSON.
 *
 * @return array {
 *     kind, host,
 *     result:   отчёт (уже со статусами ИИ, если включено «Доверять статусам ИИ» или режим «ИИ делает выводы»),
 *     docs:     Политика и Согласие (pd152) или null,
 *     ai:       заключение ИИ или null,
 *     ai_mode:  verdict («ИИ делает выводы») | review («ИИ-анализ») | '' (без ИИ),
 *     ai_error: причина, если ИИ не ответил,
 *     ai_src:   исходные тексты сайта — сохраните, если захотите повторить ИИ-анализ без новой проверки.
 * }
 */
function fz152_check( $host, $kind = 'pd152', $operator = array(), $use_ai = true ) {
	$kind = 'security' === $kind ? 'security' : 'pd152';
	$c    = fz152_collect( $host, $kind, $operator, $use_ai );
	$out  = array(
		'kind'     => $kind,
		'host'     => (string) ( $c['result']['host'] ?? $host ),
		'result'   => $c['result'],
		'docs'     => $c['docs'],
		'ai'       => null,
		'ai_mode'  => '',
		'ai_error' => (string) ( $c['result']['ai_error'] ?? '' ),
		'ai_src'   => $c['src'],
	);
	file_put_contents(__DIR__.'../../../../public/main.log','use_ai = '.$use_ai.', enabled = '.(int)fz_ai_enabled()."\r\n",FILE_APPEND);
	if ( $c['aiv'] ) {
		$out['ai']      = $c['aiv'];
		$out['ai_mode'] = 'verdict';
	} elseif ( $use_ai && fz_ai_enabled() ) {
		$ai = fz_ai_review( $kind, $c['result'], $c['src'] );
		if ( is_wp_error( $ai ) ) {
			$out['ai_error'] = $ai->get_error_message();
		} else {
			$out['ai']      = $ai;
			$out['ai_mode'] = 'review';
			if ( '1' === (string) get_option( 'fz_ai_apply' ) ) {
				$out['result'] = fz_ai_statuses_to_result( $out['result'], $ai );
			}
		}
	}
	return $out;
}
