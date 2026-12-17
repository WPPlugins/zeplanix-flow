<?php
/**
 * Betaalverzoeken (M7b): voorschot, deelbetaling of saldo voor een dossier, te betalen via overschrijving (met Belgische
 * gestructureerde mededeling) of online via Mollie. Een betaalverzoek is GEEN factuur: Flow nummert geen facturen
 * (Lessons Learned 51). Het ontvangen geld staat in `payments` (subject_type = payment_request) en telt in de facturatie
 * mee als "ontvangen, in mindering te brengen".
 *
 * Gebouwd op de hoofdlijn met wat bruikbaar was uit de parallelle tak 0.10.0-rc1 (zelfde tabel- en kolomnamen, zodat
 * verzoeken van een rc1-site blijven werken), met deze verschillen:
 * - een afgebroken of verlopen online betaling blokkeert het verzoek niet: de klant kan opnieuw online betalen;
 * - een onduidelijke start bij Mollie (time-out) wordt binnen 50 minuten veilig herhaald met dezelfde idempotentiesleutel
 *   (Mollie geeft dan dezelfde betaling terug); daarna beslist de eigenaar (taak);
 * - een deelbetaling per overschrijving sluit online betalen van het restbedrag niet uit;
 * - geld op een geannuleerd verzoek of te veel ontvangen geld wordt een taak voor de eigenaar (nooit stil laten staan).
 *
 * Rechten: aanmaken, versturen en annuleren = planner en eigenaar. Een ontvangst registreren en online betalen opnieuw
 * toestaan = alleen de eigenaar (geld).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Crypto;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Lock;
use Zeplanix\Flow\Core\Mailer;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Betaalverzoeken.
 */
final class PaymentRequests {

	/** Hoogste bedrag van één verzoek (centen): € 1 000 000. Vangt tikfouten op zonder echte verzoeken te hinderen. */
	const MAX = 100000000;

	/** Zolang mag een onduidelijke Mollie-start veilig herhaald worden met dezelfde idempotentiesleutel (seconden). */
	const RETRY_WINDOW = 3000;

	/** Een verzending die zo lang op "bezig" blijft, is onderbroken (seconden). */
	const SEND_STALE = 1800;

	/** Een herinnering hoogstens om de zoveel seconden. */
	const REMIND_EVERY = 72000;

	/** Soorten met label. */
	public static function purposes() {
		return array(
			'advance' => __( 'Advance payment', 'zeplanix-flow' ),
			'partial' => __( 'Partial payment', 'zeplanix-flow' ),
			'balance' => __( 'Balance payment', 'zeplanix-flow' ),
		);
	}

	/** Statussen met label. */
	public static function statuses() {
		return array(
			'open'      => _x( 'Open', 'status', 'zeplanix-flow' ),
			'paid'      => __( 'Paid', 'zeplanix-flow' ),
			'cancelled' => __( 'Cancelled', 'zeplanix-flow' ),
		);
	}

	/** Eén verzoek. */
	public static function get( $id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'payment_requests' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
		return $r ? $r : null;
	}

