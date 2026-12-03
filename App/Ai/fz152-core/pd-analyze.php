<?php
/**
 * Точный анализ для проверки 152-ФЗ:
 *  1. Когда загружается счётчик — сразу или только после согласия. Скрипты не выполняются: разбираем код,
 *     находим функцию, которая подключает счётчик, и по цепочке вызовов смотрим, вызывается ли она
 *     без условия о согласии. Если понять нельзя — честно пишем «проверьте вручную».
 *  2. Реквизиты оператора и факты из текста политики (ИНН, наименование, обещания про cookie и т. п.).
 *  3. Дополнительные пункты: пересылка заявок в Telegram, Вебвизор, публикация отзывов и данных сотрудников.
 * Тексты пунктов — заранее подготовленные варианты под каждый найденный факт.
 */

defined( 'ABSPATH' ) || defined( 'FZ152_CORE' ) || exit;

/** Признак проверки согласия в условии или обработчике. */
function fz_js_consent_re() {
	return '/consent|cookie|accept|agree|gdpr|соглас|===?\s*["\']all["\']|allow(ed)?_?(all|analytics|stat)/i';
}

/** Заменяет строки и комментарии пробелами той же длины — чтобы скобки внутри них не мешали разбору. */
function fz_js_mask( $s ) {
	$out = $s;
	$n   = strlen( $s );
	$i   = 0;
	while ( $i < $n ) {
		$c = $s[ $i ];
		$d = $i + 1 < $n ? $s[ $i + 1 ] : '';
		if ( '/' === $c && '/' === $d ) {
			$e = strpos( $s, "\n", $i );
			$e = false === $e ? $n : $e;
		} elseif ( '/' === $c && '*' === $d ) {
			$e = strpos( $s, '*/', $i + 2 );
			$e = false === $e ? $n : $e + 2;
		} elseif ( '/' === $c && fz_js_regex_allowed( $s, $i ) ) {
			// Регулярное выражение /…/flags: внутри могут быть кавычки и скобки
			$e     = $i + 1;
			$class = false;
			while ( $e < $n && "\n" !== $s[ $e ] ) {
				$ch = $s[ $e ];
				if ( '\\' === $ch ) {
					$e += 2;
					continue;
				}
				if ( '[' === $ch ) {
					$class = true;
				} elseif ( ']' === $ch ) {
					$class = false;
				} elseif ( '/' === $ch && ! $class ) {
					break;
				}
				$e++;
			}
			$e++;
			while ( $e < $n && ctype_alpha( $s[ $e ] ) ) {
				$e++;
			}
			$e = min( $n, $e );
		} elseif ( '"' === $c || "'" === $c || '`' === $c ) {
			$e = $i + 1;
			while ( $e < $n && $s[ $e ] !== $c ) {
				$e += '\\' === $s[ $e ] ? 2 : 1;
			}
			$e = min( $n, $e + 1 );
		} else {
			$i++;
			continue;
		}
		for ( $k = $i; $k < $e; $k++ ) {
			if ( "\n" !== $out[ $k ] ) {
				$out[ $k ] = ' ';
			}
		}
		$i = $e;
	}
	return $out;
}

/** Может ли «/» в этой позиции начинать регулярное выражение (а не деление). */
function fz_js_regex_allowed( $s, $i ) {
	$j = $i - 1;
	while ( $j >= 0 && ctype_space( $s[ $j ] ) ) {
		$j--;
	}
	if ( $j < 0 ) {
		return true;
	}
	if ( false !== strpos( '(,=:[!&|?{};+-*%<>~^', $s[ $j ] ) ) {
		return true;
	}
	return (bool) preg_match( '/(?:^|[^\w$])(return|typeof|case|in|of|void|delete)$/', substr( $s, max( 0, $j - 10 ), $j - max( 0, $j - 10 ) + 1 ) );
}

/** Анализатор одного скрипта. */
class FZ_JS_Reach {
	private $s;
	private $m;
	private $blocks = array(); // [open, close]
	private $memo   = array();

	public function __construct( $src ) {
		$this->s = $src;
		$this->m = fz_js_mask( $src );
		$stack   = array();
		$len     = strlen( $this->m );
		for ( $i = 0; $i < $len; $i++ ) {
			if ( '{' === $this->m[ $i ] ) {
				$stack[] = $i;
			} elseif ( '}' === $this->m[ $i ] && $stack ) {
				$this->blocks[] = array( array_pop( $stack ), $i );
			}
		}
		usort( $this->blocks, function ( $a, $b ) {
			return $b[0] - $a[0]; // самые внутренние — первыми
		} );
	}

	/** Текст перед «{» до предыдущего ; { } — «function name()», «if (…)», «addEventListener('click', function ()». */
	private function head( $open ) {
		$i = $open - 1;
		$depth = 0;
		while ( $i >= 0 ) {
			$ch = $this->m[ $i ];
			if ( ')' === $ch ) {
				$depth++;
			} elseif ( '(' === $ch ) {
				$depth--;
			} elseif ( $depth <= 0 && ( ';' === $ch || '{' === $ch || '}' === $ch ) ) {
				break;
			}
			$i--;
		}
		return substr( $this->s, $i + 1, $open - $i - 1 );
	}

	/** Заголовок оператора, в котором стоит позиция (для однострочных if и &&). */
	private function statement_prefix( $p ) {
		$i = $p - 1;
		while ( $i >= 0 && ! in_array( $this->m[ $i ], array( ';', '{', '}' ), true ) ) {
			$i--;
		}
		return substr( $this->s, $i + 1, $p - $i - 1 );
	}

	/** Текст между позициями без вложенных блоков { … } — только операторы этого уровня. */
	private function top_level( $from, $to ) {
		$out   = '';
		$depth = 0;
		$start = 0;
		for ( $i = $from; $i < $to; $i++ ) {
			$c = $this->m[ $i ];
			if ( '{' === $c ) {
				if ( 0 === $depth ) {
					$start = $i + 1;
				}
				$depth++;
				continue;
			}
			if ( '}' === $c ) {
				$depth = max( 0, $depth - 1 );
				// «if (…) { return; }» — сохраняем return, остальное содержимое блока отбрасываем
				$out .= 0 === $depth && preg_match( '/^\s*return\b[^;]*;?\s*$/', substr( $this->s, $start, $i - $start ) ) ? ' return;' : ';';
				continue;
			}
			if ( 0 === $depth ) {
				$out .= $this->s[ $i ];
			}
		}
		return $out;
	}

