<?php
/**
 * Waarden uit de adresbalk van het beheer lezen, altijd na een nonce (0.15.1, WordPress.org-review, chassis van One).
 *
 * Elke beheerlink die een toestand draagt (dossier, offerte, filter, melding na opslaan) krijgt de nonce `_zxv` via nav().
 * arg()/int()/key() controleren die nonce vóór er iets uit $_GET gelezen wordt. Ontbreekt ze of is ze verlopen, dan geeft
 * de functie de standaardwaarde: het scherm toont de standaardweergave, nooit een fout.
 *
 * Links die buiten de sessie van de gebruiker ontstaan (e-mails, cron) dragen geen nonce maar een anker
 * (`#zf-open-quote-12`): admin.js maakt daar op de beheerpagina een link met verse nonce van (open_url()).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Beheerlinks met nonce en het lezen ervan.
 */
final class Req {

	/** Naam van het nonce-veld en de nonce-actie. */
	const FIELD  = '_zxv';
	const ACTION = 'zeplanix_flow_nav';

	/** Soorten voor open_url(): soort => array( pagina, parameter ). */
	const OPEN = array(
		'dossier' => array( 'zeplanix-flow', 'dossier' ),
		'quote'   => array( 'zeplanix-flow-quotes', 'quote' ),
		'wo'      => array( 'zeplanix-flow-workorders', 'wo' ),
		'day'     => array( 'zeplanix-flow-agenda', 'day' ),
	);

	/** Een beheer-URL met de nonce van de huidige gebruiker. */
	public static function nav( $url ) {
		return add_query_arg( self::FIELD, wp_create_nonce( self::ACTION ), $url );
	}

