<?php
/**
 * Facturatie via het boekhoudpakket (M7a).
 *
 * Flow nummert zelf geen facturen: de factuur (Peppol, doorlopende nummering) wordt gemaakt in het boekhoudpakket.
 * Flow berekent wat er te factureren valt (vaste inhoud van afgeronde werkbonnen), levert een voorstel (CSV), registreert
 * de factuur of creditnota met het nummer uit het pakket en spoort vergeten facturatie op. Een dossier kan bewust
 * uitgesteld (tot een datum) of met een reden niet gefactureerd worden.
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
 * Facturatie.
 */
final class Billing {

	/** Optie: vanaf wanneer facturatie gevolgd wordt (schema-stap 10). Ouder werk telt niet voor meldingen en afsluiten. */
	const SINCE = 'zeplanix_flow_billing_since';

	/** Begin van de opvolging (UTC). */
	public static function since() {
		return (string) get_option( self::SINCE, '1970-01-01 00:00:00' );
	}

	/** Statussen met label. */
	public static function states() {
		return array(
			'none'      => __( 'Nothing to invoice', 'zeplanix-flow' ),
			'open'      => __( 'Not invoiced', 'zeplanix-flow' ),
			'partial'   => __( 'Partly invoiced', 'zeplanix-flow' ),
			'done'      => __( 'Invoiced', 'zeplanix-flow' ),
			'over'      => __( 'Invoiced more than completed', 'zeplanix-flow' ),
			'postponed' => __( 'Postponed', 'zeplanix-flow' ),
			'skipped'   => __( 'Not invoiced, on purpose', 'zeplanix-flow' ),
		);
	}

