<?php
/**
 * Ядро проверок 152-ФЗ.РУС вне WordPress.
 *
 *   require __DIR__ . '/core/standalone.php';
 *   fz152_init( array(
 *       'options' => array( 'fz_ai_provider' => 'gigachat', 'fz_giga_key' => '…' ),
 *       'storage_dir' => __DIR__ . '/var/fz152',
 *   ) );
 *   $r = fz152_check( 'example.ru', 'pd152', array( 'name' => 'ООО «Ромашка»', 'inn' => '7700000000' ) );
 *
 * Ядро написано для WordPress и вызывает несколько его функций (get_option, wp_remote_post, WP_Error, esc_html …).
 * Здесь — их минимальные замены. Каждая объявляется, только если такой функции ещё нет, поэтому файл безопасно
 * подключать один раз в любом проекте на PHP 7.4+ (нужны расширения curl, dom, mbstring, json; желательно intl, openssl).
 *
 * Хранилище: настройки и временные данные (токен GigaChat, счётчик расходов на ИИ) — JSON-файлы в storage_dir.
 * Свою базу можно подключить через параметр store (см. fz152_init).
 */

if ( defined( 'ABSPATH' ) ) {
	return; // внутри WordPress ядро подключает тема (core/load.php), замены не нужны
}

if ( defined( 'FZ152_CORE' ) ) {
	return; // уже подключено
}
define( 'FZ152_CORE', true );

foreach ( array( 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400, 'WEEK_IN_SECONDS' => 604800, 'MONTH_IN_SECONDS' => 2592000, 'YEAR_IN_SECONDS' => 31536000 ) as $fz152_k => $fz152_v ) {
	defined( $fz152_k ) || define( $fz152_k, $fz152_v );
}
unset( $fz152_k, $fz152_v );

// ---------------------------------------------------------------- настройка

if ( ! function_exists( 'fz152_init' ) ) {
	/**
	 * @param array $config {
	 *     options:     настройки ядра (имя => значение), см. README: ключи ИИ, провайдер, режим выводов.
	 *                  Имеют приоритет над сохранённым в хранилище.
	 *     storage_dir: папка для файлового хранилища и блокировок (по умолчанию — системная временная + /fz152).
	 *     store:       своё хранилище вместо файлов: объект с методами get( $key ), set( $key, $value, $ttl ), delete( $key ).
	 *                  $ttl — секунды, 0 — бессрочно. get возвращает null, если значения нет или оно истекло.
	 *     logger:      function ( string $message ) — шаги проверки («Данные собраны…», «ИИ: выводы приняты…»).
	 *     timezone:    часовой пояс дат в отчётах и документах, по умолчанию Europe/Moscow.
	 * }
	 */
	function fz152_init( array $config = array() ) {
		$GLOBALS['fz152_config'] = $config + array(
			'options'     => array(),
			'storage_dir' => rtrim( sys_get_temp_dir(), '/\\' ) . '/fz152',
			'store'       => null,
			'logger'      => null,
			'timezone'    => 'Europe/Moscow',
		);
		$dir = $GLOBALS['fz152_config']['storage_dir'];
		if ( ! $GLOBALS['fz152_config']['store'] && ! is_dir( $dir ) ) {
			@mkdir( $dir, 0775, true );
		}
	}
}

if ( ! function_exists( 'fz152_cfg' ) ) {
	function fz152_cfg( $key ) {
		if ( ! isset( $GLOBALS['fz152_config'] ) ) {
			fz152_init();
		}
		return $GLOBALS['fz152_config'][ $key ];
	}
}

// ---------------------------------------------------------------- хранилище

if ( ! function_exists( 'fz152_store_get' ) ) {
	function fz152_store_get( $key ) {
		$store = fz152_cfg( 'store' );
		if ( $store ) {
			return $store->get( $key );
		}
		$file = fz152_cfg( 'storage_dir' ) . '/' . preg_replace( '/[^a-z0-9_.-]/i', '_', $key ) . '.json';
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$d = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $d ) || ( $d['exp'] && $d['exp'] < time() ) ) {
			return null;
		}
		return $d['v'];
	}
}

