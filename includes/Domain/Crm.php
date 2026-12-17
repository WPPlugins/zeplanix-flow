<?php
/**
 * Mini-CRM (0.14.0, B3): klanten zoeken, klantenkaart met tijdlijn, notities, opvolging, labels en waarde per klant.
 *
 * Bouwt op de bestaande klanten (contacts) en dossiers: geen tweede klantenbestand. Rechten (R1):
 * - medewerker: alleen klanten met een dossier dat hij mag zien (eigen afspraak of werkbon), en daarvan alleen dat werk;
 *   geen bedragen, geen betaalverzoeken, geen labels wijzigen;
 * - planner: alle klanten, labels wijzigen, offertes en betaalverzoeken in de tijdlijn; geen omzet;
 * - eigenaar: alles, ook omzet en waarde.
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
 * Klanten.
 */
final class Crm {

	const LABEL_MAX  = 40;
	const LABELS_MAX = 12;
	const NOTE_MAX   = 4000;

	/** SQL-voorwaarde "klant met een dossier dat deze medewerker mag zien" (zelfde regel als Access::can_see_dossier). */
	private static function own_sql( $alias = 'c' ) {
		global $wpdb;
		$me = Access::my_staff_id();
		return $wpdb->prepare(
			'EXISTS ( SELECT 1 FROM ' . Db::t( 'dossiers' ) . ' dd WHERE dd.contact_id = ' . $alias . '.id AND ( EXISTS ( SELECT 1 FROM ' . Db::t( 'appointments' ) . ' aa WHERE aa.dossier_id = dd.id AND aa.staff_id = %d ) OR EXISTS ( SELECT 1 FROM ' . Db::t( 'workorders' ) . " ww WHERE ww.dossier_id = dd.id AND ww.staff_id = %d AND ww.status <> 'cancelled' ) ) )",
			$me,
			$me
		);
	}

