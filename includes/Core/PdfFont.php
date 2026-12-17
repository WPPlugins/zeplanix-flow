<?php
/**
 * TrueType-lettertype voor de eigen pdf-generator (D8): lezen, meten en een deelverzameling (subset) maken.
 *
 * Zonder composer of extensies (alleen pack/unpack). Alleen TrueType met glyf-tabel (geen CFF/OpenType-PostScript).
 * De subset houdt de glyph-nummers van het bronlettertype (CIDToGIDMap /Identity): ongebruikte glyphs worden leeg,
 * samengestelde glyphs nemen hun onderdelen mee. Zo hoeft er niets hernummerd te worden en blijft de uitvoer
 * deterministisch (zelfde tekst → zelfde bytes).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Eén TrueType-lettertype.
 */
final class PdfFont {

	/** Grootste lettertypebestand dat we lezen (bytes). */
	const MAX_BYTES = 20971520;

	/** @var array<string,PdfFont|false> Geladen lettertypen per pad (per verzoek). */
	private static $cache = array();

	/** @var string Bytes van het bestand. */
	private $data;

	/** @var array<string,int[]> Tabellen: tag → [offset, lengte]. */
	private $tables = array();

	/** @var array<int,int> Unicode → glyph. */
	private $cmap = array();

	/** @var int[] Advance widths (font units) per glyph. */
	private $adv = array();

	/** @var int[] Offsets in glyf per glyph (n + 1 waarden). */
	private $loca = array();

	/** @var int */
	public $units = 1000;

	/** @var int */
	public $glyphs = 0;

	/** @var string PostScript-naam. */
	public $name = 'Font';

	/** @var int[] Metriek in 1/1000 em: ascent, descent, cap, bbox (4). */
	public $metrics = array();

	/**
	 * Lettertype laden (gecachet). Null bij een ontbrekend, te groot of ongeschikt bestand.
	 *
	 * @param string $path Pad naar een .ttf.
	 * @return PdfFont|null
	 */
	public static function load( $path ) {
		$path = (string) $path;
		if ( ! array_key_exists( $path, self::$cache ) ) {
			$font = new self();
			self::$cache[ $path ] = $font->read( $path ) ? $font : false;
		}
		return self::$cache[ $path ] ? self::$cache[ $path ] : null;
	}

	/** Cache leegmaken (tests). */
	public static function reset() {
		self::$cache = array();
	}

	/**
	 * Glyph voor een codepunt (0 = ontbreekt).
	 *
	 * @param int $cp Unicode.
	 * @return int
	 */
	public function gid( $cp ) {
		return isset( $this->cmap[ $cp ] ) ? $this->cmap[ $cp ] : 0;
	}

	/**
	 * Breedte van een glyph in 1/1000 em.
	 *
	 * @param int $gid Glyph.
	 * @return float
	 */
	public function width( $gid ) {
		$n = count( $this->adv );
		if ( ! $n ) {
			return 0.0;
		}
		$a = $gid < $n ? $this->adv[ $gid ] : $this->adv[ $n - 1 ];
		return $a * 1000 / $this->units;
	}