	/** 'immediate' | 'gated' | 'unknown' для позиции в коде. */
	public function state_at( $p, $depth = 0 ) {
		if ( $depth > 6 ) {
			return 'unknown';
		}
		$pre = $this->statement_prefix( $p );
		if ( preg_match( '/\bif\s*\((.*)\)/s', $pre, $mm ) && preg_match( fz_js_consent_re(), $mm[1] ) ) {
			return 'gated';
		}
		if ( preg_match( '/&&\s*$/', $pre ) && preg_match( fz_js_consent_re(), $pre ) ) {
			return 'gated';
		}
		foreach ( $this->blocks as $b ) {
			if ( $b[0] >= $p || $b[1] <= $p ) {
				continue;
			}
			$h = $this->head( $b[0] );
			// Ранний выход из функции без согласия: if (!consent) return; — только на верхнем уровне этого блока
			$body = $this->top_level( $b[0] + 1, $p );
			if ( preg_match( '/if\s*\(([^;]*?)\)\s*return\b/s', $body, $rm ) && preg_match( fz_js_consent_re(), $rm[1] ) ) {
				return 'gated';
			}
			if ( preg_match( '/\bif\s*\((.*)\)\s*$/s', $h, $mm ) ) {
				if ( preg_match( fz_js_consent_re(), $mm[1] ) ) {
					return 'gated';
				}
				continue;
			}
			if ( preg_match( '/addEventListener\s*\(\s*["\']([\w:.-]+)["\']/', $h, $ev ) || preg_match( '/\.on(click|submit|change)\s*=/', $h, $ev ) ) {
				if ( ! in_array( strtolower( $ev[1] ), array( 'domcontentloaded', 'load', 'readystatechange', 'pageshow' ), true ) ) {
					return 'gated'; // клик по кнопке, отправка формы, событие согласия
				}
				continue;
			}
			if ( preg_match( '/function\s+([\w$]+)\s*\([^)]*\)\s*$/', $h, $fn ) || preg_match( '/([\w$]+)\s*[:=]\s*(?:async\s+)?function\s*[\w$]*\s*\([^)]*\)\s*$/', $h, $fn ) || preg_match( '/([\w$]+)\s*[:=]\s*(?:async\s*)?\(?[\w$,\s]*\)?\s*=>\s*$/', $h, $fn ) ) {
				return $this->calls_state( $fn[1], $b[0], $depth + 1 );
			}
			// Анонимная функция-обёртка, объект, try, цикл — смотрим выше
		}
		return 'immediate';
	}

	/** Как вызывается функция с этим именем. */
	private function calls_state( $name, $def_pos, $depth ) {
		if ( isset( $this->memo[ $name ] ) ) {
			return $this->memo[ $name ];
		}
		$this->memo[ $name ] = 'gated'; // защита от рекурсии
		$q    = preg_quote( $name, '/' );
		$res  = array();
		$refs = 0;
		if ( preg_match_all( '/(?<![\w$])' . $q . '(?![\w$])/', $this->m, $all, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $all[0] as $hit ) {
				$pos   = $hit[1];
				$after = substr( $this->m, $pos + strlen( $name ), 40 );
				$before = substr( $this->m, max( 0, $pos - 12 ), min( 12, $pos ) );
				if ( preg_match( '/function\s*$/', $before ) || abs( $pos - $def_pos ) < 200 && preg_match( '/^\s*[:=]\s*(async\s+)?(function|\()/', $after ) ) {
					continue; // это само определение
				}
				if ( preg_match( '/^\s*\(/', $after ) ) {
					$res[] = $this->state_at( $pos, $depth );
				} else {
					$refs++; // функцию передали как обработчик или сохранили — вызовут по событию
				}
			}
		}
		if ( in_array( 'immediate', $res, true ) ) {
			$st = 'immediate';
		} elseif ( $res || $refs ) {
			$st = in_array( 'gated', $res, true ) || $refs ? 'gated' : 'unknown';
		} else {
			$st = 'unknown'; // вызов, видимо, в другом файле
		}
		$this->memo[ $name ] = $st;
		return $st;
	}

	public function needle_state( $needle ) {
		$p = stripos( $this->s, $needle );
		return false === $p ? null : $this->state_at( $p );
	}
}

/** Когда загружается каждый найденный счётчик: [название => immediate|gated|unknown]. */
function fz_pd_tracker_states( DOMDocument $dom, $html ) {
	$out = array();
	$scripts = array();
	// Tilda: скрипты с data-tilda-cookie-type ждут согласия, только если в настройках проекта включён cookie-баннер
	// (data-tilda-cookie="yes"); при data-tilda-cookie="no" они выполняются сразу.
	$tilda_gate = (bool) preg_match( '/data-tilda-cookie=["\']yes/i', $html );
	foreach ( $dom->getElementsByTagName( 'script' ) as $s ) {
		$type = strtolower( trim( $s->getAttribute( 'type' ) ) );
		$exec = '' === $type || in_array( $type, array( 'text/javascript', 'application/javascript', 'module' ), true );
		if ( $exec && $tilda_gate && $s->hasAttribute( 'data-tilda-cookie-type' ) && 'necessary' !== strtolower( $s->getAttribute( 'data-tilda-cookie-type' ) ) ) {
			$exec = false;
		}
		$scripts[] = array( $exec, (string) $s->getAttribute( 'src' ), (string) $s->textContent );
	}
	foreach ( sg_pd_trackers() as $needle => $name ) {
		if ( false === stripos( $html, $needle ) ) {
			continue;
		}
		$st = null;
		foreach ( $scripts as $sc ) {
			if ( '' !== $sc[1] && false !== stripos( $sc[1], $needle ) ) {
				$cur = $sc[0] ? 'immediate' : 'gated';
			} elseif ( false !== stripos( $sc[2], $needle ) ) {
				$cur = $sc[0] ? ( new FZ_JS_Reach( $sc[2] ) )->needle_state( $needle ) : 'gated';
			} else {
				continue;
			}
			// худший вариант из всех мест, где встречается счётчик
			$rank = array( 'gated' => 1, 'unknown' => 2, 'immediate' => 3 );
			if ( null === $st || $rank[ $cur ] > $rank[ $st ] ) {
				$st = $cur;
			}
		}
		if ( null === $st ) {
			$st = 'unknown'; // упоминается вне скриптов (например, в разметке баннера)
		}
		$prev = $out[ $name ] ?? null;
		$rank = array( 'gated' => 1, 'unknown' => 2, 'immediate' => 3 );
		if ( null === $prev || $rank[ $st ] > $rank[ $prev ] ) {
			$out[ $name ] = $st;
		}
	}
	// Сторонние скрипты, которые подключает тот же код, что и счётчики (например, CFG.vtrackSrc → injectScript)
	if ( $out ) {
		foreach ( fz_pd_unknown_scripts( $scripts ) as $name => $st ) {
			if ( ! isset( $out[ $name ] ) ) {
				$out[ $name ] = $st;
			}
		}
	}
	return $out;
}

/** Хосты известных сервисов — их не считаем «неизвестными скриптами». */
function fz_pd_known_hosts_re() {
	return '/(^|\.)(yandex\.(ru|net|com)|yastatic\.net|mail\.ru|vk\.com|vk\.ru|userapi\.com|roistat\.com|calltouch\.ru|comagic\.ru|uiscom\.ru|callibri\.ru|google\.com|googletagmanager\.com|google-analytics\.com|gstatic\.com|googleapis\.com|w3\.org|schema\.org|jquery\.com|cloudflare\.com|jsdelivr\.net|unpkg\.com)$/i';
}

/**
 * Внешние скрипты из конфигурации внутри кода счётчиков: адрес .js в строке и место, где он подключается.
 * Возвращает [«host (сторонний скрипт)» => immediate|gated|unknown].
 */
