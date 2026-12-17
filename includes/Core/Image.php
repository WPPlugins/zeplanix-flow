<?php
/**
 * Foto's klaarmaken voor de eigen PDF-generator (geen externe bibliotheek).
 *
 * Met GD: openen, rechtzetten volgens EXIF (gsm-foto's staan anders gekanteld), transparantie op wit, verkleinen tot
 * MAX_PX en opnieuw opslaan als JPEG. Zo blijft een werkbon met tien gsm-foto's een paar MB in plaats van vijftig.
 * Zonder GD (of te weinig geheugen): alleen JPEG, ongewijzigd ingesloten; de kanteling gebeurt dan in de PDF zelf.
 * PNG/WEBP zonder GD kunnen niet: de pdf toont dan een vak met uitleg.
 *
 * Deterministisch: zelfde bestand → zelfde bytes (vaste kwaliteit, geen metadata).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Afbeeldingen voor pdf's.
 */
final class Image {

	/** Langste zijde na verkleinen (pixels). Genoeg voor een halve A4-breedte op 200 dpi. */
	const MAX_PX = 1400;

	/** JPEG-kwaliteit bij opnieuw opslaan. */
	const QUALITY = 80;

	/** Grootste ongewijzigd in te sluiten JPEG zonder GD (bytes). */
	const RAW_MAX = 6291456;

	/**
	 * Afbeelding uit een bestand klaarmaken.
	 *
	 * @param string $path Pad.
	 * @param string $mime image/jpeg|image/png|image/webp.
	 * @param bool   $gd   GD gebruiken als het kan (false = terugval testen).
	 * @return array|null [ data, px_w, px_h, cs (DeviceRGB|DeviceGray|DeviceCMYK), invert (Adobe-CMYK), rot (0|90|180|270, met de klok mee), w, h (weergave) ]
	 */
	public static function for_pdf( $path, $mime, $gd = true ) {
		$bytes = is_readable( (string) $path ) ? (string) file_get_contents( $path ) : '';
		if ( '' === $bytes ) {
			return null;
		}
		$rot = 'image/jpeg' === $mime ? self::rotation( self::exif_orientation( $bytes ) ) : 0;
		if ( $gd && self::gd_can( $mime ) ) {
			$img = self::via_gd( $bytes, $mime, $rot );
			if ( $img ) {
				return $img;
			}
		}
		if ( 'image/jpeg' !== $mime || strlen( $bytes ) > self::RAW_MAX ) {
			return null;
		}
		$info = self::jpeg_info( $bytes );
		if ( ! $info ) {
			return null;
		}
		$cs   = array( 1 => 'DeviceGray', 3 => 'DeviceRGB', 4 => 'DeviceCMYK' );
		$turn = 90 === $rot || 270 === $rot;
		return array(
			'data'   => $bytes,
			'px_w'   => $info['w'],
			'px_h'   => $info['h'],
			'cs'     => $cs[ $info['c'] ] ?? 'DeviceRGB',
			'invert' => 4 === $info['c'] && $info['adobe'],
			'rot'    => $rot,
			'w'      => $turn ? $info['h'] : $info['w'],
			'h'      => $turn ? $info['w'] : $info['h'],
		);
	}

