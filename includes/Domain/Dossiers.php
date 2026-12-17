<?php
/**
 * Klanten en dossiers: gegevens één keer invullen, bestaande klanten herkennen, dubbele aanvragen markeren.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Dossierlogica.
 */
final class Dossiers {

	/** Fasen van een dossier, in volgorde. */
	public static function stages() {
		return array(
			'new'       => __( 'New', 'zeplanix-flow' ),
			'quote'     => __( 'Quote', 'zeplanix-flow' ),
			'accepted'  => __( 'Accepted', 'zeplanix-flow' ),
			'planned'   => __( 'Planned', 'zeplanix-flow' ),
			'in_work'   => __( 'In progress', 'zeplanix-flow' ),
			'done'      => __( 'Completed', 'zeplanix-flow' ),
			'closed'    => __( 'Closed', 'zeplanix-flow' ),
			'cancelled' => __( 'Cancelled', 'zeplanix-flow' ),
		);
	}

	/**
	 * Bestaande klant zoeken (e-mail, dan telefoon) of aanmaken. Vult alleen lege velden aan: niets wordt
	 * stilzwijgend overschreven; verschillen komen in het wijzigingslog.
	 *
	 * @param array $in          first_name, last_name, company, vat, email, phone, locale.
	 * @param bool  $match_phone Ook op telefoon zoeken als het e-mailadres onbekend is (niet bij online boeken:
	 *                           een gedeeld nummer mag een boeking niet aan een andere persoon koppelen).
	 * @return int Contact-id.
	 */
	public static function find_or_create_contact( array $in, $match_phone = true ) {
		global $wpdb;
		$t     = Db::t( 'contacts' );
		$email = Util::norm_email( $in['email'] ?? '' );
		$phone = Util::norm_phone( $in['phone'] ?? '', (string) Util::setting( 'country' ) );
		$row   = null;
		if ( $email ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE email_norm = %s ORDER BY id ASC LIMIT 1", $email ), ARRAY_A );
		}
		if ( ! $row && $phone && ( $match_phone || ! $email ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE phone_norm = %s ORDER BY id ASC LIMIT 1", $phone ), ARRAY_A );
		}
		$fields = array(
			'first_name' => sanitize_text_field( $in['first_name'] ?? '' ),
			'last_name'  => sanitize_text_field( $in['last_name'] ?? '' ),
			'company'    => sanitize_text_field( $in['company'] ?? '' ),
			'vat'        => sanitize_text_field( $in['vat'] ?? '' ),
			'email'      => sanitize_email( $in['email'] ?? '' ),
			'email_norm' => $email,
			'phone'      => sanitize_text_field( $in['phone'] ?? '' ),
			'phone_norm' => $phone,
			'locale'     => sanitize_text_field( $in['locale'] ?? '' ),
		);
		if ( ! $row ) {
			$fields['created_gmt'] = Db::now();
			$fields['updated_gmt'] = Db::now();
			$wpdb->insert( $t, $fields );
			$id = (int) $wpdb->insert_id;
			Util::audit( null, 'contact.created', array( '_actor' => 'client' ), 'contact', $id );
			return $id;
		}
		$fill = array();
		$diff = array();
		foreach ( $fields as $k => $v ) {
			if ( '' === (string) $v ) {
				continue;
			}
			if ( '' === (string) $row[ $k ] ) {
				$fill[ $k ] = $v;
			} elseif ( ! in_array( $k, array( 'email_norm', 'phone_norm', 'locale' ), true ) && (string) $row[ $k ] !== (string) $v ) {
				$diff[ $k ] = array( (string) $row[ $k ], (string) $v );
			}
		}
		if ( $fill ) {
			$fill['updated_gmt'] = Db::now();
			$wpdb->update( $t, $fill, array( 'id' => (int) $row['id'] ) );
		}
		if ( $diff ) {
			Util::audit( null, 'contact.differs', array( '_actor' => 'client', 'fields' => $diff ), 'contact', (int) $row['id'] );
		}
		return (int) $row['id'];
	}

	/**
	 * Adres toevoegen als het nog niet bestaat voor deze klant.
	 *
	 * @return int|null
	 */
	public static function address( $contact_id, array $in ) {
		global $wpdb;
		$street = sanitize_text_field( $in['street'] ?? '' );
		$pc     = strtoupper( preg_replace( '/\s+/', '', sanitize_text_field( $in['postcode'] ?? '' ) ) );
		$city   = sanitize_text_field( $in['city'] ?? '' );
		if ( '' === $street && '' === $pc && '' === $city ) {
			return null;
		}
		$t  = Db::t( 'addresses' );
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE contact_id = %d AND street = %s AND postcode = %s LIMIT 1", $contact_id, $street, $pc ) );
		if ( $id ) {
			return (int) $id;
		}
		$wpdb->insert(
			$t,
			array(
				'contact_id'  => (int) $contact_id,
				'street'      => $street,
				'postcode'    => $pc,
				'city'        => $city,
				'country'     => strtoupper( substr( sanitize_key( $in['country'] ?? Util::setting( 'country' ) ), 0, 2 ) ),
				'created_gmt' => Db::now(),
				'updated_gmt' => Db::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Vermoedelijk dubbele aanvraag: zelfde klant, open dossier van de laatste 14 dagen.
	 *
	 * @return int|null Id van het eerdere dossier.
	 */
	public static function probable_duplicate( $contact_id ) {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS );
		$id    = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM ' . Db::t( 'dossiers' ) . " WHERE contact_id = %d AND stage IN ('new','quote','accepted','planned','in_work') AND created_gmt >= %s ORDER BY id DESC LIMIT 1",
				$contact_id,
				$since
			)
		);
		return $id ? (int) $id : null;
	}

	/**
	 * Nieuw dossier.
	 *
	 * @return array|\WP_Error [ id, number, duplicate_of ]
	 */
	public static function create( $contact_id, $address_id, $title, $source = 'web', $sector = '' ) {
		global $wpdb;
		$number = Util::next_number( 'dossier' );
		if ( is_wp_error( $number ) ) {
			return $number;
		}
		$dup = self::probable_duplicate( $contact_id );
		$wpdb->insert(
			Db::t( 'dossiers' ),
			array(
				'number'       => $number,
				'contact_id'   => (int) $contact_id,
				'address_id'   => $address_id ? (int) $address_id : null,
				'title'        => \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( $title ), 0, 190 ),
				'stage'        => 'new',
				'sector'       => sanitize_key( $sector ),
				'source'       => sanitize_key( $source ),
				'duplicate_of' => $dup,
				'created_gmt'  => Db::now(),
				'updated_gmt'  => Db::now(),
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			return new \WP_Error( 'zeplanix_flow_db', 'dossier insert failed' );
		}
		Util::audit( $id, 'dossier.created', array( '_actor' => 'client' === $source ? 'client' : 'system', 'number' => $number, 'duplicate_of' => $dup ), 'dossier', $id );
		return array(
			'id'           => $id,
			'number'       => $number,
			'duplicate_of' => $dup,
		);
	}

	/**
	 * Dossier voor een online boeking: normaal een nieuw dossier; met een geldige plansleutel uit "Afspraak plannen"
	 * (aanvaarde offerte) het bestaande dossier van die offerte, maar alleen als de boeking van dezelfde klant is.
	 *
	 * @param int      $contact_id Klant van de boeking.
	 * @param int|null $address_id Adres.
	 * @param string   $title      Onderwerp (naam van de dienst).
	 * @param array    $in         Boekingsinvoer (plan = plansleutel).
	 * @return array|\WP_Error [ id, number, duplicate_of, quote_id ]
	 */
	public static function for_booking( $contact_id, $address_id, $title, array $in ) {
		$q = ! empty( $in['plan'] ) ? Quotes::check_plan_key( (string) $in['plan'] ) : null;
		$d = $q ? self::get( (int) $q['dossier_id'] ) : null;
		if ( $d && (int) $d['contact_id'] === (int) $contact_id && ! in_array( $d['stage'], array( 'closed', 'cancelled' ), true ) ) {
			Util::audit( (int) $d['id'], 'quote.planned', array( 'quote' => (int) $q['id'] ), 'quote', (int) $q['id'] );
			return array(
				'id'           => (int) $d['id'],
				'number'       => $d['number'],
				'duplicate_of' => null,
				'quote_id'     => (int) $q['id'],
			);
		}
		return self::create( $contact_id, $address_id, $title, 'booking' );
	}

	/**
	 * Eén dossier met klant en adres.
	 *
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$d = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT d.*, c.first_name, c.last_name, c.company, c.vat, c.email, c.phone, a.street, a.postcode, a.city, a.country
				FROM ' . Db::t( 'dossiers' ) . ' d
				JOIN ' . Db::t( 'contacts' ) . ' c ON c.id = d.contact_id
				LEFT JOIN ' . Db::t( 'addresses' ) . ' a ON a.id = d.address_id
				WHERE d.id = %d',
				$id
			),
			ARRAY_A
		);
		return $d ? $d : null;
	}

	/**
	 * Zoeken op naam, bedrijf, e-mail, telefoon, adres of nummer.
	 *
	 * @param string $q     Zoekterm.
	 * @param string $stage Fase of ''.
	 * @param int    $page  Pagina (1…).
	 * @param int    $per   Per pagina.
	 * @return array [ rows, total ]
	 */
	public static function search( $q = '', $stage = '', $page = 1, $per = 25, $staff_id = 0 ) {
		global $wpdb;
		$where = array( '1=1' );
		$args  = array();
		if ( $staff_id ) { // Medewerker: alleen dossiers met een eigen afspraak.
			$where[] = 'd.id IN (SELECT dossier_id FROM ' . Db::t( 'appointments' ) . ' WHERE staff_id = %d)';
			$args[]  = (int) $staff_id;
		}
		$q     = trim( (string) $q );
		if ( '' !== $q ) {
			$like  = '%' . $wpdb->esc_like( $q ) . '%';
			$phone = Util::norm_phone( $q, (string) Util::setting( 'country' ) );
			$where[] = '(d.number LIKE %s OR d.title LIKE %s OR c.first_name LIKE %s OR c.last_name LIKE %s OR c.company LIKE %s OR c.email LIKE %s OR a.street LIKE %s OR a.city LIKE %s OR a.postcode LIKE %s' . ( $phone ? ' OR c.phone_norm LIKE %s' : '' ) . ')';
			array_push( $args, $like, $like, $like, $like, $like, $like, $like, $like, $like );
			if ( $phone ) {
				$args[] = '%' . $wpdb->esc_like( $phone ) . '%';
			}
		}
		if ( $stage && isset( self::stages()[ $stage ] ) ) {
			$where[] = 'd.stage = %s';
			$args[]  = $stage;
		}
		$from  = ' FROM ' . Db::t( 'dossiers' ) . ' d JOIN ' . Db::t( 'contacts' ) . ' c ON c.id = d.contact_id LEFT JOIN ' . Db::t( 'addresses' ) . ' a ON a.id = d.address_id WHERE ' . implode( ' AND ', $where );
		$total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*)' . $from, $args ) ) : $wpdb->get_var( 'SELECT COUNT(*)' . $from ) );
		$off   = max( 0, ( (int) $page - 1 ) * (int) $per );
		$sql   = 'SELECT d.id, d.number, d.title, d.stage, d.duplicate_of, d.created_gmt, d.updated_gmt, c.first_name, c.last_name, c.company, c.phone, c.email, a.city' . $from . ' ORDER BY d.updated_gmt DESC, d.id DESC LIMIT %d OFFSET %d';
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( (int) $per, $off ) ) ), ARRAY_A );
		return array( $rows, $total );
	}

	/** Naam om te tonen. */
	public static function display_name( array $row ) {
		$name = trim( ( $row['first_name'] ?? '' ) . ' ' . ( $row['last_name'] ?? '' ) );
		if ( ! empty( $row['company'] ) ) {
			$name = $name ? $name . ' · ' . $row['company'] : $row['company'];
		}
		return $name ? $name : ( $row['email'] ?? '' );
	}

	/* ------------------------------------------------------------------ afsluiten (M6) */

	/**
	 * Wat een dossier nog openhoudt. Leeg = afsluiten kan.
	 *
	 * @param int $id Dossier.
	 * @return string[] Leesbare redenen.
	 */
	public static function close_blockers( $id ) {
		global $wpdb;
		$out  = array();
		$open = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'workorders' ) . " WHERE dossier_id = %d AND status IN ('planned','in_progress')", (int) $id ) );
		if ( $open ) {
			/* translators: %d: number of work orders */
			$out[] = sprintf( _n( '%d work order is not completed or cancelled yet.', '%d work orders are not completed or cancelled yet.', $open, 'zeplanix-flow' ), $open );
		}
		$appts = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'appointments' ) . " WHERE dossier_id = %d AND ( status = 'needs_reschedule' OR ( status IN ('pending_payment','held','confirmed') AND end_gmt >= %s ) )", (int) $id, Db::now() ) );
		if ( $appts ) {
			/* translators: %d: number of appointments */
			$out[] = sprintf( _n( '%d appointment is still planned or waiting for a new time.', '%d appointments are still planned or waiting for a new time.', $appts, 'zeplanix-flow' ), $appts );
		}
		$quotes = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'quotes' ) . " WHERE dossier_id = %d AND status = 'sent' AND ( valid_until IS NULL OR valid_until >= %s )", (int) $id, wp_date( 'Y-m-d' ) ) );
		if ( $quotes ) {
			/* translators: %d: number of quotes */
			$out[] = sprintf( _n( '%d quote is still waiting for the customer.', '%d quotes are still waiting for the customer.', $quotes, 'zeplanix-flow' ), $quotes );
		}
		$reqs = PaymentRequests::open_count( (int) $id );
		if ( null === $reqs || $reqs ) {
			$out[] = null === $reqs
				? __( 'The payment requests could not be checked.', 'zeplanix-flow' )
				/* translators: %d: number of payment requests */
				: sprintf( _n( '%d payment request is still open. Wait for the payment or cancel the request.', '%d payment requests are still open. Wait for the payment or cancel the requests.', $reqs, 'zeplanix-flow' ), $reqs );
		}
		$bill = Billing::summary( (int) $id );
		if ( $bill['tracked'] && in_array( $bill['state'], array( 'open', 'partial', 'postponed' ), true ) ) {
			/* translators: %s: amount */
			$out[] = sprintf( __( 'Not fully invoiced yet: %s still to invoice. Register the invoice, or mark that this file is not invoiced on purpose.', 'zeplanix-flow' ), Catalog::money( $bill['open'] ) );
		}
		if ( $bill['tracked'] && 'over' === $bill['state'] ) {
			/* translators: %s: amount */
			$out[] = sprintf( __( 'More invoiced than completed (%s too much). Check whether a credit note is needed.', 'zeplanix-flow' ), Catalog::money( $bill['invoiced'] - $bill['expected'] ) );
		}
		return $out;
	}

	/**
	 * Dossier afsluiten. Alleen als niets meer openstaat; de oude fase is de voorwaarde (dubbel klikken = één keer).
	 *
	 * @param int    $id   Dossier.
	 * @param string $note Optionele toelichting (bv. "klant haakte af").
	 * @return true|\WP_Error
	 */
	public static function close( $id, $note = '' ) {
		global $wpdb;
		if ( ! \Zeplanix\Flow\Core\Access::can_plan() ) {
			return new \WP_Error( 'denied', __( 'You are not allowed to close files.', 'zeplanix-flow' ), array( 'status' => 403 ) );
		}
		$d = self::get( $id );
		if ( ! $d ) {
			return new \WP_Error( 'dossier', __( 'File not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		if ( in_array( $d['stage'], array( 'closed', 'cancelled' ), true ) ) {
			return new \WP_Error( 'state', __( 'This file is already closed.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$block = self::close_blockers( (int) $id );
		if ( $block ) {
			return new \WP_Error( 'blocked', __( 'This file cannot be closed yet:', 'zeplanix-flow' ) . ' ' . implode( ' ', $block ), array( 'status' => 409 ) );
		}
		$now = Db::now();
		$n   = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'dossiers' ) . " SET stage = 'closed', closed_gmt = %s, updated_gmt = %s WHERE id = %d AND stage = %s", $now, $now, (int) $id, $d['stage'] ) );
		if ( 1 !== $n ) {
			return new \WP_Error( 'race', __( 'The file was changed in the meantime. Nothing was changed. Please try again.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$note = \Zeplanix\Flow\Core\Str::sub( sanitize_textarea_field( (string) $note ), 0, 500 );
		Util::audit( (int) $id, 'dossier.closed', array( 'from' => $d['stage'], 'note' => $note ), 'dossier', (int) $id );
		Tasks::settle_dossier( (int) $id );
		return true;
	}

	/**
	 * Afgesloten dossier heropenen: terug naar de fase van vóór het afsluiten.
	 *
	 * @param int $id Dossier.
	 * @return string|\WP_Error Nieuwe fase.
	 */
	public static function reopen( $id ) {
		global $wpdb;
		if ( ! \Zeplanix\Flow\Core\Access::can_plan() ) {
			return new \WP_Error( 'denied', __( 'You are not allowed to close files.', 'zeplanix-flow' ), array( 'status' => 403 ) );
		}
		$d = self::get( $id );
		if ( ! $d || 'closed' !== $d['stage'] ) {
			return new \WP_Error( 'state', __( 'Only a closed file can be reopened.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$data = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM ' . Db::t( 'audit' ) . " WHERE dossier_id = %d AND event = 'dossier_closed' ORDER BY id DESC LIMIT 1", (int) $id ) );
		$from = (string) ( json_decode( $data, true )['from'] ?? '' );
		if ( ! isset( self::stages()[ $from ] ) || in_array( $from, array( 'closed', 'cancelled' ), true ) ) {
			$from = 'done';
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'dossiers' ) . " SET stage = %s, closed_gmt = NULL, updated_gmt = %s WHERE id = %d AND stage = 'closed'", $from, Db::now(), (int) $id ) );
		if ( 1 !== $n ) {
			return new \WP_Error( 'state', __( 'Only a closed file can be reopened.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		Util::audit( (int) $id, 'dossier.reopened', array( 'to' => $from ), 'dossier', (int) $id );
		return $from;
	}

	/**
	 * Fase na een wijziging aan werkbonnen: pas "Afgewerkt" als er geen open werkbon meer is.
	 *
	 * @param int $id Dossier.
	 */
	public static function after_work( $id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM ' . Db::t( 'workorders' ) . ' WHERE dossier_id = %d GROUP BY status', (int) $id ), ARRAY_A ) ?: array();
		$by   = array();
		foreach ( $rows as $r ) {
			$by[ $r['status'] ] = (int) $r['n'];
		}
		$open = ( $by['planned'] ?? 0 ) + ( $by['in_progress'] ?? 0 );
		if ( ! $open && ! empty( $by['done'] ) ) {
			Quotes::stage( (int) $id, array( 'new', 'quote', 'accepted', 'planned', 'in_work' ), 'done' );
		} elseif ( $open && ! empty( $by['done'] ) ) {
			Quotes::stage( (int) $id, array( 'new', 'quote', 'accepted', 'planned', 'done' ), 'in_work' );
		}
	}
}
