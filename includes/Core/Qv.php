<?php
/**
 * Geregistreerde query-vars voor de klantlinks op gewone voorkantpagina's (0.15.1, WordPress.org: geen $_GET op de voorkant).
 * WordPress leest ze zelf uit het adres (parse_request); Flow vraagt ze op met get_query_var() en schoont ze op.
 * Besluit eigenaar 11/12 (VRAGEN 47 = "geen klantsites"): nieuwe namen met voorvoegsel, oude links (zf_q, zf_t …) vervallen.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Query-vars van de klantpagina's.
 */
final class Qv {

	/** Offerte (geheime link) op de pagina met [zeplanix_flow_quote]. */
	const QUOTE = 'zflow_q';
	/** Afspraak beheren (geheime link) op de pagina met [zeplanix_flow_manage]. */
	const BOOKING = 'zflow_t';
	/** Terug van de betaalpagina (vlag). */
	const PAID = 'zflow_paid';
	/** Planlink van een onderhoudsreeks. */
	const SERIES = 'zflow_m';
	/** Planlink van een aanvaarde offerte. */
	const PLAN = 'zflow_plan';
	/** Wachtlijstlink. */
	const WAIT = 'zflow_w';
	/** Wachtlijst: alle berichten stoppen (vlag). */
	const STOP = 'zflow_stop';
	/** Wachtlijst: afmelden (vlag). */
	const LEAVE = 'zflow_leave';
	/** Aanvraagformulier: resultaat (ok of een foutcode). */
	const SENT = 'zflow_ok';
	/** Aanvraagformulier: referentienummer. */
	const NUMBER = 'zflow_n';

	/** Haken. */
	public static function init() {
		add_filter( 'query_vars', array( __CLASS__, 'vars' ) );
		add_filter( 'request', array( __CLASS__, 'front_page' ) );
	}

	/** Alle namen. */
	public static function all() {
		return array( self::QUOTE, self::BOOKING, self::PAID, self::SERIES, self::PLAN, self::WAIT, self::STOP, self::LEAVE, self::SENT, self::NUMBER );
	}

	/**
	 * Registreren.
	 *
	 * @param array $vars Publieke query-vars.
	 * @return array
	 */
	public static function vars( $vars ) {
		return array_merge( (array) $vars, self::all() );
	}

	/**
	 * Een adres met alleen query-vars van Flow op de voorpagina (bv. /?zflow_m=… met de boeking op de statische voorpagina)
	 * blijft de statische voorpagina. Zonder dit toont WordPress dan de berichtenlijst (WP_Query: query niet leeg).
	 *
	 * @param array $qv Query-vars van de aanvraag.
	 * @return array
	 */
	public static function front_page( $qv ) {
		if ( ! is_array( $qv ) || ! $qv || array_diff( array_keys( $qv ), self::all() ) ) {
			return $qv;
		}
		$front = (int) get_option( 'page_on_front' );
		if ( 'page' === get_option( 'show_on_front' ) && $front ) {
			$qv['page_id'] = $front;
		}
		return $qv;
	}

	/**
	 * Waarde (opgeschoond). Leeg als de var ontbreekt.
	 *
	 * @param string $name Een van de constanten.
	 * @return string
	 */
	public static function get( $name ) {
		$v = get_query_var( $name, '' );
		return is_scalar( $v ) ? sanitize_text_field( (string) $v ) : '';
	}

	/**
	 * Staat de var in het adres (ook een vlag zonder waarde, bv. ?zflow_stop=1)?
	 *
	 * @param string $name Een van de constanten.
	 * @return bool
	 */
	public static function has( $name ) {
		return '' !== self::get( $name );
	}

	/**
	 * Waarde uit het WP-object (in send_headers bestaat de hoofdquery nog niet).
	 *
	 * @param \WP    $wp   Aanvraag.
	 * @param string $name Naam.
	 * @return string
	 */
	public static function from_wp( $wp, $name ) {
		$v = ( $wp instanceof \WP && isset( $wp->query_vars[ $name ] ) ) ? $wp->query_vars[ $name ] : '';
		return is_scalar( $v ) ? sanitize_text_field( (string) $v ) : '';
	}
}
