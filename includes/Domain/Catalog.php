<?php
/**
 * Diensten (catalogus): naam, beschrijving, foto, duur, prijs, betaalwijze.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Db;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Catalogus.
 */
final class Catalog {

	/** Toegelaten betaalwijzen. */
	const PAY_MODES = array( 'none', 'deposit', 'full' );

	/** Toegelaten plaats van de dienst. */
	const LOCATION_MODES = array( 'shop', 'onsite', 'both' );

	/** Hoogste aantal middelen (ruimte, toestel) per dienst (C6). */
	const MAX_RESOURCES = 5;

	/**
	 * Diensten ophalen.
	 *
	 * @param bool $bookable Alleen online boekbare, actieve diensten.
	 * @return array
	 */
	public static function all( $bookable = false ) {
		global $wpdb;
		$where = $bookable ? "WHERE type = 'service' AND bookable = 1 AND status = 'active'" : "WHERE status <> 'archived'";
		return $wpdb->get_results( 'SELECT * FROM ' . Db::t( 'catalog' ) . " {$where} ORDER BY sort, name", ARRAY_A ) ?: array();
	}

	/**
	 * Eén dienst.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'catalog' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
	}

	/**
	 * Bedrag in centen uit invoer zoals "35", "35,50" of "1.234,50".
	 *
	 * @param mixed $in Invoer.
	 * @return int
	 */
	public static function cents( $in ) {
		$s = preg_replace( '/[^0-9,.]/', '', (string) $in );
		if ( '' === $s ) {
			return 0;
		}
		if ( false !== strpos( $s, ',' ) ) {
			$s = str_replace( array( '.', ',' ), array( '', '.' ), $s );
		}
		return max( 0, (int) round( (float) $s * 100 ) );
	}

