<?php
/**
 * Berichten rond afspraken: bevestiging, herinneringen (wachtrij), verzetten, annuleren, aankomst, nieuw moment kiezen.
 *
 * Herinneringen staan als rij in de berichtentabel met een verzendmoment. Bij verzetten of annuleren worden ze
 * geschrapt en opnieuw ingepland; de sleutel bevat het begintijdstip, dus nooit een dubbele of verouderde herinnering.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Crypto;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Mailer;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Meldingen.
 */
final class Notify {

	/** Klantpagina "Mijn afspraak". */
	public static function manage_url( $token ) {
		$page = (int) Util::setting( 'page_manage' );
		$base = $page && get_post_status( $page ) ? get_permalink( $page ) : home_url( '/' );
		return add_query_arg( \Zeplanix\Flow\Core\Qv::BOOKING, rawurlencode( (string) $token ), $base );
	}

	/** Agendabestand. */
	public static function ics_url( $token ) {
		return \Zeplanix\Flow\Front\Router::url( 'ics', $token );
	}

	/** Token uit de versleutelde kolom. */
	private static function token( array $a ) {
		return Crypto::open( (string) $a['token_enc'] );
	}

	/** Plaats van de afspraak als tekst. */
	public static function place( array $a ) {
		if ( $a['address_id'] ) {
			return trim( $a['street'] . ', ' . $a['postcode'] . ' ' . $a['city'], ' ,' );
		}
		if ( $a['location_id'] ) {
			return trim( $a['location_name'] . ' · ' . $a['loc_street'] . ', ' . $a['loc_postcode'] . ' ' . $a['loc_city'], ' ,·' );
		}
		return '';
	}

	/** Datum en uur in de taal van de site. */
	public static function when( array $a ) {
		$l = Booking::local( $a );
		return wp_date( get_option( 'date_format' ) . ' · ' . get_option( 'time_format' ), $l->getTimestamp() );
	}

	/** Knop in een mail. */
	private static function button( $url, $label, $ghost = false ) {
		$style = $ghost ? 'background:#fff;color:#0e7c66;border:1px solid #0e7c66' : 'background:#0e7c66;color:#fff';
		return '<a href="' . esc_url( $url ) . '" style="display:inline-block;margin:4px 6px 4px 0;padding:10px 16px;border-radius:999px;font-weight:600;text-decoration:none;' . $style . '">' . esc_html( $label ) . '</a>';
	}

	/** Overzicht van de afspraak in een mail. */
	private static function details( array $a ) {
		$rows = array(
			__( 'Service', 'zeplanix-flow' ) => $a['item_name'],
			__( 'When', 'zeplanix-flow' )    => self::when( $a ),
			__( 'With', 'zeplanix-flow' )    => $a['staff_name'],
		);
		$place = self::place( $a );
		if ( $place ) {
			$rows[ __( 'Where', 'zeplanix-flow' ) ] = $place;
		}
		$rows[ __( 'Reference', 'zeplanix-flow' ) ] = $a['number'];
		$html = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin:6px 0 16px;border-collapse:collapse">';
		foreach ( $rows as $k => $v ) {
			$html .= '<tr><td style="padding:6px 0;color:#5b6461;width:34%">' . esc_html( $k ) . '</td><td style="padding:6px 0;font-weight:600">' . esc_html( (string) $v ) . '</td></tr>';
		}
		$html .= '</table>';
		$item  = Catalog::get( (int) $a['item_id'] );
		if ( $item && '' !== trim( (string) $item['prep_text'] ) ) {
			$html .= '<p style="background:#eef8f5;border-radius:10px;padding:10px 12px;margin:0 0 14px"><b>' . esc_html__( 'Good to know', 'zeplanix-flow' ) . ':</b> ' . esc_html( $item['prep_text'] ) . '</p>';
		}
		return $html;
	}

	/** Klantmail met de standaardknoppen. */
	private static function customer_mail( array $a, $key, $template, $subject, $intro ) {
		$t    = self::token( $a );
		$html = '<p>' . esc_html( $intro ) . '</p>' . self::details( $a );
		if ( $t ) {
			$html .= '<p>' . self::button( self::manage_url( $t ), __( 'View or change', 'zeplanix-flow' ) ) . self::button( self::ics_url( $t ), __( 'Add to calendar', 'zeplanix-flow' ), true ) . '</p>';
		}
		return Mailer::once( $key, (int) $a['dossier_id'], $template, $a['email'], $subject, $html );
	}

