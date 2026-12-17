<?php
/**
 * Statistieken (M9a): aanvragen, offertes, omzet uit werkbonnen, invulgraad en onderhoud per periode.
 *
 * Alles uit bestaande gegevens (geen nieuwe tabel, geen schemawijziging, niets dat na een upgrade een melding maakt).
 * Periodes zijn maanden, kwartalen of jaren in de tijdzone van de site; tijden in de database staan in UTC (_gmt) en
 * worden met halfopen grenzen [begin, einde) vergeleken. Bedragen in centen.
 *
 * Rechten (R1): alleen de eigenaar (Access::OWNER). Elke publieke functie controleert dat zelf, ook buiten het scherm.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Engine\Availability;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Cijfers per periode.
 */
final class Stats {

	/** Soorten periodes. */
	const KINDS = array( 'month', 'quarter', 'year' );

	/** Afspraakstatussen die tijd in de agenda innemen (een no-show hield de tijd ook bezet). */
	const BOOKED = array( 'confirmed', 'done', 'no_show', 'needs_reschedule' );

	/** Hoogstens zoveel dagen per berekening van de invulgraad (een jaar + marge). */
	const MAX_DAYS = 370;

	/** Mag de huidige gebruiker de statistieken zien? */
	public static function allowed() {
		return current_user_can( Access::OWNER );
	}

	/** Geweigerd. */
	private static function denied() {
		return new \WP_Error( 'forbidden', __( 'You are not allowed to view this page.', 'zeplanix-flow' ), array( 'status' => 403 ) );
	}

	/* ------------------------------------------------------------------ periodes */