function fz_pd_unknown_scripts( $scripts ) {
	$out = array();
	foreach ( $scripts as $sc ) {
		if ( ! $sc[0] || '' !== $sc[1] || '' === trim( $sc[2] ) ) {
			continue;
		}
		$src = $sc[2];
		$has = false;
		foreach ( array_keys( sg_pd_trackers() ) as $needle ) {
			if ( false !== stripos( $src, $needle ) ) {
				$has = true;
				break;
			}
		}
		if ( ! $has || ! preg_match_all( '~(?:([\w$]+)["\']?\s*:\s*)?["\'](https?:(?:\\\\/|/){2}([a-z0-9.-]+)[^"\'\s]*)["\']~i', $src, $mm, PREG_SET_ORDER ) ) {
			continue;
		}
		$reach = null;
		foreach ( $mm as $m ) {
			$url  = str_replace( '\\/', '/', $m[2] );
			$host = strtolower( $m[3] );
			$key  = $m[1] ?? '';
			if ( preg_match( fz_pd_known_hosts_re(), $host ) || preg_match( '~/crm/(?:form|site_button)/loader_|bitrix24\.~i', $url ) ) {
				continue; // известный сервис или загрузчик Битрикс24 (в том числе коробка на поддомене компании) — он уже учтён как «Виджет Битрикс24»
			}
			$is_script = preg_match( '/\.js(\?|$)/i', $url ) || preg_match( '/src|script|loader|tag/i', $key );
			if ( ! $is_script ) {
				continue;
			}
			$reach = $reach ?: new FZ_JS_Reach( $src );
			$st    = $key ? $reach->needle_state( '.' . $key ) : null;
			if ( null === $st ) {
				$st = $reach->needle_state( $m[2] ) ?: 'unknown';
			}
			$out[ $host . ' (сторонний скрипт)' ] = $st;
		}
	}
	return $out;
}

// ---------------------------------------------------------------- политика

/** Адрес политики по ссылкам на странице. */
function fz_pd_policy_url( DOMDocument $dom, $base ) {
	$l = sg_pd_find_policy_link( $dom, $base );
	return $l ? $l[1] : '';
}

/** Страница (с кешем на время проверки). */
function fz_pd_page( $url, $max = 1048576 ) {
	static $cache = array();
	if ( ! isset( $cache[ $url ] ) ) {
		$cache[ $url ] = fz_try_fetch( $url, $max );
		if ( function_exists( 'fz_pdf_response' ) ) { // политика в PDF — читаем текст, а не байты файла
			$cache[ $url ] = fz_pdf_response( $cache[ $url ], $url, $max );
		}
	}
	return $cache[ $url ];
}

/**
 * Убрать теги, не теряя текст. strip_tags() на битой разметке (лишняя кавычка: class="a"") считает остаток
 * страницы значением атрибута и выбрасывает его целиком — так пропадали баннеры и подвалы. Здесь тег — это
 * просто «<буква…>» до ближайшей «>».
 */
function fz_strip_tags( $html ) {
	$html = preg_replace( '#<!--.*?-->#s', ' ', (string) $html );
	$html = preg_replace( '#<(script|style|noscript|template)\b[^>]*>.*?</\1>#is', ' ', $html );
	return preg_replace( '#</?[a-z!][^>]*>#i', ' ', $html );
}

/** Текст страницы без тегов, скриптов и стилей. */
function fz_pd_plain( $html ) {
	$html = preg_replace( '#<(script|style|noscript)\b[^>]*>.*?</\1>#is', ' ', (string) $html );
	// Блочные теги — граница слов: иначе «cookies</div><div>Правовые» склеится в «cookiesПравовые»
	$html = preg_replace( '#<(?:br|hr|/?(?:p|div|li|ul|ol|h[1-6]|td|th|tr|table|section|article|header|footer|blockquote|figure|figcaption|dt|dd|dl|nav|aside|main|button|option|label))\b[^>]*>#i', ' ', $html );
	$text = html_entity_decode( fz_strip_tags( $html ), ENT_QUOTES, 'UTF-8' );
	return trim( preg_replace( '/\s+/u', ' ', $text ) );
}

/** Сокращения, после которых точка не заканчивает предложение. */
function fz_pd_abbrevs() {
	return array( 'д', 'к', 'корп', 'стр', 'ул', 'г', 'т', 'ст', 'ч', 'п', 'пп', 'пом', 'эт', 'оф', 'кв', 'ком', 'пр', 'просп', 'пер', 'наб', 'ш', 'обл', 'р', 'р-н', 'мкр', 'лит', 'вл', 'стр', 'тел', 'им', 'т.е', 'т.д', 'т.п', 'др', 'руб', 'коп', 'см', 'рис', 'гл', 'абз', 'пл', 'б-р', 'туп', 'тер', 'с', 'дер', 'пос' );
}

