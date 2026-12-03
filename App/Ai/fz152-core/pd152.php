<?php
/**
 * Бесплатная экспресс-проверка сайта на 152-ФЗ (5 параметров) по главной странице.
 * REST: POST /wp-json/fz152/v1/pd152  {"url": "example.ru"}
 *
 * Смотрим исходный HTML так, как его получает браузер до выполнения скриптов:
 * ссылки на политику, формы и чекбоксы согласия, cookie-баннер, счётчики и иностранные сервисы.
 */

defined( 'ABSPATH' ) || defined( 'FZ152_CORE' ) || exit;

/** Иностранные сервисы: шаблон в HTML => [название, критичность: fail — передача ПД, warn — риск]. */
function sg_pd_foreign_services() {
	return array(
		'google-analytics.com'          => array( 'Google Analytics', 'fail' ),
		'googletagmanager.com'          => array( 'Google Tag Manager / gtag.js', 'fail' ),
		'connect.facebook.net'          => array( 'Meta Pixel (Facebook)', 'fail' ),
		'analytics.tiktok.com'          => array( 'TikTok Pixel', 'fail' ),
		'static.hotjar.com'             => array( 'Hotjar', 'fail' ),
		'clarity.ms'                    => array( 'Microsoft Clarity', 'fail' ),
		'js.hs-scripts.com'             => array( 'HubSpot', 'fail' ),
		'widget.intercom.io'            => array( 'Intercom', 'fail' ),
		'embed.tawk.to'                 => array( 'Tawk.to', 'fail' ),
		'fonts.googleapis.com'          => array( 'Google Fonts', 'warn' ),
		'fonts.gstatic.com'             => array( 'Google Fonts', 'warn' ),
		'google.com/recaptcha'          => array( 'Google reCAPTCHA', 'warn' ),
		'gstatic.com/recaptcha'         => array( 'Google reCAPTCHA', 'warn' ),
		'recaptcha.net'                 => array( 'Google reCAPTCHA', 'warn' ),
		'youtube.com/embed'             => array( 'Видео YouTube', 'warn' ),
		'youtube-nocookie.com'          => array( 'Видео YouTube', 'warn' ),
		'maps.googleapis.com'           => array( 'Google Maps', 'warn' ),
		'google.com/maps/embed'         => array( 'Google Maps', 'warn' ),
		'ajax.googleapis.com'           => array( 'Библиотеки с серверов Google', 'warn' ),
	);
}

/** Счётчики и пиксели, которые должны загружаться только после согласия на cookie. */
function sg_pd_trackers() {
	return array(
		'mc.yandex.ru/metrika'  => 'Яндекс Метрика',
		'mc.yandex.ru/watch'    => 'Яндекс Метрика',
		'top-fwz1.mail.ru'      => 'Top.Mail.Ru',
		'vk.com/js/api/openapi' => 'Пиксель VK',
		'vk.ru/js/api/openapi'  => 'Пиксель VK',
		'googletagmanager.com'  => 'Google Tag Manager / gtag.js',
		'google-analytics.com'  => 'Google Analytics',
		'connect.facebook.net'  => 'Meta Pixel',
		'analytics.tiktok.com'  => 'TikTok Pixel',
		'static.hotjar.com'     => 'Hotjar',
		'clarity.ms'            => 'Microsoft Clarity',
		'cloud.roistat.com'     => 'Roistat',
		'mod.calltouch.ru'      => 'Calltouch',
		'calltouch.ru/mod'      => 'Calltouch',
		'app.comagic.ru'        => 'CoMagic / UIS',
		'app.uiscom.ru'         => 'CoMagic / UIS',
		'cdn.callibri.ru'       => 'Callibri',
		'vk.com/rtrg'           => 'Пиксель VK',
		'top-fwz1.mail.ru/js'   => 'Top.Mail.Ru',
		'crm/site_button/loader' => 'Виджет Битрикс24',
	);
}

function sg_pd_load_dom( $html ) {
	$dom = new DOMDocument();
	libxml_use_internal_errors( true );
	$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
	libxml_clear_errors();
	return $dom;
}

/** Скрипты, которые браузер выполнит сразу (а не отложенные блокировщиком cookie через type="text/plain"). */
function sg_pd_executable_scripts( DOMDocument $dom ) {
	$out = array();
	foreach ( $dom->getElementsByTagName( 'script' ) as $s ) {
		$type = strtolower( trim( $s->getAttribute( 'type' ) ) );
		if ( '' === $type || in_array( $type, array( 'text/javascript', 'application/javascript', 'module' ), true ) ) {
			$out[] = $s->getAttribute( 'src' ) . "\n" . $s->textContent;
		}
	}
	return $out;
}

