<?php
/**
 * Платные автоматические проверки для подписчиков.
 * Расширяют бесплатные экспресс-проверки: безопасность — до ~40 пунктов, 152-ФЗ — до ~17.
 * Все запросы пассивные: GET с ограничением объёма ответа, по одному запросу на путь.
 */

defined( 'ABSPATH' ) || defined( 'FZ152_CORE' ) || exit;

/** GET без исключений: [status, headers, body, final_url] или null. */
function fz_try_fetch( $url, $max = 4096, $headers = array() ) {
	try {
		list( $final, $st, $h, , $body ) = sg_fetch( $url, false, $max, $headers );
		return array( $st, $h, $body, $final );
	} catch ( Exception $e ) {
		return null;
	}
}

function fz_base_url( $host ) {
	$r = fz_try_fetch( "https://$host/", 256 );
	return ( $r && $r[0] > 0 ) ? "https://$host" : "http://$host";
}

// ---------------------------------------------------------------- безопасность

function fz_sec_check_files( $base ) {
	// путь => [название, признак реального содержимого (regex) или null, критичность]
	$paths = array(
		'/.env'               => array( 'Файл .env с настройками', '/^[A-Z0-9_]+\s*=/m', 'fail' ),
		'/.git/HEAD'          => array( 'Репозиторий .git', '/^ref:\s|^[0-9a-f]{40}/m', 'fail' ),
		'/.git/config'        => array( 'Настройки .git', '/\[core\]/', 'fail' ),
		'/.svn/entries'       => array( 'Репозиторий .svn', '/\A\d+\s*\R\s*\R?dir\b/', 'fail' ),
		'/.DS_Store'          => array( 'Файл .DS_Store', '/Bud1/', 'warn' ),
		'/backup.zip'         => array( 'Архив backup.zip', '/^PK/', 'fail' ),
		'/backup.tar.gz'      => array( 'Архив backup.tar.gz', "/^\x1f\x8b/", 'fail' ),
		'/db.sql'             => array( 'Дамп базы db.sql', '/(CREATE TABLE|INSERT INTO)/i', 'fail' ),
		'/dump.sql'           => array( 'Дамп базы dump.sql', '/(CREATE TABLE|INSERT INTO)/i', 'fail' ),
		'/config.php.bak'     => array( 'Бэкап config.php.bak', '/<\?php|define\(/', 'fail' ),
		'/wp-config.php.bak'  => array( 'Бэкап wp-config.php.bak', '/DB_PASSWORD/', 'fail' ),
		'/wp-config.php~'     => array( 'Копия wp-config.php~', '/DB_PASSWORD/', 'fail' ),
		'/phpinfo.php'        => array( 'Страница phpinfo.php', '/phpinfo\(\)|PHP Version/i', 'fail' ),
		'/info.php'           => array( 'Страница info.php', '/phpinfo\(\)|PHP Version/i', 'fail' ),
		'/server-status'      => array( 'Статус Apache server-status', '/Apache Server Status/i', 'warn' ),
	);
	$items = array();
	$worst = 'ok';
	foreach ( $paths as $path => $p ) {
		$r = fz_try_fetch( $base . $path, 4096 );
		// Страницы-заглушки «не найдено» с кодом 200 отсекаем: служебные файлы не начинаются с HTML
		$html_page = preg_match( '/^\s*<(!doctype|html|head|body)/i', $r ? $r[2] : '' );
		$is_page   = in_array( $path, array( '/phpinfo.php', '/info.php', '/server-status' ), true );
		if ( $r && 200 === $r[0] && preg_match( $p[1], $r[2] ) && ( $is_page || ! $html_page ) ) {
			$items[] = sg_item( false, $p[0] . ' открыт: ' . $path );
			$worst   = ( 'fail' === $p[2] || 'fail' === $worst ) ? 'fail' : 'warn';
		}
	}
	if ( ! $items ) {
		$items[] = sg_item( true, 'Проверено ' . count( $paths ) . ' путей — служебные файлы и бэкапы недоступны' );
	}
	return sg_result( 'files', 'Открытые служебные файлы и бэкапы', $worst,
		'ok' === $worst ? 'Служебные файлы закрыты' : 'В открытом доступе лежат файлы, через которые можно получить пароли или данные', $items,
		'Удалите файлы из публичной папки сайта или запретите доступ: location ~ /\. { deny all; } (nginx), RedirectMatch 404 /\..* (Apache).' );
}

function fz_sec_check_wellknown( $base ) {
	$items = array();
	$r     = fz_try_fetch( $base . '/.well-known/security.txt', 4096 );
	$has   = $r && 200 === $r[0] && preg_match( '/^Contact:/mi', $r[2] );
	$items[] = sg_item( $has ? true : null, $has ? 'Есть security.txt с контактом для сообщений об уязвимостях' : 'Нет /.well-known/security.txt — исследователям некуда сообщать об уязвимостях' );
	$hidden = array();
	$r      = fz_try_fetch( $base . '/robots.txt', 20000 );
	if ( $r && 200 === $r[0] && preg_match_all( '/^Disallow:\s*(\S*(admin|panel|backup|private|secret|manager|cpanel|bitrix\/admin)\S*)/mi', $r[2], $m ) ) {
		$hidden = array_slice( array_unique( $m[1] ), 0, 5 );
	}
	if ( $hidden ) {
		$items[] = sg_item( false, 'robots.txt подсказывает служебные разделы: ' . implode( ', ', $hidden ) );
	}
	return sg_result( 'wellknown', 'security.txt и robots.txt', $hidden ? 'warn' : 'ok',
		$hidden ? 'robots.txt раскрывает адреса служебных разделов' : 'Публичные служебные файлы в порядке', $items,
		'Добавьте /.well-known/security.txt с Contact: и не перечисляйте адреса админок в robots.txt.' );
}