	/**
	 * Subset als TrueType-bytes: alleen de gevraagde glyphs (+ .notdef en onderdelen) hebben inhoud.
	 *
	 * @param int[] $gids Gebruikte glyphs.
	 * @return string
	 */
	public function subset( array $gids ) {
		$keep  = array();
		$todo  = array_merge( array( 0 ), array_map( 'intval', $gids ) );
		$glyf  = $this->tables['glyf'][0];
		while ( $todo ) {
			$g = array_pop( $todo );
			if ( $g < 0 || $g >= $this->glyphs || isset( $keep[ $g ] ) ) {
				continue;
			}
			$keep[ $g ] = true;
			foreach ( $this->components( $g ) as $c ) {
				if ( ! isset( $keep[ $c ] ) ) {
					$todo[] = $c;
				}
			}
		}
		$out  = '';
		$loca = array();
		for ( $g = 0; $g < $this->glyphs; $g++ ) {
			$loca[] = strlen( $out );
			if ( isset( $keep[ $g ] ) ) {
				$len = $this->loca[ $g + 1 ] - $this->loca[ $g ];
				if ( $len > 0 ) {
					$out .= substr( $this->data, $glyf + $this->loca[ $g ], $len );
					$out .= str_repeat( "\0", ( 4 - strlen( $out ) % 4 ) % 4 );
				}
			}
		}
		$loca[] = strlen( $out );
		$head   = $this->table( 'head' );
		$head   = substr( $head, 0, 8 ) . "\0\0\0\0" . substr( $head, 12, 38 ) . pack( 'n', 1 ) . substr( $head, 52 );
		$tables = array(
			'glyf' => $out,
			'head' => $head,
			'hhea' => $this->table( 'hhea' ),
			'hmtx' => $this->table( 'hmtx' ),
			'loca' => pack( 'N*', ...$loca ),
			'maxp' => $this->table( 'maxp' ),
		);
		foreach ( array( 'cvt ', 'fpgm', 'prep' ) as $tag ) { // Hinting (alleen als het bronlettertype het heeft).
			if ( isset( $this->tables[ $tag ] ) ) {
				$tables[ $tag ] = $this->table( $tag );
			}
		}
		ksort( $tables, SORT_STRING );
		$num   = count( $tables );
		$pow   = 1;
		$log   = 0;
		while ( $pow * 2 <= $num ) {
			$pow *= 2;
			++$log;
		}
		$font  = pack( 'Nnnnn', 0x00010000, $num, $pow * 16, $log, $num * 16 - $pow * 16 );
		$body  = '';
		$start = 12 + 16 * $num;
		$hpos  = 0;
		foreach ( $tables as $tag => $bytes ) {
			$pad = $bytes . str_repeat( "\0", ( 4 - strlen( $bytes ) % 4 ) % 4 );
			if ( 'head' === $tag ) {
				$hpos = $start + strlen( $body );
			}
			$font .= $tag . pack( 'NNN', self::checksum( $pad ), $start + strlen( $body ), strlen( $bytes ) );
			$body .= $pad;
		}
		$font .= $body;
		$adj   = ( 0xB1B0AFBA - self::checksum( $font ) ) & 0xFFFFFFFF;
		return substr( $font, 0, $hpos + 8 ) . pack( 'N', $adj ) . substr( $font, $hpos + 12 );
	}

	/* ------------------------------------------------------------------ intern */