/**
 * Ссылка на политику: [текст, адрес] или null.
 * Сначала явные «политика / конфиденциальность», затем «обработка персональных данных».
 * Ссылки на cookie-политику и документ согласия политикой не считаем. Страница на своём домене
 * важнее копии в Google Docs и т. п. (такие ссылки часто стоят в cookie-баннере конструктора).
 */
function sg_pd_find_policy_link( DOMDocument $dom, $base_url ) {
	$own  = preg_replace( '/^www\./', '', (string) wp_parse_url( $base_url, PHP_URL_HOST ) );
	$best = null;
	$rank = 99;
	foreach ( array( '/политик|конфиденциальн|privacy|policy/u', '/персональн|personal/u' ) as $pi => $pattern ) {
		foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
			$href = trim( $a->getAttribute( 'href' ) );
			if ( '' === $href || 0 === strpos( $href, '#' ) || preg_match( '/^(mailto|tel|javascript):/i', $href ) ) {
				continue;
			}
			$sig = mb_strtolower( trim( $a->textContent ) . ' ' . $href );
			if ( ! preg_match( $pattern, $sig ) || preg_match( '/cookie|куки|согласи|consent|soglasi/u', $sig ) ) {
				continue;
			}
			$url  = WP_Http::make_absolute_url( $href, rtrim( $base_url, '/' ) . '/' );
			$host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
			$r    = $pi + 2 * ( $host === $own ? 0 : ( preg_match( '/docs\.google|drive\.google|yadi\.sk|disk\.yandex|dropbox/', $host ) ? 2 : 1 ) );
			if ( $r < $rank ) {
				$rank = $r;
				$best = array( trim( $a->textContent ), $url );
			}
		}
	}
	return $best;
}

/**
 * Что за документ на самом деле: policy — политика, consent — текст согласия, other — ни то ни другое.
 * Не судим по названию ссылки: под «Политикой» на многих сайтах лежит шаблон согласия.
 */
function sg_pd_doc_kind( $text ) {
	$low     = mb_strtolower( (string) $text );
	$policy  = preg_match_all( '/настоящ[а-я]+ политик|политик[а-я]*[^.]{0,80}(разработан|определяет|устанавливает|действует в отношении|применяется)|правов[а-я]+ основани[а-я]* обработки|цел[иь] обработки персональных данных|права субъект[а-я]* персональных данных|категори[а-я]* (субъектов|персональных данных)/u', $low );
	$consent = preg_match_all( '/(подтверждаете|подтверждаю|даю|даёте|даете|выражаю|выражаете)\s+(сво[её]\s+|ваше\s+)?согласие|настоящим\s+(я\s+|вы\s+)?(даю|выражаю|подтверждаю|принимаю)|согласие на обработку персональных данных[^.]{0,40}(даётся|дается|действует)/u', $low );
	if ( $policy >= 2 || ( $policy && $policy >= $consent ) ) {
		return 'policy';
	}
	return $consent ? 'consent' : 'other';
}

/** Признак чужого шаблона в документе: фраза о деятельности, которая вряд ли относится к сайту. '' — не найдено. */
function sg_pd_doc_foreign_template( $text ) {
	if ( preg_match( '/[^.]{0,60}(продаж[а-я]* программного обеспечения|лицензи[а-я]* на программ|реселлер)[^.]{0,40}/iu', (string) $text, $m ) ) {
		return trim( $m[0] );
	}
	return '';
}

