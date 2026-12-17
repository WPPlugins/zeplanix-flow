<?php
/**
 * Databasehulp: tabelnamen, transacties met foutcontrole en tijd in UTC.
 *
 * De foutcontrole volgt Estate Pro 1.2.5: wpdb::flush() wist last_error vóór elke query, dus we tellen de globale
 * foutenlijst vóór en na. Elke geweigerde schrijfactie tussendoor → terugdraaien.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Statische hulp rond $wpdb.
 */
final class Db {

	/** @var int|null Foutteller bij de start van de lopende transactie. */
	private static $mark = null;

	/** @var int Nesting: alleen de buitenste begin/commit praat met de database. */
	private static $depth = 0;

	/** @var bool Is binnen de lopende transactie al teruggedraaid? */
	private static $failed = false;

	/**
	 * Volledige tabelnaam.
	 *
	 * @param string $name Korte naam, bv. "dossiers".
	 * @return string
	 */
	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'zpfl_' . $name;
	}

	/** Huidige tijd in UTC, MySQL-formaat. */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/** Aantal tot nu toe geregistreerde databasefouten. */
	public static function mark() {
		global $EZSQL_ERROR;
		return is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0;
	}

	/** Start een transactie (genest toegestaan). */
	public static function begin() {
		global $wpdb;
		if ( 0 === self::$depth++ ) {
			self::$mark   = self::mark();
			self::$failed = false;
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	/** Is er sinds begin() geen enkele query mislukt? */
	public static function clean() {
		global $wpdb;
		return self::mark() <= (int) self::$mark && '' === (string) $wpdb->last_error;
	}

	/**
	 * Commit als alles goed ging, anders rollback.
	 *
	 * @return bool true = vastgelegd.
	 */
	public static function commit() {
		global $wpdb;
		if ( self::$depth > 1 ) {
			--self::$depth;
			return self::clean();
		}
		self::$depth = 0;
		if ( ! self::$failed && self::clean() ) {
			$wpdb->query( 'COMMIT' );
			return true;
		}
		$wpdb->query( 'ROLLBACK' );
		return false;
	}

	/** Altijd terugdraaien. */
	public static function rollback() {
		global $wpdb;
		self::$failed = true;
		if ( self::$depth > 1 ) {
			--self::$depth;
			return;
		}
		self::$depth = 0;
		$wpdb->query( 'ROLLBACK' );
	}

	/**
	 * Voert $fn uit binnen een transactie. Een uitzondering of databasefout draait alles terug.
	 *
	 * @param callable $fn Werk.
	 * @return mixed Resultaat van $fn, of \WP_Error.
	 */
	public static function tx( callable $fn ) {
		self::begin();
		try {
			$out = $fn();
		} catch ( \Throwable $e ) {
			self::rollback();
			return new \WP_Error( 'zeplanix_flow_tx', $e->getMessage() );
		}
		if ( $out instanceof \WP_Error ) {
			self::rollback();
			return $out;
		}
		if ( ! self::commit() ) {
			return new \WP_Error( 'zeplanix_flow_db', __( 'The change could not be saved. Nothing was changed.', 'zeplanix-flow' ) );
		}
		return $out;
	}
}
