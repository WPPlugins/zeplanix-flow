<?php
/**
 * Tekstfuncties met terugval (0.15.1, WordPress.org-review: geen mb_* zonder controle).
 *
 * mbstring is geen verplichte PHP-extensie. Met mbstring: de mb_*-functie. Zonder: `_mb_substr()`/`_mb_strlen()` van WordPress
 * zelf (wp-includes/compat.php, altijd aanwezig) en voor hoofd-/kleine letters een omzetting via de Unicode-tabellen van PCRE.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

/**
 * UTF-8-tekst.
 */
final class Str {

	/** Is mbstring er? (filter voor de tests: zonder mbstring nabootsen) */
	public static function mb() {
		return (bool) apply_filters( 'zeplanix_flow/mbstring', function_exists( 'mb_substr' ) && function_exists( 'mb_strtolower' ) && function_exists( 'mb_convert_encoding' ) );
	}

	/** Deel van een tekst (tekens, niet bytes). */
	public static function sub( $s, $start, $length = null ) {
		$s = (string) $s;
		return self::mb() ? mb_substr( $s, (int) $start, null === $length ? null : (int) $length, 'UTF-8' ) : _mb_substr( $s, (int) $start, null === $length ? null : (int) $length, 'UTF-8' );
	}

	/** Lengte in tekens. */
	public static function len( $s ) {
		$s = (string) $s;
		return self::mb() ? mb_strlen( $s, 'UTF-8' ) : _mb_strlen( $s, 'UTF-8' );
	}

	/** Kleine letters (ook É → é). */
	public static function lower( $s ) {
		$s = (string) $s;
		if ( self::mb() ) {
			return mb_strtolower( $s, 'UTF-8' );
		}
		return self::map_case( $s, false );
	}

	/** Hoofdletters. */
	public static function upper( $s ) {
		$s = (string) $s;
		if ( self::mb() ) {
			return mb_strtoupper( $s, 'UTF-8' );
		}
		return self::map_case( $s, true );
	}

	/** Geldige UTF-8? */
	public static function is_utf8( $s ) {
		return 1 === preg_match( '//u', (string) $s );
	}

	/**
	 * Zonder mbstring: ASCII met strtolower/strtoupper, Latijnse letters met accent via een vaste tabel (Latin-1 + Latin
	 * Extended-A: alles wat in namen en adressen in de Benelux, Frankrijk, Duitsland, Spanje en Italië voorkomt).
	 */
	private static function map_case( $s, $up ) {
		static $lo = null, $hi = null;
		if ( null === $lo ) {
			$lo = array();
			$hi = array();
			// À-Þ ↔ à-þ (zonder × en ÷), Ā-ž per paar.
			for ( $c = 0xC0; $c <= 0xDE; $c++ ) {
				if ( 0xD7 === $c ) {
					continue;
				}
				$hi[] = self::chr( $c );
				$lo[] = self::chr( $c + 32 );
			}
			// Latin Extended-A: paren (hoofdletter, kleine letter); in 0x139–0x148 en 0x179–0x17E staat de hoofdletter op een oneven code.
			foreach ( array( array( 0x100, 0x137 ), array( 0x139, 0x148 ), array( 0x14A, 0x177 ), array( 0x179, 0x17E ) ) as $r ) {
				for ( $c = $r[0]; $c < $r[1]; $c += 2 ) {
					$hi[] = self::chr( $c );
					$lo[] = self::chr( $c + 1 );
				}
			}
			$hi[] = self::chr( 0x178 ); // Ÿ ↔ ÿ.
			$lo[] = self::chr( 0xFF );
		}
		$s = $up ? strtoupper( $s ) : strtolower( $s );
		return $up ? str_replace( $lo, $hi, $s ) : str_replace( $hi, $lo, $s );
	}

	/** Teken uit een codepunt (UTF-8). */
	private static function chr( $c ) {
		if ( $c < 0x80 ) {
			return chr( $c );
		}
		if ( $c < 0x800 ) {
			return chr( 0xC0 | ( $c >> 6 ) ) . chr( 0x80 | ( $c & 0x3F ) );
		}
		return chr( 0xE0 | ( $c >> 12 ) ) . chr( 0x80 | ( ( $c >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $c & 0x3F ) );
	}
}
