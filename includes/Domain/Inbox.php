<?php
/**
 * Werkplek (Pro, 0.14.0, B3b): aanvragen en betaalverzoeken over alle dossiers heen, voor de gsm.
 *
 * Alleen lezen en tellen; elke handeling loopt via de bestaande regels (Crm voor notities en opvolgen,
 * PaymentRequests voor versturen, annuleren, ontvangst registreren en aanmaken). Geen eigen status: een aanvraag is
 * "nieuw" zolang het dossier in de fase "Nieuw" staat, en "opgevolgd" zodra er na de aanvraag iets gebeurde (notitie bij
 * de klant, taak met de hand, afspraak of offerte in het dossier).
 *
 * Rechten (R1): aanvragen en betaalverzoeken zijn kantoorwerk.
 * - medewerker en Flow-rol zonder medewerkersrecord: niets (ook geen aantallen);
 * - planner: alle aanvragen en betaalverzoeken per dossier, maar geen totalen (geen omzet);
 * - eigenaar: ook de totalen (nog open, te laat).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Db;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Aanvragen en betaalverzoeken.
 */
final class Inbox {

	/** Hoogstens zoveel regels per lijst. */
	const MAX = 60;

	/** Afgehandelde betaalverzoeken (betaald, geannuleerd) zo lang tonen (dagen). */
	const DONE_DAYS = 90;

	/** Mag aanvragen en betaalverzoeken zien (planner en eigenaar)? */
	public static function can() {
		return 'all' === Access::scope();
	}

	/** Mag de totalen zien (alleen eigenaar: omzet)? */
	public static function can_totals() {
		return current_user_can( Access::OWNER );
	}

	/** SQL: "na de aanvraag is er iets gebeurd" (r = requests, d = dossiers). */
	private static function followed_sql() {
		return '( EXISTS ( SELECT 1 FROM ' . Db::t( 'contact_notes' ) . ' fn WHERE fn.contact_id = d.contact_id AND fn.created_gmt >= r.created_gmt )'
			. ' OR EXISTS ( SELECT 1 FROM ' . Db::t( 'tasks' ) . " ft WHERE ft.dossier_id = d.id AND ft.kind = 'manual' AND ft.created_gmt >= r.created_gmt )"
			. ' OR EXISTS ( SELECT 1 FROM ' . Db::t( 'appointments' ) . ' fa WHERE fa.dossier_id = d.id )'
			. ' OR EXISTS ( SELECT 1 FROM ' . Db::t( 'quotes' ) . ' fq WHERE fq.dossier_id = d.id ) )';
	}

	/** SQL: geen gewiste klant (Privacy::erase laat alleen "(gewist)" als achternaam staan). */
	private static function not_erased_sql() {
		return "( c.first_name <> '' OR c.company <> '' OR c.email <> '' OR c.phone <> '' )";
	}

	/**
	 * Aanvragen, nieuwste eerst.
	 *
	 * @param string $which new (dossier nog in de fase Nieuw) of all (de recentste, elke fase).
	 * @param int    $limit Hoogstens.
	 * @return array|null null bij een databasefout (dicht falen: geen lege lijst tonen alsof er niets is).
	 */
	public static function requests( $which = 'new', $limit = self::MAX ) {
		global $wpdb;
		if ( ! self::can() ) {
			return array();
		}
		$where = array( self::not_erased_sql() );
		if ( 'all' !== $which ) {
			$where[] = "d.stage = 'new'";
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- vaste voorwaarden zonder invoer
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.id AS request_id, r.dossier_id, r.message, r.created_gmt, d.number, d.title, d.stage, d.duplicate_of, d.contact_id,
				c.first_name, c.last_name, c.company, c.email, c.phone, c.phone_norm, ad.street, ad.postcode, ad.city,
				( SELECT COUNT(*) FROM ' . Db::t( 'attachments' ) . " fa2 WHERE fa2.dossier_id = d.id AND fa2.owner_type = 'request' AND fa2.owner_id = r.id ) AS files,
				CASE WHEN " . self::followed_sql() . ' THEN 1 ELSE 0 END AS followed
				FROM ' . Db::t( 'requests' ) . ' r JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = r.dossier_id JOIN ' . Db::t( 'contacts' ) . ' c ON c.id = d.contact_id
				LEFT JOIN ' . Db::t( 'addresses' ) . ' ad ON ad.id = d.address_id
				WHERE ' . implode( ' AND ', $where ) . ' ORDER BY r.created_gmt DESC, r.id DESC LIMIT %d',
				max( 1, min( 200, (int) $limit ) )
			),
			ARRAY_A
		);
		if ( $wpdb->last_error ) {
			return null;
		}
		$rows = (array) $rows;
		foreach ( $rows as &$r ) {
			$r['followed'] = (bool) (int) $r['followed'];
			$r['files']    = (int) $r['files'];
		}
		unset( $r );
		return $rows;
	}

