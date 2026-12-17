<?php
/**
 * Pushmeldingen: gegevens die ook zonder Pro bereikbaar moeten blijven (privacy na een downgrade). 0.15.1-b2.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Db;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- eigen tabellen (Db::t() = prefix + vaste naam), waarden via $wpdb->prepare() of $wpdb->delete().

/**
 * Toestellen en wachtrij.
 */
final class PushData {

	/**
	 * Toestellen van een gebruiker.
	 *
	 * @param int $user_id Gebruiker.
	 * @return array
	 */
	public static function devices( $user_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, label, endpoint_hash, created_gmt, last_ok_gmt, fails FROM ' . Db::t( 'push_subs' ) . ' WHERE user_id = %d ORDER BY updated_gmt DESC, id DESC', (int) $user_id ), ARRAY_A );
	}

	/**
	 * Gebruiker gewist: zijn toestellen en wachtende meldingen weg.
	 *
	 * @param int $user_id Gebruiker.
	 */
	public static function forget_user( $user_id ) {
		global $wpdb;
		$wpdb->delete( Db::t( 'push_subs' ), array( 'user_id' => (int) $user_id ) );
		$wpdb->delete( Db::t( 'push_queue' ), array( 'user_id' => (int) $user_id ) );
	}
}
