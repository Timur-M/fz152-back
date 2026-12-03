<?php
/**
 * Дополнительные проверки 152-ФЗ, которые смотрят на сайт целиком, а не на одну страницу:
 * формы Битрикс24 (их поля и согласие приходят скриптом), реклама внутри обязательного согласия,
 * получатели данных, которых нет в политике, сторонние скрипты рядом с формами,
 * недопустимые формулировки политики и Telegram-бот.
 */

defined( 'ABSPATH' ) || defined( 'FZ152_CORE' ) || exit;

/** Хост без www. */
function fz_px_host( $url ) {
	return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
}

/** JSON-массив, который идёт в коде сразу после "$key":[ — со счётом скобок и учётом строк. */
function fz_px_json_array( $src, $key ) {
	$p = strpos( $src, '"' . $key . '":[' );
	if ( false === $p ) {
		return null;
	}
	$i     = $p + strlen( $key ) + 3;
	$depth = 0;
	$in    = false;
	$esc   = false;
	$len   = strlen( $src );
	for ( $j = $i; $j < $len; $j++ ) {
		$ch = $src[ $j ];
		if ( $in ) {
			if ( $esc ) {
				$esc = false;
			} elseif ( '\\' === $ch ) {
				$esc = true;
			} elseif ( '"' === $ch ) {
				$in = false;
			}
		} elseif ( '"' === $ch ) {
			$in = true;
		} elseif ( '[' === $ch ) {
			$depth++;
		} elseif ( ']' === $ch ) {
			$depth--;
			if ( 0 === $depth ) {
				$arr = json_decode( substr( $src, $i, $j - $i + 1 ), true );
				return is_array( $arr ) ? $arr : null;
			}
		}
	}
	return null;
}

/** Текст из HTML-фрагмента. */
function fz_px_text( $html ) {
	$t = html_entity_decode( wp_strip_all_tags( str_replace( '&amp;nbsp;', ' ', (string) $html ) ), ENT_QUOTES, 'UTF-8' );
	return trim( preg_replace( '/\s+/u', ' ', $t ) );
}

/** Короткая цитата: обрезка по границе слова с «…», чтобы в отчёте не было «согласи». */
function fz_pd_cut( $text, $max ) {
	$text = trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
	if ( mb_strlen( $text ) <= $max ) {
		return $text;
	}
	$cut = mb_substr( $text, 0, $max );
	$sp  = mb_strrpos( $cut, ' ' );
	return rtrim( mb_substr( $cut, 0, $sp ? $sp : $max ), ' ,;:—-«' ) . '…';
}

/**
 * Формы Битрикс24, встроенные скриптом (data-b24-form): поля и согласия читаем из загрузчика формы.
 * Возвращает список: [url, paths[], fields[[label,type,required]], agreements[[label,required,checked,by_submit,title,text]]].
 */