function fz_sec_check_admin( $base, $pd = false ) {
	$items = array();
	$worst = 'ok';
	$panels = array(
		'/phpmyadmin/' => array( 'Панель phpMyAdmin', '/phpMyAdmin/i', 'fail', 'db', 'доступна' ),
		'/pma/'        => array( 'Панель phpMyAdmin', '/phpMyAdmin/i', 'fail', 'db', 'доступна' ),
		'/adminer.php' => array( 'Панель Adminer', '/Adminer/i', 'fail', 'db', 'доступна' ),
		'/wp-login.php' => array( 'Вход в WordPress', '/user_login|wp-submit/i', 'warn', 'wp', 'доступен' ),
		'/administrator/' => array( 'Админка Joomla', '/joomla|mod-login/i', 'warn', 'cms', 'доступна' ),
		'/bitrix/admin/'  => array( 'Админка 1С-Битрикс', '/bitrix/i', 'warn', 'cms', 'доступна' ),
	);
	$kinds = array();
	$open  = array();
	foreach ( $panels as $path => $p ) {
		$r = fz_try_fetch( $base . $path, 20000 );
		if ( $r && 200 === $r[0] && preg_match( $p[1], $r[2] ) ) {
			$items[] = sg_item( false, $p[0] . ' ' . $p[4] . ' всем: ' . $path );
			$worst   = ( 'fail' === $p[2] || 'fail' === $worst ) ? 'fail' : 'warn';
			$kinds[ $p[3] ] = true;
			$open[] = $path;
		}
	}
	foreach ( array( '/wp-content/uploads/', '/uploads/', '/upload/', '/files/' ) as $dir ) {
		$r = fz_try_fetch( $base . $dir, 20000 );
		if ( $r && 200 === $r[0] && preg_match( '/<title>Index of|Directory listing for/i', $r[2] ) ) {
			$items[] = sg_item( false, 'Включён листинг каталога: ' . $dir . ' — видны все загруженные файлы' );
			$worst   = 'fail';
			$kinds['listing'] = true;
			$open[]  = $dir;
		}
	}
	if ( ! $items ) {
		$items[] = sg_item( true, 'Админ-панели баз данных закрыты, листинг каталогов выключен' );
	}
	$tips = array();
	if ( isset( $kinds['db'] ) ) {
		$tips[] = 'Уберите phpMyAdmin/Adminer из публичного доступа или закройте их по IP.';
	}
	if ( isset( $kinds['wp'] ) ) {
		$tips[] = 'Закройте /wp-login.php и /wp-admin/ по IP или дополнительным паролем (basic auth), включите двухфакторную аутентификацию и ограничение попыток входа.';
	} elseif ( isset( $kinds['cms'] ) ) {
		$tips[] = 'Закройте вход в админку (' . implode( ', ', array_diff( $open, array( '/phpmyadmin/', '/pma/', '/adminer.php' ) ) ) . ') по IP или дополнительным паролем и включите двухфакторную аутентификацию.';
	}
	if ( isset( $kinds['listing'] ) ) {
		$tips[] = 'Выключите листинг каталогов: Options -Indexes (Apache) или autoindex off (nginx).';
	}
	if ( $pd && $tips ) {
		$tips[] = 'Это мера защиты по ст. 19 152-ФЗ: доступ к системе с персональными данными должен быть ограничен.';
	}
	$res = sg_result( 'admin', $pd ? 'Доступ к админке сайта' : 'Админки и листинг каталогов', $worst,
		'ok' === $worst ? 'Админки и каталоги закрыты' : 'Найдены открытые админки или списки файлов', $items,
		implode( ' ', $tips ) );
	$res['flags'] = array_keys( $kinds );
	$res['open']  = $open;
	return $res;
}

function fz_sec_check_cors( $base ) {
	$items = array();
	$worst = 'ok';
	foreach ( array( '/', '/wp-json/', '/api/' ) as $path ) {
		$r = fz_try_fetch( $base . $path, 2048, array( 'Origin: https://evil.example' ) );
		if ( ! $r || $r[0] >= 400 ) {
			continue;
		}
		$acao  = sg_header( $r[1], 'Access-Control-Allow-Origin' );
		$creds = strtolower( (string) sg_header( $r[1], 'Access-Control-Allow-Credentials' ) ) === 'true';
		if ( 'https://evil.example' === $acao ) {
			$items[] = sg_item( false, "$path: сервер разрешает запросы с любого сайта (отражает Origin)" . ( $creds ? ' вместе с cookie' : '' ) );
			$worst   = $creds ? 'fail' : 'warn';
		} elseif ( '*' === $acao && $creds ) {
			$items[] = sg_item( false, "$path: Access-Control-Allow-Origin: * вместе с Allow-Credentials" );
			$worst   = 'fail';
		}
	}
	if ( ! $items ) {
		$items[] = sg_item( true, 'CORS не открывает данные посторонним сайтам' );
	}
	return sg_result( 'cors', 'Настройки CORS', $worst, 'ok' === $worst ? 'CORS настроен безопасно' : 'Чужие сайты могут читать ответы вашего сервера', $items,
		'Разрешайте в Access-Control-Allow-Origin только свои домены и не отражайте присланный Origin.' );
}

