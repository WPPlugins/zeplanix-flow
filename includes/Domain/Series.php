<?php
/**
 * Onderhoudsreeksen (M8). Een dienst met "onderhoud om de x maanden" (catalog.maintenance_months) maakt na een afgeronde
 * werkbon een reeks voor die klant, dat adres en die dienst, met de volgende vervaldatum. Een volgende afgeronde werkbon
 * met dezelfde dienst schuift de datum op (geen tweede reeks). X dagen vooraf verschijnt een melding in "Vandaag" en kan
 * een automatisering (standaard uit, eerst goedkeuren) de klant een planlink sturen.
 *
 * Alleen werkbonnen die na de upgrade afgerond worden, maken reeksen: oude gegevens geven geen meldingen (LL 50).
 * Een gestopte reeks blijft gestopt, ook als dezelfde dienst later weer uitgevoerd wordt: de klant wou geen herinnering
 * meer (de planner kan ze opnieuw starten).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Onderhoudsreeksen.
 */
final class Series {

	/** Statussen met label. */
	public static function statuses() {
		return array(
			'active'  => __( 'Active', 'zeplanix-flow' ),
			'stopped' => __( 'Stopped', 'zeplanix-flow' ),
		);
	}

	/** Eén reeks met de naam van de dienst. */
	public static function get( $id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT s.*, c.name AS item_name, c.bookable, c.status AS item_status FROM ' . Db::t( 'series' ) . ' s LEFT JOIN ' . Db::t( 'catalog' ) . ' c ON c.id = s.item_id WHERE s.id = %d', (int) $id ), ARRAY_A );
		return $r ? $r : null;
	}

	/**
	 * Reeksen van een klant.
	 *
	 * @param int $contact_id Klant.
	 * @return array|null null bij een databasefout.
	 */
	public static function for_contact( $contact_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.*, c.name AS item_name, c.bookable, c.status AS item_status, a.street, a.postcode, a.city FROM ' . Db::t( 'series' ) . ' s LEFT JOIN ' . Db::t( 'catalog' ) . ' c ON c.id = s.item_id LEFT JOIN ' . Db::t( 'addresses' ) . ' a ON a.id = s.address_id WHERE s.contact_id = %d ORDER BY s.status, s.next_due, s.id', (int) $contact_id ), ARRAY_A );
		return $wpdb->last_error ? null : (array) $rows;
	}

