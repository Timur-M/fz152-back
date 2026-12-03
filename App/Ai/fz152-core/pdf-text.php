<?php
/**
 * Текст из PDF без внешних программ и библиотек — для политик и согласий, которые сайты публикуют в PDF
 * (например, /images/sopd.pdf). Раньше такой документ читался как HTML и превращался в мусор, а проверка
 * писала «политика не загрузилась».
 *
 * Что умеет: сжатые потоки (FlateDecode), объекты внутри потоков объектов (PDF 1.5+), шрифты с картой
 * ToUnicode (так сохраняют Word, LibreOffice, браузеры — русский текст), простые шрифты с кодировкой
 * WinAnsi/cp1251 и /Differences. Порядок страниц — по дереву /Pages. Сканы без текстового слоя не распознаёт.
 */

defined( 'ABSPATH' ) || defined( 'FZ152_CORE' ) || exit;

/** Похоже ли тело ответа на PDF. */
function fz_pdf_is( $body ) {
	return is_string( $body ) && 0 === strncmp( ltrim( substr( $body, 0, 1024 ) ), '%PDF', 4 );
}

/** Текст PDF (абзацы через перевод строки) или '' если текста нет / формат не разобран. */
function fz_pdf_text( $data, $max_pages = 60 ) {
	if ( ! fz_pdf_is( $data ) ) {
		return '';
	}
	$p = new FZ_PDF_Text( $data );
	try {
		return $p->text( $max_pages );
	} catch ( Throwable $e ) {
		return '';
	}
}

/** PDF как простая HTML-страница — чтобы его читали те же функции, что и обычные страницы сайта. */
function fz_pdf_as_html( $data ) {
	$t = fz_pdf_text( $data );
	if ( '' === $t ) {
		return '';
	}
	$out = '';
	foreach ( preg_split( '/\n{2,}/', $t ) as $par ) {
		$out .= '<p>' . nl2br( htmlspecialchars( trim( $par ), ENT_QUOTES, 'UTF-8' ) ) . "</p>\n";
	}
	return "<!doctype html><html><head><meta charset=\"utf-8\"><title>PDF</title></head><body data-fz-pdf=\"1\">\n" . $out . '</body></html>';
}

/**
 * Ответ [status, headers, body, final] с PDF → тот же ответ, где body — текст PDF как HTML.
 * Если PDF обрезан лимитом загрузки — докачиваем целиком (до 8 МБ). Не PDF — возвращаем как есть.
 */
function fz_pdf_response( $r, $url, $max ) {
	if ( ! is_array( $r ) || ! fz_pdf_is( $r[2] ?? '' ) ) {
		return $r;
	}
	if ( strlen( $r[2] ) >= $max && $max < 8388608 && function_exists( 'fz_try_fetch' ) ) {
		$full = fz_try_fetch( $url, 8388608 );
		if ( $full && fz_pdf_is( $full[2] ) ) {
			$r = $full;
		}
	}
	$html          = fz_pdf_as_html( $r[2] );
	$r[1]['x-fz-pdf'] = array( '' === $html ? 'no-text' : 'text' );
	$r[2]          = '' !== $html ? $html : '<!doctype html><html><body data-fz-pdf="0"></body></html>';
	return $r;
}

class FZ_PDF_Text {
	private $raw;
	private $objs   = array(); // номер => [словарь (строка), поток или null, поток уже декодирован]
	private $fonts  = array(); // номер объекта шрифта => [ширина кода, карта код => строка, однобайтовая карта]
	private $loaded = false;

	public function __construct( $raw ) {
		$this->raw = $raw;
	}

	public function text( $max_pages ) {
		$this->load();
		$out = array();
		foreach ( array_slice( $this->pages(), 0, $max_pages ) as $pg ) {
			$fonts = $this->page_fonts( $pg['res'] );
			$t     = '';
			foreach ( $pg['contents'] as $cid ) {
				$s  = $this->stream( $cid );
				$t .= null === $s ? '' : $this->content_text( $s, $fonts, $pg['res'], 0 );
			}
			$out[] = trim( $t );
		}
		$text = implode( "\n\n", array_filter( $out, 'strlen' ) );
		$text = preg_replace( "/[ \t\x{00A0}]+/u", ' ', $text );
		$text = preg_replace( "/ *\n */", "\n", $text );
		return trim( preg_replace( "/\n{3,}/", "\n\n", $text ) );
	}

