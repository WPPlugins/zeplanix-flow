<?php
/**
 * Kleine hulpfuncties: normaliseren, nummers, wijzigingslog, instellingen.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Hulpfuncties.
 */
final class Util {

	const SETTINGS = 'zeplanix_flow_settings';

	/** Standaardinstellingen. */
	public static function defaults() {
		return array(
			'company'      => get_bloginfo( 'name' ),
			'notify_email' => get_option( 'admin_email' ),
			// Klantapp light (0.15.0): contact met één tik en veelgestelde vragen op de klantpagina. Leeg = niet tonen.
			'client_phone' => '',
			'client_email' => '',
			'client_faq'   => '',
			'country'      => 'BE',
			'max_files'    => 8,
			'max_mb'       => 10,
			// Boeken (M3).
			'lead_minutes'      => 120,
			'horizon_days'      => 90,
			'cancel_hours'      => 24,
			'hold_minutes'      => 15,
			'reminder_hours'    => '24,2',
			'checkin'           => 1,
			'service_postcodes' => '',
			// Reistijd tussen twee afspraken op locatie (minuten, 0 = uit). Vaste marge zonder kaartdienst.
			'travel_minutes'    => 0,
			// Werkbonnen (M5): uurtarief voor geregistreerde uren (0 = alleen tijd registreren) en interne kostprijs per uur (centen).
			'hour_rate'         => 0,
			'hour_cost'         => 0,
			// Vandaag te doen (M6): offerte zonder antwoord na x dagen, aanvaarde offerte zonder afspraak na x dagen.
			'task_quote_days'   => 7,
			'task_plan_days'    => 2,
			// Link naar de reviewpagina (Google, Trustpilot …) voor de automatisering "Om een review vragen".
			'review_url'        => '',
			// Facturatie (M7a): na hoeveel dagen een afgewerkt, niet gefactureerd dossier een melding geeft; naam van het pakket.
			'task_invoice_days' => 2,
			// Onderhoud (M8): zoveel dagen vóór de vervaldatum verschijnt "onderhoud plannen" in Vandaag.
			'task_maint_days'   => 30,
			'accounting'        => '',
			// Betaalverzoeken (M7b): rekening voor overschrijvingen (IBAN) en naam van de rekeninghouder.
			'bank_iban'         => '',
			'bank_holder'       => '',
			// Werkplek op de website (0.14.0, Pro). Standaard uit: een upgrade zet geen knop op een bestaande site.
			'ws_on'             => 0,
			'ws_slug'           => 'werkplek',
			'ws_button'         => 1,
			'ws_who'            => 'all',
			'ws_place'          => 'header',
			'ws_tries'          => 5,
			'ws_minutes'        => 15,
			// Wachtlijst (M3b).
			'waitlist'               => 1,
			'waitlist_offer_minutes' => 60,
			'mollie_key_enc'    => '',
			'page_booking'      => 0,
			'page_manage'       => 0,
			'page_checkin'      => 0,
			'page_quote'        => 0,
			'prefix'       => array(
				'dossier'   => 'D',
				'quote'     => 'OFF',
				'workorder' => 'WB',
				'document'  => 'DOC',
				// Betaalverzoek (geen factuur: Flow nummert geen facturen).
				'payment_request' => 'BV',
			),
		);
	}

	/**
	 * Instelling ophalen.
	 *
	 * @param string $key Sleutel.
	 * @return mixed
	 */
	public static function setting( $key ) {
		$all = wp_parse_args( (array) get_option( self::SETTINGS, array() ), self::defaults() );
		return $all[ $key ] ?? null;
	}

	/** E-mailadres vergelijkbaar maken. */
	public static function norm_email( $email ) {
		$email = sanitize_email( (string) $email );
		return $email ? strtolower( $email ) : '';
	}

