<?php
/**
 * Automatiseringen (M6): ingebouwde sjablonen die op het juiste moment een bericht klaarzetten of versturen.
 *
 * Elk voorval krijgt één run (unieke run_key), dus nooit twee keer hetzelfde bericht. Standaard staat een sjabloon uit
 * en moet een bericht eerst goedgekeurd worden in "Vandaag te doen". Vlak voor het versturen controleert Flow opnieuw of
 * het nog klopt (antwoordde de klant intussen, dan gaat er niets weg). Een run wordt eerst geclaimd (oude status als
 * voorwaarde) en pas daarna verstuurd; een onderbroken verzending wordt nooit automatisch herhaald maar wordt een taak.
 * Alleen voorvallen van na het aanzetten tellen (since_gmt): aanzetten mailt geen oude klanten.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Mailer;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Automatiseringen.
 */
final class Automations {

	/** Een geclaimde run die zo lang (seconden) blijft hangen, geldt als onderbroken. */
	const STUCK = 1800;

	/**
	 * Ingebouwde sjablonen.
	 *
	 * @return array<string,array>
	 */
	public static function templates() {
		return array(
			'quote_reminder' => array(
				'name'  => __( 'Reminder for quotes without an answer', 'zeplanix-flow' ),
				'help'  => __( 'Sends the customer a reminder with the link to the quote when there is no answer after the set number of days. Once per version, not for expired quotes.', 'zeplanix-flow' ),
				'event' => 'quote.sent',
				'days'  => 5,
			),
			// E16: "dagen" = zoveel dagen vóór de offerte vervalt.
			'quote_expiry'   => array(
				'name'       => __( 'Reminder before a quote expires', 'zeplanix-flow' ),
				'help'       => __( 'Reminds the customer the set number of days before an unanswered quote expires. Once per version and validity date, at least two days after the previous email about this quote.', 'zeplanix-flow' ),
				'event'      => 'quote.expiring',
				'days'       => 3,
				'days_label' => __( 'Days before the quote expires', 'zeplanix-flow' ),
			),
			'plan_invite'    => array(
				'name'  => __( 'Invite to plan after approval', 'zeplanix-flow' ),
				'help'  => __( 'Sends the customer a link to choose a time when the quote is approved but no appointment has been made after the set number of days. Needs the booking page.', 'zeplanix-flow' ),
				'event' => 'quote.accepted',
				'days'  => 2,
			),
			'review_request' => array(
				'name'  => __( 'Ask for a review', 'zeplanix-flow' ),
				'help'  => __( 'Asks the customer for a review a few days after the last work order of the file is completed. Once per file. Needs the link to your review page.', 'zeplanix-flow' ),
				'event' => 'workorder.done',
				'days'  => 3,
			),
			// M8: "dagen" = zoveel dagen vóór de vervaldatum van het onderhoud.
			'maintenance_invite' => array(
				'name'       => __( 'Invite to plan maintenance', 'zeplanix-flow' ),
				'help'       => __( 'Sends the customer a link to plan maintenance, the set number of days before the due date. Once per round, only when no appointment has been made yet. Needs the booking page and a service that can be booked online. Off by default: you approve each email first.', 'zeplanix-flow' ),
				'event'      => 'series.due',
				'days'       => 30,
				'days_label' => __( 'Days before the due date', 'zeplanix-flow' ),
			),
		);
	}