function fz_sec_check_page( $base, $html, $headers ) {
	$items = array();
	$worst = 'ok';
	$set   = function ( $level ) use ( &$worst ) {
		if ( 'fail' === $level || ( 'warn' === $level && 'ok' === $worst ) ) {
			$worst = $level;
		}
	};
	$host  = wp_parse_url( $base, PHP_URL_HOST );

	// Смешанный контент
	if ( 0 === strpos( $base, 'https://' ) && preg_match_all( '/<(?:script|img|iframe|link|source|video|audio)[^>]+(?:src|href)=["\'](http:\/\/[^"\']+)/i', $html, $m ) ) {
		$items[] = sg_item( false, 'Смешанный контент (ресурсы по http://): ' . count( $m[1] ) . ' шт., например ' . esc_url_raw( $m[1][0] ) );
		$set( 'warn' );
	}
	// Слабая CSP
	$csp = (string) sg_header( $headers, 'Content-Security-Policy' );
	if ( $csp && preg_match( "/'unsafe-inline'|'unsafe-eval'|script-src[^;]*\*/", $csp ) ) {
		$items[] = sg_item( false, "CSP ослаблена: unsafe-inline / unsafe-eval / * в script-src" );
		$set( 'warn' );
	}
	// Комментарии с внутренними данными
	if ( preg_match_all( '/<!--(.*?)-->/s', $html, $cm ) ) {
		foreach ( $cm[1] as $c ) {
			if ( preg_match( '/(password|passwd|пароль|api[_-]?key|secret|192\.168\.|10\.\d+\.\d+\.\d+|localhost|TODO|FIXME)/i', $c ) ) {
				$items[] = sg_item( false, 'В HTML-комментариях есть внутренние данные (пароли, адреса, заметки разработчиков)' );
				$set( 'warn' );
				break;
			}
		}
	}
	// Внешние скрипты без SRI
	$no_sri = array();
	if ( preg_match_all( '/<script\b[^>]*\bsrc=["\'](https?:)?\/\/([^\/"\']+)[^"\']*["\'][^>]*>/i', $html, $sm, PREG_SET_ORDER ) ) {
		foreach ( $sm as $tag ) {
			if ( strcasecmp( $tag[2], $host ) && ! preg_match( '/\bintegrity=/i', $tag[0] ) && ! preg_match( '/(yandex|mc\.yandex|smartcaptcha|vk\.com|mail\.ru)/i', $tag[2] ) ) {
				$no_sri[ $tag[2] ] = true;
			}
		}
	}
	if ( $no_sri ) {
		$items[] = sg_item( false, 'Скрипты со сторонних CDN без integrity (SRI): ' . implode( ', ', array_slice( array_keys( $no_sri ), 0, 4 ) ) );
		$set( 'warn' );
	}
	// Устаревшие библиотеки
	if ( preg_match( '/jquery[.-]?(\d+\.\d+(?:\.\d+)?)(?:\.min)?\.js|jquery\.min\.js\?ver=(\d+\.\d+(?:\.\d+)?)/i', $html, $jq ) ) {
		$v = $jq[1] ? $jq[1] : $jq[2];
		if ( version_compare( $v, '3.5.0', '<' ) ) {
			$items[] = sg_item( false, "jQuery $v — есть известные уязвимости XSS (CVE-2020-11022, CVE-2020-11023), обновите до 3.5+" );
			$set( 'warn' );
		}
	}
	if ( preg_match( '/bootstrap[.-]?(\d+\.\d+\.\d+)(?:\.min)?\.js|bootstrap(?:\.bundle)?\.min\.js\?ver=(\d+\.\d+\.\d+)/i', $html, $bs ) ) {
		$v = $bs[1] ? $bs[1] : $bs[2];
		if ( version_compare( $v, '3.4.1', '<' ) || ( version_compare( $v, '4.0.0', '>=' ) && version_compare( $v, '4.3.1', '<' ) ) ) {
			$items[] = sg_item( false, "Bootstrap $v — известная уязвимость XSS (CVE-2019-8331)" );
			$set( 'warn' );
		}
	}
	// Формы: пароль по http и признаки CSRF
	if ( preg_match_all( '/<form\b[^>]*>(.*?)<\/form>/is', $html, $fm, PREG_SET_ORDER ) ) {
		foreach ( $fm as $f ) {
			$is_login = preg_match( '/type=["\']password["\']/i', $f[1] );
			if ( $is_login && ( 0 === strpos( $base, 'http://' ) || preg_match( '/action=["\']http:\/\//i', $f[0] ) ) ) {
				$items[] = sg_item( false, 'Форма с паролем отправляется без шифрования (HTTP)' );
				$set( 'fail' );
			}
			if ( preg_match( '/method=["\']post["\']/i', $f[0] ) && ! preg_match( '/name=["\'][^"\']*(csrf|token|nonce|_wpnonce|authenticity)[^"\']*["\']/i', $f[1] ) && ! preg_match( '/type=["\']search["\']/i', $f[1] ) ) {
				$items[] = sg_item( null, 'POST-форма без видимого CSRF-токена — проверьте защиту на сервере' );
				break;
			}
		}
	}
	// Source maps
	if ( preg_match( '/sourceMappingURL=\S+\.map/i', $html ) ) {
		$items[] = sg_item( false, 'На странице подключены source maps — исходный код фронтенда доступен' );
		$set( 'warn' );
	}
	if ( ! $items ) {
		$items[] = sg_item( true, 'Смешанного контента, слабой CSP, утечек в комментариях и устаревших библиотек не найдено' );
	}
	return sg_result( 'page', 'Код страницы, скрипты и формы', $worst,
		'ok' === $worst ? 'Проблем в коде главной страницы не найдено' : 'В коде страницы есть уязвимые места', $items,
		'Переведите все ресурсы на https, обновите jQuery/Bootstrap, добавьте integrity к скриптам с CDN, уберите комментарии и source maps с рабочего сайта.' );
}