	/** Kan GD dit type openen? */
	private static function gd_can( $mime ) {
		if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagejpeg' ) ) {
			return false;
		}
		$t = function_exists( 'imagetypes' ) ? imagetypes() : 0;
		if ( 'image/jpeg' === $mime ) {
			return (bool) ( $t & IMG_JPG );
		}
		if ( 'image/png' === $mime ) {
			return (bool) ( $t & IMG_PNG );
		}
		if ( 'image/webp' === $mime ) {
			return defined( 'IMG_WEBP' ) && (bool) ( $t & IMG_WEBP );
		}
		return false;
	}

	/**
	 * Geheugen dat GD op zijn piek nodig heeft (bytes). Met de in PHP ingebouwde GD telt elke pixel mee voor
	 * memory_limit; overschatten geeft hooguit de terugval, onderschatten een fatale fout bij het afronden.
	 * Piek: bron (4 bytes per pixel) + bij draaien een tweede volledige kopie (imagerotate, de bron bestaat dan nog)
	 * + het verkleinde beeld + marge.
	 *
	 * @param int $w   Breedte van de bron.
	 * @param int $h   Hoogte van de bron.
	 * @param int $rot 0|90|180|270.
	 * @return int
	 */
	public static function gd_need( $w, $h, $rot ) {
		$px    = max( 1, $w ) * max( 1, $h );
		$scale = min( 1, self::MAX_PX / max( 1, $w, $h ) );
		$dst   = (int) ceil( $w * $scale ) * (int) ceil( $h * $scale ) * 4;
		return (int) ( $px * 4 * ( $rot ? 2 : 1 ) + $dst + 8 * MB_IN_BYTES );
	}

	/** Openen, rechtzetten, verkleinen en als JPEG opslaan. Null bij te weinig geheugen of een fout. */
	private static function via_gd( $bytes, $mime, $rot ) {
		$size = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- ongeldige afbeelding = null.
		if ( ! $size || $size[0] < 1 || $size[1] < 1 ) {
			return null;
		}
		$need = self::gd_need( (int) $size[0], (int) $size[1], (int) $rot );
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit > 0 && memory_get_usage() + $need > $limit ) {
			return null; // Terugval: JPEG ongewijzigd insluiten.
		}
		$src = @imagecreatefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- een ongeldige afbeelding geeft false; dat wordt hierna afgehandeld
		if ( ! $src ) {
			return null;
		}
		if ( $rot ) {
			$turned = imagerotate( $src, 360 - $rot, 0 ); // imagerotate draait tegen de klok in.
			imagedestroy( $src );
			if ( ! $turned ) {
				return null;
			}
			$src = $turned;
		}
		$w     = imagesx( $src );
		$h     = imagesy( $src );
		$scale = min( 1, self::MAX_PX / max( $w, $h ) );
		$nw    = max( 1, (int) round( $w * $scale ) );
		$nh    = max( 1, (int) round( $h * $scale ) );
		$dst   = imagecreatetruecolor( $nw, $nh );
		imagefill( $dst, 0, 0, imagecolorallocate( $dst, 255, 255, 255 ) ); // Transparant → wit.
		imagecopyresampled( $dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h );
		imagedestroy( $src );
		ob_start();
		imageinterlace( $dst, false );
		$ok   = imagejpeg( $dst, null, self::QUALITY );
		$data = (string) ob_get_clean();
		imagedestroy( $dst );
		if ( ! $ok || '' === $data ) {
			return null;
		}
		return array(
			'data'   => $data,
			'px_w'   => $nw,
			'px_h'   => $nh,
			'cs'     => 'DeviceRGB',
			'invert' => false,
			'rot'    => 0,
			'w'      => $nw,
			'h'      => $nh,
		);
	}

	/**
	 * Afmetingen en kleurkanalen van een JPEG (SOF-segment). Null als het geen bruikbare JPEG is.
	 *
	 * @return array|null [ w, h, c, adobe ]
	 */
	public static function jpeg_info( $bytes ) {
		$len = strlen( $bytes );
		if ( $len < 4 || "\xFF\xD8" !== substr( $bytes, 0, 2 ) ) {
			return null;
		}
		$i     = 2;
		$adobe = false;
		while ( $i + 4 <= $len ) {
			if ( "\xFF" !== $bytes[ $i ] ) {
				return null;
			}
			$m = ord( $bytes[ $i + 1 ] );
			if ( 0xFF === $m ) { // Opvulling.
				++$i;
				continue;
			}
			if ( 0xD8 === $m || ( $m >= 0xD0 && $m <= 0xD7 ) || 0x01 === $m ) {
				$i += 2;
				continue;
			}
			$seg = unpack( 'n', substr( $bytes, $i + 2, 2 ) )[1];
			if ( $seg < 2 || $i + 2 + $seg > $len ) {
				return null;
			}
			if ( 0xEE === $m && 'Adobe' === substr( $bytes, $i + 4, 5 ) ) {
				$adobe = true;
			}
			// SOF0–SOF15 behalve DHT (C4), JPG (C8) en DAC (CC). Rekenkundige codering (C9–CF) kan een pdf-lezer niet altijd.
			if ( in_array( $m, array( 0xC0, 0xC1, 0xC2 ), true ) ) {
				if ( $seg < 8 ) {
					return null;
				}
				$h = unpack( 'n', substr( $bytes, $i + 5, 2 ) )[1];
				$w = unpack( 'n', substr( $bytes, $i + 7, 2 ) )[1];
				$c = ord( $bytes[ $i + 9 ] );
				if ( $w < 1 || $h < 1 || ! in_array( $c, array( 1, 3, 4 ), true ) ) {
					return null;
				}
				return array( 'w' => $w, 'h' => $h, 'c' => $c, 'adobe' => $adobe );
			}
			if ( $m >= 0xC3 && $m <= 0xCF && ! in_array( $m, array( 0xC4, 0xC8, 0xCC ), true ) ) {
				return null; // Lossless of rekenkundig: niet insluiten.
			}
			if ( 0xDA === $m ) {
				return null; // Beelddata vóór een SOF: ongeldig.
			}
			$i += 2 + $seg;
		}
		return null;
	}

	/**
	 * EXIF-oriëntatie (1–8) uit een JPEG; 1 als er niets staat of het niet leesbaar is.
	 */
	public static function exif_orientation( $bytes ) {
		$len = strlen( $bytes );
		if ( $len < 4 || "\xFF\xD8" !== substr( $bytes, 0, 2 ) ) {
			return 1;
		}
		$i = 2;
		while ( $i + 4 <= $len && "\xFF" === $bytes[ $i ] ) {
			$m   = ord( $bytes[ $i + 1 ] );
			$seg = unpack( 'n', substr( $bytes, $i + 2, 2 ) )[1];
			if ( 0xDA === $m || $seg < 2 ) {
				break;
			}
			if ( 0xE1 === $m && "Exif\0\0" === substr( $bytes, $i + 4, 6 ) ) {
				return self::tiff_orientation( substr( $bytes, $i + 10, $seg - 8 ) );
			}
			$i += 2 + $seg;
		}
		return 1;
	}

	/** Oriëntatie uit het TIFF-deel van een EXIF-blok (IFD0, tag 0x0112). */
	private static function tiff_orientation( $t ) {
		if ( strlen( $t ) < 8 ) {
			return 1;
		}
		$le = 'II' === substr( $t, 0, 2 );
		if ( ! $le && 'MM' !== substr( $t, 0, 2 ) ) {
			return 1;
		}
		$u16 = static function ( $o ) use ( $t, $le ) {
			return strlen( $t ) >= $o + 2 ? unpack( $le ? 'v' : 'n', substr( $t, $o, 2 ) )[1] : 0;
		};
		$u32 = static function ( $o ) use ( $t, $le ) {
			return strlen( $t ) >= $o + 4 ? unpack( $le ? 'V' : 'N', substr( $t, $o, 4 ) )[1] : 0;
		};
		$ifd = $u32( 4 );
		$n   = $u16( $ifd );
		for ( $k = 0; $k < min( $n, 200 ); $k++ ) {
			$e = $ifd + 2 + 12 * $k;
			if ( 0x0112 === $u16( $e ) ) {
				$v = $u16( $e + 8 );
				return $v >= 1 && $v <= 8 ? $v : 1;
			}
		}
		return 1;
	}

	/**
	 * Draaiing (met de klok mee) voor een EXIF-oriëntatie. Gespiegelde varianten (2, 4, 5, 7) komen van gsm-camera's
	 * praktisch niet voor; ze krijgen de dichtstbijzijnde draaiing zonder spiegeling.
	 */
	public static function rotation( $orientation ) {
		$map = array( 1 => 0, 2 => 0, 3 => 180, 4 => 180, 5 => 90, 6 => 90, 7 => 270, 8 => 270 );
		return $map[ (int) $orientation ] ?? 0;
	}
}
