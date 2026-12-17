<?php
/**
 * Werkbonnen (M5): wat er ter plaatse gebeurt, op de gsm van de medewerker.
 *
 * Een werkbon hoort bij een dossier en meestal bij één afspraak (hoogstens één werkbon per afspraak, unieke sleutel).
 * De regels komen uit de aanvaarde offerte van hetzelfde dossier (de gekozen optie + de gekozen extra's) of, zonder
 * offerte, uit de afspraak. Een vervolgwerkbon voor dezelfde offerte neemt alleen de regels over die nog niet klaar zijn.
 *
 * Regeltypes: task (werk uit offerte/afspraak, afvinken), labour (uren), material, extra (meerwerk: vraagt akkoord).
 * Meerwerk: de openstaande meerwerkregels vormen samen één voorstel (vaste inhoud + sha256). De klant tekent ter plaatse
 * op de gsm of via een geheime link; één beslissing per voorstel (approvals.idem_key). Was het voorstel intussen
 * gewijzigd, dan wordt de beslissing geweigerd.
 * Afronden bevriest de werkbon als vaste inhoud (JSON) met pdf in documents; heropenen en opnieuw afronden maakt versie 2.
 *
 * Kostprijzen (cost_cents) komen nooit in de vaste inhoud, de pdf, de klantpagina of een mail, en zijn alleen zichtbaar
 * voor wie Access::can_see_costs() heeft.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Crypto;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Files;
use Zeplanix\Flow\Core\Image;
use Zeplanix\Flow\Core\Lock;
use Zeplanix\Flow\Core\Mailer;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Werkbonlogica.
 */
final class Workorders {

	/** Regeltypes. */
	const TYPES = array( 'task', 'labour', 'material', 'extra' );

	/** Grenzen. */
	const MAX_LINES     = 200;
	const MAX_CLOCK_MIN = 960; // Een vergeten klok telt hoogstens 16 uur.
	const MAX_PDF_PHOTOS = 24; // Meer foto's blijven in het dossier; de pdf vermeldt hoeveel.

	/** Statussen met label. */
	public static function statuses() {
		return array(
			'planned'     => __( 'To do', 'zeplanix-flow' ),
			'in_progress' => __( 'In progress', 'zeplanix-flow' ),
			'done'        => __( 'Completed', 'zeplanix-flow' ),
			'cancelled'   => __( 'Cancelled', 'zeplanix-flow' ),
		);
	}

	/** Label van een meerwerkstatus. */
	public static function state_label( $state ) {
		$map = array(
			'pending'  => __( 'Awaiting approval', 'zeplanix-flow' ),
			'accepted' => __( 'Approved', 'zeplanix-flow' ),
			'declined' => __( 'Declined', 'zeplanix-flow' ),
		);
		return $map[ $state ] ?? '';
	}

	/* ------------------------------------------------------------------ lezen */

	/** Eén werkbon. */
	public static function get( $id ) {
		global $wpdb;
		$w = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'workorders' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
		return $w ? $w : null;
	}