	/** Mag de huidige gebruiker deze klant zien? */
	public static function can_see( $contact_id ) {
		$scope = Access::scope();
		if ( 'none' === $scope || ! $contact_id ) {
			return false;
		}
		global $wpdb;
		if ( 'all' === $scope ) {
			return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Db::t( 'contacts' ) . ' WHERE id = %d', (int) $contact_id ) );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own_sql() is voorbereid
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Db::t( 'contacts' ) . ' c WHERE c.id = %d AND ' . self::own_sql(), (int) $contact_id ) );
	}

	/** Mag labels wijzigen (planner en eigenaar). */
	public static function can_label() {
		return Access::can_plan();
	}

	/** Mag omzet en waarde zien (alleen eigenaar). */
	public static function can_value() {
		return current_user_can( Access::OWNER );
	}

	/** Label in vaste vorm: spaties samengevoegd, hoogstens 40 tekens, zonder HTML. */
	public static function norm_label( $label ) {
		$l = trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( (string) $label ) ) );
		return \Zeplanix\Flow\Core\Str::sub( $l, 0, self::LABEL_MAX );
	}

	/**
	 * Zoeken. Lege zoekterm = de recentste klanten.
	 *
	 * @param string $q     Naam, bedrijf, e-mail, telefoon, straat of gemeente.
	 * @param string $label Alleen klanten met dit label.
	 * @param string $city  Alleen klanten met een adres in deze gemeente.
	 * @param int    $limit  Hoogstens.
	 * @param int    $offset Overslaan (bladeren in het beheer, 0.15.0-b10).
	 * @return array
	 */
	public static function search( $q = '', $label = '', $city = '', $limit = 50, $offset = 0 ) {
		global $wpdb;
		$scope = Access::scope();
		if ( 'none' === $scope ) {
			return array();
		}
		// Gewiste klanten niet: Privacy::erase laat alleen "(gewist)" als achternaam staan, zonder voornaam, bedrijf, e-mail of telefoon.
		$where = array( "( c.first_name <> '' OR c.company <> '' OR c.email <> '' OR c.phone <> '' )" );
		$args  = array();
		$q     = trim( (string) $q );
		if ( '' !== $q ) {
			$like   = '%' . $wpdb->esc_like( $q ) . '%';
			$digits = ltrim( (string) preg_replace( '/\D+/', '', $q ), '0' ); // 0478 12 → 47812 (phone_norm is 3247812…).
			$or     = array( "CONCAT(c.first_name, ' ', c.last_name) LIKE %s", 'c.company LIKE %s', 'c.email LIKE %s', 'EXISTS ( SELECT 1 FROM ' . Db::t( 'addresses' ) . ' qa WHERE qa.contact_id = c.id AND ( qa.street LIKE %s OR qa.city LIKE %s OR qa.postcode LIKE %s ) )' );
			array_push( $args, $like, $like, $like, $like, $like, $like );
			if ( strlen( $digits ) >= 4 ) {
				$or[]   = 'c.phone_norm LIKE %s';
				$args[] = '%' . $wpdb->esc_like( $digits ) . '%';
			}
			$where[] = '( ' . implode( ' OR ', $or ) . ' )';
		}
		$label = self::norm_label( $label );
		if ( '' !== $label ) {
			$where[] = 'EXISTS ( SELECT 1 FROM ' . Db::t( 'contact_labels' ) . ' ql WHERE ql.contact_id = c.id AND ql.label = %s )';
			$args[]  = $label;
		}
		$city = trim( sanitize_text_field( (string) $city ) );
		if ( '' !== $city ) {
			$where[] = 'EXISTS ( SELECT 1 FROM ' . Db::t( 'addresses' ) . ' qc WHERE qc.contact_id = c.id AND qc.city = %s )';
			$args[]  = $city;
		}
		if ( 'own' === $scope ) {
			$where[] = self::own_sql();
		}
		$args[] = max( 1, min( 200, (int) $limit ) );
		$args[] = max( 0, (int) $offset );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- voorwaarden met plaatshouders
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.id, c.first_name, c.last_name, c.company, c.email, c.phone,
				( SELECT a.city FROM ' . Db::t( 'addresses' ) . ' a WHERE a.contact_id = c.id ORDER BY a.id DESC LIMIT 1 ) AS city,
				( SELECT COUNT(*) FROM ' . Db::t( 'dossiers' ) . ' d WHERE d.contact_id = c.id ) AS dossiers,
				COALESCE( ( SELECT MAX(d2.updated_gmt) FROM ' . Db::t( 'dossiers' ) . ' d2 WHERE d2.contact_id = c.id ), c.updated_gmt ) AS last_gmt
				FROM ' . Db::t( 'contacts' ) . ' c WHERE ' . implode( ' AND ', $where ) . ' ORDER BY last_gmt DESC, c.id DESC LIMIT %d OFFSET %d',
				$args
			),
			ARRAY_A
		);
		$rows = (array) $rows;
		if ( $rows ) {
			$ids = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
			$lab = self::labels_for( $ids );
			foreach ( $rows as &$r ) {
				$r['labels'] = $lab[ (int) $r['id'] ] ?? array();
			}
			unset( $r );
		}
		return $rows;
	}

	/** Eén klant (zonder rechtencontrole; gebruik can_see). */
	public static function get( $contact_id ) {
		global $wpdb;
		$c = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'contacts' ) . ' WHERE id = %d', (int) $contact_id ), ARRAY_A );
		return $c ? $c : null;
	}

	/** Adressen van een klant. */
	public static function addresses( $contact_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'addresses' ) . " WHERE contact_id = %d AND ( street <> '' OR city <> '' ) ORDER BY id DESC", (int) $contact_id ), ARRAY_A );
	}

	/** Dossiers van een klant die de gebruiker mag zien. */
	public static function dossiers( $contact_id ) {
		global $wpdb;
		$all = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'dossiers' ) . ' WHERE contact_id = %d ORDER BY updated_gmt DESC, id DESC', (int) $contact_id ), ARRAY_A );
		return array_values(
			array_filter(
				$all,
				static function ( $d ) {
					return Access::can_see_dossier( (int) $d['id'] );
				}
			)
		);
	}

	/** Labels van meerdere klanten. */
	public static function labels_for( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$ph  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$out = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plaatshouders
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT contact_id, label FROM ' . Db::t( 'contact_labels' ) . " WHERE contact_id IN ({$ph}) ORDER BY label", $ids ), ARRAY_A ) as $r ) {
			$out[ (int) $r['contact_id'] ][] = (string) $r['label'];
		}
		return $out;
	}

	/** Labels van één klant. */
	public static function labels( $contact_id ) {
		return self::labels_for( array( (int) $contact_id ) )[ (int) $contact_id ] ?? array();
	}

	/** Alle labels met aantal klanten (voor de filter). */
	public static function all_labels() {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT label, COUNT(*) AS n FROM ' . Db::t( 'contact_labels' ) . ' GROUP BY label ORDER BY label', ARRAY_A );
	}

	/** Gemeenten met klanten (voor de filter). */
	public static function cities() {
		global $wpdb;
		return array_values( array_filter( array_map( 'strval', (array) $wpdb->get_col( 'SELECT DISTINCT city FROM ' . Db::t( 'addresses' ) . " WHERE city <> '' ORDER BY city LIMIT 200" ) ) ) );
	}

	/**
	 * Labels van een klant instellen (planner/eigenaar). Vervangt de hele set; tekst "VIP, zakelijk" of een lijst.
	 *
	 * @param int          $contact_id Klant.
	 * @param string|array $labels     Labels.
	 * @return array|\WP_Error De nieuwe labels.
	 */
	public static function set_labels( $contact_id, $labels ) {
		global $wpdb;
		if ( ! self::can_label() ) {
			return new \WP_Error( 'denied', __( 'You are not allowed to change labels.', 'zeplanix-flow' ), array( 'status' => 403 ) );
		}
		if ( ! self::can_see( $contact_id ) ) {
			return new \WP_Error( 'contact', __( 'Customer not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$list = is_array( $labels ) ? $labels : explode( ',', (string) $labels );
		$new  = array();
		foreach ( $list as $l ) {
			$l = self::norm_label( $l );
			if ( '' !== $l && ! in_array( \Zeplanix\Flow\Core\Str::lower( $l ), array_map( array( 'Zeplanix\\Flow\\Core\\Str', 'lower' ), $new ), true ) ) {
				$new[] = $l;
			}
		}
		if ( count( $new ) > self::LABELS_MAX ) {
			/* translators: %d: maximum number of labels */
			return new \WP_Error( 'labels', sprintf( __( 'At most %d labels per customer.', 'zeplanix-flow' ), self::LABELS_MAX ) );
		}
		// Gelijke schrijfwijze over klanten heen: een bestaand label met andere hoofdletters wordt hergebruikt.
		$known = array();
		foreach ( self::all_labels() as $r ) {
			$known[ \Zeplanix\Flow\Core\Str::lower( $r['label'] ) ] = $r['label'];
		}
		foreach ( $new as $i => $l ) {
			$new[ $i ] = $known[ \Zeplanix\Flow\Core\Str::lower( $l ) ] ?? $l;
		}
		$old = self::labels( $contact_id );
		$now = Db::now();
		foreach ( array_diff( $old, $new ) as $gone ) {
			$wpdb->delete( Db::t( 'contact_labels' ), array( 'contact_id' => (int) $contact_id, 'label' => $gone ) );
		}
		foreach ( array_diff( $new, $old ) as $add ) {
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . Db::t( 'contact_labels' ) . ' (contact_id, label, created_gmt) VALUES (%d, %s, %s)', (int) $contact_id, $add, $now ) );
		}
		if ( $old !== $new ) {
			Util::audit( null, 'contact.labels', array( 'contact' => (int) $contact_id, 'labels' => $new ) );
		}
		sort( $new );
		return $new;
	}

	/**
	 * Notitie toevoegen. Idempotent per formulier (dubbel tikken of opnieuw versturen = één notitie).
	 *
	 * @return int|\WP_Error Id.
	 */
	public static function add_note( $contact_id, $body, $form_key, $dossier_id = 0 ) {
		global $wpdb;
		if ( ! self::can_see( $contact_id ) ) {
			return new \WP_Error( 'contact', __( 'Customer not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$body = trim( \Zeplanix\Flow\Core\Str::sub( sanitize_textarea_field( (string) $body ), 0, self::NOTE_MAX ) );
		if ( \Zeplanix\Flow\Core\Str::len( $body ) < 2 ) {
			return new \WP_Error( 'body', __( 'Write a note first.', 'zeplanix-flow' ) );
		}
		$dossier_id = absint( $dossier_id );
		if ( $dossier_id ) {
			$d = Dossiers::get( $dossier_id );
			if ( ! $d || (int) $d['contact_id'] !== (int) $contact_id || ! Access::can_see_dossier( $dossier_id ) ) {
				$dossier_id = 0;
			}
		}
		$key = hash( 'sha256', 'note|' . (int) $contact_id . '|' . get_current_user_id() . '|' . ( '' !== (string) $form_key ? (string) $form_key : wp_generate_uuid4() ) );
		$now = Db::now();
		$ins = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . Db::t( 'contact_notes' ) . ' (contact_id, dossier_id, body, idem_key, created_by, created_gmt) VALUES (%d, ' . ( $dossier_id ? '%d' : 'NULL' ) . ', %s, %s, %d, %s)',
				array_values( array_filter( array( (int) $contact_id, $dossier_id ? $dossier_id : null, $body, $key, get_current_user_id(), $now ), static function ( $v ) { return null !== $v; } ) )
			)
		);
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'contact_notes' ) . ' WHERE idem_key = %s', $key ) );
		if ( ! $id ) {
			return new \WP_Error( 'db', __( 'The change could not be saved. Nothing was changed.', 'zeplanix-flow' ) );
		}
		if ( 1 === (int) $ins ) {
			Util::audit( $dossier_id ? $dossier_id : null, 'contact.note', array( 'contact' => (int) $contact_id ), 'contact_note', $id );
		}
		return $id;
	}

	/**
	 * Notities: een medewerker ziet notities zonder dossier en die bij een dossier dat hij mag zien.
	 *
	 * @return array
	 */
	public static function notes( $contact_id, $limit = 50 ) {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'contact_notes' ) . ' WHERE contact_id = %d ORDER BY created_gmt DESC, id DESC LIMIT %d', (int) $contact_id, (int) $limit ), ARRAY_A );
		return array_values(
			array_filter(
				$rows,
				static function ( $n ) {
					return ! $n['dossier_id'] || Access::can_see_dossier( (int) $n['dossier_id'] );
				}
			)
		);
	}

	/**
	 * Opvolgen: een taak "terugbellen" op een dag, bij het recentste dossier dat de gebruiker mag zien.
	 * Een medewerker maakt alleen taken voor zichzelf (regel van Tasks::add).
	 *
	 * @return int|\WP_Error Taak.
	 */
	public static function follow_up( $contact_id, $title, $due, $form_key, $assignee = 0 ) {
		if ( ! self::can_see( $contact_id ) ) {
			return new \WP_Error( 'contact', __( 'Customer not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$ds = self::dossiers( $contact_id );
		if ( ! $ds ) {
			return new \WP_Error( 'dossier', __( 'This customer has no file yet.', 'zeplanix-flow' ) );
		}
		$c = self::get( $contact_id );
		$t = trim( sanitize_text_field( (string) $title ) );
		if ( '' === $t ) {
			/* translators: %s: customer name */
			$t = sprintf( __( 'Call back %s', 'zeplanix-flow' ), Dossiers::display_name( $c ) );
		}
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $due, wp_timezone() );
		$min = new \DateTimeImmutable( 'today', wp_timezone() );
		if ( ! $day || $day->format( 'Y-m-d' ) !== (string) $due || $day < $min || $day > $min->modify( '+1 year' ) ) {
			return new \WP_Error( 'due', __( 'Choose a date from today, at most one year ahead.', 'zeplanix-flow' ) );
		}
		return Tasks::add(
			array(
				'title'       => $t,
				'due'         => (string) $due,
				'dossier_id'  => (int) $ds[0]['id'],
				'assignee_id' => $assignee ? (int) $assignee : get_current_user_id(),
			),
			(string) $form_key
		);
	}

	/**
	 * Waarde van een klant (alleen eigenaar): gefactureerd (netto), betaald via betaalverzoeken, open, laatste contact.
	 *
	 * @return array|null
	 */
	public static function value( $contact_id ) {
		if ( ! self::can_value() ) {
			return null;
		}
		global $wpdb;
		$d  = Db::t( 'dossiers' );
		$inv = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE( SUM( CASE WHEN b.kind = \'credit\' THEN -b.amount_cents ELSE b.amount_cents END ), 0 ) FROM ' . Db::t( 'billing' ) . " b JOIN {$d} d ON d.id = b.dossier_id WHERE d.contact_id = %d", (int) $contact_id ) );
		$paid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE( SUM( p.amount_cents ), 0 ) FROM ' . Db::t( 'payment_requests' ) . " p JOIN {$d} d ON d.id = p.dossier_id WHERE d.contact_id = %d AND p.status = 'paid'", (int) $contact_id ) );
		$open = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE( SUM( p.amount_cents ), 0 ) FROM ' . Db::t( 'payment_requests' ) . " p JOIN {$d} d ON d.id = p.dossier_id WHERE d.contact_id = %d AND p.status = 'open'", (int) $contact_id ) );
		$last = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(x) FROM ( SELECT MAX(a.start_gmt) AS x FROM ' . Db::t( 'appointments' ) . " a JOIN {$d} d ON d.id = a.dossier_id WHERE d.contact_id = %d AND a.status IN ('done','confirmed') AND a.start_gmt <= %s UNION ALL SELECT MAX(n.created_gmt) FROM " . Db::t( 'contact_notes' ) . ' n WHERE n.contact_id = %d ) t', (int) $contact_id, Db::now(), (int) $contact_id ) );
		return array(
			'invoiced' => $inv,
			'paid'     => $paid,
			'open'     => $open,
			'last_gmt' => $last,
			'dossiers' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$d} WHERE contact_id = %d", (int) $contact_id ) ),
		);
	}

	/**
	 * Tijdlijn, nieuwste eerst. Elk item: gmt, kind, title, sub, dossier_id, ref (id), tone.
	 * Medewerker: alleen afspraken, werkbonnen en notities van dossiers die hij mag zien; geen bedragen.
	 *
	 * @return array
	 */
	public static function timeline( $contact_id, $limit = 60 ) {
		global $wpdb;
		$ds = self::dossiers( $contact_id );
		if ( ! $ds ) {
			$ids = array();
		} else {
			$ids = array_map( 'intval', wp_list_pluck( $ds, 'id' ) );
		}
		$plan  = Access::can_plan();
		$own   = 'own' === Access::scope();
		$me    = Access::my_staff_id();
		$money = self::can_value();
		$out   = array();
		$nums  = array();
		foreach ( $ds as $d ) {
			$nums[ (int) $d['id'] ] = (string) $d['number'];
			$out[] = array( 'gmt' => $d['created_gmt'], 'kind' => 'dossier', 'title' => '' !== (string) $d['title'] ? (string) $d['title'] : (string) $d['number'], 'sub' => (string) $d['number'], 'dossier_id' => (int) $d['id'], 'ref' => (int) $d['id'], 'tone' => '' );
		}
		if ( $ids ) {
			$ph = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$appts = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT a.id, a.dossier_id, a.staff_id, a.start_gmt, a.status, i.name AS item_name, s.name AS staff_name FROM ' . Db::t( 'appointments' ) . ' a LEFT JOIN ' . Db::t( 'appointment_items' ) . ' i ON i.appointment_id = a.id LEFT JOIN ' . Db::t( 'staff' ) . " s ON s.id = a.staff_id WHERE a.dossier_id IN ({$ph}) AND a.status NOT IN ('expired','held','pending_payment') ORDER BY a.start_gmt DESC LIMIT 40", $ids ), ARRAY_A );
			foreach ( $appts as $a ) {
				if ( $own && (int) $a['staff_id'] !== $me ) {
					continue;
				}
				$out[] = array( 'gmt' => $a['start_gmt'], 'kind' => 'appointment', 'title' => '' !== (string) $a['item_name'] ? (string) $a['item_name'] : __( 'Appointment', 'zeplanix-flow' ), 'sub' => trim( Booking::status_label( $a['status'] ) . ( $plan && $a['staff_name'] ? ' · ' . $a['staff_name'] : '' ) ), 'dossier_id' => (int) $a['dossier_id'], 'ref' => (int) $a['id'], 'tone' => 'cancelled' === $a['status'] || 'no_show' === $a['status'] ? 'late' : ( $a['start_gmt'] > Db::now() ? 'ok' : '' ) );
			}
			$wos = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, dossier_id, staff_id, number, title, status, created_gmt, finished_gmt FROM ' . Db::t( 'workorders' ) . " WHERE dossier_id IN ({$ph}) ORDER BY id DESC LIMIT 40", $ids ), ARRAY_A );
			foreach ( $wos as $w ) {
				if ( $own && (int) $w['staff_id'] !== $me ) {
					continue;
				}
				$out[] = array( 'gmt' => $w['finished_gmt'] ? $w['finished_gmt'] : $w['created_gmt'], 'kind' => 'workorder', 'title' => '' !== (string) $w['title'] ? (string) $w['title'] : (string) $w['number'], 'sub' => $w['number'] . ' · ' . ( Workorders::statuses()[ $w['status'] ] ?? $w['status'] ), 'dossier_id' => (int) $w['dossier_id'], 'ref' => (int) $w['id'], 'tone' => 'done' === $w['status'] ? 'ok' : '' );
			}
			if ( $plan ) {
				$qs = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, dossier_id, number, title, status, updated_gmt FROM ' . Db::t( 'quotes' ) . " WHERE dossier_id IN ({$ph}) AND status <> 'draft' ORDER BY id DESC LIMIT 30", $ids ), ARRAY_A );
				foreach ( $qs as $q ) {
					$out[] = array( 'gmt' => $q['updated_gmt'], 'kind' => 'quote', 'title' => '' !== (string) $q['title'] ? (string) $q['title'] : (string) $q['number'], 'sub' => $q['number'] . ' · ' . ( Quotes::statuses()[ $q['status'] ] ?? $q['status'] ), 'dossier_id' => (int) $q['dossier_id'], 'ref' => (int) $q['id'], 'tone' => 'accepted' === $q['status'] ? 'ok' : ( in_array( $q['status'], array( 'declined', 'expired' ), true ) ? 'late' : 'wait' ) );
				}
				$prs = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, dossier_id, number, amount_cents, status, created_gmt, paid_gmt FROM ' . Db::t( 'payment_requests' ) . " WHERE dossier_id IN ({$ph}) ORDER BY id DESC LIMIT 30", $ids ), ARRAY_A );
				foreach ( $prs as $p ) {
					$out[] = array( 'gmt' => $p['paid_gmt'] ? $p['paid_gmt'] : $p['created_gmt'], 'kind' => 'payment', 'title' => __( 'Payment request', 'zeplanix-flow' ) . ' ' . $p['number'], 'sub' => ( PaymentRequests::statuses()[ $p['status'] ] ?? $p['status'] ) . ( $money ? ' · ' . Quotes::money( (int) $p['amount_cents'] ) : '' ), 'dossier_id' => (int) $p['dossier_id'], 'ref' => (int) $p['id'], 'tone' => 'paid' === $p['status'] ? 'ok' : ( 'open' === $p['status'] ? 'wait' : '' ) );
				}
			}
		}
		foreach ( self::notes( $contact_id, 40 ) as $n ) {
			$out[] = array( 'gmt' => $n['created_gmt'], 'kind' => 'note', 'title' => (string) $n['body'], 'sub' => Workorders::user_name( (int) $n['created_by'] ), 'dossier_id' => (int) $n['dossier_id'], 'ref' => (int) $n['id'], 'tone' => '' );
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( (string) $b['gmt'], (string) $a['gmt'] );
			}
		);
		return array_slice( $out, 0, (int) $limit );
	}

	/** Privacy: notities en labels van een klant wissen (geen bewaarplicht). */
	public static function erase( $contact_id ) {
		global $wpdb;
		$wpdb->delete( Db::t( 'contact_notes' ), array( 'contact_id' => (int) $contact_id ) );
		$wpdb->delete( Db::t( 'contact_labels' ), array( 'contact_id' => (int) $contact_id ) );
	}

	/** Privacy: notities en labels voor de export. */
	public static function export( $contact_id ) {
		global $wpdb;
		$items = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT body, created_gmt FROM ' . Db::t( 'contact_notes' ) . ' WHERE contact_id = %d ORDER BY id', (int) $contact_id ), ARRAY_A ) as $n ) {
			$items[] = array( 'name' => _x( 'Note', 'crm', 'zeplanix-flow' ), 'value' => $n['created_gmt'] . ' · ' . $n['body'] );
		}
		$l = self::labels( $contact_id );
		if ( $l ) {
			$items[] = array( 'name' => __( 'Labels', 'zeplanix-flow' ), 'value' => implode( ', ', $l ) );
		}
		return $items;
	}
}