if ( ! function_exists( 'fz152_store_set' ) ) {
	function fz152_store_set( $key, $value, $ttl = 0 ) {
		$store = fz152_cfg( 'store' );
		if ( $store ) {
			return $store->set( $key, $value, (int) $ttl );
		}
		$file = fz152_cfg( 'storage_dir' ) . '/' . preg_replace( '/[^a-z0-9_.-]/i', '_', $key ) . '.json';
		return false !== @file_put_contents( $file, json_encode( array( 'exp' => $ttl ? time() + (int) $ttl : 0, 'v' => $value ), JSON_UNESCAPED_UNICODE ), LOCK_EX );
	}
}

if ( ! function_exists( 'fz152_store_delete' ) ) {
	function fz152_store_delete( $key ) {
		$store = fz152_cfg( 'store' );
		if ( $store ) {
			return $store->delete( $key );
		}
		@unlink( fz152_cfg( 'storage_dir' ) . '/' . preg_replace( '/[^a-z0-9_.-]/i', '_', $key ) . '.json' );
		return true;
	}
}

if ( ! function_exists( 'fz152_lock' ) ) {
	/** Очередь к модели между процессами (ядро шлёт в ИИ по одному запросу за раз). Возвращает токен или ''. */
	function fz152_lock( $name, $wait = 900 ) {
		$fh = @fopen( fz152_cfg( 'storage_dir' ) . '/' . $name . '.lock', 'c' );
		if ( ! $fh ) {
			return ''; // нельзя создать файл — работаем без очереди
		}
		$t0 = time();
		while ( ! flock( $fh, LOCK_EX | LOCK_NB ) ) {
			if ( time() - $t0 > $wait ) {
				fclose( $fh );
				return '';
			}
			sleep( 2 );
		}
		$token                              = bin2hex( random_bytes( 6 ) );
		$GLOBALS['fz152_locks'][ $token ] = $fh;
		return $token;
	}
}

if ( ! function_exists( 'fz152_unlock' ) ) {
	function fz152_unlock( $token ) {
		if ( isset( $GLOBALS['fz152_locks'][ $token ] ) ) {
			flock( $GLOBALS['fz152_locks'][ $token ], LOCK_UN );
			fclose( $GLOBALS['fz152_locks'][ $token ] );
			unset( $GLOBALS['fz152_locks'][ $token ] );
		}
	}
}

// ---------------------------------------------------------------- замены функций WordPress

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $errors     = array();
		public $error_data = array();

		public function __construct( $code = '', $message = '', $data = '' ) {
			if ( '' !== $code ) {
				$this->add( $code, $message, $data );
				file_put_contents(__DIR__.'../../../../public/main.log','----ERROR----'.json_encode([
					'code' => $code,
					'msg' => $message,
					'data' => $data,
				],JSON_UNESCAPED_UNICODE)."\r\n",FILE_APPEND);
			}
		}

		public function add( $code, $message, $data = '' ) {
			$this->errors[ $code ][] = $message;
			if ( '' !== $data ) {
				$this->error_data[ $code ] = $data;
			}
		}

		public function get_error_code() {
			$codes = array_keys( $this->errors );
			return $codes ? $codes[0] : '';
		}

		public function get_error_message( $code = '' ) {
			$code = '' !== $code ? $code : $this->get_error_code();
			return isset( $this->errors[ $code ][0] ) ? $this->errors[ $code ][0] : '';
		}

		public function get_error_messages( $code = '' ) {
			if ( '' === $code ) {
				return $this->errors ? array_merge( ...array_values( $this->errors ) ) : array();
			}
			return $this->errors[ $code ] ?? array();
		}

		public function get_error_data( $code = '' ) {
			$code = '' !== $code ? $code : $this->get_error_code();
			return $this->error_data[ $code ] ?? null;
		}

		public function has_errors() {
			return ! empty( $this->errors );
		}
	}
}

