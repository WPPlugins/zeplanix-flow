<?php
/**
 * Stijlen en scripts op eigen pagina's zonder thema en zonder wp_head (offerte, betaalverzoek, werkbon, klantomgeving,
 * werkplek). Altijd via de WordPress-API (registreren + afdrukken), nooit met losse tags. Zonder argument zou
 * wp_print_styles/wp_print_scripts de haken van andere plugins starten; met een lijst handles drukt WordPress alleen deze
 * bestanden (en hun afhankelijkheden) af.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Front;

defined( 'ABSPATH' ) || exit;

/**
 * Hulpfuncties voor eigen pagina's.
 */
final class Standalone {

	/** Voorvoegsel van de handles (gelijk aan de handles op gewone pagina's en in het beheer). */
	const PREFIX = 'zeplanix-flow-';

	/**
	 * Stylesheets uit assets/ afdrukken (in de head).
	 *
	 * @param string[] $names Bestandsnamen zonder .css, in volgorde.
	 */
	public static function styles( array $names ) {
		$handles = array();
		foreach ( $names as $n ) {
			$n = sanitize_key( $n );
			wp_register_style( self::PREFIX . $n, ZEPLANIX_FLOW_URL . 'assets/' . $n . '.css', array(), ZEPLANIX_FLOW_VERSION );
			$handles[] = self::PREFIX . $n;
		}
		wp_print_styles( $handles );
	}

	/**
	 * Scripts uit assets/ afdrukken (onderaan de body), eventueel met gegevens via wp_localize_script.
	 *
	 * @param string[] $names Bestandsnamen zonder .js, in volgorde.
	 * @param array    $data  Per bestandsnaam: array( 'jsObject', array( ... ) ).
	 */
	public static function scripts( array $names, array $data = array() ) {
		$handles = array();
		foreach ( $names as $n ) {
			$n = sanitize_key( $n );
			wp_register_script( self::PREFIX . $n, ZEPLANIX_FLOW_URL . 'assets/' . $n . '.js', array(), ZEPLANIX_FLOW_VERSION, true );
			if ( isset( $data[ $n ][0], $data[ $n ][1] ) && is_array( $data[ $n ][1] ) ) {
				wp_localize_script( self::PREFIX . $n, (string) $data[ $n ][0], $data[ $n ][1] );
			}
			$handles[] = self::PREFIX . $n;
		}
		wp_print_scripts( $handles );
	}
}