function fz_pd_b24_forms( $pages_html ) {
	$loaders = array();
	foreach ( $pages_html as $path => $html ) {
		if ( ! $html || ! preg_match( '/bitrix24|b24form|crm(?:\\\\?\/)form(?:\\\\?\/)loader_/i', $html ) ) {
			continue;
		}
		// облако: https://cdn-ru.bitrix24.ru/b123/crm/form/loader_5.js; коробка на своём сервере: https://crm.site.ru/upload/crm/form/loader_25_abc123.js
		if ( preg_match_all( '~https?:(?:\\\\?/){2}[a-z0-9.-]+(?:(?:\\\\?/)[\w.-]+)*?(?:\\\\?/)crm(?:\\\\?/)form(?:\\\\?/)loader_\d+(?:_[a-z0-9]+)?\.js~i', $html, $mm ) ) {
			foreach ( $mm[0] as $u ) {
				$u = str_replace( '\\/', '/', $u );
				$loaders[ $u ][] = $path;
			}
		}
	}
	$out = array();
	foreach ( array_slice( $loaders, 0, 4, true ) as $url => $paths ) {
		$r      = fz_pd_page( $url, 1048576 );
		$src    = $r && 200 === $r[0] ? $r[2] : '';
		$fields = array();
		foreach ( (array) fz_px_json_array( $src, 'fields' ) as $f ) {
			if ( ! is_array( $f ) || in_array( $f['type'] ?? '', array( 'page', 'layout', 'section', 'br', 'hr' ), true ) ) {
				continue;
			}
			$fields[] = array( trim( (string) ( $f['label'] ?? '' ) ), (string) ( $f['type'] ?? '' ), ! empty( $f['required'] ) );
		}
		$agr = array();
		foreach ( (array) fz_px_json_array( $src, 'agreements' ) as $a ) {
			if ( ! is_array( $a ) ) {
				continue;
			}
			$content = is_array( $a['content'] ?? null ) ? $a['content'] : array();
			$agr[]   = array(
				'label'     => trim( (string) ( $a['label'] ?? '' ) ),
				'required'  => ! empty( $a['required'] ),
				'checked'   => ! empty( $a['checked'] ),
				'by_submit' => ! empty( $a['acceptBySubmit'] ),
				'title'     => trim( (string) ( $content['title'] ?? '' ) ),
				'text'      => fz_px_text( $content['html'] ?? ( $content['text'] ?? '' ) ),
			);
		}
		$out[] = array( 'url' => $url, 'paths' => array_values( array_unique( $paths ) ), 'fields' => $fields, 'agreements' => $agr, 'loaded' => '' !== $src );
	}
	return $out;
}

/** Поля форм Битрикс24 — в общий список собираемых данных (для документов). */
function fz_pd_b24_field_names( $b24 ) {
	$map = array( 'name' => 'имя', 'last-name' => 'фамилия', 'second-name' => 'отчество', 'phone' => 'номер телефона', 'email' => 'адрес электронной почты' );
	$out = array();
	foreach ( $b24 as $f ) {
		foreach ( $f['fields'] as $fl ) {
			$out[] = $map[ $fl[1] ] ?? mb_strtolower( trim( $fl[0], " \t*+:" ) );
		}
	}
	return array_values( array_unique( array_filter( $out ) ) );
}

/**
 * Документы, на которые ссылается сайт: политики, согласия на обработку, согласия на рекламу.
 * Классифицируем по адресу, а если он ничего не говорит — по тексту ссылки. Только свой домен.
 */
function fz_pd_site_docs( $pages_html, $base ) {
	$own = fz_px_host( $base );
	$out = array( 'policies' => array(), 'consents' => array(), 'ads' => array() );
	foreach ( $pages_html as $html ) {
		if ( ! $html ) {
			continue;
		}
		$dom = sg_pd_load_dom( $html );
		foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
			$href = trim( $a->getAttribute( 'href' ) );
			if ( '' === $href || 0 === strpos( $href, '#' ) || preg_match( '/^(mailto|tel|javascript):/i', $href ) ) {
				continue;
			}
			$url = strtok( WP_Http::make_absolute_url( $href, rtrim( $base, '/' ) . '/' ), '#' );
			if ( fz_px_host( $url ) !== $own ) {
				continue;
			}
			$path = mb_strtolower( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
			if ( '' === trim( $path, '/' ) || preg_match( '/cookie|куки/u', $path ) ) {
				continue;
			}
			$text  = mb_strtolower( trim( $a->textContent ) );
			$type  = '';
			$rules = array(
				'ads'      => '/реклам|рассылк|rassylk|rassilk|reklam|advert|marketing|newsletter|subscri/u',
				'policies' => '/privacy|policy|politik|политик|konfiden|конфиденц/u',
				'consents' => '/soglas|согласи|consent|agree/u',
			);
			foreach ( array( $path, $text ) as $sig ) {
				foreach ( $rules as $t => $re ) {
					if ( preg_match( $re, $sig ) ) {
						$type = $t;
						break 2;
					}
				}
			}
			if ( '' === $type || ( '' === $path && 'policies' !== $type ) || preg_match( '/cookie|куки/u', $text ) ) {
				continue;
			}
			$out[ $type ][ untrailingslashit( $url ) ] = true;
		}
	}
	foreach ( $out as $t => $urls ) {
		$out[ $t ] = array_slice( array_keys( $urls ), 0, 'consents' === $t ? 6 : 4 );
	}
	return $out;
}

