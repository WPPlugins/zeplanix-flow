<?php
/**
 * Online betalen: gratis gevel (0.15.1-b2). Mollie zelf zit in Pro (`includes/Pro/Domain/Mollie.php`), dat Freemius uit de
 * gratis versie haalt. Zonder Pro is online betalen niet beschikbaar en doet elke oproep niets; bestaande betalingen blijven
 * leesbaar (dossier, klantpagina, privacy).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Db;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- eigen tabel (Db::t() = prefix + vaste naam), waarde via $wpdb->prepare().

/**
 * Gevel voor Mollie.
 */
final class Payments {

	const API = 'https://api.mollie.com/v2/';

	/** Is de Mollie-code aanwezig (Pro-zip)? */
	private static function pro() {
		return class_exists( Mollie::class );
	}

	/** API-sleutel (ontsleuteld); leeg zonder Pro. */
	public static function key() {
		return self::pro() ? Mollie::key() : '';
	}

	/** Is online betalen bruikbaar? (Pro + geldige sleutel) */
	public static function available() {
		return self::pro() && Mollie::available();
	}

	/** Testmodus? */
	public static function test_mode() {
		return self::pro() && Mollie::test_mode();
	}

	/** Webhook-adres (leeg zonder Pro). */
	public static function webhook_url() {
		return self::pro() ? Mollie::webhook_url() : '';
	}

	/**
	 * Betaling starten voor een afspraak.
	 *
	 * @param int    $appointment_id Afspraak.
	 * @param string $token          Klanttoken.
	 * @return array|\WP_Error
	 */
	public static function start( $appointment_id, $token ) {
		return self::pro() ? Mollie::start( $appointment_id, $token ) : new \WP_Error( 'mollie', __( 'The payment could not be started. Please try again.', 'zeplanix-flow' ) );
	}

	/**
	 * Betaling starten voor een betaalverzoek.
	 *
	 * @param array  $r     Verzoek.
	 * @param string $token Token.
	 * @param int    $cents Bedrag.
	 * @param string $idem  Idempotentiesleutel.
	 * @return array|\WP_Error
	 */
	public static function start_request( array $r, $token, $cents, $idem ) {
		return self::pro() ? Mollie::start_request( $r, $token, $cents, $idem ) : new \WP_Error( 'mollie', __( 'The payment could not be started. Please try again.', 'zeplanix-flow' ) );
	}

	/** Webhook van Mollie (zonder Pro: niets doen, 200). */
	public static function webhook() {
		if ( self::pro() ) {
			Mollie::webhook();
		}
	}

	/**
	 * Openstaande betalingen van een afspraak bij Mollie nakijken.
	 *
	 * @param int $appointment_id Afspraak.
	 */
	public static function sync_appointment( $appointment_id ) {
		return self::pro() ? Mollie::sync_appointment( $appointment_id ) : '';
	}

	/**
	 * Eén betaling bij Mollie nakijken.
	 *
	 * @param string $ref Mollie-id.
	 * @return mixed Zoals Mollie::sync() ('' = niets gebeurd).
	 */
	public static function sync( $ref ) {
		return self::pro() ? Mollie::sync( $ref ) : '';
	}

	/** Gemiste webhooks en betaalde maar vervallen reserveringen (cron). */
	public static function reconcile() {
		return self::pro() ? Mollie::reconcile() : '';
	}

	/**
	 * Terugbetalen bij annuleren. Zonder Pro gebeurt dat in het Mollie-dashboard (de taak meldt het).
	 *
	 * @param int $appointment_id Afspraak.
	 * @return mixed
	 */
	public static function refund_appointment( $appointment_id ) {
		return self::pro() ? Mollie::refund_appointment( $appointment_id ) : 0;
	}

	/**
	 * Betalingen van een afspraak (ook zonder Pro: alleen lezen).
	 *
	 * @param int $appointment_id Afspraak.
	 * @return array
	 */
	public static function for_appointment( $appointment_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'payments' ) . " WHERE subject_type = 'appointment' AND subject_id = %d ORDER BY id", (int) $appointment_id ), ARRAY_A ) ?: array();
	}
}