	/** Werkbon van een afspraak (of null). */
	public static function for_appointment( $appointment_id ) {
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'workorders' ) . ' WHERE appointment_id = %d', (int) $appointment_id ) );
		return $id ? self::get( $id ) : null;
	}

	/** Werkbonnen van een dossier (nieuwste eerst). */
	public static function for_dossier( $dossier_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'workorders' ) . ' WHERE dossier_id = %d ORDER BY id DESC', (int) $dossier_id ), ARRAY_A );
	}

	/**
	 * Lijst voor het beheer, met klant, adres en afspraak.
	 *
	 * @param string $status   '' (alles), 'open' (te doen + bezig) of een status.
	 * @param int    $staff_id Alleen deze medewerker (0 = iedereen).
	 * @param int    $limit    Maximum.
	 * @return array
	 */
	public static function search( $status = '', $staff_id = 0, $limit = 200 ) {
		global $wpdb;
		$where = array( '1=1' );
		$args  = array();
		if ( 'open' === $status ) {
			$where[] = "w.status IN ('planned','in_progress')";
		} elseif ( isset( self::statuses()[ $status ] ) ) {
			$where[] = 'w.status = %s';
			$args[]  = $status;
		}
		if ( $staff_id ) {
			$where[] = 'w.staff_id = %d';
			$args[]  = (int) $staff_id;
		}
		$args[] = (int) $limit;
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT w.*, d.number AS dossier_number, c.first_name, c.last_name, c.company, c.phone, ad.street, ad.postcode, ad.city,
				a.start_gmt, s.name AS staff_name
				FROM ' . Db::t( 'workorders' ) . ' w
				JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = w.dossier_id
				JOIN ' . Db::t( 'contacts' ) . ' c ON c.id = d.contact_id
				LEFT JOIN ' . Db::t( 'appointments' ) . ' a ON a.id = w.appointment_id
				LEFT JOIN ' . Db::t( 'addresses' ) . ' ad ON ad.id = COALESCE(a.address_id, d.address_id)
				LEFT JOIN ' . Db::t( 'staff' ) . ' s ON s.id = w.staff_id
				WHERE ' . implode( ' AND ', $where ) . '
				ORDER BY CASE WHEN w.status IN (\'planned\',\'in_progress\') THEN 0 ELSE 1 END, COALESCE(a.start_gmt, w.created_gmt) ASC, w.id DESC
				LIMIT %d',
				$args
			),
			ARRAY_A
		);
	}

	/** Regels van een werkbon in vaste volgorde. */
	public static function lines( $workorder_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'workorder_lines' ) . ' WHERE workorder_id = %d ORDER BY sort ASC, id ASC', (int) $workorder_id ), ARRAY_A );
	}

	/** Eén regel. */
	public static function line( $line_id ) {
		global $wpdb;
		$l = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'workorder_lines' ) . ' WHERE id = %d', (int) $line_id ), ARRAY_A );
		return $l ? $l : null;
	}

	/** Foto's en documenten van een werkbon. */
	public static function photos( $workorder_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'attachments' ) . " WHERE owner_type = 'workorder' AND owner_id = %d ORDER BY id ASC", (int) $workorder_id ), ARRAY_A );
	}

	/** Vastgelegde documenten (pdf per afgeronde versie). */
	public static function documents( $workorder_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, type, number, version, sha256, file, status, created_gmt FROM ' . Db::t( 'documents' ) . " WHERE subject_type = 'workorder' AND subject_id = %d ORDER BY version DESC, id DESC", (int) $workorder_id ), ARRAY_A );
	}

	/** Akkoorden over meerwerk en de handtekening bij afronden. */
	public static function approvals( $workorder_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'approvals' ) . " WHERE subject_type IN ('workorder','wo_done') AND subject_id = %d ORDER BY id ASC", (int) $workorder_id ), ARRAY_A );
	}

	/** Een akkoordrij. */
	public static function approval( $id ) {
		global $wpdb;
		$a = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'approvals' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
		return $a ? $a : null;
	}

	/* ------------------------------------------------------------------ rechten */

	/** Mag de huidige gebruiker deze werkbon zien? Planner: alles; medewerker: alleen toegewezen werkbonnen. */
	public static function can_see( array $w ) {
		$scope = Access::scope();
		if ( 'all' === $scope ) {
			return true;
		}
		return 'own' === $scope && (int) $w['staff_id'] && (int) $w['staff_id'] === Access::my_staff_id();
	}

	/** Mag de huidige gebruiker deze werkbon wijzigen? Alleen zolang ze niet afgerond of geannuleerd is. */
	public static function can_edit( array $w ) {
		return self::can_see( $w ) && in_array( $w['status'], array( 'planned', 'in_progress' ), true );
	}

	/** Fout "geen toegang". */
	private static function denied() {
		return new \WP_Error( 'denied', __( 'You are not allowed to change this work order.', 'zeplanix-flow' ), array( 'status' => 403 ) );
	}

	/** Fout "werkbon afgerond". */
	private static function closed() {
		return new \WP_Error( 'closed', __( 'This work order is completed. Ask the planner to reopen it.', 'zeplanix-flow' ), array( 'status' => 409 ) );
	}

	/**
	 * Werkbon ophalen en schrijfrecht controleren.
	 *
	 * @return array|\WP_Error
	 */
	private static function editable( $id ) {
		$w = self::get( $id );
		if ( ! $w ) {
			return new \WP_Error( 'workorder', __( 'Work order not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		if ( ! self::can_see( $w ) ) {
			return self::denied();
		}
		if ( ! self::can_edit( $w ) ) {
			return self::closed();
		}
		return $w;
	}

	/* ------------------------------------------------------------------ rekenen */

	/** Totaal van een regel in centen (excl. btw). Uren: minuten × uurtarief / 60. */
	public static function line_total( array $l ) {
		if ( 'labour' === $l['type'] ) {
			return Quotes::div_round( (int) $l['minutes'] * (int) $l['price_cents'], 60 );
		}
		return Quotes::div_round( Quotes::parse_qty( (string) $l['qty'] ) * (int) $l['price_cents'], 100 );
	}

	/** Telt de regel mee in het totaal? Werk: alleen afgevinkt; meerwerk: alleen goedgekeurd. */
	public static function billable( array $l ) {
		if ( 'task' === $l['type'] ) {
			return (bool) (int) $l['done'];
		}
		if ( 'extra' === $l['type'] ) {
			return 'accepted' === $l['state'];
		}
		return true;
	}

	/** Totalen (zelfde rekenregels als offertes: btw per tarief op de som). */
	public static function totals( array $lines ) {
		$in = array();
		foreach ( $lines as $l ) {
			if ( self::billable( $l ) ) {
				$in[] = array( 'total' => self::line_total( $l ), 'vat' => (int) $l['vat'] );
			}
		}
		return Quotes::totals( $in );
	}

	/** Kostprijs van de regels (alleen voor bevoegden; null-kosten tellen niet). */
	public static function cost_total( array $lines ) {
		$sum = 0;
		foreach ( $lines as $l ) {
			if ( null === $l['cost_cents'] || ! self::billable( $l ) ) {
				continue;
			}
			$sum += 'labour' === $l['type'] ? Quotes::div_round( (int) $l['minutes'] * (int) $l['cost_cents'], 60 ) : Quotes::div_round( Quotes::parse_qty( (string) $l['qty'] ) * (int) $l['cost_cents'], 100 );
		}
		return $sum;
	}

	/** Totaal aantal minuten. */
	public static function minutes( array $lines ) {
		$m = 0;
		foreach ( $lines as $l ) {
			if ( 'labour' === $l['type'] ) {
				$m += (int) $l['minutes'];
			}
		}
		return $m;
	}

	/** Duur tonen: 1:05 u. */
	public static function duration( $minutes ) {
		$minutes = max( 0, (int) $minutes );
		/* translators: 1: hours, 2: minutes */
		return sprintf( __( '%1$d:%2$02d h', 'zeplanix-flow' ), intdiv( $minutes, 60 ), $minutes % 60 );
	}

	/** Duur uit invoer: "90", "1:30", "1u30", "1,5". Ongeldig → 0. */
	public static function parse_minutes( $in ) {
		$s = strtolower( str_replace( ' ', '', trim( (string) $in ) ) );
		if ( preg_match( '/^(\d{1,2})[:hu](\d{1,2})?m?$/', $s, $m ) ) {
			$v = (int) $m[1] * 60 + (int) ( $m[2] ?? 0 );
		} elseif ( preg_match( '/^(\d{1,2})[.,](\d{1,2})$/', $s, $m ) ) {
			$v = (int) round( ( (int) $m[1] + (float) ( '0.' . $m[2] ) ) * 60 );
		} elseif ( preg_match( '/^\d{1,4}$/', $s ) ) {
			$v = (int) $s;
		} else {
			return 0;
		}
		return $v > 0 && $v <= 24 * 60 ? $v : 0;
	}

	/* ------------------------------------------------------------------ aanmaken */

	/**
	 * Werkbon van een afspraak openen; bestaat ze nog niet, dan wordt ze aangemaakt (idempotent: unieke sleutel).
	 *
	 * @param int $appointment_id Afspraak.
	 * @return int|\WP_Error Werkbon-id.
	 */
	public static function open_for_appointment( $appointment_id ) {
		$have = self::for_appointment( $appointment_id );
		if ( $have ) {
			return self::can_see( $have ) ? (int) $have['id'] : self::denied();
		}
		$a = Booking::get( (int) $appointment_id );
		if ( ! $a ) {
			return new \WP_Error( 'appointment', __( 'Appointment not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		if ( ! Access::can_plan() && ! ( 'own' === Access::scope() && (int) $a['staff_id'] === Access::my_staff_id() ) ) {
			return self::denied();
		}
		if ( ! in_array( $a['status'], array( 'confirmed', 'done', 'needs_reschedule' ), true ) ) {
			return new \WP_Error( 'appointment', __( 'A work order can only be made for a confirmed appointment.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		return self::create(
			(int) $a['dossier_id'],
			array(
				'appointment_id' => (int) $a['id'],
				'staff_id'       => (int) $a['staff_id'],
				'quote_id'       => (int) $a['quote_id'],
			)
		);
	}

	/**
	 * Nieuwe werkbon.
	 *
	 * @param int   $dossier_id Dossier.
	 * @param array $opt        appointment_id, staff_id, quote_id (0 = de laatst aanvaarde offerte van het dossier), title.
	 * @return int|\WP_Error
	 */
	public static function create( $dossier_id, array $opt = array() ) {
		global $wpdb;
		$d = Dossiers::get( (int) $dossier_id );
		if ( ! $d ) {
			return new \WP_Error( 'dossier', __( 'File not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		if ( in_array( $d['stage'], array( 'closed', 'cancelled' ), true ) ) {
			return new \WP_Error( 'dossier_closed', __( 'This file is closed. Reopen the file first.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$appointment_id = absint( $opt['appointment_id'] ?? 0 );
		if ( ! $appointment_id && ! Access::can_plan() ) {
			return self::denied();
		}
		$a = $appointment_id ? Booking::get( $appointment_id ) : null;
		if ( $appointment_id && ( ! $a || (int) $a['dossier_id'] !== (int) $dossier_id ) ) {
			return new \WP_Error( 'appointment', __( 'Appointment not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		// Offerte: die van de afspraak, anders de laatst aanvaarde van hetzelfde dossier.
		$q = null;
		$qid = absint( $opt['quote_id'] ?? 0 );
		if ( $qid ) {
			$q = Quotes::get( $qid );
			if ( ! $q || (int) $q['dossier_id'] !== (int) $dossier_id || 'accepted' !== $q['status'] ) {
				$q = null;
			}
		}
		if ( ! $q ) {
			foreach ( Quotes::for_dossier( (int) $dossier_id ) as $cand ) {
				if ( 'accepted' === $cand['status'] && (int) $cand['accepted_version'] ) {
					$q = $cand;
					break;
				}
			}
		}
		$lines = $q ? self::quote_lines( $q ) : array();
		if ( ! $q && $a ) {
			$lines = self::appointment_lines( $a );
		}
		$number = Util::next_number( 'workorder' );
		if ( is_wp_error( $number ) ) {
			return $number;
		}
		$title = \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( (string) ( $opt['title'] ?? '' ) ), 0, 190 );
		if ( '' === $title ) {
			$title = $q ? (string) $q['title'] : ( $a ? (string) $a['item_name'] : (string) $d['title'] );
		}
		$staff = absint( $opt['staff_id'] ?? 0 );
		$now   = Db::now();
		$res   = Db::tx(
			function () use ( $wpdb, $dossier_id, $appointment_id, $q, $number, $title, $staff, $lines, $now ) {
				$row = array(
					'dossier_id'    => (int) $dossier_id,
					'appointment_id' => $appointment_id ? $appointment_id : null,
					'quote_id'      => $q ? (int) $q['id'] : null,
					'quote_version' => $q ? (int) $q['accepted_version'] : null,
					'number'        => $number,
					'title'         => $title,
					'staff_id'      => $staff ? $staff : null,
					'status'        => 'planned',
					'created_by'    => get_current_user_id() ? get_current_user_id() : null,
					'created_gmt'   => $now,
					'updated_gmt'   => $now,
				);
				$cols = implode( ', ', array_keys( $row ) );
				$ph   = implode( ', ', array_map( static function ( $v ) { return null === $v ? 'NULL' : ( is_int( $v ) ? '%d' : '%s' ); }, $row ) );
				$vals = array_values( array_filter( $row, static function ( $v ) { return null !== $v; } ) );
				// INSERT IGNORE: een tweede tik op "Werkbon" voor dezelfde afspraak maakt geen tweede werkbon.
				$ins = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . Db::t( 'workorders' ) . " ({$cols}) VALUES ({$ph})", $vals ) );
				if ( 1 !== (int) $ins ) {
					return 'duplicate';
				}
				$id   = (int) $wpdb->insert_id;
				$sort = 0;
				foreach ( $lines as $l ) {
					$sort += 10;
					$ok    = $wpdb->insert(
						Db::t( 'workorder_lines' ),
						array_merge(
							$l,
							array(
								'workorder_id' => $id,
								'sort'         => $sort,
								'created_by'   => get_current_user_id() ? get_current_user_id() : null,
								'created_gmt'  => $now,
							)
						)
					);
					if ( ! $ok ) {
						return new \WP_Error( 'line', 'line insert failed' );
					}
				}
				return $id;
			}
		);
		if ( 'duplicate' === $res && $appointment_id ) {
			$have = self::for_appointment( $appointment_id );
			return $have ? (int) $have['id'] : new \WP_Error( 'db', __( 'The change could not be saved. Nothing was changed.', 'zeplanix-flow' ) );
		}
		if ( is_wp_error( $res ) || ! is_int( $res ) ) {
			return new \WP_Error( 'db', __( 'The change could not be saved. Nothing was changed.', 'zeplanix-flow' ) );
		}
		Util::audit(
			(int) $dossier_id,
			'workorder.created',
			array(
				'number' => $number,
				'quote'  => $q ? $q['number'] : '',
				'lines'  => count( $lines ),
			),
			'workorder',
			$res
		);
		return $res;
	}

	/**
	 * Regels uit de aanvaarde offerteversie: vaste regels + de gekozen optie + de gekozen extra's.
	 * Regels die in een andere (niet geannuleerde) werkbon voor dezelfde offerte al klaar zijn, komen niet terug.
	 *
	 * @param array $q Offerte (status accepted).
	 * @return array Rijen voor workorder_lines.
	 */
	public static function quote_lines( array $q ) {
		global $wpdb;
		$ver = (int) $q['accepted_version'];
		$v   = $ver ? Quotes::version( (int) $q['id'], $ver ) : null;
		$a   = $ver ? Quotes::decision( (int) $q['id'], $ver ) : null;
		if ( ! $v || ! $a || 'accepted' !== $a['decision'] ) {
			return array();
		}
		$c      = $v['data'];
		$det    = json_decode( (string) $a['details'], true ) ?: array();
		$option = (string) ( $det['option'] ?? $q['accepted_option'] );
		$extras = array_map( 'strval', (array) ( $det['extras'] ?? array() ) );
		$pre    = 'q' . (int) $q['id'] . 'v' . $ver . ':';
		$src    = array();
		foreach ( (array) ( $c['lines'] ?? array() ) as $i => $l ) {
			$src[] = array( $pre . 'l' . $i, $l );
		}
		foreach ( (array) ( $c['packages'] ?? array() ) as $p ) {
			if ( (string) $p['key'] === $option ) {
				foreach ( (array) $p['lines'] as $i => $l ) {
					$src[] = array( $pre . $p['key'] . ':' . $i, $l );
				}
			}
		}
		foreach ( (array) ( $c['extras'] ?? array() ) as $x ) {
			if ( in_array( (string) $x['key'], $extras, true ) ) {
				$src[] = array( $pre . $x['key'], $x );
			}
		}
		$done = array_flip(
			(array) $wpdb->get_col(
				$wpdb->prepare(
					'SELECT l.ref FROM ' . Db::t( 'workorder_lines' ) . ' l JOIN ' . Db::t( 'workorders' ) . " w ON w.id = l.workorder_id
					WHERE w.quote_id = %d AND w.status <> 'cancelled' AND l.done = 1 AND l.ref <> ''",
					(int) $q['id']
				)
			)
		);
		$out = array();
		foreach ( $src as $s ) {
			list( $ref, $l ) = $s;
			if ( isset( $done[ $ref ] ) ) {
				continue;
			}
			$out[] = array(
				'type'        => 'task',
				'item_id'     => absint( $l['item_id'] ?? 0 ) ? absint( $l['item_id'] ) : null,
				'label'       => \Zeplanix\Flow\Core\Str::sub( (string) $l['desc'], 0, 255 ),
				'qty'         => Quotes::qty_canon( Quotes::parse_qty( (string) $l['qty'] ) ? Quotes::parse_qty( (string) $l['qty'] ) : 100 ),
				'unit'        => \Zeplanix\Flow\Core\Str::sub( (string) ( $l['unit'] ?? 'pc' ), 0, 12 ),
				'price_cents' => (int) $l['price'],
				'vat'         => in_array( (int) $l['vat'], Quotes::RATES, true ) ? (int) $l['vat'] : 21,
				'source'      => 'quote',
				'ref'         => $ref,
				'state'       => 'ok',
			);
		}
		return $out;
	}

	/** Regels uit de afspraak (dienst met prijs), als er geen offerte is. */
	private static function appointment_lines( array $a ) {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'appointment_items' ) . ' WHERE appointment_id = %d ORDER BY id ASC', (int) $a['id'] ), ARRAY_A ) as $i ) {
			$item  = $i['item_id'] ? Catalog::get( (int) $i['item_id'] ) : null;
			$party = max( 1, (int) ( $a['party_size'] ?? 1 ) );
			$out[] = array(
				'type'        => 'task',
				'item_id'     => $i['item_id'] ? (int) $i['item_id'] : null,
				'label'       => \Zeplanix\Flow\Core\Str::sub( (string) $i['name'], 0, 255 ),
				'qty'         => (string) $party,
				'unit'        => 'pc',
				'price_cents' => (int) $i['price_cents'],
				'vat'         => $item && in_array( (int) round( (float) $item['vat_rate'] ), Quotes::RATES, true ) ? (int) round( (float) $item['vat_rate'] ) : 21,
				'source'      => 'appointment',
				'ref'         => 'a' . (int) $a['id'] . ':' . (int) $i['id'],
				'state'       => 'ok',
			);
		}
		return $out;
	}

	/**
	 * Mag een afspraak met de hand op "Klaar" of "Niet opgedaagd" (agenda)? Met een open werkbon is "Klaar" verwarrend:
	 * de afspraak staat op klaar terwijl de werkbon openblijft en de klant niets getekend heeft. Afronden van de werkbon
	 * zet de afspraak zelf op klaar. "Niet opgedaagd" kan niet als er al aan de werkbon gewerkt is.
	 *
	 * @param int    $appointment_id Afspraak.
	 * @param string $set            done|no_show.
	 * @return true|\WP_Error
	 */
	public static function appointment_can_close( $appointment_id, $set ) {
		$w = self::for_appointment( (int) $appointment_id );
		if ( ! $w ) {
			return true;
		}
		if ( 'done' === $set && in_array( $w['status'], array( 'planned', 'in_progress' ), true ) ) {
			/* translators: %s: work order number */
			return new \WP_Error( 'workorder_open', sprintf( __( 'Work order %s is still open. Complete the work order: that also marks the appointment as done.', 'zeplanix-flow' ), $w['number'] ), array( 'status' => 409 ) );
		}
		if ( 'no_show' === $set && 'in_progress' === $w['status'] ) {
			/* translators: %s: work order number */
			return new \WP_Error( 'workorder_open', sprintf( __( 'Work has already been registered on work order %s, so the customer was there.', 'zeplanix-flow' ), $w['number'] ), array( 'status' => 409 ) );
		}
		return true;
	}

	/**
	 * Klant niet opgedaagd: een werkbon waar nog niets op staat (status planned) vervalt, zodat ze niet als "open"
	 * blijft hangen in Vandaag. Alles blijft bewaard.
	 *
	 * @param int $appointment_id Afspraak.
	 */
	public static function on_no_show( $appointment_id ) {
		global $wpdb;
		$w = self::for_appointment( (int) $appointment_id );
		if ( ! $w || 'planned' !== $w['status'] ) {
			return;
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'workorders' ) . " SET status = 'cancelled', clock_gmt = NULL, clock_staff = NULL, clock_user = NULL, updated_gmt = %s WHERE id = %d AND status = 'planned'", Db::now(), (int) $w['id'] ) );
		if ( $n ) {
			Util::audit( (int) $w['dossier_id'], 'workorder.cancelled', array( 'reason' => 'no_show' ), 'workorder', (int) $w['id'] );
			Dossiers::after_work( (int) $w['dossier_id'] );
		}
	}

	/* ------------------------------------------------------------------ regels */

	/**
	 * Werkbon naar "Bezig" (eerste handeling) en dossier naar "In uitvoering". Alleen vanuit de verwachte toestand.
	 *
	 * @param array $w Werkbon.
	 */
	private static function touch( array $w ) {
		global $wpdb;
		$now = Db::now();
		$n   = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'workorders' ) . " SET status = 'in_progress', started_gmt = COALESCE(started_gmt, %s), updated_gmt = %s WHERE id = %d AND status = 'planned'", $now, $now, (int) $w['id'] ) );
		if ( $n ) {
			Quotes::stage( (int) $w['dossier_id'], array( 'new', 'quote', 'accepted', 'planned' ), 'in_work' );
			Util::audit( (int) $w['dossier_id'], 'workorder.started', array(), 'workorder', (int) $w['id'] );
		} else {
			$wpdb->update( Db::t( 'workorders' ), array( 'updated_gmt' => $now ), array( 'id' => (int) $w['id'] ) );
		}
	}

	/** Sleutel van een regel uit een formulier (dubbel tikken of opnieuw versturen = dezelfde regel). */
	public static function idem( $workorder_id, $form_key ) {
		$form_key = preg_replace( '/[^A-Za-z0-9-]/', '', (string) $form_key );
		return '' === $form_key ? null : hash( 'sha256', 'wol:' . (int) $workorder_id . ':' . $form_key );
	}

	/**
	 * Regel toevoegen.
	 *
	 * @param int    $workorder_id Werkbon.
	 * @param string $type         task|labour|material|extra.
	 * @param array  $in           label, qty, unit, price, vat, cost, item_id, minutes, staff_id.
	 * @param string $form_key     Unieke sleutel van het formulier (idempotentie).
	 * @return int|\WP_Error Regel-id.
	 */
	public static function add_line( $workorder_id, $type, array $in, $form_key = '' ) {
		global $wpdb;
		$w = self::editable( $workorder_id );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		if ( ! in_array( $type, self::TYPES, true ) ) {
			return new \WP_Error( 'type', 'unknown line type' );
		}
		if ( 'task' === $type && ! Access::can_plan() ) {
			return self::denied();
		}
		$idem = self::idem( (int) $w['id'], $form_key );
		if ( $idem ) {
			$have = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'workorder_lines' ) . ' WHERE idem_key = %s', $idem ) );
			if ( $have ) {
				return $have;
			}
		}
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'workorder_lines' ) . ' WHERE workorder_id = %d', (int) $w['id'] ) ) >= self::MAX_LINES ) {
			return new \WP_Error( 'max', __( 'This work order has reached the maximum number of lines.', 'zeplanix-flow' ) );
		}
		$item  = absint( $in['item_id'] ?? 0 ) ? Catalog::get( absint( $in['item_id'] ) ) : null;
		$label = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_text_field( (string) ( $in['label'] ?? '' ) ) ), 0, 255 );
		if ( '' === $label && $item ) {
			$label = (string) $item['name'];
		}
		$row = array(
			'workorder_id' => (int) $w['id'],
			'type'         => $type,
			'item_id'      => $item ? (int) $item['id'] : null,
			'label'        => $label,
			'qty'          => '1',
			'unit'         => 'pc',
			'minutes'      => 0,
			'price_cents'  => 0,
			'vat'          => 21,
			'cost_cents'   => null,
			'state'        => 'ok',
			'needs_approval' => 0,
			'source'       => 'manual',
			'staff_id'     => null,
			'sort'         => 1000 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'workorder_lines' ) . ' WHERE workorder_id = %d', (int) $w['id'] ) ),
			'idem_key'     => $idem,
			'created_by'   => get_current_user_id() ? get_current_user_id() : null,
			'created_gmt'  => Db::now(),
		);
		$costs = Access::can_see_costs();
		if ( 'labour' === $type ) {
			$min = self::parse_minutes( $in['minutes'] ?? '' );
			if ( ! $min ) {
				return new \WP_Error( 'minutes', __( 'Enter the time worked, for example 1:30.', 'zeplanix-flow' ), array( 'fields' => array( 'minutes' ) ) );
			}
			// "Wie": een medewerker, of 'me' (planner zonder medewerkersrecord: de uren staan op zijn eigen naam).
			$pick  = Access::can_plan() ? (string) ( $in['staff_id'] ?? '' ) : '';
			$staff = 'me' === $pick ? 0 : ( absint( $pick ) ? absint( $pick ) : Access::my_staff_id() );
			if ( ! $staff && 'me' !== $pick ) {
				$staff = (int) $w['staff_id'];
			}
			$s                  = $staff ? Staff::get( $staff ) : null;
			$row['minutes']     = $min;
			$row['qty']         = Quotes::qty_canon( Quotes::div_round( $min * 100, 60 ) );
			$row['unit']        = 'h';
			$row['staff_id']    = $s ? (int) $s['id'] : null;
			$row['label']       = '' !== $label ? $label : ( $s ? (string) $s['name'] : ( get_current_user_id() ? self::user_name( get_current_user_id() ) : __( 'Work', 'zeplanix-flow' ) ) );
			$row['price_cents'] = Access::can_plan() && isset( $in['price'] ) && '' !== trim( (string) $in['price'] ) ? max( 0, Quotes::parse_cents( $in['price'] ) ) : (int) Util::setting( 'hour_rate' );
			$row['cost_cents']  = (int) Util::setting( 'hour_cost' ) ? (int) Util::setting( 'hour_cost' ) : null;
		} else {
			if ( '' === $row['label'] ) {
				return new \WP_Error( 'label', __( 'Describe what it is.', 'zeplanix-flow' ), array( 'fields' => array( 'label' ) ) );
			}
			$qty = Quotes::parse_qty( $in['qty'] ?? '1' );
			if ( ! $qty ) {
				return new \WP_Error( 'qty', __( 'Enter a quantity, for example 2 or 2,5.', 'zeplanix-flow' ), array( 'fields' => array( 'qty' ) ) );
			}
			$unit               = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_text_field( (string) ( $in['unit'] ?? '' ) ) ), 0, 12 );
			$row['qty']         = Quotes::qty_canon( $qty );
			$row['unit']        = '' !== $unit ? $unit : ( $item ? (string) $item['unit'] : 'pc' );
			$price_in           = (string) ( $in['price'] ?? '' );
			$row['price_cents'] = '' !== trim( $price_in ) ? max( 0, min( 1000000000, Quotes::parse_cents( $price_in ) ) ) : ( $item ? (int) $item['price_cents'] : 0 );
			$vat                = isset( $in['vat'] ) && '' !== (string) $in['vat'] ? (int) $in['vat'] : ( $item ? (int) round( (float) $item['vat_rate'] ) : 21 );
			$row['vat']         = in_array( $vat, Quotes::RATES, true ) ? $vat : 21;
			if ( $costs && isset( $in['cost'] ) && '' !== trim( (string) $in['cost'] ) ) {
				$row['cost_cents'] = max( 0, min( 1000000000, Quotes::parse_cents( $in['cost'] ) ) );
			}
			if ( 'extra' === $type ) {
				$row['state']          = 'pending';
				$row['needs_approval'] = 1;
				$row['source']         = 'extra';
			}
		}
		$row = array_filter( $row, static function ( $v ) { return null !== $v; } );
		$ok  = self::insert_ignore( Db::t( 'workorder_lines' ), $row );
		if ( ! $ok ) { // Gelijktijdig dubbel verzoek: de eerste won.
			$have = $idem ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'workorder_lines' ) . ' WHERE idem_key = %s', $idem ) ) : 0;
			return $have ? $have : new \WP_Error( 'db', __( 'The change could not be saved. Nothing was changed.', 'zeplanix-flow' ) );
		}
		$id = (int) $wpdb->insert_id;
		self::touch( $w );
		Util::audit( (int) $w['dossier_id'], 'workorder.line_added', array( 'type' => $type, 'label' => $row['label'] ), 'workorder', (int) $w['id'] );
		return $id;
	}

	/** INSERT IGNORE met gewone kolom => waarde. */
	private static function insert_ignore( $table, array $row ) {
		global $wpdb;
		$cols = implode( ', ', array_keys( $row ) );
		$ph   = implode( ', ', array_map( static function ( $v ) { return is_int( $v ) ? '%d' : '%s'; }, $row ) );
		return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} ({$cols}) VALUES ({$ph})", array_values( $row ) ) );
	}

	/**
	 * Werk afvinken of terugzetten.
	 *
	 * @param int  $line_id Regel.
	 * @param bool $done    Klaar?
	 * @return true|\WP_Error
	 */
	public static function set_done( $line_id, $done ) {
		global $wpdb;
		$l = self::line( $line_id );
		if ( ! $l || 'task' !== $l['type'] ) {
			return new \WP_Error( 'line', __( 'Line not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$w = self::editable( (int) $l['workorder_id'] );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		// Twee open werkbonnen voor dezelfde offerte hebben dezelfde offerteregels. Wie eerst afvinkt, wint; anders wordt
		// hetzelfde werk twee keer gefactureerd. Vergrendeling per offerte, want controle en schrijven moeten samen.
		$lock = false;
		if ( $done && $w['quote_id'] && 'quote' === $l['source'] && '' !== (string) $l['ref'] ) {
			$lock = Lock::acquire( 'wo-quote-' . (int) $w['quote_id'] );
			if ( ! $lock ) {
				return new \WP_Error( 'busy', __( 'Someone else is changing this work at the same moment. Please try again.', 'zeplanix-flow' ), array( 'status' => 409 ) );
			}
			$other = self::done_elsewhere( $w );
			if ( isset( $other[ (string) $l['ref'] ] ) ) {
				Lock::release( $lock );
				/* translators: %s: work order number */
				return new \WP_Error( 'elsewhere', sprintf( __( 'This work is already ticked off on work order %s.', 'zeplanix-flow' ), $other[ (string) $l['ref'] ] ), array( 'status' => 409 ) );
			}
		}
		$wpdb->update( Db::t( 'workorder_lines' ), array( 'done' => $done ? 1 : 0, 'staff_id' => $done && Access::my_staff_id() ? Access::my_staff_id() : null, 'updated_gmt' => Db::now() ), array( 'id' => (int) $l['id'] ) );
		Lock::release( $lock );
		self::touch( $w );
		return true;
	}

	/**
	 * Offerteregels die al afgevinkt zijn op een andere (niet geannuleerde) werkbon voor dezelfde offerte.
	 *
	 * @param array $w Werkbon.
	 * @return array<string,string> ref => nummer van die werkbon.
	 */
	public static function done_elsewhere( array $w ) {
		global $wpdb;
		if ( ! (int) $w['quote_id'] ) {
			return array();
		}
		$out = array();
		foreach ( (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.ref, x.number FROM ' . Db::t( 'workorder_lines' ) . ' l JOIN ' . Db::t( 'workorders' ) . " x ON x.id = l.workorder_id
				WHERE x.quote_id = %d AND x.id <> %d AND x.status <> 'cancelled' AND l.type = 'task' AND l.done = 1 AND l.ref <> '' ORDER BY x.id ASC",
				(int) $w['quote_id'],
				(int) $w['id']
			),
			ARRAY_A
		) as $r ) {
			if ( ! isset( $out[ (string) $r['ref'] ] ) ) {
				$out[ (string) $r['ref'] ] = (string) $r['number'];
			}
		}
		return $out;
	}

	/** Naam van een WordPress-gebruiker voor een urenregel. */
	public static function user_name( $user_id ) {
		$u = $user_id ? get_userdata( (int) $user_id ) : null;
		if ( ! $u ) {
			return __( 'Work', 'zeplanix-flow' );
		}
		$n = trim( (string) $u->display_name );
		return \Zeplanix\Flow\Core\Str::sub( '' !== $n ? $n : (string) $u->user_login, 0, 255 );
	}

	/**
	 * Mag de huidige gebruiker deze regel wijzigen of verwijderen? Zelfde regel voor beide.
	 * Werk uit de offerte: alleen de planner. Medewerker: alleen wat hij zelf toevoegde. Beslist meerwerk: niemand.
	 *
	 * @return true|\WP_Error
	 */
	private static function line_rights( array $l ) {
		if ( in_array( $l['state'], array( 'accepted', 'declined' ), true ) ) {
			return new \WP_Error( 'approved', __( 'The customer already decided on this extra work. It stays on the work order.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		if ( ! Access::can_plan() && ( 'task' === $l['type'] || (int) $l['created_by'] !== get_current_user_id() ) ) {
			return self::denied();
		}
		return true;
	}

	/** Velden van een regel die een wijziging kan raken (voor de vingerafdruk "wat zag je"). */
	private static function line_fields( array $l ) {
		return array(
			'label'       => (string) $l['label'],
			'qty'         => Quotes::qty_canon( Quotes::parse_qty( (string) $l['qty'] ) ), // MySQL geeft "6.00", SQLite "6".
			'unit'        => (string) $l['unit'],
			'minutes'     => (int) $l['minutes'],
			'price_cents' => (int) $l['price_cents'],
			'vat'         => (int) $l['vat'],
			'cost_cents'  => null === $l['cost_cents'] ? null : (int) $l['cost_cents'],
			'staff_id'    => null === $l['staff_id'] ? null : (int) $l['staff_id'],
		);
	}

	/** Vingerafdruk van een regel zoals ze op het scherm stond (verborgen veld in het wijzigformulier). */
	public static function line_stamp( array $l ) {
		return substr( hash( 'sha256', (string) wp_json_encode( self::line_fields( $l ) ) ), 0, 20 );
	}

	/**
	 * Regel wijzigen. Werk (planner): omschrijving, aantal, eenheid, prijs, btw, ook de prijs van een offerteregel.
	 * Uren: tijd (en voor de planner wie en tarief). Materiaal en wachtend meerwerk: omschrijving, aantal, eenheid, prijs,
	 * btw, kostprijs (alleen met recht op kosten). Goedgekeurd of geweigerd meerwerk blijft zoals de klant het zag.
	 * Iemand wijzigde intussen dezelfde regel → geweigerd ('stale'); hetzelfde formulier twee keer = één wijziging.
	 *
	 * @param int   $line_id Regel.
	 * @param array $in      Velden + stamp.
	 * @return true|\WP_Error
	 */
	public static function update_line( $line_id, array $in ) {
		global $wpdb;
		$l = self::line( $line_id );
		if ( ! $l ) {
			return new \WP_Error( 'line', __( 'Line not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$w = self::editable( (int) $l['workorder_id'] );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		$ok = self::line_rights( $l );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$plan  = Access::can_plan();
		$costs = Access::can_see_costs();
		$old   = self::line_fields( $l );
		$new   = $old;
		if ( 'labour' === $l['type'] ) {
			$min = self::parse_minutes( $in['minutes'] ?? '' );
			if ( ! $min ) {
				return new \WP_Error( 'minutes', __( 'Enter the time worked, for example 1:30.', 'zeplanix-flow' ), array( 'fields' => array( 'minutes' ) ) );
			}
			$new['minutes'] = $min;
			$new['qty']     = Quotes::qty_canon( Quotes::div_round( $min * 100, 60 ) );
			if ( $plan && isset( $in['price'] ) && '' !== trim( (string) $in['price'] ) ) {
				$new['price_cents'] = max( 0, min( 1000000000, Quotes::parse_cents( $in['price'] ) ) );
			}
			if ( $plan && isset( $in['staff_id'] ) && absint( $in['staff_id'] ) && absint( $in['staff_id'] ) !== (int) $old['staff_id'] ) {
				$s = Staff::get( absint( $in['staff_id'] ) );
				if ( $s ) {
					$new['staff_id'] = (int) $s['id'];
					$new['label']    = (string) $s['name'];
				}
			}
		} else {
			$label = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_text_field( (string) ( $in['label'] ?? $old['label'] ) ) ), 0, 255 );
			if ( '' === $label ) {
				return new \WP_Error( 'label', __( 'Describe what it is.', 'zeplanix-flow' ), array( 'fields' => array( 'label' ) ) );
			}
			$qty = Quotes::parse_qty( $in['qty'] ?? $old['qty'] );
			if ( ! $qty ) {
				return new \WP_Error( 'qty', __( 'Enter a quantity, for example 2 or 2,5.', 'zeplanix-flow' ), array( 'fields' => array( 'qty' ) ) );
			}
			$unit         = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_text_field( (string) ( $in['unit'] ?? '' ) ) ), 0, 12 );
			$new['label'] = $label;
			$new['qty']   = Quotes::qty_canon( $qty );
			$new['unit']  = '' !== $unit ? $unit : $old['unit'];
			if ( isset( $in['price'] ) && '' !== trim( (string) $in['price'] ) ) {
				$new['price_cents'] = max( 0, min( 1000000000, Quotes::parse_cents( $in['price'] ) ) );
			}
			if ( isset( $in['vat'] ) && '' !== (string) $in['vat'] ) {
				$vat        = (int) $in['vat'];
				$new['vat'] = in_array( $vat, Quotes::RATES, true ) ? $vat : $old['vat'];
			}
			if ( $costs && 'task' !== $l['type'] && isset( $in['cost'] ) ) {
				$new['cost_cents'] = '' === trim( (string) $in['cost'] ) ? null : max( 0, min( 1000000000, Quotes::parse_cents( $in['cost'] ) ) );
			}
		}
		if ( $new === $old ) {
			return true; // Niets veranderd (of hetzelfde formulier opnieuw verstuurd).
		}
		$stamp = (string) ( $in['stamp'] ?? '' );
		if ( '' !== $stamp && ! hash_equals( self::line_stamp( $l ), $stamp ) ) {
			return new \WP_Error( 'stale', __( 'Someone else changed this line in the meantime. Check it and try again.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		// Vergelijken-en-schrijven: alleen als de regel nog precies is zoals we ze lazen.
		$set   = array();
		$args  = array();
		foreach ( $new as $k => $v ) {
			if ( $v === $old[ $k ] ) {
				continue;
			}
			if ( null === $v ) {
				$set[] = "{$k} = NULL";
			} else {
				$set[]  = is_int( $v ) ? "{$k} = %d" : "{$k} = %s";
				$args[] = $v;
			}
		}
		$set[]  = 'updated_gmt = %s';
		$args[] = Db::now();
		$where  = array( 'id = %d' );
		$args[] = (int) $l['id'];
		foreach ( $old as $k => $v ) {
			if ( null === $v ) {
				$where[] = "{$k} IS NULL";
			} else {
				$where[] = is_int( $v ) ? "{$k} = %d" : "{$k} = %s";
				$args[]  = $v;
			}
		}
		$where[] = "state IN ('ok','pending')";
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'workorder_lines' ) . ' SET ' . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $where ), $args ) );
		if ( 1 !== $n ) {
			$now = self::line( (int) $l['id'] );
			if ( $now && self::line_fields( $now ) === $new ) {
				return true; // Een gelijktijdig zelfde verzoek won.
			}
			return new \WP_Error( 'stale', __( 'Someone else changed this line in the meantime. Check it and try again.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$diff = array();
		foreach ( $new as $k => $v ) {
			if ( $v !== $old[ $k ] && 'staff_id' !== $k ) {
				$diff[ $k ] = array( $old[ $k ], $v );
			}
		}
		self::touch( $w );
		Util::audit( (int) $w['dossier_id'], 'workorder.line_changed', array( 'type' => $l['type'], 'label' => $new['label'], 'from_quote' => 'quote' === $l['source'], 'changes' => $diff ), 'workorder', (int) $w['id'] );
		return true;
	}

	/**
	 * Regel verwijderen. Goedgekeurd meerwerk blijft altijd (bewijs). Werk uit de offerte: alleen de planner.
	 * Een medewerker verwijdert alleen wat hij zelf toevoegde.
	 *
	 * @param int $line_id Regel.
	 * @return true|\WP_Error
	 */
	public static function delete_line( $line_id ) {
		global $wpdb;
		$l = self::line( $line_id );
		if ( ! $l ) {
			return new \WP_Error( 'line', __( 'Line not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$w = self::editable( (int) $l['workorder_id'] );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		$ok = self::line_rights( $l );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		// Voorwaarde: nog steeds niet beslist (een gelijktijdig akkoord wint).
		$n = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Db::t( 'workorder_lines' ) . " WHERE id = %d AND state IN ('ok','pending')", (int) $l['id'] ) );
		if ( ! $n ) {
			return new \WP_Error( 'approved', __( 'The customer already decided on this extra work. It stays on the work order.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		Util::audit( (int) $w['dossier_id'], 'workorder.line_removed', array( 'type' => $l['type'], 'label' => $l['label'] ), 'workorder', (int) $w['id'] );
		return true;
	}

	/**
	 * Notities: vaststellingen en vervolg (iedereen die mag wijzigen), omschrijving (planner).
	 *
	 * @param int   $workorder_id Werkbon.
	 * @param array $in           findings, followup, description.
	 * @return true|\WP_Error
	 */
	public static function save_notes( $workorder_id, array $in ) {
		global $wpdb;
		$w = self::editable( $workorder_id );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		$row = array( 'updated_gmt' => Db::now() );
		foreach ( array( 'findings', 'followup' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$row[ $k ] = \Zeplanix\Flow\Core\Str::sub( sanitize_textarea_field( (string) $in[ $k ] ), 0, 8000 );
			}
		}
		if ( Access::can_plan() && isset( $in['description'] ) ) {
			$row['description'] = \Zeplanix\Flow\Core\Str::sub( sanitize_textarea_field( (string) $in['description'] ), 0, 8000 );
		}
		$wpdb->update( Db::t( 'workorders' ), $row, array( 'id' => (int) $w['id'] ) );
		if ( '' !== trim( (string) ( $row['findings'] ?? '' ) . (string) ( $row['followup'] ?? '' ) ) ) {
			self::touch( $w );
		}
		return true;
	}

	/**
	 * Toewijzen aan een medewerker (planner).
	 *
	 * @return true|\WP_Error
	 */
	public static function assign( $workorder_id, $staff_id ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$w = self::editable( $workorder_id );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		$s = $staff_id ? Staff::get( (int) $staff_id ) : null;
		if ( $staff_id && ( ! $s || 'active' !== $s['status'] ) ) {
			return new \WP_Error( 'staff', __( 'Team member not found.', 'zeplanix-flow' ) );
		}
		$wpdb->update( Db::t( 'workorders' ), array( 'staff_id' => $s ? (int) $s['id'] : null, 'updated_gmt' => Db::now() ), array( 'id' => (int) $w['id'] ) );
		Util::audit( (int) $w['dossier_id'], 'workorder.assigned', array( 'staff' => $s ? $s['name'] : '' ), 'workorder', (int) $w['id'] );
		return true;
	}

	/**
	 * Foto's of pdf's toevoegen (beschermde opslag, nooit publiek).
	 *
	 * @param int   $workorder_id Werkbon.
	 * @param array $files        Lijst van $_FILES-elementen (name, type, tmp_name, error, size).
	 * @param bool  $uploaded     Echte HTTP-upload.
	 * @param bool  $in_pdf       Foto's ook in de werkbon-pdf voor de klant (attachments.visible_client).
	 * @return array|\WP_Error [ added, errors[] ]
	 */
	public static function add_photos( $workorder_id, array $files, $uploaded = true, $in_pdf = false ) {
		global $wpdb;
		$w = self::editable( $workorder_id );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		$max    = max( 1, (int) Util::setting( 'max_files' ) );
		$added  = 0;
		$errors = array();
		foreach ( array_slice( $files, 0, $max ) as $f ) {
			if ( empty( $f['tmp_name'] ) && empty( $f['name'] ) ) {
				continue;
			}
			$st = Files::store( $f, (int) $w['dossier_id'], $uploaded );
			if ( is_wp_error( $st ) ) {
				$errors[] = $st->get_error_message();
				continue;
			}
			$wpdb->insert(
				Db::t( 'attachments' ),
				array(
					'dossier_id'     => (int) $w['dossier_id'],
					'owner_type'     => 'workorder',
					'owner_id'       => (int) $w['id'],
					'kind'           => $st['kind'],
					'file'           => $st['file'],
					'name'           => $st['name'],
					'mime'           => $st['mime'],
					'bytes'          => $st['bytes'],
					'sha256'         => $st['sha256'],
					'visible_client' => $in_pdf && 'photo' === $st['kind'] ? 1 : 0,
					'created_by'     => 'staff',
					'created_gmt'    => Db::now(),
				)
			);
			++$added;
		}
		if ( count( $files ) > $max ) {
			/* translators: %d: maximum number of files */
			$errors[] = sprintf( __( 'At most %d files at once.', 'zeplanix-flow' ), $max );
		}
		if ( $added ) {
			self::touch( $w );
			Util::audit( (int) $w['dossier_id'], 'workorder.photos', array( 'count' => $added ), 'workorder', (int) $w['id'] );
		}
		return array( 'added' => $added, 'errors' => array_values( array_unique( $errors ) ) );
	}

	/**
	 * Foto wel of niet in de werkbon-pdf voor de klant. Alleen zolang de werkbon open is: een afgeronde versie ligt vast.
	 *
	 * @param int  $attachment_id Bijlage van een werkbon.
	 * @param bool $on            In de pdf.
	 * @return true|\WP_Error
	 */
	public static function set_photo_pdf( $attachment_id, $on ) {
		global $wpdb;
		$f = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'attachments' ) . " WHERE id = %d AND owner_type = 'workorder'", (int) $attachment_id ), ARRAY_A );
		if ( ! $f || 'photo' !== $f['kind'] ) {
			return new \WP_Error( 'photo', __( 'Photo not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$w = self::editable( (int) $f['owner_id'] );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'attachments' ) . ' SET visible_client = %d WHERE id = %d AND visible_client = %d', $on ? 1 : 0, (int) $f['id'], $on ? 0 : 1 ) );
		if ( $n ) {
			Util::audit( (int) $w['dossier_id'], $on ? 'workorder.photo_in_pdf' : 'workorder.photo_not_in_pdf', array(), 'workorder', (int) $w['id'] );
		}
		return true;
	}

	/* ------------------------------------------------------------------ klok */

	/**
	 * Klok starten. Eén klok per werkbon.
	 *
	 * @return true|\WP_Error
	 */
	public static function clock_start( $workorder_id ) {
		global $wpdb;
		$w = self::editable( $workorder_id );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		// De klok meet wie op de knop drukt. Zonder medewerkersrecord (bv. de eigenaar) telt de WordPress-gebruiker, niet de
		// toegewezen medewerker: anders krijgt die de uren van een ander, of de regel blijft zonder naam.
		$me    = Access::my_staff_id();
		$user  = get_current_user_id();
		$staff = $me ? $me : ( $user ? 0 : (int) $w['staff_id'] );
		$n     = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'workorders' ) . " SET clock_gmt = %s, clock_staff = " . ( $staff ? '%d' : 'NULL' ) . ", clock_user = " . ( $user ? '%d' : 'NULL' ) . " WHERE id = %d AND clock_gmt IS NULL AND status IN ('planned','in_progress')", array_values( array_filter( array( Db::now(), $staff ? $staff : null, $user ? $user : null, (int) $w['id'] ), static function ( $v ) { return null !== $v; } ) ) ) );
		if ( $n ) {
			self::touch( $w );
		}
		return true; // Liep de klok al, dan blijft ze gewoon lopen.
	}

	/**
	 * Klok stoppen: de verlopen tijd wordt één urenregel. Twee keer stoppen geeft één regel.
	 *
	 * @return int|\WP_Error Regel-id (0 als de klok niet liep).
	 */
	public static function clock_stop( $workorder_id ) {
		global $wpdb;
		$w = self::editable( $workorder_id );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		if ( ! $w['clock_gmt'] ) {
			return 0;
		}
		$since = (string) $w['clock_gmt'];
		$secs  = max( 0, time() - (int) strtotime( $since . ' UTC' ) );
		$min   = max( 1, (int) ceil( $secs / 60 ) );
		$cap   = $min > self::MAX_CLOCK_MIN;
		$min   = min( $min, self::MAX_CLOCK_MIN );
		$cuser = (int) ( $w['clock_user'] ?? 0 );
		// Klok van vóór 0.11.0 (geen clock_user): zoals vroeger de toegewezen medewerker.
		$staff = (int) $w['clock_staff'] ? (int) $w['clock_staff'] : ( $cuser ? 0 : (int) $w['staff_id'] );
		$s     = $staff ? Staff::get( $staff ) : null;
		$who   = $s ? (string) $s['name'] : ( $cuser ? self::user_name( $cuser ) : __( 'Work', 'zeplanix-flow' ) );
		$idem  = hash( 'sha256', 'clock:' . (int) $w['id'] . ':' . $since );
		$res   = Db::tx(
			function () use ( $wpdb, $w, $since, $min, $s, $who, $idem ) {
				$upd = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'workorders' ) . ' SET clock_gmt = NULL, clock_staff = NULL, clock_user = NULL, updated_gmt = %s WHERE id = %d AND clock_gmt = %s', Db::now(), (int) $w['id'], $since ) );
				if ( 1 !== $upd ) {
					return 0; // Al gestopt door een ander verzoek.
				}
				$row = array(
					'workorder_id' => (int) $w['id'],
					'type'         => 'labour',
					'label'        => $who,
					'qty'          => Quotes::qty_canon( Quotes::div_round( $min * 100, 60 ) ),
					'unit'         => 'h',
					'minutes'      => $min,
					'price_cents'  => (int) Util::setting( 'hour_rate' ),
					'vat'          => 21,
					'state'        => 'ok',
					'source'       => 'clock',
					'sort'         => 1000 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'workorder_lines' ) . ' WHERE workorder_id = %d', (int) $w['id'] ) ),
					'idem_key'     => $idem,
					'created_gmt'  => Db::now(),
				);
				if ( $s ) {
					$row['staff_id'] = (int) $s['id'];
				}
				if ( get_current_user_id() ) {
					$row['created_by'] = get_current_user_id();
				}
				if ( (int) Util::setting( 'hour_cost' ) ) {
					$row['cost_cents'] = (int) Util::setting( 'hour_cost' );
				}
				if ( ! $wpdb->insert( Db::t( 'workorder_lines' ), $row ) ) {
					return new \WP_Error( 'line', 'line insert failed' );
				}
				return (int) $wpdb->insert_id;
			}
		);
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'db', __( 'The change could not be saved. Nothing was changed.', 'zeplanix-flow' ) );
		}
		if ( $res ) {
			Util::audit( (int) $w['dossier_id'], 'workorder.clock', array( 'minutes' => $min, 'capped' => $cap ), 'workorder', (int) $w['id'] );
		}
		return (int) $res;
	}

	/* ------------------------------------------------------------------ meerwerk */

	/**
	 * Huidig meerwerkvoorstel: alle openstaande meerwerkregels, vaste inhoud en vingerafdruk.
	 *
	 * @param int $workorder_id Werkbon.
	 * @return array [ ids, lines, totals, sha ]
	 */
	public static function proposal( $workorder_id ) {
		$lines = array();
		$ids   = array();
		$calc  = array();
		foreach ( self::lines( $workorder_id ) as $l ) {
			if ( 'extra' !== $l['type'] || 'pending' !== $l['state'] ) {
				continue;
			}
			$ids[]   = (int) $l['id'];
			$lines[] = array(
				'id'    => (int) $l['id'],
				'desc'  => (string) $l['label'],
				'qty'   => Quotes::qty_canon( Quotes::parse_qty( (string) $l['qty'] ) ),
				'unit'  => (string) $l['unit'],
				'price' => (int) $l['price_cents'],
				'vat'   => (int) $l['vat'],
				'total' => self::line_total( $l ),
			);
			$calc[]  = array( 'total' => self::line_total( $l ), 'vat' => (int) $l['vat'] );
		}
		return array(
			'ids'    => $ids,
			'lines'  => $lines,
			'totals' => Quotes::totals( $calc ),
			'sha'    => $ids ? hash( 'sha256', 'wo:' . (int) $workorder_id . '|' . Quotes::canonical( $lines ) ) : '',
		);
	}

	/**
	 * Beslissing van de klant over het meerwerkvoorstel. Idempotent; een gewijzigd voorstel wordt geweigerd.
	 *
	 * @param int    $workorder_id Werkbon.
	 * @param string $sha          Vingerafdruk van het voorstel dat de klant zag.
	 * @param string $decision     accepted|declined.
	 * @param array  $in           name, signature (streken), reason.
	 * @param string $via          onsite (op de gsm van de medewerker; schrijfrecht nodig) of link (klantlink, al gecontroleerd).
	 * @return array|\WP_Error [ approval_id, repeated ]
	 */
	public static function decide_extras( $workorder_id, $sha, $decision, array $in, $via = 'onsite' ) {
		global $wpdb;
		$via = 'link' === $via ? 'link' : 'onsite';
		$w   = 'onsite' === $via ? self::editable( $workorder_id ) : self::get( $workorder_id );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		if ( ! $w ) {
			return self::err( 'workorder', __( 'This link is no longer valid.', 'zeplanix-flow' ), array(), 404 );
		}
		$decision = 'declined' === $decision ? 'declined' : 'accepted';
		$sha      = (string) $sha;
		$prop     = self::proposal( (int) $w['id'] );
		if ( ! $prop['ids'] || ! hash_equals( $prop['sha'], $sha ) ) {
			// Dubbelklik: dezelfde beslissing over hetzelfde voorstel bestaat al → gewoon gelukt.
			$prev = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'approvals' ) . " WHERE subject_type = 'workorder' AND subject_id = %d AND sha256 = %s ORDER BY id ASC LIMIT 1", (int) $w['id'], $sha ), ARRAY_A );
			if ( $prev && '' !== $sha ) {
				if ( $prev['decision'] === $decision ) {
					return array( 'approval_id' => (int) $prev['id'], 'repeated' => true );
				}
				return self::err( 'decided', __( 'A decision was already recorded for this extra work.', 'zeplanix-flow' ), array(), 409 );
			}
			if ( ! $prop['ids'] ) {
				return self::err( 'none', __( 'There is no extra work waiting for approval.', 'zeplanix-flow' ), array(), 409 );
			}
			return self::err( 'stale', __( 'The extra work was changed in the meantime. Please review it again before you decide.', 'zeplanix-flow' ), array(), 409 );
		}
		if ( ! in_array( $w['status'], array( 'planned', 'in_progress' ), true ) ) {
			return self::err( 'closed', __( 'This work order is completed. Ask the planner to reopen it.', 'zeplanix-flow' ), array(), 409 );
		}
		$name    = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) ), 0, 190 );
		$svg     = '';
		$comment = '';
		if ( 'accepted' === $decision ) {
			if ( \Zeplanix\Flow\Core\Str::len( $name ) < 2 ) {
				return self::err( 'name', __( 'Type your full name.', 'zeplanix-flow' ), array( 'name' ) );
			}
			$svg = Quotes::signature_svg( $in['signature'] ?? '' );
			if ( is_wp_error( $svg ) ) {
				return $svg;
			}
		} else {
			$comment = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_textarea_field( (string) ( $in['reason'] ?? '' ) ) ), 0, 2000 );
		}
		$round   = (int) $w['extra_round'] + 1;
		$details = array(
			'via'    => $via,
			'lines'  => $prop['lines'],
			'totals' => $prop['totals'],
		);
		$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
		$now = Db::now();
		$res = Db::tx(
			function () use ( $wpdb, $w, $round, $prop, $decision, $via, $name, $svg, $comment, $ua, $details, $now ) {
				$ins = $wpdb->query(
					$wpdb->prepare(
						'INSERT IGNORE INTO ' . Db::t( 'approvals' ) . ' (dossier_id, subject_type, subject_id, version, sha256, decision, choice, signer_name, signature, comment, ip_hash, user_agent, details, total_cents, idem_key, created_gmt) VALUES (%d, %s, %d, %d, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s)',
						(int) $w['dossier_id'],
						'workorder',
						(int) $w['id'],
						$round,
						$prop['sha'],
						$decision,
						$via,
						$name,
						(string) $svg,
						$comment,
						Util::ip_hash(),
						$ua,
						(string) wp_json_encode( $details ),
						(int) $prop['totals']['incl'],
						hash( 'sha256', 'workorder:' . (int) $w['id'] . ':r' . $round ),
						$now
					)
				);
				if ( 1 !== (int) $ins ) {
					return 'duplicate';
				}
				$aid = (int) $wpdb->insert_id;
				if ( 1 !== (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'workorders' ) . ' SET extra_round = %d, updated_gmt = %s WHERE id = %d AND extra_round = %d', $round, $now, (int) $w['id'], $round - 1 ) ) ) {
					return new \WP_Error( 'race', 'round changed' );
				}
				$in  = implode( ',', array_map( 'intval', $prop['ids'] ) );
				$upd = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'workorder_lines' ) . " SET state = %s, approval_id = %d, updated_gmt = %s WHERE workorder_id = %d AND state = 'pending' AND id IN ({$in})", $decision, $aid, $now, (int) $w['id'] ) );
				if ( count( $prop['ids'] ) !== $upd ) {
					return new \WP_Error( 'stale', 'lines changed' ); // Een regel werd intussen verwijderd: alles terug.
				}
				return $aid;
			}
		);
		if ( 'duplicate' === $res || is_wp_error( $res ) ) {
			$prev = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'approvals' ) . " WHERE subject_type = 'workorder' AND subject_id = %d AND sha256 = %s ORDER BY id ASC LIMIT 1", (int) $w['id'], $prop['sha'] ), ARRAY_A );
			if ( $prev && $prev['decision'] === $decision ) {
				return array( 'approval_id' => (int) $prev['id'], 'repeated' => true );
			}
			return self::err( 'stale', __( 'The extra work was changed in the meantime. Please review it again before you decide.', 'zeplanix-flow' ), array(), 409 );
		}
		$data = array( 'round' => $round, 'via' => $via, 'total' => (int) $prop['totals']['incl'], 'sha256' => $prop['sha'] );
		if ( 'link' === $via ) {
			$data['_actor'] = 'client';
		}
		Util::audit( (int) $w['dossier_id'], 'accepted' === $decision ? 'workorder.extra_accepted' : 'workorder.extra_declined', $data, 'workorder', (int) $w['id'] );
		self::mail_extra_decided( self::get( (int) $w['id'] ), (int) $res );
		return array( 'approval_id' => (int) $res, 'repeated' => false );
	}

	/**
	 * Meerwerkvoorstel per mail naar de klant (geheime link). Eén mail per voorstel.
	 *
	 * @return array|\WP_Error [ mail, url ]
	 */
	public static function send_extras_link( $workorder_id ) {
		$w = self::editable( $workorder_id );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		$prop = self::proposal( (int) $w['id'] );
		if ( ! $prop['ids'] ) {
			return new \WP_Error( 'none', __( 'There is no extra work waiting for approval.', 'zeplanix-flow' ) );
		}
		$token = self::ensure_token( (int) $w['id'] );
		$d     = Dossiers::get( (int) $w['dossier_id'] );
		$url   = self::url( $token );
		if ( ! $d || ! is_email( (string) $d['email'] ) ) {
			return array( 'mail' => 'invalid', 'url' => $url );
		}
		$html  = '<p>' . esc_html( self::hello( $d ) ) . '</p>';
		$html .= '<p>' . esc_html( sprintf( /* translators: %s: work order number */ __( 'During the work (%s) we found extra work that needs your approval before we do it.', 'zeplanix-flow' ), $w['number'] ) ) . '</p>';
		$html .= '<ul>';
		foreach ( $prop['lines'] as $l ) {
			$html .= '<li>' . esc_html( $l['desc'] . ' · ' . Quotes::money( $l['total'] ) . ' ' . __( 'excl. VAT', 'zeplanix-flow' ) ) . '</li>';
		}
		$html .= '<li><strong>' . esc_html( sprintf( /* translators: %s: amount */ __( 'Total incl. VAT: %s', 'zeplanix-flow' ), Quotes::money( (int) $prop['totals']['incl'] ) ) ) . '</strong></li></ul>';
		$html .= self::button( $url, __( 'View and approve the extra work', 'zeplanix-flow' ) );
		/* translators: %s: work order number */
		$mail = Mailer::once( 'wo_extra_link:' . (int) $w['id'] . ':' . $prop['sha'], (int) $w['dossier_id'], 'workorder_extra', (string) $d['email'], sprintf( __( 'Extra work for your approval (%s)', 'zeplanix-flow' ), $w['number'] ), $html );
		Util::audit( (int) $w['dossier_id'], 'workorder.extra_link', array( 'mail' => $mail ), 'workorder', (int) $w['id'] );
		return array( 'mail' => $mail, 'url' => $url );
	}

	/* ------------------------------------------------------------------ klantlink */

	/** Token van de klantlink ('' als er nog geen is). */
	public static function token( array $w ) {
		return Crypto::open( (string) $w['token_enc'] );
	}

	/** Klantlink maken als ze nog niet bestaat. */
	public static function ensure_token( $workorder_id ) {
		global $wpdb;
		$w = self::get( $workorder_id );
		if ( ! $w ) {
			return '';
		}
		$t = self::token( $w );
		if ( '' !== $t ) {
			return $t;
		}
		$t = Util::token();
		$wpdb->update( Db::t( 'workorders' ), array( 'token_hash' => hash( 'sha256', $t ), 'token_enc' => Crypto::seal( $t ) ), array( 'id' => (int) $w['id'] ) );
		return $t;
	}

	/** Werkbon bij een klantlink. */
	public static function by_token( $token ) {
		global $wpdb;
		$token = (string) $token;
		if ( ! preg_match( '/^[A-Za-z0-9_-]{20,80}$/', $token ) ) {
			return null;
		}
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'workorders' ) . ' WHERE token_hash = %s', hash( 'sha256', $token ) ) );
		return $id ? self::get( $id ) : null;
	}

	/** Klantpagina (eigen eenvoudige pagina, geen WordPress-pagina nodig). */
	public static function url( $token ) {
		return \Zeplanix\Flow\Front\Router::url( 'workorder', $token );
	}

	/** Pdf voor de klant. */
	public static function pdf_url( $token, $version ) {
		return \Zeplanix\Flow\Front\Router::url( 'workorder-pdf', $token, array( \Zeplanix\Flow\Front\Router::VER => (int) $version ) );
	}

	/* ------------------------------------------------------------------ afronden */

	/**
	 * Afronden: de klant tekent "voor akkoord uitgevoerd" (of is niet aanwezig), de werkbon wordt bevroren met pdf.
	 *
	 * @param int   $workorder_id Werkbon.
	 * @param array $in           name, signature, absent.
	 * @return array|\WP_Error [ version, document_id, mail ]
	 */
	public static function complete( $workorder_id, array $in ) {
		global $wpdb;
		$w = self::editable( $workorder_id );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		if ( self::proposal( (int) $w['id'] )['ids'] ) {
			return self::err( 'pending', __( 'There is still extra work waiting for the customer. Let the customer decide first, or remove those lines.', 'zeplanix-flow' ), array(), 409 );
		}
		if ( $w['clock_gmt'] ) {
			$stop = self::clock_stop( (int) $w['id'] );
			if ( is_wp_error( $stop ) ) {
				return $stop;
			}
		}
		$absent = ! empty( $in['absent'] );
		$name   = '';
		$svg    = '';
		if ( ! $absent ) {
			$name = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) ), 0, 190 );
			if ( \Zeplanix\Flow\Core\Str::len( $name ) < 2 ) {
				return self::err( 'name', __( 'Let the customer type their name, or tick that the customer is not present.', 'zeplanix-flow' ), array( 'name' ) );
			}
			$svg = Quotes::signature_svg( $in['signature'] ?? '' );
			if ( is_wp_error( $svg ) ) {
				return $svg;
			}
		}
		$w       = self::get( (int) $w['id'] ); // Na het stoppen van de klok.
		$old     = (int) $w['version'];
		$version = $old + 1;
		$now     = Db::now();
		$content = self::snapshot( $w, $version, $now, $absent ? null : array( 'name' => $name, 'signature' => $svg, 'time' => $now ) );
		$json    = Quotes::canonical( $content );
		$sha     = hash( 'sha256', $json );
		$ua      = isset( $_SERVER['HTTP_USER_AGENT'] ) ? \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
		$res     = Db::tx(
			function () use ( $wpdb, $w, $old, $version, $now, $absent, $name, $svg, $sha, $ua, $content ) {
				$upd = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'workorders' ) . " SET status = 'done', version = %d, finished_gmt = %s, clock_gmt = NULL, clock_staff = NULL, clock_user = NULL, updated_gmt = %s WHERE id = %d AND version = %d AND status IN ('planned','in_progress')", $version, $now, $now, (int) $w['id'], $old ) );
				if ( 1 !== $upd ) {
					return new \WP_Error( 'race', 'workorder changed' );
				}
				if ( ! $absent ) {
					$ins = $wpdb->insert(
						Db::t( 'approvals' ),
						array(
							'dossier_id'   => (int) $w['dossier_id'],
							'subject_type' => 'wo_done',
							'subject_id'   => (int) $w['id'],
							'version'      => $version,
							'sha256'       => $sha,
							'decision'     => 'signed',
							'choice'       => 'onsite',
							'signer_name'  => $name,
							'signature'    => $svg,
							'ip_hash'      => Util::ip_hash(),
							'user_agent'   => $ua,
							'details'      => (string) wp_json_encode( array( 'totals' => $content['totals'] ) ),
							'total_cents'  => (int) $content['totals']['incl'],
							'idem_key'     => hash( 'sha256', 'wo_done:' . (int) $w['id'] . ':v' . $version ),
							'created_gmt'  => $now,
						)
					);
					if ( ! $ins ) {
						return new \WP_Error( 'approval', 'approval insert failed' );
					}
				}
				return true;
			}
		);
		if ( is_wp_error( $res ) ) {
			$fresh = self::get( (int) $w['id'] );
			if ( $fresh && 'done' === $fresh['status'] && (int) $fresh['version'] === $version ) { // Dubbel tikken: al afgerond.
				$doc = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'documents' ) . " WHERE subject_type = 'workorder' AND subject_id = %d AND version = %d", (int) $w['id'], $version ) );
				return array( 'version' => $version, 'document_id' => $doc, 'mail' => 'duplicate', 'repeated' => true );
			}
			return self::err( 'complete', __( 'The work order could not be completed. Nothing was changed. Please try again.', 'zeplanix-flow' ), array(), 409 );
		}
		$doc = self::register_document( (int) $w['id'], $version, $json );
		if ( $w['appointment_id'] ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'done', updated_gmt = %s WHERE id = %d AND status = 'confirmed'", $now, (int) $w['appointment_id'] ) );
			Notify::cancel_queue( (int) $w['appointment_id'] );
		}
		// Pas "Afgewerkt" als er geen andere open werkbon in het dossier is.
		Dossiers::after_work( (int) $w['dossier_id'] );
		Series::on_completed( (int) $w['id'] ); // M8: onderhoudsreeksen maken of opschuiven (faalt nooit naar buiten).
		Util::audit( (int) $w['dossier_id'], 'workorder.completed', array( 'version' => $version, 'signed' => ! $absent, 'total' => (int) $content['totals']['incl'], 'sha256' => $sha ), 'workorder', (int) $w['id'] );
		$mail = self::mail_completed( self::get( (int) $w['id'] ), $version );
		return array( 'version' => $version, 'document_id' => $doc, 'mail' => $mail, 'repeated' => false );
	}

	/**
	 * Heropenen (planner): een afgeronde werkbon kan weer gewijzigd worden; opnieuw afronden maakt een nieuwe versie.
	 * De vorige versie (pdf en handtekening) blijft bewaard.
	 *
	 * @return true|\WP_Error
	 */
	public static function reopen( $workorder_id ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$w = self::get( $workorder_id );
		if ( ! $w ) {
			return new \WP_Error( 'workorder', __( 'Work order not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$d = Dossiers::get( (int) $w['dossier_id'] );
		if ( $d && 'closed' === $d['stage'] ) {
			return new \WP_Error( 'dossier_closed', __( 'This file is closed. Reopen the file first.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'workorders' ) . " SET status = 'in_progress', updated_gmt = %s WHERE id = %d AND status = 'done'", Db::now(), (int) $w['id'] ) );
		if ( ! $n ) {
			return new \WP_Error( 'state', __( 'Only a completed work order can be reopened.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		Quotes::stage( (int) $w['dossier_id'], array( 'done' ), 'in_work' );
		Util::audit( (int) $w['dossier_id'], 'workorder.reopened', array( 'version' => (int) $w['version'] ), 'workorder', (int) $w['id'] );
		return true;
	}

	/**
	 * Annuleren (planner). Bewaart alles; telt niet meer mee voor vervolgwerkbonnen.
	 *
	 * @return true|\WP_Error
	 */
	public static function cancel( $workorder_id ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$w = self::get( $workorder_id );
		if ( ! $w ) {
			return new \WP_Error( 'workorder', __( 'Work order not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'workorders' ) . " SET status = 'cancelled', clock_gmt = NULL, clock_staff = NULL, clock_user = NULL, updated_gmt = %s WHERE id = %d AND status IN ('planned','in_progress')", Db::now(), (int) $w['id'] ) );
		if ( ! $n ) {
			return new \WP_Error( 'state', __( 'Only an open work order can be cancelled.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		Util::audit( (int) $w['dossier_id'], 'workorder.cancelled', array(), 'workorder', (int) $w['id'] );
		Dossiers::after_work( (int) $w['dossier_id'] );
		return true;
	}

	/**
	 * Vaste inhoud van een afgeronde versie. Nooit kostprijzen.
	 *
	 * @param array      $w       Werkbon.
	 * @param int        $version Versie.
	 * @param string     $now     Tijdstip (UTC).
	 * @param array|null $signed  name, signature, time.
	 * @return array
	 */
	public static function snapshot( array $w, $version, $now, $signed ) {
		$d     = Dossiers::get( (int) $w['dossier_id'] );
		$a     = $w['appointment_id'] ? Booking::get( (int) $w['appointment_id'] ) : null;
		$q     = $w['quote_id'] ? Quotes::get( (int) $w['quote_id'] ) : null;
		$lines = self::lines( (int) $w['id'] );
		$staff = $w['staff_id'] ? Staff::get( (int) $w['staff_id'] ) : null;
		$addr  = array(
			'street'   => (string) ( $d['street'] ?? '' ),
			'postcode' => (string) ( $d['postcode'] ?? '' ),
			'city'     => (string) ( $d['city'] ?? '' ),
		);
		if ( $a && $a['address_id'] ) {
			$addr = array( 'street' => (string) $a['street'], 'postcode' => (string) $a['postcode'], 'city' => (string) $a['city'] );
		}
		$names = array();
		$else  = self::done_elsewhere( $w );
		$out   = array(
			'tasks'     => array(),
			'labour'    => array(),
			'materials' => array(),
			'extras'    => array(),
		);
		$appr  = array();
		foreach ( self::approvals( (int) $w['id'] ) as $ap ) {
			$appr[ (int) $ap['id'] ] = $ap;
		}
		foreach ( $lines as $l ) {
			$base = array(
				'desc'  => (string) $l['label'],
				'qty'   => Quotes::qty_canon( Quotes::parse_qty( (string) $l['qty'] ) ),
				'unit'  => (string) $l['unit'],
				'price' => (int) $l['price_cents'],
				'vat'   => (int) $l['vat'],
				'total' => self::line_total( $l ),
			);
			if ( 'task' === $l['type'] ) {
				$t = $base + array( 'done' => (bool) (int) $l['done'] );
				if ( ! $t['done'] && '' !== (string) $l['ref'] && isset( $else[ (string) $l['ref'] ] ) ) {
					$t['elsewhere'] = $else[ (string) $l['ref'] ]; // Uitgevoerd op een andere werkbon: niet "niet uitgevoerd".
				}
				$out['tasks'][] = $t;
			} elseif ( 'labour' === $l['type'] ) {
				$out['labour'][] = $base + array(
					'minutes' => (int) $l['minutes'],
					'day'     => wp_date( 'Y-m-d', strtotime( $l['created_gmt'] . ' UTC' ) ),
				);
				$names[ (string) $l['label'] ] = true;
			} elseif ( 'material' === $l['type'] ) {
				$out['materials'][] = $base;
			} else {
				$ap               = $l['approval_id'] && isset( $appr[ (int) $l['approval_id'] ] ) ? $appr[ (int) $l['approval_id'] ] : null;
				$out['extras'][] = $base + array(
					'state'    => (string) $l['state'],
					'by'       => $ap ? (string) $ap['signer_name'] : '',
					'at'       => $ap ? (string) $ap['created_gmt'] : '',
					'via'      => $ap ? (string) $ap['choice'] : '',
					'approval' => $ap ? (int) $ap['version'] : 0,
				);
			}
		}
		$photos = 0;
		$images = array();
		foreach ( self::photos( (int) $w['id'] ) as $p ) {
			if ( 'photo' === $p['kind'] ) {
				++$photos;
				if ( (int) $p['visible_client'] ) {
					// Id + sha256: de handtekening dekt precies deze foto's; een gewijzigd bestand wordt niet stil ingesloten.
					$images[] = array( 'id' => (int) $p['id'], 'sha256' => (string) $p['sha256'] );
				}
			}
		}
		return array(
			'format'      => 1,
			'number'      => (string) $w['number'],
			'version'     => (int) $version,
			'title'       => (string) $w['title'],
			'finished'    => (string) $now,
			'started'     => (string) $w['started_gmt'],
			'company'     => array( 'name' => (string) Util::setting( 'company' ) ),
			'customer'    => array(
				'name'     => trim( ( $d['first_name'] ?? '' ) . ' ' . ( $d['last_name'] ?? '' ) ),
				'company'  => (string) ( $d['company'] ?? '' ),
				'email'    => (string) ( $d['email'] ?? '' ),
				'phone'    => (string) ( $d['phone'] ?? '' ),
				'street'   => (string) ( $d['street'] ?? '' ),
				'postcode' => (string) ( $d['postcode'] ?? '' ),
				'city'     => (string) ( $d['city'] ?? '' ),
			),
			'site'        => $addr,
			'dossier'     => (string) ( $d['number'] ?? '' ),
			'appointment' => $a ? (string) $a['start_gmt'] : '',
			'staff'       => $staff ? (string) $staff['name'] : '',
			'workers'     => array_keys( $names ),
			'quote'       => $q ? array( 'number' => (string) $q['number'], 'version' => (int) $w['quote_version'], 'option' => self::option_name( $q ) ) : null,
			'description' => (string) $w['description'],
			'findings'    => (string) $w['findings'],
			'followup'    => (string) $w['followup'],
			'tasks'       => $out['tasks'],
			'labour'      => $out['labour'],
			'materials'   => $out['materials'],
			'extras'      => $out['extras'],
			'minutes'     => self::minutes( $lines ),
			'totals'      => self::totals( $lines ),
			'photos'      => $photos,
			'images'      => $images,
			'signed'      => $signed,
		);
	}

	/** Naam van de gekozen optie van een aanvaarde offerte. */
	private static function option_name( array $q ) {
		$a = (int) $q['accepted_version'] ? Quotes::decision( (int) $q['id'], (int) $q['accepted_version'] ) : null;
		if ( ! $a ) {
			return '';
		}
		$det = json_decode( (string) $a['details'], true ) ?: array();
		return (string) ( $det['option_name'] ?? '' );
	}

	/* ------------------------------------------------------------------ documenten */

	/**
	 * Pdf van een afgeronde versie (uit documents) of een voorbeeld van de huidige toestand (versie 0).
	 *
	 * @return string|\WP_Error
	 */
	public static function pdf( $workorder_id, $version ) {
		global $wpdb;
		$w = self::get( $workorder_id );
		if ( ! $w ) {
			return new \WP_Error( 'workorder', __( 'Work order not found.', 'zeplanix-flow' ) );
		}
		if ( 0 === (int) $version ) {
			return WorkorderPdf::render( self::snapshot( $w, (int) $w['version'] + 1, Db::now(), null ), true );
		}
		$doc = $wpdb->get_row( $wpdb->prepare( 'SELECT content FROM ' . Db::t( 'documents' ) . " WHERE subject_type = 'workorder' AND subject_id = %d AND version = %d ORDER BY id ASC LIMIT 1", (int) $workorder_id, (int) $version ), ARRAY_A );
		$c   = $doc ? json_decode( (string) $doc['content'], true ) : null;
		if ( ! is_array( $c ) ) {
			return new \WP_Error( 'version', __( 'Version not found.', 'zeplanix-flow' ) );
		}
		return WorkorderPdf::render( $c, false, hash( 'sha256', (string) $doc['content'] ), strtotime( (string) ( $c['finished'] ?? '' ) . ' UTC' ) );
	}

	/**
	 * Afgeronde versie vastleggen: vaste inhoud + pdf in de beschermde map. Idempotent per versie.
	 *
	 * @param int    $workorder_id Werkbon.
	 * @param int    $version      Versie.
	 * @param string $json         Vaste inhoud (canonieke JSON).
	 * @return int Document-id.
	 */
	public static function register_document( $workorder_id, $version, $json ) {
		global $wpdb;
		$w = self::get( $workorder_id );
		if ( ! $w ) {
			return 0;
		}
		$have = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'documents' ) . " WHERE subject_type = 'workorder' AND subject_id = %d AND version = %d", (int) $workorder_id, (int) $version ) );
		if ( $have ) {
			return $have;
		}
		$c   = json_decode( $json, true );
		$pdf = WorkorderPdf::render( is_array( $c ) ? $c : array(), false, hash( 'sha256', $json ), strtotime( (string) ( $c['finished'] ?? '' ) . ' UTC' ) );
		$dir = Files::base_dir() . '/' . (int) $w['dossier_id'];
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		Files::protect( $dir );
		$rel  = (int) $w['dossier_id'] . '/' . Util::token( 16 ) . '.pdf';
		$file = file_put_contents( Files::base_dir() . '/' . $rel, $pdf ) ? $rel : '';
		$num  = Util::next_number( 'document' );
		if ( is_wp_error( $num ) ) {
			$num = $w['number'] . '-v' . (int) $version;
		}
		$wpdb->insert(
			Db::t( 'documents' ),
			array(
				'dossier_id'   => (int) $w['dossier_id'],
				'type'         => 'workorder',
				'number'       => $num,
				'subject_type' => 'workorder',
				'subject_id'   => (int) $w['id'],
				'version'      => (int) $version,
				'title'        => \Zeplanix\Flow\Core\Str::sub( $w['number'] . ' · ' . $w['title'], 0, 190 ),
				'content'      => $json,
				'sha256'       => hash( 'sha256', $pdf ),
				'file'         => $file,
				'status'       => ! empty( $c['signed'] ) ? 'signed' : 'final',
				'sent_gmt'     => Db::now(),
				'created_by'   => get_current_user_id() ? get_current_user_id() : null,
				'created_gmt'  => Db::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Vastgelegde pdf-bytes; ontbreekt of wijzigt het bestand, dan opnieuw opgebouwd uit de vaste inhoud.
	 *
	 * @return string|\WP_Error
	 */
	public static function document_bytes( $workorder_id, $version ) {
		global $wpdb;
		$doc = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'documents' ) . " WHERE subject_type = 'workorder' AND subject_id = %d AND version = %d ORDER BY id ASC LIMIT 1", (int) $workorder_id, (int) $version ), ARRAY_A );
		if ( $doc && $doc['file'] ) {
			$path = Files::path( $doc['file'] );
			if ( $path ) {
				$bytes = (string) file_get_contents( $path );
				if ( hash_equals( (string) $doc['sha256'], hash( 'sha256', $bytes ) ) ) {
					return $bytes;
				}
			}
		}
		return self::pdf( (int) $workorder_id, (int) $version );
	}

	/* ------------------------------------------------------------------ mails (nooit kostprijzen) */

	/** Aanspreking. */
	private static function hello( array $d ) {
		return '' !== trim( (string) $d['first_name'] ) ? sprintf( /* translators: %s: first name */ __( 'Hello %s,', 'zeplanix-flow' ), $d['first_name'] ) : __( 'Hello,', 'zeplanix-flow' );
	}

	/** Knop in een mail. */
	private static function button( $url, $label ) {
		return '<p><a href="' . esc_url( $url ) . '" style="display:inline-block;margin:4px 0;padding:11px 18px;border-radius:999px;background:#0e7c66;color:#fff;font-weight:600;text-decoration:none">' . esc_html( $label ) . '</a></p>';
	}

	/** Beslissing over meerwerk: bevestiging aan de klant, bericht aan de zaak. */
	private static function mail_extra_decided( array $w, $approval_id ) {
		$a = self::approval( $approval_id );
		$d = Dossiers::get( (int) $w['dossier_id'] );
		if ( ! $a || ! $d ) {
			return;
		}
		$det   = json_decode( (string) $a['details'], true ) ?: array();
		$list  = '<ul>';
		foreach ( (array) ( $det['lines'] ?? array() ) as $l ) {
			$list .= '<li>' . esc_html( $l['desc'] . ' · ' . Quotes::money( (int) $l['total'] ) . ' ' . __( 'excl. VAT', 'zeplanix-flow' ) ) . '</li>';
		}
		$list .= '<li><strong>' . esc_html( sprintf( /* translators: %s: amount */ __( 'Total incl. VAT: %s', 'zeplanix-flow' ), Quotes::money( (int) $a['total_cents'] ) ) ) . '</strong></li></ul>';
		if ( 'accepted' === $a['decision'] && is_email( (string) $d['email'] ) ) {
			$html = '<p>' . esc_html( self::hello( $d ) ) . '</p><p>' . esc_html( sprintf( /* translators: %s: work order number */ __( 'Thank you. You approved this extra work for work order %s:', 'zeplanix-flow' ), $w['number'] ) ) . '</p>' . $list;
			/* translators: %s: work order number */
			Mailer::once( 'wo_extra_ok_client:' . (int) $approval_id, (int) $w['dossier_id'], 'workorder_extra_ok', (string) $d['email'], sprintf( __( 'Confirmation: extra work approved (%s)', 'zeplanix-flow' ), $w['number'] ), $html );
		}
		if ( 'link' === $a['choice'] ) {
			$html = '<p>' . esc_html(
				'accepted' === $a['decision']
					? sprintf( /* translators: 1: customer, 2: work order number */ __( '%1$s approved the extra work for work order %2$s.', 'zeplanix-flow' ), $a['signer_name'], $w['number'] )
					: sprintf( /* translators: 1: customer, 2: work order number */ __( '%1$s declined the extra work for work order %2$s.', 'zeplanix-flow' ), Dossiers::display_name( $d ), $w['number'] )
			) . '</p>' . $list;
			if ( '' !== (string) $a['comment'] ) {
				$html .= '<p><strong>' . esc_html__( 'Reason:', 'zeplanix-flow' ) . '</strong><br>' . nl2br( esc_html( (string) $a['comment'] ) ) . '</p>';
			}
			$html .= self::button( \Zeplanix\Flow\Core\Req::open_url( 'wo', (int) $w['id'] ), __( 'Open the work order', 'zeplanix-flow' ) );
			/* translators: %s: work order number */
			Mailer::once( 'wo_extra_biz:' . (int) $approval_id, (int) $w['dossier_id'], 'workorder_extra_biz', (string) Util::setting( 'notify_email' ), sprintf( __( 'Extra work decided (%s)', 'zeplanix-flow' ), $w['number'] ), $html );
		}
	}

	/** Afgerond: werkbon (pdf-link) naar de klant. */
	private static function mail_completed( array $w, $version ) {
		$d = Dossiers::get( (int) $w['dossier_id'] );
		if ( ! $d || ! is_email( (string) $d['email'] ) ) {
			return 'invalid';
		}
		$token = self::ensure_token( (int) $w['id'] );
		$html  = '<p>' . esc_html( self::hello( $d ) ) . '</p>'
			. '<p>' . esc_html( sprintf( /* translators: %s: work order number */ __( 'The work is done. Here is the work order %s with everything we did.', 'zeplanix-flow' ), $w['number'] ) ) . '</p>'
			. self::button( self::pdf_url( $token, $version ), __( 'Download the work order (PDF)', 'zeplanix-flow' ) );
		if ( (int) $version > 1 ) {
			$html .= '<p style="font-size:13px;color:#5e6b67">' . esc_html( sprintf( /* translators: %d: version */ __( 'This version %d replaces the previous work order.', 'zeplanix-flow' ), (int) $version ) ) . '</p>';
		}
		/* translators: 1: work order number, 2: business name */
		return Mailer::once( 'wo_done:' . (int) $w['id'] . ':v' . (int) $version, (int) $w['dossier_id'], 'workorder_done', (string) $d['email'], sprintf( __( 'Your work order %1$s from %2$s', 'zeplanix-flow' ), $w['number'], (string) Util::setting( 'company' ) ), $html );
	}

	/** Fout met veldlijst en HTTP-status. */
	private static function err( $code, $msg, array $fields = array(), $status = 400 ) {
		return new \WP_Error( $code, $msg, array( 'fields' => $fields, 'status' => $status ) );
	}
}