	/** admin.php?page=<page>&<args> met nonce (zonder args: zonder nonce, er valt niets te lezen). */
	public static function page( $page, array $args = array(), $hash = '' ) {
		$url = add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) );
		$url = $args ? self::nav( $url ) : $url;
		return $url . ( '' !== (string) $hash ? '#' . ltrim( (string) $hash, '#' ) : '' );
	}

	/**
	 * Link voor een e-mail of een andere plek buiten de sessie: beheerpagina + anker, geen nonce.
	 * admin.js zet het anker op de pagina om naar een link met nonce.
	 *
	 * @param string     $kind Soort uit OPEN.
	 * @param int|string $id   Id (of datum J-m-d bij 'day').
	 */
	public static function open_url( $kind, $id ) {
		if ( ! isset( self::OPEN[ $kind ] ) ) {
			return admin_url( 'admin.php?page=zeplanix-flow' );
		}
		$id = 'day' === $kind ? preg_replace( '/[^0-9-]/', '', (string) $id ) : (string) absint( $id );
		return admin_url( 'admin.php?page=' . self::OPEN[ $kind ][0] ) . '#zf-open-' . $kind . '-' . $id;
	}

	/** Sjablonen voor admin.js: soort => URL met nonce en __ID__. */
	public static function open_templates() {
		$out = array();
		foreach ( self::OPEN as $kind => $def ) {
			$out[ $kind ] = self::page( $def[0], array( $def[1] => '__ID__' ) );
		}
		return $out;
	}

	/** Nonce voor het verborgen veld `_zxv` van een GET-formulier (zoeken, filters). */
	public static function nonce() {
		return wp_create_nonce( self::ACTION );
	}

	/**
	 * De enige plek waar het beheer een waarde uit $_GET leest: eerst de nonce, dan de waarde als platte tekst.
	 *
	 * @param string $key     Parameter.
	 * @param string $default Waarde zonder parameter of zonder geldige nonce.
	 * @return string
	 */
	public static function arg( $key, $default = '' ) {
		if ( ! isset( $_GET[ $key ] ) ) {
			return $default;
		}
		if ( ! isset( $_GET[ self::FIELD ] ) ) {
			return $default;
		}
		$nonce = sanitize_text_field( wp_unslash( $_GET[ self::FIELD ] ) );
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			return $default;
		}
		if ( ! is_scalar( $_GET[ $key ] ) ) {
			return $default;
		}
		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
	}

	/** Geheel getal ≥ 0 (absint), standaard 0. */
	public static function int( $key, $default = 0 ) {
		$v = self::arg( $key, null );
		return null === $v ? (int) $default : absint( $v );
	}

	/** Sleutel (sanitize_key). */
	public static function key( $key, $default = '' ) {
		$v = self::arg( $key, null );
		return null === $v ? (string) $default : sanitize_key( $v );
	}

	/** Bestaat de parameter (met geldige nonce)? */
	public static function has( $key ) {
		return null !== self::arg( $key, null );
	}

	/* ------------------------------------------------------------------ formulieren (POST) */

	/**
	 * Opgeschoonde kopie van het verstuurde formulier (0.15.5, WordPress.org-review: nooit de ruwe $_POST doorgeven).
	 *
	 * Alleen aanroepen ná de nonce- en rechtencontrole van de handler. Elk veld wordt hier opgeschoond, ook geneste lijsten;
	 * de domeinlaag schoont daarna nog eens per veld op (strenger waar dat kan: absint, sanitize_email, sanitize_key …).
	 * Standaard: platte tekst met behoud van regeleinden (sanitize_textarea_field). Afwijkende velden geef je mee in $types:
	 * 'url' (esc_url_raw), 'email' (sanitize_email), 'int' (absint), 'key' (sanitize_key), 'json' (ontleden, elke tekst
	 * opschonen, opnieuw coderen) of 'secret' (wachtwoorden en sleutels: alleen omringende spaties en stuurtekens weg, een
	 * wachtwoord mag niet veranderen).
	 *
	 * @param array $types Veld => soort, voor velden die geen gewone tekst zijn.
	 * @return array Veld => opgeschoonde waarde (geen slashes).
	 */
	public static function post( array $types = array() ) {
		$out = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- de handler controleert de nonce vóór deze aanroep (zie de docblock).
		foreach ( array_keys( $_POST ) as $field ) {
			$field = (string) $field;
			if ( ! preg_match( '/^[A-Za-z0-9_\-]+$/', $field ) ) {
				continue; // Onverwachte veldnaam: niet doorgeven.
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- zie hierboven.
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}
			$type = isset( $types[ $field ] ) ? (string) $types[ $field ] : 'text';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- zie hierboven.
			if ( is_array( $_POST[ $field ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- zie hierboven.
				$out[ $field ] = map_deep( wp_unslash( $_POST[ $field ] ), 'sanitize_textarea_field' );
				continue;
			}
			switch ( $type ) {
				case 'url':
					// phpcs:ignore WordPress.Security.NonceVerification.Missing -- zie hierboven.
					$out[ $field ] = trim( esc_url_raw( wp_unslash( (string) $_POST[ $field ] ) ) );
					break;
				case 'email':
					// phpcs:ignore WordPress.Security.NonceVerification.Missing -- zie hierboven.
					$out[ $field ] = sanitize_email( wp_unslash( (string) $_POST[ $field ] ) );
					break;
				case 'int':
					// phpcs:ignore WordPress.Security.NonceVerification.Missing -- zie hierboven.
					$out[ $field ] = absint( wp_unslash( (string) $_POST[ $field ] ) );
					break;
				case 'key':
					// phpcs:ignore WordPress.Security.NonceVerification.Missing -- zie hierboven.
					$out[ $field ] = sanitize_key( wp_unslash( (string) $_POST[ $field ] ) );
					break;
				case 'json':
					// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_json() ontleedt en schoont elke tekstwaarde op (vooraf opschonen zou de JSON kunnen breken).
					$out[ $field ] = self::clean_json( wp_unslash( (string) $_POST[ $field ] ) );
					break;
				case 'secret':
					// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_secret() schoont op: een wachtwoord mag niet van inhoud veranderen.
					$out[ $field ] = self::clean_secret( wp_unslash( (string) $_POST[ $field ] ) );
					break;
				default:
					// phpcs:ignore WordPress.Security.NonceVerification.Missing -- zie hierboven.
					$out[ $field ] = sanitize_textarea_field( wp_unslash( (string) $_POST[ $field ] ) );
			}
		}
		return $out;
	}

	/** JSON-veld: ontleden, elke tekstwaarde opschonen, opnieuw coderen ('' als het geen geldige JSON is). */
	public static function clean_json( $json ) {
		$data = json_decode( (string) $json, true );
		if ( null === $data && 'null' !== trim( (string) $json ) ) {
			return '';
		}
		$data = map_deep(
			$data,
			static function ( $v ) {
				return is_string( $v ) ? sanitize_textarea_field( $v ) : $v;
			}
		);
		return (string) wp_json_encode( $data );
	}

	/** Wachtwoord of sleutel: omringende spaties en stuurtekens weg, verder ongewijzigd (max. 500 tekens). */
	public static function clean_secret( $value ) {
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $value );
		return substr( trim( $value ), 0, 500 );
	}

	/**
	 * Geüploade bestanden van één veld als lijst van losse bestanden, elk element genormaliseerd (0.15.5).
	 * Werkt met een enkel veld (name="x") en een meervoudig veld (name="x[]"). Alleen na de nonce aanroepen.
	 * De inhoud wordt in Core\Files::store() en Domain\Import::upload() gecontroleerd (type, grootte, echte inhoud).
	 *
	 * @param string $field Veldnaam.
	 * @return array Lijst van array( name, type, tmp_name, error, size ).
	 */
	public static function files( $field ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- de handler controleert de nonce vóór deze aanroep.
		if ( empty( $_FILES[ $field ] ) || ! is_array( $_FILES[ $field ] ) ) {
			return array();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- hieronder per element opgeschoond.
		$f     = $_FILES[ $field ];
		$multi = is_array( $f['name'] ?? null );
		$names = $multi ? (array) $f['name'] : array( $f['name'] ?? '' );
		$out   = array();
		foreach ( array_keys( $names ) as $i ) {
			$pick  = static function ( $k ) use ( $f, $multi, $i ) {
				return $multi ? ( $f[ $k ][ $i ] ?? '' ) : ( $f[ $k ] ?? '' );
			};
			$out[] = array(
				'name'     => sanitize_file_name( (string) $pick( 'name' ) ),
				'type'     => sanitize_mime_type( (string) $pick( 'type' ) ),
				'tmp_name' => (string) $pick( 'tmp_name' ), // Pad van PHP zelf; Files::store() eist is_uploaded_file().
				'error'    => (int) $pick( 'error' ),
				'size'     => absint( $pick( 'size' ) ),
			);
		}
		return $out;
	}
}