function sg_pd_check_policy( DOMDocument $dom, $base_url, $trackers ) {
	$advice = 'Опубликуйте политику обработки персональных данных и поставьте ссылку на неё в подвал и рядом с каждой формой.';
	$found  = sg_pd_find_policy_link( $dom, $base_url );
	if ( ! $found ) {
		return sg_result( 'policy', 'Политика обработки персональных данных', 'fail', 'Ссылка на политику не найдена на главной странице',
			array( sg_item( false, 'Нет ссылки с текстом «Политика конфиденциальности» или «Обработка персональных данных»' ) ), $advice );
	}
	$items = array( sg_item( true, 'Ссылка найдена: «' . mb_substr( $found[0], 0, 80 ) . '»' ) );

	// Открываем саму политику, если она на том же домене
	if ( wp_parse_url( $found[1], PHP_URL_HOST ) !== wp_parse_url( $base_url, PHP_URL_HOST ) ) {
		$items[] = sg_item( null, 'Политика размещена на другом домене — проверьте её вручную' );
		return sg_result( 'policy', 'Политика обработки персональных данных', 'warn', 'Политика опубликована на внешнем ресурсе', $items, $advice );
	}
	try {
		list( , $status, , , $body ) = sg_fetch( $found[1], false, 1048576 );
		if ( function_exists( 'fz_pdf_response' ) ) { // политика в PDF
			$body = fz_pdf_response( array( $status, array(), $body, $found[1] ), $found[1], 1048576 )[2];
		}
	} catch ( Exception $e ) {
		$status = 0;
		$body   = '';
	}
	if ( $status >= 400 || 0 === $status ) {
		$items[] = sg_item( false, 'Страница политики не открывается' . ( $status ? " (код $status)" : '' ) );
		return sg_result( 'policy', 'Политика обработки персональных данных', 'fail', 'Ссылка на политику ведёт на несуществующую страницу', $items, $advice );
	}
	$plain = function_exists( 'fz_pd_plain' ) ? fz_pd_plain( $body ) : wp_strip_all_tags( $body );
	$text  = mb_strtolower( $plain );
	if ( 'consent' === sg_pd_doc_kind( $plain ) ) {
		$items[] = sg_item( false, 'По ссылке открывается не политика, а текст согласия на обработку персональных данных — политики на сайте фактически нет' );
		$tpl = sg_pd_doc_foreign_template( $plain );
		if ( $tpl ) {
			$items[] = sg_item( false, 'Текст похож на чужой шаблон: «…' . mb_substr( $tpl, 0, 140 ) . '…»' );
		}
		return sg_result( 'policy', 'Политика обработки персональных данных', 'fail', 'Политика не опубликована: по ссылке «' . mb_substr( $found[0], 0, 60 ) . '» лежит другой документ', $items,
			'Опубликуйте отдельную политику обработки персональных данных (ст. 18.1 152-ФЗ), а текст согласия оставьте отдельным документом для галочек в формах. Готовый текст политики под ваш сайт — в разделе «Документы».' );
	}
	$issue = false;
	if ( ! preg_match( '/cookie|куки/u', $text ) ) {
		$items[] = sg_item( false, 'Политика не упоминает cookie' );
		$issue   = true;
	}
	if ( ! preg_match( '/срок/u', $text ) ) {
		$items[] = sg_item( false, 'В политике не указаны сроки хранения данных' );
		$issue   = true;
	}
	if ( in_array( 'Яндекс Метрика', $trackers, true ) && ! preg_match( '/метрик/u', $text ) ) {
		$items[] = sg_item( false, 'На сайте стоит Яндекс Метрика, но политика её не упоминает' );
		$issue   = true;
	}
	if ( ! $issue ) {
		$items[] = sg_item( true, 'Политика открывается и упоминает cookie и сроки хранения' );
	}
	return sg_result( 'policy', 'Политика обработки персональных данных', $issue ? 'warn' : 'ok',
		$issue ? 'Политика опубликована, но не соответствует сайту полностью' : 'Политика опубликована и доступна', $items,
		'Опишите в политике все поля форм, cookie, счётчики и сроки хранения данных.' );
}

/** Понятное имя формы: кнопка или заголовок и собираемые поля — чтобы владелец нашёл её на странице. */
function sg_pd_form_label( DOMXPath $xp, DOMElement $f, $n ) {
	$btn = '';
	foreach ( $xp->query( './/button|.//input[@type="submit"]', $f ) as $b ) {
		$btn = trim( preg_replace( '/\s+/u', ' ', 'input' === $b->nodeName ? $b->getAttribute( 'value' ) : $b->textContent ) );
		if ( '' !== $btn ) {
			break;
		}
	}
	if ( '' === $btn ) {
		foreach ( $xp->query( './/*[self::h2 or self::h3 or self::h4 or self::legend or contains(@class,"title")]', $f ) as $h ) {
			$btn = trim( preg_replace( '/\s+/u', ' ', $h->textContent ) );
			if ( '' !== $btn ) {
				break;
			}
		}
	}
	$map    = array( '/mail/' => 'email', '/tel|phone/' => 'телефон', '/fio|name|имя/u' => 'имя', '/address|adres|city|street/' => 'адрес', '/comment|message|text|вопрос/u' => 'сообщение', '/file|resume|cv/' => 'файл' );
	$fields = array();
	foreach ( $xp->query( './/input|.//textarea', $f ) as $in ) {
		$type = strtolower( $in->getAttribute( 'type' ) );
		if ( in_array( $type, array( 'hidden', 'submit', 'button', 'checkbox', 'radio' ), true ) ) {
			continue;
		}
		$sig = mb_strtolower( $type . ' ' . $in->getAttribute( 'name' ) . ' ' . $in->getAttribute( 'placeholder' ) . ' ' . ( 'textarea' === $in->nodeName ? 'message' : '' ) );
		foreach ( $map as $re => $lbl ) {
			if ( preg_match( $re, $sig ) ) {
				$fields[ $lbl ] = true;
				break;
			}
		}
	}
	$name = '' !== $btn ? '«' . mb_substr( $btn, 0, 50 ) . '»' : '№' . ( $n + 1 );
	return 'Форма ' . $name . ( $fields ? ' (поля: ' . implode( ', ', array_keys( $fields ) ) . ')' : '' );
}

