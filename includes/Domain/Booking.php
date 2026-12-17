<?php
/**
 * Online boeken: vrije momenten, boeken met vergrendeling, verzetten, annuleren, aankomst, uitval.
 *
 * Elke wijziging van een tijdstip gebeurt binnen Lock + Availability::is_free, zodat er nooit dubbel geboekt wordt.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Lock;
use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Engine\Availability;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Boekingsdienst.
 */
final class Booking {

	/** Statussen die tijd bezetten. pending_payment en held alleen zolang hold_until niet voorbij is. */
	const BLOCKING = array( 'confirmed', 'needs_reschedule', 'done' );

	/** Voorlopige statussen met een vervaltijd (hold_until_gmt): betaling of wachtlijstaanbod. */
	const HOLDING = array( 'pending_payment', 'held' );

	/** SQL-voorwaarde "bezet deze tijd" voor tabelalias a (nu = %s). */
	private static function blocking_sql() {
		return "( a.status IN ('" . implode( "','", self::BLOCKING ) . "') OR ( a.status IN ('" . implode( "','", self::HOLDING ) . "') AND a.hold_until_gmt > %s ) )";
	}

	/** Leesbare statussen. */
	public static function status_label( $s ) {
		$map = array(
			'pending_payment'  => __( 'Awaiting payment', 'zeplanix-flow' ),
			'held'             => __( 'Held for a waitlist offer', 'zeplanix-flow' ),
			'confirmed'        => __( 'Confirmed', 'zeplanix-flow' ),
			'needs_reschedule' => __( 'Needs a new time', 'zeplanix-flow' ),
			'cancelled'        => __( 'Cancelled', 'zeplanix-flow' ),
			'expired'          => __( 'Expired', 'zeplanix-flow' ),
			'done'             => __( 'Done', 'zeplanix-flow' ),
			'no_show'          => __( 'No-show', 'zeplanix-flow' ),
		);
		return $map[ $s ] ?? $s;
	}

	/** Motor met de tijdzone van de site. */
	public static function engine() {
		return new Availability( wp_timezone() );
	}

	/** Plaatsen per tijdslot (1 = gewone afspraak). */
	public static function seats( array $item ) {
		return max( 1, (int) ( $item['seats'] ?? 1 ) );
	}

	/** Maximaal aantal personen per boeking. */
	public static function max_party( array $item ) {
		return max( 1, (int) ( $item['max_party'] ?? 1 ) );
	}

	/** Groepsdienst: boekingen delen plaatsen en blokkeren de medewerker niet voor elkaar. */
	public static function is_group( array $item ) {
		return self::seats( $item ) > 1;
	}

	/** Totaalprijs: bij een groepsdienst per persoon. */
	public static function total_for( array $item, $party ) {
		return (int) $item['price_cents'] * ( self::is_group( $item ) ? max( 1, (int) $party ) : 1 );
	}

	/**
	 * Reistijd in minuten tussen twee afspraken op locatie: per dienst, anders de algemene instelling.
	 * Zonder kaartdienst is dit een vaste marge; echte afstanden vragen later een kaartdienst.
	 *
	 * @param array $item Dienst.
	 * @return int
	 */
	public static function travel_minutes( array $item ) {
		if ( isset( $item['travel_minutes'] ) && null !== $item['travel_minutes'] && '' !== $item['travel_minutes'] ) {
			return max( 0, (int) $item['travel_minutes'] );
		}
		return max( 0, (int) Util::setting( 'travel_minutes' ) );
	}

	/** Gaat deze boeking door bij de klant? null = afleiden uit de dienst. */
	private static function is_onsite( array $item, $onsite ) {
		return null === $onsite ? 'onsite' === ( $item['location_mode'] ?? '' ) : (bool) $onsite;
	}

	/**
	 * Middelen die een dienst vraagt (C6, koppeltabel). Een databasefout geeft één onbestaand middel terug, zodat de
	 * motor geen momenten geeft: een leesfout mag nooit "geen middel nodig" betekenen (dicht falen, LL 7).
	 *
	 * @param array $item Dienst.
	 * @return int[]
	 */
	public static function res_ids( array $item ) {
		$ids = empty( $item['id'] ) ? null : Catalog::resources( (int) $item['id'] );
		return null === $ids ? array( -1 ) : $ids;
	}

	/** Dienst in het formaat van de motor. */
	private static function service_input( array $item, $party = 1, $res_ids = null ) {
		return array(
			'seats'         => self::seats( $item ),
			'party'         => max( 1, (int) $party ),
			'duration'      => (int) $item['duration'],
			'buffer_before' => (int) $item['buffer_before'],
			'buffer_after'  => (int) $item['buffer_after'],
			'step'          => (int) ( $item['step'] ?: 15 ),
			'resource_ids'  => null === $res_ids ? self::res_ids( $item ) : $res_ids,
		);
	}