/** Первое предложение строки: режем на «. Заглавная», если перед точкой не сокращение и не инициал. */
function fz_pd_first_sentence( $s ) {
	$s = (string) $s;
	if ( preg_match_all( '/([\p{L}.-]*)\.\s+(?=[\p{Lu}«"])/u', $s, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
		foreach ( $mm as $m ) {
			$w = mb_strtolower( $m[1][0] );
			if ( in_array( $w, fz_pd_abbrevs(), true ) || 1 === mb_strlen( $m[1][0] ) || preg_match( '/^\p{Lu}$/u', $m[1][0] ) ) {
				continue;
			}
			return rtrim( substr( $s, 0, $m[0][1] + strlen( $m[1][0] ) ), ' .' );
		}
	}
	return $s;
}

/** Реквизиты оператора из текста политики. */
function fz_pd_operator_from_text( $text ) {
	$op = array();
	if ( preg_match( '/ИНН\s*(?:оператора)?\s*[:№]?\s*(\d{12}|\d{10})(?!\d)/u', $text, $m ) ) {
		$op['inn'] = $m[1];
	}
	if ( preg_match( '/ОГРН(?:ИП)?\s*[:№]?\s*(\d{15}|\d{13})(?!\d)/u', $text, $m ) ) {
		$op['ogrn'] = $m[1];
	}
	// Наименование оператора: из нескольких организаций в тексте (оператор, хостинг, CRM) берём ту, что стоит
	// ближе всего перед ИНН/ОГРН, — реквизиты в политике обычно идут сразу за наименованием оператора.
	$cands = array();
	$res   = array(
		'/\b(ООО|АО|ПАО|ЗАО|НКО|АНО|ФГУП|МУП)\s*[«"“]([^»"”]{2,80})[»"”]/u'                                  => function ( $m ) { return $m[1][0] . ' «' . trim( $m[2][0] ) . '»'; },
		'/Общество с ограниченной ответственностью\s*[«"“]([^»"”]{2,80})[»"”]/u'                               => function ( $m ) { return 'ООО «' . trim( $m[1][0] ) . '»'; },
		'/(?:\bИП|Индивидуальн[а-я]+ предпринимател[а-я]+)\s+([А-ЯЁ][а-яё]+(?:\s+[А-ЯЁ][а-яё]+){1,2}|[А-ЯЁ][а-яё]+\s+[А-ЯЁ]\.\s?[А-ЯЁ]\.)/u' => function ( $m ) { return 'ИП ' . $m[1][0]; },
	);
	foreach ( $res as $re => $fmt ) {
		if ( preg_match_all( $re, $text, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $mm as $m ) {
				$cands[] = array( $m[0][1], $fmt( $m ) );
			}
		}
	}
	if ( $cands ) {
		usort( $cands, function ( $a, $b ) { return $a[0] - $b[0]; } );
		$anchor = null;
		if ( preg_match( '/(?:ИНН|ОГРН(?:ИП)?)\s*[:№]?\s*\d{10,15}/u', $text, $am, PREG_OFFSET_CAPTURE ) ) {
			$anchor = $am[0][1];
		}
		$pick = $cands[0][1];
		if ( null !== $anchor ) {
			foreach ( $cands as $c ) {
				if ( $c[0] <= $anchor && $anchor - $c[0] < 600 ) {
					$pick = $c[1];
				}
			}
		}
		$op['name'] = $pick;
	}
	// Адрес: фактический или почтовый, иначе юридический
	foreach ( array( 'фактическ[а-я]* адрес|почтов[а-я]* адрес', 'юридическ[а-я]* адрес|адрес местонахождения|место нахождения', '(?<![а-я-])адрес' ) as $lbl ) {
		if ( preg_match( '/(?:' . $lbl . ')\s*(?:оператора)?\s*[:—–-]\s*(\d{6}[^;\n]{8,200}|[^;\n]{0,40}г\.\s*[А-ЯЁ][^;\n]{5,200})/iu', $text, $m ) ) {
			$addr = preg_replace( '/\s*[,(;]?\s*(?:адрес электронной|электронн[а-я]* почт|e-?mail|тел\.|телефон|ИНН|ОГРН)[\s\S]*$/iu', '', $m[1] );
			$addr = preg_replace( '/\).*$/u', '', $addr );
			$addr = fz_pd_first_sentence( preg_replace( '/\s+(?:с|для)\s+(?:пометк|отметк)[\s\S]*$/u', '', $addr ) );
			$op['address'] = rtrim( trim( preg_replace( '/\s+/u', ' ', $addr ) ), '.,' );
			break;
		}
	}
	if ( preg_match( '/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/i', $text, $m ) ) {
		$op['email'] = strtolower( $m[0] );
	}
	return $op;
}

/** Сервисы, упоминание которых нужно искать в политике: название => шаблон. */
function fz_pd_service_mentions() {
	return array(
		'Яндекс Метрика'   => '/метрик/u',
		'Top.Mail.Ru'      => '/top\.?mail|топ@?мейл|mail\.ru|ооо «?вк»?|vk company/u',
		'Пиксель VK'       => '/\bvk\b|\bвк\b|вконтакте/u',
		'Roistat'          => '/roistat|ройстат|бизнес-аналитика/u',
		'Calltouch'        => '/calltouch|коллтач/u',
		'CoMagic / UIS'    => '/comagic|uiscom|\buis\b|юаис/u',
		'Callibri'         => '/callibri|каллибри/u',
		'Яндекс SmartCaptcha' => '/smartcaptcha|smart captcha|яндекс\.?облак|yandex cloud|капч/u',
		'Telegram'         => '/telegram|телеграм/u',
	);
}

/** Сервисы, найденные в коде страницы, которые должны быть описаны в документах. */
function fz_pd_extra_services( $html ) {
	$out = array();
	if ( preg_match( '/smartcaptcha|captcha-api\.yandex/i', $html ) ) {
		$out[] = 'Яндекс SmartCaptcha';
	}
	return $out;
}

/** Признаки пересылки заявок в Telegram. */
function fz_pd_telegram_signs( $html ) {
	return (bool) preg_match( '/wpcf7tg|cf7-?telegram|cf7tg|contact-form-7-telegram|tg_sending|api\.telegram\.org\/bot/i', (string) $html );
}

/** Факты, которые проверка 152-ФЗ берёт из политики и сравнивает с сайтом. */
function fz_pd_policy_issues( $text, $ctx ) {
	$low   = mb_strtolower( $text );
	$items = array();
	// Обещание загружать аналитику после согласия при счётчиках, которые грузятся сразу
	if ( ! empty( $ctx['immediate'] ) && preg_match( '/(после|до)\s+(получения\s+|нажатия\s+|выбора\s+)?(согласия|«?принять)|только\s+с\s+(вашего\s+|согласия)/u', $low ) ) {
		$items[] = sg_item( false, 'Политика обещает подключать аналитику только после согласия, а на сайте ' . implode( ', ', $ctx['immediate'] ) . ( count( $ctx['immediate'] ) > 1 ? ' загружаются' : ' загружается' ) . ' сразу' );
	}
	if ( preg_match( '/обезличенн[а-я]*\s+(сведени|данн)[а-я]*[^.]{0,80}(ip|cookie|куки)|(ip|cookie|куки)[^.]{0,80}обезличенн/u', $low ) ) {
		$items[] = sg_item( false, 'IP-адрес и cookie названы «обезличенными» — по 152-ФЗ это персональные данные' );
	}
	if ( preg_match( '/instagram|инстаграм|facebook|фейсбук|\bmeta\b/u', $low ) ) {
		$items[] = sg_item( false, 'Политика упоминает Instagram или Facebook: это передача данных в США, а Meta признана в РФ экстремистской организацией' );
	}
	foreach ( (array) ( $ctx['services'] ?? array() ) as $svc ) {
		$re = fz_pd_service_mentions()[ $svc ] ?? '';
		if ( ! $re && preg_match( '/^([a-z0-9-]+)\.[^ ]+ \(сторонний скрипт\)$/', $svc, $hm ) ) {
			$re = '/' . preg_quote( $hm[1], '/' ) . '/u';
		}
		if ( $re && ! preg_match( $re, $low ) ) {
			$items[] = sg_item( false, "На сайте подключён сервис «{$svc}», но политика его не упоминает" );
		}
	}
	// Противоречие: «не распространяются», а на сайте отзывы и сотрудники
	if ( ! empty( $ctx['publish'] ) && fz_pd_says_no_dissemination( $low ) ) {
		$items[] = sg_item( false, 'Политика утверждает, что данные не распространяются, а на сайте публикуются отзывы или сотрудники' );
	} elseif ( fz_pd_says_no_dissemination( $low ) && preg_match( '/отзыв[а-я]*[^.]{0,60}(публику|размеща)|(публику|размеща)[а-я]*[^.]{0,60}отзыв/u', $low ) ) {
		$items[] = sg_item( false, 'Политика одновременно говорит о публикации отзывов и о том, что данные не распространяются' );
	}
	// Технические дефекты текста
	$typos = array();
	if ( preg_match_all( '/[a-z]{3,}[а-яё]{2,}|[а-яё]{3,}[a-z]{3,}/iu', $text, $tm ) ) {
		foreach ( array_unique( $tm[0] ) as $w ) {
			if ( ! preg_match( '/^(e?mail|web|ip|id|it)/i', $w ) ) {
				$typos[] = '«' . $w . '»';
			}
		}
	}
	if ( preg_match_all( '/[^\s(]{0,25}(?:,\s*\)|\(\s*\)|\(\s*,)/u', $text, $tm ) ) {
		foreach ( array_unique( $tm[0] ) as $w ) {
			$typos[] = '«' . trim( $w ) . '»';
		}
	}
	if ( $typos ) {
		$items[] = sg_item( false, 'Опечатки и пропуски в тексте: ' . implode( ', ', array_slice( $typos, 0, 5 ) ) );
	}
	// Незаконченная фраза: предложение обрывается на предлоге или союзе
	// Однобуквенные «к.», «с.», «о.» не берём — это сокращения (корпус, село, остров); после точки должно начинаться новое предложение
	if ( preg_match( '/[^.;:\n]{0,40}\s(и|или|а также|в|на|по|для|от|об|при|через|либо|в том числе)\s*[.;](?!\s*[\p{Ll}\d(«"])/u', $text, $um ) ) {
		$items[] = sg_item( false, 'Фраза обрывается на полуслове: «…' . trim( $um[0] ) . '»' );
	}
	// Дата предыдущей редакции позже текущей или в будущем
	$cur  = preg_match( '/(?<!предыдущ[а-я]{2} )редакци[яи]\s+(от\s+)?(\d{2}\.\d{2}\.\d{4})/u', $low, $cm ) ? fz_pd_date( $cm[2] ) : '';
	$prev = preg_match( '/предыдущ[а-я]*\s+редакци[а-я]*[^0-9]{0,20}(\d{2}\.\d{2}\.\d{4})/u', $low, $pm ) ? fz_pd_date( $pm[1] ) : '';
	if ( $prev && ( ( $cur && $prev >= $cur ) || $prev > wp_date( 'Y-m-d' ) ) ) {
		$items[] = sg_item( false, 'Дата предыдущей редакции (' . $pm[1] . ') ' . ( $cur && $prev >= $cur ? 'не раньше текущей (' . $cm[2] . ')' : 'ещё не наступила' ) );
	}
	return $items;
}

// ---------------------------------------------------------------- дополнительные пункты

/** Пересылка заявок в Telegram — первичная запись данных за рубежом. */
function fz_pd_check_telegram( $pages_html ) {
	$where = array();
	foreach ( $pages_html as $path => $html ) {
		if ( fz_pd_telegram_signs( $html ) ) {
			$where[] = $path;
		}
	}
	if ( ! $where ) {
		return null;
	}
	return sg_result( 'telegram', 'Пересылка заявок в Telegram', 'warn', 'Заявки с сайта пересылаются в Telegram',
		array(
			sg_item( false, 'Формы отправляют заявки через интеграцию с Telegram (страницы: ' . implode( ', ', array_slice( $where, 0, 4 ) ) . ( count( $where ) > 4 ? ' и др.' : '' ) . '). Серверы Telegram находятся за рубежом' ),
			sg_item( null, 'С сайта нельзя проверить, записывается ли заявка сначала в российскую базу (CRM, база сайта) и только потом копия уходит в Telegram' ),
		),
		'Отправляйте в Telegram только уведомление без персональных данных («Новая заявка №…, смотрите в CRM») и убедитесь, что каждая заявка сначала записывается в базу в России.' );
}

/** Вебвизор и поля форм. */
function fz_pd_check_webvisor( $html, $states ) {
	if ( ! isset( $states['Яндекс Метрика'] ) || ! preg_match( '/webvisor\s*:\s*(true|1)/i', $html ) ) {
		return null;
	}
	$safe = (bool) preg_match( '/ym-disable-keys|ym-hide-content/i', $html );
	return sg_result( 'webvisor', 'Вебвизор и поля форм', $safe ? 'ok' : 'warn',
		$safe ? 'Вебвизор не записывает содержимое полей форм' : 'Вебвизор может записывать то, что посетители вводят в формы',
		array( sg_item( $safe, $safe ? 'Поля форм отмечены классом ym-disable-keys — Вебвизор не сохраняет введённые данные' : 'В Метрике включён Вебвизор, а поля форм не отмечены классом ym-disable-keys' ) ),
		'Добавьте полям с именем, телефоном и email класс ym-disable-keys, чтобы записи Вебвизора не содержали персональных данных.' );
}

/** Страницы команды и отзывов — распространение данных (ст. 10.1). */
function fz_pd_check_publish( DOMDocument $dom, $base, $ptext = '' ) {
	$host  = wp_parse_url( $base, PHP_URL_HOST );
	$found = array();
	foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
		$href = WP_Http::make_absolute_url( $a->getAttribute( 'href' ), rtrim( $base, '/' ) . '/' );
		if ( wp_parse_url( $href, PHP_URL_HOST ) !== $host ) {
			continue;
		}
		$path = (string) wp_parse_url( $href, PHP_URL_PATH );
		$sig  = mb_strtolower( trim( $a->textContent ) . ' ' . $path );
		if ( preg_match( '/\/(team|komanda|nasha-komanda|sotrudniki|staff|reviews|otzyvy|otzivy|testimonials|residents|rezidenty|members|uchastniki|speakers|spikery|experts|eksperty)\b|^(команда|наша команда|сотрудники|отзывы|отзывы клиентов|резиденты|участники|спикеры|эксперты)\b/u', $sig ) ) {
			$found[ $path ] = true;
		}
	}
	if ( ! $found ) {
		return null;
	}
	$items = array(
		sg_item( false, 'Страницы: ' . implode( ', ', array_slice( array_keys( $found ), 0, 4 ) ) . ' — на них публикуют имена, фото и видео людей (сотрудники, клиенты, резиденты, спикеры) — это распространение персональных данных' ),
	);
	$low = mb_strtolower( (string) $ptext );
	$described = '' !== $low && ! fz_pd_says_no_dissemination( $low ) && preg_match( '/10\.1|данные,? разрешенн|данные,? разрешённ|для распространения/u', $low );
	if ( $described ) {
		$items[] = sg_item( true, 'Политика описывает распространение данных по ст. 10.1' );
	} elseif ( '' !== $low ) {
		if ( fz_pd_says_no_dissemination( $low ) ) {
			$items[] = sg_item( false, 'Политика утверждает, что персональные данные не распространяются, — это противоречит публикации на сайте' );
		} elseif ( ! preg_match( '/распространени|10\.1/u', $low ) ) {
			$items[] = sg_item( false, 'Политика не описывает распространение данных (ст. 10.1)' );
		}
	}
	$items[] = sg_item( null, 'С сайта нельзя проверить, есть ли у оператора отдельные согласия на распространение этих данных' );
	if ( $described ) {
		return sg_result( 'publish', 'Публикация отзывов и данных людей', 'manual', 'Проверьте согласия на распространение данных людей, опубликованных на сайте', $items,
			'Убедитесь, что у каждого, чьи имя, фото или должность опубликованы, есть отдельное согласие на распространение (ст. 10.1 152-ФЗ) с перечнем данных, условиями и запретами — оформленное отдельно от других согласий.' );
	}
	return sg_result( 'publish', 'Публикация отзывов и данных людей', 'warn', 'На сайте публикуются отзывы или данные людей', $items,
		'Получите у сотрудников и клиентов отдельные согласия на распространение (ст. 10.1 152-ФЗ) с перечнем данных и запретами, опишите публикацию в политике и уберите из неё фразу «персональные данные не распространяются».' );
}