	/** Sjablonen in de database zetten (schema-stap 9). Uit, eerst ter goedkeuring. */
	public static function install() {
		global $wpdb;
		$now = Db::now();
		foreach ( self::templates() as $slug => $tpl ) {
			$wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO ' . Db::t( 'automations' ) . ' (template, name, event, action, params, delay_minutes, auto_send, active, created_gmt, updated_gmt) VALUES (%s, %s, %s, %s, %s, %d, 0, 0, %s, %s)',
					$slug,
					$slug,
					$tpl['event'],
					'mail.' . $slug,
					'{}',
					(int) $tpl['days'] * 1440,
					$now,
					$now
				)
			);
		}
		$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Db::t( 'automations' ) . ' WHERE template IS NOT NULL' );
		return $n >= count( self::templates() );
	}

	/**
	 * Ingebouwde automatiseringen, per sjabloon.
	 *
	 * @return array<string,array>
	 */
	public static function all() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . Db::t( 'automations' ) . ' WHERE template IS NOT NULL', ARRAY_A ) as $r ) {
			if ( isset( self::templates()[ $r['template'] ] ) ) {
				$out[ $r['template'] ] = $r;
			}
		}
		return $out;
	}

	/** Leesbare naam. */
	public static function label( $template ) {
		return self::templates()[ $template ]['name'] ?? (string) $template;
	}

	/**
	 * Instelling van één sjabloon opslaan (eigenaar).
	 *
	 * @param string $template Sjabloon.
	 * @param bool   $active   Aan.
	 * @param int    $days     Na hoeveel dagen.
	 * @param bool   $auto     Automatisch versturen (anders eerst goedkeuren).
	 * @return true|\WP_Error
	 */
	public static function save( $template, $active, $days, $auto ) {
		global $wpdb;
		if ( ! current_user_can( Access::OWNER ) ) {
			return new \WP_Error( 'denied', __( 'You are not allowed to view this page.', 'zeplanix-flow' ), array( 'status' => 403 ) );
		}
		$all = self::all();
		if ( ! isset( $all[ $template ] ) ) {
			return new \WP_Error( 'template', 'unknown automation' );
		}
		$row  = $all[ $template ];
		$days = max( 1, min( 60, (int) $days ) );
		$set  = array(
			'active'        => $active ? 1 : 0,
			'auto_send'     => $auto ? 1 : 0,
			'delay_minutes' => $days * 1440,
			'updated_gmt'   => Db::now(),
		);
		if ( $active && ! (int) $row['active'] ) {
			$set['since_gmt'] = Db::now(); // Alleen wat vanaf nu gebeurt.
		}
		$wpdb->update( Db::t( 'automations' ), $set, array( 'id' => (int) $row['id'] ) );
		if ( (int) $row['active'] !== $set['active'] || (int) $row['auto_send'] !== $set['auto_send'] || (int) $row['delay_minutes'] !== $set['delay_minutes'] ) {
			Util::audit( null, 'automation.saved', array( 'template' => $template, 'active' => $set['active'], 'auto' => $set['auto_send'], 'days' => $days ), 'automation', (int) $row['id'] );
		}
		return true;
	}

	/** Eén run. */
	public static function run( $id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT r.*, a.template, a.auto_send FROM ' . Db::t( 'automation_runs' ) . ' r JOIN ' . Db::t( 'automations' ) . ' a ON a.id = r.automation_id WHERE r.id = %d', (int) $id ), ARRAY_A );
		if ( ! $r ) {
			return null;
		}
		$r['data'] = json_decode( (string) $r['result'], true ) ?: array();
		return $r;
	}

	/* ------------------------------------------------------------------ planner */

	/** Werk van de planner: voorvallen zoeken, klaarzetten, versturen, opruimen. */
	public static function process() {
		// Taken en mails in de taal van de zaak, ongeacht wie (of welke taal) de verwerking start.
		$switched = function_exists( 'switch_to_locale' ) && determine_locale() !== get_locale() && switch_to_locale( get_locale() );
		self::scan();
		self::recover();
		self::check_waiting();
		global $wpdb;
		$due = $wpdb->get_col( $wpdb->prepare( 'SELECT r.id FROM ' . Db::t( 'automation_runs' ) . " r WHERE r.status = 'scheduled' AND r.due_gmt <= %s ORDER BY r.due_gmt LIMIT 25", Db::now() ) ) ?: array();
		foreach ( $due as $id ) {
			self::execute( (int) $id, 'scheduled' );
		}
		if ( $switched ) {
			restore_previous_locale();
		}
		return count( $due );
	}

	/**
	 * Voorvallen zoeken waarvan de wachttijd om is en er een run voor maken.
	 *
	 * @return int Nieuwe runs.
	 */
	public static function scan() {
		$new = 0;
		foreach ( self::all() as $slug => $a ) {
			if ( ! (int) $a['active'] || ! $a['since_gmt'] ) {
				continue;
			}
			foreach ( self::candidates( $slug, $a ) as $c ) {
				$new += self::schedule( $a, $c ) ? 1 : 0;
			}
		}
		return $new;
	}

	/**
	 * Voorvallen van één sjabloon.
	 *
	 * @return array [ [ subject_type, subject_id, dossier_id, due_gmt, variant, data ], … ]
	 */
	private static function candidates( $slug, array $a ) {
		global $wpdb;
		$delay = (int) $a['delay_minutes'] * 60;
		$now   = time();
		$out   = array();
		if ( 'quote_reminder' === $slug ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT q.id, q.dossier_id, q.current_version, q.remind_after_days, v.sent_gmt FROM ' . Db::t( 'quotes' ) . ' q JOIN ' . Db::t( 'quote_versions' ) . " v ON v.quote_id = q.id AND v.version = q.current_version
					WHERE q.status = 'sent' AND ( q.valid_until IS NULL OR q.valid_until >= %s ) AND v.sent_gmt >= %s LIMIT 500",
					wp_date( 'Y-m-d' ),
					$a['since_gmt']
				),
				ARRAY_A
			) ?: array();
			foreach ( $rows as $q ) {
				$wait = (int) $q['remind_after_days'] > 0 ? (int) $q['remind_after_days'] * DAY_IN_SECONDS : $delay; // Per offerte aanpasbaar.
				$due  = strtotime( $q['sent_gmt'] . ' UTC' ) + $wait;
				if ( $due <= $now ) {
					$out[] = array( 'quote', (int) $q['id'], (int) $q['dossier_id'], gmdate( 'Y-m-d H:i:s', $due ), 'v' . (int) $q['current_version'], array( 'v' => (int) $q['current_version'] ) );
				}
			}
		} elseif ( 'quote_expiry' === $slug ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT q.id, q.dossier_id, q.current_version, q.valid_until, v.sent_gmt FROM ' . Db::t( 'quotes' ) . ' q JOIN ' . Db::t( 'quote_versions' ) . " v ON v.quote_id = q.id AND v.version = q.current_version
					WHERE q.status = 'sent' AND q.valid_until IS NOT NULL AND q.valid_until >= %s AND v.sent_gmt >= %s LIMIT 500",
					wp_date( 'Y-m-d' ),
					$a['since_gmt']
				),
				ARRAY_A
			) ?: array();
			$days = max( 1, (int) round( $delay / DAY_IN_SECONDS ) );
			foreach ( $rows as $q ) {
				// Op de ochtend (9 u, sitetijd) zoveel dagen vóór de vervaldag; nooit binnen twee dagen na het versturen.
				$at  = ( new \DateTimeImmutable( (string) $q['valid_until'] . ' 09:00', wp_timezone() ) )->modify( '-' . $days . ' days' )->getTimestamp();
				$due = max( $at, strtotime( $q['sent_gmt'] . ' UTC' ) + 2 * DAY_IN_SECONDS );
				if ( $due <= $now && $due < strtotime( (string) $q['valid_until'] . ' 23:59:59 UTC' ) ) {
					$out[] = array( 'quote', (int) $q['id'], (int) $q['dossier_id'], gmdate( 'Y-m-d H:i:s', $due ), 'x' . (int) $q['current_version'] . ':' . $q['valid_until'], array( 'v' => (int) $q['current_version'], 'until' => (string) $q['valid_until'] ) );
				}
			}
		} elseif ( 'plan_invite' === $slug ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT q.id, q.dossier_id, q.accepted_version, MAX(ap.created_gmt) AS accepted_gmt FROM ' . Db::t( 'quotes' ) . ' q JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = q.dossier_id
					JOIN ' . Db::t( 'approvals' ) . " ap ON ap.subject_type = 'quote' AND ap.subject_id = q.id AND ap.version = q.accepted_version AND ap.decision = 'accepted'
					WHERE q.status = 'accepted' AND d.stage = 'accepted' GROUP BY q.id, q.dossier_id, q.accepted_version HAVING MAX(ap.created_gmt) >= %s AND MAX(ap.created_gmt) <= %s LIMIT 500",
					$a['since_gmt'],
					gmdate( 'Y-m-d H:i:s', $now - $delay )
				),
				ARRAY_A
			) ?: array();
			foreach ( $rows as $q ) {
				$out[] = array( 'quote', (int) $q['id'], (int) $q['dossier_id'], gmdate( 'Y-m-d H:i:s', strtotime( $q['accepted_gmt'] . ' UTC' ) + $delay ), 'a' . (int) $q['accepted_version'], array( 'v' => (int) $q['accepted_version'] ) );
			}
		} elseif ( 'review_request' === $slug ) {
			if ( '' === self::review_url() ) {
				return array();
			}
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT d.id, MAX(w.finished_gmt) AS finished FROM ' . Db::t( 'dossiers' ) . ' d JOIN ' . Db::t( 'workorders' ) . " w ON w.dossier_id = d.id AND w.status = 'done'
					WHERE d.stage IN ('done','closed') GROUP BY d.id HAVING MAX(w.finished_gmt) >= %s AND MAX(w.finished_gmt) <= %s LIMIT 500",
					$a['since_gmt'],
					gmdate( 'Y-m-d H:i:s', $now - $delay )
				),
				ARRAY_A
			) ?: array();
			foreach ( $rows as $d ) {
				$out[] = array( 'dossier', (int) $d['id'], (int) $d['id'], gmdate( 'Y-m-d H:i:s', strtotime( $d['finished'] . ' UTC' ) + $delay ), '', array() );
			}
		} elseif ( 'maintenance_invite' === $slug ) {
			// Venster = vervaldatum min x dagen. Alleen rondes waarvan het venster opent na het aanzetten, of reeksen die
			// na het aanzetten ontstonden: aanzetten mailt geen klanten van vroeger (LL 44).
			$days = max( 1, (int) round( $delay / DAY_IN_SECONDS ) );
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT s.id, s.dossier_id, s.next_due, s.created_gmt FROM ' . Db::t( 'series' ) . " s WHERE s.status = 'active' AND s.next_due IS NOT NULL AND s.next_due <= %s
					AND NOT EXISTS ( SELECT 1 FROM " . Db::t( 'appointments' ) . " a WHERE a.series_id = s.id AND ( a.status IN ('pending_payment','held','confirmed','needs_reschedule') OR ( a.status = 'done' AND a.start_gmt >= COALESCE(s.last_done, '1970-01-01') ) ) ) LIMIT 500",
					wp_date( 'Y-m-d', $now + $days * DAY_IN_SECONDS )
				),
				ARRAY_A
			) ?: array();
			foreach ( $rows as $s ) {
				$open = Tasks::local_gmt( gmdate( 'Y-m-d', strtotime( $s['next_due'] . ' 00:00:00 UTC' ) - $days * DAY_IN_SECONDS ) );
				if ( ! $open || ( $open < $a['since_gmt'] && $s['created_gmt'] < $a['since_gmt'] ) ) {
					continue;
				}
				$out[] = array( 'series', (int) $s['id'], (int) $s['dossier_id'], $open, (string) $s['next_due'], array( 'v' => (string) $s['next_due'] ) );
			}
		}
		return $out;
	}

	/** Run aanmaken (één per voorval); zonder automatisch versturen meteen ter goedkeuring. */
	private static function schedule( array $a, array $c ) {
		global $wpdb;
		list( $stype, $sid, $did, $due, $variant, $data ) = $c;
		$key = hash( 'sha256', 'auto|' . $a['template'] . '|' . $stype . '|' . $sid . '|' . $variant );
		$ins = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . Db::t( 'automation_runs' ) . " (automation_id, run_key, dossier_id, subject_type, subject_id, due_gmt, status, result, created_gmt) VALUES (%d, %s, %d, %s, %d, %s, 'scheduled', %s, %s)",
				(int) $a['id'],
				$key,
				$did,
				$stype,
				$sid,
				$due,
				(string) wp_json_encode( $data ),
				Db::now()
			)
		);
		if ( 1 !== (int) $ins ) {
			return false;
		}
		$id = (int) $wpdb->insert_id;
		if ( ! (int) $a['auto_send'] ) {
			self::to_approval( $id );
		}
		return true;
	}

	/** Run ter goedkeuring zetten: taak in "Vandaag te doen". */
	private static function to_approval( $run_id ) {
		global $wpdb;
		$r = self::run( $run_id );
		if ( ! $r || 1 !== (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'automation_runs' ) . " SET status = 'approval' WHERE id = %d AND status = 'scheduled'", (int) $run_id ) ) ) {
			return;
		}
		$m    = self::compose( $r );
		$what = is_wp_error( $m ) ? '' : $m['subject'];
		$now  = Db::now();
		$key  = hash( 'sha256', 'task|run|' . (int) $run_id );
		// Titel en reden als recept (E17): elke lezer ziet ze in zijn eigen taal. Het onderwerp is de tekst van de mail zelf.
		$txt = Tasks::texts( Tasks::msg( 'auto_ready_t', array( 'tpl' => (string) $r['template'] ) ), '' !== $what ? Tasks::msg( 'auto_subject_r', (string) $what ) : Tasks::msg( 'auto_check_r' ) );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . Db::t( 'tasks' ) . " (dossier_id, kind, source, subject_type, subject_id, dedupe_key, title, reason, i18n, action, priority, due_gmt, status, run_id, created_gmt, updated_gmt)
				VALUES (%d, 'automation', 'automation', 'run', %d, %s, %s, %s, %s, 'run', 2, %s, 'open', %d, %s, %s)",
				(int) $r['dossier_id'],
				(int) $run_id,
				$key,
				$txt['title'],
				$txt['reason'],
				$txt['i18n'],
				$r['due_gmt'],
				(int) $run_id,
				$now,
				$now
			)
		);
		$task = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'tasks' ) . ' WHERE dedupe_key = %s', $key ) );
		$wpdb->update( Db::t( 'automation_runs' ), array( 'task_id' => $task ), array( 'id' => (int) $run_id ) );
	}

	/** Runs die ter goedkeuring wachten maar niet meer kloppen (klant antwoordde, dossier gewijzigd): niets versturen. */
	private static function check_waiting() {
		global $wpdb;
		foreach ( $wpdb->get_col( "SELECT id FROM " . Db::t( 'automation_runs' ) . " WHERE status = 'approval' LIMIT 200" ) ?: array() as $id ) {
			$r = self::run( (int) $id );
			$m = $r ? self::compose( $r ) : null;
			if ( is_wp_error( $m ) && 'gone' === $m->get_error_code() ) {
				self::skip( (int) $id, $m->get_error_message() );
			}
		}
	}

	/** Geclaimde runs die bleven hangen: als mislukt markeren en een taak maken (nooit zelf opnieuw versturen). */
	private static function recover() {
		global $wpdb;
		$stuck = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'automation_runs' ) . " WHERE status = 'running' AND claimed_gmt < %s LIMIT 50", gmdate( 'Y-m-d H:i:s', time() - self::STUCK ) ) ) ?: array();
		foreach ( $stuck as $id ) {
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'automation_runs' ) . " SET status = 'failed', done_gmt = %s WHERE id = %d AND status = 'running'", Db::now(), (int) $id ) ) ) {
				self::failure_task( (int) $id, Tasks::msg( 'auto_stuck_r' ) );
			}
		}
	}

	/* ------------------------------------------------------------------ versturen */

	/**
	 * Versturen na goedkeuring (planner) vanuit "Vandaag te doen".
	 *
	 * @param int $run_id Run.
	 * @return string|\WP_Error Uitkomst: sent, skipped, failed.
	 */
	public static function approve( $run_id ) {
		if ( ! Access::can_plan() ) {
			return new \WP_Error( 'denied', __( 'You are not allowed to change this task.', 'zeplanix-flow' ), array( 'status' => 403 ) );
		}
		$r = self::run( $run_id );
		if ( ! $r || 'approval' !== $r['status'] ) {
			return new \WP_Error( 'stale', __( 'This task was already handled or changed in the meantime.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$out = self::execute( (int) $run_id, 'approval' );
		if ( null === $out ) {
			return new \WP_Error( 'stale', __( 'This task was already handled or changed in the meantime.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		return $out;
	}

	/**
	 * Run uitvoeren: claimen (oude status als voorwaarde), opnieuw controleren, versturen.
	 *
	 * @param int    $run_id Run.
	 * @param string $from   Verwachte status.
	 * @return string|null sent, skipped, failed; null als iemand anders de run al had.
	 */
	public static function execute( $run_id, $from ) {
		global $wpdb;
		$t   = Db::t( 'automation_runs' );
		$now = Db::now();
		if ( 1 !== (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'running', claimed_gmt = %s WHERE id = %d AND status = %s", $now, (int) $run_id, $from ) ) ) {
			return null;
		}
		$r = self::run( $run_id );
		$m = self::compose( $r );
		if ( is_wp_error( $m ) ) {
			$wpdb->update( $t, array( 'status' => 'skipped', 'done_gmt' => Db::now(), 'result' => wp_json_encode( array_merge( $r['data'], array( 'outcome' => 'skipped', 'why' => $m->get_error_message() ) ) ) ), array( 'id' => (int) $run_id ) );
			self::close_task( $r, 'resolved', 'auto' );
			return 'skipped';
		}
		$mail = Mailer::once( $m['key'], (int) $r['dossier_id'], 'auto_' . $r['template'], $m['to'], $m['subject'], $m['html'] );
		$ok   = in_array( $mail, array( 'sent', 'duplicate' ), true );
		$wpdb->update( $t, array( 'status' => $ok ? 'done' : 'failed', 'done_gmt' => Db::now(), 'result' => wp_json_encode( array_merge( $r['data'], array( 'outcome' => $mail ) ) ) ), array( 'id' => (int) $run_id ) );
		Util::audit( (int) $r['dossier_id'], $ok ? 'automation.sent' : 'automation.failed', array( 'template' => $r['template'], 'mail' => $mail ), 'automation', (int) $r['automation_id'] );
		self::close_task( $r, 'done', $ok ? 'sent' : 'failed' );
		if ( ! $ok ) {
			self::failure_task( (int) $run_id, Tasks::msg( 'auto_refused_r' ) );
			return 'failed';
		}
		return 'sent';
	}

	/** Run overslaan (genegeerd of niet meer van toepassing). */
	public static function skip( $run_id, $why ) {
		global $wpdb;
		$r = self::run( $run_id );
		if ( ! $r ) {
			return false;
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'automation_runs' ) . " SET status = 'skipped', done_gmt = %s, result = %s WHERE id = %d AND status IN ('approval','scheduled')", Db::now(), (string) wp_json_encode( array_merge( $r['data'], array( 'outcome' => 'skipped', 'why' => (string) $why ) ) ), (int) $run_id ) );
		if ( $n && 'ignored' !== $why ) {
			self::close_task( $r, 'resolved', 'auto' );
		}
		return (bool) $n;
	}

	/** De goedkeuringstaak van een run sluiten. */
	private static function close_task( array $r, $status, $resolution ) {
		global $wpdb;
		if ( empty( $r['task_id'] ) ) {
			return;
		}
		$now = Db::now();
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'tasks' ) . " SET status = %s, resolution = %s, done_gmt = %s, decided_by = %d, decided_gmt = %s, updated_gmt = %s WHERE id = %d AND status IN ('open','snoozed')", $status, $resolution, $now, get_current_user_id(), $now, $now, (int) $r['task_id'] ) );
	}

	/**
	 * Taak bij een bericht dat niet (zeker) vertrokken is.
	 *
	 * @param int   $run_id Run.
	 * @param array $reason Recept van de reden (Tasks::msg).
	 */
	private static function failure_task( $run_id, $reason ) {
		global $wpdb;
		$r = self::run( $run_id );
		if ( ! $r ) {
			return;
		}
		$now = Db::now();
		$txt = Tasks::texts( Tasks::msg( 'auto_failed_t', array( 'tpl' => (string) $r['template'] ) ), $reason );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . Db::t( 'tasks' ) . " (dossier_id, kind, source, subject_type, subject_id, dedupe_key, title, reason, i18n, action, priority, due_gmt, status, run_id, created_gmt, updated_gmt)
				VALUES (%d, 'automation', 'automation', 'run', %d, %s, %s, %s, %s, 'dossier', 1, %s, 'open', %d, %s, %s)",
				(int) $r['dossier_id'],
				(int) $run_id,
				hash( 'sha256', 'task|run_failed|' . (int) $run_id ),
				$txt['title'],
				$txt['reason'],
				$txt['i18n'],
				$now,
				(int) $run_id,
				$now,
				$now
			)
		);
	}

	/* ------------------------------------------------------------------ berichten */

	/** Link naar de reviewpagina (instelling), alleen https. */
	public static function review_url() {
		$u = esc_url_raw( (string) Util::setting( 'review_url' ) );
		return 0 === strpos( $u, 'https://' ) ? $u : '';
	}

	/**
	 * Bericht van een run opstellen, na een nieuwe controle. Klopt het niet meer: WP_Error 'gone'.
	 *
	 * @param array $r Run.
	 * @return array|\WP_Error [ to, subject, html, key ]
	 */
	public static function compose( array $r ) {
		global $wpdb;
		$gone = static function ( $why ) {
			return new \WP_Error( 'gone', $why );
		};
		$d = Dossiers::get( (int) $r['dossier_id'] );
		if ( ! $d ) {
			return $gone( 'file' );
		}
		if ( 'cancelled' === $d['stage'] ) {
			return $gone( __( 'The file was cancelled.', 'zeplanix-flow' ) );
		}
		$v = (int) ( $r['data']['v'] ?? 0 );
		if ( 'maintenance_invite' === $r['template'] ) {
			$s = Series::get( (int) $r['subject_id'] );
			if ( ! $s || 'active' !== $s['status'] || (string) $s['next_due'] !== (string) ( $r['data']['v'] ?? '' ) || false !== Series::booked( $s ) ) {
				return $gone( __( 'An appointment has already been made, or the maintenance plan changed.', 'zeplanix-flow' ) );
			}
			$d = Dossiers::get( (int) $s['dossier_id'] ); // De klant van de reeks (laatste dossier).
			if ( ! $d || ! is_email( (string) $d['email'] ) ) {
				return $gone( __( 'The customer has no valid email address.', 'zeplanix-flow' ) );
			}
			$url = Series::plan_url( $s );
			if ( '' === $url ) {
				return $gone( __( 'There is no booking page, or this service cannot be booked online.', 'zeplanix-flow' ) );
			}
			$hello = '' !== trim( (string) $d['first_name'] ) ? sprintf( /* translators: %s: first name */ __( 'Hello %s,', 'zeplanix-flow' ), $d['first_name'] ) : __( 'Hello,', 'zeplanix-flow' );
			$html  = '<p>' . esc_html( $hello ) . '</p>';
			$html .= '<p>' . esc_html(
				$s['last_done']
					/* translators: 1: service, 2: date, 3: month and year */
					? sprintf( __( 'On %2$s we did this for you: %1$s. The next maintenance is due around %3$s.', 'zeplanix-flow' ), (string) $s['item_name'], Quotes::date( $s['last_done'] ), Series::month( $s['next_due'] ) )
					/* translators: 1: service, 2: month and year */
					: sprintf( __( 'The next maintenance (%1$s) is due around %2$s.', 'zeplanix-flow' ), (string) $s['item_name'], Series::month( $s['next_due'] ) )
			) . '</p>';
			$html .= '<p>' . esc_html__( 'Choose a time that suits you. It only takes a minute.', 'zeplanix-flow' ) . '</p>';
			$html .= self::button( $url, __( 'Choose a time', 'zeplanix-flow' ) );
			$html .= '<p style="font-size:13px;color:#5e6b67">' . esc_html__( 'Would you rather plan by phone, or is the maintenance no longer needed? Just reply to this email.', 'zeplanix-flow' ) . '</p>';
			return array(
				'to'      => (string) $d['email'],
				/* translators: %s: service */
				'subject' => sprintf( __( 'Time for maintenance: %s', 'zeplanix-flow' ), (string) $s['item_name'] ),
				'html'    => $html,
				'key'     => 'auto:' . $r['run_key'],
			);
		}
		if ( 'quote_expiry' === $r['template'] ) {
			$q = Quotes::get( (int) $r['subject_id'] );
			if ( ! $q || 'sent' !== $q['status'] || (int) $q['current_version'] !== $v || (string) $q['valid_until'] !== (string) ( $r['data']['until'] ?? '' ) ) {
				return $gone( __( 'The customer has already decided, or there is a newer version.', 'zeplanix-flow' ) );
			}
			if ( 'expired' === Quotes::shown_status( $q ) ) {
				return $gone( __( 'The quote has expired.', 'zeplanix-flow' ) );
			}
			// Niet twee mails over dezelfde offerte binnen twee dagen (bv. net de gewone herinnering).
			$recent = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'messages' ) . " WHERE dossier_id = %d AND template IN ('quote_sent','auto_quote_reminder','auto_quote_expiry') AND status = 'sent' AND sent_gmt >= %s AND subject LIKE %s", (int) $q['dossier_id'], gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ), '%' . $wpdb->esc_like( (string) $q['number'] ) . '%' ) );
			if ( $recent ) {
				return $gone( __( 'The customer received an email about this quote less than two days ago.', 'zeplanix-flow' ) );
			}
			$token = Quotes::token( $q );
			if ( '' === $token ) {
				return $gone( __( 'The quote has no customer link.', 'zeplanix-flow' ) );
			}
			$m = Quotes::compose_sent( $q, $v, $token, true, true );
			return $m ? $m : $gone( __( 'The customer has no valid email address.', 'zeplanix-flow' ) );
		}
		if ( 'quote_reminder' === $r['template'] ) {
			$q = Quotes::get( (int) $r['subject_id'] );
			if ( ! $q || 'sent' !== $q['status'] || (int) $q['current_version'] !== $v ) {
				return $gone( __( 'The customer has already decided, or there is a newer version.', 'zeplanix-flow' ) );
			}
			if ( 'expired' === Quotes::shown_status( $q ) ) {
				return $gone( __( 'The quote has expired.', 'zeplanix-flow' ) );
			}
			$token = Quotes::token( $q );
			if ( '' === $token ) {
				return $gone( __( 'The quote has no customer link.', 'zeplanix-flow' ) );
			}
			$m = Quotes::compose_sent( $q, $v, $token, true );
			return $m ? $m : $gone( __( 'The customer has no valid email address.', 'zeplanix-flow' ) );
		}
		if ( ! is_email( (string) $d['email'] ) ) {
			return $gone( __( 'The customer has no valid email address.', 'zeplanix-flow' ) );
		}
		$hello = '' !== trim( (string) $d['first_name'] ) ? sprintf( /* translators: %s: first name */ __( 'Hello %s,', 'zeplanix-flow' ), $d['first_name'] ) : __( 'Hello,', 'zeplanix-flow' );
		$key   = 'auto:' . $r['run_key'];
		if ( 'plan_invite' === $r['template'] ) {
			$q = Quotes::get( (int) $r['subject_id'] );
			if ( ! $q || 'accepted' !== $q['status'] || (int) $q['accepted_version'] !== $v || 'accepted' !== $d['stage'] ) {
				return $gone( __( 'An appointment has already been made, or the quote changed.', 'zeplanix-flow' ) );
			}
			$busy = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'appointments' ) . " WHERE dossier_id = %d AND status IN ('pending_payment','held','confirmed','needs_reschedule','done')", (int) $d['id'] ) );
			if ( $busy ) {
				return $gone( __( 'An appointment has already been made, or the quote changed.', 'zeplanix-flow' ) );
			}
			$page = (int) Util::setting( 'page_booking' );
			if ( ! $page || 'publish' !== get_post_status( $page ) ) {
				return $gone( __( 'There is no booking page.', 'zeplanix-flow' ) );
			}
			$html  = '<p>' . esc_html( $hello ) . '</p>';
			$html .= '<p>' . esc_html( sprintf( /* translators: %s: quote number */ __( 'Thank you for approving quote %s. You can now choose a time that suits you for the work.', 'zeplanix-flow' ), $q['number'] ) ) . '</p>';
			$html .= self::button( Quotes::plan_url( $q ), __( 'Choose a time', 'zeplanix-flow' ) );
			$html .= '<p style="font-size:13px;color:#5e6b67">' . esc_html__( 'The link is valid for 7 days. Would you rather plan by phone? Just reply to this email.', 'zeplanix-flow' ) . '</p>';
			return array(
				'to'      => (string) $d['email'],
				/* translators: %s: quote number */
				'subject' => sprintf( __( 'Choose a time for your job (%s)', 'zeplanix-flow' ), $q['number'] ),
				'html'    => $html,
				'key'     => $key,
			);
		}
		if ( 'review_request' === $r['template'] ) {
			$url = self::review_url();
			if ( '' === $url ) {
				return $gone( __( 'There is no link to a review page.', 'zeplanix-flow' ) );
			}
			if ( ! in_array( $d['stage'], array( 'done', 'closed' ), true ) ) {
				return $gone( __( 'The work in this file is not completed.', 'zeplanix-flow' ) );
			}
			if ( '' !== ReviewOptout::since( (int) $d['contact_id'] ) ) { // 0.15.4: afgemeld via de link of de klantkaart.
				return $gone( __( 'The customer unsubscribed from review requests.', 'zeplanix-flow' ) );
			}
			$html  = '<p>' . esc_html( $hello ) . '</p>';
			$html .= '<p>' . esc_html( '' !== trim( (string) $d['title'] ) ? sprintf( /* translators: %s: job */ __( 'Thank you for your trust. We have completed the work: %s.', 'zeplanix-flow' ), $d['title'] ) : __( 'Thank you for your trust. We have completed the work.', 'zeplanix-flow' ) ) . '</p>';
			$html .= '<p>' . esc_html__( 'Would you take a minute to share your experience? It helps other customers and helps us a lot.', 'zeplanix-flow' ) . '</p>';
			$html .= self::button( $url, __( 'Write a review', 'zeplanix-flow' ) );
			$html .= '<p style="font-size:13px;color:#5e6b67">' . esc_html__( 'Rather not receive these emails?', 'zeplanix-flow' ) . ' <a href="' . esc_url( ReviewOptout::url( (int) $d['contact_id'] ) ) . '" style="color:#5e6b67">' . esc_html__( 'Stop review requests', 'zeplanix-flow' ) . '</a></p>';
			return array(
				'to'      => (string) $d['email'],
				/* translators: %s: business name */
				'subject' => sprintf( __( 'How did we do? %s', 'zeplanix-flow' ), (string) Util::setting( 'company' ) ),
				'html'    => $html,
				'key'     => $key,
			);
		}
		return $gone( 'template' );
	}

	/** Knop in een mail (zelfde stijl als offerte en werkbon). */
	private static function button( $url, $label ) {
		return '<p><a href="' . esc_url( $url ) . '" style="display:inline-block;margin:4px 0;padding:11px 18px;border-radius:999px;background:#0e7c66;color:#fff;font-weight:600;text-decoration:none">' . esc_html( $label ) . '</a></p>';
	}
}
