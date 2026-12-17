<?php
/**
 * "Vandaag te doen" (M6): wat aandacht vraagt, met probleem, klant/opdracht, reden, verantwoordelijke, uiterste datum,
 * vervolgstap en bron.
 *
 * Regels (bron "rule") worden periodiek opnieuw berekend. Is het probleem weg, dan verdwijnt de taak vanzelf
 * (status resolved). Komt het terug, dan gaat ze weer open, behalve als iemand ze gemotiveerd negeerde: een uitzondering
 * komt niet terug. Een nieuw voorval (andere versie, ander tijdstip) krijgt een eigen sleutel en verschijnt wel.
 * Daarnaast: handmatige taken en goedkeuringen van automatiseringen.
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
 * Taken en meldingen.
 */
final class Tasks {

	/** Optie met het tijdstip van de laatste volledige controle. */
	const SCAN_OPTION = 'zeplanix_flow_tasks_scan';

	/** Minimale tijd tussen twee controles door de planner (seconden). */
	const SCAN_EVERY = 600;

	/**
	 * Soorten met label (bron) en of alleen de eigenaar ze ziet (geld).
	 *
	 * @return array<string,array{label:string,owner:bool}>
	 */
	public static function kinds() {
		return array(
			'absence'        => array( 'label' => __( 'Absence', 'zeplanix-flow' ), 'owner' => false ),
			'resource_down'  => array( 'label' => __( 'Rooms and equipment', 'zeplanix-flow' ), 'owner' => false ),
			'quote_expired'  => array( 'label' => __( 'Quotes', 'zeplanix-flow' ), 'owner' => false ),
			'quote_waiting'  => array( 'label' => __( 'Quotes', 'zeplanix-flow' ), 'owner' => false ),
			'quote_unplanned' => array( 'label' => __( 'Quotes', 'zeplanix-flow' ), 'owner' => false ),
			'extra_waiting'  => array( 'label' => __( 'Work orders', 'zeplanix-flow' ), 'owner' => false ),
			'wo_open'        => array( 'label' => __( 'Work orders', 'zeplanix-flow' ), 'owner' => false ),
			'clock_running'  => array( 'label' => __( 'Work orders', 'zeplanix-flow' ), 'owner' => false ),
			'refund_failed'  => array( 'label' => __( 'Payments', 'zeplanix-flow' ), 'owner' => true ),
			'payment_check'  => array( 'label' => __( 'Payments', 'zeplanix-flow' ), 'owner' => true ),
			'calendar'       => array( 'label' => __( 'Calendar link', 'zeplanix-flow' ), 'owner' => false ),
			'dossier_close'  => array( 'label' => __( 'Files', 'zeplanix-flow' ), 'owner' => false ),
			'not_invoiced'   => array( 'label' => __( 'Invoicing', 'zeplanix-flow' ), 'owner' => false ),
			'request_overdue' => array( 'label' => __( 'Payment requests', 'zeplanix-flow' ), 'owner' => false ),
			'request_check'  => array( 'label' => __( 'Payment requests', 'zeplanix-flow' ), 'owner' => true ),
			'maintenance_due' => array( 'label' => __( 'Maintenance', 'zeplanix-flow' ), 'owner' => false ),
			'automation'     => array( 'label' => __( 'Automation', 'zeplanix-flow' ), 'owner' => false ),
			'mail'           => array( 'label' => __( 'Email', 'zeplanix-flow' ), 'owner' => false ),
			'mail_error'     => array( 'label' => __( 'Email', 'zeplanix-flow' ), 'owner' => true ),
			'manual'         => array( 'label' => __( 'Added by hand', 'zeplanix-flow' ), 'owner' => false ),
		);
	}

	/** Regels die de controle berekent (volgorde = volgorde van berekenen). */
	public static function rule_kinds() {
		return array( 'absence', 'resource_down', 'quote_expired', 'quote_waiting', 'quote_unplanned', 'extra_waiting', 'wo_open', 'clock_running', 'refund_failed', 'payment_check', 'calendar', 'not_invoiced', 'request_overdue', 'request_check', 'maintenance_due', 'dossier_close', 'mail_error' );
	}

	/** Dedupe-sleutel. */
	public static function key( $kind, $subject_type, $subject_id, $variant = '' ) {
		return hash( 'sha256', 'task|' . $kind . '|' . $subject_type . '|' . (int) $subject_id . '|' . $variant );
	}

	/* ------------------------------------------------------------------ teksten in de taal van de lezer (E17) */

	/**
	 * Recept van een tekst: sleutel uit phrases() + taalneutrale argumenten. Een argument is een getal of tekst (nummer,
	 * naam) of getypt: ['d' => gmt] datum, ['dt' => gmt] datum en uur, ['day' => Y-m-d] dag, ['ap' => gmt] afspraakmoment,
	 * ['m' => centen] bedrag, ['tpl' => sjabloon] naam van een automatisering, ['l' => namen] lijst ("A, B en C", met de
	 * woorden van de taal van WordPress). Een lijst van recepten wordt met een spatie
	 * samengevoegd; ['s' => tekst] is vaste tekst (bv. de foutmelding van een agenda).
	 *
	 * @param string $key  Sleutel.
	 * @param mixed  ...$args Argumenten.
	 * @return array{k:string,a:array}
	 */
	public static function msg( $key, ...$args ) {
		return array(
			'k' => (string) $key,
			'a' => $args,
		);
	}