/** Тексты документов: [url => текст]. Формы, шапку, меню и подвал убираем — это не текст документа. */
function fz_pd_doc_texts( $urls ) {
	$out = array();
	foreach ( $urls as $u ) {
		$r = fz_pd_page( $u );
		if ( $r && 200 === $r[0] ) {
			$html      = preg_replace( '#<(form|header|footer|nav)\b[^>]*>.*?</\1>#is', ' ', (string) $r[2] );
			$out[ $u ] = fz_pd_plain( $html );
		}
	}
	return $out;
}

/** Путь для отчёта. */
function fz_px_path( $url ) {
	$p = (string) wp_parse_url( $url, PHP_URL_PATH );
	return '' === $p ? '/' : $p;
}

/** Организации, которым по тексту передаются данные: «ООО «Яндекс.Такси»» и т. п. */
function fz_pd_orgs_in( $text ) {
	$out = array();
	if ( preg_match_all( '/\b(ООО|АО|ПАО|ЗАО|НАО|Общество с ограниченной ответственностью|Акционерное общество|Публичное акционерное общество)\s*[«"“„]+\s*([^»"”“]{2,40}?)\s*[»"”“]/u', (string) $text, $mm, PREG_SET_ORDER ) ) {
		foreach ( $mm as $m ) {
			$short = array( 'Общество с ограниченной ответственностью' => 'ООО', 'Акционерное общество' => 'АО', 'Публичное акционерное общество' => 'ПАО' );
			$form  = $short[ $m[1] ] ?? $m[1];
			$name  = trim( $m[2] );
			$out[ mb_strtolower( preg_replace( '/[^\p{L}\p{N}]/u', '', $name ) ) ] = $form . ' «' . $name . '»';
		}
	}
	return $out;
}

/** Есть ли организация в тексте (сравниваем без кавычек, дефисов и регистра). */
function fz_px_org_in_text( $key, $norm_text ) {
	return '' !== $key && false !== mb_strpos( $norm_text, $key );
}

function fz_px_norm( $text ) {
	return mb_strtolower( preg_replace( '/[^\p{L}\p{N}]/u', '', (string) $text ) );
}

/** Подрядчики, которые обычно упоминаются как инфраструктура, — их отсутствие в политике не считаем. */
function fz_px_infra_org( $key ) {
	return (bool) preg_match( '/тильда|tilda|битрикс|bitrix|1с|яндексоблако|selectel|селектел|рег\.?ру|regru|timeweb|таймвеб|beget|бегет/u', $key );
}