if ( ! class_exists( 'WP_Http' ) ) {
	/** Только то, что нужно ядру: адрес из заголовка Location относительно текущего (как в WordPress). */
	class WP_Http {
		public static function make_absolute_url( $maybe_relative_path, $url ) {
			if ( empty( $url ) ) {
				return $maybe_relative_path;
			}
			$url_parts = parse_url( $url );
			if ( ! $url_parts ) {
				return $maybe_relative_path;
			}
			$rel = parse_url( $maybe_relative_path );
			if ( ! $rel ) {
				return $maybe_relative_path;
			}
			if ( ! empty( $rel['scheme'] ) ) {
				return $maybe_relative_path; // уже абсолютный
			}
			$absolute = ( $url_parts['scheme'] ?? 'http' ) . '://';
			if ( isset( $url_parts['user'] ) ) {
				$absolute .= $url_parts['user'] . ( isset( $url_parts['pass'] ) ? ':' . $url_parts['pass'] : '' ) . '@';
			}
			$absolute .= $url_parts['host'] ?? '';
			if ( isset( $url_parts['port'] ) ) {
				$absolute .= ':' . $url_parts['port'];
			}
			if ( 0 === strpos( $maybe_relative_path, '//' ) ) {
				return ( $url_parts['scheme'] ?? 'http' ) . ':' . $maybe_relative_path; // «//host/path»
			}
			$path = $rel['path'] ?? '';
			if ( '' === $path ) {
				$path = $url_parts['path'] ?? '/';
			} elseif ( '/' !== $path[0] ) {
				$base = $url_parts['path'] ?? '/';
				$base = substr( $base, 0, (int) strrpos( $base, '/' ) + 1 );
				$path = $base . $path;
			}
			// «./» и «../»
			$parts = array();
			foreach ( explode( '/', $path ) as $seg ) {
				if ( '..' === $seg ) {
					array_pop( $parts );
				} elseif ( '.' !== $seg ) {
					$parts[] = $seg;
				}
			}
			$path = implode( '/', $parts );
			if ( '' === $path || '/' !== $path[0] ) {
				$path = '/' . $path;
			}
			return $absolute . $path . ( isset( $rel['query'] ) ? '?' . $rel['query'] : '' );
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $t ) {
		return $t instanceof WP_Error;
	}
}

// хуки: ядро регистрирует обработчики REST и админки WordPress — вне WP они просто не вызываются
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['fz152_hooks'][ $tag ][ $prio ][] = array( $cb, $args );
		return true;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $tag, $cb, $prio = 10, $args = 1 ) {
		return add_filter( $tag, $cb, $prio, $args );
	}
}

if ( ! function_exists( 'remove_all_filters' ) ) {
	function remove_all_filters( $tag ) {
		unset( $GLOBALS['fz152_hooks'][ $tag ] );
		return true;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value, ...$rest ) {
		$hooks = $GLOBALS['fz152_hooks'][ $tag ] ?? array();
		ksort( $hooks );
		foreach ( $hooks as $list ) {
			foreach ( $list as $h ) {
				$value = call_user_func_array( $h[0], array_slice( array_merge( array( $value ), $rest ), 0, max( 1, (int) $h[1] ) ) );
			}
		}
		return $value;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $tag, ...$args ) {
		$hooks = $GLOBALS['fz152_hooks'][ $tag ] ?? array();
		ksort( $hooks );
		foreach ( $hooks as $list ) {
			foreach ( $list as $h ) {
				call_user_func_array( $h[0], array_slice( $args, 0, (int) $h[1] ) );
			}
		}
	}
}

// настройки и временные данные
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		$pre = apply_filters( 'pre_option_' . $name, false );
		if ( false !== $pre ) {
			return $pre;
		}
		$opts = fz152_cfg( 'options' );
		if ( array_key_exists( $name, $opts ) ) {
			return $opts[ $name ];
		}
		$v = fz152_store_get( 'opt_' . $name );
		return null === $v ? $default : $v;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value, $autoload = null ) {
		return fz152_store_set( 'opt_' . $name, $value );
	}
}