function fz_sec_check_mail( $host ) {
	$domain = preg_replace( '/^www\./', '', $host );
	$items  = array();
	$worst  = 'ok';
	$txt    = function ( $name ) {
		$out = array();
		foreach ( (array) @dns_get_record( $name, DNS_TXT ) as $r ) {
			$out[] = isset( $r['txt'] ) ? $r['txt'] : implode( '', (array) ( $r['entries'] ?? array() ) );
		}
		return $out;
	};
	$spf = array_filter( $txt( $domain ), function ( $t ) { return 0 === stripos( $t, 'v=spf1' ); } );
	if ( ! $spf ) {
		$items[] = sg_item( false, "SPF не настроен для $domain" );
		$worst   = 'fail';
	} else {
		$spf     = reset( $spf );
		$weak    = preg_match( '/\+all/i', $spf );
		$items[] = sg_item( ! $weak, 'SPF: ' . mb_substr( $spf, 0, 120 ) . ( $weak ? ' — «+all» разрешает отправку всем' : '' ) );
		if ( $weak ) {
			$worst = 'fail';
		}
	}
	$dmarc = array_filter( $txt( '_dmarc.' . $domain ), function ( $t ) { return 0 === stripos( $t, 'v=DMARC1' ); } );
	if ( ! $dmarc ) {
		$items[] = sg_item( false, 'DMARC не настроен' );
		$worst   = 'fail';
	} else {
		$d       = reset( $dmarc );
		$none    = preg_match( '/p=none/i', $d );
		$items[] = sg_item( ! $none, 'DMARC: ' . mb_substr( $d, 0, 120 ) . ( $none ? ' — политика none только наблюдает, письма-подделки не отклоняются' : '' ) );
		if ( $none && 'ok' === $worst ) {
			$worst = 'warn';
		}
	}
	$dkim = '';
	foreach ( array( 'default', 'mail', 'dkim', 'google', 'selector1', 'selector2', 'k1', 'yandex', 'mx', 'smtp' ) as $sel ) {
		foreach ( $txt( "$sel._domainkey.$domain" ) as $t ) {
			if ( false !== stripos( $t, 'p=' ) ) {
				$dkim = $sel;
				break 2;
			}
		}
	}
	$items[] = sg_item( $dkim ? true : null, $dkim ? "DKIM найден (селектор $dkim)" : 'DKIM не найден по распространённым селекторам — проверьте у почтового провайдера' );
	return sg_result( 'mail', 'Почта домена: SPF, DKIM, DMARC', $worst,
		'ok' === $worst ? 'Почтовые записи настроены' : 'От имени вашего домена можно рассылать фишинг', $items,
		'Добавьте TXT-записи: SPF (v=spf1 include:… -all), DMARC (v=DMARC1; p=quarantine; rua=mailto:…) и включите DKIM у почтового провайдера.' );
}

/** Полная автоматическая проверка безопасности. */
function fz_run_security_full( $host ) {
	$report = sg_run_audit( $host ); // 5 базовых проверок
	$base   = fz_base_url( $host );
	$home   = fz_try_fetch( $base . '/', 1048576 );
	$html   = $home ? $home[2] : '';
	$hdrs   = $home ? $home[1] : array();
	$report['checks'][] = fz_sec_check_files( $base );
	$report['checks'][] = fz_sec_check_admin( $base );
	$report['checks'][] = fz_sec_check_wellknown( $base );
	$report['checks'][] = fz_sec_check_cors( $base );
	$report['checks'][] = fz_sec_check_page( $base, $html, $hdrs );
	$report['checks'][] = fz_sec_check_mail( $host );
	return fz_score_report( $report );
}

function fz_score_report( $report ) {
	$points = array( 'ok' => 2, 'warn' => 1, 'fail' => 0 );
	$sum    = 0;
	$cnt    = 0;
	$groups = array( 'consent' => 'forms', 'inner' => 'forms' ); // согласие в формах на главной и внутренних — один пункт
	$worst  = array();
	foreach ( $report['checks'] as $c ) {
		if ( ! isset( $points[ $c['status'] ] ) ) { // «проверить вручную» в оценку не входит
			continue;
		}
		$g = $groups[ $c['id'] ?? '' ] ?? '';
		if ( $g ) {
			$worst[ $g ] = isset( $worst[ $g ] ) ? min( $worst[ $g ], $points[ $c['status'] ] ) : $points[ $c['status'] ];
			continue;
		}
		$sum += $points[ $c['status'] ];
		$cnt++;
	}
	foreach ( $worst as $v ) {
		$sum += $v;
		$cnt++;
	}
	$report['score'] = (int) round( 100 * $sum / ( 2 * max( 1, $cnt ) ) );
	return $report;
}

// ---------------------------------------------------------------- 152-ФЗ