	/**
	 * Telefoonnummer vergelijkbaar maken: alleen cijfers, internationaal zonder +.
	 * 0471 12 34 56 (BE) → 32471123456 · +32 471… en 0032 471… → idem.
	 *
	 * @param string $phone   Invoer.
	 * @param string $country Landcode van de zaak voor nationale nummers.
	 * @return string
	 */
	public static function norm_phone( $phone, $country = 'BE' ) {
		$raw    = trim( (string) $phone );
		$digits = preg_replace( '/\D+/', '', $raw );
		if ( '' === $digits || strlen( $digits ) < 6 ) {
			return '';
		}
		if ( 0 === strpos( $raw, '+' ) ) {
			return $digits;
		}
		if ( 0 === strpos( $digits, '00' ) ) {
			return substr( $digits, 2 );
		}
		$cc = array(
			'BE' => '32',
			'NL' => '31',
			'FR' => '33',
			'DE' => '49',
			'LU' => '352',
			'ES' => '34',
		);
		if ( 0 === strpos( $digits, '0' ) && isset( $cc[ $country ] ) ) {
			return $cc[ $country ] . substr( $digits, 1 );
		}
		return $digits;
	}

	/**
	 * Volgend nummer in een reeks, atomair (rij-lock in de transactie). Bv. D-2026-0007.
	 *
	 * @param string $type dossier|quote|workorder|document.
	 * @return string|\WP_Error
	 */
	public static function next_number( $type ) {
		global $wpdb;
		// Standaardvoorvoegsels eronder: een opgeslagen lijst van een oudere versie mist nieuwe soorten.
		$prefixes = array_merge( (array) self::defaults()['prefix'], (array) self::setting( 'prefix' ) );
		$prefix   = isset( $prefixes[ $type ] ) ? $prefixes[ $type ] : strtoupper( substr( $type, 0, 3 ) );
		$year     = wp_date( 'Y' );
		$series   = $type . '-' . $year;
		$table    = Db::t( 'number_series' );
		// Rij eerst laten bestaan (buiten de transactie, zodat een gelijktijdige insert geen fout in de transactie geeft).
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . $table . ' (series, value) VALUES (%s, 0)', $series ) );
		$value = Db::tx(
			function () use ( $wpdb, $table, $series ) {
				// UPDATE neemt een rij-lock: gelijktijdige verzoeken wachten op elkaar en krijgen elk een eigen nummer.
				if ( ! $wpdb->query( $wpdb->prepare( 'UPDATE ' . $table . ' SET value = value + 1 WHERE series = %s', $series ) ) ) {
					return new \WP_Error( 'zeplanix_flow_number', 'number series unavailable' );
				}
				return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT value FROM ' . $table . ' WHERE series = %s', $series ) );
			}
		);
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		return sprintf( '%s-%s-%04d', $prefix, $year, $value );
	}

	/**
	 * Wijzigingslog: wie heeft wat aangepast.
	 *
	 * @param int|null $dossier_id Dossier.
	 * @param string   $event      Gebeurtenis, bv. dossier.created.
	 * @param array    $data       Details (geen wachtwoorden of betaalgegevens).
	 * @param string   $subject_type Onderwerp.
	 * @param int|null $subject_id   Onderwerp-id.
	 */
	public static function audit( $dossier_id, $event, array $data = array(), $subject_type = '', $subject_id = null ) {
		global $wpdb;
		$uid = get_current_user_id();
		$wpdb->insert(
			Db::t( 'audit' ),
			array(
				'dossier_id'   => $dossier_id ? (int) $dossier_id : null,
				'actor_type'   => $uid ? 'user' : ( isset( $data['_actor'] ) ? sanitize_key( $data['_actor'] ) : 'system' ),
				'actor_id'     => $uid ? $uid : null,
				'event'        => substr( sanitize_key( str_replace( '.', '_', $event ) ), 0, 60 ),
				'subject_type' => sanitize_key( $subject_type ),
				'subject_id'   => $subject_id ? (int) $subject_id : null,
				'data'         => $data ? wp_json_encode( $data ) : null,
				'created_gmt'  => Db::now(),
			)
		);
	}

	/** Gehashte IP (nooit het IP zelf bewaren). */
	public static function ip_hash() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) );
	}

	/** Willekeurig token (hex). */
	public static function token( $bytes = 24 ) {
		return bin2hex( random_bytes( $bytes ) );
	}
}