	// ------------------------------------------------------------ объекты

	private function load() {
		if ( $this->loaded ) {
			return;
		}
		$this->loaded = true;
		$raw          = $this->raw;
		if ( preg_match_all( '/(?<![0-9])(\d+)\s+(\d+)\s+obj\b/', $raw, $m, PREG_OFFSET_CAPTURE ) ) {
			$n = count( $m[0] );
			for ( $i = 0; $i < $n; $i++ ) {
				$num   = (int) $m[1][ $i ][0];
				$start = $m[0][ $i ][1] + strlen( $m[0][ $i ][0] );
				$end   = $i + 1 < $n ? $m[0][ $i + 1 ][1] : strlen( $raw );
				$body  = substr( $raw, $start, $end - $start );
				$dict   = $body;
				$stream = null;
				if ( preg_match( '/\bstream\r?\n/', $body, $sm, PREG_OFFSET_CAPTURE ) ) {
					$sp   = $sm[0][1];
					$dict = substr( $body, 0, $sp );
					$data = substr( $body, $sp + strlen( $sm[0][0] ) );
					$len  = $this->dict_int( $dict, 'Length' );
					if ( $len && $len <= strlen( $data ) ) {
						$data = substr( $data, 0, $len );
					} else {
						$es   = strrpos( $data, 'endstream' );
						$data = false === $es ? $data : rtrim( substr( $data, 0, $es ), "\r\n" );
					}
					$stream = $data;
				} else {
					$eo   = strrpos( $body, 'endobj' );
					$dict = false === $eo ? $body : substr( $body, 0, $eo );
				}
				$this->objs[ $num ] = array( $dict, $stream, false );
			}
		}
		// Объекты внутри потоков объектов (/Type /ObjStm)
		foreach ( array_keys( $this->objs ) as $num ) {
			$d = $this->objs[ $num ][0];
			if ( ! preg_match( '#/Type\s*/ObjStm\b#', $d ) ) {
				continue;
			}
			$s = $this->stream( $num );
			if ( null === $s ) {
				continue;
			}
			$cnt   = $this->dict_int( $d, 'N' );
			$first = $this->dict_int( $d, 'First' );
			$head  = preg_split( '/\s+/', trim( substr( $s, 0, $first ) ) );
			$list  = array();
			for ( $k = 0; $k + 1 < count( $head ) && $k / 2 < $cnt; $k += 2 ) {
				$list[] = array( (int) $head[ $k ], (int) $head[ $k + 1 ] );
			}
			foreach ( $list as $j => $it ) {
				$from = $first + $it[1];
				$to   = isset( $list[ $j + 1 ] ) ? $first + $list[ $j + 1 ][1] : strlen( $s );
				if ( ! isset( $this->objs[ $it[0] ] ) ) {
					$this->objs[ $it[0] ] = array( substr( $s, $from, $to - $from ), null, true );
				}
			}
		}
	}

	private function dict_int( $dict, $key ) {
		if ( preg_match( '#/' . $key . '\s+(\d+)\s+(\d+)\s+R#', $dict, $m ) ) {
			return (int) trim( $this->objs[ (int) $m[1] ][0] ?? '' );
		}
		return preg_match( '#/' . $key . '\s+(\d+)#', $dict, $m ) ? (int) $m[1] : 0;
	}

	/** Декодированный поток объекта или null. */
	private function stream( $num ) {
		if ( ! isset( $this->objs[ $num ] ) || null === $this->objs[ $num ][1] ) {
			return null;
		}
		if ( true === $this->objs[ $num ][2] ) {
			return $this->objs[ $num ][1];
		}
		$dict = $this->objs[ $num ][0];
		$data = $this->objs[ $num ][1];
		if ( preg_match( '#/Filter\s*(\[[^\]]*\]|/\w+)#', $dict, $fm ) ) {
			preg_match_all( '#/(\w+)#', $fm[1], $ff );
			foreach ( $ff[1] as $f ) {
				if ( 'FlateDecode' === $f || 'Fl' === $f ) {
					$d = @gzuncompress( $data );
					if ( false === $d ) {
						$d = @gzinflate( substr( $data, 2 ) );
					}
					if ( false === $d ) {
						$data = null;
						break;
					}
					$data = $d;
				} elseif ( 'ASCIIHexDecode' === $f || 'AHx' === $f ) {
					$hex  = preg_replace( '/[^0-9a-f]/i', '', $data );
					$data = (string) hex2bin( strlen( $hex ) % 2 ? $hex . '0' : $hex );
				} else {
					$data = null; // картинки (DCT, JBIG2 …) и редкие фильтры — текст в них не ищем
					break;
				}
			}
		}
		$this->objs[ $num ][1] = $data;
		$this->objs[ $num ][2] = true;
		return $data;
	}