/** Политика утверждает, что данные не распространяются. */
function fz_pd_says_no_dissemination( $low ) {
	if ( ! preg_match_all( '/(?:персональн[а-я ]{0,20}данн[а-я]*|данн[а-я]*)[^.]{0,40}не\s+(?:распространя|публику)[^.]{0,80}|распространени[ея][^.]{0,30}не\s+(?:осуществля|производ)[^.]{0,80}/u', $low, $mm, PREG_OFFSET_CAPTURE ) ) {
		return false;
	}
	foreach ( $mm[0] as $m ) {
		$before = mb_scrub( substr( $low, max( 0, $m[1] - 120 ), min( 120, $m[1] ) ), "UTF-8" );
		// «обязаны не раскрывать и не распространять без согласия» — это обязанность из ст. 7, а не отказ от распространения
		if ( preg_match( '/без\s+(?:письменного\s+)?согласи|если иное не предусмотрено/u', $m[0] ) || preg_match( '/обязан[а-я]*[^.]{0,100}$/u', $before ) ) {
			continue;
		}
		return true;
	}
	return false;
}

/** Внутренние страницы из карты сайта. */
function fz_pd_sitemap_pages( $base, $limit = 10 ) {
	$host = wp_parse_url( $base, PHP_URL_HOST );
	$urls = array();
	foreach ( array( '/wp-sitemap.xml', '/sitemap.xml', '/sitemap_index.xml' ) as $path ) {
		$r = fz_try_fetch( $base . $path, 1048576 );
		if ( ! $r || 200 !== $r[0] || false === stripos( $r[2], '<loc>' ) ) {
			continue;
		}
		preg_match_all( '#<loc>\s*([^<\s]+)\s*</loc>#i', $r[2], $m );
		$locs = $m[1];
		// Индекс карт: берём первую карту страниц
		if ( false !== stripos( $r[2], '<sitemapindex' ) ) {
			$sub = '';
			foreach ( $locs as $l ) {
				if ( preg_match( '/page|posts-page|pages/i', $l ) ) {
					$sub = $l;
					break;
				}
			}
			$sub  = $sub ? $sub : ( $locs[0] ?? '' );
			$r2   = $sub ? fz_try_fetch( html_entity_decode( $sub ), 1048576 ) : null;
			$locs = array();
			if ( $r2 && 200 === $r2[0] && preg_match_all( '#<loc>\s*([^<\s]+)\s*</loc>#i', $r2[2], $m2 ) ) {
				$locs = $m2[1];
			}
		}
		foreach ( $locs as $l ) {
			$l = html_entity_decode( $l );
			if ( wp_parse_url( $l, PHP_URL_HOST ) === $host && ! preg_match( '/\.(xml|pdf|jpe?g|png|zip|docx?)$/i', $l ) && rtrim( $l, '/' ) !== rtrim( $base, '/' ) ) {
				$urls[ strtok( $l, '#' ) ] = true;
			}
			if ( count( $urls ) >= $limit ) {
				break;
			}
		}
		break;
	}
	return array_keys( $urls );
}