	/**
	 * Bewaren (nieuw of bestaand).
	 *
	 * @param array $in Invoer (al ontdaan van slashes).
	 * @return int|\WP_Error Id.
	 */
	public static function save( array $in ) {
		global $wpdb;
		$name = sanitize_text_field( $in['name'] ?? '' );
		if ( '' === $name ) {
			return new \WP_Error( 'name', __( 'Enter a name for the service.', 'zeplanix-flow' ) );
		}
		$duration = max( 5, min( 1440, (int) ( $in['duration'] ?? 30 ) ) );
		$pay      = (string) ( $in['pay_mode'] ?? 'none' );
		$pay      = in_array( $pay, self::PAY_MODES, true ) ? $pay : 'none';
		$where    = (string) ( $in['location_mode'] ?? 'shop' );
		$where    = in_array( $where, self::LOCATION_MODES, true ) ? $where : 'shop';
		$dtype    = 'percent' === ( $in['deposit_type'] ?? '' ) ? 'percent' : 'fixed';
		$dvalue   = 'percent' === $dtype ? max( 1, min( 100, (int) ( $in['deposit_value'] ?? 0 ) ) ) : self::cents( $in['deposit_value'] ?? 0 );
		$price    = self::cents( $in['price'] ?? 0 );
		// Plaatsen per tijdslot (1 = gewone afspraak) en max. personen per boeking.
		$seats     = max( 1, min( 500, (int) ( $in['seats'] ?? 1 ) ) );
		$max_party = $seats > 1 ? max( 1, min( $seats, (int) ( $in['max_party'] ?? 1 ) ) ) : 1;
		$step      = (int) ( $in['step'] ?? 0 );
		$step      = $step > 0 ? max( 5, min( 240, $step ) ) : 0;
		// Reistijd per dienst: leeg = algemene instelling.
		$travel    = isset( $in['travel_minutes'] ) && '' !== trim( (string) $in['travel_minutes'] ) ? max( 0, min( 240, (int) $in['travel_minutes'] ) ) : null;
		if ( 'none' !== $pay && $price <= 0 ) {
			return new \WP_Error( 'price', __( 'A service that is paid online needs a price.', 'zeplanix-flow' ) );
		}
		if ( 'deposit' === $pay && 'fixed' === $dtype && ( $dvalue <= 0 || $dvalue > $price ) ) {
			return new \WP_Error( 'deposit', __( 'The deposit must be more than 0 and not more than the price.', 'zeplanix-flow' ) );
		}
		$row = array(
			'type'          => 'service',
			'name'          => $name,
			'description'   => sanitize_textarea_field( $in['description'] ?? '' ),
			'category'      => sanitize_text_field( $in['category'] ?? '' ),
			'price_cents'   => $price,
			'duration'      => $duration,
			'buffer_before' => max( 0, min( 240, (int) ( $in['buffer_before'] ?? 0 ) ) ),
			'buffer_after'  => max( 0, min( 240, (int) ( $in['buffer_after'] ?? 0 ) ) ),
			'bookable'      => empty( $in['bookable'] ) ? 0 : 1,
			'pay_mode'      => $pay,
			'deposit_type'  => $dtype,
			'deposit_value' => $dvalue,
			'prep_text'     => sanitize_textarea_field( $in['prep_text'] ?? '' ),
			'image_id'      => empty( $in['image_id'] ) ? null : absint( $in['image_id'] ),
			'location_mode' => $where,
			'seats'         => $seats,
			'max_party'     => $max_party,
			'step'          => $step,
			'travel_minutes' => $travel,
			'sort'          => (int) ( $in['sort'] ?? 0 ),
			'status'        => 'active',
			'updated_gmt'   => Db::now(),
		);
		// Onderhoud om de x maanden (M8). Alleen als het veld meekwam: een oudere oproep zonder veld wist niets.
		if ( array_key_exists( 'maintenance_months', $in ) ) {
			$row['maintenance_months'] = max( 0, min( 120, (int) $in['maintenance_months'] ) );
		}
		$id     = (int) ( $in['id'] ?? 0 );
		$exists = $id && self::get( $id );
		// Middelen (C6): resource_ids[] (formulier) of de oude resource_id (één). Ontbreken beide, dan blijft een bestaande
		// dienst ongewijzigd (een oudere oproep zonder veld wist niets) en heeft een nieuwe dienst geen middel.
		$res = null;
		if ( array_key_exists( 'resource_ids', $in ) || array_key_exists( 'resource_id', $in ) ) {
			$res = self::check_resources( array_key_exists( 'resource_ids', $in ) ? (array) $in['resource_ids'] : array( $in['resource_id'] ), $exists ? $id : 0 );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		} elseif ( ! $exists ) {
			$res = array();
		}
		if ( null !== $res ) {
			$row['resource_id'] = $res ? min( $res ) : null; // Oude kolom: kleinste id (oudere code, exports).
		}
		$out = Db::tx(
			function () use ( $wpdb, $row, $id, $exists, $res ) {
				if ( $exists ) {
					if ( false === $wpdb->update( Db::t( 'catalog' ), $row, array( 'id' => $id ) ) ) {
						throw new \RuntimeException( 'catalog' );
					}
				} else {
					$row['created_gmt'] = $row['updated_gmt'];
					if ( ! $wpdb->insert( Db::t( 'catalog' ), $row ) ) {
						throw new \RuntimeException( 'catalog' );
					}
					$id = (int) $wpdb->insert_id;
				}
				if ( null !== $res && ! self::set_resources( $id, $res ) ) {
					throw new \RuntimeException( 'resources' );
				}
				return $id;
			}
		);
		return is_wp_error( $out ) ? new \WP_Error( 'db', __( 'The service could not be saved.', 'zeplanix-flow' ) ) : (int) $out;
	}

