<?php
/**
 * Korte, draagbare vergrendeling (werkt op MySQL en SQLite).
 *
 * Gebruikt een unieke optierij: INSERT van een bestaande sleutel faalt atomair. Een vergrendeling die ouder is dan
 * de maximale duur (proces gecrasht) wordt opgeruimd.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Vergrendeling per sleutel.
 */
final class Lock {

	/** Maximale levensduur in seconden. */
	const TTL = 30;

	/**
	 * Vergrendeling nemen; wacht kort als een ander verzoek bezig is.
	 *
	 * @param string $key  Sleutel, bv. "staff-3".
	 * @param int    $wait Maximaal wachten in seconden.
	 * @return string|false Naam om vrij te geven, of false.
	 */
	public static function acquire( $key, $wait = 5 ) {
		global $wpdb;
		$name  = 'zeplanix_flow_lock_' . substr( md5( $key ), 0, 20 );
		$until = microtime( true ) + $wait;
		do {
			$ok = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) );
			if ( 1 === (int) $ok ) {
				return $name;
			}
			$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( $since && $since < time() - self::TTL ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, (string) $since ) );
				continue;
			}
			usleep( 150000 );
		} while ( microtime( true ) < $until );
		return false;
	}

	/**
	 * Vrijgeven.
	 *
	 * @param string|false $name Resultaat van acquire().
	 */
	public static function release( $name ) {
		global $wpdb;
		if ( $name ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		}
	}
}