function sg_pd_check_consent( DOMDocument $dom ) {
	$advice = 'Добавьте в каждую форму чекбокс согласия: не отмеченный по умолчанию и со ссылкой на отдельный документ «Согласие на обработку персональных данных».';
	$xp     = new DOMXPath( $dom );
	$forms  = array();
	foreach ( $dom->getElementsByTagName( 'form' ) as $f ) {
		// Форма входа (email + пароль) данные не собирает, а сверяет с уже данными при регистрации — согласие не нужно
		$pass = $xp->query( './/input[@type="password"]', $f );
		if ( $pass->length && ! $xp->query( './/input[@type="password"][@autocomplete="new-password"] | .//input[@type="tel"] | .//input[(contains(@name,"name") and not(contains(@name,"user"))) or contains(@name,"phone") or contains(@name,"fio") or (contains(@autocomplete,"name") and not(contains(@autocomplete,"user"))) or contains(@autocomplete,"tel")]', $f )->length ) {
			continue;
		}
		$has_pd = false;
		foreach ( $xp->query( './/input|.//textarea', $f ) as $in ) {
			$sig = strtolower( $in->getAttribute( 'type' ) . ' ' . $in->getAttribute( 'name' ) . ' ' . $in->getAttribute( 'autocomplete' ) . ' ' . $in->getAttribute( 'placeholder' ) );
			if ( preg_match( '/email|tel|phone|name|fio|имя|телефон|почт/u', $sig ) && ! preg_match( '/search|^hidden|captcha/', $sig ) ) {
				$has_pd = true;
				break;
			}
		}
		if ( $has_pd ) {
			$forms[] = $f;
		}
	}
	if ( ! $forms ) {
		return sg_result( 'consent', 'Согласие в формах', 'ok', 'На главной странице нет форм, собирающих персональные данные',
			array( sg_item( null, 'Формы на других страницах (контакты, корзина) проверяются в автопроверке' ) ),
			'Проверьте формы на остальных страницах сайта.' );
	}

	$items = array();
	$worst = 'ok';
	foreach ( array_slice( $forms, 0, 5 ) as $n => $f ) {
		$label    = sg_pd_form_label( $xp, $f, $n );
		$boxes    = $xp->query( './/input[@type="checkbox"]', $f );
		$links    = array();
		foreach ( $xp->query( './/a', $f ) as $a ) {
			$links[] = mb_strtolower( $a->textContent . ' ' . $a->getAttribute( 'href' ) );
		}
		$links    = implode( ' ', $links );
		if ( 0 === $boxes->length ) {
			$by_btn  = preg_match( '/нажимая|отправляя|продолжая|нажатием/u', mb_strtolower( $f->textContent ) );
			$items[] = sg_item( false, "$label: нет чекбокса согласия на обработку персональных данных" . ( $by_btn ? ' — только фраза «Нажимая кнопку…», это не отдельное согласие' : '' ) );
			$worst   = 'fail';
			continue;
		}
		$prechecked = false;
		foreach ( $boxes as $b ) {
			$around = mb_strtolower( $b->getAttribute( 'name' ) . ' ' . $b->getAttribute( 'id' ) . ' ' . ( $b->parentNode ? $b->parentNode->textContent : '' ) );
			if ( preg_match( '/remember|запомн/u', $around ) ) {
				continue; // «Запомнить меня» — не согласие
			}
			if ( $b->hasAttribute( 'checked' ) ) {
				$prechecked = true;
			}
		}
		if ( $prechecked ) {
			$items[] = sg_item( false, "$label: чекбокс согласия отмечен заранее — такое согласие недействительно" );
			$worst   = 'fail';
		} elseif ( ! preg_match( '/согласи|consent|soglasi/u', $links ) ) {
			$items[] = sg_item( false, "$label: согласие не оформлено отдельным документом — ссылка ведёт на политику или её нет" );
			$worst   = 'fail' === $worst ? 'fail' : 'warn';
		} else {
			$items[] = sg_item( true, "$label: чекбокс не отмечен заранее и ведёт на отдельный документ согласия" );
		}
	}
	$summary = array(
		'ok'   => 'Согласие оформлено правильно',
		'warn' => 'Согласие не оформлено отдельным документом',
		'fail' => 'Формы собирают данные без действительного согласия',
	);
	return sg_result( 'consent', 'Согласие в формах', $worst, $summary[ $worst ], $items, $advice );
}