	/**
	 * Nieuwe aanvragen die nog niemand opvolgde (voor het rode bolletje). 0 voor wie ze niet mag zien.
	 *
	 * @return int
	 */
	public static function count_new() {
		global $wpdb;
		if ( ! self::can() ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- vaste voorwaarden zonder invoer
		$n = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Db::t( 'requests' ) . ' r JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = r.dossier_id JOIN ' . Db::t( 'contacts' ) . " c ON c.id = d.contact_id WHERE d.stage = 'new' AND " . self::not_erased_sql() . ' AND NOT ' . self::followed_sql() );
		return $wpdb->last_error ? 0 : (int) $n;
	}

	/**
	 * Bijlagen van één aanvraag (foto's en pdf's van de klant).
	 *
	 * @param int $request_id Aanvraag.
	 * @return array
	 */
	public static function files( $request_id ) {
		global $wpdb;
		if ( ! self::can() ) {
			return array();
		}
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, kind, name, mime FROM ' . Db::t( 'attachments' ) . " WHERE owner_type = 'request' AND owner_id = %d ORDER BY id ASC LIMIT 12", (int) $request_id ), ARRAY_A );
	}

	/**
	 * Betaalverzoeken over alle dossiers.
	 *
	 * @param string $which open (te laat eerst, dan op vervaldag) of done (betaald of geannuleerd, laatste 90 dagen).
	 * @param int    $limit Hoogstens.
	 * @return array|null null bij een databasefout.
	 */
	public static function payments( $which = 'open', $limit = self::MAX ) {
		global $wpdb;
		if ( ! self::can() ) {
			return array();
		}
		$today = wp_date( 'Y-m-d' );
		$base  = 'SELECT p.*, d.number AS dossier_number, d.stage, d.contact_id, c.first_name, c.last_name, c.company, c.email, c.phone,
			COALESCE( ( SELECT SUM(y.amount_cents - y.refunded_cents) FROM ' . Db::t( 'payments' ) . " y WHERE y.subject_type = 'payment_request' AND y.subject_id = p.id AND y.status = 'paid' ), 0 ) AS got
			FROM " . Db::t( 'payment_requests' ) . ' p JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = p.dossier_id JOIN ' . Db::t( 'contacts' ) . ' c ON c.id = d.contact_id';
		$lim   = max( 1, min( 200, (int) $limit ) );
		if ( 'done' === $which ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $base zonder invoer
			$rows = $wpdb->get_results( $wpdb->prepare( $base . " WHERE p.status IN ('paid','cancelled') AND p.updated_gmt >= %s ORDER BY p.updated_gmt DESC, p.id DESC LIMIT %d", gmdate( 'Y-m-d H:i:s', time() - self::DONE_DAYS * DAY_IN_SECONDS ), $lim ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $base zonder invoer
			$rows = $wpdb->get_results( $wpdb->prepare( $base . " WHERE p.status = 'open' ORDER BY CASE WHEN p.due_day < %s THEN 0 ELSE 1 END, p.due_day ASC, p.id ASC LIMIT %d", $today, $lim ), ARRAY_A );
		}
		if ( $wpdb->last_error ) {
			return null;
		}
		$rows = (array) $rows;
		foreach ( $rows as &$r ) {
			$r['got']     = (int) $r['got'];
			$r['left']    = max( 0, (int) $r['amount_cents'] - $r['got'] );
			$r['overdue'] = 'open' === $r['status'] && (string) $r['due_day'] < $today;
		}
		unset( $r );
		return $rows;
	}

	/**
	 * Totalen van de open betaalverzoeken (alleen eigenaar).
	 *
	 * @return array{open:int,late:int,count:int,late_count:int}|null null zonder recht of bij een databasefout.
	 */
	public static function totals() {
		if ( ! self::can_totals() ) {
			return null;
		}
		$rows = self::payments( 'open', 200 );
		if ( null === $rows ) {
			return null;
		}
		$t = array(
			'open'       => 0,
			'late'       => 0,
			'count'      => count( $rows ),
			'late_count' => 0,
		);
		foreach ( $rows as $r ) {
			$t['open'] += $r['left'];
			if ( $r['overdue'] ) {
				$t['late'] += $r['left'];
				++$t['late_count'];
			}
		}
		return $t;
	}

	/**
	 * Aantal open betaalverzoeken met een verstreken vervaldag (planner en eigenaar). Geen bedrag.
	 *
	 * @return int
	 */
	public static function count_late() {
		global $wpdb;
		if ( ! self::can() ) {
			return 0;
		}
		$n = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'payment_requests' ) . " WHERE status = 'open' AND due_day < %s", wp_date( 'Y-m-d' ) ) );
		return $wpdb->last_error ? 0 : (int) $n;
	}
}
