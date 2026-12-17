<?php
/**
 * Medewerkers, werktijden, diensten per medewerker, afwezigheden en vestigingen.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Db;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Team.
 */
final class Staff {

	/**
	 * Actieve medewerkers.
	 *
	 * @return array
	 */
	public static function all() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . Db::t( 'staff' ) . " WHERE status = 'active' ORDER BY sort, name", ARRAY_A ) ?: array();
		return array_map( array( __CLASS__, 'hydrate' ), $rows );
	}

	/**
	 * Eén medewerker.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'staff' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/** Weekrooster en diensten erbij. */
	private static function hydrate( array $row ) {
		global $wpdb;
		$row['weekly']   = self::clean_weekly( json_decode( (string) $row['weekly'], true ) );
		$row['services'] = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT item_id FROM ' . Db::t( 'staff_services' ) . ' WHERE staff_id = %d', (int) $row['id'] ) ) );
		return $row;
	}

	/**
	 * Weekrooster valideren: [ isoDag(1-7) => [ ['09:00','12:00'], … ] ], oplopend en zonder overlap.
	 *
	 * @param mixed $in Invoer.
	 * @return array
	 */
	public static function clean_weekly( $in ) {
		$out = array();
		if ( ! is_array( $in ) ) {
			return $out;
		}
		for ( $d = 1; $d <= 7; $d++ ) {
			$ranges = array();
			foreach ( (array) ( $in[ $d ] ?? $in[ (string) $d ] ?? array() ) as $r ) {
				if ( ! is_array( $r ) || count( $r ) < 2 ) {
					continue;
				}
				$a = self::hm( $r[0] );
				$b = self::hm( $r[1] );
				if ( $a && $b && $a < $b ) {
					$ranges[] = array( $a, $b );
				}
			}
			usort( $ranges, static function ( $x, $y ) { return strcmp( $x[0], $y[0] ); } );
			$merged = array();
			foreach ( $ranges as $r ) {
				$last = count( $merged ) - 1;
				if ( $last >= 0 && $r[0] <= $merged[ $last ][1] ) {
					$merged[ $last ][1] = max( $merged[ $last ][1], $r[1] );
				} else {
					$merged[] = $r;
				}
			}
			if ( $merged ) {
				$out[ $d ] = $merged;
			}
		}
		return $out;
	}

	/** "9:5" → null, "09:30" → "09:30". */
	private static function hm( $v ) {
		return preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', trim( (string) $v ) ) ? trim( (string) $v ) : ( '24:00' === trim( (string) $v ) ? '24:00' : null );
	}

	/**
	 * Bewaren.
	 *
	 * @param array $in Invoer: id, name, email, phone, role_label, color, weekly (array), services (int[]), location_id.
	 * @return int|\WP_Error
	 */
	public static function save( array $in ) {
		global $wpdb;
		$name = sanitize_text_field( $in['name'] ?? '' );
		if ( '' === $name ) {
			return new \WP_Error( 'name', __( 'Enter a name.', 'zeplanix-flow' ) );
		}
		$row = array(
			'name'        => $name,
			'email'       => sanitize_email( $in['email'] ?? '' ),
			'phone'       => sanitize_text_field( $in['phone'] ?? '' ),
			'role_label'  => sanitize_text_field( $in['role_label'] ?? '' ),
			'color'       => sanitize_hex_color( $in['color'] ?? '' ) ?: '',
			'weekly'      => wp_json_encode( self::clean_weekly( $in['weekly'] ?? array() ) ),
			'location_id' => empty( $in['location_id'] ) ? null : (int) $in['location_id'],
			'sort'        => (int) ( $in['sort'] ?? 0 ),
			'status'      => 'active',
			'updated_gmt' => Db::now(),
		);
		$id = (int) ( $in['id'] ?? 0 );
		return Db::tx(
			function () use ( $wpdb, $row, $id, $in ) {
				if ( $id && self::get( $id ) ) {
					$wpdb->update( Db::t( 'staff' ), $row, array( 'id' => $id ) );
				} else {
					$row['created_gmt'] = $row['updated_gmt'];
					if ( ! $wpdb->insert( Db::t( 'staff' ), $row ) ) {
						throw new \RuntimeException( 'staff' );
					}
					$id = (int) $wpdb->insert_id;
				}
				$wpdb->delete( Db::t( 'staff_services' ), array( 'staff_id' => $id ) );
				foreach ( array_unique( array_map( 'intval', (array) ( $in['services'] ?? array() ) ) ) as $item ) {
					if ( $item > 0 ) {
						$wpdb->insert( Db::t( 'staff_services' ), array( 'staff_id' => $id, 'item_id' => $item ) );
					}
				}
				return $id;
			}
		);
	}

	/** Medewerker uit dienst (afspraken blijven verwijzen). */
	public static function archive( $id ) {
		global $wpdb;
		$wpdb->update( Db::t( 'staff' ), array( 'status' => 'archived', 'updated_gmt' => Db::now() ), array( 'id' => (int) $id ) );
	}

	/**
	 * Medewerkers die een dienst uitvoeren.
	 *
	 * @param int $item_id Dienst.
	 * @return array
	 */
	public static function for_item( $item_id ) {
		return array_values( array_filter( self::all(), static function ( $s ) use ( $item_id ) { return in_array( (int) $item_id, $s['services'], true ); } ) );
	}

	/**
	 * Uitzonderingen per dag voor een medewerker (null = gesloten).
	 *
	 * @param int    $staff_id Medewerker.
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d.
	 * @return array [ 'Y-m-d' => [ [a,b], … ] ]
	 */
	public static function exceptions( $staff_id, $from, $to ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT day, ranges FROM ' . Db::t( 'exceptions' ) . ' WHERE (staff_id = %d OR (staff_id IS NULL AND resource_id IS NULL)) AND day BETWEEN %s AND %s ORDER BY staff_id IS NULL DESC', (int) $staff_id, $from, $to ), ARRAY_A ) ?: array();
		$out  = array();
		foreach ( $rows as $r ) {
			$ranges            = json_decode( (string) $r['ranges'], true );
			$out[ $r['day'] ] = is_array( $ranges ) ? $ranges : array();
		}
		return $out;
	}

	/**
	 * Afwezig melden (ziekte, verlof): hele dagen gesloten.
	 *
	 * @param int    $staff_id Medewerker.
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d.
	 * @param string $note     Reden (intern).
	 * @return int Aantal dagen.
	 */
	public static function mark_absent( $staff_id, $from, $to, $note = '' ) {
		global $wpdb;
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $from );
		$e = \DateTimeImmutable::createFromFormat( '!Y-m-d', $to );
		if ( ! $d || ! $e || $e < $d || $d->diff( $e )->days > 62 ) {
			return 0;
		}
		$n = 0;
		for ( ; $d <= $e; $d = $d->modify( '+1 day' ) ) {
			$day = $d->format( 'Y-m-d' );
			$wpdb->delete( Db::t( 'exceptions' ), array( 'staff_id' => (int) $staff_id, 'day' => $day ) );
			$wpdb->insert( Db::t( 'exceptions' ), array( 'staff_id' => (int) $staff_id, 'day' => $day, 'ranges' => '[]', 'note' => sanitize_text_field( $note ) ) );
			$n++;
		}
		return $n;
	}

	/**
	 * Vestigingen.
	 *
	 * @return array
	 */
	public static function locations() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . Db::t( 'locations' ) . " WHERE status = 'active' ORDER BY sort, name", ARRAY_A ) ?: array();
	}

	/**
	 * Vestiging bewaren.
	 *
	 * @param array $in Invoer.
	 * @return int|\WP_Error
	 */
	public static function save_location( array $in ) {
		global $wpdb;
		$row = array(
			'name'     => sanitize_text_field( $in['name'] ?? '' ),
			'street'   => sanitize_text_field( $in['street'] ?? '' ),
			'postcode' => sanitize_text_field( $in['postcode'] ?? '' ),
			'city'     => sanitize_text_field( $in['city'] ?? '' ),
			'phone'    => sanitize_text_field( $in['phone'] ?? '' ),
		);
		if ( '' === $row['name'] ) {
			return new \WP_Error( 'name', __( 'Enter a name for the location.', 'zeplanix-flow' ) );
		}
		$id = (int) ( $in['id'] ?? 0 );
		if ( $id ) {
			$wpdb->update( Db::t( 'locations' ), $row, array( 'id' => $id ) );
			return $id;
		}
		return $wpdb->insert( Db::t( 'locations' ), $row ) ? (int) $wpdb->insert_id : new \WP_Error( 'db', 'db' );
	}
}