function sg_pd_check_cookies( $html, DOMDocument $dom ) {
	$advice = 'Подключите cookie-баннер и загружайте счётчики только после того, как посетитель нажмёт «Принять».';
	$states = function_exists( 'fz_pd_tracker_states' ) ? fz_pd_tracker_states( $dom, $html ) : array();
	$banner = (bool) preg_match( '/cookie-?consent|cookieconsent|cookie-?notice|cookie-?banner|cookie-law|complianz|cookiebot|cookieyes|cookie-?bar|gdpr-cookie|cookies?-?enabler|cookie_?alarm|cookie[-_]?(?:modal|popup|warning|info|accept|agree|policy-?block)|(?:используем|используются|использует|применяем)\s+(?:файлы\s+)?(?:cookie|куки)|файл[а-я]*\s+(?:cookie|куки)/iu', $html );
	$pre    = sg_pd_prechecked_analytics( $dom );
	$implied = sg_pd_implied_consent( $html );

	$items = array();
	$now   = array();
	$unk   = array();
	foreach ( $states as $name => $st ) {
		if ( 'immediate' === $st ) {
			$now[]   = $name;
			$items[] = sg_item( false, $name . ': загружается сразу при открытии страницы, до выбора в cookie-баннере' );
		} elseif ( 'gated' === $st ) {
			$items[] = sg_item( true, $name . ': загружается только после согласия' );
		} else {
			$unk[]   = $name;
			$items[] = sg_item( null, $name . ': код найден, но по коду страницы нельзя точно сказать, ждёт ли он согласия' );
		}
	}
	if ( ! $banner ) {
		$items[] = sg_item( $states ? false : null, 'Cookie-баннера на сайте нет' );
	} elseif ( $implied ) {
		$items[] = sg_item( false, 'Баннер есть, но только информирует: согласием считается само пользование сайтом («' . $implied . '»), кнопки отказа нет — это не согласие' );
	} else {
		$items[] = sg_item( true, 'Cookie-баннер найден' );
	}
	if ( $pre ) {
		$items[] = sg_item( false, 'В настройках cookie галочка «' . $pre . '» отмечена заранее: согласие должно быть активным действием посетителя, а не снятием галочки' );
	}
	if ( $states ) {
		$items[] = sg_item( null, 'Проверено по коду главной страницы. Для контроля откройте сайт в режиме инкогнито: до нажатия «Принять» в DevTools → Network не должно быть запросов к счётчикам' );
	}
	$flags = array( 'banner' => $banner, 'implied' => (bool) $implied, 'prechecked' => (bool) $pre, 'now' => $now, 'trackers' => array_keys( $states ) );

	$t   = 'Cookie-баннер и счётчики';
	$pre_tip = $pre ? ' Снимите предустановленную галочку «' . $pre . '» в настройках cookie.' : '';
	if ( $implied ) {
		$pre_tip .= ' Замените в баннере фразу «' . $implied . '» на выбор посетителя: кнопки «Принять» и «Отклонить», счётчики — только после «Принять».';
	}
	if ( ! $states ) {
		return sg_result( 'cookies', $t, 'ok', 'Счётчиков в исходном коде не найдено', $items, $advice ) + array( 'flags' => $flags );
	}
	if ( $now && ! $banner ) {
		return sg_result( 'cookies', $t, 'fail', 'Счётчики работают, а cookie-баннера нет', $items, $advice ) + array( 'flags' => $flags );
	}
	if ( $now && $implied ) {
		return sg_result( 'cookies', $t, 'fail', 'Баннер только информирует, а счётчики работают сразу', $items,
			'Замените информационный баннер на баннер с выбором: кнопки «Принять» и «Отклонить». ' . implode( ', ', $now ) . ' загружайте только после «Принять».' . ( $pre ? ' Снимите предустановленную галочку «' . $pre . '».' : '' ) ) + array( 'flags' => $flags );
	}
	if ( $now ) {
		return sg_result( 'cookies', $t, 'fail', 'Счётчики загружаются до согласия посетителя', $items,
			'Cookie-баннер на сайте уже есть, но он не управляет загрузкой: ' . implode( ', ', $now ) . ' запускаются при открытии страницы. Уберите безусловный вызов функции, которая загружает эти счётчики, и вызывайте её только из обработчика кнопки «Принять» (и при повторном визите — если согласие уже сохранено).' . $pre_tip ) + array( 'flags' => $flags );
	}
	if ( $unk ) {
		return sg_result( 'cookies', $t, 'manual', 'Нужна ручная проверка: момент загрузки счётчиков не определён', $items,
			'Откройте сайт в режиме инкогнито и убедитесь, что до нажатия «Принять» нет запросов к ' . implode( ', ', $unk ) . ' и не появляются их cookie.' . $pre_tip ) + array( 'flags' => $flags );
	}
	if ( ! $banner ) {
		return sg_result( 'cookies', $t, 'warn', 'Счётчики ждут согласия, но баннер в коде страницы не найден', $items,
			'Проверьте, что посетитель видит cookie-баннер с кнопками «Принять» и «Отклонить».' ) + array( 'flags' => $flags );
	}
	if ( $implied ) {
		return sg_result( 'cookies', $t, 'warn', 'Счётчики ждут согласия, но баннер не даёт отказаться', $items, trim( $pre_tip ) ) + array( 'flags' => $flags );
	}
	if ( $pre ) {
		return sg_result( 'cookies', $t, 'warn', 'Счётчики ждут согласия, но галочка аналитики отмечена заранее', $items, trim( $pre_tip ) ) + array( 'flags' => $flags );
	}
	return sg_result( 'cookies', $t, 'ok', 'Счётчики ждут согласия посетителя', $items, '' ) + array( 'flags' => $flags );
}

