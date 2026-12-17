<?php
/**
 * Slimme wachtlijst (M3b, uitgebreid).
 *
 * Een klant zet zich op de wachtlijst voor een volle dag (eventueel een dagdeel en een medewerker). Komt er een plaats
 * vrij, dan krijgt de eerste wachtende voor wie het moment past (dagdeel en groepsgrootte) één aanbod met een
 * tijdslimiet. Het aanbod houdt de plaats echt vast via een voorlopige afspraak (status held, hold_until_gmt =
 * offer_until_gmt): niemand anders kan ze boeken. Accepteren via de link bevestigt precies die afspraak. Neemt de klant
 * het aanbod niet op tijd, dan vervalt de voorlopige afspraak en gaat het aanbod naar de volgende. Alles wat plaatsen
 * vastlegt of vrijgeeft gebeurt binnen de vergrendeling 'booking'. Verwerking direct na annuleren/verzetten en als
 * vangnet in de cron.
 *
 * Afmelden: elke mail heeft een link die alle aanbiedingen voor dat e-mailadres stopt (contacts.waitlist_optout_gmt);
 * een nieuwe inschrijving vraagt dan uitdrukkelijk opnieuw toestemming.
 *
 * Invulgraad: vrijgekomen plaatsen terwijl er iemand wachtte (waitlist_freed) tegenover plaatsen die via een aanbod
 * opnieuw ingevuld werden (waitlist_refilled), als audit-gebeurtenissen met subject_type wl_day en subject_id = Ymd.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Crypto;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Lock;
use Zeplanix\Flow\Core\Mailer;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Wachtlijst.
 */
final class Waitlist {

	/** Dagdelen: [ van, tot ) in lokale uren. */
	const PARTS = array(
		'any'       => array( 0, 24 ),
		'morning'   => array( 0, 12 ),
		'afternoon' => array( 12, 17 ),
		'evening'   => array( 17, 24 ),
	);

	/** Leesbaar dagdeel. */
	public static function part_label( $p ) {
		$map = array(
			'any'       => __( 'Any time', 'zeplanix-flow' ),
			'morning'   => __( 'Morning', 'zeplanix-flow' ),
			'afternoon' => __( 'Afternoon', 'zeplanix-flow' ),
			'evening'   => __( 'Evening', 'zeplanix-flow' ),
		);
		return $map[ $p ] ?? $p;
	}

	/** Staat de wachtlijst aan? */
	public static function enabled() {
		return (bool) Util::setting( 'waitlist' );
	}

	/** Fout met veldlijst. */
	private static function err( $code, $msg, array $fields = array(), $status = 400 ) {
		return new \WP_Error( $code, $msg, array( 'fields' => $fields, 'status' => $status ) );
	}

	/**
	 * Vrije momenten die in het dagdeel vallen.
	 *
	 * @param array $e Wachtlijstrij (item_id, staff_id, day, part, party).
	 * @return array
	 */
	public static function free_slots( array $e ) {
		$res = Booking::slots( (int) $e['item_id'], (int) $e['staff_id'], $e['day'], $e['day'], (int) $e['party'] );
		if ( is_wp_error( $res ) ) {
			return array();
		}
		$range = self::PARTS[ $e['part'] ] ?? self::PARTS['any'];
		return array_values(
			array_filter(
				$res[ $e['day'] ] ?? array(),
				static function ( $s ) use ( $range ) {
					$h = (int) substr( $s['time'], 0, 2 );
					return $h >= $range[0] && $h < $range[1];
				}
			)
		);
	}