if ( ! function_exists( 'add_option' ) ) {
	function add_option( $name, $value = '', $dep = '', $autoload = null ) {
		return null === fz152_store_get( 'opt_' . $name ) ? fz152_store_set( 'opt_' . $name, $value ) : false;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $name ) {
		return fz152_store_delete( 'opt_' . $name );
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $name ) {
		$v = fz152_store_get( 'tr_' . $name );
		return null === $v ? false : $v;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $name, $value, $ttl = 0 ) {
		return fz152_store_set( 'tr_' . $name, $value, $ttl );
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $name ) {
		return fz152_store_delete( 'tr_' . $name );
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete(  ) {
		return true;
	}
}

// даты
if ( ! function_exists( 'wp_timezone' ) ) {
	function wp_timezone(  ) {
		return new DateTimeZone( fz152_cfg( 'timezone' ) );
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $ts = null, $tz = null ) {
		$d = new DateTime( '@' . ( null === $ts ? time() : (int) $ts ) );
		$d->setTimezone( $tz ? $tz : wp_timezone() );
		return $d->format( $format );
	}
}

if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type ) {
		if ( 'timestamp' === $type || 'U' === $type ) {
			return time();
		}
		return wp_date( 'mysql' === $type ? 'Y-m-d H:i:s' : $type );
	}
}

// строки и данные
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options | JSON_INVALID_UTF8_SUBSTITUTE, $depth );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $v ) {
		return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v );
	}
}

if ( ! function_exists( 'wp_slash' ) ) {
	function wp_slash( $v ) {
		return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v );
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s, $breaks = false ) {
		$s = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s );
		$s = strip_tags( $s );
		return trim( $breaks ? preg_replace( '/[\r\n\t ]+/', ' ', $s ) : $s );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $s ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( (string) $s ) ) );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $k ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $u ) {
		return preg_match( '~^(https?:)?//~i', (string) $u ) ? str_replace( array( ' ', '"', "'", '<', '>' ), array( '%20', '%22', '%27', '%3C', '%3E' ), (string) $u ) : '';
	}
}

if ( ! function_exists( 'absint' ) ) {
	function absint( $n ) {
		return abs( (int) $n );
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $s ) {
		return rtrim( (string) $s, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $s ) {
		return rtrim( (string) $s, '/\\' );
	}
}

if ( ! function_exists( 'wp_list_pluck' ) ) {
	function wp_list_pluck( $list, $field, $index = null ) {
		$out = array();
		foreach ( (array) $list as $k => $v ) {
			$v = (array) $v;
			if ( null === $index ) {
				$out[ $k ] = $v[ $field ] ?? null;
			} else {
				$out[ $v[ $index ] ?? $k ] = $v[ $field ] ?? null;
			}
		}
		return $out;
	}
}

if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $len = 12, $special = true, $extra = false ) {
		$abc = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789' . ( $special ? '!@#$%^&*()' : '' );
		$s   = '';
		for ( $i = 0; $i < $len; $i++ ) {
			$s .= $abc[ random_int( 0, strlen( $abc ) - 1 ) ];
		}
		return $s;
	}
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4(  ) {
		$b    = random_bytes( 16 );
		$b[6] = chr( ord( $b[6] ) & 0x0f | 0x40 );
		$b[8] = chr( ord( $b[8] ) & 0x3f | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
	}
}