	/**
	 * Middelen van een dienst (C6).
	 *
	 * @param int $item_id Dienst.
	 * @return int[]|null Gesorteerde ids; null bij een databasefout (de oproeper faalt dicht).
	 */
	public static function resources( $item_id ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT resource_id FROM ' . Db::t( 'service_resources' ) . ' WHERE item_id = %d ORDER BY resource_id', (int) $item_id ) );
		if ( null === $ids || $wpdb->last_error ) {
			return null;
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Gevraagde middelen nakijken: positief, uniek, hoogstens MAX_RESOURCES, en elk actief of al aan deze dienst gekoppeld
	 * (een middel dat buiten gebruik ging, blijft gevraagd zolang de eigenaar het niet uitvinkt; nooit stil weg).
	 *
	 * @param array $want    Ingestuurde ids (0, leeg en negatief tellen niet).
	 * @param int   $item_id Bestaande dienst of 0.
	 * @return int[]|\WP_Error
	 */
	public static function check_resources( array $want, $item_id ) {
		global $wpdb;
		// intval + > 0, niet absint: absint( -3 ) = 3 zou een ander, bestaand middel koppelen.
		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $want ),
					static function ( $i ) {
						return $i > 0;
					}
				)
			)
		);
		sort( $ids );
		if ( ! $ids ) {
			return array();
		}
		if ( count( $ids ) > self::MAX_RESOURCES ) {
			/* translators: %d: maximum number */
			return new \WP_Error( 'resources', sprintf( _n( 'Choose at most %d room or piece of equipment.', 'Choose at most %d rooms or pieces of equipment.', self::MAX_RESOURCES, 'zeplanix-flow' ), self::MAX_RESOURCES ) );
		}
		$ph      = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$active  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'resources' ) . " WHERE status = 'active' AND id IN ({$ph})", $ids ) ) );
		$current = $item_id ? (array) self::resources( $item_id ) : array();
		foreach ( $ids as $rid ) {
			if ( ! in_array( $rid, $active, true ) && ! in_array( $rid, $current, true ) ) {
				return new \WP_Error( 'resources', __( 'This room or equipment cannot be chosen.', 'zeplanix-flow' ) );
			}
		}
		return $ids;
	}

	/**
	 * Middelen van een dienst vastleggen (C6): koppeltabel vervangen. Binnen een transactie aanroepen. Raakt geen
	 * afspraken: bestaande afspraken houden de middelen waarmee ze geboekt werden.
	 *
	 * @param int   $item_id Dienst.
	 * @param int[] $ids     Nagekeken ids (check_resources).
	 * @return bool
	 */
	public static function set_resources( $item_id, array $ids ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Db::t( 'service_resources' ) . ' WHERE item_id = %d', (int) $item_id ) );
		if ( $wpdb->last_error ) {
			return false;
		}
		foreach ( $ids as $rid ) {
			if ( ! $wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Db::t( 'service_resources' ) . ' (item_id, resource_id) VALUES (%d, %d)', (int) $item_id, (int) $rid ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Archiveren (nooit hard verwijderen: oude afspraken verwijzen ernaar).
	 *
	 * @param int $id Id.
	 */
	public static function archive( $id ) {
		global $wpdb;
		$wpdb->update( Db::t( 'catalog' ), array( 'status' => 'archived', 'bookable' => 0, 'updated_gmt' => Db::now() ), array( 'id' => (int) $id ) );
	}

	/**
	 * Wat nu te betalen is.
	 *
	 * @param array $item  Dienst.
	 * @param int   $total Totaal in centen.
	 * @return int
	 */
	public static function due_now( array $item, $total ) {
		switch ( $item['pay_mode'] ) {
			case 'full':
				return (int) $total;
			case 'deposit':
				$v = 'percent' === $item['deposit_type'] ? (int) round( $total * (int) $item['deposit_value'] / 100 ) : (int) $item['deposit_value'];
				return max( 0, min( (int) $total, $v ) );
		}
		return 0;
	}

	/**
	 * Bedrag tonen.
	 *
	 * @param int $cents Centen.
	 * @return string
	 */
	public static function money( $cents ) {
		$cents = (int) $cents;
		$dec   = 0 === $cents % 100 ? 0 : 2;
		return '€ ' . number_format_i18n( $cents / 100, $dec );
	}
}