	/**
	 * Alle teksten van meldingen, in de taal die nu actief is. Meervouden zijn functies van de argumenten.
	 *
	 * @return array<string,string|callable>
	 */
	private static function phrases() {
		static $cache = array();
		$locale = determine_locale();
		if ( isset( $cache[ $locale ] ) ) {
			return $cache[ $locale ];
		}
		$cache[ $locale ] = array(
			/* translators: 1: service, 2: date and time */
			'absence_t'          => __( 'Appointment without a team member: %1$s on %2$s', 'zeplanix-flow' ),
			/* translators: %s: team member */
			'absence_r'          => __( '%s is absent that day. The appointment has no replacement or new time yet.', 'zeplanix-flow' ),
			'absence_down_r'     => static function ( $a ) {
				/* translators: %s: rooms or equipment (one name, or a list such as "Lift 2 and Workshop B") */
				return _n( '%s is also out of order that day.', '%s are also out of order that day.', self::count_arg( $a ), 'zeplanix-flow' );
			},
			/* translators: 1: rooms or equipment (one name, or a list such as "Lift 2 and Workshop B"), 2: service, 3: date and time */
			'down_t'             => __( '%1$s out of order: %2$s on %3$s', 'zeplanix-flow' ),
			'down_r'             => static function ( $a ) {
				/* translators: %s: rooms or equipment (one name, or a list such as "Lift 2 and Workshop B") */
				return _n( '%s is out of order that day. Ask the customer to choose a new time, or ignore this with a reason if the work can go ahead (for example with a spare).', '%s are out of order that day. Ask the customer to choose a new time, or ignore this with a reason if the work can go ahead (for example with a spare).', self::count_arg( $a ), 'zeplanix-flow' );
			},
			/* translators: %s: quote number */
			'quote_expired_t'    => __( 'Quote %s expired without an answer', 'zeplanix-flow' ),
			/* translators: %s: date */
			'quote_expired_r'    => __( 'The quote was valid until %s and the customer has not decided. Call the customer, send a new version or close the file.', 'zeplanix-flow' ),
			'quote_waiting_t'    => static function ( $a ) {
				/* translators: 1: quote number, 2: days */
				return _n( 'Quote %1$s: no answer after %2$d day', 'Quote %1$s: no answer after %2$d days', (int) ( $a[1] ?? 0 ), 'zeplanix-flow' );
			},
			/* translators: %s: date */
			'quote_waiting_r'    => __( 'Sent on %s. Call the customer or send a reminder.', 'zeplanix-flow' ),
			/* translators: %s: quote number */
			'quote_unplanned_t'  => __( 'Quote %s approved, no appointment yet', 'zeplanix-flow' ),
			/* translators: %s: date */
			'quote_unplanned_r'  => __( 'The customer approved on %s. Plan the work so the customer is not left waiting.', 'zeplanix-flow' ),
			/* translators: %s: work order number */
			'extra_waiting_t'    => __( 'Extra work waiting for the customer (%s)', 'zeplanix-flow' ),
			'extra_waiting_r'    => static function ( $a ) {
				/* translators: 1: number of lines, 2: date */
				return _n( '%1$d line of extra work has been waiting for approval since %2$s. The work order cannot be completed until the customer decides.', '%1$d lines of extra work have been waiting for approval since %2$s. The work order cannot be completed until the customer decides.', (int) ( $a[0] ?? 0 ), 'zeplanix-flow' );
			},
			/* translators: %s: work order number */
			'wo_open_t'          => __( 'Work order %s is not completed', 'zeplanix-flow' ),
			/* translators: %s: date */
			'wo_open_r_appt'     => __( 'The appointment was on %s. Complete the work order with the customer\'s signature, or cancel it.', 'zeplanix-flow' ),
			/* translators: %s: date */
			'wo_open_r_start'    => __( 'Work started on %s. Complete the work order with the customer\'s signature, or cancel it.', 'zeplanix-flow' ),
			/* translators: %s: work order number */
			'clock_t'            => __( 'The clock is still running on work order %s', 'zeplanix-flow' ),
			/* translators: 1: date and time, 2: name */
			'clock_r_name'       => __( 'Started on %1$s by %2$s. Stop the clock or correct the hours; a forgotten clock counts at most 16 hours.', 'zeplanix-flow' ),
			/* translators: %s: date and time */
			'clock_r'            => __( 'Started on %s. Stop the clock or correct the hours; a forgotten clock counts at most 16 hours.', 'zeplanix-flow' ),
			/* translators: %s: amount */
			'refund_t'           => __( 'Refund not done yet: %s', 'zeplanix-flow' ),
			'refund_r'           => __( 'The appointment was cancelled, but the paid amount has not been refunded. Flow retries every hour for up to 7 days after the payment. Check the payment in Mollie.', 'zeplanix-flow' ),
			/* translators: %s: Mollie payment id */
			'payment_check_t'    => __( 'Payment %s needs checking', 'zeplanix-flow' ),
			/* translators: %s: amount */
			'payment_check_r_pr' => __( 'Mollie reports this payment as paid, but not for the expected %s. Flow did not mark the payment request as paid. Check the payment in Mollie and refund or contact the customer.', 'zeplanix-flow' ),
			/* translators: %s: amount */
			'payment_check_r_ap' => __( 'Mollie reports this payment as paid, but not for the expected %s. Flow did not confirm the appointment. Check the payment in Mollie and refund or contact the customer.', 'zeplanix-flow' ),
			/* translators: %s: team member */
			'calendar_t'         => __( 'Calendar link of %s has a problem', 'zeplanix-flow' ),
			/* translators: %s: date and time */
			'calendar_r_copy'    => __( 'Flow uses the last good copy from %s; newer appointments in that calendar are not blocked.', 'zeplanix-flow' ),
			'calendar_r_none'    => __( 'Busy times from that calendar are not blocked yet.', 'zeplanix-flow' ),
			/* translators: %s: file number */
			'invoice_over_t'     => __( 'File %s: more invoiced than completed', 'zeplanix-flow' ),
			/* translators: %s: file number */
			'invoice_open_t'     => __( 'File %s is not fully invoiced', 'zeplanix-flow' ),
			/* translators: 1: invoiced, 2: completed */
			'invoice_over_r'     => __( 'Invoiced %1$s, but the completed work orders come to %2$s. Check whether a credit note is needed.', 'zeplanix-flow' ),
			/* translators: 1: amount still to invoice, 2: date */
			'invoice_open_r'     => __( '%1$s still to invoice for work completed on %2$s. Make the invoice in your accounting software and register its number here, or postpone it on purpose.', 'zeplanix-flow' ),
			/* translators: %s: request number */
			'request_overdue_t'  => __( 'Payment request %s is overdue', 'zeplanix-flow' ),
			/* translators: 1: amount, 2: date */
			'request_overdue_r'  => __( '%1$s is still unpaid; the due date was %2$s. Send a reminder or contact the customer. A bank transfer can take one or two working days.', 'zeplanix-flow' ),
			/* translators: %s: request number */
			'req_cancelled_t'    => __( 'Money received on cancelled payment request %s', 'zeplanix-flow' ),
			/* translators: %s: amount */
			'req_cancelled_r'    => __( '%s was received after the request was cancelled. Refund the customer or agree what happens with the money.', 'zeplanix-flow' ),
			/* translators: %s: request number */
			'req_over_t'         => __( 'Too much received on payment request %s', 'zeplanix-flow' ),
			/* translators: 1: amount received, 2: amount asked */
			'req_over_r'         => __( '%1$s was received, %2$s was asked (for example paid twice). Refund the difference or deduct it on the invoice.', 'zeplanix-flow' ),
			/* translators: %s: request number */
			'req_checkout_t'     => __( 'Online payment for %s needs checking', 'zeplanix-flow' ),
			'req_checkout_r'     => __( 'Starting the online payment gave an unclear answer. Check in Mollie whether the customer paid. If not, allow online payment again in the file.', 'zeplanix-flow' ),
			/* translators: %s: request number */
			'req_send_t'         => __( 'Payment request %s was not sent', 'zeplanix-flow' ),
			'req_send_failed_r'  => __( 'The email could not be sent. Check the email address and your mail settings, then send it again.', 'zeplanix-flow' ),
			'req_send_stuck_r'   => __( 'Sending was interrupted. Check whether the customer received the email before you send it again.', 'zeplanix-flow' ),
			/* translators: 1: service, 2: file number */
			'maint_t'            => __( 'Maintenance due: %1$s (%2$s)', 'zeplanix-flow' ),
			/* translators: 1: date last done, 2: due date */
			'maint_last_r'       => __( 'Last done on %1$s, next maintenance by %2$s.', 'zeplanix-flow' ),
			/* translators: %s: due date */
			'maint_next_r'       => __( 'Next maintenance by %s.', 'zeplanix-flow' ),
			/* translators: %s: date */
			'maint_sent_r'       => __( 'The customer got a link to plan maintenance on %s. Call the customer if no appointment follows.', 'zeplanix-flow' ),
			'maint_send_r'       => __( 'Send the customer the link from the file to plan maintenance, or plan an appointment yourself.', 'zeplanix-flow' ),
			/* translators: %s: file number */
			'close_t'            => __( 'File %s can be closed', 'zeplanix-flow' ),
			'close_r'            => __( 'All work is completed and invoiced, and nothing is waiting any more. Close the file.', 'zeplanix-flow' ),
			/* translators: %s: automation */
			'auto_ready_t'       => __( 'Message ready to send: %s', 'zeplanix-flow' ),
			/* translators: %s: email subject */
			'auto_subject_r'     => __( 'Subject: "%s". Check the message and send it, or ignore it.', 'zeplanix-flow' ),
			'auto_check_r'       => __( 'Check the message and send it, or ignore it.', 'zeplanix-flow' ),
			/* translators: %s: automation */
			'auto_failed_t'      => __( 'Message not sent: %s', 'zeplanix-flow' ),
			'auto_stuck_r'       => __( 'Sending was interrupted. Check in the file whether the customer received the message; Flow does not send it again by itself.', 'zeplanix-flow' ),
			/* translators: 1: sender, 2: email subject */
			'mail_t'             => __( 'Email from %1$s: %2$s', 'zeplanix-flow' ),
			/* translators: 1: sender, 2: email subject */
			'mail_new_t'         => __( 'Email from a new sender (%1$s): %2$s', 'zeplanix-flow' ),
			/* translators: %s: date and time */
			'mail_r'             => __( 'Received on %s. Read the email in the task and answer the customer, then mark the task as handled.', 'zeplanix-flow' ),
			/* translators: %s: email address */
			'mail_new_r'         => __( 'Flow does not know %s yet. Make a file of it if it is a customer, or ignore it.', 'zeplanix-flow' ),
			'mail_more_r'        => static function ( $a ) {
				/* translators: 1: number of emails, 2: date and time */
				return _n( '%1$d email in this conversation, the last one on %2$s.', '%1$d emails in this conversation, the last one on %2$s.', (int) ( $a[0] ?? 0 ), 'zeplanix-flow' );
			},
			/* translators: %s: email address */
			'mail_bounce_t'      => __( 'Email did not arrive at %s', 'zeplanix-flow' ),
			'mail_bounce_r'      => __( 'The mail server returned an email as undeliverable. Check the email address of the customer and contact them in another way.', 'zeplanix-flow' ),
			'mail_error_t'       => __( 'Flow cannot read the mailbox for tasks', 'zeplanix-flow' ),
			'auto_refused_r'     => __( 'The message could not be sent (no valid email address or the mail server refused it). Contact the customer in another way.', 'zeplanix-flow' ),
		);
		return $cache[ $locale ];
	}

	/**
	 * Recept omzetten naar tekst in de taal die nu actief is. Onbekende sleutel of fout recept: '' (de aanroeper valt
	 * terug op de opgeslagen tekst).
	 *
	 * @param mixed $spec Recept, lijst van recepten of ['s' => tekst].
	 * @return string
	 */
	public static function render( $spec ) {
		if ( ! is_array( $spec ) ) {
			return '';
		}
		if ( isset( $spec['s'] ) && is_scalar( $spec['s'] ) ) {
			return (string) $spec['s'];
		}
		if ( ! isset( $spec['k'] ) ) { // Lijst: delen met een spatie, lege delen weg.
			$parts = array();
			foreach ( $spec as $part ) {
				$txt = trim( self::render( $part ) );
				if ( '' !== $txt ) {
					$parts[] = $txt;
				}
			}
			return implode( ' ', $parts );
		}
		$phrases = self::phrases();
		$key     = (string) $spec['k'];
		$args    = isset( $spec['a'] ) && is_array( $spec['a'] ) ? array_values( $spec['a'] ) : array();
		if ( ! isset( $phrases[ $key ] ) ) {
			return '';
		}
		$fmt = is_callable( $phrases[ $key ] ) ? (string) call_user_func( $phrases[ $key ], $args ) : (string) $phrases[ $key ];
		$out = array();
		foreach ( $args as $arg ) {
			$out[] = self::arg( $arg );
		}
		if ( ! $out ) {
			return $fmt;
		}
		// Te weinig argumenten voor de (vertaalde) tekst: terugval in plaats van een fout (PHP 8: ValueError, 7.4: waarschuwing).
		preg_match_all( '/%(?:(\d+)\$)?[-+ 0#\']*\d*(?:\.\d+)?([bcdeEfFgGosuxX%])/', $fmt, $ph, PREG_SET_ORDER );
		$need = 0;
		$seq  = 0;
		foreach ( $ph as $x ) {
			if ( '%' === $x[2] ) {
				continue;
			}
			$need = '' !== $x[1] ? max( $need, (int) $x[1] ) : max( $need, ++$seq );
		}
		if ( count( $out ) < $need ) {
			return '';
		}
		return (string) vsprintf( $fmt, $out );
	}

	/**
	 * Aantal voor een meervoud uit het eerste argument van een recept (vraag 40): een lijst ['l' => namen] telt haar namen,
	 * al het andere telt als één (ook een recept van vóór 0.15.0-b21 met de namen als één tekst "A, B": enkelvoud zoals toen,
	 * de volgende scan schrijft het nieuwe recept).
	 *
	 * @param array $a Argumenten van het recept.
	 * @return int
	 */
	private static function count_arg( array $a ) {
		$first = $a[0] ?? '';
		if ( is_array( $first ) && isset( $first['l'] ) && is_array( $first['l'] ) ) {
			return max( 1, count( array_filter( array_map( 'strval', $first['l'] ), 'strlen' ) ) );
		}
		return 1;
	}