// HTTP: запросы к API ИИ (страницы сайтов ядро скачивает само через curl — sg_fetch)
if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( $url, $args = array() ) {
		$args    += array( 'method' => 'GET', 'timeout' => 5, 'headers' => array(), 'body' => null, 'sslcertificates' => '', 'sslverify' => true );
		$headers = array();
		foreach ( (array) $args['headers'] as $k => $v ) {
			$headers[] = $k . ': ' . $v;
		}
		$resp_headers = array();
		$ch           = curl_init( $url );
		$opts         = array(
			CURLOPT_CUSTOMREQUEST  => strtoupper( $args['method'] ),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => (int) $args['timeout'],
			CURLOPT_CONNECTTIMEOUT => min( 30, (int) $args['timeout'] ),
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_SSL_VERIFYPEER => (bool) $args['sslverify'],
			CURLOPT_SSL_VERIFYHOST => $args['sslverify'] ? 2 : 0,
			CURLOPT_HEADERFUNCTION => function ( $ch, $line ) use ( &$resp_headers ) {
				$p = explode( ':', $line, 2 );
				if ( 2 === count( $p ) ) {
					$resp_headers[ strtolower( trim( $p[0] ) ) ] = trim( $p[1] );
				}
				return strlen( $line );
			},
		);
		if ( null !== $args['body'] ) {
			$opts[ CURLOPT_POSTFIELDS ] = is_array( $args['body'] ) ? http_build_query( $args['body'] ) : (string) $args['body'];
		}
		if ( $args['sslcertificates'] && is_readable( $args['sslcertificates'] ) ) {
			$opts[ CURLOPT_CAINFO ] = $args['sslcertificates'];
		}
		curl_setopt_array( $ch, $opts );
		$body = curl_exec( $ch );
		if ( false === $body ) {
			$err = curl_error( $ch );
			//curl_close( $ch );
			return new WP_Error( 'http_request_failed', $err );
		}
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		//curl_close( $ch );
		return array( 'headers' => $resp_headers, 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array() );
	}
}

if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args = array() ) {
		return wp_remote_request( $url, array( 'method' => 'POST' ) + $args );
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		return wp_remote_request( $url, array( 'method' => 'GET' ) + $args );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $r ) {
		return is_array( $r ) ? (string) $r['body'] : '';
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $r ) {
		return is_array( $r ) ? (int) $r['response']['code'] : '';
	}
}

if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( $r, $name ) {
		return is_array( $r ) ? (string) ( $r['headers'][ strtolower( $name ) ] ?? '' ) : '';
	}
}

// функции темы, которые ядро вызывает для журнала и текстов
if ( ! function_exists( 'fz_rlog_step' ) ) {
	function fz_rlog_step( $msg, $status = '', $id = '' ) {
		$log = fz152_cfg( 'logger' );
		if ( $log ) {
			call_user_func( $log, (string) $msg );
		}
	}
}

if ( ! function_exists( 'fz_t' ) ) {
	function fz_t( $key, $default, $label = '' ) {
		return $default;
	}
}

if ( ! function_exists( 'fz_te' ) ) {
	function fz_te( $key, $default, $label = '' ) {
		echo esc_html( $default );
	}
}

if ( ! function_exists( 'fz_status_labels' ) ) {
	function fz_status_labels(  ) {
		return array( 'ok' => 'Хорошо', 'warn' => 'Есть риски', 'fail' => 'Критично', 'manual' => 'Проверить вручную' );
	}
}

if ( ! function_exists( 'fz_tbank_ca_bundle' ) ) {
	function fz_tbank_ca_bundle(  ) {
		// Системные корневые сертификаты + корневой Минцифры (на нём серверы GigaChat)
		$root = __DIR__ . '/certs/russian-trusted-root-ca.pem';
		$file = fz152_cfg( 'storage_dir' ) . '/ca-bundle-' . md5_file( $root ) . '.pem';
		if ( is_readable( $file ) ) {
			return $file;
		}
		$sys = '';
		foreach ( array( ini_get( 'curl.cainfo' ), ini_get( 'openssl.cafile' ), function_exists( 'openssl_get_cert_locations' ) ? openssl_get_cert_locations()['default_cert_file'] : '', '/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/cert.pem' ) as $c ) {
			if ( $c && is_readable( $c ) ) {
				$sys = (string) file_get_contents( $c );
				break;
			}
		}
		return false !== @file_put_contents( $file, $sys . "\n" . file_get_contents( $root ) ) ? $file : $root;
	}
}


defined( 'SG_VERSION' ) || define( 'SG_VERSION', 'core' ); // в User-Agent запросов к GigaChat

require_once __DIR__ . '/load.php';