	/**
	 * Bevestiging (na boeken zonder betaling of na een geslaagde betaling) + herinneringen inplannen + zaak verwittigen.
	 *
	 * @param int $id Afspraak.
	 */
	public static function confirmed( $id ) {
		$a = Booking::get( $id );
		if ( ! $a || 'confirmed' !== $a['status'] ) {
			return;
		}
		/* translators: %s: first name */
		self::customer_mail( $a, 'booking_confirmed:' . $id, 'booking_confirmed', sprintf( __( 'Your appointment is confirmed (%s)', 'zeplanix-flow' ), $a['number'] ), sprintf( __( 'Hello %s, your appointment is confirmed. See you soon!', 'zeplanix-flow' ), $a['first_name'] ) );
		self::queue_reminders( $a );
		$to = (string) Util::setting( 'notify_email' );
		if ( is_email( $to ) ) {
			$link = \Zeplanix\Flow\Core\Req::open_url( 'day', Booking::local( $a )->format( 'Y-m-d' ) );
			/* translators: 1: service, 2: date and time */
			Mailer::once( 'booking_new_staff:' . $id, (int) $a['dossier_id'], 'booking_new_staff', $to, sprintf( __( 'New booking: %1$s, %2$s', 'zeplanix-flow' ), $a['item_name'], self::when( $a ) ), self::details( $a ) . '<p>' . esc_html( trim( $a['first_name'] . ' ' . $a['last_name'] ) ) . ' · ' . esc_html( $a['email'] ) . ' · ' . esc_html( $a['phone'] ) . '</p><p>' . self::button( $link, __( 'Open the schedule', 'zeplanix-flow' ) ) . '</p>' );
		}
		if ( class_exists( Push::class ) ) { // Pro
			Push::appointment_new( (int) $id ); // B4: medewerker, planners en eigenaar (wachtrij, nooit een fout).
		}
	}