/** Согласие в форме Битрикс24: чекбокс, состав данных, получатели, ссылка на политику, срок. */
function fz_pd_check_b24_consent( $b24, $policy_texts, $base ) {
	if ( ! $b24 ) {
		return null;
	}
	$t      = 'Согласие в форме заявки';
	$items  = array();
	$bad    = 0;
	$pnorm  = fz_px_norm( implode( ' ', $policy_texts ) );
	$excess = array(
		'паспортные данные'                    => array( '/паспорт/u', '/паспорт/u' ),
		'уровень дохода'                       => array( '/уров[а-я]* дохода|о доход/u', '/доход|зарплат/u' ),
		'дату и место рождения'                => array( '/рождени/u', '/рожден/u' ),
		'точное местоположение (GPS, Wi-Fi)'   => array( '/местонахожд|геолокац|широта|gps/u', '/адрес|город|гео/u' ),
		'идентификаторы устройства (IMEI, MAC)' => array( '/imei|udid|адрес mac|mac-адрес/u', '/$^/' ),
		'данные третьих лиц'                   => array( '/о третьих лицах|которое рекомендовало/u', '/рекоменд|друг/u' ),
	);
	foreach ( $b24 as $f ) {
		$where = implode( ', ', $f['paths'] );
		if ( ! $f['loaded'] ) {
			$items[] = sg_item( null, "Форма Битрикс24 на $where: загрузчик формы не открылся — проверьте согласие вручную" );
			continue;
		}
		$labels  = array_filter( wp_list_pluck( $f['fields'], 0 ) );
		$items[] = sg_item( null, "Форма Битрикс24 на $where. Поля: " . ( $labels ? implode( ', ', array_slice( $labels, 0, 10 ) ) : 'не определены' ) );
		$flow    = mb_strtolower( implode( ' ', $labels ) );
		$pd_agr  = array_filter( $f['agreements'], function ( $a ) {
			return '' !== $a['text'] || preg_match( '/персональн|соглаш|согласи/u', mb_strtolower( $a['label'] ) );
		} );
		if ( ! $pd_agr ) {
			$items[] = sg_item( false, 'В форме нет согласия на обработку персональных данных' );
			$bad++;
			continue;
		}
		foreach ( $pd_agr as $a ) {
			if ( $a['checked'] ) {
				$items[] = sg_item( false, 'Галочка согласия «' . fz_pd_cut( $a['label'], 110 ) . '» отмечена заранее' );
				$bad++;
			} elseif ( $a['by_submit'] ) {
				$items[] = sg_item( false, 'Согласие считается данным при нажатии кнопки — нужна отдельная галочка' );
				$bad++;
			} else {
				$items[] = sg_item( true, 'Галочка согласия не отмечена заранее' . ( $a['required'] ? ' и обязательна для отправки' : '' ) );
			}
			$low = mb_strtolower( $a['text'] );
			if ( '' === $low ) {
				continue;
			}
			// Данные, которых форма не собирает
			$extra = array();
			foreach ( $excess as $label => $re ) {
				if ( preg_match( $re[0], $low ) && ! preg_match( $re[1], $flow ) ) {
					$extra[] = $label;
				}
			}
			if ( $extra ) {
				$items[] = sg_item( false, 'Согласие перечисляет данные, которых форма не собирает: ' . implode( ', ', $extra ) . ' — согласие должно быть конкретным (ч. 1 ст. 9), а данные — не избыточными (ч. 5 ст. 5)' );
				$bad++;
			}
			// Получатели, которых нет в политике
			$orgs = array();
			foreach ( fz_pd_orgs_in( $a['text'] ) as $key => $name ) {
				if ( ! fz_px_infra_org( $key ) && ! fz_px_org_in_text( $key, $pnorm ) ) {
					$orgs[] = $name;
				}
			}
			if ( $orgs ) {
				$items[] = sg_item( false, 'Согласие разрешает передачу данных ' . implode( ', ', $orgs ) . ', а в политике сайта эти получатели не названы' );
				$bad++;
			}
			// Ссылки на политику внутри текста согласия
			if ( preg_match_all( '~https?://[^\s"\'<>)]+~u', $a['text'], $um ) ) {
				foreach ( array_unique( $um[0] ) as $u ) {
					$u = rtrim( $u, '.,;' );
					if ( fz_px_host( $u ) !== fz_px_host( $base ) ) {
						continue;
					}
					$r = fz_pd_page( $u, 65536 );
					if ( ! $r || $r[0] >= 400 ) {
						$items[] = sg_item( false, 'Ссылка на политику в тексте согласия не открывается' . ( $r ? ' (код ' . $r[0] . ')' : '' ) . ': ' . fz_px_path( $u ) );
						$bad++;
					}
				}
			}
			if ( preg_match( '/бессрочн/u', $low ) ) {
				$items[] = sg_item( false, 'Согласие действует бессрочно — укажите конкретный срок (п. 8 ч. 4 ст. 9)' );
				$bad++;
			}
		}
	}
	$st = $bad ? 'fail' : 'ok';
	return sg_result( 'form_consent', $t, $st,
		$bad ? 'Текст согласия в форме заявки не соответствует закону' : 'Согласие в форме заявки оформлено правильно', $items,
		$bad ? 'Перепишите текст согласия в настройках формы Битрикс24 (CRM → Формы → Соглашения): только те данные, которые собирает форма, конкретные цели, все получатели с наименованиями и адресами — те же, что в политике, рабочая ссылка на политику на вашем сайте и конкретный срок действия.' : '' );
}

