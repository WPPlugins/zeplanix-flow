<?php
/**
 * Eigen QR-codegenerator (ISO/IEC 18004), zonder externe bibliotheek of dienst (GPL, zoals de rest van Flow).
 *
 * Alleen wat Flow nodig heeft: byte-modus (UTF-8), foutcorrectie M (± 15 % herstelbaar: een kras of vlek op een sticker),
 * versies 1 tot 20 (tot 666 bytes; een klantlink is ± 120 bytes, versie 7 à 8). Alle acht maskers worden beoordeeld;
 * de keuze is deterministisch (zelfde tekst → zelfde code).
 *
 * Getest tegen een onafhankelijke implementatie (python-qrcode: bit voor bit, alle versies en maskers) en met een decoder (zxing).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

/**
 * QR-code.
 */
final class Qr {

	/** Per versie (M): [ ec-codewoorden per blok, blokken groep 1, data per blok groep 1, blokken groep 2, data per blok groep 2 ]. */
	const BLOCKS_M = array(
		1  => array( 10, 1, 16, 0, 0 ),
		2  => array( 16, 1, 28, 0, 0 ),
		3  => array( 26, 1, 44, 0, 0 ),
		4  => array( 18, 2, 32, 0, 0 ),
		5  => array( 24, 2, 43, 0, 0 ),
		6  => array( 16, 4, 27, 0, 0 ),
		7  => array( 18, 4, 31, 0, 0 ),
		8  => array( 22, 2, 38, 2, 39 ),
		9  => array( 22, 3, 36, 2, 37 ),
		10 => array( 26, 4, 43, 1, 44 ),
		11 => array( 30, 1, 50, 4, 51 ),
		12 => array( 22, 6, 36, 2, 37 ),
		13 => array( 22, 8, 37, 1, 38 ),
		14 => array( 24, 4, 40, 5, 41 ),
		15 => array( 24, 5, 41, 5, 42 ),
		16 => array( 28, 7, 45, 3, 46 ),
		17 => array( 28, 10, 46, 1, 47 ),
		18 => array( 26, 9, 43, 4, 44 ),
		19 => array( 26, 3, 44, 11, 45 ),
		20 => array( 26, 3, 41, 13, 42 ),
	);

	/** Middelpunten van de uitlijnpatronen per versie. */
	const ALIGN = array(
		1  => array(),
		2  => array( 6, 18 ),
		3  => array( 6, 22 ),
		4  => array( 6, 26 ),
		5  => array( 6, 30 ),
		6  => array( 6, 34 ),
		7  => array( 6, 22, 38 ),
		8  => array( 6, 24, 42 ),
		9  => array( 6, 26, 46 ),
		10 => array( 6, 28, 50 ),
		11 => array( 6, 30, 54 ),
		12 => array( 6, 32, 58 ),
		13 => array( 6, 34, 62 ),
		14 => array( 6, 26, 46, 66 ),
		15 => array( 6, 26, 48, 70 ),
		16 => array( 6, 26, 50, 74 ),
		17 => array( 6, 30, 54, 78 ),
		18 => array( 6, 30, 56, 82 ),
		19 => array( 6, 30, 58, 86 ),
		20 => array( 6, 34, 62, 90 ),
	);

	/** @var int[] Exponenten in GF(256). */
	private static $exp = array();

	/** @var int[] Logaritmen in GF(256). */
	private static $log = array();

	/** @var int Grootte (modules per zijde). */
	private $size;

	/** @var int[][] Modules (1 = donker), [rij][kolom]. */
	private $m = array();

	/** @var bool[][] Functiemodules (vinders, timing, …), niet gemaskeerd. */
	private $fn = array();

	/**
	 * Matrix voor een tekst: rijen van 0/1, zonder stille zone. null als de tekst te lang is.
	 *
	 * @param string   $text Tekst (UTF-8, bytes).
	 * @param int|null $mask Vast masker 0–7 (tests); null = beste.
	 * @param int      $min_version Kleinste versie (tests).
	 * @return int[][]|null
	 */
	public static function matrix( $text, $mask = null, $min_version = 1 ) {
		$data = (string) $text;
		$len  = strlen( $data );
		$ver  = 0;
		for ( $v = max( 1, (int) $min_version ); $v <= 20; $v++ ) {
			list( , $b1, $d1, $b2, $d2 ) = self::BLOCKS_M[ $v ];
			$cap = ( $b1 * $d1 + $b2 * $d2 ) * 8;
			if ( 4 + ( $v < 10 ? 8 : 16 ) + 8 * $len <= $cap ) {
				$ver = $v;
				break;
			}
		}
		if ( ! $ver ) {
			return null;
		}
		$q = new self( $ver );
		$q->draw_function( $ver );
		$q->draw_data( self::codewords( $data, $ver ) );
		if ( null === $mask ) {
			$best = PHP_INT_MAX;
			for ( $k = 0; $k < 8; $k++ ) {
				$q->apply_mask( $k );
				$q->draw_format( $k );
				$p = $q->penalty();
				if ( $p < $best ) {
					$best = $p;
					$mask = $k;
				}
				$q->apply_mask( $k ); // XOR: terugdraaien.
			}
		}
		$q->apply_mask( (int) $mask );
		$q->draw_format( (int) $mask );
		return $q->m;
	}