/** Внутренние страницы, где обычно есть формы: контакты, заказ, регистрация. */
function fz_pd_find_pages( DOMDocument $dom, $base ) {
	$host  = wp_parse_url( $base, PHP_URL_HOST );
	$found = array();
	foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
		$href = WP_Http::make_absolute_url( $a->getAttribute( 'href' ), $base . '/' );
		$sig  = mb_strtolower( $a->textContent . ' ' . $href );
		if ( wp_parse_url( $href, PHP_URL_HOST ) !== $host || preg_match( '/\.(pdf|jpg|png|zip|docx?)$/i', $href ) ) {
			continue;
		}
		if ( preg_match( '/контакт|contact|kontakt|обратн|callback|feedback|заказ|order|zakaz|корзин|cart|basket|регистрац|register|signup|запис|zapis|заявк|zayavk|оформ|ваканс|vacanc|career|резюме|расч[её]т|калькул|calc|реквизит|rekviz|о компании|company|about/u', $sig ) ) {
			$found[ strtok( $href, '#' ) ] = true;
		}
		if ( count( $found ) >= 8 ) {
			break;
		}
	}
	return array_keys( $found );
}

function fz_pd_check_policy_content( $policy, $text, $ctx ) {
	if ( ! $policy ) {
		return sg_result( 'policy_content', 'Содержание политики', 'fail', 'Политика не найдена', array( sg_item( false, 'Нет ссылки на политику обработки персональных данных' ) ),
			'Опубликуйте политику — готовый текст под ваш сайт есть в разделе «Документы» отчёта.' );
	}
	if ( '' === $text ) {
		return sg_result( 'policy_content', 'Содержание политики', 'fail', 'Страница политики не открывается', array( sg_item( false, $policy ) ), 'Проверьте ссылку на политику.' );
	}
	if ( 'consent' === sg_pd_doc_kind( $text ) ) {
		return array( 'flags' => array( 'missing' => 9, 'issues' => 0 ) ) + sg_result( 'policy_content', 'Содержание политики', 'fail', 'Политики нет: вместо неё опубликован текст согласия',
			array( sg_item( false, 'Документ по ссылке — согласие на обработку, а не политика: в нём нет целей, правовых оснований, сроков, прав субъекта и мер защиты в объёме ст. 18.1' ) ),
			'Опубликуйте полноценную политику — готовый текст под ваш сайт есть в разделе «Документы».' );
	}
	$low = mb_strtolower( $text );
	$req = array(
		'Указан оператор и его ИНН/ОГРН'            => '/инн|огрн/u',
		'Указаны цели обработки'                    => '/цел[ьи]/u',
		'Перечислены обрабатываемые данные'         => '/(e-?mail|почт|телефон|имя)/u',
		'Указаны сроки хранения'                    => '/срок/u',
		'Описаны права субъекта'                    => '/прав[ао]? (субъект|пользовател)|вправе|(субъект|пользовател)[а-я]*(?: персональных данных)? (?:имеют|имеет) прав/u',
		'Описан порядок отзыва согласия'            => '/отзыв|отозвать/u',
		'Упомянуты cookie'                          => '/cookie|куки/u',
		'Указано, передаются ли данные за рубеж'    => '/трансгранич/u',
		'Указано место хранения (локализация в РФ)' => '/территори[ия] российской|на территории рф|в российской федерации/u',
	);
	$items   = array();
	$missing = 0;
	foreach ( $req as $label => $re ) {
		if ( ! preg_match( $re, $low ) ) {
			$missing++;
			$items[] = sg_item( false, 'Нет раздела: ' . mb_strtolower( mb_substr( $label, 0, 1 ) ) . mb_substr( $label, 1 ) );
		}
	}
	if ( ! $missing ) {
		$items[] = sg_item( true, 'Обязательные разделы на месте: оператор, цели, состав данных, сроки, права, отзыв согласия, cookie, трансграничная передача, локализация' );
	}
	// Сверка текста с тем, что на самом деле происходит на сайте
	$issues  = fz_pd_policy_issues( $text, $ctx );
	$items   = array_merge( $items, $issues );
	$bad     = $missing + count( $issues );
	$st      = 0 === $bad ? 'ok' : ( $missing <= 2 ? 'warn' : 'fail' );
	if ( 0 === $bad ) {
		$sum = 'Политика содержит обязательные разделы и соответствует сайту';
	} elseif ( ! $missing ) {
		$sum = 'Обязательные разделы есть, но текст не соответствует сайту';
	} else {
		$sum = "Не хватает разделов: $missing" . ( $issues ? ', есть расхождения с сайтом' : '' );
	}
	return array( 'flags' => array( 'missing' => $missing, 'issues' => count( $issues ) ) ) + sg_result( 'policy_content', 'Содержание политики', $st, $sum, $items,
		$issues && ! $missing ? 'Приведите политику в соответствие с сайтом: опишите все подключённые сервисы и то, как они на самом деле загружаются. Исправленный текст — в разделе «Документы».'
			: 'Дополните политику недостающими разделами — актуальный текст под ваш сайт сформирован в разделе «Документы».' );
}

