<?php
/**
 * Пример подключения ядра в проекте на чистом PHP.
 *
 *   php example.php example.ru            — проверка 152-ФЗ
 *   php example.php example.ru security   — проверка безопасности
 *   php example.php example.ru express    — бесплатная экспресс-проверка 152-ФЗ по главной (5 пунктов)
 *
 * Ключ ИИ берётся из переменных окружения GIGACHAT_AUTH_KEY или CLAUDE_API_KEY. Без ключа проверка идёт без ИИ.
 * Результат печатается кратко, а целиком сохраняется в ./var/report-<сайт>-<вид>.json.
 */

require_once __DIR__ . '/standalone.php';

/**
 * Обёртка над ядром: в остальном коде проекта — только этот класс, без глобальных функций ядра.
 * Хранить результат удобно одним JSON-полем (например, reports.result_json).
 */
final class Fz152Checker {
	public function __construct( array $options = array(), $storage_dir = null, callable $logger = null ) {
		fz152_init( array(
			'options'     => $options,
			'storage_dir' => $storage_dir ? $storage_dir : __DIR__ . '/var',
			'logger'      => $logger,
		) );
	}

	/** Полная проверка: pd152 или security. Ничего не сохраняет. */
	public function check( string $host, string $kind = 'pd152', array $operator = array() ): array {
		@set_time_limit( 900 );
		return fz152_check( $host, $kind, $operator );
	}

	/** Бесплатная экспресс-проверка 152-ФЗ (5 пунктов по главной). */
	public function express( string $url ): array {
		try {
			return sg_run_pd152( $url );
		} catch ( SG_Audit_Exception $e ) {
			return array( 'error' => $e->getMessage() );
		}
	}

	/** Повторить ИИ-анализ по сохранённому результату — без новой проверки сайта. */
	public function reviewAgain( array $saved ): array {
		$ai = fz_ai_review( $saved['kind'], $saved['result'], $saved['ai_src'] );
		return is_wp_error( $ai ) ? array( 'error' => $ai->get_error_message() ) : $ai;
	}

	/** Возможные штрафы по отчёту: для блока «Чем грозит». */
	public function fines( array $saved ): array {
		return fz_report_fines( $saved['kind'], $saved['result'] );
	}
}

$fz152_argv = (array) ( $_SERVER['argv'] ?? array() );
if ( 'cli' !== PHP_SAPI || empty( $fz152_argv[0] ) || realpath( $fz152_argv[0] ) !== __FILE__ ) {
	return; // подключили как библиотеку — дальше только пример запуска из консоли
}

$host = $fz152_argv[1] ?? '';
$kind = $fz152_argv[2] ?? 'pd152';
if ( '' === $host ) {
	fwrite( STDERR, "Использование: php example.php example.ru [pd152|security|express]\n" );
	exit( 1 );
}

$options = array();
if ( getenv( 'GIGACHAT_AUTH_KEY' ) ) {
	$options = array( 'fz_ai_provider' => 'gigachat', 'fz_giga_key' => getenv( 'GIGACHAT_AUTH_KEY' ) );
} elseif ( getenv( 'CLAUDE_API_KEY' ) ) {
	$options = array( 'fz_ai_provider' => 'claude', 'fz_claude_key' => getenv( 'CLAUDE_API_KEY' ) );
}

$checker = new Fz152Checker( $options, __DIR__ . '/var', function ( $msg ) {
	echo '  · ', $msg, "\n";
} );

if ( 'express' === $kind ) {
	$r = $checker->express( $host );
	echo isset( $r['error'] ) ? 'Ошибка: ' . $r['error'] . "\n" : json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) . "\n";
	exit;
}

echo "Проверяем $host ($kind)…\n";
$r = $checker->check( $host, $kind );

echo "\nОценка: ", $r['result']['score'], "/100\n";
foreach ( $r['result']['checks'] as $c ) {
	printf( "  [%-6s] %s — %s\n", $c['status'], $c['title'] ?? $c['id'], $c['summary'] ?? '' );
}
if ( $r['ai'] ) {
	echo "\nИИ (", $r['ai_mode'], "): ", $r['ai']['summary'] ?? '', "\n";
} elseif ( $r['ai_error'] ) {
	echo "\nИИ не ответил: ", $r['ai_error'], "\n";
}
if ( $r['docs'] ) {
	echo "\nДокументы: ", implode( ', ', array_keys( $r['docs'] ) ), "\n";
}
$file = __DIR__ . '/var/report-' . preg_replace( '/[^a-z0-9.-]/i', '_', $host ) . '-' . $kind . '.json';
file_put_contents( $file, json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
echo "\nПолный результат: $file\n";