	/** Herinneringen inplannen volgens de instelling (bv. "24,2" uur vooraf). */
	public static function queue_reminders( array $a ) {
		global $wpdb;
		$start = strtotime( $a['start_gmt'] . ' UTC' );
		$hours = array_unique( array_filter( array_map( 'absint', explode( ',', (string) Util::setting( 'reminder_hours' ) ) ) ) );
		foreach ( $hours as $h ) {
			$at = $start - $h * HOUR_IN_SECONDS;
			if ( $at <= time() + 10 * MINUTE_IN_SECONDS ) {
				continue; // Te laat om nog nuttig te zijn (bv. last-minute boeking).
			}
			$wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO ' . Db::t( 'messages' ) . ' (dossier_id, appointment_id, direction, channel, template, dedupe_key, recipient, subject, status, send_at_gmt, created_gmt) VALUES (%d, %d, %s, %s, %s, %s, %s, %s, %s, %s, %s)',
					(int) $a['dossier_id'],
					(int) $a['id'],
					'out',
					'email',
					'reminder',
					hash( 'sha256', 'reminder:' . $a['id'] . ':' . $start . ':' . $h ),
					$a['email'],
					'',
					'queued',
					gmdate( 'Y-m-d H:i:s', $at ),
					Db::now()
				)
			);
		}
	}

	/** Geplande herinneringen schrappen. */
	public static function cancel_queue( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'messages' ) . " SET status = 'cancelled' WHERE appointment_id = %d AND status = 'queued'", (int) $id ) );
	}

	/**
	 * Verschuldige berichten versturen (cron, elke 5 minuten).
	 *
	 * @return int Aantal verzonden.
	 */
	public static function run_due() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'messages' ) . " WHERE status = 'queued' AND send_at_gmt <= %s ORDER BY send_at_gmt LIMIT 50", Db::now() ), ARRAY_A ) ?: array();
		$sent = 0;
		foreach ( $rows as $m ) {
			// Opeisen: maar één proces verstuurt dit bericht.
			if ( 1 !== (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'messages' ) . " SET status = 'sending', attempts = attempts + 1 WHERE id = %d AND status = 'queued'", (int) $m['id'] ) ) ) {
				continue;
			}
			$a  = $m['appointment_id'] ? Booking::get( (int) $m['appointment_id'] ) : null;
			$ok = false;
			if ( $a && 'reminder' === $m['template'] && 'confirmed' === $a['status'] && strtotime( $a['start_gmt'] . ' UTC' ) > time() ) {
				$t    = self::token( $a );
				/* translators: %s: first name */
				$html = '<p>' . esc_html( sprintf( __( 'Hello %s, this is a reminder of your appointment.', 'zeplanix-flow' ), $a['first_name'] ) ) . '</p>' . self::details( $a );
				if ( $t ) {
					$html .= '<p>' . self::button( self::manage_url( $t ), __( 'I will be there', 'zeplanix-flow' ) ) . self::button( self::manage_url( $t ), __( 'Change', 'zeplanix-flow' ), true ) . '</p>';
				}
				/* translators: %s: date and time */
				$subject = sprintf( __( 'Reminder: your appointment on %s', 'zeplanix-flow' ), self::when( $a ) );
				$body    = Mailer::wrap( $subject, $html );
				$ok      = wp_mail( $a['email'], $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
				$wpdb->update(
					Db::t( 'messages' ),
					array(
						'status'   => $ok ? 'sent' : ( (int) $m['attempts'] >= 2 ? 'failed' : 'queued' ),
						'sent_gmt' => $ok ? Db::now() : null,
						'subject'  => $subject,
						'body'     => $body,
						'send_at_gmt' => $ok ? $m['send_at_gmt'] : gmdate( 'Y-m-d H:i:s', time() + 15 * MINUTE_IN_SECONDS ),
					),
					array( 'id' => (int) $m['id'] )
				);
				$sent += $ok ? 1 : 0;
				continue;
			}
			$wpdb->update( Db::t( 'messages' ), array( 'status' => 'skipped' ), array( 'id' => (int) $m['id'] ) );
		}
		return $sent;
	}

	/** Verzet: nieuwe bevestiging, herinneringen opnieuw. */
	public static function rescheduled( $id ) {
		$a = Booking::get( $id );
		if ( ! $a ) {
			return;
		}
		self::cancel_queue( $id );
		$stamp = strtotime( $a['start_gmt'] . ' UTC' );
		/* translators: %s: first name */
		self::customer_mail( $a, 'booking_moved:' . $id . ':' . $stamp, 'booking_moved', __( 'Your appointment has been moved', 'zeplanix-flow' ), sprintf( __( 'Hello %s, your appointment now takes place at the time below.', 'zeplanix-flow' ), $a['first_name'] ) );
		self::queue_reminders( $a );
	}

	/** Geannuleerd. */
	public static function cancelled( $id, $actor ) {
		$a = Booking::get( $id );
		if ( ! $a ) {
			return;
		}
		self::cancel_queue( $id );
		$html = '<p>' . esc_html( sprintf( /* translators: %s: first name */ __( 'Hello %s, your appointment has been cancelled.', 'zeplanix-flow' ), $a['first_name'] ) ) . '</p>' . self::details( $a );
		$paid = array_sum( array_map( static function ( $p ) { return (int) $p['refunded_cents']; }, Payments::for_appointment( $id ) ) );
		if ( $paid > 0 ) {
			/* translators: %s: amount */
			$html .= '<p>' . esc_html( sprintf( __( 'We are refunding %s. It can take a few working days to arrive.', 'zeplanix-flow' ), Catalog::money( $paid ) ) ) . '</p>';
		}
		$booking = (int) Util::setting( 'page_booking' );
		if ( $booking && get_post_status( $booking ) ) {
			$html .= '<p>' . self::button( get_permalink( $booking ), __( 'Book a new appointment', 'zeplanix-flow' ) ) . '</p>';
		}
		Mailer::once( 'booking_cancelled:' . $id, (int) $a['dossier_id'], 'booking_cancelled', $a['email'], __( 'Your appointment has been cancelled', 'zeplanix-flow' ), $html );
		$to = (string) Util::setting( 'notify_email' );
		if ( 'client' === $actor && is_email( $to ) ) {
			/* translators: 1: service, 2: date and time */
			Mailer::once( 'booking_cancelled_staff:' . $id, (int) $a['dossier_id'], 'booking_cancelled_staff', $to, sprintf( __( 'Cancelled by the customer: %1$s, %2$s', 'zeplanix-flow' ), $a['item_name'], self::when( $a ) ), self::details( $a ) );
		}
	}

	/** Klant is aangekomen: medewerker (of de zaak) verwittigen. */
	public static function checked_in( $id ) {
		$a  = Booking::get( $id );
		$to = $a && is_email( $a['staff_email'] ) ? $a['staff_email'] : (string) Util::setting( 'notify_email' );
		if ( ! $a || ! is_email( $to ) ) {
			return;
		}
		/* translators: 1: customer name, 2: service */
		$subject = sprintf( __( '%1$s has arrived (%2$s)', 'zeplanix-flow' ), trim( $a['first_name'] . ' ' . $a['last_name'] ), $a['item_name'] );
		Mailer::once( 'checked_in:' . $id . ':' . strtotime( $a['start_gmt'] . ' UTC' ), (int) $a['dossier_id'], 'checked_in', $to, $subject, self::details( $a ) );
		do_action( 'zeplanix_flow/checked_in', $a );
	}

	/** Klant vragen een nieuw moment te kiezen (uitval of betaling na verloop). */
	public static function ask_new_time( $id ) {
		$a = Booking::get( $id );
		if ( ! $a ) {
			return;
		}
		$t = self::token( $a );
		if ( ! $t ) {
			$t = Booking::new_token( $id );
		}
		/* translators: %s: first name */
		$html = '<p>' . esc_html( sprintf( __( 'Hello %s, unfortunately your appointment below cannot go ahead at this time. We are sorry. Please choose a new time that suits you.', 'zeplanix-flow' ), $a['first_name'] ) ) . '</p>' . self::details( $a )
			. '<p>' . self::button( self::manage_url( $t ), __( 'Choose a new time', 'zeplanix-flow' ) ) . '</p>';
		Mailer::once( 'ask_new_time:' . $id . ':' . strtotime( $a['start_gmt'] . ' UTC' ), (int) $a['dossier_id'], 'ask_new_time', $a['email'], __( 'Please choose a new time for your appointment', 'zeplanix-flow' ), $html );
	}

	/**
	 * Bericht dat de planner zelf nakeek en eventueel aanpaste (uitvalknop). De tekst is platte tekst; de details van
	 * de afspraak (in de nieuwe toestand) en de knoppen komen er automatisch onder.
	 *
	 * @param int    $id       Afspraak.
	 * @param string $template moved|reassigned|ask_new_time.
	 * @param string $subject  Onderwerp.
	 * @param string $text     Tekst.
	 * @return string sent|failed|duplicate|invalid
	 */
	public static function custom( $id, $template, $subject, $text ) {
		$a = Booking::get( $id );
		if ( ! $a ) {
			return 'invalid';
		}
		$t = self::token( $a );
		if ( ! $t ) {
			$t = Booking::new_token( $id );
		}
		$html = wpautop( esc_html( trim( (string) $text ) ) ) . self::details( $a );
		if ( 'ask_new_time' === $template ) {
			$html .= '<p>' . self::button( self::manage_url( $t ), __( 'Choose a new time', 'zeplanix-flow' ) ) . '</p>';
		} else {
			$html .= '<p>' . self::button( self::manage_url( $t ), __( 'View or change', 'zeplanix-flow' ) ) . self::button( self::ics_url( $t ), __( 'Add to calendar', 'zeplanix-flow' ), true ) . '</p>';
		}
		$key = 'cover:' . sanitize_key( $template ) . ':' . (int) $id . ':' . strtotime( $a['start_gmt'] . ' UTC' ) . ':' . (int) $a['staff_id'];
		return Mailer::once( $key, (int) $a['dossier_id'], 'cover_' . sanitize_key( $template ), $a['email'], sanitize_text_field( $subject ), $html );
	}

	/**
	 * Agendabestand (.ics) voor de klant.
	 *
	 * @param array $a Afspraak.
	 * @return string
	 */
	public static function ics( array $a ) {
		$esc   = static function ( $s ) {
			return str_replace( array( '\\', ';', ',', "\r\n", "\n" ), array( '\\\\', '\\;', '\\,', '\\n', '\\n' ), (string) $s );
		};
		$fmt   = static function ( $gmt ) {
			return gmdate( 'Ymd\THis\Z', strtotime( $gmt . ' UTC' ) );
		};
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Zeplanix//Flow//EN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:zeplanix-flow-' . (int) $a['id'] . '@' . $host,
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'DTSTART:' . $fmt( $a['start_gmt'] ),
			'DTEND:' . $fmt( $a['end_gmt'] ),
			'SUMMARY:' . $esc( $a['item_name'] . ' · ' . Util::setting( 'company' ) ),
			'LOCATION:' . $esc( self::place( $a ) ),
			'DESCRIPTION:' . $esc( $a['number'] ),
			'STATUS:' . ( 'cancelled' === $a['status'] ? 'CANCELLED' : 'CONFIRMED' ),
			'END:VEVENT',
			'END:VCALENDAR',
		);
		return implode( "\r\n", $lines ) . "\r\n";
	}

	/** Download van het agendabestand via de klantlink. */
	public static function serve_ics() {
		$a = Booking::by_token( \Zeplanix\Flow\Core\Qv::get( \Zeplanix\Flow\Front\Router::KEY ) ); // Via de router (query-var); het token is het bewijs.
		if ( ! $a ) {
			status_header( 404 );
			exit;
		}
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="afspraak-' . sanitize_file_name( $a['number'] ) . '.ics"' );
		header( 'Referrer-Policy: no-referrer' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar, geen HTML; ics() ontsnapt de velden volgens RFC 5545
		echo self::ics( $a );
		exit;
	}
}