/** Баннер «используя сайт, вы соглашаетесь…»: возвращает найденную фразу или ''. */
function sg_pd_implied_consent( $html ) {
	$html = preg_replace( '#<style\b[^>]*>.*?</style>#is', ' ', (string) $html );
	// Два прохода: с текстом скриптов (баннер, нарисованный из JS) и без них — знак «<» в коде скрипта
	// (например, «i<n») сбивает удаление тегов, и всё, что после него, пропадает
	$variants = array(
		preg_replace( '#</?script\b[^>]*>#i', ' ', str_replace( array( "' + '", '" + "', "'+'", '"+"' ), ' ', $html ) ),
		preg_replace( '#<script\b[^>]*>.*?</script>#is', ' ', $html ),
	);
	foreach ( $variants as $text ) {
		$text = preg_replace( '#</?[a-z!][^>]*>#i', ' ', preg_replace( '#<!--.*?-->#s', ' ', $text ) ); // не strip_tags: лишняя кавычка в разметке съедает остаток страницы
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/\s+/u', ' ', $text );
		// «(?:[^.!]|\.(?=\S))» — точка без пробела после неё (адрес «https://site.ru/, вы…») фразу не заканчивает
		if ( preg_match( '/(?:используя|продолжая (?:использовать|пользоваться|работу с|просмотр|просматривать|находиться на|оставаться на)|оставаясь на)(?:[^.!]|\.(?=\S)){0,40}(?:сайт|страниц|ресурс)(?:[^.!]|\.(?=\S)){0,90}?(?:соглас|соглаш|принимаете|подтверждаете)[а-яё]*/iu', $text, $m ) ) {
			return trim( mb_substr( $m[0], 0, 120 ) );
		}
	}
	return '';
}

