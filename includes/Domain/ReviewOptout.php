<?php
/**
 * Afmelden voor reviewverzoeken (0.15.4, F1).
 *
 * Een reviewverzoek aan een bestaande klant is direct marketing: elke mail heeft een link om af te melden. De link draagt
 * een sleutel = klantnummer + HMAC met het geheim van de site (niets bewaard, niet te raden, niet te vervalsen). De link
 * opent een pagina met één knop (POST + nonce): een mailscanner die links vooraf opent, meldt niemand af.
 * Afmelden geldt voor het e-mailadres, zoals bij de wachtlijst (contacts.review_optout_gmt op elk contact met dat adres).
 * De automatisering "Om een review vragen" slaat zulke klanten over, met de reden in de historiek van de run.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eigen tabel (Db::t() = prefix + vaste naam); elke waarde gaat via $wpdb->prepare().

/**
 * Afmelden voor reviewverzoeken.
 */
final class ReviewOptout {

	/**
	 * Sleutel van de afmeldlink.
	 *
	 * @param int $contact_id Klant.
	 * @return string
	 */
	public static function token( $contact_id ) {
		$id = (int) $contact_id;
		return $id . 'r' . substr( hash_hmac( 'sha256', 'zflow-review-stop|' . $id, wp_salt( 'auth' ) ), 0, 40 );
	}

	/**
	 * Klant bij een sleutel (0 = ongeldig).
	 *
	 * @param string $token Sleutel.
	 * @return int
	 */
	public static function contact_for( $token ) {
		if ( ! is_string( $token ) || ! preg_match( '/^([1-9][0-9]{0,19})r[a-f0-9]{40}$/D', $token, $m ) ) {
			return 0;
		}
		$id = (int) $m[1];
		return hash_equals( self::token( $id ), $token ) && Crm::get( $id ) ? $id : 0;
	}

	/** Adres van de afmeldpagina. */
	public static function url( $contact_id ) {
		return \Zeplanix\Flow\Front\Router::url( 'review-stop', self::token( $contact_id ) );
	}

	/**
	 * Heeft deze klant (of een klant met hetzelfde e-mailadres) zich afgemeld?
	 *
	 * @param int $contact_id Klant.
	 * @return string '' of het tijdstip van afmelden (GMT).
	 */
	public static function since( $contact_id ) {
		global $wpdb;
		$c = Crm::get( (int) $contact_id );
		if ( ! $c ) {
			return '';
		}
		if ( ! empty( $c['review_optout_gmt'] ) ) {
			return (string) $c['review_optout_gmt'];
		}
		$norm = Util::norm_email( (string) $c['email'] );
		if ( ! $norm ) {
			return '';
		}
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(review_optout_gmt) FROM ' . Db::t( 'contacts' ) . ' WHERE email_norm = %s AND review_optout_gmt IS NOT NULL', $norm ) );
	}

	/**
	 * Aan- of afzetten voor een klant en elk contact met hetzelfde e-mailadres.
	 *
	 * @param int  $contact_id Klant.
	 * @param bool $stop       true = geen reviewverzoeken meer.
	 * @return bool Gewijzigd.
	 */
	private static function apply( $contact_id, $stop ) {
		global $wpdb;
		$c = Crm::get( (int) $contact_id );
		if ( ! $c ) {
			return false;
		}
		$norm = Util::norm_email( (string) $c['email'] );
		if ( $stop ) {
			$n = $norm
				? $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'contacts' ) . ' SET review_optout_gmt = %s WHERE email_norm = %s AND review_optout_gmt IS NULL', Db::now(), $norm ) )
				: $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'contacts' ) . ' SET review_optout_gmt = %s WHERE id = %d AND review_optout_gmt IS NULL', Db::now(), (int) $contact_id ) );
		} else {
			$n = $norm
				? $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'contacts' ) . ' SET review_optout_gmt = NULL WHERE email_norm = %s AND review_optout_gmt IS NOT NULL', $norm ) )
				: $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'contacts' ) . ' SET review_optout_gmt = NULL WHERE id = %d AND review_optout_gmt IS NOT NULL', (int) $contact_id ) );
		}
		return (int) $n > 0;
	}

	/**
	 * Afmelden via de link (de sleutel is het bewijs). Opnieuw afmelden is geen fout.
	 *
	 * @param string $token Sleutel.
	 * @return true|\WP_Error
	 */
	public static function stop( $token ) {
		$cid = self::contact_for( $token );
		if ( ! $cid ) {
			return new \WP_Error( 'token', __( 'This link is no longer valid.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		if ( self::apply( $cid, true ) ) {
			Util::audit( null, 'contact.review_optout', array( '_actor' => 'client', 'contact' => $cid ) );
		}
		return true;
	}

	/**
	 * Vakje "geen reviewverzoeken" op de klantkaart (planner of eigenaar die de klant mag zien).
	 *
	 * @param int  $contact_id Klant.
	 * @param bool $stop       Aangevinkt.
	 * @return true|\WP_Error
	 */
	public static function set( $contact_id, $stop ) {
		if ( ! Crm::can_label() ) {
			return new \WP_Error( 'denied', __( 'You are not allowed to view this page.', 'zeplanix-flow' ), array( 'status' => 403 ) );
		}
		if ( ! Crm::can_see( $contact_id ) ) {
			return new \WP_Error( 'contact', __( 'Customer not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		if ( self::apply( (int) $contact_id, (bool) $stop ) ) {
			Util::audit( null, $stop ? 'contact.review_optout' : 'contact.review_optin', array( 'contact' => (int) $contact_id ) );
		}
		return true;
	}
}