	/**
	 * Svg (vierkant, met stille zone van 4 modules).
	 *
	 * @param string $text Tekst.
	 * @param int    $px   Breedte in pixels.
	 * @return string '' als de tekst te lang is.
	 */
	public static function svg( $text, $px = 200 ) {
		$m = self::matrix( $text );
		if ( ! $m ) {
			return '';
		}
		$n    = count( $m ) + 8;
		$path = '';
		foreach ( self::runs( $m ) as $r ) {
			$path .= 'M' . ( $r[1] + 4 ) . ' ' . ( $r[0] + 4 ) . 'h' . $r[2] . 'v1h-' . $r[2] . 'z';
		}
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $n . ' ' . $n . '" width="' . (int) $px . '" height="' . (int) $px . '" shape-rendering="crispEdges" role="img"><rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';
	}

	/**
	 * Horizontale reeksen donkere modules: [ rij, kolom, lengte ] (minder rechthoeken in pdf en svg).
	 *
	 * @param int[][] $m Matrix.
	 * @return array
	 */
	public static function runs( array $m ) {
		$out = array();
		foreach ( $m as $y => $row ) {
			$x = 0;
			$n = count( $row );
			while ( $x < $n ) {
				if ( ! $row[ $x ] ) {
					$x++;
					continue;
				}
				$s = $x;
				while ( $x < $n && $row[ $x ] ) {
					$x++;
				}
				$out[] = array( $y, $s, $x - $s );
			}
		}
		return $out;
	}

	/** Lege matrix. */
	private function __construct( $ver ) {
		$this->size = 17 + 4 * $ver;
		$this->m    = array_fill( 0, $this->size, array_fill( 0, $this->size, 0 ) );
		$this->fn   = array_fill( 0, $this->size, array_fill( 0, $this->size, false ) );
	}

	/** Functiemodule zetten. */
	private function fset( $x, $y, $dark ) {
		$this->m[ $y ][ $x ]  = $dark ? 1 : 0;
		$this->fn[ $y ][ $x ] = true;
	}

	/** Vinders, scheiding, timing, uitlijning, versie-info en plaats voor de formaat-info. */
	private function draw_function( $ver ) {
		$n = $this->size;
		for ( $i = 0; $i < $n; $i++ ) {
			$this->fset( 6, $i, 0 === $i % 2 );
			$this->fset( $i, 6, 0 === $i % 2 );
		}
		foreach ( array( array( 3, 3 ), array( $n - 4, 3 ), array( 3, $n - 4 ) ) as $c ) {
			for ( $dy = -4; $dy <= 4; $dy++ ) {
				for ( $dx = -4; $dx <= 4; $dx++ ) {
					$x = $c[0] + $dx;
					$y = $c[1] + $dy;
					if ( $x >= 0 && $x < $n && $y >= 0 && $y < $n ) {
						$d = max( abs( $dx ), abs( $dy ) );
						$this->fset( $x, $y, 2 !== $d && 4 !== $d );
					}
				}
			}
		}
		$al = self::ALIGN[ $ver ];
		$k  = count( $al );
		for ( $i = 0; $i < $k; $i++ ) {
			for ( $j = 0; $j < $k; $j++ ) {
				if ( ( 0 === $i && 0 === $j ) || ( 0 === $i && $k - 1 === $j ) || ( $k - 1 === $i && 0 === $j ) ) {
					continue; // Valt samen met een vinder.
				}
				for ( $dy = -2; $dy <= 2; $dy++ ) {
					for ( $dx = -2; $dx <= 2; $dx++ ) {
						$this->fset( $al[ $i ] + $dx, $al[ $j ] + $dy, 1 !== max( abs( $dx ), abs( $dy ) ) );
					}
				}
			}
		}
		$this->draw_format( 0 ); // Reserveert de plaatsen; de echte waarde volgt na het maskeren.
		if ( $ver >= 7 ) {
			$rem = $ver;
			for ( $i = 0; $i < 12; $i++ ) {
				$rem = ( $rem << 1 ) ^ ( ( $rem >> 11 ) * 0x1F25 );
			}
			$bits = ( $ver << 12 ) | $rem;
			for ( $i = 0; $i < 18; $i++ ) {
				$bit = ( $bits >> $i ) & 1;
				$a   = $n - 11 + $i % 3;
				$b   = intdiv( $i, 3 );
				$this->fset( $a, $b, $bit );
				$this->fset( $b, $a, $bit );
			}
		}
	}