/** Предотмеченная галочка аналитических/маркетинговых cookie в баннере: возвращает её подпись или ''. */
function sg_pd_prechecked_analytics( DOMDocument $dom ) {
	foreach ( $dom->getElementsByTagName( 'input' ) as $in ) {
		if ( 'checkbox' !== strtolower( $in->getAttribute( 'type' ) ) || ! $in->hasAttribute( 'checked' ) || $in->hasAttribute( 'disabled' ) ) {
			continue;
		}
		$ctx = '';
		$in_banner = false;
		for ( $n = $in->parentNode, $i = 0; $n instanceof DOMElement && $i < 8; $n = $n->parentNode, $i++ ) {
			$sig = strtolower( $n->getAttribute( 'class' ) . ' ' . $n->getAttribute( 'id' ) );
			if ( $i < 3 ) {
				$ctx .= ' ' . $n->textContent;
			}
			if ( preg_match( '/cookie|consent|gdpr|cmp/', $sig ) ) {
				$in_banner = true;
				break;
			}
		}
		$sig = mb_strtolower( $in->getAttribute( 'id' ) . ' ' . $in->getAttribute( 'name' ) . ' ' . $in->getAttribute( 'class' ) . ' ' . $ctx );
		if ( $in_banner && preg_match( '/analyt|аналит|statist|статист|marketing|маркетинг|реклам|advert|metric|метрик|tracking/u', $sig ) ) {
			if ( preg_match( '/аналитическ|маркетингов|рекламн|статистическ/u', $sig, $m ) ) {
				return mb_strtoupper( mb_substr( $m[0], 0, 1 ) ) . mb_substr( $m[0], 1 ) . ( preg_match( '/ие$|ая$|ые$/u', $m[0] ) ? '' : 'ие' );
			}
			return 'Аналитические';
		}
	}
	return '';
}

/**
 * HTML без того, что само ничего не загружает: ссылок <a>, подсказок браузеру (preconnect, dns-prefetch)
 * и видимого текста. Иностранный сервис считаем подключённым, только если с него грузится скрипт, стиль, фрейм или картинка.
 */
function sg_pd_loaded_html( $html ) {
	$html = preg_replace( '#<link\b[^>]*\brel=["\']?(preconnect|dns-prefetch)\b[^>]*>#i', ' ', (string) $html );
	$html = preg_replace( '#<a\b[^>]*>#i', '<a>', $html );
	return $html;
}

/** Найденные на странице иностранные сервисы: [название => fail|warn]. */
function sg_pd_foreign_found( $html ) {
	$html  = sg_pd_loaded_html( $html );
	$found = array();
	foreach ( sg_pd_foreign_services() as $needle => $info ) {
		if ( false !== stripos( $html, $needle ) ) {
			$found[ $info[0] ] = $info[1];
		}
	}
	return $found;
}

function sg_pd_check_foreign( $html ) {
	$found = sg_pd_foreign_found( $html );
	if ( ! $found ) {
		return sg_result( 'foreign', 'Иностранные сервисы', 'ok', 'Иностранных сервисов в исходном коде не найдено',
			array( sg_item( true, 'Google Analytics, Google Fonts, reCAPTCHA, YouTube и пиксели не обнаружены' ) ),
			'Следите, чтобы новые виджеты не передавали данные за рубеж.' );
	}
	$items = array();
	$worst = 'warn';
	foreach ( $found as $name => $level ) {
		$items[] = sg_item( false, $name . ( 'fail' === $level ? ' — передаёт персональные данные посетителей за рубеж' : ' — передаёт IP-адреса посетителей за рубеж' ) );
		if ( 'fail' === $level ) {
			$worst = 'fail';
		}
	}
	return sg_result( 'foreign', 'Иностранные сервисы', $worst,
		'Найдено иностранных сервисов: ' . count( $found ) . ' — это трансграничная передача данных', $items,
		'Замените сервисы российскими аналогами (Яндекс Метрика, Яндекс SmartCaptcha, локальные шрифты) или уберите их. Уведомление Роскомнадзора о трансграничной передаче (ст. 12) не заменяет локализацию: данные россиян сначала должны записываться в базы в России (ч. 5 ст. 18), поэтому уведомление нарушение не устраняет.' );
}

function sg_pd_check_https( $final_url, DOMDocument $dom ) {
	$items  = array();
	$ok     = 0 === strpos( $final_url, 'https://' );
	$items[] = sg_item( $ok, $ok ? 'Сайт открывается по HTTPS' : 'Сайт открывается без шифрования (HTTP)' );
	$insecure = 0;
	foreach ( $dom->getElementsByTagName( 'form' ) as $f ) {
		if ( 0 === stripos( trim( $f->getAttribute( 'action' ) ), 'http://' ) ) {
			$insecure++;
		}
	}
	if ( $insecure ) {
		$items[] = sg_item( false, "Форм, отправляющих данные по HTTP: $insecure" );
	} elseif ( $dom->getElementsByTagName( 'form' )->length ) {
		$items[] = sg_item( true, 'Формы отправляют данные по защищённому соединению' );
	}
	$status = ( $ok && ! $insecure ) ? 'ok' : 'fail';
	return sg_result( 'https', 'Защита передачи данных', $status,
		'ok' === $status ? 'Данные из форм передаются по HTTPS' : 'Персональные данные передаются без шифрования', $items,
		'Включите HTTPS на всём сайте и укажите в формах адреса отправки с https://.' );
}

