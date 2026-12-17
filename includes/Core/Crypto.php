<?php
/**
 * Versleuteling van geheimen (betaalsleutels) in de database. Sleutel afgeleid van de WordPress-salts.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

/**
 * AES-256-GCM met willekeurige nonce.
 */
final class Crypto {

	/** Sleutel van 32 bytes. */
	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|zeplanix-flow-secret', true );
	}

	/**
	 * Versleutelen.
	 *
	 * @param string $plain Tekst.
	 * @return string Base64 (versie.nonce.tag.data) of lege tekst.
	 */
	public static function seal( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain || ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}
		$nonce = random_bytes( 12 );
		$tag   = '';
		$data  = openssl_encrypt( $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $nonce, $tag );
		return false === $data ? '' : 'v1.' . base64_encode( $nonce . $tag . $data );
	}

	/**
	 * Ontsleutelen.
	 *
	 * @param string $sealed Resultaat van seal().
	 * @return string Lege tekst als het niet lukt (bv. salts gewijzigd).
	 */
	public static function open( $sealed ) {
		$sealed = (string) $sealed;
		if ( 0 !== strpos( $sealed, 'v1.' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $sealed, 3 ), true );
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $plain ? '' : $plain;
	}
}