	/** Formaat-info (foutcorrectie M + masker), twee kopieën, plus de vaste donkere module. */
	private function draw_format( $mask ) {
		$data = ( 0 << 3 ) | (int) $mask; // M = 00.
		$rem  = $data;
		for ( $i = 0; $i < 10; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 9 ) * 0x537 );
		}
		$bits = ( ( $data << 10 ) | $rem ) ^ 0x5412;
		$n    = $this->size;
		for ( $i = 0; $i <= 5; $i++ ) {
			$this->fset( 8, $i, ( $bits >> $i ) & 1 );
		}
		$this->fset( 8, 7, ( $bits >> 6 ) & 1 );
		$this->fset( 8, 8, ( $bits >> 7 ) & 1 );
		$this->fset( 7, 8, ( $bits >> 8 ) & 1 );
		for ( $i = 9; $i < 15; $i++ ) {
			$this->fset( 14 - $i, 8, ( $bits >> $i ) & 1 );
		}
		for ( $i = 0; $i < 8; $i++ ) {
			$this->fset( $n - 1 - $i, 8, ( $bits >> $i ) & 1 );
		}
		for ( $i = 8; $i < 15; $i++ ) {
			$this->fset( 8, $n - 15 + $i, ( $bits >> $i ) & 1 );
		}
		$this->fset( 8, $n - 8, true );
	}

	/** Databits in zigzag van rechtsonder, kolomparen, kolom 6 overslaan. */
	private function draw_data( array $cw ) {
		$n     = $this->size;
		$total = count( $cw ) * 8;
		$i     = 0;
		for ( $right = $n - 1; $right >= 1; $right -= 2 ) {
			if ( 6 === $right ) {
				$right = 5;
			}
			for ( $vert = 0; $vert < $n; $vert++ ) {
				for ( $j = 0; $j < 2; $j++ ) {
					$x  = $right - $j;
					$up = 0 === ( ( $right + 1 ) & 2 );
					$y  = $up ? $n - 1 - $vert : $vert;
					if ( ! $this->fn[ $y ][ $x ] && $i < $total ) {
						$this->m[ $y ][ $x ] = ( $cw[ $i >> 3 ] >> ( 7 - ( $i & 7 ) ) ) & 1;
						$i++;
					}
				}
			}
		}
	}

	/** Masker toepassen (XOR) op de datamodules. */
	private function apply_mask( $k ) {
		$n = $this->size;
		for ( $y = 0; $y < $n; $y++ ) {
			for ( $x = 0; $x < $n; $x++ ) {
				if ( $this->fn[ $y ][ $x ] ) {
					continue;
				}
				switch ( $k ) {
					case 0:
						$inv = 0 === ( $x + $y ) % 2;
						break;
					case 1:
						$inv = 0 === $y % 2;
						break;
					case 2:
						$inv = 0 === $x % 3;
						break;
					case 3:
						$inv = 0 === ( $x + $y ) % 3;
						break;
					case 4:
						$inv = 0 === ( intdiv( $x, 3 ) + intdiv( $y, 2 ) ) % 2;
						break;
					case 5:
						$inv = 0 === ( $x * $y ) % 2 + ( $x * $y ) % 3;
						break;
					case 6:
						$inv = 0 === ( ( $x * $y ) % 2 + ( $x * $y ) % 3 ) % 2;
						break;
					default:
						$inv = 0 === ( ( $x + $y ) % 2 + ( $x * $y ) % 3 ) % 2;
				}
				if ( $inv ) {
					$this->m[ $y ][ $x ] ^= 1;
				}
			}
		}
	}

	/** Strafpunten van de huidige matrix (vier regels van de norm). */
	private function penalty() {
		$n = $this->size;
		$p = 0;
		for ( $pass = 0; $pass < 2; $pass++ ) {
			for ( $a = 0; $a < $n; $a++ ) {
				$line = array();
				for ( $b = 0; $b < $n; $b++ ) {
					$line[] = 0 === $pass ? $this->m[ $a ][ $b ] : $this->m[ $b ][ $a ];
				}
				$run = 1;
				for ( $b = 1; $b <= $n; $b++ ) {
					if ( $b < $n && $line[ $b ] === $line[ $b - 1 ] ) {
						$run++;
						continue;
					}
					if ( $run >= 5 ) {
						$p += 3 + $run - 5;
					}
					$run = 1;
				}
				$s = implode( '', $line );
				$p += 40 * ( substr_count( '0000' . $s . '0000', '10111010000' ) + substr_count( '0000' . $s . '0000', '00001011101' ) );
			}
		}
		$dark = 0;
		for ( $y = 0; $y < $n; $y++ ) {
			for ( $x = 0; $x < $n; $x++ ) {
				$dark += $this->m[ $y ][ $x ];
				if ( $y < $n - 1 && $x < $n - 1 ) {
					$c = $this->m[ $y ][ $x ];
					if ( $c === $this->m[ $y ][ $x + 1 ] && $c === $this->m[ $y + 1 ][ $x ] && $c === $this->m[ $y + 1 ][ $x + 1 ] ) {
						$p += 3;
					}
				}
			}
		}
		$total = $n * $n;
		$p    += 10 * max( 0, (int) ceil( abs( $dark * 20 - $total * 10 ) / $total ) - 1 );
		return $p;
	}

	/** Codewoorden: gegevens (byte-modus) met opvulling, per blok foutcorrectie, daarna verweven. */
	private static function codewords( $data, $ver ) {
		list( $ec, $b1, $d1, $b2, $d2 ) = self::BLOCKS_M[ $ver ];
		$cap  = $b1 * $d1 + $b2 * $d2;
		$bits = '0100' . str_pad( decbin( strlen( $data ) ), $ver < 10 ? 8 : 16, '0', STR_PAD_LEFT );
		$len  = strlen( $data );
		for ( $i = 0; $i < $len; $i++ ) {
			$bits .= str_pad( decbin( ord( $data[ $i ] ) ), 8, '0', STR_PAD_LEFT );
		}
		$bits .= str_repeat( '0', min( 4, $cap * 8 - strlen( $bits ) ) );
		$bits .= str_repeat( '0', ( 8 - strlen( $bits ) % 8 ) % 8 );
		$cw    = array_map( 'bindec', str_split( $bits, 8 ) );
		for ( $pad = 0; count( $cw ) < $cap; $pad++ ) {
			$cw[] = 0 === $pad % 2 ? 0xEC : 0x11;
		}
		$blocks = array();
		$off    = 0;
		for ( $i = 0; $i < $b1 + $b2; $i++ ) {
			$n        = $i < $b1 ? $d1 : $d2;
			$blocks[] = array_slice( $cw, $off, $n );
			$off     += $n;
		}
		$gen = self::generator( $ec );
		$ecs = array();
		foreach ( $blocks as $b ) {
			$ecs[] = self::rs( $b, $gen );
		}
		$out = array();
		$max = max( $d1, $d2 );
		for ( $i = 0; $i < $max; $i++ ) {
			foreach ( $blocks as $b ) {
				if ( $i < count( $b ) ) {
					$out[] = $b[ $i ];
				}
			}
		}
		for ( $i = 0; $i < $ec; $i++ ) {
			foreach ( $ecs as $e ) {
				$out[] = $e[ $i ];
			}
		}
		return $out;
	}

	/** Tabellen van GF(256) met veelterm 0x11D. */
	private static function gf() {
		if ( self::$exp ) {
			return;
		}
		$x = 1;
		for ( $i = 0; $i < 255; $i++ ) {
			self::$exp[ $i ] = $x;
			self::$log[ $x ] = $i;
			$x <<= 1;
			if ( $x & 0x100 ) {
				$x ^= 0x11D;
			}
		}
		for ( $i = 255; $i < 512; $i++ ) {
			self::$exp[ $i ] = self::$exp[ $i - 255 ];
		}
	}

	/** Vermenigvuldigen in GF(256). */
	private static function mul( $a, $b ) {
		return ( 0 === $a || 0 === $b ) ? 0 : self::$exp[ self::$log[ $a ] + self::$log[ $b ] ];
	}

	/** Generatorveelterm (x - α^0)(x - α^1)…(x - α^(n-1)), hoogste macht eerst, zonder de leidende 1. */
	private static function generator( $n ) {
		self::gf();
		$g = array( 1 );
		for ( $i = 0; $i < $n; $i++ ) {
			$next = array_fill( 0, count( $g ) + 1, 0 );
			foreach ( $g as $j => $c ) {
				$next[ $j ]     ^= $c;
				$next[ $j + 1 ] ^= self::mul( $c, self::$exp[ $i ] );
			}
			$g = $next;
		}
		array_shift( $g );
		return $g;
	}

	/** Reed-Solomon-rest van een blok. */
	private static function rs( array $data, array $gen ) {
		$n   = count( $gen );
		$res = array_fill( 0, $n, 0 );
		foreach ( $data as $b ) {
			$f = $b ^ $res[0];
			array_shift( $res );
			$res[] = 0;
			for ( $i = 0; $i < $n; $i++ ) {
				$res[ $i ] ^= self::mul( $gen[ $i ], $f );
			}
		}
		return $res;
	}
}