// ---------------------------------------------------------------- формы, документы и обязанности оператора

/** Даты «02.11.2026» или «2026-11-02» → Y-m-d. */
function fz_pd_date( $s ) {
	if ( preg_match( '/(\d{4})-(\d{2})-(\d{2})/', $s, $m ) ) {
		return "$m[1]-$m[2]-$m[3]";
	}
	if ( preg_match( '/(\d{2})\.(\d{2})\.(\d{4})/', $s, $m ) ) {
		return "$m[3]-$m[2]-$m[1]";
	}
	return '';
}

/** Что есть в формах на всех проверенных страницах. */
function fz_pd_forms_scan( $pages_html, $base ) {
	$out = array( 'forms' => 0, 'pages' => 0, 'third' => array(), 'versions' => array(), 'ads' => array(), 'consent_url' => '', 'ads_url' => '' );
	foreach ( $pages_html as $path => $html ) {
		if ( ! $html ) {
			continue;
		}
		$dom   = sg_pd_load_dom( $html );
		$xp    = new DOMXPath( $dom );
		$forms = $dom->getElementsByTagName( 'form' );
		if ( $forms->length ) {
			$out['pages']++;
		}
		foreach ( $forms as $f ) {
			$out['forms']++;
			foreach ( $xp->query( './/input|.//textarea', $f ) as $in ) {
				$name = strtolower( $in->getAttribute( 'name' ) );
				$sig  = mb_strtolower( $name . ' ' . $in->getAttribute( 'placeholder' ) . ' ' . $in->getAttribute( 'aria-label' ) );
				$type = strtolower( $in->getAttribute( 'type' ) );
				if ( 'hidden' === $type ) {
					if ( preg_match( '/consent[-_]?version|soglasie[-_]?version|policy[-_]?version/', $name ) && '' !== $in->getAttribute( 'value' ) ) {
						$out['versions'][ $in->getAttribute( 'value' ) ] = true;
					}
					continue;
				}
				if ( 'checkbox' === $type ) {
					$label = '';
					for ( $p = $in->parentNode, $i = 0; $p && $i < 3 && mb_strlen( trim( $label ) ) < 15; $p = $p->parentNode, $i++ ) {
						$label = $p->textContent;
					}
					if ( preg_match( '/ad[-_]?consent|advert|marketing|newsletter|subscri|mailing|рассылк|реклам/u', $sig . ' ' . mb_strtolower( $label ) ) ) {
						$out['ads'][] = array( 'path' => $path, 'required' => $in->hasAttribute( 'required' ), 'checked' => $in->hasAttribute( 'checked' ) );
					}
					continue;
				}
				if ( $in->hasAttribute( 'required' ) && preg_match( '/referal|referr|recommend|рекоменд|кто (вас|нас) (направил|посоветовал)|данные друга|телефон друга|имя друга/u', $sig ) ) {
					$out['third'][ $path ] = trim( $in->getAttribute( 'placeholder' ) ) ?: $name;
				}
			}
			foreach ( $xp->query( './/a', $f ) as $a ) {
				$href = WP_Http::make_absolute_url( $a->getAttribute( 'href' ), rtrim( $base, '/' ) . '/' );
				$sig  = mb_strtolower( $a->textContent . ' ' . $href );
				if ( ! $out['ads_url'] && preg_match( '/реклам|рассылк|rassylk|reklam|advert|marketing|newsletter/u', $sig ) ) {
					$out['ads_url'] = $href;
				} elseif ( ! $out['consent_url'] && preg_match( '/согласи|soglasi|consent/u', $sig ) ) {
					$out['consent_url'] = $href;
				}
			}
		}
	}
	return $out;
}