/** Реклама и передача партнёрам «для информирования об услугах» внутри обязательного согласия на обработку. */
function fz_pd_check_consent_ads( $consent_texts, $b24 ) {
	$docs = $consent_texts;
	foreach ( $b24 as $f ) {
		foreach ( $f['agreements'] as $a ) {
			if ( $a['required'] && '' !== $a['text'] ) {
				$docs[ 'Форма Битрикс24 (' . implode( ', ', $f['paths'] ) . ')' ] = $a['text'];
			}
		}
	}
	$items = array();
	foreach ( $docs as $where => $text ) {
		$low = mb_strtolower( $text );
		if ( ! preg_match( '/согласи/u', $low ) || preg_match( '/^(?:(?!обработк).)*на (получение )?реклам/us', mb_substr( $low, 0, 300 ) ) ) {
			continue; // это само согласие на рекламу
		}
		$what = array();
		if ( preg_match( '/реклам[а-я]* (и информационн[а-я]* )?(рассылк|сообщени|информаци)|маркетингов[а-я]* активност/u', $low ) ) {
			$what[] = 'рекламные рассылки';
		}
		if ( preg_match( '/(партн[её]р|банк)[^.;]{0,160}информировани[а-я]* об услугах|информировани[а-я]* об услугах[^.;]{0,80}(партн[её]р|банк)/u', $low ) ) {
			$what[] = 'передачу данных партнёру для информирования о его услугах';
		}
		if ( $what ) {
			$name    = 0 === strpos( $where, 'http' ) ? fz_px_path( $where ) : $where;
			$items[] = sg_item( false, $name . ': согласие на обработку включает ' . implode( ' и ', $what ) );
		}
	}
	if ( ! $items ) {
		return null;
	}
	$items[] = sg_item( null, 'Если без этого согласия заявку отправить нельзя, посетитель вынужден соглашаться на рекламу — такое согласие не является свободным' );
	return sg_result( 'consent_ads', 'Реклама в обязательном согласии', 'fail', 'Обязательное согласие на обработку включает рекламу', $items,
		'Уберите рекламные рассылки и передачу данных партнёрам «для информирования об услугах» из согласия, без которого нельзя отправить форму. Для рекламы — отдельная необязательная галочка и отдельный текст согласия (ч. 1 ст. 9 152-ФЗ, ч. 1 ст. 18 закона «О рекламе»).' );
}