	/** Значение ключа словаря: «N 0 R», имя, число или вложенный словарь/массив (как текст). */
	private function get( $dict, $key ) {
		if ( ! is_string( $dict ) || ! preg_match( '#/' . $key . '(?![\w.+-])\s*#', $dict, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$i = $m[0][1] + strlen( $m[0][0] );
		if ( '<<' === substr( $dict, $i, 2 ) ) {
			return $this->balanced( $dict, $i, '<<', '>>' );
		}
		if ( '[' === ( $dict[ $i ] ?? '' ) ) {
			return $this->balanced( $dict, $i, '[', ']' );
		}
		if ( preg_match( '#\G(\d+\s+\d+\s+R|/[^\s/<>\[\]()]+|[-+]?[\d.]+|true|false)#', $dict, $v, 0, $i ) ) {
			return $v[1];
		}
		return null;
	}

	private function balanced( $s, $i, $open, $close ) {
		$depth = 0;
		$len   = strlen( $s );
		$ol    = strlen( $open );
		$cl    = strlen( $close );
		for ( $j = $i; $j < $len; $j++ ) {
			if ( '(' === $s[ $j ] ) { // строки внутри словаря могут содержать скобки
				$j = $this->skip_string( $s, $j );
				continue;
			}
			if ( substr( $s, $j, $ol ) === $open ) {
				$depth++;
				$j += $ol - 1;
			} elseif ( substr( $s, $j, $cl ) === $close ) {
				$depth--;
				$j += $cl - 1;
				if ( 0 === $depth ) {
					return substr( $s, $i, $j - $i + 1 );
				}
			}
		}
		return substr( $s, $i );
	}

	private function skip_string( $s, $i ) {
		$depth = 0;
		$len   = strlen( $s );
		for ( $j = $i; $j < $len; $j++ ) {
			$c = $s[ $j ];
			if ( '\\' === $c ) {
				$j++;
			} elseif ( '(' === $c ) {
				$depth++;
			} elseif ( ')' === $c ) {
				$depth--;
				if ( 0 === $depth ) {
					return $j;
				}
			}
		}
		return $len;
	}

	/** Разыменовать «N 0 R» в содержимое объекта; прямое значение вернуть как есть. */
	private function deref( $v ) {
		if ( null !== $v && preg_match( '#^(\d+)\s+\d+\s+R$#', trim( $v ), $m ) ) {
			return $this->objs[ (int) $m[1] ][0] ?? '';
		}
		return $v;
	}

	private function ref_num( $v ) {
		return null !== $v && preg_match( '#^(\d+)\s+\d+\s+R$#', trim( $v ), $m ) ? (int) $m[1] : 0;
	}

	// ------------------------------------------------------------ страницы и шрифты

	/** Страницы по порядку: [contents => [номера потоков], res => словарь ресурсов]. */
	private function pages() {
		$root = 0;
		if ( preg_match_all( '#/Root\s+(\d+)\s+\d+\s+R#', $this->raw, $rm ) ) {
			$root = (int) end( $rm[1] );
		}
		$pages_ref = $root ? $this->get( $this->objs[ $root ][0] ?? '', 'Pages' ) : null;
		$out       = array();
		$seen      = array();
		if ( $pages_ref ) {
			$this->walk( $this->ref_num( $pages_ref ), null, $out, $seen, 0 );
		}
		if ( ! $out ) { // дерево не разобрали — берём все объекты /Type /Page как есть
			foreach ( $this->objs as $num => $o ) {
				if ( preg_match( '#/Type\s*/Page(?![s\w])#', $o[0] ) ) {
					$this->walk( $num, null, $out, $seen, 0 );
				}
			}
		}
		return $out;
	}

	private function walk( $num, $res, &$out, &$seen, $depth ) {
		if ( ! $num || isset( $seen[ $num ] ) || $depth > 30 || ! isset( $this->objs[ $num ] ) ) {
			return;
		}
		$seen[ $num ] = 1;
		$d            = $this->objs[ $num ][0];
		$own          = $this->get( $d, 'Resources' );
		$res          = null !== $own ? $this->deref( $own ) : $res; // ресурсы наследуются от родителя
		if ( preg_match( '#/Type\s*/Pages\b#', $d ) ) {
			preg_match_all( '#(\d+)\s+\d+\s+R#', (string) $this->get( $d, 'Kids' ), $km );
			foreach ( $km[1] as $k ) {
				$this->walk( (int) $k, $res, $out, $seen, $depth + 1 );
			}
			return;
		}
		$c   = (string) $this->get( $d, 'Contents' );
		$num_c = $this->ref_num( $c );
		if ( $num_c && isset( $this->objs[ $num_c ] ) && null === $this->objs[ $num_c ][1] ) {
			$c = (string) $this->objs[ $num_c ][0]; // ссылка на массив потоков
		}
		preg_match_all( '#(\d+)\s+\d+\s+R#', $c, $cm );
		$out[] = array( 'contents' => array_map( 'intval', $cm[1] ), 'res' => (string) $res );
	}

	/** Шрифты из словаря ресурсов: имя (F1) => описание шрифта. */
	private function page_fonts( $res ) {
		$fd  = $this->deref( $this->get( $res, 'Font' ) );
		$out = array();
		if ( ! $fd || ! preg_match_all( '#/([^\s/<>\[\]()]+)\s+(\d+)\s+\d+\s+R#', $fd, $m, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $m as $f ) {
			$out[ $f[1] ] = $this->font( (int) $f[2] );
		}
		return $out;
	}

	private function font( $num ) {
		if ( isset( $this->fonts[ $num ] ) ) {
			return $this->fonts[ $num ];
		}
		$d     = $this->objs[ $num ][0] ?? '';
		$width = preg_match( '#/Subtype\s*/Type0\b#', $d ) ? 2 : 1;
		$map   = array();
		$tu    = $this->ref_num( $this->get( $d, 'ToUnicode' ) );
		if ( $tu ) {
			$cm = $this->stream( $tu );
			if ( null !== $cm ) {
				list( $map, $w ) = $this->cmap( $cm );
				$width = $w ? $w : $width;
			}
		}
		// Простой шрифт: кодировка и /Differences (для кодов, которых нет в ToUnicode)
		$single = array();
		if ( 1 === $width ) {
			$enc  = $this->deref( $this->get( $d, 'Encoding' ) );
			$base = 'WinAnsiEncoding';
			if ( $enc && preg_match( '#^/(\w+)#', trim( $enc ), $em ) ) {
				$base = $em[1];
			} elseif ( $enc && preg_match( '#/BaseEncoding\s*/(\w+)#', $enc, $em ) ) {
				$base = $em[1];
			}
			for ( $c = 32; $c < 256; $c++ ) {
				if ( 'MacRomanEncoding' === $base ) {
					$single[ $c ] = (string) mb_convert_encoding( chr( $c ), 'UTF-8', 'macintosh' );
				} else { // у русских PDF без ToUnicode старшая половина почти всегда cp1251
					$single[ $c ] = (string) mb_convert_encoding( chr( $c ), 'UTF-8', $c >= 192 || 168 === $c || 184 === $c ? 'Windows-1251' : 'Windows-1252' );
				}
			}
			if ( $enc && preg_match( '#/Differences\s*\[([^\]]*)\]#', $enc, $dm ) ) {
				$code = 0;
				preg_match_all( '#(\d+)|/([^\s/\[\]]+)#', $dm[1], $tm, PREG_SET_ORDER );
				foreach ( $tm as $t ) {
					if ( '' !== $t[1] ) {
						$code = (int) $t[1];
						continue;
					}
					$u = $this->glyph( $t[2] );
					if ( null !== $u ) {
						$single[ $code ] = $u;
					}
					$code++;
				}
			}
		}
		return $this->fonts[ $num ] = array( $width, $map, $single, $this->widths( $d, $width ) );
	}

	/** Ширины глифов (в тысячных кегля): [код (int) => ширина, ширина по умолчанию]. */
	private function widths( $d, $bytes ) {
		$w = array();
		if ( 2 === $bytes ) {
			$desc = $this->get( $d, 'DescendantFonts' );
			$desc = $this->deref( $desc );
			$cid  = '';
			if ( $desc && preg_match( '#(\d+)\s+\d+\s+R#', $desc, $m ) ) {
				$cid = $this->objs[ (int) $m[1] ][0] ?? '';
			} elseif ( $desc ) {
				$cid = $desc;
			}
			$dw  = $this->get( $cid, 'DW' );
			$arr = $this->deref( $this->get( $cid, 'W' ) );
			if ( $arr && preg_match_all( '#\[[^\[\]]*\]|[-+]?[\d.]+#', trim( $arr, '[] ' . "\r\n" ), $tm ) ) {
				$t = $tm[0];
				$n = count( $t );
				for ( $i = 0; $i < $n; ) {
					if ( ! isset( $t[ $i + 1 ] ) ) {
						break;
					}
					$c1 = (int) $t[ $i ];
					if ( '[' === $t[ $i + 1 ][0] ) {
						preg_match_all( '#[-+]?[\d.]+#', $t[ $i + 1 ], $vm );
						foreach ( $vm[0] as $k => $v ) {
							$w[ $c1 + $k ] = (float) $v;
						}
						$i += 2;
					} elseif ( isset( $t[ $i + 2 ] ) ) {
						for ( $c = $c1; $c <= (int) $t[ $i + 1 ] && $c - $c1 < 65536; $c++ ) {
							$w[ $c ] = (float) $t[ $i + 2 ];
						}
						$i += 3;
					} else {
						break;
					}
				}
			}
			return array( $w, null !== $dw ? (float) $dw : 1000.0 );
		}
		$first = (int) $this->get( $d, 'FirstChar' );
		$arr   = $this->deref( $this->get( $d, 'Widths' ) );
		if ( $arr && preg_match_all( '#[-+]?[\d.]+#', $arr, $vm ) ) {
			foreach ( $vm[0] as $k => $v ) {
				$w[ $first + $k ] = (float) $v;
			}
		}
		return array( $w, $w ? array_sum( $w ) / count( $w ) : 500.0 );
	}

	/** Имя глифа → символ: uniXXXX, afii10017–afii10097 (кириллица), несколько частых знаков. */
	private function glyph( $name ) {
		if ( preg_match( '/^uni([0-9A-F]{4})/i', $name, $m ) ) {
			return mb_chr( hexdec( $m[1] ), 'UTF-8' );
		}
		if ( preg_match( '/^afii(\d{5})$/', $name, $m ) ) {
			$n = (int) $m[1];
			if ( 10023 === $n ) {
				return 'Ё';
			}
			if ( 10071 === $n ) {
				return 'ё';
			}
			if ( $n >= 10017 && $n <= 10049 ) { // А–Я: afii10023 — Ё, остальные по алфавиту
				return mb_substr( 'АБВГДЕЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ', $n <= 10022 ? $n - 10017 : $n - 10018, 1 );
			}
			if ( $n >= 10065 && $n <= 10097 ) { // а–я: afii10071 — ё
				return mb_substr( 'абвгдежзийклмнопрстуфхцчшщъыьэюя', $n <= 10070 ? $n - 10065 : $n - 10066, 1 );
			}
			return 61352 === $n ? '№' : null;
		}
		$names = array( 'space' => ' ', 'quotedblleft' => '“', 'quotedblright' => '”', 'guillemotleft' => '«', 'guillemotright' => '»', 'endash' => '–', 'emdash' => '—', 'bullet' => '•', 'numero' => '№', 'period' => '.', 'comma' => ',', 'hyphen' => '-', 'quoteright' => '’', 'quotesingle' => "'", 'quotedbl' => '"' );
		return $names[ $name ] ?? null;
	}

	/** Карта ToUnicode: [код (строка байт) => текст, ширина кода в байтах]. */
	private function cmap( $s ) {
		$map   = array();
		$width = 0;
		if ( preg_match( '/begincodespacerange\s*<([0-9a-f]+)>/i', $s, $m ) ) {
			$width = (int) ( strlen( $m[1] ) / 2 );
		}
		$u16 = function ( $hex ) {
			if ( '' === $hex ) {
				return '';
			}
			$hex = strlen( $hex ) % 4 ? str_pad( $hex, (int) ( ceil( strlen( $hex ) / 4 ) * 4 ), '0', STR_PAD_LEFT ) : $hex;
			return (string) mb_convert_encoding( hex2bin( $hex ), 'UTF-8', 'UTF-16BE' );
		};
		if ( preg_match_all( '/beginbfchar(.*?)endbfchar/s', $s, $bm ) ) {
			foreach ( $bm[1] as $blk ) {
				preg_match_all( '/<([0-9a-f]+)>\s*<([0-9a-f]*)>/i', $blk, $pm, PREG_SET_ORDER );
				foreach ( $pm as $p ) {
					$map[ hex2bin( strlen( $p[1] ) % 2 ? '0' . $p[1] : $p[1] ) ] = $u16( $p[2] );
					$width = $width ? $width : (int) ( strlen( $p[1] ) / 2 );
				}
			}
		}
		if ( preg_match_all( '/beginbfrange(.*?)endbfrange/s', $s, $bm ) ) {
			foreach ( $bm[1] as $blk ) {
				preg_match_all( '/<([0-9a-f]+)>\s*<([0-9a-f]+)>\s*(<[0-9a-f]*>|\[[^\]]*\])/i', $blk, $pm, PREG_SET_ORDER );
				foreach ( $pm as $p ) {
					$lo    = hexdec( $p[1] );
					$hi    = hexdec( $p[2] );
					$len   = strlen( $p[1] );
					$width = $width ? $width : (int) ( $len / 2 );
					if ( $hi < $lo || $hi - $lo > 65535 ) {
						continue;
					}
					if ( '[' === $p[3][0] ) {
						preg_match_all( '/<([0-9a-f]*)>/i', $p[3], $am );
						foreach ( $am[1] as $k => $dst ) {
							$map[ hex2bin( str_pad( dechex( $lo + $k ), $len, '0', STR_PAD_LEFT ) ) ] = $u16( $dst );
						}
						continue;
					}
					$dst  = trim( $p[3], '<>' );
					$dst  = strlen( $dst ) < 4 ? str_pad( $dst, 4, '0', STR_PAD_LEFT ) : $dst;
					$base = hexdec( substr( $dst, -4 ) );
					$pre  = substr( $dst, 0, -4 );
					for ( $c = $lo; $c <= $hi; $c++ ) {
						$map[ hex2bin( str_pad( dechex( $c ), $len, '0', STR_PAD_LEFT ) ) ] = $u16( $pre . str_pad( dechex( $base + $c - $lo ), 4, '0', STR_PAD_LEFT ) );
					}
				}
			}
		}
		return array( $map, $width );
	}

	// ------------------------------------------------------------ содержимое страницы

	/** Ширина строки в тысячных кегля и число пробелов (для смещения позиции текста). */
	private function advance( $bytes, $font ) {
		if ( ! $font ) {
			return array( strlen( $bytes ) * 500.0, substr_count( $bytes, ' ' ), strlen( $bytes ) );
		}
		$width = $font[0];
		list( $w, $dw ) = $font[3];
		$sum = 0.0;
		$spc = 0;
		$n   = 0;
		$len = strlen( $bytes );
		for ( $i = 0; $i < $len; $i += $width ) {
			$code = 2 === $width ? ( ord( $bytes[ $i ] ) << 8 ) + ord( $bytes[ $i + 1 ] ?? "\0" ) : ord( $bytes[ $i ] );
			$sum += $w[ $code ] ?? $dw;
			$spc += ( 1 === $width && 32 === $code ) ? 1 : 0;
			$n++;
		}
		return array( $sum, $spc, $n );
	}

	/** Байты PDF-строки → текст по шрифту. */
	private function decode( $bytes, $font ) {
		if ( ! $font ) {
			return preg_replace( '/[^\x20-\x7E]/', '', $bytes );
		}
		list( $width, $map, $single ) = $font;
		$out = '';
		$len = strlen( $bytes );
		for ( $i = 0; $i < $len; $i += $width ) {
			$code = substr( $bytes, $i, $width );
			if ( isset( $map[ $code ] ) ) {
				$out .= $map[ $code ];
			} elseif ( 1 === $width ) {
				$out .= $single[ ord( $code ) ] ?? '';
			}
		}
		return $out;
	}

	private function literal( $s ) {
		static $esc = array( 'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f", '(' => '(', ')' => ')', '\\' => '\\' );
		$out = '';
		$len = strlen( $s );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $s[ $i ];
			if ( '\\' !== $c ) {
				$out .= $c;
				continue;
			}
			$n = $s[ ++$i ] ?? '';
			if ( isset( $esc[ $n ] ) ) {
				$out .= $esc[ $n ];
			} elseif ( $n >= '0' && $n <= '7' ) {
				$oct = $n;
				while ( strlen( $oct ) < 3 && isset( $s[ $i + 1 ] ) && $s[ $i + 1 ] >= '0' && $s[ $i + 1 ] <= '7' ) {
					$oct .= $s[ ++$i ];
				}
				$out .= chr( octdec( $oct ) & 255 );
			} elseif ( "\r" === $n || "\n" === $n ) {
				if ( "\r" === $n && "\n" === ( $s[ $i + 1 ] ?? '' ) ) {
					$i++;
				}
			} else {
				$out .= $n;
			}
		}
		return $out;
	}

	/**
	 * Разбор потока содержимого. Позицию текста считаем по матрицам (Tm, Td, TD, T*) и ширинам глифов:
	 * новая строка — если сменилась координата y, пробел — если между кусками текста заметный зазор.
	 * Word, например, кладёт каждый кусок строки в отдельный блок со своими координатами.
	 */
	private function content_text( $s, $fonts, $res, $depth ) {
		$len  = strlen( $s );
		$i    = 0;
		$ops  = array(); // операнды текущего оператора
		$font = null;
		$out  = '';
		$line = '';
		$tfs  = 12.0; // кегль
		$tc   = 0.0;
		$tw   = 0.0;
		$tl   = 0.0;
		$lm   = array( 1.0, 0.0, 0.0 ); // [масштаб, x начала строки, y]
		$x    = 0.0;
		$y    = 0.0;
		$lx   = null; // где закончился предыдущий кусок текста
		$ly   = null;
		$show = function ( $bytes ) use ( &$font, &$tfs, &$tc, &$tw, &$lm, &$x, &$y, &$lx, &$ly, &$line, &$out ) {
			$k   = $lm[0] ? abs( $lm[0] ) : 1.0;
			$em  = $tfs * $k;
			$txt = $this->decode( $bytes, $font );
			if ( null !== $ly && abs( $y - $ly ) > max( 1.0, 0.4 * $em ) ) {
				$out .= rtrim( $line ) . "\n";
				$line = '';
			} elseif ( null !== $lx && '' !== $line && ' ' !== substr( $line, -1 ) && '' !== $txt && ' ' !== $txt[0] ) {
				$gap = $x - $lx;
				if ( $gap > 0.18 * $em || $gap < -0.5 * $em ) {
					$line .= ' ';
				}
			}
			$line .= $txt;
			list( $sum, $spc, $n ) = $this->advance( $bytes, $font );
			$x += ( $sum / 1000.0 * $tfs + $tc * $n + $tw * $spc ) * $k;
			$lx = $x;
			$ly = $y;
		};
		while ( $i < $len ) {
			$c = $s[ $i ];
			if ( ctype_space( $c ) ) {
				$i++;
				continue;
			}
			if ( '%' === $c ) {
				$e = strpos( $s, "\n", $i );
				$i = false === $e ? $len : $e + 1;
				continue;
			}
			if ( '(' === $c ) {
				$e     = $this->skip_string( $s, $i );
				$ops[] = array( 's', $this->literal( substr( $s, $i + 1, $e - $i - 1 ) ) );
				$i     = $e + 1;
				continue;
			}
			if ( '<' === $c && '<' !== ( $s[ $i + 1 ] ?? '' ) ) {
				$e     = strpos( $s, '>', $i );
				$e     = false === $e ? $len : $e;
				$hex   = preg_replace( '/[^0-9a-f]/i', '', substr( $s, $i + 1, $e - $i - 1 ) );
				$ops[] = array( 's', (string) hex2bin( strlen( $hex ) % 2 ? $hex . '0' : $hex ) );
				$i     = $e + 1;
				continue;
			}
			if ( '<' === $c ) { // словарь (у BDC и т. п.)
				$d     = $this->balanced( $s, $i, '<<', '>>' );
				$ops[] = array( 'd', $d );
				$i    += max( 2, strlen( $d ) );
				continue;
			}
			if ( '[' === $c ) {
				$ops[] = array( '[', null );
				$i++;
				continue;
			}
			if ( ']' === $c ) {
				$arr = array();
				while ( $ops ) {
					$o = array_pop( $ops );
					if ( '[' === $o[0] ) {
						break;
					}
					array_unshift( $arr, $o );
				}
				$ops[] = array( 'a', $arr );
				$i++;
				continue;
			}
			if ( '/' === $c ) {
				preg_match( '#\G/[^\s/<>\[\]()%{}]*#', $s, $m, 0, $i );
				$ops[] = array( 'n', substr( $m[0], 1 ) );
				$i    += strlen( $m[0] );
				continue;
			}
			if ( preg_match( '#\G[-+]?(?:\d+\.?\d*|\.\d+)#', $s, $m, 0, $i ) ) {
				$ops[] = array( 'f', (float) $m[0] );
				$i    += strlen( $m[0] );
				continue;
			}
			if ( preg_match( '#\G[^\s/<>\[\]()%{}]+#', $s, $m, 0, $i ) ) {
				$op = $m[0];
				$i += strlen( $op );
			} else {
				$op = $c;
				$i++;
			}
			$k   = count( $ops );
			$num = function ( $back ) use ( $ops, $k ) {
				return (float) ( isset( $ops[ $k - $back ] ) && 'f' === $ops[ $k - $back ][0] ? $ops[ $k - $back ][1] : 0 );
			};
			switch ( $op ) {
				case 'BI': // встроенная картинка: пропускаем до EI
					$i = preg_match( '/\sEI(?=[\s\/]|$)/', $s, $em, PREG_OFFSET_CAPTURE, $i ) ? $em[0][1] + 3 : $len;
					break;
				case 'BT':
					$lm = array( 1.0, 0.0, 0.0 );
					$x  = 0.0;
					$y  = 0.0;
					break;
				case 'Tf':
					$font = $fonts[ $ops[ $k - 2 ][1] ?? '' ] ?? null;
					$tfs  = $num( 1 ) ? $num( 1 ) : $tfs;
					break;
				case 'Tc':
					$tc = $num( 1 );
					break;
				case 'Tw':
					$tw = $num( 1 );
					break;
				case 'TL':
					$tl = $num( 1 );
					break;
				case 'Tm':
					$lm = array( $num( 6 ) ? $num( 6 ) : 1.0, $num( 2 ), $num( 1 ) );
					$x  = $lm[1];
					$y  = $lm[2];
					break;
				case 'Td':
				case 'TD':
					if ( 'TD' === $op ) {
						$tl = -$num( 1 );
					}
					$lm[1] += $num( 2 ) * $lm[0];
					$lm[2] += $num( 1 ) * $lm[0];
					$x      = $lm[1];
					$y      = $lm[2];
					break;
				case 'T*':
					$lm[2] -= $tl * $lm[0];
					$x      = $lm[1];
					$y      = $lm[2];
					break;
				case 'Tj':
					if ( $k && 's' === $ops[ $k - 1 ][0] ) {
						$show( $ops[ $k - 1 ][1] );
					}
					break;
				case "'":
				case '"':
					$lm[2] -= $tl * $lm[0];
					$x      = $lm[1];
					$y      = $lm[2];
					if ( $k && 's' === $ops[ $k - 1 ][0] ) {
						$show( $ops[ $k - 1 ][1] );
					}
					break;
				case 'TJ':
					if ( $k && 'a' === $ops[ $k - 1 ][0] ) {
						foreach ( $ops[ $k - 1 ][1] as $el ) {
							if ( 's' === $el[0] ) {
								$show( $el[1] );
							} elseif ( 'f' === $el[0] ) {
								$x -= $el[1] / 1000.0 * $tfs * ( $lm[0] ? abs( $lm[0] ) : 1.0 ); // отступ внутри строки
							}
						}
					}
					break;
				case 'Do': // вложенная форма с текстом (колонтитулы, PDF из браузеров)
					$name = (string) ( $ops[ $k - 1 ][1] ?? '' );
					$xo   = $this->deref( $this->get( $res, 'XObject' ) );
					$ref  = $xo && '' !== $name ? $this->ref_num( $this->get( $xo, preg_quote( $name, '#' ) ) ) : 0;
					if ( $ref && $depth < 3 && preg_match( '#/Subtype\s*/Form\b#', $this->objs[ $ref ][0] ?? '' ) ) {
						$xs   = $this->stream( $ref );
						$xres = $this->get( $this->objs[ $ref ][0], 'Resources' );
						$xres = null !== $xres ? (string) $this->deref( $xres ) : $res;
						if ( null !== $xs ) {
							$out .= rtrim( $line ) . "\n" . $this->content_text( $xs, $this->page_fonts( $xres ), $xres, $depth + 1 ) . "\n";
							$line = '';
							$lx   = null;
							$ly   = null;
						}
					}
					break;
			}
			$ops = array();
		}
		return $out . $line;
	}
}