function fz_pd_check_inner_pages( $pages ) {
	$items = array();
	$worst = 'ok';
	$seen  = 0;
	$forms = 0;
	foreach ( $pages as $url ) {
		$r = fz_pd_page( $url );
		if ( ! $r || 200 !== $r[0] ) {
			continue;
		}
		$seen++;
		$dom   = sg_pd_load_dom( $r[2] );
		$path  = wp_parse_url( $url, PHP_URL_PATH ) ?: '/';
		$forms += $dom->getElementsByTagName( 'form' )->length;
		$c     = sg_pd_check_consent( $dom );
		$f     = sg_pd_check_foreign( $r[2] );
		$h     = sg_pd_check_https( $r[3], $dom );
		foreach ( array( $c, $f, $h ) as $chk ) {
			if ( 'ok' !== $chk['status'] ) {
				$items[] = sg_item( false, $path . ': ' . $chk['summary'] );
				$worst   = ( 'fail' === $chk['status'] || 'fail' === $worst ) ? 'fail' : 'warn';
			}
		}
	}
	if ( ! $seen ) {
		$items[] = sg_item( null, 'Внутренние страницы не найдены ни по ссылкам с главной, ни в карте сайта' );
	} elseif ( ! $items ) {
		$items[] = sg_item( true, "Проверено внутренних страниц: $seen, форм на них: $forms — нарушений нет" );
	} else {
		$items[] = sg_item( null, "Всего проверено внутренних страниц: $seen" );
	}
	return sg_result( 'inner', 'Формы на внутренних страницах', $worst,
		'ok' === $worst ? 'Внутренние страницы в порядке' : 'На внутренних страницах есть нарушения', $items,
		'Исправьте согласие, HTTPS и иностранные сервисы на каждой странице с формой.' );
}

/** Реестр Роскомнадзора закрыт капчей — пункт всегда для ручной проверки, но с готовой инструкцией. */
function fz_pd_check_rkn( $operator, $from_policy = false ) {
	$inn  = preg_replace( '/\D/', '', (string) ( $operator['inn'] ?? '' ) );
	$name = trim( (string) ( $operator['name'] ?? '' ) );
	$t    = 'Реестр операторов Роскомнадзора';
	if ( ! $inn ) {
		return sg_result( 'rkn', $t, 'manual', 'ИНН оператора не найден — проверьте запись в реестре вручную',
			array(
				sg_item( null, 'ИНН не указан в настройках сайта и не найден ни в политике, ни на страницах сайта (контакты, реквизиты, «О компании», подвал)' ),
				sg_item( null, 'Реестр на pd.rkn.gov.ru закрыт капчей, поэтому автоматически запись не проверяется' ),
			),
			'Укажите ИНН в настройках сайта в кабинете и найдите оператора в реестре на pd.rkn.gov.ru → «Реестр операторов». Если записи нет — подайте уведомление на Госуслугах.' );
	}
	$who = ( $name ? $name . ', ' : '' ) . 'ИНН ' . $inn;
	return sg_result( 'rkn', $t, 'manual', 'Запись в реестре автоматически не проверяется',
		array(
			sg_item( null, 'Оператор: ' . $who . ( is_string( $from_policy ) && 0 === strpos( $from_policy, 'site:' ) ? ' (реквизиты найдены на странице сайта ' . substr( $from_policy, 5 ) . ')' : ( $from_policy ? ' (реквизиты взяты из политики на сайте)' : '' ) ) ),
			sg_item( null, 'Реестр на pd.rkn.gov.ru закрыт капчей, поэтому запись нужно найти вручную' ),
		),
		'Найдите ' . $who . ' в реестре операторов на pd.rkn.gov.ru и сверьте сведения: цели, базы данных, трансграничную передачу, ответственного. Если записи нет — подайте уведомление; об изменениях сообщайте не позднее 15-го числа следующего месяца.' );
}

/**
 * Главная страница для проверки. Конструкторы (Tilda и др.) иногда отдают разные версии страницы:
 * в одной блоки со счётчиками есть, в другой нет. Если счётчиков не нашли, запрашиваем ещё раз
 * и берём версию, где их больше, — иначе отчёт пропустит нарушение.
 */
function fz_pd_fetch_home( $base ) {
	$count = function ( $r ) {
		$n = 0;
		foreach ( array_keys( sg_pd_trackers() ) as $needle ) {
			$n += ( $r && false !== stripos( $r[2], $needle ) ) ? 1 : 0;
		}
		return $n;
	};
	$a = fz_try_fetch( $base . '/', 2097152 );
	if ( ! $a || 200 !== $a[0] || $count( $a ) ) {
		return $a;
	}
	$b = fz_try_fetch( $base . '/', 2097152 );
	if ( $b && 200 === $b[0] && ( $count( $b ) > $count( $a ) || ( $count( $b ) === $count( $a ) && strlen( $b[2] ) > strlen( $a[2] ) ) ) ) {
		return $b;
	}
	return $a;
}

/**
 * Реквизиты оператора со страниц сайта: сначала «Реквизиты», «О компании», «Контакты», затем остальные (подвал).
 * Берём ИНН, который встречается на сайте чаще всего, — так не перепутаем с ИНН банка или подрядчика.
 */
function fz_pd_operator_from_pages( $pages_html ) {
	$order = array();
	foreach ( $pages_html as $path => $html ) {
		$order[ $path ] = preg_match( '/rekviz|реквизит|company|about|o-kompan|kontakt|contact/iu', urldecode( (string) $path ) ) ? 0 : 1;
	}
	asort( $order );
	$count = array();
	$best  = array();
	foreach ( array_keys( $order ) as $path ) {
		$op = fz_pd_operator_from_text( fz_pd_plain( $pages_html[ $path ] ) );
		if ( empty( $op['inn'] ) ) {
			continue;
		}
		$count[ $op['inn'] ] = ( $count[ $op['inn'] ] ?? 0 ) + ( 0 === $order[ $path ] ? 3 : 1 );
		if ( ! isset( $best[ $op['inn'] ] ) ) {
			$best[ $op['inn'] ] = $op + array( '_path' => $path );
		}
	}
	if ( ! $count ) {
		return array();
	}
	arsort( $count );
	$op = $best[ key( $count ) ];
	unset( $op['email'] ); // email со страницы контактов — не обязательно адрес для обращений по ПДн
	return $op;
}

