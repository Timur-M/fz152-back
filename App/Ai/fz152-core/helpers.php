<?php
/**
 * Общие мелкие функции ядра проверок: домены кириллицей, суммы в рублях.
 * Работают и в теме WordPress, и в отдельном проекте (core/standalone.php).
 */

defined( 'ABSPATH' ) || defined( 'FZ152_CORE' ) || exit;

/** Punycode-метка (без «xn--») в Unicode по RFC 3492; null, если метка битая. */
function sg_punycode_decode( $input ) {
	$n = 128; $i = 0; $bias = 72; $out = array();
	$pos = strrpos( $input, '-' );
	if ( false !== $pos ) {
		for ( $j = 0; $j < $pos; $j++ ) {
			$out[] = ord( $input[ $j ] );
		}
		$input = substr( $input, $pos + 1 );
	}
	$len = strlen( $input );
	for ( $k = 0; $k < $len; ) {
		$old = $i; $w = 1;
		for ( $t = 36; ; $t += 36 ) {
			if ( $k >= $len ) {
				return null;
			}
			$c = ord( $input[ $k++ ] );
			if ( $c >= 48 && $c <= 57 ) {
				$d = $c - 22;
			} elseif ( $c >= 65 && $c <= 90 ) {
				$d = $c - 65;
			} elseif ( $c >= 97 && $c <= 122 ) {
				$d = $c - 97;
			} else {
				return null;
			}
			$i += $d * $w;
			$th = $t <= $bias ? 1 : ( $t >= $bias + 26 ? 26 : $t - $bias );
			if ( $d < $th ) {
				break;
			}
			$w *= 36 - $th;
		}
		$cnt   = count( $out ) + 1;
		$delta = $old === 0 ? intdiv( $i - $old, 700 ) : intdiv( $i - $old, 2 );
		$delta += intdiv( $delta, $cnt );
		for ( $b = 0; $delta > 455; $b += 36 ) {
			$delta = intdiv( $delta, 35 );
		}
		$bias = $b + intdiv( 36 * $delta, $delta + 38 );
		$n   += intdiv( $i, $cnt );
		$i   %= $cnt;
		if ( $n > 0x10FFFF ) {
			return null;
		}
		array_splice( $out, $i, 0, array( $n ) );
		$i++;
	}
	return implode( '', array_map( 'mb_chr', $out ) );
}

/** Домен в punycode (xn--…) для показа людям — кириллицей. Остальное возвращает как есть. */
function sg_idn_to_utf8( $host ) {
	$host = (string) $host;
	if ( false === stripos( $host, 'xn--' ) ) {
		return $host;
	}
	if ( function_exists( 'idn_to_utf8' ) ) {
		$u = @idn_to_utf8( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
		if ( $u ) {
			return $u;
		}
	}
	$labels = explode( '.', $host );
	foreach ( $labels as &$l ) {
		if ( 0 === stripos( $l, 'xn--' ) ) {
			$d = sg_punycode_decode( strtolower( substr( $l, 4 ) ) );
			if ( null !== $d && '' !== $d ) {
				$l = $d;
			}
		}
	}
	return implode( '.', $labels );
}

/** Заменяет в тексте все домены вида xn--….xn--… на кириллические. */
function sg_idn_text( $text ) {
	return preg_replace_callback( '/\b(?:[a-z0-9-]+\.)*xn--[a-z0-9-]+(?:\.[a-z0-9-]+)*/i', function ( $m ) {
		return sg_idn_to_utf8( $m[0] );
	}, (string) $text );
}

/** «12 345 ₽». */
function fz_rub( $n ) {
	return number_format( (int) $n, 0, '', ' ' ) . ' ₽';
}