	/** Eén argument van een recept opmaken in de taal die nu actief is. */
	private static function arg( $a ) {
		if ( ! is_array( $a ) ) {
			return is_scalar( $a ) ? $a : '';
		}
		$type = (string) key( $a );
		$v    = current( $a );
		switch ( $type ) {
			case 'd':
				return self::when( (string) $v );
			case 'dt':
				return self::when( (string) $v, true );
			case 'day':
				return Quotes::date( (string) $v );
			case 'ap':
				return '' !== (string) $v ? Notify::when( array( 'start_gmt' => (string) $v ) ) : '';
			case 'm':
				return Catalog::money( (int) $v );
			case 'tpl':
				return Automations::label( (string) $v );
			case 'l':
				return is_array( $v ) ? wp_sprintf( '%l', array_values( array_filter( array_map( 'strval', $v ), 'strlen' ) ) ) : '';
		}
		return is_scalar( $v ) ? (string) $v : '';
	}

	/**
	 * Titel, reden en recept van een melding om op te slaan: de tekst in de taal die nu actief is (de taal van de zaak,
	 * terugval en export) en het recept als JSON (weergave in de taal van de lezer).
	 *
	 * @param mixed $title  Recept van de titel.
	 * @param mixed $reason Recept van de reden ('' = geen).
	 * @return array{title:string,reason:string,i18n:string}
	 */
	public static function texts( $title, $reason = '' ) {
		return array(
			'title'  => \Zeplanix\Flow\Core\Str::sub( self::render( $title ), 0, 255 ),
			'reason' => is_array( $reason ) ? self::render( $reason ) : (string) $reason,
			'i18n'   => (string) wp_json_encode(
				array(
					't' => $title,
					'r' => is_array( $reason ) ? $reason : array( 's' => (string) $reason ),
				),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			),
		);
	}

	/** Titel van een taak in de taal van de lezer (terugval: de opgeslagen tekst). */
	public static function title( array $t ) {
		return self::shown( $t, 't', (string) ( $t['title'] ?? '' ) );
	}

	/** Reden van een taak in de taal van de lezer (terugval: de opgeslagen tekst). */
	public static function reason( array $t ) {
		return self::shown( $t, 'r', (string) ( $t['reason'] ?? '' ) );
	}

	/** Deel van het recept weergeven, of de opgeslagen tekst. */
	private static function shown( array $t, $part, $stored ) {
		if ( empty( $t['i18n'] ) || 'manual' === ( $t['source'] ?? '' ) ) {
			return $stored;
		}
		$spec = json_decode( (string) $t['i18n'], true );
		if ( ! is_array( $spec ) || ! isset( $spec[ $part ] ) ) {
			return $stored;
		}
		$txt = self::render( $spec[ $part ] );
		return '' !== trim( $txt ) ? $txt : $stored;
	}

	/** Eén taak. */
	public static function get( $id ) {
		global $wpdb;
		$t = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'tasks' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
		return $t ? $t : null;
	}

	/* ------------------------------------------------------------------ controle */

	/**
	 * Alle regels opnieuw berekenen (vangnet in de planner, en bij het openen van "Vandaag").
	 *
	 * @param bool $force Ook als de vorige controle recent was.
	 * @return int|null Aantal huidige meldingen, of null als niet gecontroleerd (te recent).
	 */
	public static function scan( $force = false ) {
		$last = (int) get_option( self::SCAN_OPTION, 0 );
		if ( ! $force && $last > time() - self::SCAN_EVERY ) {
			return null;
		}
		update_option( self::SCAN_OPTION, time(), false );
		self::wake();
		// Teksten van meldingen altijd in de taal van de zaak, ongeacht wie (of welke taal) de controle start.
		$switched = function_exists( 'switch_to_locale' ) && determine_locale() !== get_locale() && switch_to_locale( get_locale() );
		$items    = array();
		$ok    = array();
		foreach ( self::rule_kinds() as $kind ) {
			$found = call_user_func( array( __CLASS__, 'rule_' . $kind ) );
			if ( null === $found ) { // Databasefout: deze soort niet aanraken (dicht falen: niets "opgelost" verklaren).
				continue;
			}
			$ok[] = $kind;
			foreach ( $found as $it ) {
				$it['kind'] = $kind;
				$items[]    = $it;
			}
		}
		self::sync( $items, $ok );
		if ( $switched ) {
			restore_previous_locale();
		}
		return count( $items );
	}