	/**
	 * Afgeronde werkbonnen van een dossier met de vaste inhoud van hun laatste versie.
	 *
	 * @param int $dossier_id Dossier.
	 * @return array [ [ id, number, version, finished, totals, content ], … ]
	 */
	public static function workorders( $dossier_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT w.id, w.number, w.version, w.finished_gmt, d.content FROM ' . Db::t( 'workorders' ) . ' w JOIN ' . Db::t( 'documents' ) . " d ON d.subject_type = 'workorder' AND d.subject_id = w.id AND d.version = w.version
				WHERE w.dossier_id = %d AND w.status = 'done' ORDER BY w.finished_gmt, w.id",
				(int) $dossier_id
			),
			ARRAY_A
		) ?: array();
		$out = array();
		foreach ( $rows as $r ) {
			$c     = json_decode( (string) $r['content'], true ) ?: array();
			$out[] = array(
				'id'       => (int) $r['id'],
				'number'   => (string) $r['number'],
				'version'  => (int) $r['version'],
				'finished' => (string) $r['finished_gmt'],
				'totals'   => (array) ( $c['totals'] ?? array( 'excl' => 0, 'incl' => 0 ) ),
				'content'  => $c,
			);
		}
		return $out;
	}

	/** Geregistreerde facturen en creditnota's van een dossier. */
	public static function records( $dossier_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'billing' ) . ' WHERE dossier_id = %d ORDER BY ext_date, id', (int) $dossier_id ), ARRAY_A ) ?: array();
	}

	/**
	 * Stand van de facturatie van een dossier.
	 *
	 * @param int $dossier_id Dossier.
	 * @return array expected, expected_excl, invoiced, open, deposits, state, finished, workorders, records, mode, note, until
	 */
	public static function summary( $dossier_id ) {
		global $wpdb;
		$d        = $wpdb->get_row( $wpdb->prepare( 'SELECT id, stage, billing_mode, billing_note, billing_until FROM ' . Db::t( 'dossiers' ) . ' WHERE id = %d', (int) $dossier_id ), ARRAY_A );
		$wos      = self::workorders( $dossier_id );
		$recs     = self::records( $dossier_id );
		$expected = 0;
		$excl     = 0;
		$finished = '';
		foreach ( $wos as $w ) {
			$expected += (int) ( $w['totals']['incl'] ?? 0 );
			$excl     += (int) ( $w['totals']['excl'] ?? 0 );
			$finished  = max( $finished, $w['finished'] );
		}
		$invoiced = 0;
		foreach ( $recs as $r ) {
			$invoiced += 'credit' === $r['kind'] ? -(int) $r['amount_cents'] : (int) $r['amount_cents'];
		}
		$deposits = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(p.amount_cents - p.refunded_cents), 0) FROM ' . Db::t( 'payments' ) . " p WHERE p.dossier_id = %d AND p.status = 'paid'",
				(int) $dossier_id
			)
		);
		$mode  = $d ? (string) $d['billing_mode'] : '';
		$until = $d ? (string) $d['billing_until'] : '';
		if ( 'skip' === $mode ) {
			$state = 'skipped';
		} elseif ( $expected <= 0 && $invoiced <= 0 ) {
			$state = 'none';
		} elseif ( $invoiced > $expected ) {
			$state = 'over';
		} elseif ( $invoiced === $expected ) {
			$state = 'done';
		} elseif ( 'postpone' === $mode && $until && $until >= wp_date( 'Y-m-d' ) ) {
			$state = 'postponed';
		} else {
			$state = $invoiced > 0 ? 'partial' : 'open';
		}
		return array(
			'tracked'       => '' !== $finished && $finished >= self::since(),
			'expected'      => $expected,
			'expected_excl' => $excl,
			'invoiced'      => $invoiced,
			'open'          => max( 0, $expected - $invoiced ),
			'deposits'      => $deposits,
			'state'         => $state,
			'finished'      => $finished,
			'workorders'    => $wos,
			'records'       => $recs,
			'mode'          => $mode,
			'note'          => $d ? (string) $d['billing_note'] : '',
			'until'         => $until,
		);
	}

	/** Moet dit dossier nog gefactureerd worden (blokkeert afsluiten)? */
	public static function outstanding( $dossier_id ) {
		$s = self::summary( $dossier_id );
		return $s['tracked'] && in_array( $s['state'], array( 'open', 'partial', 'postponed', 'over' ), true );
	}

	/** Fout "geen toegang". */
	private static function denied() {
		return new \WP_Error( 'denied', __( 'You are not allowed to change invoicing.', 'zeplanix-flow' ), array( 'status' => 403 ) );
	}

	/**
	 * Factuur of creditnota uit het boekhoudpakket registreren. Formuliersleutel → dubbel versturen = één registratie.
	 *
	 * @param int    $dossier_id Dossier.
	 * @param array  $in         kind (invoice|credit), number, date (Y-m-d), amount (incl. btw), note.
	 * @param string $form_key   Formuliersleutel.
	 * @return int|\WP_Error
	 */
	public static function register( $dossier_id, array $in, $form_key ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		if ( ! Dossiers::get( (int) $dossier_id ) ) {
			return new \WP_Error( 'dossier', __( 'File not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$kind   = 'credit' === ( $in['kind'] ?? '' ) ? 'credit' : 'invoice';
		$number = trim( \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( (string) ( $in['number'] ?? '' ) ), 0, 60 ) );
		if ( '' === $number ) {
			return new \WP_Error( 'number', __( 'Enter the number from your accounting software.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) ( $in['date'] ?? '' ), wp_timezone() );
		if ( ! $date || $date->format( 'Y-m-d' ) !== (string) $in['date'] || $date->format( 'Y-m-d' ) > wp_date( 'Y-m-d', time() + DAY_IN_SECONDS ) ) {
			return new \WP_Error( 'date', __( 'Enter the date of the invoice (not in the future).', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$amount = Quotes::parse_cents( (string) ( $in['amount'] ?? '' ) );
		if ( $amount <= 0 || $amount > 100000000 ) {
			return new \WP_Error( 'amount', __( 'Enter the amount including VAT.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$form_key = preg_replace( '/[^a-zA-Z0-9-]/', '', (string) $form_key );
		if ( strlen( $form_key ) < 16 ) {
			return new \WP_Error( 'form', __( 'The form has expired. Reload the page and try again.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$key = hash( 'sha256', 'billing|' . $form_key );
		$had = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'billing' ) . ' WHERE idem_key = %s', $key ) );
		if ( $had ) {
			return $had; // Dubbel versturen.
		}
		$dup = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'billing' ) . ' WHERE kind = %s AND ext_number = %s', $kind, $number ) );
		if ( $dup ) {
			return new \WP_Error( 'duplicate', __( 'This number is already registered. Check the number, or remove the earlier registration first.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . Db::t( 'billing' ) . " (dossier_id, kind, ext_number, ext_date, amount_cents, note, source, idem_key, created_by, created_gmt) VALUES (%d, %s, %s, %s, %d, %s, 'manual', %s, %d, %s)",
				(int) $dossier_id,
				$kind,
				$number,
				$date->format( 'Y-m-d' ),
				$amount,
				\Zeplanix\Flow\Core\Str::sub( sanitize_text_field( (string) ( $in['note'] ?? '' ) ), 0, 255 ),
				$key,
				get_current_user_id(),
				Db::now()
			)
		);
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'billing' ) . ' WHERE idem_key = %s', $key ) );
		if ( ! $id ) {
			return new \WP_Error( 'db', __( 'The change could not be saved. Nothing was changed.', 'zeplanix-flow' ), array( 'status' => 500 ) );
		}
		Util::audit( (int) $dossier_id, 'billing.registered', array( 'kind' => $kind, 'number' => $number, 'amount' => $amount ), 'billing', $id );
		return $id;
	}

	/**
	 * Een registratie verwijderen (vergissing). Blijft zichtbaar in de geschiedenis.
	 *
	 * @return true|\WP_Error
	 */
	public static function remove( $id ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'billing' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
		if ( ! $r || 1 !== (int) $wpdb->delete( Db::t( 'billing' ), array( 'id' => (int) $id ) ) ) {
			return new \WP_Error( 'stale', __( 'This registration no longer exists.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		Util::audit( (int) $r['dossier_id'], 'billing.removed', array( 'kind' => $r['kind'], 'number' => $r['ext_number'], 'amount' => (int) $r['amount_cents'] ), 'billing', (int) $id );
		return true;
	}

	/**
	 * Bewust uitstellen (tot een datum), bewust niet factureren (met reden) of dat terugdraaien.
	 *
	 * @param int    $dossier_id Dossier.
	 * @param string $mode       postpone|skip|clear.
	 * @param string $note       Reden (verplicht bij skip).
	 * @param string $until      Y-m-d (verplicht bij postpone, in de toekomst).
	 * @return true|\WP_Error
	 */
	public static function decide( $dossier_id, $mode, $note = '', $until = '' ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		if ( ! Dossiers::get( (int) $dossier_id ) ) {
			return new \WP_Error( 'dossier', __( 'File not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$note = trim( \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( (string) $note ), 0, 500 ) );
		$set  = array(
			'billing_mode'  => '',
			'billing_note'  => '',
			'billing_until' => null,
		);
		if ( 'skip' === $mode ) {
			if ( \Zeplanix\Flow\Core\Str::len( $note ) < 3 ) {
				return new \WP_Error( 'reason', __( 'Write briefly why this file is not invoiced.', 'zeplanix-flow' ), array( 'status' => 400 ) );
			}
			$set = array( 'billing_mode' => 'skip', 'billing_note' => $note, 'billing_until' => null );
		} elseif ( 'postpone' === $mode ) {
			$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $until, wp_timezone() );
			if ( ! $d || $d->format( 'Y-m-d' ) !== (string) $until || (string) $until <= wp_date( 'Y-m-d' ) || (string) $until > wp_date( 'Y-m-d', time() + 366 * DAY_IN_SECONDS ) ) {
				return new \WP_Error( 'until', __( 'Choose a date in the future (at most one year ahead).', 'zeplanix-flow' ), array( 'status' => 400 ) );
			}
			$set = array( 'billing_mode' => 'postpone', 'billing_note' => $note, 'billing_until' => (string) $until );
		} elseif ( 'clear' !== $mode ) {
			return new \WP_Error( 'mode', 'unknown mode' );
		}
		$wpdb->update( Db::t( 'dossiers' ), array_merge( $set, array( 'updated_gmt' => Db::now() ) ), array( 'id' => (int) $dossier_id ) );
		Util::audit( (int) $dossier_id, 'billing.' . ( 'clear' === $mode ? 'resumed' : $mode ), array( 'note' => $note, 'until' => $set['billing_until'] ), 'dossier', (int) $dossier_id );
		return true;
	}

	/**
	 * Dossiers voor het scherm Facturatie.
	 *
	 * @param string $tab todo|postponed|done.
	 * @return array [ [ dossier row + summary ], … ]
	 */
	public static function overview( $tab = 'todo' ) {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT d.id FROM ' . Db::t( 'dossiers' ) . ' d JOIN ' . Db::t( 'workorders' ) . " w ON w.dossier_id = d.id AND w.status = 'done'
				WHERE d.stage NOT IN ('cancelled') AND w.finished_gmt >= %s ORDER BY d.id DESC LIMIT 500",
				gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS )
			)
		) ?: array();
		$out = array();
		foreach ( $ids as $id ) {
			$s    = self::summary( (int) $id );
			$want = array(
				'todo'      => array( 'open', 'partial', 'over' ),
				'postponed' => array( 'postponed', 'skipped' ),
				'done'      => array( 'done' ),
			);
			if ( ! in_array( $s['state'], $want[ $tab ] ?? $want['todo'], true ) || ( 'todo' === $tab && ! $s['tracked'] ) ) {
				continue;
			}
			$d = Dossiers::get( (int) $id );
			if ( $d ) {
				$out[] = array_merge( $d, array( 'billing' => $s ) );
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $a['billing']['finished'], $b['billing']['finished'] );
			}
		);
		return $out;
	}

	/** Bedrag als tekst met komma (CSV, Belgisch Excel). */
	private static function num( $cents ) {
		return number_format( (int) $cents / 100, 2, ',', '' );
	}

	/**
	 * Factuurvoorstel als CSV (puntkomma, UTF-8 met BOM): één regel per te factureren werkbonregel.
	 *
	 * @param int[] $dossier_ids Dossiers.
	 * @return string
	 */
	public static function csv( array $dossier_ids ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- stroom in het geheugen (php://temp/php://output), geen bestand op schijf
		$fh = fopen( 'php://temp', 'w+' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- stroom in het geheugen (php://temp/php://output), geen bestand op schijf
		fwrite( $fh, "\xEF\xBB\xBF" );
		$head = array( __( 'File', 'zeplanix-flow' ), __( 'Customer', 'zeplanix-flow' ), __( 'Company', 'zeplanix-flow' ), __( 'VAT number', 'zeplanix-flow' ), __( 'Email', 'zeplanix-flow' ), __( 'Address', 'zeplanix-flow' ), __( 'Work order', 'zeplanix-flow' ), __( 'Completed', 'zeplanix-flow' ), __( 'Description', 'zeplanix-flow' ), __( 'Quantity', 'zeplanix-flow' ), __( 'Unit', 'zeplanix-flow' ), __( 'Unit price excl. VAT', 'zeplanix-flow' ), __( 'VAT %', 'zeplanix-flow' ), __( 'Total excl. VAT', 'zeplanix-flow' ) );
		fputcsv( $fh, $head, ';', '"', '\\' ); // escape expliciet: PHP 8.4 meldt een deprecation zonder.
		foreach ( array_unique( array_map( 'intval', $dossier_ids ) ) as $did ) {
			$d = Dossiers::get( $did );
			if ( ! $d || ! Access::can_plan() ) {
				continue;
			}
			$vat = (string) ( $d['vat'] ?? '' );
			foreach ( self::workorders( $did ) as $w ) {
				$c = $w['content'];
				foreach ( self::lines( $c ) as $l ) {
					$row = array( $d['number'], trim( $d['first_name'] . ' ' . $d['last_name'] ), $d['company'], $vat, $d['email'], trim( $d['street'] . ', ' . $d['postcode'] . ' ' . $d['city'], ', ' ), $w['number'] . ( $w['version'] > 1 ? ' v' . $w['version'] : '' ), wp_date( 'Y-m-d', strtotime( $w['finished'] . ' UTC' ) ), $l['desc'], str_replace( '.', ',', (string) $l['qty'] ), $l['unit'], self::num( $l['price'] ), (string) (int) $l['vat'], self::num( $l['total'] ) );
					// Formules uit klanttekst onschadelijk maken (CSV-injectie in Excel).
					$row = array_map(
						static function ( $v ) {
							$v = (string) $v;
							return '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) && ! is_numeric( str_replace( ',', '.', $v ) ) ? "'" . $v : $v;
						},
						$row
					);
					fputcsv( $fh, $row, ';', '"', '\\' );
				}
			}
		}
		rewind( $fh );
		$out = (string) stream_get_contents( $fh );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stroom in het geheugen (php://temp/php://output), geen bestand op schijf
		fclose( $fh );
		return $out;
	}

	/**
	 * Te factureren regels uit de vaste inhoud van een werkbon: afgevinkt werk, uren, materiaal, goedgekeurd meerwerk.
	 *
	 * @param array $c Vaste inhoud.
	 * @return array
	 */
	public static function lines( array $c ) {
		$out = array();
		foreach ( (array) ( $c['tasks'] ?? array() ) as $l ) {
			if ( ! empty( $l['done'] ) ) {
				$out[] = $l;
			}
		}
		foreach ( array( 'labour', 'materials' ) as $k ) {
			foreach ( (array) ( $c[ $k ] ?? array() ) as $l ) {
				$out[] = $l;
			}
		}
		foreach ( (array) ( $c['extras'] ?? array() ) as $l ) {
			if ( 'accepted' === ( $l['state'] ?? '' ) ) {
				$out[] = $l;
			}
		}
		return array_values(
			array_filter(
				$out,
				static function ( $l ) {
					return (int) ( $l['total'] ?? 0 ) !== 0;
				}
			)
		);
	}
}