/** Получатели из согласий, которых нет ни в одной политике; несколько политик с разными контактами. */
function fz_pd_check_recipients( $consent_texts, $policy_texts ) {
	if ( ! $policy_texts ) {
		return null;
	}
	$pnorm = fz_px_norm( implode( ' ', $policy_texts ) );
	$items = array();
	foreach ( $consent_texts as $url => $text ) {
		$miss = array();
		foreach ( fz_pd_orgs_in( $text ) as $key => $name ) {
			if ( ! fz_px_infra_org( $key ) && ! fz_px_org_in_text( $key, $pnorm ) ) {
				$miss[] = $name;
			}
		}
		if ( $miss ) {
			$items[] = sg_item( false, fz_px_path( $url ) . ': согласие называет получателей, которых нет в политике: ' . implode( ', ', $miss ) );
		}
	}
	if ( count( $policy_texts ) > 1 ) {
		$mails = array();
		foreach ( $policy_texts as $url => $text ) {
			if ( preg_match( '/[\w.+-]+@[\w-]+\.[\w.-]+/u', preg_replace( '/[\w.+-]+@1c-bitrix\.ru|[\w.+-]+@tilda\.\w+/i', '', $text ), $m ) ) {
				$mails[ fz_px_path( $url ) ] = strtolower( $m[0] );
			}
		}
		if ( count( array_unique( $mails ) ) > 1 ) {
			$list = array();
			foreach ( $mails as $p => $e ) {
				$list[] = $p . ' — ' . $e;
			}
			$items[] = sg_item( false, 'На сайте несколько политик с разными контактами оператора: ' . implode( '; ', $list ) . '. Посетитель не поймёт, какая действует' );
		}
	}
	if ( ! $items ) {
		return null;
	}
	return sg_result( 'recipients', 'Получатели данных и единая политика', 'warn', 'Согласия и политика расходятся в том, кому передаются данные', $items,
		'Перечислите в политике всех, кому передаются данные по согласиям (наименование, адрес, цель), и оставьте на сайте одну действующую политику — или явно укажите, к какому разделу сайта относится каждая.' );
}

/** Сторонние скрипты с неизвестных доменов на страницах, где есть формы. */
function fz_pd_check_third_scripts( $pages_html, $base, $b24 ) {
	$own   = fz_px_host( $base );
	$known = '/(^|\.)(tildacdn\.(com|net|ru|pro)|tilda\.(ws|cc|ru)|yandex\.(ru|net|com|st)|yastatic\.net|yandexcloud\.net|mail\.ru|vk\.(com|ru)|userapi\.com|bitrix24\.(ru|com|by|kz)|1c-bitrix\.ru|bitrix\.info|jquery\.com|cloudflare\.com|cdnjs\.cloudflare\.com|jsdelivr\.net|unpkg\.com|googleapis\.com|gstatic\.com|google\.com|recaptcha\.net|googletagmanager\.com|google-analytics\.com|roistat\.com|calltouch\.ru|comagic\.ru|uiscom\.ru|callibri\.ru|jivosite\.com|jivo\.ru|envybox\.io|marquiz\.ru|cloudpayments\.ru|tinkoff\.ru|tbank\.ru|yoomoney\.ru|sberbank\.ru|wordpress\.com|wp\.com|gravatar\.com|w\.org|ckeditor\.com|youtube\.com|vimeo\.com|rutube\.ru|smartcaptcha\.yandexcloud\.net)$/i';
	$b24p  = array();
	foreach ( $b24 as $f ) {
		foreach ( $f['paths'] as $p ) {
			$b24p[ $p ] = true;
		}
	}
	$found = array();
	foreach ( $pages_html as $path => $html ) {
		if ( ! $html || ( false === stripos( $html, '<form' ) && empty( $b24p[ $path ] ) ) ) {
			continue;
		}
		if ( ! preg_match_all( '~<script\b[^>]*\bsrc=["\']?((?:https?:)?//[^"\'\s>]+)~i', $html, $mm ) ) {
			continue;
		}
		foreach ( $mm[1] as $src ) {
			$host = fz_px_host( 0 === strpos( $src, '//' ) ? 'https:' . $src : $src );
			if ( '' === $host || $host === $own || preg_match( '/(^|\.)' . preg_quote( $own, '/' ) . '$/', $host ) || preg_match( $known, $host ) ) {
				continue;
			}
			$found[ $host ][ $path ] = true;
		}
	}
	if ( ! $found ) {
		return null;
	}
	$items = array();
	foreach ( array_slice( $found, 0, 5, true ) as $host => $paths ) {
		$items[] = sg_item( false, $host . ' — подключён на страницах с формами: ' . implode( ', ', array_slice( array_keys( $paths ), 0, 4 ) ) );
	}
	$items[] = sg_item( null, 'Скрипт с чужого сервера выполняется с теми же правами, что и код сайта: он видит всё, что посетитель вводит в форму, и может отправить это куда угодно. Если сервер скрипта взломают или владелец сменит код, данные утекут' );
	return sg_result( 'third_scripts', 'Сторонние скрипты рядом с формами', 'warn', 'На страницах с формами подключены скрипты с неизвестных серверов', $items,
		'Выясните, кто и зачем подключил эти скрипты. Если они нужны — скачайте файл и разместите на своём сервере или в CDN конструктора, а владельца сервиса укажите в политике как обработчика. Если не нужны — удалите.' );
}