	/**
	 * Datum + maanden. De dag blijft dezelfde, behalve als die maand korter is (31 januari + 1 maand = 28/29 februari).
	 *
	 * @param string $ymd    Y-m-d.
	 * @param int    $months Maanden.
	 * @return string
	 */
	public static function add_months( $ymd, $months ) {
		$d     = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $ymd, new \DateTimeZone( 'UTC' ) );
		$first = $d->modify( 'first day of this month' )->modify( '+' . (int) $months . ' months' );
		$day   = min( (int) $d->format( 'j' ), (int) $first->format( 't' ) );
		return $first->format( 'Y-m-' ) . str_pad( (string) $day, 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Na het afronden van een werkbon: reeksen maken of opschuiven voor elke uitgevoerde dienst met onderhoud.
	 * Idempotent (zelfde werkbon nog eens = zelfde datums). Faalt nooit naar buiten: het afronden zelf is al gebeurd.
	 *
	 * @param int $workorder_id Werkbon (status done).
	 * @return int Aantal reeksen gemaakt of bijgewerkt.
	 */
	public static function on_completed( $workorder_id ) {
		global $wpdb;
		try {
			$w = Workorders::get( (int) $workorder_id );
			if ( ! $w || 'done' !== $w['status'] || ! $w['finished_gmt'] ) {
				return 0;
			}
			$d = Dossiers::get( (int) $w['dossier_id'] );
			if ( ! $d ) {
				return 0;
			}
			$items = array();
			foreach ( Workorders::lines( (int) $w['id'] ) as $l ) {
				if ( $l['item_id'] && Workorders::billable( $l ) ) {
					$items[ (int) $l['item_id'] ] = true;
				}
			}
			if ( ! $items ) {
				return 0;
			}
			$address = null;
			if ( $w['appointment_id'] ) {
				$address = $wpdb->get_var( $wpdb->prepare( 'SELECT address_id FROM ' . Db::t( 'appointments' ) . ' WHERE id = %d', (int) $w['appointment_id'] ) );
			}
			$address = $address ? (int) $address : ( $d['address_id'] ? (int) $d['address_id'] : null );
			$done    = wp_date( 'Y-m-d', strtotime( $w['finished_gmt'] . ' UTC' ) );
			$n       = 0;
			foreach ( array_keys( $items ) as $item_id ) {
				$item   = Catalog::get( $item_id );
				$months = $item ? (int) ( $item['maintenance_months'] ?? 0 ) : 0;
				if ( $months < 1 ) {
					continue;
				}
				$next = self::add_months( $done, $months );
				$key  = hash( 'sha256', 'series|' . (int) $d['contact_id'] . '|' . (int) $address . '|' . $item_id );
				$now  = Db::now();
				$ins  = $wpdb->query(
					$wpdb->prepare(
						'INSERT IGNORE INTO ' . Db::t( 'series' ) . ' (dossier_id, contact_id, address_id, item_id, series_key, every_months, last_done, last_workorder_id, next_due, status, created_gmt, updated_gmt) VALUES (%d, %d, ' . ( $address ? '%d' : 'NULL' ) . ", %d, %s, %d, %s, %d, %s, 'active', %s, %s)",
						array_values( array_filter( array( (int) $d['id'], (int) $d['contact_id'], $address, $item_id, $key, $months, $done, (int) $w['id'], $next, $now, $now ), static function ( $v ) { return null !== $v; } ) )
					)
				);
				$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'series' ) . ' WHERE series_key = %s', $key ) );
				if ( ! $id ) {
					continue;
				}
				if ( 1 !== (int) $ins ) {
					// Bestaande reeks: alleen vooruit (een oudere werkbon die later opnieuw afgerond wordt, zet niets terug).
					$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'series' ) . ' SET dossier_id = %d, every_months = %d, last_done = %s, last_workorder_id = %d, next_due = %s, updated_gmt = %s WHERE id = %d AND ( last_done IS NULL OR last_done <= %s )', (int) $d['id'], $months, $done, (int) $w['id'], $next, $now, $id, $done ) );
				}
				Util::audit( (int) $d['id'], 'series.updated', array( '_actor' => 'system', 'item' => $item_id, 'next' => $next, 'new' => 1 === (int) $ins ), 'series', $id );
				$n++;
			}
			return $n;
		} catch ( \Throwable $e ) {
			Util::audit( null, 'series.failed', array( '_actor' => 'system', 'workorder' => (int) $workorder_id ), 'workorder', (int) $workorder_id );
			return 0;
		}
	}

	/**
	 * Is er al een afspraak voor deze ronde (via de planlink van de reeks, of met de hand gekoppeld)?
	 *
	 * @param array $s Reeks.
	 * @return bool|null null bij een databasefout.
	 */
	public static function booked( array $s ) {
		global $wpdb;
		$n = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'appointments' ) . " WHERE series_id = %d AND ( status IN ('pending_payment','held','confirmed','needs_reschedule') OR ( status = 'done' AND start_gmt >= %s ) )", (int) $s['id'], (string) ( $s['last_done'] ? $s['last_done'] . ' 00:00:00' : '1970-01-01 00:00:00' ) ) );
		return $wpdb->last_error ? null : (int) $n > 0;
	}

	/** Statussen van een afspraak die nog doorgaat (zelfde lijst als booked() en de regel in Tasks). */
	const LIVE = array( 'pending_payment', 'held', 'confirmed', 'needs_reschedule' );

	/**
	 * E15: afspraken die met de hand aan deze reeks gekoppeld kunnen worden: van dezelfde klant, nog niet voorbij, nog
	 * doorgaand, en aan geen enkele reeks gekoppeld. Eerst dezelfde dienst en hetzelfde adres, dan op datum.
	 *
	 * @param array $s Reeks.
	 * @return array|null null bij een databasefout.
	 */
	public static function candidates( array $s ) {
		global $wpdb;
		$in   = "'" . implode( "','", self::LIVE ) . "'";
		$from = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is een vaste lijst
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.id, a.start_gmt, a.address_id, i.item_id, i.name AS item_name, st.name AS staff_name FROM ' . Db::t( 'appointments' ) . ' a JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = a.dossier_id
				LEFT JOIN ' . Db::t( 'appointment_items' ) . ' i ON i.appointment_id = a.id LEFT JOIN ' . Db::t( 'staff' ) . " st ON st.id = a.staff_id
				WHERE d.contact_id = %d AND a.series_id IS NULL AND a.status IN ({$in}) AND a.start_gmt >= %s
				ORDER BY CASE WHEN i.item_id = %d THEN 0 ELSE 1 END, CASE WHEN a.address_id = %d THEN 0 ELSE 1 END, a.start_gmt ASC LIMIT 40",
				(int) $s['contact_id'],
				$from,
				(int) $s['item_id'],
				(int) $s['address_id']
			),
			ARRAY_A
		);
		if ( $wpdb->last_error ) {
			return null;
		}
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['id'] ] = $out[ (int) $r['id'] ] ?? $r; // Een afspraak met meerdere diensten één keer.
		}
		return array_slice( array_values( $out ), 0, 10 );
	}

	/**
	 * Afspraak van deze ronde (gekoppeld en nog doorgaand of na de vorige keer afgewerkt), of null.
	 *
	 * @param array $s Reeks.
	 * @return array|null
	 */
	public static function linked( array $s ) {
		global $wpdb;
		$in = "'" . implode( "','", self::LIVE ) . "'";
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is een vaste lijst
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT id, start_gmt, status FROM ' . Db::t( 'appointments' ) . " WHERE series_id = %d AND ( status IN ({$in}) OR ( status = 'done' AND start_gmt >= %s ) ) ORDER BY start_gmt DESC LIMIT 1", (int) $s['id'], (string) ( $s['last_done'] ? $s['last_done'] . ' 00:00:00' : '1970-01-01 00:00:00' ) ), ARRAY_A );
		return $r ? $r : null;
	}

	/**
	 * E15: een afspraak die met de hand gepland werd, aan de reeks koppelen. Daarna telt ze als "afspraak gemaakt": de
	 * melding "Onderhoud nodig" verdwijnt en de klant krijgt geen planlink meer. Planner en eigenaar.
	 *
	 * @param int $id             Reeks.
	 * @param int $appointment_id Afspraak.
	 * @return true|\WP_Error
	 */
	public static function link( $id, $appointment_id ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$s = self::get( $id );
		if ( ! $s ) {
			return new \WP_Error( 'series', __( 'Maintenance plan not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$a = $wpdb->get_row( $wpdb->prepare( 'SELECT a.id, a.series_id, a.status, a.start_gmt, d.contact_id FROM ' . Db::t( 'appointments' ) . ' a JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = a.dossier_id WHERE a.id = %d', (int) $appointment_id ), ARRAY_A );
		if ( ! $a || (int) $a['contact_id'] !== (int) $s['contact_id'] ) {
			return new \WP_Error( 'appointment', __( 'Choose an appointment of this customer.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		if ( (int) $a['series_id'] === (int) $s['id'] ) {
			return true; // Dubbel klikken.
		}
		if ( 'active' !== $s['status'] ) {
			return new \WP_Error( 'stopped', __( 'This maintenance plan is stopped. Start it again first.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		if ( $a['series_id'] ) {
			return new \WP_Error( 'taken', __( 'This appointment is already linked to another maintenance plan.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		if ( ! in_array( $a['status'], self::LIVE, true ) ) {
			return new \WP_Error( 'state', __( 'Only an appointment that still goes ahead can be linked.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		if ( self::linked( $s ) ) {
			return new \WP_Error( 'booked', __( 'This maintenance plan already has an appointment. Unlink that one first.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . ' SET series_id = %d, updated_gmt = %s WHERE id = %d AND series_id IS NULL', (int) $s['id'], Db::now(), (int) $a['id'] ) );
		if ( 1 !== $n ) {
			return new \WP_Error( 'taken', __( 'This appointment is already linked to another maintenance plan.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		Util::audit( (int) $s['dossier_id'], 'series.linked', array( 'appointment' => (int) $a['id'] ), 'series', (int) $s['id'] );
		return true;
	}

	/**
	 * Koppeling ongedaan maken (verkeerde afspraak gekozen). De afspraak zelf blijft.
	 *
	 * @param int $id             Reeks.
	 * @param int $appointment_id Afspraak.
	 * @return true|\WP_Error
	 */
	public static function unlink( $id, $appointment_id ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$s = self::get( $id );
		if ( ! $s ) {
			return new \WP_Error( 'series', __( 'Maintenance plan not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . ' SET series_id = NULL, updated_gmt = %s WHERE id = %d AND series_id = %d', Db::now(), (int) $appointment_id, (int) $s['id'] ) );
		if ( $n ) {
			Util::audit( (int) $s['dossier_id'], 'series.unlinked', array( 'appointment' => (int) $appointment_id ), 'series', (int) $s['id'] );
		}
		return true; // Al los: niets te doen.
	}

	/** Recht om reeksen te wijzigen. */
	private static function denied() {
		return new \WP_Error( 'denied', __( 'You are not allowed to do this.', 'zeplanix-flow' ), array( 'status' => 403 ) );
	}

	/**
	 * Volgende vervaldatum met de hand wijzigen (bv. de klant vraagt een maand later).
	 *
	 * @param int    $id  Reeks.
	 * @param string $ymd Nieuwe datum.
	 * @return true|\WP_Error
	 */
	public static function set_next( $id, $ymd ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$s = self::get( $id );
		if ( ! $s ) {
			return new \WP_Error( 'series', __( 'Maintenance plan not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$ymd = (string) $ymd;
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, wp_timezone() );
		if ( ! $day || $day->format( 'Y-m-d' ) !== $ymd || $ymd < wp_date( 'Y-m-d' ) || $ymd > wp_date( 'Y-m-d', time() + 5 * 366 * DAY_IN_SECONDS ) ) {
			return new \WP_Error( 'date', __( 'Choose a date from today up to five years ahead.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'series' ) . ' SET next_due = %s, updated_gmt = %s WHERE id = %d', $ymd, Db::now(), (int) $s['id'] ) );
		Util::audit( (int) $s['dossier_id'], 'series.moved', array( 'from' => $s['next_due'], 'to' => $ymd ), 'series', (int) $s['id'] );
		return true;
	}

	/**
	 * Reeks stoppen of opnieuw starten.
	 *
	 * @param int  $id     Reeks.
	 * @param bool $active Aan.
	 * @return true|\WP_Error
	 */
	public static function set_active( $id, $active ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$s = self::get( $id );
		if ( ! $s ) {
			return new \WP_Error( 'series', __( 'Maintenance plan not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$to   = $active ? 'active' : 'stopped';
		$from = $active ? 'stopped' : 'active';
		$n    = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'series' ) . ' SET status = %s, updated_gmt = %s WHERE id = %d AND status = %s', $to, Db::now(), (int) $s['id'], $from ) );
		if ( $n ) {
			Util::audit( (int) $s['dossier_id'], $active ? 'series.restarted' : 'series.stopped', array( 'item' => (int) $s['item_id'] ), 'series', (int) $s['id'] );
		}
		return true; // Dubbel klikken = één keer.
	}

	/* ------------------------------------------------------------------ planlink */

	/**
	 * Sleutel voor de boekingspagina: kiest de dienst vooraf en koppelt de afspraak aan de reeks. Geldig tot 90 dagen na
	 * de vervaldatum (minstens 30 dagen), ondertekend met de salts. Bevat geen persoonsgegevens.
	 *
	 * @param array $s Reeks.
	 * @return string
	 */
	public static function plan_key( array $s ) {
		$exp = max( time() + 30 * DAY_IN_SECONDS, strtotime( (string) $s['next_due'] . ' 00:00:00 UTC' ) + 90 * DAY_IN_SECONDS );
		return 'm' . (int) $s['id'] . '.' . $exp . '.' . substr( hash_hmac( 'sha256', 'series|' . (int) $s['id'] . '|' . (int) $s['item_id'] . '|' . $exp, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Sleutel controleren.
	 *
	 * @param string $key Sleutel.
	 * @return array|null Actieve reeks.
	 */
	public static function check_plan_key( $key ) {
		if ( ! preg_match( '/^m(\d+)\.(\d+)\.([a-f0-9]{32})$/D', (string) $key, $m ) || (int) $m[2] < time() ) {
			return null;
		}
		$s = self::get( (int) $m[1] );
		if ( ! $s || 'active' !== $s['status'] ) {
			return null;
		}
		$sig = substr( hash_hmac( 'sha256', 'series|' . (int) $s['id'] . '|' . (int) $s['item_id'] . '|' . $m[2], wp_salt( 'auth' ) ), 0, 32 );
		return hash_equals( $sig, $m[3] ) ? $s : null;
	}

	/**
	 * Planlink: de boekingspagina met de dienst al gekozen. '' als er geen boekingspagina is of de dienst niet online
	 * te boeken valt.
	 *
	 * @param array $s Reeks.
	 * @return string
	 */
	public static function plan_url( array $s ) {
		$page = (int) Util::setting( 'page_booking' );
		$item = $s['item_id'] ? Catalog::get( (int) $s['item_id'] ) : null;
		if ( ! $page || 'publish' !== get_post_status( $page ) || ! $item || ! $item['bookable'] || 'active' !== $item['status'] ) {
			return '';
		}
		return add_query_arg( \Zeplanix\Flow\Core\Qv::SERIES, self::plan_key( $s ), get_permalink( $page ) );
	}

	/** Maand en jaar (de klant hoeft niet op de dag te komen). */
	public static function month( $ymd ) {
		$ts = strtotime( (string) $ymd . ' 12:00:00' );
		return $ts ? wp_date( 'F Y', $ts ) : '';
	}

	/** Privacy: reeksen van een klant wissen (geen bewaarplicht; zonder klant hebben ze geen betekenis). */
	public static function erase( $contact_id ) {
		global $wpdb;
		$wpdb->delete( Db::t( 'series' ), array( 'contact_id' => (int) $contact_id ) );
	}
}