	/**
	 * Op de wachtlijst zetten.
	 *
	 * @param array $in item_id, staff_id, day (Y-m-d lokaal), part, party, first_name, last_name, email, phone.
	 * @return array|\WP_Error [ id, token ]
	 */
	public static function join( array $in ) {
		global $wpdb;
		if ( ! self::enabled() ) {
			return self::err( 'off', __( 'The waitlist is not available.', 'zeplanix-flow' ) );
		}
		$item = Catalog::get( (int) ( $in['item_id'] ?? 0 ) );
		if ( ! $item || ! $item['bookable'] || 'active' !== $item['status'] ) {
			return self::err( 'item', __( 'This service cannot be booked online.', 'zeplanix-flow' ), array( 'item_id' ) );
		}
		$fields = array();
		$first  = sanitize_text_field( $in['first_name'] ?? '' );
		$email  = sanitize_email( $in['email'] ?? '' );
		$phone  = sanitize_text_field( $in['phone'] ?? '' );
		if ( '' === $first ) {
			$fields[] = 'first_name';
		}
		if ( ! is_email( $email ) ) {
			$fields[] = 'email';
		}
		if ( '' === $phone ) {
			$fields[] = 'phone';
		}
		$day   = (string) ( $in['day'] ?? '' );
		$d     = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() );
		$today = wp_date( 'Y-m-d' );
		$last  = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->modify( '+' . (int) Util::setting( 'horizon_days' ) . ' days' )->format( 'Y-m-d' );
		if ( ! $d || $day < $today || $day > $last ) {
			$fields[] = 'day';
		}
		$part  = isset( self::PARTS[ $in['part'] ?? '' ] ) ? $in['part'] : 'any';
		$party = (int) ( $in['party'] ?? 1 );
		if ( $party < 1 || $party > Booking::max_party( $item ) ) {
			$fields[] = 'party';
		}
		$staff = (int) ( $in['staff_id'] ?? 0 );
		if ( $staff && ! in_array( $staff, array_map( 'intval', wp_list_pluck( Staff::for_item( (int) $item['id'] ), 'id' ) ), true ) ) {
			$staff = 0;
		}
		if ( $fields ) {
			return self::err( 'fields', __( 'Please check the highlighted fields.', 'zeplanix-flow' ), $fields );
		}
		$entry = array( 'item_id' => (int) $item['id'], 'staff_id' => $staff, 'day' => $day, 'part' => $part, 'party' => $party );
		if ( self::free_slots( $entry ) ) {
			return self::err( 'free', __( 'There are free times on this day. Please choose one to book directly.', 'zeplanix-flow' ), array(), 409 );
		}
		$norm = Util::norm_email( $email );
		if ( self::opted_out( $email ) ) {
			if ( empty( $in['resubscribe'] ) ) {
				// Afmelding respecteren: niet stilzwijgend opnieuw inschrijven.
				return self::err( 'optout', __( 'This email address has stopped all waitlist emails. Tick the box to receive offers again.', 'zeplanix-flow' ), array( 'resubscribe' ), 409 );
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'contacts' ) . ' SET waitlist_optout_gmt = NULL WHERE email_norm = %s', $norm ) );
			Util::audit( null, 'waitlist.resubscribed', array( '_actor' => 'client' ) );
		}
		$dupe = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT w.id FROM ' . Db::t( 'waitlist' ) . ' w JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = w.dossier_id JOIN ' . Db::t( 'contacts' ) . " c ON c.id = d.contact_id
				WHERE w.item_id = %d AND w.day = %s AND w.status IN ('waiting','offered') AND c.email_norm = %s",
				(int) $item['id'],
				$day,
				$norm
			)
		);
		if ( $dupe ) {
			return self::err( 'dupe', __( 'You are already on the waitlist for this day.', 'zeplanix-flow' ), array( 'email' ), 409 );
		}
		$token = Util::token();
		$res   = Db::tx(
			function () use ( $wpdb, $in, $item, $first, $email, $phone, $entry, $token ) {
				$contact = Dossiers::find_or_create_contact(
					array(
						'first_name' => $first,
						'last_name'  => $in['last_name'] ?? '',
						'email'      => $email,
						'phone'      => $phone,
					),
					false
				);
				$dossier = Dossiers::create( $contact, null, $item['name'], 'waitlist' );
				if ( is_wp_error( $dossier ) ) {
					throw new \RuntimeException( 'dossier' );
				}
				$ok = $wpdb->insert(
					Db::t( 'waitlist' ),
					array(
						'dossier_id'  => $dossier['id'],
						'item_id'     => $entry['item_id'],
						'staff_id'    => $entry['staff_id'] ? $entry['staff_id'] : null,
						'day'         => $entry['day'],
						'part'        => $entry['part'],
						'party'       => $entry['party'],
						'token_hash'  => hash( 'sha256', $token ),
						'token_enc'   => Crypto::seal( $token ),
						'status'      => 'waiting',
						'created_gmt' => Db::now(),
					)
				);
				if ( ! $ok ) {
					throw new \RuntimeException( 'waitlist' );
				}
				$id = (int) $wpdb->insert_id;
				Util::audit( $dossier['id'], 'waitlist.joined', array( '_actor' => 'client', 'day' => $entry['day'], 'part' => $entry['part'] ), 'waitlist', $id );
				return array( 'id' => $id, 'dossier_id' => (int) $dossier['id'], 'number' => $dossier['number'] );
			}
		);
		if ( ! is_array( $res ) ) {
			return self::err( 'db', __( 'Something went wrong. Please try again.', 'zeplanix-flow' ), array(), 500 );
		}
		self::mail_joined( $res['id'], $token );
		return array( 'id' => $res['id'], 'token' => $token, 'number' => $res['number'] );
	}

	/**
	 * Rij met klant en dienst.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$r = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT w.*, d.number, c.first_name, c.last_name, c.email, c.phone, c.waitlist_optout_gmt, i.name AS item_name, s.name AS staff_name FROM ' . Db::t( 'waitlist' ) . ' w
				JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = w.dossier_id JOIN ' . Db::t( 'contacts' ) . ' c ON c.id = d.contact_id
				LEFT JOIN ' . Db::t( 'catalog' ) . ' i ON i.id = w.item_id LEFT JOIN ' . Db::t( 'staff' ) . ' s ON s.id = w.staff_id WHERE w.id = %d',
				(int) $id
			),
			ARRAY_A
		);
		return $r ?: null;
	}

	/** Rij via de link. */
	public static function by_token( $token ) {
		global $wpdb;
		$token = (string) $token;
		if ( ! preg_match( '/^[A-Za-z0-9_-]{20,80}$/', $token ) ) {
			return null;
		}
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'waitlist' ) . ' WHERE token_hash = %s', hash( 'sha256', $token ) ) );
		return $id ? self::get( (int) $id ) : null;
	}

	/** Kan met deze link nog geboekt worden? */
	public static function offer_open( array $e ) {
		return 'offered' === $e['status'] && $e['offer_until_gmt'] && strtotime( $e['offer_until_gmt'] . ' UTC' ) >= time();
	}

	/** Klant verlaat de wachtlijst. */
	public static function leave( $token ) {
		global $wpdb;
		$e = self::by_token( $token );
		if ( ! $e ) {
			return self::err( 'token', __( 'This link is no longer valid.', 'zeplanix-flow' ), array(), 404 );
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'waitlist' ) . " SET status = 'left' WHERE id = %d AND status IN ('waiting','offered')", (int) $e['id'] ) );
		if ( 1 === (int) $n ) {
			Util::audit( (int) $e['dossier_id'], 'waitlist.left', array( '_actor' => 'client' ), 'waitlist', (int) $e['id'] );
			if ( 'offered' === $e['status'] ) {
				self::release_hold( $e );
				self::process( (int) $e['item_id'], $e['day'] ); // Plaats en aanbod meteen naar de volgende.
			}
		}
		return true;
	}

	/** Zaak verwijdert iemand van de wachtlijst. */
	public static function remove( $id ) {
		global $wpdb;
		$e = self::get( $id );
		if ( ! $e ) {
			return false;
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'waitlist' ) . " SET status = 'removed' WHERE id = %d AND status IN ('waiting','offered')", (int) $id ) );
		if ( 1 === (int) $n ) {
			Util::audit( (int) $e['dossier_id'], 'waitlist.removed', array( '_actor' => 'staff' ), 'waitlist', (int) $id );
			if ( 'offered' === $e['status'] ) {
				self::release_hold( $e );
			}
			self::process( (int) $e['item_id'], $e['day'] );
		}
		return 1 === (int) $n;
	}

	/**
	 * Boeking via een aanbod gelukt: rij afsluiten. Ook als iemand die nog wachtte zelf boekte op die dag.
	 *
	 * @param int    $item_id Dienst.
	 * @param string $email   E-mail van de boeker.
	 * @param string $day     Dag (lokaal).
	 * @param int    $appt    Afspraak.
	 */
	public static function booked( $item_id, $email, $day, $appt ) {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT w.id FROM ' . Db::t( 'waitlist' ) . ' w JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = w.dossier_id JOIN ' . Db::t( 'contacts' ) . " c ON c.id = d.contact_id
				WHERE w.item_id = %d AND w.day = %s AND w.status IN ('waiting','offered') AND c.email_norm = %s",
				(int) $item_id,
				$day,
				Util::norm_email( $email )
			)
		);
		$freed = false;
		foreach ( $ids as $id ) {
			$e = self::get( (int) $id );
			$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'waitlist' ) . " SET status = 'booked', appointment_id = %d WHERE id = %d AND status IN ('waiting','offered')", (int) $appt, (int) $id ) );
			if ( 1 !== (int) $n || ! $e ) {
				continue;
			}
			Util::audit( (int) $e['dossier_id'], 'waitlist.booked', array( '_actor' => 'client' ), 'waitlist', (int) $id );
			if ( 'offered' === $e['status'] ) {
				// Een vastgehouden plaats die niet gebruikt werd (andere tijd gekozen) komt vrij.
				$freed = self::release_hold( $e, (int) $appt ) || $freed;
				self::note_refilled( $e );
			}
		}
		if ( $freed ) {
			self::process( (int) $item_id, $day );
		}
	}

	/**
	 * Voorlopige afspraak van een aanbod vrijgeven (niet als het de nieuwe afspraak zelf is).
	 *
	 * @param array $e      Wachtlijstrij.
	 * @param int   $except Afspraak die blijft.
	 * @return bool Vrijgegeven?
	 */
	private static function release_hold( array $e, $except = 0 ) {
		global $wpdb;
		$appt = (int) ( $e['appointment_id'] ?? 0 );
		if ( ! $appt || $appt === (int) $except ) {
			return false;
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'expired', updated_gmt = %s WHERE id = %d AND status = 'held'", Db::now(), $appt ) );
		return 1 === (int) $n;
	}

	/**
	 * Vastgehouden plaats van een open aanbod voor deze klant, dienst en dag (binnen de vergrendeling gebruiken).
	 *
	 * @param int    $item_id Dienst.
	 * @param string $email   E-mail.
	 * @param string $day     Dag (lokaal).
	 * @return int Afspraak-id of 0.
	 */
	public static function held_for( $item_id, $email, $day ) {
		global $wpdb;
		$norm = Util::norm_email( $email );
		if ( ! $norm ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT a.id FROM ' . Db::t( 'waitlist' ) . ' w JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = w.dossier_id JOIN ' . Db::t( 'contacts' ) . ' c ON c.id = d.contact_id
				JOIN ' . Db::t( 'appointments' ) . " a ON a.id = w.appointment_id
				WHERE w.item_id = %d AND w.day = %s AND w.status = 'offered' AND c.email_norm = %s AND a.status = 'held' AND a.hold_until_gmt > %s LIMIT 1",
				(int) $item_id,
				$day,
				$norm,
				Db::now()
			)
		);
	}

	/**
	 * Aanbod aannemen via de link: bevestigt precies de vastgehouden afspraak. Idempotent (dubbelklik veilig).
	 * Moet er online betaald worden, dan wordt het een gewone betaalreservering (pending_payment); de oproeper start
	 * daarna de betaling (Payments::start) buiten de vergrendeling.
	 *
	 * @param string $token Link-token.
	 * @return array|\WP_Error [ id, status, token, repeated ]
	 */
	public static function accept( $token ) {
		global $wpdb;
		$e = self::by_token( $token );
		if ( ! $e ) {
			return self::err( 'token', __( 'This link is no longer valid.', 'zeplanix-flow' ), array(), 404 );
		}
		$appt = (int) $e['appointment_id'];
		if ( 'booked' === $e['status'] && $appt ) {
			$a = Booking::get( $appt );
			if ( $a && in_array( $a['status'], array( 'confirmed', 'pending_payment' ), true ) ) {
				return array( 'id' => $appt, 'status' => $a['status'], 'token' => Crypto::open( (string) $a['token_enc'] ), 'repeated' => true );
			}
		}
		if ( ! self::offer_open( $e ) || ! $appt ) {
			return self::err( 'expired', __( 'This offer has expired. You can still choose another free time below.', 'zeplanix-flow' ), array(), 410 );
		}
		$lock = Lock::acquire( 'booking' );
		if ( ! $lock ) {
			return self::err( 'busy', __( 'It is very busy right now. Please try again.', 'zeplanix-flow' ), array(), 503 );
		}
		$pay = false;
		$a   = Booking::get( $appt ); // Opnieuw lezen binnen de vergrendeling.
		if ( ! $a || 'held' !== $a['status'] ) {
			Lock::release( $lock );
			return self::err( 'expired', __( 'This offer has expired. You can still choose another free time below.', 'zeplanix-flow' ), array(), 410 );
		}
		// Nog altijd mogelijk? (bv. medewerker intussen afwezig gemeld of werkuren gewijzigd)
		$item   = Catalog::get( (int) $a['item_id'] );
		$member = Staff::get( (int) $a['staff_id'] );
		if ( ! $item || ! $member || ! Booking::first_free( $item, array( $member ), new \DateTimeImmutable( $a['start_gmt'], new \DateTimeZone( 'UTC' ) ), $appt, false, (int) $a['party_size'] ) ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'expired', updated_gmt = %s WHERE id = %d AND status = 'held'", Db::now(), $appt ) );
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'waitlist' ) . " SET status = 'waiting', offer_until_gmt = NULL, appointment_id = NULL WHERE id = %d AND status = 'offered'", (int) $e['id'] ) );
			Lock::release( $lock );
			// De klant blijft op de wachtlijst en krijgt een nieuw aanbod zodra er iets past.
			Util::audit( (int) $e['dossier_id'], 'waitlist.offer_withdrawn', array( '_actor' => 'system' ), 'waitlist', (int) $e['id'] );
			self::process( (int) $e['item_id'], $e['day'] );
			return self::err( 'gone', __( 'Sorry, this place is no longer available. You stay on the waitlist and we will email you when another place becomes free.', 'zeplanix-flow' ), array(), 409 );
		}
		try {
			$pay = (int) $a['due_now_cents'] > 0 && Payments::available();
			$now = Db::now();
			// Statusvoorwaarde + vervaltijd: een verlopen aanbod kan nooit nog bevestigd worden.
			if ( $pay ) {
				$sql = $wpdb->prepare(
					'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'pending_payment', hold_until_gmt = %s, updated_gmt = %s WHERE id = %d AND status = 'held' AND hold_until_gmt > %s",
					gmdate( 'Y-m-d H:i:s', time() + 60 * max( 5, (int) Util::setting( 'hold_minutes' ) ) ),
					$now,
					$appt,
					$now
				);
			} else {
				$sql = $wpdb->prepare(
					'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'confirmed', confirmed_gmt = %s, hold_until_gmt = NULL, updated_gmt = %s WHERE id = %d AND status = 'held' AND hold_until_gmt > %s",
					$now,
					$now,
					$appt,
					$now
				);
			}
			$n = $wpdb->query( $sql );
			if ( 1 !== (int) $n ) {
				return self::err( 'expired', __( 'This offer has expired. You can still choose another free time below.', 'zeplanix-flow' ), array(), 410 );
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'waitlist' ) . " SET status = 'booked' WHERE id = %d AND status = 'offered'", (int) $e['id'] ) );
			$wpdb->update( Db::t( 'dossiers' ), array( 'stage' => 'planned', 'updated_gmt' => $now ), array( 'id' => (int) $a['dossier_id'] ) );
			Util::audit( (int) $a['dossier_id'], 'waitlist.accepted', array( '_actor' => 'client', 'pay' => $pay ), 'appointment', $appt );
		} finally {
			Lock::release( $lock );
		}
		// Mails buiten de vergrendeling.
		self::note_refilled( $e );
		if ( ! $pay ) {
			Notify::confirmed( $appt );
		}
		$a = Booking::get( $appt );
		return array( 'id' => $appt, 'status' => $pay ? 'pending_payment' : 'confirmed', 'token' => Crypto::open( (string) $a['token_enc'] ), 'repeated' => false );
	}

	/**
	 * Betaling kon niet starten na accepteren: terug naar het vastgehouden aanbod (de klant kan opnieuw proberen).
	 *
	 * @param int $appt Afspraak.
	 */
	public static function undo_accept( $appt ) {
		global $wpdb;
		$e = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'waitlist' ) . " WHERE appointment_id = %d AND status = 'booked'", (int) $appt ), ARRAY_A );
		if ( ! $e ) {
			Booking::release( (int) $appt );
			return;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'held', hold_until_gmt = %s WHERE id = %d AND status = 'pending_payment'", $e['offer_until_gmt'], (int) $appt ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'waitlist' ) . " SET status = 'offered' WHERE id = %d AND status = 'booked'", (int) $e['id'] ) );
	}

	/** Heeft dit e-mailadres alle wachtlijstberichten gestopt? */
	public static function opted_out( $email ) {
		global $wpdb;
		$norm = Util::norm_email( $email );
		return $norm && (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Db::t( 'contacts' ) . ' WHERE email_norm = %s AND waitlist_optout_gmt IS NOT NULL LIMIT 1', $norm ) );
	}

	/**
	 * Afmelden voor alle wachtlijstaanbiedingen van dit e-mailadres (via de link in een wachtlijstmail).
	 *
	 * @param string $token Link-token.
	 * @return true|\WP_Error
	 */
	public static function stop_all( $token ) {
		global $wpdb;
		$e = self::by_token( $token );
		if ( ! $e ) {
			return self::err( 'token', __( 'This link is no longer valid.', 'zeplanix-flow' ), array(), 404 );
		}
		$norm = Util::norm_email( $e['email'] );
		if ( ! $norm ) {
			return self::err( 'token', __( 'This link is no longer valid.', 'zeplanix-flow' ), array(), 404 );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'contacts' ) . ' SET waitlist_optout_gmt = %s WHERE email_norm = %s AND waitlist_optout_gmt IS NULL', Db::now(), $norm ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT w.id FROM ' . Db::t( 'waitlist' ) . ' w JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = w.dossier_id JOIN ' . Db::t( 'contacts' ) . " c ON c.id = d.contact_id
				WHERE w.status IN ('waiting','offered') AND c.email_norm = %s",
				$norm
			),
			ARRAY_A
		) ?: array();
		$redo = array();
		foreach ( $rows as $r ) {
			$x = self::get( (int) $r['id'] );
			$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'waitlist' ) . " SET status = 'left' WHERE id = %d AND status IN ('waiting','offered')", (int) $r['id'] ) );
			if ( 1 === (int) $n && $x ) {
				if ( 'offered' === $x['status'] && self::release_hold( $x ) ) {
					$redo[ $x['item_id'] . '|' . $x['day'] ] = array( (int) $x['item_id'], $x['day'] );
				}
			}
		}
		Util::audit( (int) $e['dossier_id'], 'waitlist.opted_out', array( '_actor' => 'client', 'entries' => count( $rows ) ), 'waitlist', (int) $e['id'] );
		foreach ( $redo as $g ) {
			self::process( $g[0], $g[1] ); // Vrijgekomen aanbod meteen naar de volgende.
		}
		return true;
	}

	/**
	 * Wachtlijst verwerken. Idempotent; veilig om vaak aan te roepen.
	 *
	 * Eerst vervallen aanbiedingen afsluiten (status missed, voorlopige afspraak vrij), dan per dienst en dag elke
	 * wachtende voor wie een vrij moment past een aanbod geven dat dat moment vasthoudt. Alles binnen de vergrendeling,
	 * zodat twee klanten nooit dezelfde plaats krijgen; mails pas daarna.
	 *
	 * @param int|null    $item_id Alleen deze dienst (na annuleren/verzetten), anders alles.
	 * @param string|null $day     Alleen deze dag.
	 * @return int Aantal verstuurde aanbiedingen.
	 */
	public static function process( $item_id = null, $day = null ) {
		global $wpdb;
		if ( ! self::enabled() ) {
			return 0;
		}
		$t     = Db::t( 'waitlist' );
		$today = wp_date( 'Y-m-d' );
		$lock  = Lock::acquire( 'booking' );
		if ( ! $lock ) {
			return 0; // Druk: de cron probeert het binnen 5 minuten opnieuw.
		}
		$sent = array();
		try {
			// Voorbije dagen en verlopen aanbiedingen afsluiten; hun vastgehouden plaats komt vrij.
			$old = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE ( status IN ('waiting','offered') AND day < %s ) OR ( status = 'offered' AND offer_until_gmt < %s )", $today, Db::now() ), ARRAY_A ) ?: array();
			foreach ( $old as $e ) {
				$to = $e['day'] < $today ? 'expired' : 'missed';
				$n  = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = %s WHERE id = %d AND status = %s", $to, (int) $e['id'], $e['status'] ) );
				if ( 1 === (int) $n && 'offered' === $e['status'] ) {
					self::release_hold( $e );
					Util::audit( (int) $e['dossier_id'], 'waitlist.' . $to, array( '_actor' => 'system' ), 'waitlist', (int) $e['id'] );
				}
			}

			$where = $wpdb->prepare( "status = 'waiting' AND day >= %s", $today );
			if ( $item_id ) {
				$where .= $wpdb->prepare( ' AND item_id = %d', (int) $item_id );
			}
			if ( $day ) {
				$where .= $wpdb->prepare( ' AND day = %s', $day );
			}
			$groups = $wpdb->get_results( "SELECT item_id, day FROM {$t} WHERE {$where} GROUP BY item_id, day LIMIT 200", ARRAY_A ) ?: array();
			foreach ( $groups as $g ) {
				$waiting = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT w.*, c.waitlist_optout_gmt FROM {$t} w JOIN " . Db::t( 'dossiers' ) . ' d ON d.id = w.dossier_id JOIN ' . Db::t( 'contacts' ) . " c ON c.id = d.contact_id
						WHERE w.item_id = %d AND w.day = %s AND w.status = 'waiting' ORDER BY w.created_gmt, w.id",
						(int) $g['item_id'],
						$g['day']
					),
					ARRAY_A
				) ?: array();
				foreach ( $waiting as $e ) {
					if ( ! empty( $e['waitlist_optout_gmt'] ) ) {
						// Afgemeld voor alle aanbiedingen: nooit nog een aanbod sturen.
						$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'left' WHERE id = %d AND status = 'waiting'", (int) $e['id'] ) );
						continue;
					}
					$slots = self::free_slots( $e );
					if ( ! $slots ) {
						continue; // Past niet (dagdeel, groepsgrootte, medewerker): de volgende kan wel passen.
					}
					$minutes = max( 10, (int) Util::setting( 'waitlist_offer_minutes' ) );
					$until   = gmdate( 'Y-m-d H:i:s', time() + $minutes * MINUTE_IN_SECONDS );
					$appt    = Booking::hold_for_waitlist( $e, $slots[0], $until );
					if ( ! $appt ) {
						continue;
					}
					$n = $wpdb->query(
						$wpdb->prepare(
							"UPDATE {$t} SET status = 'offered', notified_gmt = %s, offer_until_gmt = %s, appointment_id = %d WHERE id = %d AND status = 'waiting'",
							Db::now(),
							$until,
							$appt,
							(int) $e['id']
						)
					);
					if ( 1 !== (int) $n ) {
						$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'expired' WHERE id = %d AND status = 'held'", $appt ) );
						continue;
					}
					Util::audit( (int) $e['dossier_id'], 'waitlist.offered', array( '_actor' => 'system', 'start' => $slots[0]['start'], 'appointment' => $appt ), 'waitlist', (int) $e['id'] );
					$sent[] = array( (int) $e['id'], $minutes );
				}
			}
		} finally {
			Lock::release( $lock );
		}
		foreach ( $sent as $s ) {
			self::mail_offer( $s[0], $s[1] );
		}
		return count( $sent );
	}

	/** Dag als getal voor de invulgraad (audit subject_id). */
	private static function day_key( $day ) {
		return (int) str_replace( '-', '', (string) $day );
	}

	/**
	 * Invulgraad: er kwam een plaats vrij (annulering of verzetting). Telt alleen als er toen iemand wachtte.
	 *
	 * @param array $a Afspraak zoals vóór de wijziging (Booking::get).
	 */
	public static function note_freed( array $a ) {
		global $wpdb;
		if ( ! self::enabled() || empty( $a['item_id'] ) ) {
			return;
		}
		$day     = Booking::local( $a )->format( 'Y-m-d' );
		$waiting = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'waitlist' ) . " WHERE item_id = %d AND day = %s AND status = 'waiting'", (int) $a['item_id'], $day ) );
		if ( $waiting > 0 ) {
			Util::audit( (int) $a['dossier_id'], 'waitlist.freed', array( '_actor' => 'system', 'seats' => max( 1, (int) ( $a['party_size'] ?? 1 ) ), 'item' => (int) $a['item_id'], 'appointment' => (int) $a['id'] ), 'wl_day', self::day_key( $day ) );
		}
	}

	/** Invulgraad: een aanbod werd aangenomen (de plaats is opnieuw ingevuld via de wachtlijst). Eén keer per rij. */
	private static function note_refilled( array $e ) {
		global $wpdb;
		$seen = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Db::t( 'audit' ) . " WHERE subject_type = 'wl_day' AND subject_id = %d AND event = 'waitlist_refilled' AND data LIKE %s LIMIT 1", self::day_key( $e['day'] ), '%"waitlist":' . (int) $e['id'] . '}' ) );
		if ( $seen ) {
			return; // Bv. opnieuw aanvaard nadat de betaling niet kon starten.
		}
		Util::audit( (int) $e['dossier_id'], 'waitlist.refilled', array( '_actor' => 'client', 'seats' => max( 1, (int) $e['party'] ), 'item' => (int) $e['item_id'], 'waitlist' => (int) $e['id'] ), 'wl_day', self::day_key( $e['day'] ) );
	}

	/** Gebeurtenissen optellen. */
	private static function fill_sum( array $rows ) {
		$out = array( 'freed' => 0, 'refilled' => 0 );
		foreach ( $rows as $r ) {
			$d   = json_decode( (string) $r['data'], true );
			$key = 'waitlist_freed' === $r['event'] ? 'freed' : 'refilled';
			$out[ $key ] += max( 1, (int) ( $d['seats'] ?? 1 ) );
		}
		return $out;
	}

	/**
	 * Invulgraad voor de plaatsen van één dag (agenda).
	 *
	 * @param string $day Y-m-d.
	 * @return array [ freed, refilled ]
	 */
	public static function fill_day( $day ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT event, data FROM ' . Db::t( 'audit' ) . " WHERE subject_type = 'wl_day' AND subject_id = %d AND event IN ('waitlist_freed','waitlist_refilled')", self::day_key( $day ) ), ARRAY_A ) ?: array();
		return self::fill_sum( $rows );
	}

	/**
	 * Invulgraad van de laatste dagen (gebeurtenissen in die periode), voor de instellingen.
	 *
	 * @param int $days Aantal dagen.
	 * @return array [ freed, refilled ]
	 */
	public static function fill_recent( $days = 30 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT event, data FROM ' . Db::t( 'audit' ) . " WHERE subject_type = 'wl_day' AND event IN ('waitlist_freed','waitlist_refilled') AND created_gmt >= %s", gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS ) ), ARRAY_A ) ?: array();
		return self::fill_sum( $rows );
	}

	/** Invulgraad als zin. */
	public static function fill_text( array $f, $label ) {
		if ( ! $f['freed'] && ! $f['refilled'] ) {
			/* translators: %s: label such as "Waitlist, last 30 days" */
			return sprintf( __( '%s: no places became free while people were waiting.', 'zeplanix-flow' ), $label );
		}
		$pct = $f['freed'] ? (int) round( 100 * min( $f['refilled'], $f['freed'] ) / $f['freed'] ) : 100;
		/* translators: 1: label, 2: places freed, 3: places refilled, 4: percentage */
		return sprintf( _n( '%1$s: %2$d place became free while people were waiting, %3$d filled again via the waitlist (%4$d%%).', '%1$s: %2$d places became free while people were waiting, %3$d filled again via the waitlist (%4$d%%).', (int) $f['freed'], 'zeplanix-flow' ), $label, $f['freed'], $f['refilled'], $pct );
	}

	/** Boekingspagina met aanbod. */
	public static function offer_url( $token ) {
		$page = (int) Util::setting( 'page_booking' );
		$base = $page ? get_permalink( $page ) : home_url( '/' );
		return add_query_arg( \Zeplanix\Flow\Core\Qv::WAIT, rawurlencode( $token ), $base );
	}

	/** Link om de wachtlijst te verlaten. */
	public static function leave_url( $token ) {
		return add_query_arg( array( \Zeplanix\Flow\Core\Qv::WAIT => rawurlencode( $token ), \Zeplanix\Flow\Core\Qv::LEAVE => 1 ), self::offer_url( $token ) );
	}

	/** Link om alle wachtlijstberichten voor dit e-mailadres te stoppen. */
	public static function stop_url( $token ) {
		return add_query_arg( array( \Zeplanix\Flow\Core\Qv::WAIT => rawurlencode( $token ), \Zeplanix\Flow\Core\Qv::STOP => 1 ), self::offer_url( $token ) );
	}

	/** Bevestiging: je staat op de wachtlijst. */
	private static function mail_joined( $id, $token ) {
		$e = self::get( $id );
		if ( ! $e ) {
			return;
		}
		$day  = wp_date( get_option( 'date_format' ), strtotime( $e['day'] . ' 12:00 UTC' ) );
		$html = '<p>' . esc_html( sprintf( /* translators: %s: first name */ __( 'Hello %s,', 'zeplanix-flow' ), $e['first_name'] ) ) . '</p>'
			. '<p>' . esc_html( sprintf( /* translators: 1: service, 2: day, 3: part of day */ __( 'You are on the waitlist for %1$s on %2$s (%3$s). As soon as a place becomes free, we will email you a link to book it.', 'zeplanix-flow' ), $e['item_name'], $day, self::part_label( $e['part'] ) ) ) . '</p>'
			. '<p><a href="' . esc_url( self::leave_url( $token ) ) . '">' . esc_html__( 'Remove me from the waitlist', 'zeplanix-flow' ) . '</a> · <a href="' . esc_url( self::stop_url( $token ) ) . '">' . esc_html__( 'Stop all waitlist emails', 'zeplanix-flow' ) . '</a></p>';
		Mailer::once( 'waitlist_joined:' . $id, (int) $e['dossier_id'], 'waitlist_joined', $e['email'], __( 'You are on the waitlist', 'zeplanix-flow' ), $html );
	}

	/** Aanbod: er is een plaats vrij en ze wordt voor de klant vastgehouden. */
	private static function mail_offer( $id, $minutes ) {
		$e = self::get( $id );
		if ( ! $e ) {
			return;
		}
		$token = Crypto::open( (string) $e['token_enc'] );
		$a     = $e['appointment_id'] ? Booking::get( (int) $e['appointment_id'] ) : null;
		if ( ! $token || ! $a ) {
			return;
		}
		$when  = Notify::when( $a );
		$until = wp_date( get_option( 'time_format' ), strtotime( $e['offer_until_gmt'] . ' UTC' ) );
		$html  = '<p>' . esc_html( sprintf( /* translators: %s: first name */ __( 'Hello %s,', 'zeplanix-flow' ), $e['first_name'] ) ) . '</p>'
			. '<p>' . esc_html( sprintf( /* translators: 1: service, 2: date and time, 3: team member */ __( 'Good news: a place became free for %1$s on %2$s with %3$s.', 'zeplanix-flow' ), $e['item_name'], $when, (string) $a['staff_name'] ) ) . '</p>'
			. '<p>' . esc_html( sprintf( /* translators: 1: minutes, 2: time */ __( 'We are holding this place for you for %1$d minutes, until %2$s. After that, we offer it to the next person.', 'zeplanix-flow' ), $minutes, $until ) ) . '</p>'
			. '<p><a href="' . esc_url( self::offer_url( $token ) ) . '" style="display:inline-block;background:#0f7a5f;color:#fff;padding:12px 22px;border-radius:999px;text-decoration:none;font-weight:600">' . esc_html__( 'Confirm this place', 'zeplanix-flow' ) . '</a></p>'
			. '<p style="font-size:13px;color:#5b6461"><a href="' . esc_url( self::leave_url( $token ) ) . '">' . esc_html__( 'No thanks, give it to the next person', 'zeplanix-flow' ) . '</a> · <a href="' . esc_url( self::stop_url( $token ) ) . '">' . esc_html__( 'Stop all waitlist emails', 'zeplanix-flow' ) . '</a></p>';
		// Eerste aanbod met de vaste sleutel; een later aanbod voor dezelfde inschrijving (vorige plaats ingetrokken) apart.
		if ( 'duplicate' === Mailer::once( 'waitlist_offer:' . $id, (int) $e['dossier_id'], 'waitlist_offer', $e['email'], __( 'A place became free', 'zeplanix-flow' ), $html ) ) {
			Mailer::once( 'waitlist_offer:' . $id . ':' . (int) $e['appointment_id'], (int) $e['dossier_id'], 'waitlist_offer', $e['email'], __( 'A place became free', 'zeplanix-flow' ), $html );
		}
	}

	/**
	 * Wachtlijst van een dag (beheer).
	 *
	 * @param string $day Y-m-d.
	 * @return array
	 */
	public static function for_day( $day ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'waitlist' ) . " WHERE day = %s AND status IN ('waiting','offered','booked','missed') ORDER BY created_gmt, id", $day ) );
		return array_values( array_filter( array_map( array( __CLASS__, 'get' ), array_map( 'intval', $ids ) ) ) );
	}

	/** Leesbare status. */
	public static function status_label( $s ) {
		$map = array(
			'waiting' => __( 'Waiting', 'zeplanix-flow' ),
			'offered' => __( 'Offer sent', 'zeplanix-flow' ),
			'booked'  => __( 'Booked', 'zeplanix-flow' ),
			'missed'  => __( 'Did not respond', 'zeplanix-flow' ),
			'left'    => __( 'Left the waitlist', 'zeplanix-flow' ),
			'removed' => __( 'Removed', 'zeplanix-flow' ),
			'expired' => __( 'Expired', 'zeplanix-flow' ),
		);
		return $map[ $s ] ?? $s;
	}
}