/** Недопустимые формулировки в политике. */
function fz_pd_check_policy_wording( $ptext ) {
	$low = mb_strtolower( (string) $ptext );
	if ( '' === $low ) {
		return null;
	}
	$items = array();
	if ( preg_match( '/безоговорочн[а-я]* согласи|использовани[ея] сайта[^.]{0,60}означает[^.]{0,30}согласи|(?:используя|продолжая (?:использовать|пользоваться))[^.]{0,30}сайт[^.]{0,60}(?:соглас|принимаете)/u', $low ) ) {
		$items[] = sg_item( false, 'Политика считает согласием само пользование сайтом или заключение договора («безоговорочное согласие»). Согласие должно быть отдельным, конкретным и сознательным (ч. 1 ст. 9) — такая фраза его не заменяет' );
	}
	if ( preg_match( '/не\s+нес[её]т\s+ответственност[а-я]*\s+за\s+действия\s+третьих\s+лиц/u', $low ) ) {
		$items[] = sg_item( false, 'Оператор снимает с себя ответственность за действия подрядчиков. По ч. 5 ст. 6 152-ФЗ за обработчика перед субъектом отвечает оператор' );
	}
	if ( preg_match( '/в течение\s+10\s*(?:\(десяти\)\s*)?дней/u', $low ) ) {
		$items[] = sg_item( false, 'Срок указан как «10 дней» — по ст. 20 152-ФЗ это 10 рабочих дней' );
	}
	if ( preg_match_all( '/[^.;:]{0,160}72\s*час[а-я]*/u', $low, $mm ) ) {
		foreach ( $mm[0] as $clause ) {
			if ( ! preg_match( '/роскомнадзор|уполномоченн|ркн/u', $clause ) ) {
				$items[] = sg_item( false, 'Срок 72 часа в политике относится не к Роскомнадзору. По ч. 3.1 ст. 21: в течение 24 часов — уведомление в Роскомнадзор об инциденте, в течение 72 часов — в Роскомнадзор же о результатах расследования' );
				break;
			}
		}
	}
	if ( ! $items ) {
		return null;
	}
	return sg_result( 'policy_wording', 'Формулировки политики', 'warn', 'В политике есть формулировки, противоречащие закону', $items,
		'Исправьте эти фразы в политике. Проверяющий читает политику целиком: одна такая формулировка показывает, что документ составлен по шаблону и не отражает реальную обработку.' );
}

/** Сбор заявок через Telegram-бот. */
function fz_pd_check_tg_bot( $pages_html, $texts ) {
	$bots = array();
	$all  = implode( ' ', $texts );
	foreach ( $pages_html as $html ) {
		$all .= ' ' . $html;
	}
	if ( preg_match_all( '~(?:t\.me|telegram\.me)/([a-z0-9_]{3,40}bot)\b|чат-бот[а-я]*\s+@?([a-z0-9_]{3,40}bot)\b|@([a-z0-9_]{3,40}_bot)\b~iu', $all, $mm, PREG_SET_ORDER ) ) {
		foreach ( $mm as $m ) {
			$name = $m[1] ?: ( $m[2] ?? '' ) ?: ( $m[3] ?? '' );
			if ( $name ) {
				$bots[ strtolower( $name ) ] = true;
			}
		}
	}
	if ( ! $bots ) {
		return null;
	}
	$items = array(
		sg_item( null, 'Найден Telegram-бот: @' . implode( ', @', array_slice( array_keys( $bots ), 0, 3 ) ) ),
		sg_item( null, 'Всё, что пользователь пишет боту, сначала попадает на серверы Telegram за рубежом. Если бот собирает имя, телефон или анкету — это первичный сбор данных россиян не в российской базе и трансграничная передача' ),
	);
	return sg_result( 'tg_bot', 'Заявки через Telegram-бот', 'manual', 'Проверьте, какие данные собирает Telegram-бот', $items,
		'Если бот собирает персональные данные, перенесите анкету в форму на сайте или в мини-приложение, которое сохраняет данные сразу в российскую базу. В политике и согласии укажите Telegram и трансграничную передачу, подайте уведомление в Роскомнадзор (ст. 12 152-ФЗ).' );
}