	/**
	 * Bezette blokken uit de database (incl. buffers).
	 *
	 * @param string   $col    staff_id of resource_id.
	 * @param int      $id     Id.
	 * @param string   $from   UTC Y-m-d H:i:s.
	 * @param string   $to     UTC Y-m-d H:i:s.
	 * @param int|null $except Afspraak die niet meetelt (bij verzetten).
	 * @return array
	 */
	private static function busy( $col, $id, $from, $to, $except = null, $item_id = 0, $mode = 'all' ) {
		global $wpdb;
		// Middel (C6): de koppeltabel appointment_resources is de bron van waarheid, niet de oude kolom.
		$who  = 'resource_id' === $col ? 'a.id IN (SELECT appointment_id FROM ' . Db::t( 'appointment_resources' ) . ' WHERE resource_id = %d)' : 'a.staff_id = %d';
		$blk  = self::blocking_sql();
		// Groepsdienst: 'other' = alles behalve deze dienst (blokkeert), 'same' = alleen deze dienst (deelt plaatsen).
		$item = '';
		if ( $item_id && 'all' !== $mode ) {
			$item = ' AND a.id ' . ( 'same' === $mode ? 'IN' : 'NOT IN' ) . ' (SELECT appointment_id FROM ' . Db::t( 'appointment_items' ) . ' WHERE item_id = ' . (int) $item_id . ')';
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.busy_start_gmt, a.busy_end_gmt, a.party_size FROM ' . Db::t( 'appointments' ) . " a WHERE {$who} AND a.busy_end_gmt > %s AND a.busy_start_gmt < %s AND a.id <> %d
				AND {$blk}{$item}",
				(int) $id,
				$from,
				$to,
				(int) $except,
				Db::now()
			),
			ARRAY_A
		);
		$utc = new \DateTimeZone( 'UTC' );
		if ( null === $rows || $wpdb->last_error ) {
			// Dicht falen: een databasefout mag nooit "alles vrij" betekenen (dubbele boekingen).
			return array( array( new \DateTimeImmutable( $from, $utc ), new \DateTimeImmutable( $to, $utc ), 9999 ) );
		}
		return array_map(
			static function ( $r ) use ( $utc ) {
				return array( new \DateTimeImmutable( $r['busy_start_gmt'], $utc ), new \DateTimeImmutable( $r['busy_end_gmt'], $utc ), max( 1, (int) ( $r['party_size'] ?? 1 ) ) );
			},
			$rows
		);
	}

	/** UTC-venster rond lokale dagen (ruim, voor bezetting). */
	private static function utc_window( $from, $to ) {
		$tz = wp_timezone();
		$a  = ( new \DateTimeImmutable( $from . ' 00:00', $tz ) )->modify( '-1 day' )->setTimezone( new \DateTimeZone( 'UTC' ) );
		$b  = ( new \DateTimeImmutable( $to . ' 23:59', $tz ) )->modify( '+1 day' )->setTimezone( new \DateTimeZone( 'UTC' ) );
		return array( $a->format( 'Y-m-d H:i:s' ), $b->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Reistijd rond bestaande afspraken op locatie van een medewerker (alleen als de nieuwe boeking ook op locatie is).
	 * Elk blok = bezette tijd van die afspraak, aan beide kanten verlengd met de reistijd (de grootste van beide diensten).
	 *
	 * @return array [ [ start, end, 'id' => afspraak, 'gap' => minuten, 'from' => busy_start, 'to' => busy_end ], … ]
	 */
	private static function travel_busy( $staff_id, $from, $to, $except, array $item ) {
		global $wpdb;
		$global = max( 0, (int) Util::setting( 'travel_minutes' ) );
		$own    = self::travel_minutes( $item );
		$utc    = new \DateTimeZone( 'UTC' );
		$same   = self::is_group( $item ) ? ' AND a.id NOT IN (SELECT appointment_id FROM ' . Db::t( 'appointment_items' ) . ' WHERE item_id = ' . (int) $item['id'] . ')' : '';
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.id, a.busy_start_gmt, a.busy_end_gmt, MAX(c.travel_minutes) AS travel FROM ' . Db::t( 'appointments' ) . ' a
				LEFT JOIN ' . Db::t( 'appointment_items' ) . ' ai ON ai.appointment_id = a.id LEFT JOIN ' . Db::t( 'catalog' ) . ' c ON c.id = ai.item_id
				WHERE a.staff_id = %d AND a.address_id IS NOT NULL AND a.busy_end_gmt > %s AND a.busy_start_gmt < %s AND a.id <> %d AND ' . self::blocking_sql() . $same . ' GROUP BY a.id, a.busy_start_gmt, a.busy_end_gmt',
				(int) $staff_id,
				$from,
				$to,
				(int) $except,
				Db::now()
			),
			ARRAY_A
		);
		if ( null === $rows || $wpdb->last_error ) {
			// Dicht falen, net als busy().
			return array( array( new \DateTimeImmutable( $from, $utc ), new \DateTimeImmutable( $to, $utc ), 'id' => 0, 'gap' => 0, 'from' => $from, 'to' => $to ) );
		}
		$out = array();
		foreach ( $rows as $r ) {
			$gap = max( $own, null === $r['travel'] || '' === $r['travel'] ? $global : max( 0, (int) $r['travel'] ) );
			if ( $gap <= 0 ) {
				continue;
			}
			$s     = new \DateTimeImmutable( $r['busy_start_gmt'], $utc );
			$e     = new \DateTimeImmutable( $r['busy_end_gmt'], $utc );
			$out[] = array( $s->modify( '-' . $gap . ' minutes' ), $e->modify( '+' . $gap . ' minutes' ), 'id' => (int) $r['id'], 'gap' => $gap, 'from' => $r['busy_start_gmt'], 'to' => $r['busy_end_gmt'] );
		}
		return $out;
	}

	/** Moet er reistijd gerekend worden? (boeking op locatie en ergens een reistijd ingesteld) */
	private static function travel_applies( array $item, $onsite ) {
		global $wpdb;
		if ( ! $onsite || ! $item ) {
			return false;
		}
		if ( self::travel_minutes( $item ) > 0 || (int) Util::setting( 'travel_minutes' ) > 0 ) {
			return true;
		}
		return (bool) $wpdb->get_var( 'SELECT 1 FROM ' . Db::t( 'catalog' ) . ' WHERE travel_minutes > 0 LIMIT 1' );
	}

	/** Medewerkers in het formaat van de motor. */
	private static function staff_input( array $members, $from, $to, $except = null, array $item = array(), $onsite = false ) {
		list( $a, $b ) = self::utc_window( $from, $to );
		$group         = $item && self::is_group( $item );
		$travel        = self::travel_applies( $item, $onsite );
		$out           = array();
		foreach ( $members as $m ) {
			$row = array(
				'id'         => (int) $m['id'],
				'weekly'     => $m['weekly'],
				'exceptions' => Staff::exceptions( (int) $m['id'], $from, $to ),
				'busy'       => array_merge(
					self::busy( 'staff_id', (int) $m['id'], $a, $b, $except, $group ? (int) $item['id'] : 0, $group ? 'other' : 'all' ),
					Calendar::busy( (int) $m['id'], $a, $b ), // Bezet in Google/Outlook (M3c).
					$travel ? self::travel_busy( (int) $m['id'], $a, $b, $except, $item ) : array() // Reistijd tussen afspraken op locatie.
				),
			);
			if ( $group ) {
				$row['shared'] = self::busy( 'staff_id', (int) $m['id'], $a, $b, $except, (int) $item['id'], 'same' );
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Middelen in het formaat van de motor (C6: alle middelen van de dienst). Een middel dat niet (meer) actief is, ontbreekt
	 * in het resultaat; de motor geeft dan geen momenten.
	 *
	 * @param array      $item    Dienst.
	 * @param string     $from    Y-m-d lokaal.
	 * @param string     $to      Y-m-d lokaal.
	 * @param int|null   $except  Afspraak die niet meetelt (verzetten).
	 * @param int[]|null $res_ids Middelen (standaard die van de dienst).
	 * @return array [ id => [ capacity, busy ] ]
	 */
	private static function resource_input( array $item, $from, $to, $except = null, $res_ids = null ) {
		global $wpdb;
		$ids = array_values( array_filter( null === $res_ids ? self::res_ids( $item ) : $res_ids, static function ( $i ) { return $i > 0; } ) );
		if ( ! $ids ) {
			return array();
		}
		$ph   = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'resources' ) . " WHERE status = 'active' AND id IN ({$ph}) ORDER BY id", $ids ), ARRAY_A ) ?: array();
		list( $a, $b ) = self::utc_window( $from, $to );
		$tz  = wp_timezone();
		$out = array();
		foreach ( $rows as $r ) {
			$busy = self::busy( 'resource_id', (int) $r['id'], $a, $b, $except );
			// Middel buiten dienst op bepaalde dagen (uitvalknop): hele dag bezet tot de capaciteit.
			$days = $wpdb->get_col( $wpdb->prepare( 'SELECT day FROM ' . Db::t( 'exceptions' ) . ' WHERE resource_id = %d AND day BETWEEN %s AND %s', (int) $r['id'], $from, $to ) );
			if ( null === $days || $wpdb->last_error ) {
				continue; // Dicht falen: uitvaldagen onleesbaar = middel ontbreekt = geen momenten.
			}
			foreach ( $days as $d ) {
				$s = new \DateTimeImmutable( $d . ' 00:00', $tz );
				for ( $i = 0; $i < max( 1, (int) $r['capacity'] ); $i++ ) {
					$busy[] = array( $s, $s->modify( '+1 day' ) );
				}
			}
			$out[ (int) $r['id'] ] = array(
				'capacity' => (int) $r['capacity'],
				'busy'     => $busy,
			);
		}
		return $out;
	}

	/**
	 * Middelen van een afspraak vastleggen (C6): koppeltabel vervangen en de oude kolom op het kleinste id zetten. Binnen
	 * de vergrendeling en een transactie aanroepen.
	 *
	 * @param int   $appointment_id Afspraak.
	 * @param int[] $ids            Middelen (positief).
	 * @return bool
	 */
	private static function link_resources( $appointment_id, array $ids ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Db::t( 'appointment_resources' ) . ' WHERE appointment_id = %d', (int) $appointment_id ) );
		if ( $wpdb->last_error ) {
			return false;
		}
		foreach ( $ids as $rid ) {
			if ( ! $wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Db::t( 'appointment_resources' ) . ' (appointment_id, resource_id) VALUES (%d, %d)', (int) $appointment_id, (int) $rid ) ) ) {
				return false;
			}
		}
		if ( $ids ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . ' SET resource_id = %d WHERE id = %d', min( $ids ), (int) $appointment_id ) );
		} else {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . ' SET resource_id = NULL WHERE id = %d', (int) $appointment_id ) );
		}
		return '' === (string) $wpdb->last_error;
	}

	/**
	 * Vrije momenten.
	 *
	 * @param int    $item_id  Dienst.
	 * @param int    $staff_id 0 = eerste vrije medewerker.
	 * @param string $from     Y-m-d (lokaal).
	 * @param string $to       Y-m-d (lokaal).
	 * @param int    $party    Aantal personen.
	 * @param bool   $onsite   Bij de klant (reistijd telt); null = volgens de dienst.
	 * @return array|\WP_Error [ 'Y-m-d' => [ [ 'start' => ISO-8601 UTC, 'time' => 'H:i', 'staff_id' => int ], … ] ]
	 */
	public static function slots( $item_id, $staff_id, $from, $to, $party = 1, $onsite = null ) {
		$item = Catalog::get( $item_id );
		if ( ! $item || ! $item['bookable'] || 'active' !== $item['status'] ) {
			return new \WP_Error( 'item', __( 'This service cannot be booked online.', 'zeplanix-flow' ) );
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) || $to < $from ) {
			return new \WP_Error( 'range', 'range' );
		}
		$members = Staff::for_item( $item_id );
		if ( $staff_id ) {
			$members = array_values( array_filter( $members, static function ( $m ) use ( $staff_id ) { return (int) $m['id'] === (int) $staff_id; } ) );
		}
		if ( ! $members ) {
			return array();
		}
		$party = max( 1, min( self::max_party( $item ), (int) $party ) );
		$list  = self::engine()->slots(
			self::service_input( $item, $party ),
			self::staff_input( $members, $from, $to, null, $item, self::is_onsite( $item, $onsite ) ),
			self::resource_input( $item, $from, $to ),
			array(
				'from'         => $from,
				'to'           => $to,
				'now'          => new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ),
				'lead_minutes' => (int) Util::setting( 'lead_minutes' ),
				'horizon_days' => (int) Util::setting( 'horizon_days' ),
			),
			! $staff_id
		);
		$tz  = wp_timezone();
		$out = array();
		foreach ( $list as $s ) {
			$local                              = $s['start']->setTimezone( $tz );
			$out[ $local->format( 'Y-m-d' ) ][] = array(
				'start'    => $s['start']->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
				'time'     => $local->format( 'H:i' ),
				'staff_id' => (int) $s['staff_id'],
				'left'     => (int) ( $s['left'] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * Werkdagen zonder vrij moment (vol): daar kan de klant op de wachtlijst. Een dag waarop een benodigd middel uitgevallen
	 * is ("Vandaag buiten gebruik"), is niet vol maar gesloten: daar kan niets vrijkomen (b16). Ontbreekt een benodigd middel
	 * of is het onleesbaar, dan is geen enkele dag vol (dicht falen, zoals de motor: geen momenten en geen wachtlijst).
	 *
	 * @param int    $item_id  Dienst.
	 * @param int    $staff_id 0 = iedereen.
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d.
	 * @param array  $slots    Resultaat van slots().
	 * @return string[]
	 */
	public static function full_days( $item_id, $staff_id, $from, $to, array $slots ) {
		$members = Staff::for_item( (int) $item_id );
		if ( $staff_id ) {
			$members = array_values( array_filter( $members, static function ( $m ) use ( $staff_id ) { return (int) $m['id'] === (int) $staff_id; } ) );
		}
		$item = Catalog::get( (int) $item_id );
		$down = $item ? self::resource_down_days( $item, $from, $to ) : null;
		if ( null === $down ) {
			return array();
		}
		$today = wp_date( 'Y-m-d' );
		$last  = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->modify( '+' . (int) Util::setting( 'horizon_days' ) . ' days' )->format( 'Y-m-d' );
		$out   = array();
		$d     = new \DateTimeImmutable( $from, wp_timezone() );
		while ( $d->format( 'Y-m-d' ) <= $to ) {
			$ymd = $d->format( 'Y-m-d' );
			if ( $ymd >= $today && $ymd <= $last && empty( $slots[ $ymd ] ) && ! isset( $down[ $ymd ] ) ) {
				foreach ( $members as $m ) {
					$ex   = Staff::exceptions( (int) $m['id'], $ymd, $ymd );
					$spec = array_key_exists( $ymd, $ex ) ? (array) $ex[ $ymd ] : (array) ( $m['weekly'][ (int) $d->format( 'N' ) ] ?? array() );
					if ( $spec ) {
						$out[] = $ymd;
						break;
					}
				}
			}
			$d = $d->modify( '+1 day' );
		}
		return $out;
	}

	/**
	 * Dagen waarop een benodigd middel van de dienst uitgevallen is (elke uitvalrij telt, zoals in resource_input).
	 *
	 * @param array  $item Dienst.
	 * @param string $from Y-m-d (lokaal).
	 * @param string $to   Y-m-d (lokaal).
	 * @return array|null [ 'Y-m-d' => true ]; null = een benodigd middel ontbreekt, is niet actief of is onleesbaar.
	 */
	private static function resource_down_days( array $item, $from, $to ) {
		global $wpdb;
		$ids = self::res_ids( $item );
		if ( in_array( -1, $ids, true ) ) {
			return null;
		}
		$out = array();
		foreach ( $ids as $rid ) {
			if ( $rid <= 0 ) {
				continue;
			}
			$status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . Db::t( 'resources' ) . ' WHERE id = %d', (int) $rid ) );
			if ( $wpdb->last_error || 'active' !== $status ) {
				return null;
			}
			$days = $wpdb->get_col( $wpdb->prepare( 'SELECT day FROM ' . Db::t( 'exceptions' ) . ' WHERE resource_id = %d AND day BETWEEN %s AND %s', (int) $rid, $from, $to ) );
			if ( null === $days || $wpdb->last_error ) {
				return null;
			}
			foreach ( $days as $d ) {
				$out[ substr( (string) $d, 0, 10 ) ] = true;
			}
		}
		return $out;
	}

	/** Postcode binnen het werkgebied? Lege instelling = overal. */
	public static function postcode_ok( $pc ) {
		$list = trim( (string) Util::setting( 'service_postcodes' ) );
		if ( '' === $list ) {
			return true;
		}
		$pc = strtoupper( preg_replace( '/\s+/', '', (string) $pc ) );
		foreach ( preg_split( '/[\s,;]+/', $list ) as $rule ) {
			$rule = strtoupper( trim( $rule ) );
			if ( '' === $rule ) {
				continue;
			}
			if ( preg_match( '/^(\d+)-(\d+)$/', $rule, $m ) && preg_match( '/^\d+$/D', (string) $pc ) && (int) $pc >= (int) $m[1] && (int) $pc <= (int) $m[2] ) {
				return true;
			}
			if ( '*' === substr( $rule, -1 ) && 0 === strpos( $pc, rtrim( $rule, '*' ) ) ) {
				return true;
			}
			if ( $rule === $pc ) {
				return true;
			}
		}
		return false;
	}

	/** Fout met veldlijst. */
	private static function err( $code, $msg, array $fields = array(), $status = 400 ) {
		return new \WP_Error( $code, $msg, array( 'fields' => $fields, 'status' => $status ) );
	}

	/**
	 * Boeken.
	 *
	 * @param array $in item_id, staff_id (0 = om het even), start (ISO UTC), first_name, last_name, email, phone,
	 *                  where (shop|onsite), location_id, street, postcode, city, note, idem.
	 * @return array|\WP_Error [ id, token, status, due_now, number, repeated ]
	 */
	public static function book( array $in ) {
		global $wpdb;
		$item = Catalog::get( (int) ( $in['item_id'] ?? 0 ) );
		if ( ! $item || ! $item['bookable'] || 'active' !== $item['status'] ) {
			return self::err( 'item', __( 'This service cannot be booked online.', 'zeplanix-flow' ), array( 'item_id' ) );
		}
		$idem = preg_match( '/^[A-Za-z0-9-]{8,64}$/', (string) ( $in['idem'] ?? '' ) ) ? hash_hmac( 'sha256', (string) $in['idem'], wp_salt( 'nonce' ) ) : '';
		if ( $idem ) {
			$prev = $wpdb->get_row( $wpdb->prepare( 'SELECT a.id, a.status, a.due_now_cents, d.number FROM ' . Db::t( 'appointments' ) . ' a JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = a.dossier_id WHERE a.idem_key = %s', $idem ), ARRAY_A );
			if ( $prev ) {
				return array( 'id' => (int) $prev['id'], 'token' => null, 'status' => $prev['status'], 'due_now' => (int) $prev['due_now_cents'], 'number' => $prev['number'], 'repeated' => true );
			}
		}
		$fields = array();
		$first  = sanitize_text_field( $in['first_name'] ?? '' );
		$email  = sanitize_email( $in['email'] ?? '' );
		$phone  = sanitize_text_field( $in['phone'] ?? '' );
		if ( '' === $first ) {
			$fields[] = 'first_name';
		}
		if ( ! is_email( $email ) ) {
			$fields[] = 'email';
		}
		if ( '' === $phone ) {
			$fields[] = 'phone';
		}
		$where = 'onsite' === ( $in['where'] ?? '' ) ? 'onsite' : 'shop';
		if ( 'shop' === $item['location_mode'] ) {
			$where = 'shop';
		} elseif ( 'onsite' === $item['location_mode'] ) {
			$where = 'onsite';
		}
		if ( 'onsite' === $where ) {
			foreach ( array( 'street', 'postcode', 'city' ) as $f ) {
				if ( '' === trim( (string) ( $in[ $f ] ?? '' ) ) ) {
					$fields[] = $f;
				}
			}
			if ( ! in_array( 'postcode', $fields, true ) && ! self::postcode_ok( $in['postcode'] ) ) {
				return self::err( 'area', __( 'Sorry, we do not work in this area.', 'zeplanix-flow' ), array( 'postcode' ) );
			}
		}
		$locations   = Staff::locations();
		$location_id = null;
		if ( 'shop' === $where && $locations ) {
			$ids         = array_map( 'intval', wp_list_pluck( $locations, 'id' ) );
			$location_id = count( $ids ) === 1 ? $ids[0] : ( in_array( (int) ( $in['location_id'] ?? 0 ), $ids, true ) ? (int) $in['location_id'] : null );
			if ( ! $location_id ) {
				$fields[] = 'location_id';
			}
		}
		$party = (int) ( $in['party'] ?? 1 );
		if ( $party < 1 || $party > self::max_party( $item ) ) {
			$fields[] = 'party';
		}
		if ( $fields ) {
			return self::err( 'fields', __( 'Please check the highlighted fields.', 'zeplanix-flow' ), $fields );
		}
		try {
			$start = new \DateTimeImmutable( (string) ( $in['start'] ?? '' ), new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return self::err( 'start', __( 'Choose a time.', 'zeplanix-flow' ), array( 'start' ) );
		}
		$start = $start->setTimezone( new \DateTimeZone( 'UTC' ) );
		$total = self::total_for( $item, $party );
		$due   = Catalog::due_now( $item, $total );
		if ( $due > 0 && ! Payments::available() ) {
			$due = 0; // Online betalen niet ingesteld: boeken blijft mogelijk, betalen ter plaatse.
		}

		$lock = Lock::acquire( 'booking' );
		if ( ! $lock ) {
			return self::err( 'busy', __( 'It is very busy right now. Please try again.', 'zeplanix-flow' ), array(), 503 );
		}
		try {
			$candidates = Staff::for_item( (int) $item['id'] );
			if ( ! empty( $in['staff_id'] ) ) {
				$candidates = array_values( array_filter( $candidates, static function ( $m ) use ( $in ) { return (int) $m['id'] === (int) $in['staff_id']; } ) );
			}
			// Heeft deze klant een open wachtlijstaanbod voor deze dienst en dag? Dan telt die vastgehouden plaats voor
			// hem niet als bezet; ze wordt in dezelfde transactie vrijgegeven (nooit twee plaatsen voor één klant).
			$held    = Waitlist::held_for( (int) $item['id'], $email, $start->setTimezone( wp_timezone() )->format( 'Y-m-d' ) );
			$res_ids = self::res_ids( $item ); // C6: binnen de vergrendeling gelezen; dezelfde lijst controleren en vastleggen.
			$member  = in_array( -1, $res_ids, true ) ? null : self::first_free( $item, $candidates, $start, $held ? $held : null, true, $party, 'onsite' === $where, $res_ids );
			if ( ! $member ) {
				return self::err( 'taken', __( 'Someone just booked this time. Please choose another time.', 'zeplanix-flow' ), array( 'start' ), 409 );
			}
			$token = Util::token();
			$res   = Db::tx(
				function () use ( $wpdb, $in, $item, $member, $start, $where, $location_id, $total, $due, $token, $idem, $first, $email, $phone, $party, $held, $res_ids ) {
					$contact = Dossiers::find_or_create_contact(
						array(
							'first_name' => $first,
							'last_name'  => $in['last_name'] ?? '',
							'email'      => $email,
							'phone'      => $phone,
						),
						false
					);
					$address = 'onsite' === $where ? Dossiers::address( $contact, $in ) : null;
					// M8: planlink van een onderhoudsreeks, alleen voor dezelfde klant en dezelfde dienst.
					$series  = ! empty( $in['series'] ) ? Series::check_plan_key( (string) $in['series'] ) : null;
					$series  = $series && (int) $series['contact_id'] === (int) $contact && (int) $series['item_id'] === (int) $item['id'] ? (int) $series['id'] : null;
					$dossier = Dossiers::for_booking( $contact, $address, $item['name'], $in ); // M4: "Afspraak plannen" vanuit een offerte.
					if ( is_wp_error( $dossier ) ) {
						throw new \RuntimeException( 'dossier' );
					}
					$end      = $start->modify( '+' . (int) $item['duration'] . ' minutes' );
					$hold     = $due > 0 ? gmdate( 'Y-m-d H:i:s', time() + 60 * max( 5, (int) Util::setting( 'hold_minutes' ) ) ) : null;
					$now      = Db::now();
					$inserted = $wpdb->insert(
						Db::t( 'appointments' ),
						array(
							'dossier_id'     => $dossier['id'],
							'quote_id'       => $dossier['quote_id'] ?? null,
							'staff_id'       => (int) $member['id'],
							'resource_id'    => $res_ids ? min( $res_ids ) : null,
							'address_id'     => $address,
							'location_id'    => $location_id,
							'start_gmt'      => $start->format( 'Y-m-d H:i:s' ),
							'end_gmt'        => $end->format( 'Y-m-d H:i:s' ),
							'busy_start_gmt' => $start->modify( '-' . (int) $item['buffer_before'] . ' minutes' )->format( 'Y-m-d H:i:s' ),
							'busy_end_gmt'   => $end->modify( '+' . (int) $item['buffer_after'] . ' minutes' )->format( 'Y-m-d H:i:s' ),
							'status'         => $due > 0 ? 'pending_payment' : 'confirmed',
							'confirmed_gmt'  => $due > 0 ? null : $now,
							'hold_until_gmt' => $hold,
							'token_hash'     => hash( 'sha256', $token ),
							'token_enc'      => \Zeplanix\Flow\Core\Crypto::seal( $token ),
							'idem_key'       => $idem ? $idem : null,
							'total_cents'    => $total,
							'due_now_cents'  => $due,
							'source'         => 'web',
							'customer_note'  => sanitize_textarea_field( $in['note'] ?? '' ),
							'party_size'     => $party,
							'series_id'      => $series,
							'created_gmt'    => $now,
							'updated_gmt'    => $now,
						)
					);
					if ( ! $inserted ) {
						throw new \RuntimeException( 'appointment' );
					}
					$id = (int) $wpdb->insert_id;
					if ( ! self::link_resources( $id, $res_ids ) ) {
						throw new \RuntimeException( 'resources' ); // Nooit een afspraak zonder haar middelen.
					}
					if ( $held ) {
						$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'expired', updated_gmt = %s WHERE id = %d AND status = 'held'", $now, $held ) );
					}
					$wpdb->insert(
						Db::t( 'appointment_items' ),
						array(
							'appointment_id' => $id,
							'item_id'        => (int) $item['id'],
							'name'           => $item['name'],
							'duration'       => (int) $item['duration'],
							'price_cents'    => $total,
						)
					);
					$wpdb->update( Db::t( 'dossiers' ), array( 'stage' => 'planned', 'updated_gmt' => $now ), array( 'id' => $dossier['id'] ) );
					Util::audit( $dossier['id'], 'appointment.booked', array( '_actor' => 'client', 'start' => $start->format( 'c' ), 'staff' => (int) $member['id'], 'due' => $due ), 'appointment', $id );
					return array( 'id' => $id, 'number' => $dossier['number'] );
				}
			);
		} catch ( \Throwable $e ) {
			$res = null;
		} finally {
			Lock::release( $lock );
		}
		if ( ! is_array( $res ) ) {
			return self::err( 'db', __( 'Your booking could not be saved. Please try again.', 'zeplanix-flow' ), array(), 500 );
		}
		if ( 0 === $due ) {
			Notify::confirmed( $res['id'] );
		}
		// Stond deze klant op de wachtlijst voor die dag? Dan is die rij afgehandeld.
		Waitlist::booked( (int) $item['id'], $email, $start->setTimezone( wp_timezone() )->format( 'Y-m-d' ), (int) $res['id'] );
		return array(
			'id'       => $res['id'],
			'token'    => $token,
			'status'   => $due > 0 ? 'pending_payment' : 'confirmed',
			'due_now'  => $due,
			'number'   => $res['number'],
			'repeated' => false,
		);
	}

	/**
	 * Eerste medewerker die op dat moment vrij is (binnen de vergrendeling aanroepen).
	 *
	 * @param array              $item       Dienst.
	 * @param array              $candidates Medewerkers.
	 * @param \DateTimeImmutable $start      Begin (UTC).
	 * @param int|null           $except     Afspraak die niet meetelt.
	 * @param bool               $lead       Minimale vooruitboektijd toepassen.
	 * @return array|null
	 */
	public static function first_free( array $item, array $candidates, \DateTimeImmutable $start, $except = null, $lead = true, $party = 1, $onsite = null, $res_ids = null ) {
		$day     = $start->setTimezone( wp_timezone() )->format( 'Y-m-d' );
		$res_ids = null === $res_ids ? self::res_ids( $item ) : $res_ids;
		$res     = self::resource_input( $item, $day, $day, $except, $res_ids );
		if ( count( $res ) !== count( $res_ids ) ) {
			return null; // Een middel ontbreekt (buiten gebruik of leesfout).
		}
		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		foreach ( $candidates as $m ) {
			$input = self::staff_input( array( $m ), $day, $day, $except, $item, self::is_onsite( $item, $onsite ) );
			if ( self::engine()->is_free( self::service_input( $item, $party, $res_ids ), $input[0], $res, $start, $now, $lead ? (int) Util::setting( 'lead_minutes' ) : 0 ) ) {
				return $m;
			}
		}
		return null;
	}

	/**
	 * Afspraak via de klantlink.
	 *
	 * @param string $token Token uit de link.
	 * @return array|null
	 */
	public static function by_token( $token ) {
		$token = (string) $token;
		if ( ! preg_match( '/^[A-Za-z0-9_-]{20,80}$/', $token ) ) {
			return null;
		}
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'appointments' ) . ' WHERE token_hash = %s', hash( 'sha256', $token ) ) );
		return $id ? self::get( (int) $id ) : null;
	}

	/**
	 * Afspraak met klant, dienst, medewerker en plaats.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$a = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT a.*, d.number, d.contact_id, c.first_name, c.last_name, c.email, c.phone, s.name AS staff_name, s.email AS staff_email,
				i.item_id, i.name AS item_name, ad.street, ad.postcode, ad.city, l.name AS location_name, l.street AS loc_street, l.postcode AS loc_postcode, l.city AS loc_city
				FROM ' . Db::t( 'appointments' ) . ' a
				JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = a.dossier_id
				JOIN ' . Db::t( 'contacts' ) . ' c ON c.id = d.contact_id
				LEFT JOIN ' . Db::t( 'staff' ) . ' s ON s.id = a.staff_id
				LEFT JOIN ' . Db::t( 'appointment_items' ) . ' i ON i.appointment_id = a.id
				LEFT JOIN ' . Db::t( 'addresses' ) . ' ad ON ad.id = a.address_id
				LEFT JOIN ' . Db::t( 'locations' ) . ' l ON l.id = a.location_id
				WHERE a.id = %d LIMIT 1',
				(int) $id
			),
			ARRAY_A
		);
		return $a ?: null;
	}

	/** Lokale datum en tijd van een afspraak. */
	public static function local( array $a, $field = 'start_gmt' ) {
		return ( new \DateTimeImmutable( $a[ $field ], new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() );
	}

	/** Mag de klant nog zelf verzetten of annuleren? */
	public static function customer_can_change( array $a ) {
		if ( ! in_array( $a['status'], array( 'confirmed', 'needs_reschedule' ), true ) ) {
			return false;
		}
		if ( 'needs_reschedule' === $a['status'] ) {
			return true;
		}
		return strtotime( $a['start_gmt'] . ' UTC' ) - time() >= HOUR_IN_SECONDS * (int) Util::setting( 'cancel_hours' );
	}

	/**
	 * Verzetten naar een nieuw moment (klant of zaak).
	 *
	 * @param int    $id       Afspraak.
	 * @param string $start    ISO UTC.
	 * @param int    $staff_id 0 = huidige of eerste vrije.
	 * @param string $actor    client|staff.
	 * @param bool   $notify   Standaardbericht sturen (false: de oproeper stuurt zelf een goedgekeurd bericht).
	 * @return true|\WP_Error
	 */
	public static function reschedule( $id, $start, $staff_id = 0, $actor = 'client', $notify = true ) {
		global $wpdb;
		$a = self::get( $id );
		if ( ! $a || ( 'client' === $actor && ! self::customer_can_change( $a ) ) || ! in_array( $a['status'], array( 'confirmed', 'needs_reschedule' ), true ) ) {
			return self::err( 'locked', __( 'This appointment can no longer be changed online. Please contact us.', 'zeplanix-flow' ) );
		}
		$item = Catalog::get( (int) $a['item_id'] );
		if ( ! $item ) {
			return self::err( 'item', 'item' );
		}
		try {
			$new = ( new \DateTimeImmutable( (string) $start, new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return self::err( 'start', __( 'Choose a time.', 'zeplanix-flow' ), array( 'start' ) );
		}
		$lock = Lock::acquire( 'booking' );
		if ( ! $lock ) {
			return self::err( 'busy', __( 'It is very busy right now. Please try again.', 'zeplanix-flow' ), array(), 503 );
		}
		try {
			$candidates = Staff::for_item( (int) $item['id'] );
			$want       = $staff_id ? (int) $staff_id : ( 'needs_reschedule' === $a['status'] ? 0 : (int) $a['staff_id'] );
			if ( $want ) {
				$candidates = array_values( array_filter( $candidates, static function ( $m ) use ( $want ) { return (int) $m['id'] === $want; } ) );
			}
			// C6: gecontroleerd én vastgelegd met de middelen die de dienst nu vraagt (vroeger bleef het oude middel bezet).
			$res_ids = self::res_ids( $item );
			$member  = in_array( -1, $res_ids, true ) ? null : self::first_free( $item, $candidates, $new, (int) $a['id'], 'client' === $actor, (int) ( $a['party_size'] ?? 1 ), ! empty( $a['address_id'] ), $res_ids );
			if ( ! $member ) {
				return self::err( 'taken', __( 'This time is no longer available. Please choose another time.', 'zeplanix-flow' ), array( 'start' ), 409 );
			}
			$end = $new->modify( '+' . (int) $item['duration'] . ' minutes' );
			// Statusvoorwaarde: een afspraak die intussen geannuleerd (en terugbetaald) werd, mag niet herleven.
			$n = Db::tx(
				function () use ( $wpdb, $member, $new, $end, $item, $a, $res_ids ) {
					$n = $wpdb->query(
						$wpdb->prepare(
							'UPDATE ' . Db::t( 'appointments' ) . " SET staff_id = %d, start_gmt = %s, end_gmt = %s, busy_start_gmt = %s, busy_end_gmt = %s,
							status = 'confirmed', checked_in_gmt = NULL, updated_gmt = %s WHERE id = %d AND status IN ('confirmed','needs_reschedule')",
							(int) $member['id'],
							$new->format( 'Y-m-d H:i:s' ),
							$end->format( 'Y-m-d H:i:s' ),
							$new->modify( '-' . (int) $item['buffer_before'] . ' minutes' )->format( 'Y-m-d H:i:s' ),
							$end->modify( '+' . (int) $item['buffer_after'] . ' minutes' )->format( 'Y-m-d H:i:s' ),
							Db::now(),
							(int) $a['id']
						)
					);
					if ( 1 !== (int) $n ) {
						return 0;
					}
					if ( ! self::link_resources( (int) $a['id'], $res_ids ) ) {
						throw new \RuntimeException( 'resources' );
					}
					return 1;
				}
			);
			if ( is_wp_error( $n ) ) {
				return self::err( 'db', __( 'The change could not be saved. Nothing was changed.', 'zeplanix-flow' ), array(), 500 );
			}
			if ( 1 !== (int) $n ) {
				return self::err( 'locked', __( 'This appointment can no longer be changed online. Please contact us.', 'zeplanix-flow' ) );
			}
			Util::audit( (int) $a['dossier_id'], 'appointment.rescheduled', array( '_actor' => $actor, 'from' => $a['start_gmt'], 'to' => $new->format( 'Y-m-d H:i:s' ), 'staff' => (int) $member['id'] ), 'appointment', (int) $a['id'] );
		} finally {
			Lock::release( $lock );
		}
		if ( $notify ) {
			Notify::rescheduled( (int) $a['id'] );
		}
		// B4: ook als de zaak verzet zonder klantmail ($notify = false) hoort de medewerker het.
		if ( class_exists( Push::class ) ) { // Pro
			Push::appointment_moved( (int) $a['id'], (int) $a['staff_id'], (string) $a['start_gmt'] );
		}
		if ( $a['start_gmt'] !== $new->format( 'Y-m-d H:i:s' ) ) {
			Waitlist::note_freed( $a ); // Invulgraad: vrijgekomen plaats met wachtenden?
		}
		Waitlist::process( (int) $item['id'], self::local( $a )->format( 'Y-m-d' ) ); // Oude moment kwam vrij.
		return true;
	}

	/**
	 * Annuleren.
	 *
	 * @param int    $id    Afspraak.
	 * @param string $actor client|staff.
	 * @return true|\WP_Error
	 */
	public static function cancel( $id, $actor = 'client' ) {
		global $wpdb;
		$a = self::get( $id );
		if ( ! $a || ( 'client' === $actor && ! self::customer_can_change( $a ) ) ) {
			return self::err( 'locked', __( 'This appointment can no longer be changed online. Please contact us.', 'zeplanix-flow' ) );
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'cancelled', cancelled_gmt = %s, updated_gmt = %s WHERE id = %d AND status IN ('confirmed','needs_reschedule','pending_payment')", Db::now(), Db::now(), (int) $a['id'] ) );
		if ( 1 !== (int) $n ) {
			return true; // Al geannuleerd: niets dubbel doen.
		}
		Util::audit( (int) $a['dossier_id'], 'appointment.cancelled', array( '_actor' => $actor ), 'appointment', (int) $a['id'] );
		// Binnen de annuleringstermijn (of door de zaak): betaald bedrag terug.
		Payments::refund_appointment( (int) $a['id'] );
		Notify::cancelled( (int) $a['id'], $actor );
		Waitlist::note_freed( $a );
		Waitlist::process( (int) $a['item_id'], self::local( $a )->format( 'Y-m-d' ) );
		return true;
	}

	/**
	 * Klant meldt zich aan bij aankomst (vanaf 60 minuten vóór het begin tot het einde).
	 *
	 * @param int $id Afspraak.
	 * @return true|\WP_Error
	 */
	public static function check_in( $id ) {
		global $wpdb;
		$a = self::get( $id );
		if ( ! $a || 'confirmed' !== $a['status'] ) {
			return self::err( 'state', __( 'This appointment is not active.', 'zeplanix-flow' ) );
		}
		if ( ! self::check_in_open( $a ) ) {
			return self::err( 'time', __( 'You can check in from one hour before your appointment.', 'zeplanix-flow' ) );
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . ' SET checked_in_gmt = %s, updated_gmt = %s WHERE id = %d AND checked_in_gmt IS NULL', Db::now(), Db::now(), (int) $a['id'] ) );
		if ( 1 === (int) $n ) {
			Util::audit( (int) $a['dossier_id'], 'appointment.checked_in', array( '_actor' => 'client' ), 'appointment', (int) $a['id'] );
			Notify::checked_in( (int) $a['id'] );
		}
		return true;
	}

	/** Is aanmelden nu mogelijk? */
	public static function check_in_open( array $a ) {
		$s = strtotime( $a['start_gmt'] . ' UTC' );
		$e = strtotime( $a['end_gmt'] . ' UTC' );
		return time() >= $s - HOUR_IN_SECONDS && time() <= $e;
	}

	/**
	 * Aanmelden via de QR-code aan de balie: e-mailadres of telefoon van een afspraak van vandaag.
	 *
	 * @param string $who E-mail of telefoon.
	 * @return array|\WP_Error Afspraak.
	 */
	public static function check_in_by_contact( $who ) {
		global $wpdb;
		$email = Util::norm_email( $who );
		$phone = Util::norm_phone( $who, (string) Util::setting( 'country' ) );
		if ( ! $email && ! $phone ) {
			return self::err( 'who', __( 'Enter the email address or phone number you booked with.', 'zeplanix-flow' ), array( 'who' ) );
		}
		$from = gmdate( 'Y-m-d H:i:s', time() - 6 * HOUR_IN_SECONDS );
		$to   = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
		$id   = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT a.id FROM ' . Db::t( 'appointments' ) . ' a JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = a.dossier_id JOIN ' . Db::t( 'contacts' ) . " c ON c.id = d.contact_id
				WHERE a.status = 'confirmed' AND a.start_gmt BETWEEN %s AND %s AND a.end_gmt >= %s AND ( ( %s <> '' AND c.email_norm = %s ) OR ( %s <> '' AND c.phone_norm = %s ) )
				ORDER BY a.start_gmt LIMIT 1",
				$from,
				$to,
				Db::now(),
				$email,
				$email,
				$phone,
				$phone
			)
		);
		if ( ! $id ) {
			return self::err( 'none', __( 'We could not find an appointment for now. Please tell us at the desk.', 'zeplanix-flow' ), array( 'who' ), 404 );
		}
		$r = self::check_in( (int) $id );
		return is_wp_error( $r ) ? $r : self::get( (int) $id );
	}

	/**
	 * Afspraken die geraakt worden door afwezigheid van een medewerker, met mogelijke vervangers.
	 *
	 * @param int    $staff_id Medewerker.
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d.
	 * @return array [ [ 'appointment' => array, 'alternatives' => [ staff… ] ], … ]
	 */
	public static function affected( $staff_id, $from, $to ) {
		global $wpdb;
		list( $a, $b ) = self::utc_window( $from, $to );
		$rows          = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'appointments' ) . " WHERE staff_id = %d AND status IN ('confirmed','pending_payment') AND start_gmt BETWEEN %s AND %s ORDER BY start_gmt", (int) $staff_id, $a, $b ) );
		$out           = array();
		foreach ( $rows as $id ) {
			$appt = self::get( (int) $id );
			$day  = self::local( $appt )->format( 'Y-m-d' );
			if ( $day < $from || $day > $to ) {
				continue;
			}
			$out[] = array( 'appointment' => $appt, 'alternatives' => self::replacements( $appt ) );
		}
		return $out;
	}

	/**
	 * Collega's die op exact hetzelfde moment vrij zijn en deze dienst doen.
	 *
	 * @param array $appt Afspraak.
	 * @return array [ [ 'id' => int, 'name' => string ], … ]
	 */
	public static function replacements( array $appt ) {
		$item = Catalog::get( (int) $appt['item_id'] );
		$alts = array();
		if ( ! $item ) {
			return $alts;
		}
		$start = new \DateTimeImmutable( $appt['start_gmt'], new \DateTimeZone( 'UTC' ) );
		foreach ( Staff::for_item( (int) $item['id'] ) as $m ) {
			if ( (int) $m['id'] !== (int) $appt['staff_id'] && self::first_free( $item, array( $m ), $start, (int) $appt['id'], false, (int) ( $appt['party_size'] ?? 1 ), ! empty( $appt['address_id'] ) ) ) {
				$alts[] = array( 'id' => (int) $m['id'], 'name' => $m['name'] );
			}
		}
		return $alts;
	}

	/**
	 * Afspraken van een afwezige medewerker waarvoor de klant gevraagd werd een nieuw moment te kiezen.
	 *
	 * @param int    $staff_id Medewerker.
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d.
	 * @return array
	 */
	public static function waiting_for_customer( $staff_id, $from, $to ) {
		global $wpdb;
		list( $a, $b ) = self::utc_window( $from, $to );
		$out           = array();
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'appointments' ) . " WHERE staff_id = %d AND status = 'needs_reschedule' AND start_gmt BETWEEN %s AND %s ORDER BY start_gmt", (int) $staff_id, $a, $b ) ) as $id ) {
			$x   = self::get( (int) $id );
			$day = self::local( $x )->format( 'Y-m-d' );
			if ( $day >= $from && $day <= $to ) {
				$out[] = $x;
			}
		}
		return $out;
	}

	/**
	 * Klant vragen een nieuw moment te kiezen (na uitval).
	 *
	 * @param int        $id      Afspraak.
	 * @param array|null $message Goedgekeurd bericht [ 'subject' => …, 'text' => … ] of null voor het standaardbericht.
	 * @return bool
	 */
	public static function ask_new_time( $id, $message = null ) {
		global $wpdb;
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'needs_reschedule', updated_gmt = %s WHERE id = %d AND status = 'confirmed'", Db::now(), (int) $id ) );
		if ( 1 !== (int) $n ) {
			return false;
		}
		$a = self::get( (int) $id );
		Util::audit( (int) $a['dossier_id'], 'appointment.needs_reschedule', array( '_actor' => 'staff' ), 'appointment', (int) $id );
		Notify::cancel_queue( (int) $id );
		if ( is_array( $message ) ) {
			Notify::custom( (int) $id, 'ask_new_time', (string) $message['subject'], (string) $message['text'] );
		} else {
			Notify::ask_new_time( (int) $id );
		}
		return true;
	}

	/**
	 * Nieuwe klantlink maken (de oude blijft geldig niet: de hash wordt vervangen).
	 *
	 * @param int $id Afspraak.
	 * @return string Token.
	 */
	public static function new_token( $id ) {
		global $wpdb;
		$token = Util::token();
		$wpdb->update( Db::t( 'appointments' ), array( 'token_hash' => hash( 'sha256', $token ), 'token_enc' => \Zeplanix\Flow\Core\Crypto::seal( $token ) ), array( 'id' => (int) $id ) );
		return $token;
	}

	/** Reservering die op betaling wachtte meteen vrijgeven (betaling kon niet starten). */
	public static function release( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'expired', updated_gmt = %s WHERE id = %d AND status = 'pending_payment'", Db::now(), (int) $id ) );
	}

	/** Verlopen betaalreserveringen vrijgeven (cron). */
	public static function expire_holds() {
		global $wpdb;
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'expired', updated_gmt = %s WHERE status = 'pending_payment' AND hold_until_gmt < %s", Db::now(), gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS ) ) );
		// Vangnet voor vastgehouden wachtlijstplaatsen (Waitlist::process geeft ze normaal al vrij).
		$n += (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'expired', updated_gmt = %s WHERE status = 'held' AND hold_until_gmt < %s", Db::now(), gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS ) ) );
		return $n;
	}

	/**
	 * De eerstvolgende vrije alternatieve momenten bij collega's die deze dienst doen (uitvalknop).
	 * Het oorspronkelijke tijdstip zelf hoort bij "overdragen aan een collega" en zit er niet in.
	 *
	 * @param array $appt Afspraak (Booking::get).
	 * @param int   $n    Aantal.
	 * @return array [ [ 'start' => ISO UTC, 'day' => Y-m-d, 'time' => H:i, 'staff_id' => int, 'name' => string ], … ]
	 */
	public static function alternatives( array $appt, $n = 3 ) {
		$item = Catalog::get( (int) $appt['item_id'] );
		if ( ! $item ) {
			return array();
		}
		$colleagues = array_values(
			array_filter(
				Staff::for_item( (int) $item['id'] ),
				static function ( $m ) use ( $appt ) {
					return (int) $m['id'] !== (int) $appt['staff_id'];
				}
			)
		);
		if ( ! $colleagues ) {
			return array();
		}
		$party   = max( 1, (int) ( $appt['party_size'] ?? 1 ) );
		$onsite  = ! empty( $appt['address_id'] );
		$orig    = strtotime( $appt['start_gmt'] . ' UTC' );
		$today   = new \DateTimeImmutable( 'today', wp_timezone() );
		$horizon = max( 1, (int) Util::setting( 'horizon_days' ) );
		$out     = array();
		$seen    = array();
		for ( $chunk = 0; $chunk * 14 <= $horizon && count( $out ) < $n; $chunk++ ) {
			$f     = $today->modify( '+' . ( $chunk * 14 ) . ' days' );
			$found = array();
			foreach ( $colleagues as $m ) {
				$res = self::slots( (int) $item['id'], (int) $m['id'], $f->format( 'Y-m-d' ), $f->modify( '+13 days' )->format( 'Y-m-d' ), $party, $onsite );
				if ( is_wp_error( $res ) ) {
					continue;
				}
				foreach ( $res as $day => $list ) {
					foreach ( $list as $s ) {
						if ( strtotime( $s['start'] ) === $orig ) {
							continue;
						}
						$found[] = array( 'start' => $s['start'], 'day' => $day, 'time' => $s['time'], 'staff_id' => (int) $m['id'], 'name' => $m['name'] );
					}
				}
			}
			usort(
				$found,
				static function ( $x, $y ) {
					return strcmp( $x['start'], $y['start'] ) ?: $x['staff_id'] <=> $y['staff_id'];
				}
			);
			foreach ( $found as $s ) {
				if ( count( $out ) >= $n ) {
					break;
				}
				if ( isset( $seen[ $s['start'] ] ) ) {
					continue; // Eén voorstel per tijdstip: de klant kiest een moment, niet een collega.
				}
				$seen[ $s['start'] ] = true;
				$out[]               = $s;
			}
		}
		return $out;
	}

	/**
	 * Waarom is een tijdstip niet vrij? Per voorwaarde een leesbare reden (voor de planner).
	 * Dezelfde regels als online boeken (vooruitboektijd, horizon); een lege lijst = vrij.
	 *
	 * @param int    $item_id   Dienst.
	 * @param int    $staff_id  Medewerker.
	 * @param string $start_iso Begin (ISO-8601, met tijdzone; zonder = UTC).
	 * @param bool   $onsite    Bij de klant (reistijd telt); null = volgens de dienst.
	 * @param int    $party     Aantal personen (groepsdienst).
	 * @return array [ [ 'code' => string, 'text' => string ], … ]
	 */
	public static function explain( $item_id, $staff_id, $start_iso, $onsite = null, $party = 1 ) {
		global $wpdb;
		$utc  = new \DateTimeZone( 'UTC' );
		$tz   = wp_timezone();
		$item = Catalog::get( (int) $item_id );
		if ( ! $item ) {
			return array( array( 'code' => 'item', 'text' => __( 'Choose a service.', 'zeplanix-flow' ) ) );
		}
		$member = Staff::get( (int) $staff_id );
		if ( ! $member ) {
			return array( array( 'code' => 'staff', 'text' => __( 'Choose a team member.', 'zeplanix-flow' ) ) );
		}
		try {
			$start = ( new \DateTimeImmutable( (string) $start_iso, $utc ) )->setTimezone( $utc );
		} catch ( \Exception $e ) {
			return array( array( 'code' => 'start', 'text' => __( 'Choose a valid date and time.', 'zeplanix-flow' ) ) );
		}
		$hm   = static function ( $t ) use ( $tz ) {
			$d = new \DateTimeImmutable( '@' . ( $t instanceof \DateTimeInterface ? $t->getTimestamp() : (int) $t ) ); // PHP 7.4: geen createFromInterface.
			return $d->setTimezone( $tz )->format( 'H:i' );
		};
		$gmt  = static function ( $s ) use ( $utc ) {
			return new \DateTimeImmutable( $s, $utc );
		};
		$name = $member['name'];
		$out  = array();
		if ( ! $item['bookable'] || 'active' !== $item['status'] ) {
			$out[] = array( 'code' => 'item', 'text' => __( 'This service cannot be booked online.', 'zeplanix-flow' ) );
		}
		if ( ! in_array( (int) $item['id'], array_map( 'intval', (array) $member['services'] ), true ) ) {
			/* translators: %s: team member */
			$out[] = array( 'code' => 'skill', 'text' => sprintf( __( '%s does not do this service.', 'zeplanix-flow' ), $name ) );
		}
		$onsite = self::is_onsite( $item, $onsite );
		$party  = max( 1, min( self::max_party( $item ), (int) $party ) );
		$group  = self::is_group( $item );
		$day    = $start->setTimezone( $tz )->format( 'Y-m-d' );
		list( $a, $b ) = self::utc_window( $day, $day );

		// Bezette blokken met hun betekenis (de motor geeft de indexen terug die overlappen).
		$blocks = array();
		$meta   = array();
		$same   = $group ? ' AND a.id NOT IN (SELECT appointment_id FROM ' . Db::t( 'appointment_items' ) . ' WHERE item_id = ' . (int) $item['id'] . ')' : '';
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.id, a.start_gmt, a.end_gmt, a.busy_start_gmt, a.busy_end_gmt, a.status, i.name AS item_name, c.first_name, c.last_name FROM ' . Db::t( 'appointments' ) . ' a
				JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = a.dossier_id JOIN ' . Db::t( 'contacts' ) . ' c ON c.id = d.contact_id LEFT JOIN ' . Db::t( 'appointment_items' ) . ' i ON i.appointment_id = a.id
				WHERE a.staff_id = %d AND a.busy_end_gmt > %s AND a.busy_start_gmt < %s AND ' . self::blocking_sql() . $same . ' ORDER BY a.start_gmt',
				(int) $member['id'],
				$a,
				$b,
				Db::now()
			),
			ARRAY_A
		);
		if ( null === $rows || $wpdb->last_error ) {
			$blocks[] = array( $gmt( $a ), $gmt( $b ) );
			$meta[]   = array( 't' => 'error' );
			$rows     = array();
		}
		foreach ( $rows as $r ) {
			$blocks[] = array( $gmt( $r['busy_start_gmt'] ), $gmt( $r['busy_end_gmt'] ) );
			$meta[]   = array( 't' => 'appt', 'r' => $r );
		}
		foreach ( Calendar::busy( (int) $member['id'], $a, $b ) as $x ) {
			$blocks[] = array( $x[0], $x[1] );
			$meta[]   = array( 't' => 'ext', 'b' => $x );
		}
		if ( self::travel_applies( $item, $onsite ) ) {
			foreach ( self::travel_busy( (int) $member['id'], $a, $b, null, $item ) as $x ) {
				$blocks[] = array( $x[0], $x[1] );
				$meta[]   = array( 't' => 'travel', 'b' => $x );
			}
		}
		$input = array(
			'id'         => (int) $member['id'],
			'weekly'     => $member['weekly'],
			'exceptions' => Staff::exceptions( (int) $member['id'], $day, $day ),
			'busy'       => $blocks,
		);
		if ( $group ) {
			$input['shared'] = self::busy( 'staff_id', (int) $member['id'], $a, $b, null, (int) $item['id'], 'same' );
		}
		$codes = self::engine()->explain(
			self::service_input( $item, $party ),
			$input,
			self::resource_input( $item, $day, $day ),
			$start,
			array(
				'now'          => new \DateTimeImmutable( 'now', $utc ),
				'lead_minutes' => (int) Util::setting( 'lead_minutes' ),
				'horizon_days' => (int) Util::setting( 'horizon_days' ),
			)
		);
		// C6: naam per middel (de motor geeft het id mee).
		$res_name = static function ( $rid ) use ( $wpdb ) {
			return $rid > 0 ? (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM ' . Db::t( 'resources' ) . ' WHERE id = %d', (int) $rid ) ) : '';
		};
		foreach ( $codes as $c ) {
			switch ( $c['code'] ) {
				case 'past':
					$out[] = array( 'code' => 'past', 'text' => __( 'This time is in the past.', 'zeplanix-flow' ) );
					break;
				case 'lead':
					/* translators: %d: minutes */
					$out[] = array( 'code' => 'lead', 'text' => sprintf( __( 'Too soon: customers must book at least %d minutes ahead.', 'zeplanix-flow' ), (int) $c['minutes'] ) );
					break;
				case 'horizon':
					/* translators: %d: days */
					$out[] = array( 'code' => 'horizon', 'text' => sprintf( __( 'Too far ahead: customers can book up to %d days ahead.', 'zeplanix-flow' ), (int) $c['days'] ) );
					break;
				case 'day_off':
					/* translators: %s: team member */
					$out[] = array( 'code' => $c['exception'] ? 'absent' : 'day_off', 'text' => sprintf( $c['exception'] ? __( '%s is absent on this day (sick, leave or closed).', 'zeplanix-flow' ) : __( '%s does not work on this day.', 'zeplanix-flow' ), $name ) );
					break;
				case 'hours':
					$list = implode(
						', ',
						array_map(
							static function ( $r ) use ( $hm ) {
								return $hm( $r[0] ) . '–' . $hm( $r[1] );
							},
							$c['ranges']
						)
					);
					/* translators: 1: team member, 2: working hours such as 09:00–12:00 */
					$out[] = array( 'code' => 'hours', 'text' => sprintf( __( 'Outside the working hours of %1$s (%2$s).', 'zeplanix-flow' ), $name, $list ) );
					break;
				case 'grid':
					/* translators: %d: minutes */
					$out[] = array( 'code' => 'grid', 'text' => sprintf( __( 'Not a start time: this service starts every %d minutes from the start of the working hours.', 'zeplanix-flow' ), (int) $c['step'] ) );
					break;
				case 'busy':
					$appts = array();
					foreach ( $c['blocks'] as $i ) {
						if ( 'appt' === $meta[ $i ]['t'] ) {
							$appts[ (int) $meta[ $i ]['r']['id'] ] = true;
						}
					}
					foreach ( $c['blocks'] as $i ) {
						$m = $meta[ $i ];
						if ( 'appt' === $m['t'] ) {
							$r    = $m['r'];
							/* translators: 1: start, 2: end, 3: service, 4: customer, 5: status */
							$text = sprintf( __( 'Existing appointment %1$s–%2$s: %3$s for %4$s (%5$s).', 'zeplanix-flow' ), $hm( $gmt( $r['start_gmt'] ) ), $hm( $gmt( $r['end_gmt'] ) ), (string) $r['item_name'], trim( $r['first_name'] . ' ' . $r['last_name'] ), self::status_label( $r['status'] ) );
							if ( $r['busy_start_gmt'] !== $r['start_gmt'] || $r['busy_end_gmt'] !== $r['end_gmt'] ) {
								/* translators: 1: start, 2: end */
								$text .= ' ' . sprintf( __( 'Busy %1$s–%2$s including preparation and clean-up time.', 'zeplanix-flow' ), $hm( $gmt( $r['busy_start_gmt'] ) ), $hm( $gmt( $r['busy_end_gmt'] ) ) );
							}
							$out[] = array( 'code' => 'appointment', 'text' => $text );
						} elseif ( 'ext' === $m['t'] ) {
							/* translators: 1: team member, 2: start, 3: end */
							$out[] = array( 'code' => 'external', 'text' => sprintf( __( 'Busy in the external calendar of %1$s: %2$s–%3$s.', 'zeplanix-flow' ), $name, $hm( $m['b'][0] ), $hm( $m['b'][1] ) ) );
						} elseif ( 'travel' === $m['t'] && ! isset( $appts[ (int) $m['b']['id'] ] ) ) {
							/* translators: 1: minutes, 2: start, 3: end */
							$out[] = array( 'code' => 'travel', 'text' => sprintf( __( 'Travel time: %1$d minutes are kept free around the appointment on location %2$s–%3$s.', 'zeplanix-flow' ), (int) $m['b']['gap'], $hm( $gmt( $m['b']['from'] ) ), $hm( $gmt( $m['b']['to'] ) ) ) );
						} elseif ( 'error' === $m['t'] ) {
							$out[] = array( 'code' => 'error', 'text' => __( 'The schedule could not be read, so Flow treats this time as busy.', 'zeplanix-flow' ) );
						}
					}
					break;
				case 'resource_off':
					/* translators: %s: room or equipment */
					$out[] = array( 'code' => 'resource', 'text' => sprintf( __( 'The room or equipment "%s" is not in use.', 'zeplanix-flow' ), $res_name( (int) ( $c['resource_id'] ?? 0 ) ) ) );
					break;
				case 'resource_full':
					$rid  = (int) ( $c['resource_id'] ?? 0 );
					$name_r = $res_name( $rid );
					$down = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Db::t( 'exceptions' ) . ' WHERE resource_id = %d AND day = %s LIMIT 1', $rid, $day ) );
					/* translators: 1: room or equipment, 2: how many at the same time */
					$out[] = array( 'code' => 'resource', 'text' => $down ? sprintf( __( 'The room or equipment "%s" is out of order on this day.', 'zeplanix-flow' ), $name_r ) : sprintf( __( 'The room or equipment "%1$s" is fully in use at this time (%2$d at the same time).', 'zeplanix-flow' ), $name_r, (int) $c['capacity'] ) );
					break;
				case 'seats':
					/* translators: 1: places left, 2: places needed */
					$out[] = array( 'code' => 'seats', 'text' => sprintf( __( 'All places are taken: %1$d left, %2$d needed.', 'zeplanix-flow' ), (int) $c['left'], (int) $c['party'] ) );
					break;
			}
		}
		return $out;
	}

	/**
	 * Voorlopige afspraak voor een wachtlijstaanbod: houdt de plaats vast tot $until (status held).
	 * Binnen de vergrendeling 'booking' aanroepen.
	 *
	 * @param array  $e     Wachtlijstrij.
	 * @param array  $slot  Vrij moment (start, staff_id).
	 * @param string $until UTC Y-m-d H:i:s.
	 * @return int Afspraak-id of 0.
	 */
	public static function hold_for_waitlist( array $e, array $slot, $until ) {
		global $wpdb;
		$item = Catalog::get( (int) $e['item_id'] );
		if ( ! $item ) {
			return 0;
		}
		try {
			$start = ( new \DateTimeImmutable( (string) $slot['start'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $ex ) {
			return 0;
		}
		$party = max( 1, (int) $e['party'] );
		$cands = array_values(
			array_filter(
				Staff::for_item( (int) $item['id'] ),
				static function ( $m ) use ( $slot ) {
					return (int) $m['id'] === (int) $slot['staff_id'];
				}
			)
		);
		$res_ids = self::res_ids( $item );
		if ( ! $cands || in_array( -1, $res_ids, true ) || ! self::first_free( $item, $cands, $start, null, true, $party, null, $res_ids ) ) {
			return 0;
		}
		$total = self::total_for( $item, $party );
		$due   = Catalog::due_now( $item, $total );
		if ( $due > 0 && ! Payments::available() ) {
			$due = 0;
		}
		$locs     = Staff::locations();
		$location = null;
		if ( 'onsite' !== $item['location_mode'] && $locs ) {
			$location = 1 === count( $locs ) ? (int) $locs[0]['id'] : ( ! empty( $cands[0]['location_id'] ) ? (int) $cands[0]['location_id'] : null );
		}
		$token = Util::token();
		$now   = Db::now();
		$end   = $start->modify( '+' . (int) $item['duration'] . ' minutes' );
		// C6: afspraak, dienstregel en middelen samen; faalt één ervan, dan niets (geen vastgehouden plaats zonder middel).
		$id    = Db::tx(
			function () use ( $wpdb, $e, $cands, $item, $res_ids, $location, $start, $end, $until, $token, $total, $due, $party, $now ) {
				$ok    = $wpdb->insert(
					Db::t( 'appointments' ),
					array(
						'dossier_id'     => (int) $e['dossier_id'],
						'staff_id'       => (int) $cands[0]['id'],
						'resource_id'    => $res_ids ? min( $res_ids ) : null,
						'location_id'    => $location,
						'start_gmt'      => $start->format( 'Y-m-d H:i:s' ),
						'end_gmt'        => $end->format( 'Y-m-d H:i:s' ),
						'busy_start_gmt' => $start->modify( '-' . (int) $item['buffer_before'] . ' minutes' )->format( 'Y-m-d H:i:s' ),
						'busy_end_gmt'   => $end->modify( '+' . (int) $item['buffer_after'] . ' minutes' )->format( 'Y-m-d H:i:s' ),
						'status'         => 'held',
						'hold_until_gmt' => $until,
						'token_hash'     => hash( 'sha256', $token ),
						'token_enc'      => \Zeplanix\Flow\Core\Crypto::seal( $token ),
						'total_cents'    => $total,
						'due_now_cents'  => $due,
						'source'         => 'waitlist',
						'party_size'     => $party,
						'created_gmt'    => $now,
						'updated_gmt'    => $now,
					)
				);
				if ( ! $ok ) {
					throw new \RuntimeException( 'appointment' );
				}
				$id = (int) $wpdb->insert_id;
				if ( ! self::link_resources( $id, $res_ids ) ) {
					throw new \RuntimeException( 'resources' );
				}
				$wpdb->insert(
					Db::t( 'appointment_items' ),
					array(
						'appointment_id' => $id,
						'item_id'        => (int) $item['id'],
						'name'           => $item['name'],
						'duration'       => (int) $item['duration'],
						'price_cents'    => $total,
					)
				);
				return $id;
			}
		);
		if ( is_wp_error( $id ) || ! $id ) {
			return 0;
		}
		Util::audit( (int) $e['dossier_id'], 'appointment.held', array( '_actor' => 'system', 'start' => $start->format( 'c' ), 'until' => $until, 'waitlist' => (int) $e['id'] ), 'appointment', $id );
		return $id;
	}

	/**
	 * Afspraken van een dag (beheer).
	 *
	 * @param string $day Y-m-d lokaal.
	 * @return array
	 */
	public static function day( $day ) {
		global $wpdb;
		list( $a, $b ) = self::utc_window( $day, $day );
		$ids           = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'appointments' ) . " WHERE start_gmt BETWEEN %s AND %s AND status NOT IN ('expired') ORDER BY start_gmt", $a, $b ) );
		$out           = array();
		foreach ( $ids as $id ) {
			$x = self::get( (int) $id );
			if ( self::local( $x )->format( 'Y-m-d' ) === $day ) {
				$out[] = $x;
			}
		}
		return $out;
	}
}