	/**
	 * Periode met de datum erin.
	 *
	 * @param string $kind month|quarter|year (anders: month).
	 * @param string $ymd  Datum in de periode (Y-m-d, lokale tijd); leeg of ongeldig = vandaag.
	 * @return array{kind:string,from:string,to:string,start_gmt:string,end_gmt:string,days:int}
	 */
	public static function period( $kind, $ymd = '' ) {
		$tz   = wp_timezone();
		$kind = in_array( $kind, self::KINDS, true ) ? $kind : 'month';
		$d    = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $ymd ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $ymd, $tz ) : false;
		if ( ! $d || $d->format( 'Y-m-d' ) !== (string) $ymd || (int) $d->format( 'Y' ) < 2000 || (int) $d->format( 'Y' ) > 2100 ) {
			$d = new \DateTimeImmutable( wp_date( 'Y-m-d' ), $tz );
		}
		$y = (int) $d->format( 'Y' );
		$m = (int) $d->format( 'n' );
		if ( 'year' === $kind ) {
			$first = 1;
			$n     = 12;
		} elseif ( 'quarter' === $kind ) {
			$first = 3 * intdiv( $m - 1, 3 ) + 1;
			$n     = 3;
		} else {
			$first = $m;
			$n     = 1;
		}
		$start = new \DateTimeImmutable( sprintf( '%04d-%02d-01 00:00:00', $y, $first ), $tz );
		$end   = $start->modify( '+' . $n . ' months' );
		$utc   = new \DateTimeZone( 'UTC' );
		return array(
			'kind'      => $kind,
			'from'      => $start->format( 'Y-m-d' ),
			'to'        => $end->modify( '-1 day' )->format( 'Y-m-d' ),
			'start_gmt' => $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			'end_gmt'   => $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			'days'      => (int) $start->diff( $end )->days,
		);
	}

	/** Vorige periode van dezelfde soort. */
	public static function previous( array $p ) {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $p['from'], wp_timezone() )->modify( '-1 day' );
		return self::period( $p['kind'], $d->format( 'Y-m-d' ) );
	}

	/** Volgende periode van dezelfde soort. */
	public static function next( array $p ) {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $p['to'], wp_timezone() )->modify( '+1 day' );
		return self::period( $p['kind'], $d->format( 'Y-m-d' ) );
	}

	/** Naam van de periode: "december 2026", "4e kwartaal 2026", "2026". */
	public static function label( array $p ) {
		$ts = strtotime( $p['from'] . ' 12:00:00 UTC' );
		if ( 'year' === $p['kind'] ) {
			return gmdate( 'Y', $ts );
		}
		if ( 'quarter' === $p['kind'] ) {
			/* translators: 1: quarter number (1-4), 2: year */
			return sprintf( __( 'Q%1$d %2$s', 'zeplanix-flow' ), intdiv( (int) gmdate( 'n', $ts ) - 1, 3 ) + 1, gmdate( 'Y', $ts ) );
		}
		return date_i18n( 'F Y', $ts, true );
	}

	/** Ligt (een deel van) de periode in de toekomst? */
	public static function is_future( array $p ) {
		return $p['from'] > wp_date( 'Y-m-d' );
	}

	/* ------------------------------------------------------------------ alles samen */

	/**
	 * Alle cijfers van een periode, met de vorige periode om te vergelijken.
	 *
	 * @param array $p Periode (self::period).
	 * @return array|\WP_Error
	 */
	public static function report( array $p ) {
		if ( ! self::allowed() ) {
			return self::denied();
		}
		$prev = self::previous( $p );
		return array(
			'period'      => $p,
			'previous'    => $prev,
			'requests'    => self::requests( $p ),
			'quotes'      => self::quotes( $p ),
			'revenue'     => self::revenue( $p ),
			'occupancy'   => self::occupancy( $p ),
			'maintenance' => self::maintenance( $p ),
			'before'      => array(
				'requests' => self::requests( $prev ),
				'quotes'   => self::quotes( $prev ),
				'revenue'  => self::revenue( $prev ),
			),
		);
	}

	/**
	 * Per maand: aanvragen, aanvaarde offertes, afgeronde werkbonnen en omzet (de laatste $n maanden tot en met $ymd).
	 *
	 * @param int    $n   Aantal maanden (1–24).
	 * @param string $ymd Laatste maand (een datum erin).
	 * @return array|\WP_Error Oudste maand eerst.
	 */
	public static function months( $n, $ymd = '' ) {
		if ( ! self::allowed() ) {
			return self::denied();
		}
		$n   = max( 1, min( 24, (int) $n ) );
		$p   = self::period( 'month', $ymd );
		$out = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$r = self::revenue( $p );
			$q = self::quotes( $p );
			array_unshift(
				$out,
				array(
					'period'     => $p,
					'requests'   => self::requests( $p )['count'],
					'accepted'   => $q['accepted'],
					'workorders' => $r['count'],
					'excl'       => $r['excl'],
				)
			);
			$p = self::previous( $p );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ aanvragen */

	/**
	 * Aanvragen via het formulier in de periode, en hoeveel daarvan (tot nu) een offerte of een akkoord kregen.
	 *
	 * @param array $p Periode.
	 * @return array{count:int,quoted:int,accepted:int}|\WP_Error
	 */
	public static function requests( array $p ) {
		global $wpdb;
		if ( ! self::allowed() ) {
			return self::denied();
		}
		$r = Db::t( 'requests' );
		$q = Db::t( 'quotes' );
		// Eén aanvraag = één rij in requests (een dubbel verstuurd formulier is al op de sleutel samengevoegd).
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$r} WHERE created_gmt >= %s AND created_gmt < %s", $p['start_gmt'], $p['end_gmt'] ) );
		$quoted = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$r} r WHERE r.created_gmt >= %s AND r.created_gmt < %s AND EXISTS (SELECT 1 FROM {$q} q WHERE q.dossier_id = r.dossier_id AND q.current_version > 0)", $p['start_gmt'], $p['end_gmt'] ) );
		$accepted = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$r} r WHERE r.created_gmt >= %s AND r.created_gmt < %s AND EXISTS (SELECT 1 FROM {$q} q WHERE q.dossier_id = r.dossier_id AND q.status = 'accepted')", $p['start_gmt'], $p['end_gmt'] ) );
		return array(
			'count'    => $count,
			'quoted'   => $quoted,
			'accepted' => $accepted,
		);
	}

	/* ------------------------------------------------------------------ offertes */

	/**
	 * Offertes in de periode: voor het eerst verstuurd, aanvaard (met bedrag excl. btw van de gekozen optie), geweigerd en
	 * verlopen; slaagkans = aanvaard / (aanvaard + geweigerd + verlopen), null zonder beslissingen.
	 *
	 * @param array $p Periode.
	 * @return array|\WP_Error
	 */
	public static function quotes( array $p ) {
		global $wpdb;
		if ( ! self::allowed() ) {
			return self::denied();
		}
		$v    = Db::t( 'quote_versions' );
		$a    = Db::t( 'approvals' );
		$sent = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$v} WHERE version = 1 AND sent_gmt >= %s AND sent_gmt < %s", $p['start_gmt'], $p['end_gmt'] ) );
		// Per offerte telt de laatste beslissing in de periode (twee versies aanvaard in dezelfde maand = één offerte).
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, subject_id, decision, details, total_cents FROM {$a} WHERE subject_type = 'quote' AND decision IN ('accepted','declined') AND created_gmt >= %s AND created_gmt < %s ORDER BY created_gmt ASC, id ASC", $p['start_gmt'], $p['end_gmt'] ), ARRAY_A ) ?: array();
		$last = array();
		foreach ( $rows as $row ) {
			$last[ (int) $row['subject_id'] ] = $row;
		}
		$acc   = 0;
		$dec   = 0;
		$value = 0;
		foreach ( $last as $row ) {
			if ( 'accepted' === $row['decision'] ) {
				++$acc;
				$value += self::approval_excl( $row );
			} else {
				++$dec;
			}
		}
		// Verlopen: nog altijd zonder antwoord en de geldigheid eindigde in de periode (vóór vandaag).
		$today   = wp_date( 'Y-m-d' );
		$until   = min( $p['to'], gmdate( 'Y-m-d', strtotime( $today . ' 00:00:00 UTC' ) - DAY_IN_SECONDS ) );
		$expired = $until >= $p['from'] ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'quotes' ) . " WHERE status = 'sent' AND valid_until IS NOT NULL AND valid_until >= %s AND valid_until <= %s", $p['from'], $until ) ) : 0;
		$done    = $acc + $dec + $expired;
		return array(
			'sent'     => $sent,
			'accepted' => $acc,
			'value'    => $value,
			'declined' => $dec,
			'expired'  => $expired,
			'rate'     => $done ? $acc / $done : null,
		);
	}

	/** Bedrag excl. btw van een akkoord (gekozen optie + extra's); oude rijen zonder details: het totaal incl. btw. */
	private static function approval_excl( array $row ) {
		$det = json_decode( (string) $row['details'], true );
		if ( is_array( $det ) && isset( $det['totals']['excl'] ) ) {
			return (int) $det['totals']['excl'];
		}
		return (int) $row['total_cents'];
	}

	/* ------------------------------------------------------------------ omzet */

	/**
	 * Omzet uit werkbonnen die in de periode afgerond werden (laatste afgeronde versie; een heropende werkbon telt pas
	 * weer mee als hij opnieuw afgerond is). Bedragen uit de vastgelegde inhoud van die versie.
	 *
	 * @param array $p Periode.
	 * @return array{count:int,excl:int,incl:int,minutes:int,average:int}|\WP_Error
	 */
	public static function revenue( array $p ) {
		global $wpdb;
		if ( ! self::allowed() ) {
			return self::denied();
		}
		$w    = Db::t( 'workorders' );
		$d    = Db::t( 'documents' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT w.id, w.version, d.content FROM {$w} w LEFT JOIN {$d} d ON d.subject_type = 'workorder' AND d.subject_id = w.id AND d.version = w.version WHERE w.status = 'done' AND w.finished_gmt >= %s AND w.finished_gmt < %s ORDER BY w.id ASC, d.id ASC", $p['start_gmt'], $p['end_gmt'] ), ARRAY_A ) ?: array();
		$seen = array();
		$out  = array(
			'count'   => 0,
			'excl'    => 0,
			'incl'    => 0,
			'minutes' => 0,
			'average' => 0,
		);
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			if ( isset( $seen[ $id ] ) ) {
				continue; // Zelfde versie twee keer vastgelegd: één keer tellen.
			}
			$seen[ $id ] = true;
			$c           = json_decode( (string) $row['content'], true );
			if ( is_array( $c ) && isset( $c['totals']['excl'], $c['totals']['incl'] ) ) {
				$t = $c['totals'];
				$m = (int) ( $c['minutes'] ?? 0 );
			} else { // Geen vastgelegd document (oude gegevens): de regels van de afgeronde werkbon.
				$lines = Workorders::lines( $id );
				$t     = Workorders::totals( $lines );
				$m     = Workorders::minutes( $lines );
			}
			++$out['count'];
			$out['excl']    += (int) $t['excl'];
			$out['incl']    += (int) $t['incl'];
			$out['minutes'] += $m;
		}
		$out['average'] = $out['count'] ? (int) round( $out['excl'] / $out['count'] ) : 0;
		return $out;
	}

	/* ------------------------------------------------------------------ invulgraad */

	/**
	 * Invulgraad: geboekte tijd binnen de werkuren / werkuren (weekrooster min afwezigheden en sluitingsdagen), per
	 * actieve medewerker en samen. Tijd buiten de werkuren telt niet mee (de graad blijft ≤ 100 %).
	 *
	 * @param array      $p         Periode.
	 * @param int[]|null $staff_ids Alleen deze medewerkers (null = alle actieve).
	 * @return array{available:int,booked:int,rate:float|null,appointments:int,no_shows:int,staff:array}|\WP_Error Minuten.
	 */
	public static function occupancy( array $p, $staff_ids = null ) {
		global $wpdb;
		if ( ! self::allowed() ) {
			return self::denied();
		}
		$tz     = wp_timezone();
		$engine = new Availability( $tz );
		$from   = $p['from'];
		$to     = $p['days'] > self::MAX_DAYS ? gmdate( 'Y-m-d', strtotime( $from . ' 00:00:00 UTC' ) + ( self::MAX_DAYS - 1 ) * DAY_IN_SECONDS ) : $p['to'];
		$start  = strtotime( $p['start_gmt'] . ' UTC' );
		$end    = strtotime( $p['end_gmt'] . ' UTC' );
		$out    = array(
			'available'    => 0,
			'booked'       => 0,
			'rate'         => null,
			'appointments' => 0,
			'no_shows'     => 0,
			'staff'        => array(),
		);
		$in     = "'" . implode( "','", self::BOOKED ) . "'";
		foreach ( Staff::all() as $s ) {
			if ( null !== $staff_ids && ! in_array( (int) $s['id'], array_map( 'intval', (array) $staff_ids ), true ) ) {
				continue;
			}
			$member = array(
				'weekly'     => $s['weekly'],
				'exceptions' => Staff::exceptions( (int) $s['id'], $from, $to ),
			);
			$work   = self::merge( $engine->work_ranges( $member, $from, $to ) ); // Een uitzondering met overlappende blokken telt één keer.
			$appts  = $wpdb->get_results( $wpdb->prepare( 'SELECT start_gmt, end_gmt, status FROM ' . Db::t( 'appointments' ) . " WHERE staff_id = %d AND status IN ({$in}) AND start_gmt < %s AND end_gmt > %s", (int) $s['id'], $p['end_gmt'], $p['start_gmt'] ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- vaste lijst.
			$busy   = array();
			$count  = 0;
			$noshow = 0;
			foreach ( $appts as $a ) {
				$as = max( $start, strtotime( $a['start_gmt'] . ' UTC' ) );
				$ae = min( $end, strtotime( $a['end_gmt'] . ' UTC' ) );
				if ( $ae > $as ) {
					$busy[] = array( $as, $ae );
				}
				if ( strtotime( $a['start_gmt'] . ' UTC' ) >= $start ) { // Afspraak telt in de periode waarin ze begint.
					++$count;
					if ( 'no_show' === $a['status'] ) {
						++$noshow;
					}
				}
			}
			$avail  = self::seconds( $work );
			$booked = self::overlap( self::merge( $busy ), $work );
			$out['staff'][] = array(
				'id'           => (int) $s['id'],
				'name'         => (string) $s['name'],
				'available'    => intdiv( $avail, 60 ),
				'booked'       => intdiv( $booked, 60 ),
				'rate'         => $avail ? $booked / $avail : null,
				'appointments' => $count,
			);
			$out['available']    += $avail;
			$out['booked']       += $booked;
			$out['appointments'] += $count;
			$out['no_shows']     += $noshow;
		}
		$out['rate']      = $out['available'] ? $out['booked'] / $out['available'] : null;
		$out['available'] = intdiv( $out['available'], 60 );
		$out['booked']    = intdiv( $out['booked'], 60 );
		return $out;
	}

	/** Intervallen [s,e) samenvoegen (gesorteerd, zonder overlap). */
	public static function merge( array $list ) {
		usort(
			$list,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);
		$out = array();
		foreach ( $list as $r ) {
			$last = count( $out ) - 1;
			if ( $last >= 0 && $r[0] <= $out[ $last ][1] ) {
				$out[ $last ][1] = max( $out[ $last ][1], $r[1] );
			} else {
				$out[] = $r;
			}
		}
		return $out;
	}

	/** Som van de lengtes. */
	private static function seconds( array $ranges ) {
		$sum = 0;
		foreach ( $ranges as $r ) {
			$sum += max( 0, $r[1] - $r[0] );
		}
		return $sum;
	}

	/** Totale overlap tussen twee gesorteerde lijsten zonder interne overlap. */
	public static function overlap( array $a, array $b ) {
		$sum = 0;
		$i   = 0;
		$j   = 0;
		$na  = count( $a );
		$nb  = count( $b );
		while ( $i < $na && $j < $nb ) {
			$s = max( $a[ $i ][0], $b[ $j ][0] );
			$e = min( $a[ $i ][1], $b[ $j ][1] );
			if ( $e > $s ) {
				$sum += $e - $s;
			}
			if ( $a[ $i ][1] < $b[ $j ][1] ) {
				++$i;
			} else {
				++$j;
			}
		}
		return $sum;
	}

	/* ------------------------------------------------------------------ onderhoud */

	/**
	 * Onderhoud: beurten uitgevoerd in de periode (afgeronde werkbonnen met een dienst met onderhoudstermijn), actieve
	 * plannen (nu), te laat (nu) en vervallend in de periode (actief, nog niet uitgevoerd).
	 *
	 * @param array $p Periode.
	 * @return array{done:int,active:int,overdue:int,due:int}|\WP_Error
	 */
	public static function maintenance( array $p ) {
		global $wpdb;
		if ( ! self::allowed() ) {
			return self::denied();
		}
		$w     = Db::t( 'workorders' );
		$l     = Db::t( 'workorder_lines' );
		$c     = Db::t( 'catalog' );
		$s     = Db::t( 'series' );
		$today = wp_date( 'Y-m-d' );
		// Zelfde regel als Workorders::billable: werk afgevinkt, meerwerk aanvaard, de rest altijd.
		$done = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT w.id) FROM {$w} w JOIN {$l} l ON l.workorder_id = w.id JOIN {$c} c ON c.id = l.item_id WHERE w.status = 'done' AND w.finished_gmt >= %s AND w.finished_gmt < %s AND c.maintenance_months > 0 AND ( ( l.type = 'task' AND l.done = 1 ) OR ( l.type = 'extra' AND l.state = 'accepted' ) OR l.type NOT IN ('task','extra') )", $p['start_gmt'], $p['end_gmt'] ) );
		return array(
			'done'    => $done,
			'active'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$s} WHERE status = 'active'" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabelnaam uit Db::t()
			'overdue' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$s} WHERE status = 'active' AND next_due IS NOT NULL AND next_due < %s", $today ) ),
			'due'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$s} WHERE status = 'active' AND next_due >= %s AND next_due <= %s", $p['from'], $p['to'] ) ),
		);
	}
}