	/**
	 * Verzoeken van een dossier.
	 *
	 * @param int $dossier_id Dossier.
	 * @return array|null null bij een databasefout (dicht falen).
	 */
	public static function for_dossier( $dossier_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'payment_requests' ) . ' WHERE dossier_id = %d ORDER BY id', (int) $dossier_id ), ARRAY_A );
		return $wpdb->last_error ? null : (array) $rows;
	}

	/** Verzoek bij een klantlink (64 hextekens), of null. */
	public static function by_token( $token ) {
		global $wpdb;
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			return null;
		}
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'payment_requests' ) . ' WHERE token_hash = %s', hash( 'sha256', $token ) ), ARRAY_A );
		return $r ? $r : null;
	}

	/** Klantlink (0.15.1: voorkantadres, VRAGEN 47 = geen klantsites, oude admin-post-links vervallen). */
	public static function url( $token ) {
		return \Zeplanix\Flow\Front\Router::url( 'pay', $token );
	}

	/** Klantlink van een opgeslagen verzoek (ontsleuteld), of ''. */
	public static function link( array $r ) {
		$t = Crypto::open( (string) $r['token_enc'] );
		return $t && preg_match( '/^[a-f0-9]{64}$/D', $t ) ? self::url( $t ) : '';
	}

	/**
	 * Belgische gestructureerde mededeling (OGM/VCS) voor een verzoek: +++123/4567/89002+++.
	 * 10 cijfers basis (verzoek-id) + 2 cijfers controle (basis mod 97, 0 → 97). Banken koppelen zo de overschrijving.
	 */
	public static function ogm( $id ) {
		$base  = str_pad( (string) ( (int) $id % 10000000000 ), 10, '0', STR_PAD_LEFT );
		$check = (int) bcmod_safe( $base, 97 );
		$check = 0 === $check ? 97 : $check;
		$all   = $base . str_pad( (string) $check, 2, '0', STR_PAD_LEFT );
		return '+++' . substr( $all, 0, 3 ) . '/' . substr( $all, 3, 4 ) . '/' . substr( $all, 7, 5 ) . '+++';
	}

	/** IBAN-controle (mod 97). */
	public static function iban_valid( $s ) {
		$s = strtoupper( preg_replace( '/\s+/', '', (string) $s ) );
		if ( ! preg_match( '/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/D', $s ) ) {
			return false;
		}
		$s = substr( $s, 4 ) . substr( $s, 0, 4 );
		$r = 0;
		foreach ( str_split( $s ) as $ch ) {
			$n = preg_match( '/^[A-Za-z]$/', $ch ) ? (string) ( ord( $ch ) - 55 ) : $ch;
			foreach ( str_split( $n ) as $d ) {
				$r = ( $r * 10 + (int) $d ) % 97;
			}
		}
		return 1 === $r;
	}

	/** IBAN in groepen van vier (zoals op een rekeninguittreksel). */
	public static function iban_display( $s ) {
		return trim( chunk_split( strtoupper( preg_replace( '/\s+/', '', (string) $s ) ), 4, ' ' ) );
	}

	/**
	 * Inhoud van de EPC-QR ("overschrijving scannen", EPC069-12 versie 002, BIC optioneel) voor het restbedrag.
	 * Volgens Febelfin (QR op facturen) staat de Belgische gestructureerde mededeling in het veld voor de gestructureerde
	 * referentie, in de vorm +++123/4567/89002+++. Tekenset 1 = UTF-8 (zoals de byte-modus van Core\Qr).
	 *
	 * @param array $r    Verzoek.
	 * @param int   $left Nog te betalen (centen).
	 * @return string '' als er niets te betalen valt of geen geldige rekening is ingesteld.
	 */
	public static function epc( array $r, $left ) {
		$left = (int) $left;
		if ( 'open' !== (string) ( $r['status'] ?? '' ) || $left <= 0 || $left > 99999999999 || ! self::bank_ready() ) {
			return '';
		}
		$name = (string) Util::setting( 'bank_holder' );
		$name = '' !== trim( $name ) ? $name : (string) Util::setting( 'company' );
		$name = '' !== trim( $name ) ? $name : (string) get_bloginfo( 'name' );
		$name = \Zeplanix\Flow\Core\Str::sub( trim( preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $name ) ), 0, 70 );
		if ( '' === $name ) {
			return '';
		}
		return implode(
			"\n",
			array(
				'BCD',
				'002',
				'1',
				'SCT',
				'',
				$name,
				strtoupper( preg_replace( '/\s+/', '', (string) Util::setting( 'bank_iban' ) ) ),
				'EUR' . number_format( $left / 100, 2, '.', '' ),
				'',
				self::ogm( (int) $r['id'] ),
			)
		);
	}

	/** Rekening voor overschrijvingen ingesteld en geldig? */
	public static function bank_ready() {
		return self::iban_valid( (string) Util::setting( 'bank_iban' ) );
	}

	/** Kan dit verzoek online betaald worden (Mollie bruikbaar)? */
	public static function online_ready() {
		return Payments::available();
	}

	/**
	 * Netto ontvangen op één verzoek (betaald min terugbetaald), alle betaalwijzen.
	 *
	 * @param int $id Verzoek.
	 * @return int|null null bij een databasefout.
	 */
	public static function received( $id ) {
		global $wpdb;
		$n = $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount_cents - refunded_cents), 0) FROM ' . Db::t( 'payments' ) . " WHERE subject_type = 'payment_request' AND subject_id = %d AND status = 'paid'", (int) $id ) );
		return $wpdb->last_error ? null : (int) $n;
	}

	/** Nog te betalen op een open verzoek. */
	public static function remaining( array $r ) {
		$got = self::received( (int) $r['id'] );
		return null === $got ? 0 : max( 0, (int) $r['amount_cents'] - $got );
	}

	/**
	 * Hoeveel mag een nieuw verzoek van deze soort hoogstens bedragen?
	 * - voorschot: totaal van de laatst aanvaarde offerte min wat al ontvangen of gevraagd is; zonder offerte geen grens
	 *   behalve MAX (een voorschot kan vóór elke offerte gevraagd worden);
	 * - deel en saldo: het hoogste van afgewerkt werk (werkbonnen) en geregistreerde facturen, min ontvangen en min wat
	 *   op andere open verzoeken nog openstaat. Zonder afgewerkt werk en zonder factuur: geen deel- of saldoverzoek.
	 *
	 * @param int    $dossier_id Dossier.
	 * @param string $purpose    Soort.
	 * @return int|\WP_Error Centen.
	 */
	public static function limit( $dossier_id, $purpose ) {
		global $wpdb;
		$b    = Billing::summary( (int) $dossier_id );
		$held = 0;
		$all  = self::for_dossier( $dossier_id );
		if ( null === $all ) {
			return self::db_error();
		}
		foreach ( $all as $r ) {
			if ( 'open' === $r['status'] ) {
				$held += self::remaining( $r );
			}
		}
		$got = (int) $b['deposits'];
		if ( 'advance' === $purpose ) {
			$quote = $wpdb->get_var( $wpdb->prepare( 'SELECT a.total_cents FROM ' . Db::t( 'approvals' ) . ' a JOIN ' . Db::t( 'quotes' ) . " q ON q.id = a.subject_id WHERE a.subject_type = 'quote' AND a.decision = 'accepted' AND q.dossier_id = %d ORDER BY a.id DESC LIMIT 1", (int) $dossier_id ) );
			if ( $wpdb->last_error ) {
				return self::db_error();
			}
			return null === $quote || (int) $quote <= 0 ? self::MAX : max( 0, (int) $quote - $got - $held );
		}
		$base = max( (int) $b['expected'], (int) $b['invoiced'] );
		if ( $base <= 0 ) {
			return new \WP_Error( 'nothing', __( 'There is no completed work or registered invoice in this file yet. Ask for an advance payment instead.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		return max( 0, $base - $got - $held );
	}

	/** Databasefout (begrijpelijk, zonder technisch detail). */
	private static function db_error() {
		return new \WP_Error( 'db', __( 'The payment requests could not be checked. Nothing was changed. Please try again.', 'zeplanix-flow' ), array( 'status' => 500 ) );
	}

	/** Geen toegang. */
	private static function denied() {
		return new \WP_Error( 'denied', __( 'You are not allowed to do this.', 'zeplanix-flow' ), array( 'status' => 403 ) );
	}

	/**
	 * Verzoek aanmaken. Formuliersleutel → dubbel versturen = één verzoek.
	 *
	 * @param int    $dossier_id Dossier.
	 * @param array  $in         purpose, amount (incl. btw), due (Y-m-d), note.
	 * @param string $form_key   Formuliersleutel.
	 * @return int|\WP_Error Id.
	 */
	public static function create( $dossier_id, array $in, $form_key ) {
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$d = Dossiers::get( (int) $dossier_id );
		if ( ! $d ) {
			return new \WP_Error( 'dossier', __( 'File not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		if ( in_array( $d['stage'], array( 'closed', 'cancelled' ), true ) ) {
			return new \WP_Error( 'closed', __( 'This file is closed. Reopen the file first.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		if ( ! is_email( (string) $d['email'] ) ) {
			return new \WP_Error( 'email', __( 'This customer has no valid email address. Add one to the file first.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		if ( ! self::bank_ready() && ! self::online_ready() ) {
			return new \WP_Error( 'method', __( 'Enter your bank account (IBAN) in Settings, or set up Mollie, before you ask for a payment.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$purpose = (string) ( $in['purpose'] ?? '' );
		if ( ! isset( self::purposes()[ $purpose ] ) ) {
			return new \WP_Error( 'purpose', __( 'Choose what the payment is for.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$amount = Quotes::parse_cents( (string) ( $in['amount'] ?? '' ) );
		if ( $amount <= 0 || $amount > self::MAX ) {
			return new \WP_Error( 'amount', __( 'Enter the amount including VAT.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$due = (string) ( $in['due'] ?? '' );
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $due, wp_timezone() );
		if ( ! $day || $day->format( 'Y-m-d' ) !== $due || $due < wp_date( 'Y-m-d' ) || $due > wp_date( 'Y-m-d', time() + 365 * DAY_IN_SECONDS ) ) {
			return new \WP_Error( 'due', __( 'Choose a due date from today up to one year ahead.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$form_key = preg_replace( '/[^a-zA-Z0-9-]/', '', (string) $form_key );
		if ( strlen( $form_key ) < 16 ) {
			return new \WP_Error( 'form', __( 'The form has expired. Reload the page and try again.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$note = \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( (string) ( $in['note'] ?? '' ) ), 0, 255 );
		$key  = hash( 'sha256', 'payment_request|' . (int) $dossier_id . '|' . $form_key );
		$lock = Lock::acquire( 'billing-' . (int) $dossier_id, 10 );
		if ( ! $lock ) {
			return new \WP_Error( 'busy', __( 'Someone else is changing this file. Please try again.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		try {
			global $wpdb;
			$had = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'payment_requests' ) . ' WHERE idem_key = %s', $key ) );
			if ( $had ) {
				return $had; // Dubbel versturen van hetzelfde formulier.
			}
			$max = self::limit( (int) $dossier_id, $purpose ); // Binnen de vergrendeling: twee verzoeken tegelijk zien elkaar.
			if ( is_wp_error( $max ) ) {
				return $max;
			}
			if ( $amount > $max ) {
				return new \WP_Error(
					'too_much',
					/* translators: %s: amount */
					sprintf( __( 'This is more than can still be asked: at most %s, counting what was already received or asked in open requests.', 'zeplanix-flow' ), Quotes::money( $max ) ),
					array( 'status' => 400 )
				);
			}
			$token = Util::token( 32 );
			$enc   = Crypto::seal( $token );
			if ( ! $enc ) {
				return self::db_error();
			}
			$res = Db::tx(
				function () use ( $wpdb, $dossier_id, $purpose, $amount, $due, $note, $token, $enc, $key ) {
					$num = Util::next_number( 'payment_request' );
					if ( is_wp_error( $num ) ) {
						return $num;
					}
					$ok = $wpdb->insert(
						Db::t( 'payment_requests' ),
						array(
							'dossier_id'   => (int) $dossier_id,
							'number'       => $num,
							'purpose'      => $purpose,
							'amount_cents' => $amount,
							'status'       => 'open',
							'due_day'      => $due,
							'note'         => $note,
							'token_hash'   => hash( 'sha256', $token ),
							'token_enc'    => $enc,
							'idem_key'     => $key,
							'created_by'   => get_current_user_id() ? get_current_user_id() : null,
							'created_gmt'  => Db::now(),
							'updated_gmt'  => Db::now(),
						)
					);
					if ( ! $ok ) {
						return new \WP_Error( 'db', 'insert' );
					}
					$id = (int) $wpdb->insert_id;
					Util::audit( (int) $dossier_id, 'payment_request.created', array( 'number' => $num, 'amount' => $amount, 'purpose' => $purpose ), 'payment_request', $id );
					return $id;
				}
			);
			return is_wp_error( $res ) ? self::db_error() : $res;
		} finally {
			Lock::release( $lock );
		}
	}

	/**
	 * Mail met de betaallink versturen (eerste keer, herinnering, of opnieuw na een mislukte/onderbroken verzending).
	 * Eerst claimen met de oude toestand als voorwaarde, dan mailen buiten elke vergrendeling (Lessons Learned 5, 44).
	 *
	 * @param int $id Verzoek.
	 * @return string|\WP_Error sent|reminded
	 */
	public static function send( $id ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$r = self::get( $id );
		if ( ! $r ) {
			return new \WP_Error( 'request', __( 'Payment request not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		if ( 'open' !== $r['status'] ) {
			return new \WP_Error( 'state', __( 'This payment request is no longer open.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$state = (string) $r['send_state'];
		$stale = 'sending' === $state && strtotime( $r['updated_gmt'] . ' UTC' ) < time() - self::SEND_STALE;
		if ( 'sending' === $state && ! $stale ) {
			return new \WP_Error( 'sending', __( 'This message is being sent right now.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		if ( 'sent' === $state && $r['sent_gmt'] && strtotime( $r['sent_gmt'] . ' UTC' ) > time() - self::REMIND_EVERY ) {
			return new \WP_Error( 'recent', __( 'This payment request was sent less than a day ago. Send a reminder later.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$d    = Dossiers::get( (int) $r['dossier_id'] );
		$link = self::link( $r );
		if ( ! $d || ! is_email( (string) $d['email'] ) || '' === $link ) {
			return new \WP_Error( 'email', __( 'This customer has no valid email address. Add one to the file first.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$attempt = (int) $r['send_attempt'];
		$n       = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'payment_requests' ) . " SET send_state = 'sending', send_attempt = send_attempt + 1, updated_gmt = %s WHERE id = %d AND status = 'open' AND send_state = %s AND send_attempt = %d", Db::now(), (int) $r['id'], $state, $attempt ) );
		if ( 1 !== (int) $n ) {
			return new \WP_Error( 'sending', __( 'This message is being sent right now.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$remind = 'sent' === $state;
		$mail   = self::compose( $r, $d, $link, $remind );
		$out    = Mailer::once( 'payment_request:' . (int) $r['id'] . ':' . ( $attempt + 1 ), (int) $r['dossier_id'], 'payment_request', (string) $d['email'], $mail['subject'], $mail['html'] );
		$ok     = 'sent' === $out;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'payment_requests' ) . ' SET send_state = %s, sent_gmt = %s, updated_gmt = %s WHERE id = %d AND send_state = %s', $ok ? 'sent' : 'failed', $ok ? Db::now() : $r['sent_gmt'], Db::now(), (int) $r['id'], 'sending' ) );
		Util::audit( (int) $r['dossier_id'], $ok ? ( $remind ? 'payment_request.reminded' : 'payment_request.sent' ) : 'payment_request.send_failed', array( 'number' => $r['number'] ), 'payment_request', (int) $r['id'] );
		if ( ! $ok ) {
			return new \WP_Error( 'mail', __( 'The email could not be sent. Check the email address and your mail settings, then send it again.', 'zeplanix-flow' ), array( 'status' => 502 ) );
		}
		return $remind ? 'reminded' : 'sent';
	}

	/**
	 * Mail opstellen (ook voor het voorbeeld in het beheer).
	 *
	 * @return array{subject:string,html:string}
	 */
	public static function compose( array $r, array $d, $link, $remind = false ) {
		$company = (string) Util::setting( 'company' );
		$left    = self::remaining( $r );
		$subject = $remind
			/* translators: 1: request number, 2: company */
			? sprintf( __( 'Reminder: payment request %1$s from %2$s', 'zeplanix-flow' ), $r['number'], $company )
			/* translators: 1: request number, 2: company */
			: sprintf( __( 'Payment request %1$s from %2$s', 'zeplanix-flow' ), $r['number'], $company );
		$h  = '<p>' . esc_html( sprintf( /* translators: %s: first name */ __( 'Hello %s,', 'zeplanix-flow' ), (string) $d['first_name'] ) ) . '</p>';
		$h .= '<p>' . esc_html(
			sprintf(
				/* translators: 1: kind of payment, 2: amount, 3: due date */
				__( 'We kindly ask you for a payment: %1$s of %2$s, by %3$s.', 'zeplanix-flow' ),
				\Zeplanix\Flow\Core\Str::lower( self::purposes()[ $r['purpose'] ] ?? '' ),
				Quotes::money( $left ),
				Quotes::date( $r['due_day'] )
			)
		) . '</p>';
		if ( '' !== (string) $r['note'] ) {
			$h .= '<p>' . esc_html( (string) $r['note'] ) . '</p>';
		}
		$h .= '<p><a href="' . esc_url( $link ) . '" style="display:inline-block;background:#0e7c66;color:#fff;padding:12px 20px;border-radius:24px;text-decoration:none;font-weight:600">' . esc_html__( 'View payment request', 'zeplanix-flow' ) . '</a></p>';
		if ( self::bank_ready() ) {
			$h .= '<p>' . esc_html__( 'Or pay by bank transfer:', 'zeplanix-flow' ) . '<br>' . esc_html( self::iban_display( (string) Util::setting( 'bank_iban' ) ) . ( '' !== (string) Util::setting( 'bank_holder' ) ? ' · ' . Util::setting( 'bank_holder' ) : '' ) ) . '<br>' . esc_html__( 'Structured reference', 'zeplanix-flow' ) . ': <strong>' . esc_html( self::ogm( (int) $r['id'] ) ) . '</strong></p>';
		}
		$h .= '<p style="color:#5b6664;font-size:13px">' . esc_html__( 'This is a payment request, not an invoice.', 'zeplanix-flow' ) . ' ' . esc_html( (string) $d['number'] . ' · ' . $r['number'] ) . '</p>';
		return array(
			'subject' => $subject,
			'html'    => $h,
		);
	}

	/**
	 * Verzoek annuleren (open → cancelled). Wat al ontvangen is, blijft staan; geld dat daarna nog binnenkomt, wordt een
	 * taak voor de eigenaar.
	 */
	public static function cancel( $id ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$r = self::get( $id );
		if ( ! $r ) {
			return new \WP_Error( 'request', __( 'Payment request not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		if ( 'cancelled' === $r['status'] ) {
			return true; // Dubbel klikken.
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'payment_requests' ) . " SET status = 'cancelled', cancelled_gmt = %s, updated_gmt = %s WHERE id = %d AND status = 'open'", Db::now(), Db::now(), (int) $r['id'] ) );
		if ( 1 !== (int) $n ) {
			return new \WP_Error( 'state', __( 'This payment request is no longer open.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		Util::audit( (int) $r['dossier_id'], 'payment_request.cancelled', array( 'number' => $r['number'] ), 'payment_request', (int) $r['id'] );
		return true;
	}

	/**
	 * Ontvangst per overschrijving registreren (alleen eigenaar). De referentie van de banktransactie is uniek over alle
	 * verzoeken heen: dezelfde transactie kan nooit twee keer geboekt worden, ook niet via een ander formulier of verzoek.
	 * Dubbel versturen van hetzelfde formulier = één registratie. Ook op een betaald of geannuleerd verzoek: geld dat
	 * echt binnenkwam, moet zichtbaar zijn (dan volgt een taak).
	 *
	 * @param int   $id Verzoek.
	 * @param array $in amount, reference, date (Y-m-d).
	 * @return true|\WP_Error
	 */
	public static function record( $id, array $in ) {
		global $wpdb;
		if ( ! current_user_can( Access::OWNER ) ) {
			return self::denied();
		}
		$r = self::get( $id );
		if ( ! $r ) {
			return new \WP_Error( 'request', __( 'Payment request not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$amount = Quotes::parse_cents( (string) ( $in['amount'] ?? '' ) );
		if ( $amount <= 0 || $amount > self::MAX ) {
			return new \WP_Error( 'amount', __( 'Enter the amount that was received.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$ref = trim( \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( (string) ( $in['reference'] ?? '' ) ), 0, 100 ) );
		if ( \Zeplanix\Flow\Core\Str::len( $ref ) < 3 ) {
			return new \WP_Error( 'reference', __( 'Enter the reference of the bank transaction (from your bank statement).', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$date = (string) ( $in['date'] ?? '' );
		$day  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		if ( ! $day || $day->format( 'Y-m-d' ) !== $date || $date > wp_date( 'Y-m-d' ) ) {
			return new \WP_Error( 'date', __( 'Enter the date of the payment (not in the future).', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$norm = strtolower( preg_replace( '/[^A-Za-z0-9]/', '', $ref ) );
		$pref = hash( 'sha256', 'bank|' . $norm );
		$have = $wpdb->get_row( $wpdb->prepare( 'SELECT subject_type, subject_id, amount_cents FROM ' . Db::t( 'payments' ) . " WHERE provider = 'bank' AND provider_ref = %s", $pref ), ARRAY_A );
		if ( $wpdb->last_error ) {
			return self::db_error();
		}
		if ( $have ) {
			if ( 'payment_request' === $have['subject_type'] && (int) $have['subject_id'] === (int) $r['id'] && (int) $have['amount_cents'] === $amount ) {
				return true; // Hetzelfde formulier nog eens.
			}
			return new \WP_Error( 'duplicate', __( 'This bank transaction is already registered. Check the reference.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$n = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . Db::t( 'payments' ) . ' (dossier_id, subject_type, subject_id, provider, provider_ref, kind, amount_cents, currency, status, test_mode, created_gmt, updated_gmt) VALUES (%d, %s, %d, %s, %s, %s, %d, %s, %s, %d, %s, %s)',
				(int) $r['dossier_id'],
				'payment_request',
				(int) $r['id'],
				'bank',
				$pref,
				$r['purpose'],
				$amount,
				'EUR',
				'paid',
				0,
				Db::now(),
				Db::now()
			)
		);
		if ( 1 !== (int) $n ) {
			return new \WP_Error( 'duplicate', __( 'This bank transaction is already registered. Check the reference.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$wpdb->update( Db::t( 'payment_requests' ), array( 'paid_reference' => $ref ), array( 'id' => (int) $r['id'] ) );
		Util::audit( (int) $r['dossier_id'], 'payment_request.received', array( 'number' => $r['number'], 'amount' => $amount, 'reference' => $ref, 'date' => $date ), 'payment_request', (int) $r['id'] );
		self::on_payment( (int) $r['id'] );
		return true;
	}

	/**
	 * Er kwam geld binnen (overschrijving, Mollie-webhook, terugkeer, vangnet): volledig betaald → status paid (oude status
	 * als voorwaarde) en één bevestigingsmail. Idempotent. Een geannuleerd verzoek herleeft nooit.
	 */
	public static function on_payment( $id ) {
		global $wpdb;
		$r   = self::get( $id );
		$got = self::received( $id );
		if ( ! $r || null === $got || 'open' !== $r['status'] || $got < (int) $r['amount_cents'] ) {
			return;
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'payment_requests' ) . " SET status = 'paid', paid_gmt = %s, updated_gmt = %s WHERE id = %d AND status = 'open'", Db::now(), Db::now(), (int) $r['id'] ) );
		if ( 1 !== (int) $n ) {
			return;
		}
		Util::audit( (int) $r['dossier_id'], 'payment_request.paid', array( '_actor' => 'system', 'number' => $r['number'], 'amount' => $got ), 'payment_request', (int) $r['id'] );
		if ( class_exists( Push::class ) ) {
			Push::payment_received( (int) $r['id'], (int) $got );
		} // B4: planners en eigenaar.
		$d = Dossiers::get( (int) $r['dossier_id'] );
		if ( $d && is_email( (string) $d['email'] ) ) {
			$html = '<p>' . esc_html( sprintf( /* translators: %s: first name */ __( 'Hello %s,', 'zeplanix-flow' ), (string) $d['first_name'] ) ) . '</p><p>'
				/* translators: 1: amount, 2: request number */
				. esc_html( sprintf( __( 'We received your payment of %1$s for %2$s. Thank you.', 'zeplanix-flow' ), Quotes::money( $got ), $r['number'] ) ) . '</p>';
			/* translators: %s: request number */
			Mailer::once( 'payment_request_paid:' . (int) $r['id'], (int) $r['dossier_id'], 'payment_request_paid', (string) $d['email'], sprintf( __( 'Payment received: %s', 'zeplanix-flow' ), $r['number'] ), $html );
		}
	}

	/**
	 * Online betalen (klant). Hoogstens één lopende Mollie-betaling per verzoek; een afgebroken of verlopen betaling geeft
	 * de weg vrij voor een nieuwe; een onduidelijke start wordt binnen RETRY_WINDOW met dezelfde sleutel herhaald.
	 *
	 * @param string $token Klantlink.
	 * @return string|\WP_Error Betaalpagina van Mollie.
	 */
	public static function checkout( $token ) {
		global $wpdb;
		$r = self::by_token( $token );
		if ( ! $r || 'open' !== $r['status'] ) {
			return new \WP_Error( 'state', __( 'This payment request is no longer open.', 'zeplanix-flow' ) );
		}
		if ( ! self::online_ready() ) {
			return new \WP_Error( 'online', __( 'Online payment is not available. Please pay by bank transfer.', 'zeplanix-flow' ) );
		}
		$left = self::remaining( $r );
		if ( $left <= 0 ) {
			self::on_payment( (int) $r['id'] );
			return new \WP_Error( 'paid', __( 'This payment request has been paid. Thank you.', 'zeplanix-flow' ) );
		}
		$state = (string) $r['checkout_state'];
		if ( 'ready' === $state ) {
			$p = $wpdb->get_row( $wpdb->prepare( 'SELECT status FROM ' . Db::t( 'payments' ) . " WHERE provider = 'mollie' AND provider_ref = %s", (string) $r['checkout_ref'] ), ARRAY_A );
			$st = $p ? (string) $p['status'] : '';
			if ( in_array( $st, array( 'open', 'pending', 'authorized' ), true ) && '' !== (string) $r['checkout_url'] ) {
				return (string) $r['checkout_url']; // Dezelfde betaling verder afwerken: nooit een tweede ernaast.
			}
			if ( 'paid' === $st || 'mismatch' === $st ) {
				return new \WP_Error( 'processing', __( 'Your payment is being processed. Please do not pay again.', 'zeplanix-flow' ) );
			}
			// Mislukt, afgebroken of verlopen (of onbekend lokaal): nieuwe poging toestaan.
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'payment_requests' ) . " SET checkout_state = 'none', checkout_attempt = checkout_attempt + 1, checkout_url = NULL, updated_gmt = %s WHERE id = %d AND checkout_state = 'ready' AND checkout_ref = %s", Db::now(), (int) $r['id'], (string) $r['checkout_ref'] ) );
			$r     = self::get( (int) $r['id'] );
			$state = (string) $r['checkout_state'];
		}
		$fresh = $r['checkout_gmt'] && strtotime( $r['checkout_gmt'] . ' UTC' ) > time() - self::RETRY_WINDOW;
		if ( 'creating' === $state && $r['checkout_gmt'] && strtotime( $r['checkout_gmt'] . ' UTC' ) > time() - 120 ) {
			return new \WP_Error( 'busy', __( 'Your payment is being prepared. Please wait a moment and reload this page.', 'zeplanix-flow' ) );
		}
		if ( in_array( $state, array( 'unknown', 'creating' ), true ) && ! $fresh ) {
			return new \WP_Error( 'check', __( 'The online payment needs a check by the business. Please contact them before paying again.', 'zeplanix-flow' ) );
		}
		if ( ! in_array( $state, array( 'none', 'unknown', 'creating' ), true ) ) {
			return new \WP_Error( 'check', __( 'The online payment needs a check by the business. Please contact them before paying again.', 'zeplanix-flow' ) );
		}
		// Claimen met de oude toestand: twee tabbladen tegelijk → één Mollie-oproep. Een nieuwe poging (none) krijgt nu
		// haar starttijd; een herhaling (unknown/creating binnen het venster) houdt de oude, zodat het venster niet schuift.
		// checkout_gmt staat vóór checkout_state: MySQL voert SET van links naar rechts uit (anders zag de CASE al 'creating').
		$n = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Db::t( 'payment_requests' ) . " SET checkout_gmt = CASE WHEN checkout_state = 'none' THEN %s ELSE checkout_gmt END, checkout_state = 'creating', updated_gmt = %s WHERE id = %d AND status = 'open' AND checkout_state = %s AND checkout_attempt = %d",
				Db::now(),
				Db::now(),
				(int) $r['id'],
				$state,
				(int) $r['checkout_attempt']
			)
		);
		if ( 1 !== (int) $n ) {
			return new \WP_Error( 'busy', __( 'Your payment is being prepared. Please wait a moment and reload this page.', 'zeplanix-flow' ) );
		}
		$res = Payments::start_request( $r, $token, $left, 'zf-pr-' . (int) $r['id'] . '-' . (int) $r['checkout_attempt'] );
		if ( is_wp_error( $res ) ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'payment_requests' ) . " SET checkout_state = 'unknown', updated_gmt = %s WHERE id = %d AND checkout_state = 'creating'", Db::now(), (int) $r['id'] ) );
			Util::audit( (int) $r['dossier_id'], 'payment_request.checkout_unclear', array( '_actor' => 'client', 'error' => $res->get_error_message() ), 'payment_request', (int) $r['id'] );
			return new \WP_Error( 'mollie', __( 'The online payment could not be started. Please try again in a moment.', 'zeplanix-flow' ) );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'payment_requests' ) . " SET checkout_state = 'ready', checkout_ref = %s, checkout_url = %s, updated_gmt = %s WHERE id = %d AND checkout_state = 'creating'", $res['ref'], $res['url'], Db::now(), (int) $r['id'] ) );
		return $res['url'];
	}

	/**
	 * Eigenaar: na controle in Mollie online betalen opnieuw toestaan (onduidelijke start ouder dan het venster).
	 */
	public static function allow_online( $id ) {
		global $wpdb;
		if ( ! current_user_can( Access::OWNER ) ) {
			return self::denied();
		}
		$r = self::get( $id );
		if ( ! $r || ! in_array( $r['checkout_state'], array( 'unknown', 'creating' ), true ) ) {
			return new \WP_Error( 'state', __( 'Online payment is already possible for this request.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'payment_requests' ) . " SET checkout_state = 'none', checkout_attempt = checkout_attempt + 1, checkout_url = NULL, updated_gmt = %s WHERE id = %d AND checkout_state = %s AND checkout_attempt = %d", Db::now(), (int) $r['id'], $r['checkout_state'], (int) $r['checkout_attempt'] ) );
		if ( 1 !== (int) $n ) {
			return new \WP_Error( 'state', __( 'Online payment is already possible for this request.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		Util::audit( (int) $r['dossier_id'], 'payment_request.online_allowed', array( 'number' => $r['number'] ), 'payment_request', (int) $r['id'] );
		return true;
	}

	/** Na terugkeer van de betaalpagina: lopende Mollie-betalingen van dit verzoek opvragen. */
	public static function sync( $id ) {
		global $wpdb;
		$refs = $wpdb->get_col( $wpdb->prepare( 'SELECT provider_ref FROM ' . Db::t( 'payments' ) . " WHERE subject_type = 'payment_request' AND subject_id = %d AND provider = 'mollie' AND status IN ('open','pending','authorized')", (int) $id ) );
		foreach ( (array) $refs as $ref ) {
			Payments::sync( $ref );
		}
		self::on_payment( (int) $id );
	}

	/** Vangnet (planner): open verzoeken met genoeg betaald geld afwerken (proces onderbroken na de betaling). */
	public static function reconcile() {
		global $wpdb;
		$ids = $wpdb->get_col( 'SELECT DISTINCT r.id FROM ' . Db::t( 'payment_requests' ) . ' r JOIN ' . Db::t( 'payments' ) . " p ON p.subject_type = 'payment_request' AND p.subject_id = r.id AND p.status = 'paid' WHERE r.status = 'open' LIMIT 50" );
		foreach ( (array) $ids as $id ) {
			self::on_payment( (int) $id );
		}
		return count( (array) $ids );
	}

	/** Open verzoeken van een dossier (voor de afsluitblokkade). null bij een databasefout. */
	public static function open_count( $dossier_id ) {
		global $wpdb;
		$n = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'payment_requests' ) . " WHERE dossier_id = %d AND status = 'open'", (int) $dossier_id ) );
		return $wpdb->last_error ? null : (int) $n;
	}

	/**
	 * Privacy: klantlinks ongeldig (willekeurige hash, Lessons Learned 11), open verzoeken geannuleerd, notitie, betaallink
	 * en bankreferentie leeg. Nummers en bedragen blijven (bewaarplicht).
	 */
	public static function erase( $dossier_id ) {
		global $wpdb;
		// Per rij in PHP (geen SHA2(): de SQLite-vertaling van Playground kent dat niet, Lessons Learned 10).
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'payment_requests' ) . ' WHERE dossier_id = %d', (int) $dossier_id ) ) as $id ) {
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE ' . Db::t( 'payment_requests' ) . " SET token_hash = %s, token_enc = '', note = '', checkout_url = NULL, paid_reference = '', status = CASE WHEN status = 'open' THEN 'cancelled' ELSE status END, updated_gmt = %s WHERE id = %d",
					hash( 'sha256', 'erased|' . $id . '|' . wp_generate_password( 40, false ) ),
					Db::now(),
					(int) $id
				)
			);
		}
	}
}

/**
 * Rest van een groot getal (als tekst) bij deling door een klein getal, zonder bcmath.
 *
 * @param string $num    Cijfers.
 * @param int    $divide Deler.
 * @return int
 */
function bcmod_safe( $num, $divide ) {
	$r = 0;
	foreach ( str_split( (string) $num ) as $d ) {
		$r = ( $r * 10 + (int) $d ) % (int) $divide;
	}
	return $r;
}