	/** Uitgestelde taken waarvan de tijd om is, weer openzetten. */
	public static function wake() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'tasks' ) . " SET status = 'open', snooze_until_gmt = NULL, updated_gmt = %s WHERE status = 'snoozed' AND snooze_until_gmt <= %s", Db::now(), Db::now() ) );
	}

	/**
	 * Gevonden meldingen wegschrijven. Nieuw → open; weg → resolved; terug na resolved → weer open;
	 * genegeerd blijft genegeerd.
	 *
	 * @param array    $items Meldingen (kind, subject_type, subject_id, variant, dossier_id, title, reason, action, assignee_id, due_gmt, priority).
	 * @param string[] $kinds Soorten die volledig berekend zijn (alleen die mogen als opgelost gelden).
	 */
	public static function sync( array $items, array $kinds ) {
		global $wpdb;
		$t       = Db::t( 'tasks' );
		$now     = Db::now();
		$present = array();
		foreach ( $items as $it ) {
			$key             = self::key( $it['kind'], $it['subject_type'], $it['subject_id'], (string) ( $it['variant'] ?? '' ) );
			$present[ $key ] = true;
			// Titel en reden zijn recepten (E17); een gewone tekst blijft mogelijk (oude oproepen, tests).
			$txt             = is_array( $it['title'] ) ? self::texts( $it['title'], $it['reason'] ?? '' ) : array(
				'title'  => \Zeplanix\Flow\Core\Str::sub( (string) $it['title'], 0, 255 ),
				'reason' => (string) ( $it['reason'] ?? '' ),
				'i18n'   => null,
			);
			$fields          = array(
				'dossier_id'  => empty( $it['dossier_id'] ) ? null : (int) $it['dossier_id'],
				'title'       => $txt['title'],
				'reason'      => $txt['reason'],
				'i18n'        => $txt['i18n'],
				'action'      => (string) ( $it['action'] ?? '' ),
				'priority'    => (int) ( $it['priority'] ?? 2 ),
				'assignee_id' => empty( $it['assignee_id'] ) ? null : (int) $it['assignee_id'],
				'due_gmt'     => $it['due_gmt'] ?? null,
			);
			$ins = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$t} (dossier_id, kind, source, subject_type, subject_id, dedupe_key, title, reason, i18n, action, priority, assignee_id, due_gmt, status, created_gmt, updated_gmt)
					VALUES (" . ( null === $fields['dossier_id'] ? 'NULL' : '%d' ) . ", %s, 'rule', %s, %d, %s, %s, %s, " . ( null === $fields['i18n'] ? 'NULL' : '%s' ) . ', %s, %d, ' . ( null === $fields['assignee_id'] ? 'NULL' : '%d' ) . ', ' . ( null === $fields['due_gmt'] ? 'NULL' : '%s' ) . ", 'open', %s, %s)",
					array_values(
						array_filter(
							array( $fields['dossier_id'], $it['kind'], $it['subject_type'], (int) $it['subject_id'], $key, $fields['title'], $fields['reason'], $fields['i18n'], $fields['action'], $fields['priority'], $fields['assignee_id'], $fields['due_gmt'], $now, $now ),
							static function ( $v ) {
								return null !== $v;
							}
						)
					)
				)
			);
			if ( 1 === (int) $ins ) {
				continue;
			}
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, title, reason, i18n, assignee_id, due_gmt, dossier_id FROM {$t} WHERE dedupe_key = %s", $key ), ARRAY_A );
			if ( ! $row ) {
				continue;
			}
			if ( 'resolved' === $row['status'] ) { // Het probleem is terug.
				$wpdb->update( $t, array_merge( $fields, array( 'status' => 'open', 'resolution' => '', 'snooze_until_gmt' => null, 'updated_gmt' => $now ) ), array( 'id' => (int) $row['id'], 'status' => 'resolved' ) );
			} elseif ( in_array( $row['status'], array( 'open', 'snoozed' ), true ) ) {
				// Ook een ontbrekend of ander recept telt: zo krijgen open meldingen van vóór E17 het bij de volgende controle.
				$changed = $row['title'] !== $fields['title'] || (string) $row['reason'] !== $fields['reason'] || (string) $row['i18n'] !== (string) $fields['i18n'] || (int) $row['assignee_id'] !== (int) $fields['assignee_id'] || (string) $row['due_gmt'] !== (string) $fields['due_gmt'] || (int) $row['dossier_id'] !== (int) $fields['dossier_id'];
				if ( $changed ) {
					$wpdb->update( $t, array_merge( $fields, array( 'updated_gmt' => $now ) ), array( 'id' => (int) $row['id'] ) );
				}
			}
		}
		if ( ! $kinds ) {
			return;
		}
		// Wat niet meer gevonden wordt, is opgelost. Genegeerde taken blijven zoals ze zijn.
		$in   = implode( ',', array_fill( 0, count( $kinds ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, dedupe_key, status FROM {$t} WHERE source = 'rule' AND kind IN ({$in}) AND status IN ('open','snoozed','done')", $kinds ), ARRAY_A ) ?: array();
		foreach ( $rows as $r ) {
			if ( isset( $present[ $r['dedupe_key'] ] ) ) {
				continue;
			}
			// Eerst resolution, dan status: MySQL voert de toewijzingen van links naar rechts uit en zou anders de nieuwe status
			// zien (SQLite gebruikt altijd de oude waarden; de fout bleef daar onzichtbaar).
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET resolution = CASE WHEN status = 'done' THEN 'done' ELSE 'auto' END, status = 'resolved', snooze_until_gmt = NULL, done_gmt = COALESCE(done_gmt, %s), updated_gmt = %s WHERE id = %d AND status = %s", $now, $now, (int) $r['id'], $r['status'] ) );
		}
	}

	/** Na het afsluiten van een dossier: de berekende meldingen van dat dossier meteen herberekenen. */
	public static function settle_dossier( $dossier_id ) {
		self::scan( true );
		unset( $dossier_id );
	}

	/* ------------------------------------------------------------------ regels */

	/** Begin van vandaag (lokale tijd van de site) in UTC. */
	private static function today_gmt() {
		return ( new \DateTimeImmutable( 'today', wp_timezone() ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** UTC-tijd + seconden. */
	private static function plus( $gmt, $seconds ) {
		return gmdate( 'Y-m-d H:i:s', strtotime( $gmt . ' UTC' ) + (int) $seconds );
	}

	/** Lokale datum (en uur) om te tonen. */
	public static function when( $gmt, $with_time = false ) {
		if ( ! $gmt ) {
			return '';
		}
		return wp_date( get_option( 'date_format' ) . ( $with_time ? ' ' . get_option( 'time_format' ) : '' ), strtotime( $gmt . ' UTC' ) );
	}

	/** Gebruiker achter een medewerker (verantwoordelijke), of null. */
	private static function staff_user( $staff_id ) {
		global $wpdb;
		$u = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM ' . Db::t( 'staff' ) . ' WHERE id = %d', (int) $staff_id ) );
		return $u ? $u : null;
	}

	/** Resultaat van een query, of null bij een databasefout. */
	private static function rows( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$rows             = $wpdb->get_results( $sql, ARRAY_A );
		return '' !== (string) $wpdb->last_error ? null : ( $rows ?: array() );
	}

	/**
	 * Uitval: afspraken op een afwezigheidsdag zonder vervanger of nieuw moment. Valt die dag ook een middel van de afspraak
	 * uit (vraag 32), dan is het één taak met beide oorzaken (eigen sleutel, zodat een eerder genegeerde afwezigheid de
	 * nieuwe oorzaak niet verbergt).
	 */
	private static function rule_absence() {
		global $wpdb;
		$from = wp_date( 'Y-m-d' );
		$to   = wp_date( 'Y-m-d', time() + 400 * DAY_IN_SECONDS );
		$days = self::rows( $wpdb->prepare( 'SELECT DISTINCT staff_id, day FROM ' . Db::t( 'exceptions' ) . " WHERE staff_id IS NOT NULL AND ranges = '[]' AND day BETWEEN %s AND %s ORDER BY day LIMIT 500", $from, $to ) );
		if ( null === $days ) {
			return null;
		}
		$out = array();
		foreach ( $days as $x ) {
			$who = Staff::get( (int) $x['staff_id'] );
			foreach ( Booking::affected( (int) $x['staff_id'], $x['day'], $x['day'] ) as $row ) {
				$a = $row['appointment'];
				if ( strtotime( $a['end_gmt'] . ' UTC' ) < time() ) {
					continue;
				}
				$down   = self::down_for( $a, substr( (string) $x['day'], 0, 10 ) );
				$reason = self::msg( 'absence_r', $who ? (string) $who['name'] : '' );
				if ( null === $down ) {
					return null; // Leesfout: deze soort niet aanraken.
				}
				$out[] = array(
					'subject_type' => 'appointment',
					'subject_id'   => (int) $a['id'],
					'variant'      => 's' . (int) $a['staff_id'] . ( $down ? 'r' : '' ),
					'dossier_id'   => (int) $a['dossier_id'],
					'title'        => self::msg( 'absence_t', (string) $a['item_name'], array( 'ap' => (string) $a['start_gmt'] ) ),
					'reason'       => $down ? array( $reason, self::msg( 'absence_down_r', array( 'l' => $down ) ) ) : $reason,
					'action'       => 'cover:' . (int) $x['staff_id'] . '_' . $x['day'] . '_' . $x['day'],
					'priority'     => 1,
					'due_gmt'      => self::plus( $a['start_gmt'], -DAY_IN_SECONDS ),
				);
			}
		}
		return $out;
	}

	/**
	 * Uitgevallen middel (vraag 32): bevestigde of nog te betalen afspraken die nog niet begonnen zijn en een middel nodig
	 * hebben dat die dag buiten gebruik is ("Vandaag buiten gebruik"). Bij de klant gebeurt niets vanzelf: de planner vraagt
	 * een nieuw moment of negeert met reden (bv. reservetoestel). Is de medewerker die dag ook afwezig, dan staat de
	 * afspraak in de taak van rule_absence (samengevoegd). Komt het middel terug in gebruik, dan lost de taak vanzelf op.
	 */
	private static function rule_resource_down() {
		global $wpdb;
		$from = wp_date( 'Y-m-d' );
		$to   = wp_date( 'Y-m-d', time() + 400 * DAY_IN_SECONDS );
		$days = self::rows( $wpdb->prepare( 'SELECT DISTINCT day FROM ' . Db::t( 'exceptions' ) . ' WHERE resource_id IS NOT NULL AND day BETWEEN %s AND %s ORDER BY day LIMIT 100', $from, $to ) );
		if ( null === $days ) {
			return null;
		}
		$tz  = wp_timezone();
		$utc = new \DateTimeZone( 'UTC' );
		$now = Db::now();
		$out = array();
		foreach ( $days as $x ) {
			$day = substr( (string) $x['day'], 0, 10 );
			$a0  = ( new \DateTimeImmutable( $day . ' 00:00:00', $tz ) )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
			$b0  = ( new \DateTimeImmutable( $day . ' 00:00:00', $tz ) )->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
			$ids = self::rows(
				$wpdb->prepare(
					'SELECT DISTINCT a.id FROM ' . Db::t( 'appointments' ) . ' a JOIN ' . Db::t( 'appointment_resources' ) . ' ar ON ar.appointment_id = a.id JOIN ' . Db::t( 'exceptions' ) . " e ON e.resource_id = ar.resource_id AND e.day = %s WHERE a.status IN ('confirmed','pending_payment') AND a.start_gmt >= %s AND a.start_gmt < %s AND a.start_gmt > %s ORDER BY a.id LIMIT 500",
					$day,
					$a0,
					$b0,
					$now
				)
			);
			if ( null === $ids ) {
				return null;
			}
			foreach ( $ids as $r ) {
				$a = Booking::get( (int) $r['id'] );
				if ( ! $a ) {
					continue;
				}
				$absent = self::rows( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'exceptions' ) . " WHERE staff_id = %d AND day = %s AND ranges = '[]' LIMIT 1", (int) $a['staff_id'], $day ) );
				$down   = self::down_for( $a, $day );
				if ( null === $absent || null === $down ) {
					return null;
				}
				if ( $absent || ! $down ) {
					continue; // Samengevoegd in de taak van de afwezigheid, of intussen weer in gebruik.
				}
				$out[] = array(
					'subject_type' => 'appointment',
					'subject_id'   => (int) $a['id'],
					'variant'      => 'r' . $day,
					'dossier_id'   => (int) $a['dossier_id'],
					'title'        => self::msg( 'down_t', array( 'l' => $down ), (string) $a['item_name'], array( 'ap' => (string) $a['start_gmt'] ) ),
					'reason'       => self::msg( 'down_r', array( 'l' => $down ) ),
					'action'       => 'ask:' . (int) $a['id'],
					'priority'     => 1,
					'due_gmt'      => (string) $a['start_gmt'],
				);
			}
		}
		return $out;
	}

	/**
	 * Namen van de middelen van een afspraak die op die (lokale) dag uitgevallen zijn, alleen als de afspraak nog niet
	 * begonnen is (een lopende afspraak verplaatsen kan niet meer).
	 *
	 * @param array  $a   Afspraak.
	 * @param string $day Y-m-d (lokaal).
	 * @return string[]|null null bij een leesfout.
	 */
	private static function down_for( array $a, $day ) {
		global $wpdb;
		if ( strtotime( $a['start_gmt'] . ' UTC' ) <= time() ) {
			return array();
		}
		$rows = self::rows( $wpdb->prepare( 'SELECT DISTINCT r.id, r.name FROM ' . Db::t( 'appointment_resources' ) . ' ar JOIN ' . Db::t( 'exceptions' ) . ' e ON e.resource_id = ar.resource_id AND e.day = %s JOIN ' . Db::t( 'resources' ) . ' r ON r.id = ar.resource_id WHERE ar.appointment_id = %d ORDER BY r.name, r.id', $day, (int) $a['id'] ) );
		return null === $rows ? null : array_map( static function ( $r ) { return (string) $r['name']; }, $rows );
	}

	/**
	 * Namen van de middelen van een afspraak die op haar (lokale) dag buiten gebruik zijn; leeg als de afspraak al begonnen
	 * is of bij een leesfout. Voor de conceptberichten van de uitvalpagina (b19: samengevoegde taak, toestel vermelden).
	 *
	 * @param array $a Afspraak (id, start_gmt).
	 * @return string[]
	 */
	public static function down_names( array $a ) {
		if ( empty( $a['id'] ) || empty( $a['start_gmt'] ) ) {
			return array();
		}
		$day = wp_date( 'Y-m-d', strtotime( $a['start_gmt'] . ' UTC' ) );
		return (array) self::down_for( $a, (string) $day );
	}

	/** Offertes die verlopen zijn zonder beslissing van de klant. */
	private static function rule_quote_expired() {
		global $wpdb;
		$rows = self::rows( $wpdb->prepare( 'SELECT id, dossier_id, number, current_version, valid_until, created_by FROM ' . Db::t( 'quotes' ) . " WHERE status = 'sent' AND valid_until IS NOT NULL AND valid_until < %s ORDER BY valid_until LIMIT 500", wp_date( 'Y-m-d' ) ) );
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $q ) {
			$out[] = array(
				'subject_type' => 'quote',
				'subject_id'   => (int) $q['id'],
				'variant'      => 'v' . (int) $q['current_version'] . ':' . $q['valid_until'],
				'dossier_id'   => (int) $q['dossier_id'],
				'title'        => self::msg( 'quote_expired_t', (string) $q['number'] ),
				'reason'       => self::msg( 'quote_expired_r', array( 'day' => (string) $q['valid_until'] ) ),
				'action'       => 'quote',
				'priority'     => 2,
				'assignee_id'  => $q['created_by'] ? (int) $q['created_by'] : null,
				'due_gmt'      => ( new \DateTimeImmutable( $q['valid_until'] . ' 00:00:00', wp_timezone() ) )->modify( '+1 day' )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
			);
		}
		return $out;
	}

	/** Offertes zonder antwoord na x dagen (instelling task_quote_days). */
	private static function rule_quote_waiting() {
		global $wpdb;
		$days = max( 1, (int) Util::setting( 'task_quote_days' ) );
		$rows = self::rows(
			$wpdb->prepare(
				'SELECT q.id, q.dossier_id, q.number, q.current_version, q.created_by, v.sent_gmt FROM ' . Db::t( 'quotes' ) . ' q JOIN ' . Db::t( 'quote_versions' ) . " v ON v.quote_id = q.id AND v.version = q.current_version
				WHERE q.status = 'sent' AND ( q.valid_until IS NULL OR q.valid_until >= %s ) AND v.sent_gmt <= %s ORDER BY v.sent_gmt LIMIT 500",
				wp_date( 'Y-m-d' ),
				gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
			)
		);
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $q ) {
			$out[] = array(
				'subject_type' => 'quote',
				'subject_id'   => (int) $q['id'],
				'variant'      => 'v' . (int) $q['current_version'],
				'dossier_id'   => (int) $q['dossier_id'],
				'title'        => self::msg( 'quote_waiting_t', (string) $q['number'], $days ),
				'reason'       => self::msg( 'quote_waiting_r', array( 'd' => (string) $q['sent_gmt'] ) ),
				'action'       => 'quote',
				'priority'     => 2,
				'assignee_id'  => $q['created_by'] ? (int) $q['created_by'] : null,
				'due_gmt'      => self::plus( $q['sent_gmt'], $days * DAY_IN_SECONDS ),
			);
		}
		return $out;
	}

	/** Aanvaarde offertes zonder afspraak na x dagen (instelling task_plan_days). */
	private static function rule_quote_unplanned() {
		global $wpdb;
		$days = max( 0, (int) Util::setting( 'task_plan_days' ) );
		$rows = self::rows(
			$wpdb->prepare(
				'SELECT q.id, q.dossier_id, q.number, q.accepted_version, q.created_by, MAX(ap.created_gmt) AS accepted_gmt FROM ' . Db::t( 'quotes' ) . ' q
				JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = q.dossier_id
				JOIN ' . Db::t( 'approvals' ) . " ap ON ap.subject_type = 'quote' AND ap.subject_id = q.id AND ap.version = q.accepted_version AND ap.decision = 'accepted'
				WHERE q.status = 'accepted' AND d.stage = 'accepted' GROUP BY q.id, q.dossier_id, q.number, q.accepted_version, q.created_by HAVING MAX(ap.created_gmt) <= %s LIMIT 500",
				gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
			)
		);
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $q ) {
			$out[] = array(
				'subject_type' => 'quote',
				'subject_id'   => (int) $q['id'],
				'variant'      => 'a' . (int) $q['accepted_version'],
				'dossier_id'   => (int) $q['dossier_id'],
				'title'        => self::msg( 'quote_unplanned_t', (string) $q['number'] ),
				'reason'       => self::msg( 'quote_unplanned_r', array( 'd' => (string) $q['accepted_gmt'] ) ),
				'action'       => 'plan',
				'priority'     => 2,
				'assignee_id'  => $q['created_by'] ? (int) $q['created_by'] : null,
				'due_gmt'      => self::plus( $q['accepted_gmt'], $days * DAY_IN_SECONDS ),
			);
		}
		return $out;
	}

	/** Meerwerk dat langer dan een dag op het akkoord van de klant wacht. */
	private static function rule_extra_waiting() {
		global $wpdb;
		$rows = self::rows(
			$wpdb->prepare(
				'SELECT w.id, w.dossier_id, w.number, w.staff_id, w.extra_round, COUNT(l.id) AS n, MIN(l.created_gmt) AS since FROM ' . Db::t( 'workorders' ) . ' w JOIN ' . Db::t( 'workorder_lines' ) . " l ON l.workorder_id = w.id AND l.state = 'pending'
				WHERE w.status IN ('planned','in_progress') GROUP BY w.id, w.dossier_id, w.number, w.staff_id, w.extra_round HAVING MIN(l.created_gmt) <= %s LIMIT 500",
				gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS )
			)
		);
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $w ) {
			$n     = (int) $w['n'];
			$out[] = array(
				'subject_type' => 'workorder',
				'subject_id'   => (int) $w['id'],
				'variant'      => 'r' . (int) $w['extra_round'],
				'dossier_id'   => (int) $w['dossier_id'],
				'title'        => self::msg( 'extra_waiting_t', (string) $w['number'] ),
				'reason'       => self::msg( 'extra_waiting_r', $n, array( 'd' => (string) $w['since'] ) ),
				'action'       => 'workorder',
				'priority'     => 2,
				'assignee_id'  => $w['staff_id'] ? self::staff_user( (int) $w['staff_id'] ) : null,
				'due_gmt'      => self::plus( $w['since'], DAY_IN_SECONDS ),
			);
		}
		return $out;
	}

	/** Werkbonnen die na de afspraakdag nog openstaan. */
	private static function rule_wo_open() {
		global $wpdb;
		$today = self::today_gmt();
		$rows  = self::rows(
			$wpdb->prepare(
				'SELECT w.id, w.dossier_id, w.number, w.staff_id, w.started_gmt, a.end_gmt FROM ' . Db::t( 'workorders' ) . ' w LEFT JOIN ' . Db::t( 'appointments' ) . " a ON a.id = w.appointment_id
				WHERE w.status IN ('planned','in_progress') AND ( ( a.id IS NOT NULL AND a.end_gmt < %s ) OR ( a.id IS NULL AND w.started_gmt IS NOT NULL AND w.started_gmt < %s ) ) LIMIT 500",
				$today,
				self::plus( $today, -2 * DAY_IN_SECONDS )
			)
		);
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $w ) {
			$ref   = $w['end_gmt'] ? $w['end_gmt'] : $w['started_gmt'];
			$out[] = array(
				'subject_type' => 'workorder',
				'subject_id'   => (int) $w['id'],
				'variant'      => '',
				'dossier_id'   => (int) $w['dossier_id'],
				'title'        => self::msg( 'wo_open_t', (string) $w['number'] ),
				'reason'       => $w['end_gmt']
					? self::msg( 'wo_open_r_appt', array( 'd' => (string) $w['end_gmt'] ) )
					: self::msg( 'wo_open_r_start', array( 'd' => (string) $w['started_gmt'] ) ),
				'action'       => 'workorder',
				'priority'     => 2,
				'assignee_id'  => $w['staff_id'] ? self::staff_user( (int) $w['staff_id'] ) : null,
				'due_gmt'      => self::plus( $ref, DAY_IN_SECONDS ),
			);
		}
		return $out;
	}

	/** Klok die nog loopt van een vorige dag of langer dan 10 uur. */
	private static function rule_clock_running() {
		global $wpdb;
		$rows = self::rows(
			$wpdb->prepare(
				'SELECT w.id, w.dossier_id, w.number, w.clock_gmt, w.clock_staff, w.clock_user, s.name, s.user_id, u.display_name FROM ' . Db::t( 'workorders' ) . ' w LEFT JOIN ' . Db::t( 'staff' ) . " s ON s.id = w.clock_staff LEFT JOIN {$wpdb->users} u ON u.ID = w.clock_user
				WHERE w.clock_gmt IS NOT NULL AND w.status IN ('planned','in_progress') AND ( w.clock_gmt < %s OR w.clock_gmt < %s ) LIMIT 500",
				self::today_gmt(),
				gmdate( 'Y-m-d H:i:s', time() - 10 * HOUR_IN_SECONDS )
			)
		);
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $w ) {
			// Zonder medewerkersrecord (eigenaar die zelf de klok startte): naam en verantwoordelijke = die gebruiker.
			if ( '' === (string) $w['name'] && '' !== (string) $w['display_name'] ) {
				$w['name']    = (string) $w['display_name'];
				$w['user_id'] = (int) $w['clock_user'];
			}
			$out[] = array(
				'subject_type' => 'workorder',
				'subject_id'   => (int) $w['id'],
				'variant'      => 'c' . $w['clock_gmt'],
				'dossier_id'   => (int) $w['dossier_id'],
				'title'        => self::msg( 'clock_t', (string) $w['number'] ),
				'reason'       => '' !== (string) $w['name']
					? self::msg( 'clock_r_name', array( 'dt' => (string) $w['clock_gmt'] ), (string) $w['name'] )
					: self::msg( 'clock_r', array( 'dt' => (string) $w['clock_gmt'] ) ),
				'action'       => 'workorder',
				'priority'     => 1,
				'assignee_id'  => $w['user_id'] ? (int) $w['user_id'] : null,
				'due_gmt'      => $w['clock_gmt'],
			);
		}
		return $out;
	}

	/** Geannuleerde afspraak met betaald bedrag dat nog niet (volledig) teruggestort is. */
	private static function rule_refund_failed() {
		global $wpdb;
		$rows = self::rows(
			$wpdb->prepare(
				'SELECT p.id, p.dossier_id, p.amount_cents, p.refunded_cents, p.updated_gmt FROM ' . Db::t( 'payments' ) . ' p JOIN ' . Db::t( 'appointments' ) . " a ON a.id = p.subject_id
				WHERE p.subject_type = 'appointment' AND p.status = 'paid' AND p.refunded_cents < p.amount_cents AND a.status = 'cancelled' AND p.updated_gmt <= %s LIMIT 500",
				gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS )
			)
		);
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $p ) {
			$out[] = array(
				'subject_type' => 'payment',
				'subject_id'   => (int) $p['id'],
				'variant'      => '',
				'dossier_id'   => (int) $p['dossier_id'],
				'title'        => self::msg( 'refund_t', array( 'm' => (int) $p['amount_cents'] - (int) $p['refunded_cents'] ) ),
				'reason'       => self::msg( 'refund_r' ),
				'action'       => 'dossier',
				'priority'     => 1,
				'due_gmt'      => $p['updated_gmt'],
			);
		}
		return $out;
	}

	/** Betaling met een ander bedrag of een andere munt dan gevraagd: niet bevestigd, nakijken in Mollie. */
	private static function rule_payment_check() {
		global $wpdb;
		$rows = self::rows( 'SELECT id, dossier_id, subject_type, provider_ref, amount_cents, updated_gmt FROM ' . Db::t( 'payments' ) . " WHERE status = 'mismatch' LIMIT 200" );
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $p ) {
			$out[] = array(
				'subject_type' => 'payment',
				'subject_id'   => (int) $p['id'],
				'variant'      => '',
				'dossier_id'   => (int) $p['dossier_id'],
				'title'        => self::msg( 'payment_check_t', (string) $p['provider_ref'] ),
				'reason'       => self::msg( 'payment_request' === ( $p['subject_type'] ?? '' ) ? 'payment_check_r_pr' : 'payment_check_r_ap', array( 'm' => (int) $p['amount_cents'] ) ),
				'action'       => 'dossier',
				'priority'     => 1,
				'due_gmt'      => $p['updated_gmt'],
			);
		}
		return $out;
	}

	/** Agendakoppeling met een probleem. */
	private static function rule_calendar() {
		global $wpdb;
		$rows = self::rows( 'SELECT id, name, ical_error, ical_synced_gmt, updated_gmt FROM ' . Db::t( 'staff' ) . " WHERE status = 'active' AND ical_error <> '' LIMIT 200" );
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $s ) {
			$out[] = array(
				'subject_type' => 'staff',
				'subject_id'   => (int) $s['id'],
				'variant'      => '',
				'dossier_id'   => 0,
				'title'        => self::msg( 'calendar_t', (string) $s['name'] ),
				// De foutmelding van de agendakoppeling is opgeslagen tekst (taal van het moment van ophalen).
				'reason'       => array(
					array( 's' => (string) $s['ical_error'] ),
					$s['ical_synced_gmt'] ? self::msg( 'calendar_r_copy', array( 'dt' => (string) $s['ical_synced_gmt'] ) ) : self::msg( 'calendar_r_none' ),
				),
				'action'       => 'staff',
				'priority'     => 2,
				'due_gmt'      => $s['updated_gmt'],
			);
		}
		return $out;
	}

	/** Postvak voor taken (C7) faalt meerdere keren op rij: één taak voor de eigenaar, lost vanzelf op als het weer werkt. */
	private static function rule_mail_error() {
		$s = MailStore::settings();
		if ( ! (int) $s['active'] || (int) $s['fails'] < MailStore::FAILS_TASK ) {
			return array();
		}
		return array(
			array(
				'subject_type' => 'mailbox',
				'subject_id'   => 0,
				'variant'      => (string) $s['mailbox'],
				'dossier_id'   => 0,
				'title'        => self::msg( 'mail_error_t' ),
				// De foutmelding van de server is opgeslagen tekst (taal van het moment van ophalen).
				'reason'       => array( array( 's' => (string) $s['error'] ) ),
				'action'       => 'settings',
				'priority'     => 2,
				'due_gmt'      => null,
			),
		);
	}

	/** Vergeten facturatie: afgeronde werkbonnen die (na x dagen) niet of niet volledig gefactureerd zijn. */
	private static function rule_not_invoiced() {
		global $wpdb;
		$days = max( 0, (int) Util::setting( 'task_invoice_days' ) );
		$rows = self::rows(
			$wpdb->prepare(
				'SELECT d.id, d.number, MAX(w.finished_gmt) AS finished FROM ' . Db::t( 'dossiers' ) . ' d JOIN ' . Db::t( 'workorders' ) . " w ON w.dossier_id = d.id AND w.status = 'done'
				WHERE d.stage <> 'cancelled' AND d.billing_mode <> 'skip' GROUP BY d.id, d.number HAVING MAX(w.finished_gmt) <= %s AND MAX(w.finished_gmt) >= %s LIMIT 500",
				gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
				Billing::since()
			)
		);
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $d ) {
			$s = Billing::summary( (int) $d['id'] );
			if ( ! in_array( $s['state'], array( 'open', 'partial', 'over' ), true ) ) {
				continue;
			}
			$over  = 'over' === $s['state'];
			$out[] = array(
				'subject_type' => 'dossier',
				'subject_id'   => (int) $d['id'],
				'variant'      => 'b' . $s['expected'] . ( $over ? ':over' : '' ),
				'dossier_id'   => (int) $d['id'],
				'title'        => self::msg( $over ? 'invoice_over_t' : 'invoice_open_t', (string) $d['number'] ),
				'reason'       => $over
					? self::msg( 'invoice_over_r', array( 'm' => (int) $s['invoiced'] ), array( 'm' => (int) $s['expected'] ) )
					: self::msg( 'invoice_open_r', array( 'm' => (int) $s['open'] ), array( 'd' => (string) $s['finished'] ) ),
				'action'       => 'billing',
				'priority'     => $over ? 1 : 2,
				'due_gmt'      => self::plus( $d['finished'], $days * DAY_IN_SECONDS ),
			);
		}
		return $out;
	}

	/** Betaalverzoek verstuurd, vervaldag voorbij en nog niet (volledig) betaald: opvolgen (planner). */
	private static function rule_request_overdue() {
		global $wpdb;
		$rows = self::rows(
			$wpdb->prepare(
				'SELECT id, dossier_id, number, amount_cents, due_day FROM ' . Db::t( 'payment_requests' ) . " WHERE status = 'open' AND send_state = 'sent' AND due_day < %s LIMIT 500",
				wp_date( 'Y-m-d' )
			)
		);
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$left  = PaymentRequests::remaining( $r );
			$out[] = array(
				'subject_type' => 'payment_request',
				'subject_id'   => (int) $r['id'],
				'variant'      => (string) $r['due_day'],
				'dossier_id'   => (int) $r['dossier_id'],
				'title'        => self::msg( 'request_overdue_t', (string) $r['number'] ),
				'reason'       => self::msg( 'request_overdue_r', array( 'm' => (int) $left ), array( 'day' => (string) $r['due_day'] ) ),
				'action'       => 'request',
				'priority'     => 2,
				// Vervaldag ligt in het verleden: day_start_gmt gaf daar '' (op MySQL 0000-00-00 als uiterste datum).
				'due_gmt'      => self::local_gmt( (string) $r['due_day'] ),
			);
		}
		return $out;
	}

	/**
	 * Betaalverzoeken die de eigenaar moet nakijken (geld): online start onduidelijk (ouder dan het herhaalvenster),
	 * e-mail niet vertrokken of onderbroken, geld ontvangen op een geannuleerd verzoek, of meer ontvangen dan gevraagd.
	 */
	private static function rule_request_check() {
		global $wpdb;
		$t    = Db::t( 'payment_requests' );
		$rows = self::rows(
			$wpdb->prepare(
				'SELECT r.*, COALESCE(SUM(CASE WHEN p.status = \'paid\' THEN p.amount_cents - p.refunded_cents ELSE 0 END), 0) AS got FROM ' . $t . ' r LEFT JOIN ' . Db::t( 'payments' ) . " p ON p.subject_type = 'payment_request' AND p.subject_id = r.id
				GROUP BY r.id
				HAVING ( r.status = 'open' AND ( ( r.checkout_state IN ('unknown','creating') AND r.checkout_gmt <= %s ) OR r.send_state = 'failed' OR ( r.send_state = 'sending' AND r.updated_gmt <= %s ) ) )
					OR ( r.status = 'cancelled' AND COALESCE(SUM(CASE WHEN p.status = 'paid' THEN p.amount_cents - p.refunded_cents ELSE 0 END), 0) > 0 )
					OR COALESCE(SUM(CASE WHEN p.status = 'paid' THEN p.amount_cents - p.refunded_cents ELSE 0 END), 0) > r.amount_cents
				LIMIT 500",
				gmdate( 'Y-m-d H:i:s', time() - PaymentRequests::RETRY_WINDOW ),
				gmdate( 'Y-m-d H:i:s', time() - PaymentRequests::SEND_STALE )
			)
		);
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$got  = (int) $r['got'];
			$item = array(
				'subject_type' => 'payment_request',
				'subject_id'   => (int) $r['id'],
				'dossier_id'   => (int) $r['dossier_id'],
				'action'       => 'request',
				'priority'     => 1,
				'due_gmt'      => $r['updated_gmt'],
			);
			if ( 'cancelled' === $r['status'] && $got > 0 ) {
				$item['title']   = self::msg( 'req_cancelled_t', (string) $r['number'] );
				$item['reason']  = self::msg( 'req_cancelled_r', array( 'm' => $got ) );
				$item['variant'] = 'cancelled:' . $got;
			} elseif ( $got > (int) $r['amount_cents'] ) {
				$item['title']   = self::msg( 'req_over_t', (string) $r['number'] );
				$item['reason']  = self::msg( 'req_over_r', array( 'm' => $got ), array( 'm' => (int) $r['amount_cents'] ) );
				$item['variant'] = 'over:' . $got;
			} elseif ( 'open' !== $r['status'] ) {
				continue;
			} elseif ( in_array( $r['checkout_state'], array( 'unknown', 'creating' ), true ) ) {
				$item['title']   = self::msg( 'req_checkout_t', (string) $r['number'] );
				$item['reason']  = self::msg( 'req_checkout_r' );
				$item['variant'] = 'checkout:' . (int) $r['checkout_attempt'];
			} else {
				$item['title']   = self::msg( 'req_send_t', (string) $r['number'] );
				$item['reason']  = self::msg( 'failed' === $r['send_state'] ? 'req_send_failed_r' : 'req_send_stuck_r' );
				$item['variant'] = 'send:' . (int) $r['send_attempt'];
				$item['priority'] = 2;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Onderhoud (M8): een actieve reeks waarvan de vervaldatum binnen task_maint_days valt (of voorbij is) en waarvoor nog
	 * geen afspraak bestaat. Variant = vervaldatum: een volgende ronde is een nieuw voorval; een geboekte afspraak, een
	 * nieuwe afgeronde werkbon (datum schuift) of een gestopte reeks lost de melding op.
	 */
	private static function rule_maintenance_due() {
		global $wpdb;
		$days = max( 0, min( 365, (int) Util::setting( 'task_maint_days' ) ) );
		$rows = self::rows(
			$wpdb->prepare(
				'SELECT s.id, s.dossier_id, s.next_due, s.last_done, s.item_id, c.name AS item_name, d.number FROM ' . Db::t( 'series' ) . ' s LEFT JOIN ' . Db::t( 'catalog' ) . ' c ON c.id = s.item_id JOIN ' . Db::t( 'dossiers' ) . " d ON d.id = s.dossier_id
				WHERE s.status = 'active' AND s.next_due IS NOT NULL AND s.next_due <= %s
				AND NOT EXISTS ( SELECT 1 FROM " . Db::t( 'appointments' ) . " a WHERE a.series_id = s.id AND ( a.status IN ('pending_payment','held','confirmed','needs_reschedule') OR ( a.status = 'done' AND a.start_gmt >= COALESCE(s.last_done, '1970-01-01') ) ) )
				ORDER BY s.next_due LIMIT 500",
				wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS )
			)
		);
		if ( null === $rows ) {
			return null;
		}
		$today = wp_date( 'Y-m-d' );
		$out   = array();
		foreach ( $rows as $s ) {
			$sent = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT r.done_gmt FROM ' . Db::t( 'automation_runs' ) . " r WHERE r.subject_type = 'series' AND r.subject_id = %d AND r.status = 'done' AND r.result LIKE %s ORDER BY r.id DESC LIMIT 1", (int) $s['id'], '%' . $wpdb->esc_like( '"v":"' . $s['next_due'] . '"' ) . '%' ) );
			$why   = '' !== $sent ? self::msg( 'maint_sent_r', array( 'd' => $sent ) ) : self::msg( 'maint_send_r' );
			$out[] = array(
				'subject_type' => 'series',
				'subject_id'   => (int) $s['id'],
				'variant'      => (string) $s['next_due'],
				'dossier_id'   => (int) $s['dossier_id'],
				'title'        => self::msg( 'maint_t', (string) $s['item_name'], (string) $s['number'] ),
				'reason'       => array(
					$s['last_done']
						? self::msg( 'maint_last_r', array( 'day' => (string) $s['last_done'] ), array( 'day' => (string) $s['next_due'] ) )
						: self::msg( 'maint_next_r', array( 'day' => (string) $s['next_due'] ) ),
					$why,
				),
				'action'       => 'maintenance',
				'priority'     => $s['next_due'] < $today ? 1 : 2,
				'due_gmt'      => self::local_gmt( (string) $s['next_due'] ),
			);
		}
		return $out;
	}

	/** Afgewerkte dossiers waarin niets meer openstaat: klaar om af te sluiten. */
	private static function rule_dossier_close() {
		global $wpdb;
		$rows = self::rows( 'SELECT id, number, updated_gmt FROM ' . Db::t( 'dossiers' ) . " WHERE stage = 'done' ORDER BY updated_gmt LIMIT 500" );
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $d ) {
			if ( Dossiers::close_blockers( (int) $d['id'] ) ) {
				continue;
			}
			$out[] = array(
				'subject_type' => 'dossier',
				'subject_id'   => (int) $d['id'],
				'variant'      => '',
				'dossier_id'   => (int) $d['id'],
				'title'        => self::msg( 'close_t', (string) $d['number'] ),
				'reason'       => self::msg( 'close_r' ),
				'action'       => 'close',
				'priority'     => 3,
				'due_gmt'      => $d['updated_gmt'],
			);
		}
		return $out;
	}

	/* ------------------------------------------------------------------ rechten */

	/** Mag de huidige gebruiker deze taak zien? */
	public static function can_see( array $t ) {
		$kinds = self::kinds();
		if ( ! empty( $kinds[ $t['kind'] ]['owner'] ) && ! current_user_can( Access::OWNER ) ) {
			return false;
		}
		if ( Access::can_plan() ) {
			return true;
		}
		return current_user_can( Access::WORK ) && get_current_user_id() && (int) $t['assignee_id'] === get_current_user_id();
	}

	/** Mag de huidige gebruiker deze taak afhandelen of uitstellen? Negeren en heropenen: alleen planner. */
	public static function can_act( array $t, $what ) {
		if ( ! self::can_see( $t ) ) {
			return false;
		}
		if ( Access::can_plan() ) {
			return true;
		}
		return in_array( $what, array( 'done', 'snooze' ), true );
	}

	/** Fout "geen toegang". */
	private static function denied() {
		return new \WP_Error( 'denied', __( 'You are not allowed to change this task.', 'zeplanix-flow' ), array( 'status' => 403 ) );
	}

	/** Taak ophalen en het recht controleren. */
	private static function actionable( $id, $what ) {
		$t = self::get( $id );
		if ( ! $t ) {
			return new \WP_Error( 'task', __( 'Task not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		return self::can_act( $t, $what ) ? $t : self::denied();
	}

	/* ------------------------------------------------------------------ acties */

	/**
	 * Afgehandeld. Bij een berekende melding: ze komt niet terug zolang het probleem hetzelfde blijft.
	 *
	 * @return true|\WP_Error
	 */
	public static function done( $id, $note = '' ) {
		global $wpdb;
		$t = self::actionable( $id, 'done' );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		if ( 'automation' === $t['kind'] && $t['run_id'] ) {
			$run = Automations::run( (int) $t['run_id'] );
			if ( $run && 'approval' === $run['status'] ) {
				return new \WP_Error( 'automation', __( 'Send or ignore this message.', 'zeplanix-flow' ), array( 'status' => 409 ) );
			}
		}
		$now = Db::now();
		$n   = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'tasks' ) . " SET status = 'done', resolution = 'done', note = %s, decided_by = %d, decided_gmt = %s, done_gmt = %s, snooze_until_gmt = NULL, updated_gmt = %s WHERE id = %d AND status IN ('open','snoozed')", \Zeplanix\Flow\Core\Str::sub( sanitize_textarea_field( (string) $note ), 0, 1000 ), get_current_user_id(), $now, $now, $now, (int) $t['id'] ) );
		if ( 1 !== $n ) {
			return self::stale();
		}
		Util::audit( $t['dossier_id'] ? (int) $t['dossier_id'] : null, 'task.done', array( 'kind' => $t['kind'] ), 'task', (int) $t['id'] );
		return true;
	}

	/**
	 * Gemotiveerd negeren: een uitzondering. Ze komt niet terug.
	 *
	 * @return true|\WP_Error
	 */
	public static function ignore( $id, $reason ) {
		global $wpdb;
		$t = self::actionable( $id, 'ignore' );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		$reason = trim( \Zeplanix\Flow\Core\Str::sub( sanitize_textarea_field( (string) $reason ), 0, 1000 ) );
		if ( \Zeplanix\Flow\Core\Str::len( $reason ) < 3 ) {
			return new \WP_Error( 'reason', __( 'Write briefly why this can be ignored.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$now = Db::now();
		$n   = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'tasks' ) . " SET status = 'ignored', resolution = 'ignored', note = %s, decided_by = %d, decided_gmt = %s, done_gmt = %s, snooze_until_gmt = NULL, updated_gmt = %s WHERE id = %d AND status IN ('open','snoozed')", $reason, get_current_user_id(), $now, $now, $now, (int) $t['id'] ) );
		if ( 1 !== $n ) {
			return self::stale();
		}
		if ( 'automation' === $t['kind'] && $t['run_id'] ) {
			Automations::skip( (int) $t['run_id'], 'ignored' );
		}
		Util::audit( $t['dossier_id'] ? (int) $t['dossier_id'] : null, 'task.ignored', array( 'kind' => $t['kind'] ), 'task', (int) $t['id'] );
		return true;
	}

	/**
	 * Uitgevallen middel (vraag 32): de planner vraagt de klant een nieuw moment te kiezen, met het bericht dat hij net
	 * gelezen (en eventueel aangepast) heeft. Alleen voor een bevestigde afspraak; een tweede klik doet niets dubbel
	 * (Booking::ask_new_time wijzigt alleen een bevestigde afspraak). Daarna lost de taak vanzelf op.
	 *
	 * @param int    $id      Taak.
	 * @param string $subject Onderwerp.
	 * @param string $text    Bericht.
	 * @return true|\WP_Error
	 */
	public static function ask_new_time( $id, $subject, $text ) {
		$t = self::actionable( $id, 'ask' );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		if ( 'resource_down' !== $t['kind'] || 'appointment' !== $t['subject_type'] || ! in_array( $t['status'], array( 'open', 'snoozed' ), true ) ) {
			return self::stale();
		}
		$subject = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_text_field( (string) $subject ) ), 0, 190 );
		$text    = trim( sanitize_textarea_field( (string) $text ) );
		if ( '' === $subject || '' === $text ) {
			return new \WP_Error( 'message', __( 'The subject and the message to the customer cannot be empty.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		if ( ! Booking::ask_new_time( (int) $t['subject_id'], array( 'subject' => $subject, 'text' => $text ) ) ) {
			return self::stale();
		}
		Util::audit( $t['dossier_id'] ? (int) $t['dossier_id'] : null, 'task.asked_new_time', array( 'kind' => $t['kind'] ), 'task', (int) $t['id'] );
		self::scan( true ); // De afspraak wacht nu op de klant: de taak is meteen opgelost.
		return true;
	}

	/**
	 * Begin van een dag (site-tijdzone) als UTC, voor "uitstellen tot een datum". Alleen morgen tot een jaar vooruit.
	 *
	 * @param string $ymd Datum JJJJ-MM-DD.
	 * @return string UTC-tijdstip, of '' als de datum niet kan.
	 */
	/**
	 * Begin van een dag in de tijdzone van de site, in UTC, zonder grenzen (uiterste datum van een melding). null bij een
	 * ongeldige datum. (day_start_gmt weigert vandaag en het verleden: die is voor uitstellen.)
	 *
	 * @param string $ymd Y-m-d.
	 * @return string|null
	 */
	public static function local_gmt( $ymd ) {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', trim( (string) $ymd ), wp_timezone() );
		return $d && $d->format( 'Y-m-d' ) === trim( (string) $ymd ) ? $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) : null;
	}

	/**
	 * Begin van een dag (lokaal) in UTC voor uitstellen: alleen morgen tot een jaar vooruit, anders ''.
	 *
	 * @param string $ymd Y-m-d.
	 * @return string
	 */
	public static function day_start_gmt( $ymd ) {
		$ymd = trim( (string) $ymd );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd ) ) {
			return '';
		}
		$tz = wp_timezone();
		$d  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, $tz );
		if ( ! $d || $d->format( 'Y-m-d' ) !== $ymd ) {
			return ''; // 2026-02-31 en dergelijke.
		}
		$today = new \DateTimeImmutable( 'today', $tz );
		if ( $d <= $today || $d > $today->modify( '+365 days' ) ) {
			return '';
		}
		return $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Uitstellen tot een tijdstip (UTC).
	 *
	 * @return true|\WP_Error
	 */
	public static function snooze( $id, $until_gmt ) {
		global $wpdb;
		$t = self::actionable( $id, 'snooze' );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		$ts = strtotime( (string) $until_gmt . ' UTC' );
		if ( ! $ts || $ts <= time() || $ts > time() + 366 * DAY_IN_SECONDS ) {
			return new \WP_Error( 'until', __( 'Choose a moment in the future (at most one year ahead).', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'tasks' ) . " SET status = 'snoozed', snooze_until_gmt = %s, decided_by = %d, decided_gmt = %s, updated_gmt = %s WHERE id = %d AND status IN ('open','snoozed')", gmdate( 'Y-m-d H:i:s', $ts ), get_current_user_id(), Db::now(), Db::now(), (int) $t['id'] ) );
		if ( 1 !== $n ) {
			return self::stale();
		}
		Util::audit( $t['dossier_id'] ? (int) $t['dossier_id'] : null, 'task.snoozed', array( 'until' => gmdate( 'Y-m-d H:i:s', $ts ) ), 'task', (int) $t['id'] );
		return true;
	}

	/**
	 * Een beslissing terugdraaien (planner): afgehandeld of genegeerd → weer open.
	 *
	 * @return true|\WP_Error
	 */
	public static function reopen( $id ) {
		global $wpdb;
		$t = self::actionable( $id, 'reopen' );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		if ( 'automation' === $t['kind'] ) {
			return new \WP_Error( 'automation', __( 'A message from an automation cannot be put back.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'tasks' ) . " SET status = 'open', resolution = '', done_gmt = NULL, updated_gmt = %s WHERE id = %d AND status IN ('done','ignored')", Db::now(), (int) $t['id'] ) );
		if ( 1 !== $n ) {
			return self::stale();
		}
		Util::audit( $t['dossier_id'] ? (int) $t['dossier_id'] : null, 'task.reopened', array( 'kind' => $t['kind'] ), 'task', (int) $t['id'] );
		if ( 'rule' === $t['source'] ) {
			self::scan( true ); // Is het probleem intussen weg, dan meteen als opgelost.
		}
		return true;
	}

	/** Fout "al gebeurd / gewijzigd". */
	private static function stale() {
		return new \WP_Error( 'stale', __( 'This task was already handled or changed in the meantime.', 'zeplanix-flow' ), array( 'status' => 409 ) );
	}

	/**
	 * Handmatige taak (planner; een medewerker alleen voor zichzelf). Formuliersleutel → dubbel versturen = één taak.
	 *
	 * @param array  $in       title, note, dossier_id, assignee_id, due (Y-m-d).
	 * @param string $form_key Formuliersleutel.
	 * @return int|\WP_Error
	 */
	public static function add( array $in, $form_key ) {
		global $wpdb;
		if ( ! current_user_can( Access::WORK ) && ! Access::can_plan() ) {
			return self::denied();
		}
		$title = trim( \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( (string) ( $in['title'] ?? '' ) ), 0, 255 ) );
		if ( \Zeplanix\Flow\Core\Str::len( $title ) < 2 ) {
			return new \WP_Error( 'title', __( 'Describe the task.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$dossier = absint( $in['dossier_id'] ?? 0 );
		if ( $dossier && ( ! Dossiers::get( $dossier ) || ! Access::can_see_dossier( $dossier ) ) ) {
			return new \WP_Error( 'dossier', __( 'File not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$assignee = absint( $in['assignee_id'] ?? 0 );
		if ( ! Access::can_plan() ) {
			$assignee = get_current_user_id(); // Een medewerker maakt alleen taken voor zichzelf.
		} elseif ( $assignee && ! user_can( $assignee, Access::WORK ) ) {
			return new \WP_Error( 'assignee', __( 'This person has no access to Flow.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$due = null;
		if ( ! empty( $in['due'] ) ) {
			$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $in['due'], wp_timezone() );
			if ( ! $d || $d->format( 'Y-m-d' ) !== (string) $in['due'] ) {
				return new \WP_Error( 'due', __( 'The date is not valid.', 'zeplanix-flow' ), array( 'status' => 400 ) );
			}
			$due = $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		}
		$form_key = preg_replace( '/[^a-zA-Z0-9-]/', '', (string) $form_key );
		if ( strlen( $form_key ) < 16 ) {
			return new \WP_Error( 'form', __( 'The form has expired. Reload the page and try again.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$key = hash( 'sha256', 'manual|' . $form_key );
		$now = Db::now();
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . Db::t( 'tasks' ) . ' (dossier_id, kind, source, subject_type, subject_id, dedupe_key, title, reason, action, priority, assignee_id, due_gmt, status, created_by, created_gmt, updated_gmt)
				VALUES (' . ( $dossier ? '%d' : 'NULL' ) . ", 'manual', 'manual', %s, " . ( $dossier ? '%d' : 'NULL' ) . ', %s, %s, %s, %s, 2, ' . ( $assignee ? '%d' : 'NULL' ) . ', ' . ( $due ? '%s' : 'NULL' ) . ", 'open', %d, %s, %s)",
				array_values(
					array_filter(
						array( $dossier ? $dossier : null, $dossier ? 'dossier' : '', $dossier ? $dossier : null, $key, $title, \Zeplanix\Flow\Core\Str::sub( sanitize_textarea_field( (string) ( $in['note'] ?? '' ) ), 0, 2000 ), $dossier ? 'dossier' : '', $assignee ? $assignee : null, $due, get_current_user_id(), $now, $now ),
						static function ( $v ) {
							return null !== $v;
						}
					)
				)
			)
		);
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'tasks' ) . ' WHERE dedupe_key = %s', $key ) );
		if ( ! $id ) {
			return new \WP_Error( 'db', __( 'The change could not be saved. Nothing was changed.', 'zeplanix-flow' ), array( 'status' => 500 ) );
		}
		Util::audit( $dossier ? $dossier : null, 'task.added', array(), 'task', $id );
		return $id;
	}

	/* ------------------------------------------------------------------ lijsten */

	/**
	 * Zichtbare, openstaande taken van de huidige gebruiker, gegroepeerd.
	 *
	 * @param bool $mine Alleen taken met mij als verantwoordelijke.
	 * @return array{late:array,today:array,later:array,snoozed:array,recent:array}
	 */
	public static function board( $mine = false ) {
		global $wpdb;
		self::wake();
		$t      = Db::t( 'tasks' );
		$rows   = $wpdb->get_results( "SELECT * FROM {$t} WHERE status IN ('open','snoozed') ORDER BY priority ASC, due_gmt IS NULL, due_gmt ASC, id ASC LIMIT 1000", ARRAY_A ) ?: array();
		$recent = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status IN ('done','ignored') AND decided_gmt >= %s ORDER BY decided_gmt DESC LIMIT 50", gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ), ARRAY_A ) ?: array();
		$today  = self::today_gmt();
		$end    = self::plus( $today, DAY_IN_SECONDS );
		$me     = get_current_user_id();
		$out    = array(
			'late'    => array(),
			'today'   => array(),
			'later'   => array(),
			'snoozed' => array(),
			'recent'  => array(),
		);
		foreach ( $rows as $r ) {
			if ( ! self::can_see( $r ) || ( $mine && (int) $r['assignee_id'] !== $me ) ) {
				continue;
			}
			if ( 'snoozed' === $r['status'] ) {
				$out['snoozed'][] = $r;
			} elseif ( $r['due_gmt'] && $r['due_gmt'] < $today ) {
				$out['late'][] = $r;
			} elseif ( ! $r['due_gmt'] || $r['due_gmt'] < $end ) {
				$out['today'][] = $r;
			} else {
				$out['later'][] = $r;
			}
		}
		foreach ( $recent as $r ) {
			if ( self::can_see( $r ) && ( ! $mine || (int) $r['assignee_id'] === $me ) ) {
				$out['recent'][] = $r;
			}
		}
		return $out;
	}

	/** Aantal voor het menubolletje: te laat + vandaag. */
	public static function count_due() {
		$b = self::board();
		return count( $b['late'] ) + count( $b['today'] );
	}

	/** Openstaande taken van een dossier (zichtbaar voor de huidige gebruiker). */
	public static function for_dossier( $dossier_id ) {
		global $wpdb;
		self::wake();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'tasks' ) . " WHERE dossier_id = %d AND status IN ('open','snoozed') ORDER BY priority, due_gmt IS NULL, due_gmt, id", (int) $dossier_id ), ARRAY_A ) ?: array();
		return array_values( array_filter( $rows, array( __CLASS__, 'can_see' ) ) );
	}

	/** Label van een status. */
	public static function status_label( $s ) {
		$map = array(
			'open'     => _x( 'Open', 'status', 'zeplanix-flow' ),
			'snoozed'  => __( 'Postponed', 'zeplanix-flow' ),
			'done'     => __( 'Handled', 'zeplanix-flow' ),
			'ignored'  => __( 'Ignored', 'zeplanix-flow' ),
			'resolved' => __( 'Solved', 'zeplanix-flow' ),
		);
		return $map[ $s ] ?? $s;
	}
}