/** Документ согласия: обязательные сведения и все, кому передаются данные из форм. */
function fz_pd_check_consent_doc( $url, $text, $services ) {
	if ( ! $url ) {
		return null;
	}
	$t = 'Согласие: обработчики и получатели';
	if ( '' === $text ) {
		return sg_result( 'consent_doc', $t, 'warn', 'Документ согласия по ссылке из формы не открывается', array( sg_item( false, $url ) ),
			'Проверьте ссылку на документ согласия в формах.' );
	}
	$low   = mb_strtolower( $text );
	$items = array();
	$need  = array(
		'оператор с ИНН или ОГРН'            => '/инн|огрн/u',
		'цели обработки'                     => '/цел[ьиея]/u',
		'перечень данных'                    => '/перечень|имя|телефон|e-?mail|почт/u',
		'срок действия согласия'             => '/срок|действует (до|в течение)/u',
		'способ отзыва согласия'             => '/отзыв|отозва/u',
	);
	$miss = 0;
	foreach ( $need as $label => $re ) {
		if ( ! preg_match( $re, $low ) ) {
			$miss++;
			$items[] = sg_item( false, 'В согласии не указан(а) ' . $label );
		}
	}
	if ( ! $miss ) {
		$items[] = sg_item( true, 'Согласие оформлено отдельным документом: указаны оператор, цели, перечень данных, срок и способ отзыва' );
	}
	$gaps = 0;
	foreach ( $services as $svc ) {
		$re = fz_pd_service_mentions()[ $svc ] ?? '';
		if ( $re && ! in_array( $svc, array( 'Яндекс Метрика', 'Top.Mail.Ru', 'Пиксель VK' ), true ) && ! preg_match( $re, $low ) ) {
			$gaps++;
			if ( 'Яндекс SmartCaptcha' === $svc ) {
				$items[] = sg_item( false, 'Технические данные посетителя (IP-адрес, сведения о браузере) получает Яндекс SmartCaptcha (ООО «Яндекс.Облако»), но согласие не называет её обработчиком' );
			} elseif ( false !== strpos( $svc, '(сторонний скрипт)' ) ) {
				$items[] = sg_item( false, "Данные о посещении получает {$svc}, но согласие его не называет" );
			} else {
				$items[] = sg_item( false, "Данные из форм получает «{$svc}», но согласие его не называет" );
			}
		}
	}
	if ( preg_match( '/партн[её]р[а-я]*(?![^.;]{0,80}(ооо|ао|llc|ltd|limited|co\.|inc|gmbh|«))/u', $low ) ) {
		$gaps++;
		$items[] = sg_item( false, 'Получатели названы обобщённо («партнёры») — без наименований и адресов' );
	}
	$bad = $miss + $gaps;
	return sg_result( 'consent_doc', $t, $bad ? ( $miss >= 2 ? 'fail' : 'warn' ) : 'ok',
		$bad ? ( $gaps ? 'Согласие не называет всех, кому передаются данные' : 'В согласии не хватает обязательных сведений' ) : 'Согласие называет оператора и всех получателей',
		$items,
		'Перечислите в согласии всех, кому поручена обработка или передаются данные: наименования и адреса (CRM, коллтрекинг, мессенджеры, партнёры за рубежом). SmartCaptcha (ООО «Яндекс.Облако») укажите как обработчика технических данных — IP-адреса и сведений о браузере. Список в согласии и в политике должен совпадать.' );
}

/** Трансграничная передача: что заявлено в политике и что видно на сайте. */
function fz_pd_check_crossborder( $ptext, $foreign, $telegram ) {
	if ( '' === $ptext ) {
		return null;
	}
	$low    = mb_strtolower( $ptext );
	$abroad = $foreign;
	if ( $telegram ) {
		$abroad[] = 'Telegram (ОАЭ)';
	}
	$t     = 'Трансграничная передача';
	$items = array();
	$none  = (bool) preg_match( '/трансграничн[а-я ]{0,60}не (осуществля|производ|ведётся|ведется)|не (осуществля|производ)[а-я ]{0,40}трансграничн/u', $low );
	$countries = array(
		'Казахстан' => '/казахстан/u', 'Беларусь' => '/беларус|белорус/u', 'Армения' => '/армени/u', 'Узбекистан' => '/узбекистан/u', 'Киргизия' => '/киргиз|кыргыз/u',
		'Корея' => '/коре[яи]/u', 'Китай' => '/китай|китае|кнр\b/u', 'ОАЭ' => '/оаэ|эмират/u', 'Турция' => '/турци/u', 'США' => '/сша\b|соединённых штат|соединенных штат/u',
		'Германия' => '/германи/u', 'Нидерланды' => '/нидерланд/u', 'Япония' => '/япони/u', 'Грузия' => '/грузи[яи]/u', 'Израиль' => '/израил/u',
	);
	$found = array();
	foreach ( $countries as $name => $re ) {
		if ( preg_match( $re, $low ) ) {
			$found[] = $name;
		}
	}
	if ( $none ) {
		if ( $abroad ) {
			return sg_result( 'crossborder', $t, 'warn', 'Политика отрицает передачу за рубеж, а на сайте она есть',
				array( sg_item( false, 'В политике: «трансграничная передача не осуществляется»' ), sg_item( false, 'На сайте данные уходят за рубеж: ' . implode( ', ', $abroad ) ) ),
				'Уберите иностранные сервисы. Если передача за рубеж всё же нужна, опишите её в политике и подайте уведомление о трансграничной передаче в Роскомнадзор — но помните, что уведомление не отменяет локализацию: первичный сбор данных россиян — только в базы в России (ч. 5 ст. 18).' );
		}
		return sg_result( 'crossborder', $t, 'ok', 'Передачи за рубеж нет — и политика это подтверждает',
			array( sg_item( true, 'Политика указывает, что трансграничная передача не осуществляется, иностранных сервисов на сайте не найдено' ) ), '' );
	}
	if ( ! $found && ! preg_match( '/трансграничн/u', $low ) ) {
		if ( ! $abroad ) {
			return null;
		}
		return sg_result( 'crossborder', $t, 'warn', 'Данные уходят за рубеж, а политика об этом молчит',
			array( sg_item( false, 'На сайте: ' . implode( ', ', $abroad ) ), sg_item( false, 'В политике нет раздела о трансграничной передаче' ) ),
			'Опишите в политике страны и получателей и подайте уведомление о трансграничной передаче в Роскомнадзор. Сервисы, которые сами собирают данные посетителей за рубежом (например, Google Analytics), уведомление не узаконивает: их нужно убрать или заменить (ч. 5 ст. 18).' );
	}
	$bad = 0;
	if ( $found ) {
		$items[] = sg_item( true, 'В политике указаны страны: ' . implode( ', ', $found ) );
	}
	if ( preg_match( '/уведомлени[а-я]*[^.]{0,80}№\s*\d{4,}/u', $low ) ) {
		$items[] = sg_item( true, 'Указан номер уведомления Роскомнадзора о трансграничной передаче' );
	} else {
		$bad++;
		$items[] = sg_item( null, 'Номер уведомления о трансграничной передаче в политике не найден — проверьте, подано ли оно' );
	}
	// Получатели: «представительства», «партнёры», «офис» без наименования рядом со страной
	$vague = array();
	foreach ( $found as $name ) {
		if ( preg_match( '/(представительств|партн[её]р|офис|филиал|компани)[^.;«"]{0,80}(?:' . substr( $countries[ $name ], 1, -2 ) . ')/u', $low ) ) {
			$vague[] = $name;
		}
	}
	if ( $vague ) {
		$bad++;
		$items[] = sg_item( false, 'Получатели не названы (только «представительства» или «партнёры»): ' . implode( ', ', $vague ) );
	}
	if ( $telegram && ! preg_match( '/оаэ|эмират|telegram|телеграм/u', $low ) ) {
		$bad++;
		$items[] = sg_item( false, 'Заявки пересылаются в Telegram (ОАЭ), но политика эту передачу не описывает' );
	}
	foreach ( $foreign as $svc ) {
		if ( ! preg_match( '/' . preg_quote( mb_strtolower( explode( ' ', $svc )[0] ), '/' ) . '/u', $low ) ) {
			$bad++;
			$items[] = sg_item( false, "На сайте подключён «{$svc}», но политика не описывает передачу через него" );
		}
	}
	if ( preg_match( '/instagram|инстаграм|facebook|фейсбук/u', $low ) && ! preg_match( '/сша|соединённых штат|соединенных штат/u', $low ) ) {
		$bad++;
		$items[] = sg_item( false, 'Политика упоминает Instagram или Facebook (Meta, США), но США среди стран не указаны' );
	}
	return array( 'flags' => array( 'countries' => $found ) ) + sg_result( 'crossborder', $t, $bad ? 'warn' : 'ok', $bad ? 'Получатели за рубежом описаны неполно' : 'Трансграничная передача описана',
		$items,
		'Назовите в политике и согласии всех получателей за рубежом: наименование, адрес, цель и состав данных — и сверьте с текстом уведомления в Роскомнадзор. Передавать данные в страны без «адекватной защиты» можно не раньше чем через 10 рабочих дней после уведомления.' );
}