/** Полная автоматическая проверка 152-ФЗ. Возвращает отчёт и данные для генерации документов. */
function fz_run_pd_full( $host, $operator ) {
	$base   = fz_base_url( $host );
	$home   = fz_pd_fetch_home( $base );
	$html   = $home ? $home[2] : '';
	function_exists( 'fz_rlog_step' ) && fz_rlog_step( $home ? sprintf( 'Главная %s: HTTP %d, %d КБ', $base, (int) $home[0], strlen( $html ) / 1024 ) : 'Главная ' . $base . ' не ответила' );
	$report = sg_run_pd152( $host, $home ? array( $home[3], $html ) : null ); // 5 базовых проверок по главной — по той же копии страницы
	$dom    = sg_pd_load_dom( $html ? $html : '<html></html>' );
	$states = fz_pd_tracker_states( $dom, $html );
	$foreign = array_fill_keys( array_keys( sg_pd_foreign_found( $html ) ), true );
	// Страницы: ссылки на контакты/заказ с главной + карта сайта
	$pages = array_values( array_unique( array_merge( fz_pd_find_pages( $dom, $base ), fz_pd_sitemap_pages( $base, 20 ) ) ) );
	$pages = array_slice( $pages, 0, 20 );
	$fields = fz_pd_detect_fields( $html );
	$pages_html = array( '/' => $html );
	$pages_failed = array();
	foreach ( $pages as $p ) {
		$r = fz_pd_page( $p );
		if ( $r && 200 === $r[0] ) {
			$fields = array_unique( array_merge( $fields, fz_pd_detect_fields( $r[2] ) ) );
			$pages_html[ wp_parse_url( $p, PHP_URL_PATH ) ?: '/' ] = $r[2];
		} else {
			$pages_failed[] = $p . ( $r ? ' (HTTP ' . $r[0] . ')' : ' (нет ответа)' );
		}
	}
	function_exists( 'fz_rlog_step' ) && fz_rlog_step( sprintf( 'Страницы сайта: загружено %d из %d', count( $pages_html ) - 1, count( $pages ) ) . ( $pages_failed ? ', не открылись: ' . implode( ', ', array_slice( $pages_failed, 0, 5 ) ) : '' ) );
	$telegram = fz_pd_check_telegram( $pages_html );

	// Политика: текст и реквизиты оператора
	$policy = fz_pd_policy_url( $dom, $base );
	$ptext  = '';
	if ( $policy ) {
		$pr    = fz_pd_page( $policy );
		$ptext = $pr && 200 === $pr[0] ? fz_pd_plain( $pr[2] ) : '';
	}
	$op_found = $ptext ? fz_pd_operator_from_text( $ptext ) : array();
	$op_where = $op_found ? 'policy' : '';
	if ( empty( $op_found['inn'] ) ) {
		$site_op = fz_pd_operator_from_pages( $pages_html );
		if ( ! empty( $site_op['inn'] ) ) {
			$op_found = array_merge( $site_op, array_filter( $op_found ) );
			$op_where = 'site:' . $site_op['_path'];
		}
		unset( $op_found['_path'] );
	}
	$op       = is_array( $operator ) ? $operator : array();
	$from_pol = false;
	foreach ( array( 'name', 'inn', 'ogrn' ) as $k ) {
		if ( '' === trim( (string) ( $op[ $k ] ?? '' ) ) && ! empty( $op_found[ $k ] ) ) {
			$op[ $k ] = $op_found[ $k ];
			if ( 'inn' === $k ) {
				$from_pol = $op_where ? $op_where : true; // 'policy' или 'site:/путь'
			}
		}
	}

	$immediate = array_keys( array_filter( $states, function ( $st ) { return 'immediate' === $st; } ) );
	$services  = array_merge( array_keys( $states ), fz_pd_extra_services( $html ), $telegram ? array( 'Telegram' ) : array() );

	// Формы на всех страницах и документ согласия
	$scan  = fz_pd_forms_scan( $pages_html, $base );
	$ctext = '';
	if ( $scan['consent_url'] ) {
		$cr    = fz_pd_page( $scan['consent_url'] );
		$ctext = $cr && 200 === $cr[0] ? fz_pd_plain( $cr[2] ) : '';
	}

	// Формы Битрикс24, документы согласия по всему сайту, сторонние скрипты, формулировки политики
	function_exists( 'fz_rlog_step' ) && fz_rlog_step( 'Политика и согласие загружены; проверяем формы Битрикс24, документы и скрипты' );
	list( $more, $b24, $b24_fields ) = fz_pd_extra_checks( $pages_html, $base, $policy, $ptext );
	if ( $b24_fields ) {
		$fields = array_values( array_unique( array_merge( $fields, $b24_fields ) ) );
	}
	$scan['forms'] += count( $b24 );
	$b24_consent = fz_pd_consent_from_b24( $b24 );
	if ( $b24_consent ) {
		foreach ( $report['checks'] as $i => $c ) {
			if ( 'consent' === $c['id'] && 'ok' === $c['status'] && 1 === count( $c['items'] ) && null === $c['items'][0]['ok'] ) {
				$report['checks'][ $i ] = $b24_consent; // «на главной нет форм» — а форма есть, просто встроена скриптом
			}
		}
	}

	$pub = fz_pd_check_publish( $dom, $base, $ptext );
	$pc_idx = count( $report['checks'] );
	$report['checks'][] = fz_pd_check_policy_content( $policy, $ptext, array( 'immediate' => $immediate, 'services' => $services, 'publish' => (bool) $pub ) );
	$report['checks'][] = fz_pd_check_inner_pages( $pages );
	$cross = fz_pd_check_crossborder( $ptext, array_keys( $foreign ), (bool) $telegram );
	$extra = array(
		fz_pd_check_consent_doc( $scan['consent_url'], $ctext, $services ),
		$telegram,
		$cross,
		fz_pd_check_third_party( $scan ),
		fz_pd_check_consent_version( $scan, $ctext ),
		fz_pd_check_ads( $scan ),
		fz_pd_check_rights( $ptext ),
		fz_pd_check_org( $ptext ),
	);
	foreach ( array_filter( array_merge( $extra, $more ) ) as $chk ) {
		$report['checks'][] = $chk;
	}
	$wv = fz_pd_check_webvisor( $html, $states );
	if ( $wv ) {
		$report['checks'][] = $wv;
	}
	if ( $pub ) {
		$report['checks'][] = $pub;
	}
	// Флаги cookie и служебные файлы — техническая безопасность, а не требования 152-ФЗ: они в отчёте «Безопасность»
	$admin = fz_sec_check_admin( $base, true );
	$report['checks'][] = $admin;
	$report['checks'][] = fz_pd_check_rkn( $op, $from_pol );
	$report = fz_score_report( $report );
	$report['operator'] = array_intersect_key( $op, array_flip( array( 'name', 'inn', 'ogrn' ) ) );
	$report['pagesChecked'] = count( $pages_html );
	$report['formsChecked'] = $scan['forms'];
	$report['detected'] = array(
		'fields'   => $fields,
		'trackers' => array_keys( $states ),
		'foreign'  => array_keys( $foreign ),
		'services' => array_values( array_unique( array_diff( $services, array_keys( $states ) ) ) ),
		'telegram' => (bool) $telegram,
		'pages'    => $pages,
		'operator' => $op_found,
		'countries' => (array) ( $cross['flags']['countries'] ?? array() ),
		'publish'  => (bool) $pub,
		'ads'      => ! empty( $scan['ads'] ),
		'policy_missing' => $ptext ? (int) ( $report['checks'][ $pc_idx ]['flags']['missing'] ?? 9 ) : -1,
	);
	// Исходные тексты для ИИ-анализа (inc/ai-review.php) — в сохранённый отчёт не попадают
	$report['_ai_src'] = array(
		'policy_url'  => (string) $policy,
		'policy'      => $ptext,
		'consent_url' => (string) $scan['consent_url'],
		'consent'     => $ctext,
		'home'        => $html ? fz_pd_plain( $html ) : '',
		'forms'       => function_exists( 'fz_ai_forms' ) ? fz_ai_forms( $pages_html ) : '',
	);
	// Режим «ИИ делает выводы» (inc/ai-verdict.php): все собранные факты для модели — в сохранённый отчёт не попадают
	if ( function_exists( 'fz_aiv_enabled' ) && fz_aiv_enabled() ) {
		$tg_pages = array();
		foreach ( $pages_html as $path => $ph ) {
			if ( fz_pd_telegram_signs( $ph ) ) {
				$tg_pages[] = $path;
			}
		}
		function_exists( 'fz_rlog_step' ) && fz_rlog_step( 'Собираем факты для модели (тексты страниц, всплывающие формы, серверы)' );
		$report['_facts'] = fz_aiv_collect( array(
			'base'           => $base,
			'final'          => $home ? (string) $home[3] : $base,
			'html'           => $html,
			'pages_html'     => $pages_html,
			'pages_failed'   => $pages_failed,
			'policy_url'     => (string) $policy,
			'ptext'          => $ptext,
			'consent_url'    => (string) $scan['consent_url'],
			'ctext'          => $ctext,
			'b24'            => $b24,
			'states'         => $states,
			'foreign'        => $foreign,
			'operator'       => array_intersect_key( $op, array_flip( array( 'name', 'inn', 'ogrn' ) ) ) + array_intersect_key( (array) $op_found, array_flip( array( 'address', 'email', 'phone' ) ) ),
			'op_where'       => (string) $op_where,
			'admin'          => $admin,
			'telegram_pages' => $tg_pages,
		) );
	}
	return $report;
}

/** Какие персональные данные собирают формы на странице. */
function fz_pd_detect_fields( $html ) {
	$map = array(
		'имя'                   => '/name=["\'][^"\']*(name|fio|имя)|autocomplete=["\'](given-|family-)?name/i',
		'номер телефона'        => '/type=["\']tel["\']|name=["\'][^"\']*(phone|tel)/i',
		'адрес электронной почты' => '/type=["\']email["\']|name=["\'][^"\']*mail/i',
		'адрес доставки'        => '/name=["\'][^"\']*(address|adres|city|street)/i',
		'текст сообщения'       => '/<textarea/i',
	);
	$out = array();
	foreach ( $map as $label => $re ) {
		if ( preg_match( $re, $html ) ) {
			$out[] = $label;
		}
	}
	return $out;
}