/**
 * Все дополнительные проверки. Возвращает [checks[], b24[], fields[]].
 */
function fz_pd_extra_checks( $pages_html, $base, $policy_url, $ptext ) {
	$b24      = fz_pd_b24_forms( $pages_html );
	$docs     = fz_pd_site_docs( $pages_html, $base );
	$pol_urls = array_values( array_unique( array_filter( array_merge( $policy_url ? array( untrailingslashit( $policy_url ) ) : array(), $docs['policies'] ) ) ) );
	$policies = fz_pd_doc_texts( array_slice( $pol_urls, 0, 4 ) );
	if ( $policy_url && $ptext ) {
		$policies[ untrailingslashit( $policy_url ) ] = $ptext;
	}
	$consents = fz_pd_doc_texts( array_diff( $docs['consents'], $pol_urls ) );
	$b24texts = array();
	foreach ( $b24 as $f ) {
		foreach ( $f['agreements'] as $a ) {
			$b24texts[] = $a['text'];
		}
	}
	$checks = array_filter( array(
		fz_pd_check_b24_consent( $b24, $policies, $base ),
		fz_pd_check_consent_ads( $consents, $b24 ),
		fz_pd_check_recipients( $consents, $policies ),
		fz_pd_check_third_scripts( $pages_html, $base, $b24 ),
		fz_pd_check_policy_wording( $ptext ),
		fz_pd_check_tg_bot( $pages_html, array_merge( array_values( $consents ), array_values( $policies ), $b24texts ) ),
	) );
	return array( array_values( $checks ), $b24, fz_pd_b24_field_names( $b24 ) );
}

/** Результат «Согласие в формах» для главной, если форма на ней — встроенная форма Битрикс24. */
function fz_pd_consent_from_b24( $b24 ) {
	$home = array_filter( $b24, function ( $f ) {
		return in_array( '/', $f['paths'], true ) && $f['loaded'];
	} );
	if ( ! $home ) {
		return null;
	}
	$items = array();
	$st    = 'ok';
	foreach ( $home as $f ) {
		$agr = $f['agreements'];
		if ( ! $agr ) {
			$items[] = sg_item( false, 'Форма заявки Битрикс24: нет галочки согласия на обработку персональных данных' );
			$st      = 'fail';
			continue;
		}
		foreach ( $agr as $a ) {
			if ( $a['checked'] || $a['by_submit'] ) {
				$items[] = sg_item( false, 'Форма заявки Битрикс24: согласие «' . fz_pd_cut( $a['label'], 110 ) . '» ' . ( $a['checked'] ? 'отмечено заранее' : 'считается данным при нажатии кнопки' ) );
				$st      = 'fail';
			} else {
				$items[] = sg_item( true, 'Форма заявки Битрикс24: галочка согласия не отмечена заранее, текст согласия открывается в форме' );
			}
		}
	}
	$items[] = sg_item( null, 'Содержание текста согласия разобрано в пункте «Согласие в форме заявки»' );
	return sg_result( 'consent', 'Согласие в формах', $st,
		'ok' === $st ? 'В форме заявки есть галочка согласия' : 'Форма собирает данные без действительного согласия', $items,
		'Добавьте в каждую форму чекбокс согласия: не отмеченный по умолчанию и со ссылкой на отдельный документ «Согласие на обработку персональных данных».' );
}