/** Обязательные поля с данными других людей (кто порекомендовал, данные друга). */
function fz_pd_check_third_party( $scan ) {
	if ( ! $scan['third'] ) {
		return null;
	}
	$items = array();
	foreach ( array_slice( $scan['third'], 0, 4, true ) as $path => $label ) {
		$items[] = sg_item( false, "$path: обязательное поле «{$label}» — человек, чьи данные вводят, согласия не давал" );
	}
	return sg_result( 'third_party', 'Сбор данных третьих лиц', 'warn', 'Формы требуют данные людей, которые не давали согласия', $items,
		'Сделайте поле необязательным и добавьте подсказку «укажите, только если человек согласен». Если данные всё же нужны — уведомите этого человека об обработке (ч. 3 ст. 18 152-ФЗ).' );
}

/** Версия согласия в формах — доказательство того, на каких условиях оно получено. */
function fz_pd_check_consent_version( $scan, $consent_text ) {
	if ( ! $scan['versions'] ) {
		return null;
	}
	$vers  = array_keys( $scan['versions'] );
	$items = array( sg_item( true, 'Формы передают версию согласия: ' . implode( ', ', array_slice( $vers, 0, 3 ) ) ) );
	$bad   = 0;
	if ( count( $vers ) > 1 ) {
		$bad++;
		$items[] = sg_item( false, 'На разных формах указаны разные версии согласия' );
	}
	$doc = '';
	if ( preg_match( '/(редакци[яи]|версия|действует)\s*(от|с)?\s*(\d{2}\.\d{2}\.\d{4})/u', mb_strtolower( $consent_text ), $m ) ) {
		$doc = fz_pd_date( $m[3] );
	}
	$form = fz_pd_date( implode( ' ', $vers ) );
	if ( $doc && $form && $form < $doc ) {
		$bad++;
		$items[] = sg_item( false, 'Версия в формах (' . wp_date( 'd.m.Y', strtotime( $form ) ) . ') старше действующей редакции согласия (' . wp_date( 'd.m.Y', strtotime( $doc ) ) . ')' );
	}
	return sg_result( 'consent_proof', 'Доказательство согласия', $bad ? 'warn' : 'ok', $bad ? 'Версия согласия в формах устарела' : 'Версия согласия в формах актуальна', $items,
		'Обновляйте версию согласия в формах при каждой новой редакции и храните архив редакций с датами.' );
}

/** Согласие на рекламную рассылку. */
function fz_pd_check_ads( $scan ) {
	if ( ! $scan['ads'] ) {
		return null;
	}
	$req = array_filter( $scan['ads'], function ( $a ) { return $a['required']; } );
	$pre = array_filter( $scan['ads'], function ( $a ) { return $a['checked']; } );
	$items = array();
	$items[] = sg_item( ! $req, $req ? 'Галочка согласия на рекламу обязательна для отправки формы — согласие на рекламу должно быть добровольным' : 'Галочка согласия на рекламу необязательная' );
	$items[] = sg_item( ! $pre, $pre ? 'Галочка согласия на рекламу отмечена заранее' : 'Галочка не отмечена заранее' );
	$items[] = sg_item( $scan['ads_url'] ? true : null, $scan['ads_url'] ? 'Есть отдельный документ согласия на рекламу' : 'Ссылки на отдельный документ согласия на рекламу рядом с галочкой не найдено' );
	$bad = $req || $pre;
	return sg_result( 'ads_consent', 'Согласие на рекламу', $bad ? 'warn' : 'ok', $bad ? 'Согласие на рекламу получено не добровольно' : 'Согласие на рекламу оформлено отдельно и добровольно', $items,
		'Сделайте отдельную необязательную галочку согласия на рекламу, не отмечайте её заранее и дайте ссылку на отдельный документ (ст. 15 152-ФЗ, ст. 18 закона «О рекламе»).' );
}

/** Права субъектов и сроки ответа — по тексту политики. */
function fz_pd_check_rights( $ptext ) {
	if ( '' === $ptext ) {
		return null;
	}
	$low  = mb_strtolower( $ptext );
	$need = array(
		'ответ на запрос — 10 рабочих дней'           => '/10\s*(\(десяти\)\s*)?рабочих дней|десяти рабочих дней/u',
		'уничтожение после отзыва согласия — 30 дней' => '/30\s*(\(тридцати\)\s*)?дней|тридцати дней/u',
		'право отозвать согласие'                      => '/отзыв|отозва/u',
		'право обжаловать действия в Роскомнадзоре или суде' => '/обжал|роскомнадзор|в суд/u',
	);
	$items = array();
	$miss  = 0;
	foreach ( $need as $label => $re ) {
		$ok      = (bool) preg_match( $re, $low );
		$miss   += $ok ? 0 : 1;
		$items[] = sg_item( $ok, ( $ok ? 'Указано: ' : 'Не указано: ' ) . $label );
	}
	return sg_result( 'rights', 'Права субъектов и сроки', $miss ? 'warn' : 'ok', $miss ? 'Права и сроки описаны не полностью' : 'Права субъектов и сроки описаны', $items,
		'Укажите в политике права субъекта и сроки: ответ на запрос — 10 рабочих дней (можно продлить на 5), уточнение — 7 рабочих дней, уничтожение после отзыва согласия — 30 дней.' );
}

/** Ответственный за обработку и порядок действий при утечке — по тексту политики. */
function fz_pd_check_org( $ptext ) {
	if ( '' === $ptext ) {
		return null;
	}
	$low  = mb_strtolower( $ptext );
	$need = array(
		'назначен ответственный за организацию обработки' => '/ответственн[а-я]*\s+(лиц[оа]\s+)?за\s+(организацию\s+)?обработк/u',
		'уведомление Роскомнадзора об инциденте за 24 часа' => '/24\s*час|двадцати четырёх час|двадцати четырех час|сутки|суток/u',
		'отчёт о расследовании инцидента за 72 часа'        => '/72\s*час|семидесяти двух час/u',
	);
	$items = array();
	$miss  = 0;
	foreach ( $need as $label => $re ) {
		$ok      = (bool) preg_match( $re, $low );
		$miss   += $ok ? 0 : 1;
		$items[] = sg_item( $ok, ( $ok ? 'Указано: ' : 'Не указано: ' ) . $label );
	}
	return sg_result( 'org', 'Ответственный и действия при утечке', $miss ? 'warn' : 'ok', $miss ? 'Не описаны ответственный или порядок действий при утечке' : 'Ответственный и порядок действий при утечке описаны', $items,
		'Назначьте ответственного за организацию обработки (ст. 22.1) и опишите в политике уведомление Роскомнадзора об утечке: в течение 24 часов и о результатах расследования — в течение 72 часов (ч. 3.1 ст. 21).' );
}