function sg_run_pd152( $raw_url, $prefetched = null ) {
	$host    = sg_normalize_target( $raw_url );
	$started = microtime( true );

	$final = null;
	$body  = '';
	if ( is_array( $prefetched ) && ! empty( $prefetched[0] ) && '' !== trim( (string) $prefetched[1] ) ) {
		list( $final, $body ) = $prefetched;
	}
	foreach ( null === $final ? array( 'https', 'http' ) : array() as $scheme ) {
		try {
			list( $final, $status, , , $body ) = sg_fetch( "$scheme://$host/", false, 2097152 );
			break;
		} catch ( SG_Audit_Exception $e ) {
			throw $e;
		} catch ( Exception $e ) {
			continue;
		}
	}
	if ( null === $final ) {
		throw new SG_Audit_Exception( 'Сайт не отвечает' );
	}
	if ( '' === trim( $body ) ) {
		throw new SG_Audit_Exception( 'Сайт вернул пустую страницу' );
	}

	$dom      = sg_pd_load_dom( $body );
	$trackers = array();
	foreach ( sg_pd_trackers() as $needle => $name ) {
		if ( false !== stripos( $body, $needle ) ) {
			$trackers[] = $name;
		}
	}
	$checks = array(
		sg_pd_check_policy( $dom, $final, $trackers ),
		sg_pd_check_consent( $dom ),
		sg_pd_check_cookies( $body, $dom ),
		sg_pd_check_foreign( $body ),
		sg_pd_check_https( $final, $dom ),
	);
	$points = array( 'ok' => 2, 'warn' => 1, 'fail' => 0 );
	$sum    = 0;
	$cnt    = 0;
	foreach ( $checks as $c ) {
		if ( isset( $points[ $c['status'] ] ) ) { // «проверить вручную» в оценку не входит
			$sum += $points[ $c['status'] ];
			$cnt++;
		}
	}
	$score = (int) round( 100 * $sum / ( 2 * max( 1, $cnt ) ) );
	return array(
		'host'       => sg_idn_to_utf8( $host ),
		'finalUrl'   => $final,
		'score'      => $score,
		'checkedAt'  => wp_date( 'd.m.Y H:i' ),
		'durationMs' => (int) ( ( microtime( true ) - $started ) * 1000 ),
		'checks'     => $checks,
	);
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'fz152/v1', '/pd152', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => function ( WP_REST_Request $req ) {
			if ( ! function_exists( 'curl_init' ) || ! class_exists( 'DOMDocument' ) ) {
				return sg_rest_error( 'На сервере не хватает расширений PHP cURL или DOM', 500 );
			}
			if ( ! fz_free_check_enabled() ) {
				return sg_rest_error( 'Бесплатная проверка сейчас отключена. Подключите автопроверку в личном кабинете.', 403 );
			}
			if ( sg_rate_limited( 'pd152', 10, 10 * MINUTE_IN_SECONDS ) ) {
				return sg_rest_error( 'Слишком много проверок. Попробуйте через 10 минут.', 429 );
			}
			try {
				sg_verify_captcha( $req->get_param( 'captcha' ) );
			} catch ( SG_Audit_Exception $e ) {
				return sg_rest_error( $e->getMessage(), 403 );
			}
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 60 );
			}
			try {
				$result = sg_run_pd152( $req->get_param( 'url' ) );
				fz_stats_record( 'pd152', $result['host'], $result );
				fz_an_on_free_check( 'pd152', $result, $req );
				$res = rest_ensure_response( $result );
				$res->header( 'Cache-Control', 'no-store' );
				return $res;
			} catch ( SG_Audit_Exception $e ) {
				return sg_rest_error( $e->getMessage() );
			} catch ( Throwable $e ) {
				error_log( 'FZ152 pd152 error: ' . $e->getMessage() );
				return sg_rest_error( 'Не удалось выполнить проверку. Попробуйте позже.', 500 );
			}
		},
	) );
} );