	/**
	 * Bestand lezen en de nodige tabellen ontleden.
	 *
	 * @param string $path Pad.
	 * @return bool
	 */
	private function read( $path ) {
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) || filesize( $path ) > self::MAX_BYTES || filesize( $path ) < 12 ) {
			return false;
		}
		$data = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- eigen lettertypebestand uit de plugin
		$ver  = substr( $data, 0, 4 );
		if ( "\x00\x01\x00\x00" !== $ver && 'true' !== $ver ) {
			return false; // CFF ('OTTO'), collecties ('ttcf') en andere formaten niet.
		}
		$this->data = $data;
		$n          = $this->u16( 4 );
		if ( 12 + 16 * $n > strlen( $data ) ) {
			return false;
		}
		for ( $i = 0; $i < $n; $i++ ) {
			$p   = 12 + 16 * $i;
			$off = $this->u32( $p + 8 );
			$len = $this->u32( $p + 12 );
			if ( $off + $len > strlen( $data ) ) {
				return false;
			}
			$this->tables[ substr( $data, $p, 4 ) ] = array( $off, $len );
		}
		foreach ( array( 'head', 'hhea', 'maxp', 'hmtx', 'loca', 'glyf', 'cmap' ) as $tag ) {
			if ( ! isset( $this->tables[ $tag ] ) ) {
				return false;
			}
		}
		if ( isset( $this->tables['OS/2'] ) && ( $this->u16( $this->tables['OS/2'][0] + 8 ) & 0x0002 ) ) {
			return false; // fsType "restricted license embedding": niet insluiten.
		}
		$head         = $this->tables['head'][0];
		$this->units  = max( 16, $this->u16( $head + 18 ) );
		$long         = 1 === $this->u16( $head + 50 );
		$this->glyphs = $this->u16( $this->tables['maxp'][0] + 4 );
		if ( $this->glyphs < 1 ) {
			return false;
		}
		// loca.
		$lo = $this->tables['loca'][0];
		$gl = $this->tables['glyf'][1];
		for ( $g = 0; $g <= $this->glyphs; $g++ ) {
			$v = $long ? $this->u32( $lo + 4 * $g ) : 2 * $this->u16( $lo + 2 * $g );
			if ( $v > $gl || ( $g > 0 && $v < $this->loca[ $g - 1 ] ) ) {
				return false;
			}
			$this->loca[] = $v;
		}
		// hmtx.
		$hm  = $this->tables['hmtx'][0];
		$num = min( $this->u16( $this->tables['hhea'][0] + 34 ), $this->glyphs );
		if ( $num < 1 || 4 * $num > $this->tables['hmtx'][1] ) {
			return false;
		}
		for ( $g = 0; $g < $num; $g++ ) {
			$this->adv[] = $this->u16( $hm + 4 * $g );
		}
		$this->read_cmap();
		if ( ! $this->cmap ) {
			return false;
		}
		// Metriek (1/1000 em).
		$k     = 1000 / $this->units;
		$hh    = $this->tables['hhea'][0];
		$asc   = $this->s16( $hh + 4 );
		$desc  = $this->s16( $hh + 6 );
		$cap   = (int) round( $asc * 0.7 );
		if ( isset( $this->tables['OS/2'] ) && $this->u16( $this->tables['OS/2'][0] ) >= 2 && $this->tables['OS/2'][1] >= 90 ) {
			$cap = $this->s16( $this->tables['OS/2'][0] + 88 );
		}
		$this->metrics = array(
			'ascent'  => (int) round( $asc * $k ),
			'descent' => (int) round( $desc * $k ),
			'cap'     => (int) round( $cap * $k ),
			'bbox'    => array( (int) round( $this->s16( $head + 36 ) * $k ), (int) round( $this->s16( $head + 38 ) * $k ), (int) round( $this->s16( $head + 40 ) * $k ), (int) round( $this->s16( $head + 42 ) * $k ) ),
		);
		$this->name = $this->ps_name( $path );
		return true;
	}

	/** Unicode-tabel lezen (formaat 4 en 12, Windows Unicode of Unicode-platform). */
	private function read_cmap() {
		$base = $this->tables['cmap'][0];
		$n    = $this->u16( $base + 2 );
		$best = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$p   = $base + 4 + 8 * $i;
			$pid = $this->u16( $p );
			$eid = $this->u16( $p + 2 );
			$off = $base + $this->u32( $p + 4 );
			if ( $off + 4 > strlen( $this->data ) ) {
				continue;
			}
			$fmt = $this->u16( $off );
			if ( ( 3 === $pid && in_array( $eid, array( 1, 10 ), true ) ) || 0 === $pid ) {
				if ( 12 === $fmt ) {
					$best[0] = $off;
				} elseif ( 4 === $fmt && ! isset( $best[1] ) ) {
					$best[1] = $off;
				}
			}
		}
		if ( isset( $best[1] ) ) {
			$this->cmap4( $best[1] );
		}
		if ( isset( $best[0] ) ) {
			$this->cmap12( $best[0] );
		}
	}

	/** Formaat 4. */
	private function cmap4( $off ) {
		$segs = $this->u16( $off + 6 ) >> 1;
		$ends = $off + 14;
		$sts  = $ends + 2 * $segs + 2;
		$dels = $sts + 2 * $segs;
		$rngs = $dels + 2 * $segs;
		for ( $s = 0; $s < $segs; $s++ ) {
			$end   = $this->u16( $ends + 2 * $s );
			$start = $this->u16( $sts + 2 * $s );
			$delta = $this->u16( $dels + 2 * $s );
			$ro    = $this->u16( $rngs + 2 * $s );
			if ( $start > $end || 0xFFFF === $start ) {
				continue;
			}
			for ( $c = $start; $c <= $end; $c++ ) {
				if ( 0 === $ro ) {
					$g = ( $c + $delta ) & 0xFFFF;
				} else {
					$p = $rngs + 2 * $s + $ro + 2 * ( $c - $start );
					$g = $p + 2 <= strlen( $this->data ) ? $this->u16( $p ) : 0;
					$g = $g ? ( $g + $delta ) & 0xFFFF : 0;
				}
				if ( $g > 0 && $g < $this->glyphs ) {
					$this->cmap[ $c ] = $g;
				}
			}
		}
	}

	/** Formaat 12. */
	private function cmap12( $off ) {
		$n = $this->u32( $off + 12 );
		for ( $i = 0; $i < $n && $i < 100000; $i++ ) {
			$p     = $off + 16 + 12 * $i;
			$start = $this->u32( $p );
			$end   = min( $this->u32( $p + 4 ), $start + 65535 );
			$g     = $this->u32( $p + 8 );
			for ( $c = $start; $c <= $end; $c++, $g++ ) {
				if ( $g > 0 && $g < $this->glyphs ) {
					$this->cmap[ $c ] = $g;
				}
			}
		}
	}

	/**
	 * Onderdelen van een samengestelde glyph.
	 *
	 * @param int $g Glyph.
	 * @return int[]
	 */
	private function components( $g ) {
		$len = $this->loca[ $g + 1 ] - $this->loca[ $g ];
		if ( $len < 10 ) {
			return array();
		}
		$p   = $this->tables['glyf'][0] + $this->loca[ $g ];
		$end = $p + $len;
		if ( $this->s16( $p ) >= 0 ) {
			return array();
		}
		$out = array();
		$p  += 10;
		do {
			if ( $p + 4 > $end ) {
				break;
			}
			$flags = $this->u16( $p );
			$out[] = $this->u16( $p + 2 );
			$p    += 4 + ( ( $flags & 0x0001 ) ? 4 : 2 );
			if ( $flags & 0x0008 ) {
				$p += 2;
			} elseif ( $flags & 0x0040 ) {
				$p += 4;
			} elseif ( $flags & 0x0080 ) {
				$p += 8;
			}
		} while ( $flags & 0x0020 );
		return $out;
	}

	/** PostScript-naam (name-tabel, ID 6), anders de bestandsnaam. */
	private function ps_name( $path ) {
		$name = '';
		if ( isset( $this->tables['name'] ) ) {
			$b     = $this->tables['name'][0];
			$n     = $this->u16( $b + 2 );
			$store = $b + $this->u16( $b + 4 );
			for ( $i = 0; $i < $n; $i++ ) {
				$p = $b + 6 + 12 * $i;
				if ( 6 !== $this->u16( $p + 6 ) ) {
					continue;
				}
				$raw = substr( $this->data, $store + $this->u16( $p + 10 ), $this->u16( $p + 8 ) );
				$raw = 3 === $this->u16( $p ) ? preg_replace( '/\x00(.)/s', '$1', $raw ) : $raw;
				$name = (string) $raw;
				break;
			}
		}
		$name = preg_replace( '/[^A-Za-z0-9\-]/', '', '' !== $name ? $name : pathinfo( $path, PATHINFO_FILENAME ) );
		return '' !== $name ? substr( $name, 0, 60 ) : 'Font';
	}

	/** Ruwe tabel. */
	private function table( $tag ) {
		return substr( $this->data, $this->tables[ $tag ][0], $this->tables[ $tag ][1] );
	}

	/** Controlesom (uint32, met nullen aangevuld tot een veelvoud van 4). */
	private static function checksum( $bytes ) {
		$bytes .= str_repeat( "\0", ( 4 - strlen( $bytes ) % 4 ) % 4 );
		$sum    = 0;
		foreach ( str_split( $bytes, 65536 ) as $chunk ) {
			foreach ( unpack( 'N*', $chunk ) as $v ) {
				$sum = ( $sum + ( $v & 0xFFFFFFFF ) ) & 0xFFFFFFFF;
			}
		}
		return $sum;
	}

	/** Unsigned 16 bit. */
	private function u16( $p ) {
		if ( $p < 0 || ! isset( $this->data[ $p + 1 ] ) ) {
			return 0;
		}
		return ( ord( $this->data[ $p ] ) << 8 ) | ord( $this->data[ $p + 1 ] );
	}

	/** Signed 16 bit. */
	private function s16( $p ) {
		$v = $this->u16( $p );
		return $v >= 0x8000 ? $v - 0x10000 : $v;
	}

	/** Unsigned 32 bit. */
	private function u32( $p ) {
		if ( $p < 0 || ! isset( $this->data[ $p + 3 ] ) ) {
			return 0;
		}
		$v = unpack( 'N', substr( $this->data, $p, 4 ) );
		return (int) $v[1] & 0xFFFFFFFF;
	}
}
