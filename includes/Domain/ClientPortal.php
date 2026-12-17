<?php
/**
 * Klantomgeving (M8): één geheime link per dossier met de offertes, werkbonnen en hun pdf's, betaalverzoeken, afspraken
 * en het volgende onderhoud. Alleen wat de klant al kreeg (geen interne notities, geen kostprijzen) en geen naam, e-mail
 * of telefoonnummer op de pagina zelf: een link kan doorgestuurd worden.
 *
 * Een nieuwe link maakt de vorige ongeldig. Privacy wist de link. Alleen de hash staat doorzoekbaar in de database; de
 * link zelf versleuteld (om ze opnieuw te kunnen tonen of mailen).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Crypto;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Mailer;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Klantomgeving.
 */
final class ClientPortal {

	/** Klantlink (eigen pagina zonder thema). */
	public static function url( $token ) {
		return \Zeplanix\Flow\Front\Router::url( 'client', $token );
	}

	/** Token van een dossier ('' als er geen geldige link is). */
	public static function token( array $d ) {
		if ( empty( $d['client_token_hash'] ) ) {
			return '';
		}
		$t = Crypto::open( (string) ( $d['client_token_enc'] ?? '' ) );
		return preg_match( '/^[a-f0-9]{48}$/D', $t ) && hash_equals( (string) $d['client_token_hash'], hash( 'sha256', $t ) ) ? $t : '';
	}

	/** Link van een dossier, of ''. */
	public static function link( array $d ) {
		$t = self::token( $d );
		return '' === $t ? '' : self::url( $t );
	}

	/**
	 * Dossier bij een link.
	 *
	 * @param string $token Token.
	 * @return array|null
	 */
	public static function by_token( $token ) {
		global $wpdb;
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{48}$/D', $token ) ) {
			return null;
		}
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'dossiers' ) . ' WHERE client_token_hash = %s', hash( 'sha256', $token ) ) );
		return $id ? Dossiers::get( $id ) : null;
	}

	/** Geen toegang. */
	private static function denied() {
		return new \WP_Error( 'denied', __( 'You are not allowed to do this.', 'zeplanix-flow' ), array( 'status' => 403 ) );
	}

	/**
	 * Link maken (planner, eigenaar). Bestaat er al een, dan blijft die, behalve bij $renew: dan is de oude meteen
	 * ongeldig.
	 *
	 * @param int  $dossier_id Dossier.
	 * @param bool $renew      Nieuwe link (oude ongeldig).
	 * @return string|\WP_Error Token.
	 */
	public static function create( $dossier_id, $renew = false ) {
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		return self::issue( (int) $dossier_id, (bool) $renew );
	}

	/**
	 * Link maken zonder rechtencontrole (alleen intern: de klant vraagt zijn link via een servicekaart; de mail gaat naar
	 * het adres van het dossier, nooit naar het scherm).
	 *
	 * @param int  $dossier_id Dossier.
	 * @param bool $renew      Nieuwe link.
	 * @return string|\WP_Error
	 */
	private static function issue( $dossier_id, $renew ) {
		global $wpdb;
		$d = Dossiers::get( $dossier_id );
		if ( ! $d ) {
			return new \WP_Error( 'dossier', __( 'File not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$old = self::token( $d );
		if ( '' !== $old && ! $renew ) {
			return $old;
		}
		$token = Util::token( 24 );
		$enc   = Crypto::seal( $token );
		if ( '' === $enc ) {
			return new \WP_Error( 'crypto', __( 'The link could not be made. Nothing was changed. Please try again.', 'zeplanix-flow' ), array( 'status' => 500 ) );
		}
		// Vergelijken en schrijven op de oude hash: twee klikken tegelijk → één link.
		$cur = $d['client_token_hash'];
		$sql = 'UPDATE ' . Db::t( 'dossiers' ) . ' SET client_token_hash = %s, client_token_enc = %s, client_token_gmt = %s WHERE id = %d AND ' . ( null === $cur ? 'client_token_hash IS NULL' : 'client_token_hash = %s' );
		$arg = array( hash( 'sha256', $token ), $enc, Db::now(), (int) $d['id'] );
		if ( null !== $cur ) {
			$arg[] = $cur;
		}
		$n = (int) $wpdb->query( $wpdb->prepare( $sql, $arg ) );
		if ( 1 !== $n ) {
			$fresh = self::token( (array) Dossiers::get( (int) $d['id'] ) );
			return '' !== $fresh ? $fresh : new \WP_Error( 'race', __( 'The file was changed in the meantime. Nothing was changed. Please try again.', 'zeplanix-flow' ), array( 'status' => 409 ) );
		}
		Util::audit( (int) $d['id'], '' !== $old || null !== $cur ? 'client_portal.renewed' : 'client_portal.created', array(), 'dossier', (int) $d['id'] );
		return $token;
	}

	/** Link intrekken (planner): de klantomgeving is niet meer bereikbaar tot er een nieuwe link is. */
	public static function revoke( $dossier_id ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$d = Dossiers::get( (int) $dossier_id );
		if ( ! $d ) {
			return new \WP_Error( 'dossier', __( 'File not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		if ( null === $d['client_token_hash'] ) {
			return true;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'dossiers' ) . " SET client_token_hash = NULL, client_token_enc = '', client_token_gmt = NULL WHERE id = %d", (int) $d['id'] ) );
		Util::audit( (int) $d['id'], 'client_portal.revoked', array(), 'dossier', (int) $d['id'] );
		return true;
	}

	/**
	 * Link mailen naar de klant (planner). Hoogstens één keer per dag per link (dubbel klikken = één mail).
	 *
	 * @param int $dossier_id Dossier.
	 * @return string|\WP_Error sent|duplicate
	 */
	public static function send( $dossier_id ) {
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$d = Dossiers::get( (int) $dossier_id );
		if ( ! $d || ! is_email( (string) $d['email'] ) ) {
			return new \WP_Error( 'email', __( 'This customer has no valid email address. Add one to the file first.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$token = self::issue( (int) $d['id'], false );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		return self::mail( $d, $token, 'user' );
	}

	/**
	 * Intern (servicekaart): link maken als die nog ontbreekt en mailen naar het e-mailadres van het dossier.
	 *
	 * @param int $dossier_id Dossier.
	 * @return string sent|duplicate|failed|invalid
	 */
	public static function send_system( $dossier_id ) {
		$d = Dossiers::get( (int) $dossier_id );
		if ( ! $d || ! is_email( (string) $d['email'] ) || in_array( $d['stage'], array( 'cancelled' ), true ) ) {
			return 'invalid';
		}
		$token = self::issue( (int) $d['id'], false );
		return is_wp_error( $token ) ? 'failed' : self::mail( $d, $token, 'card' );
	}

	/**
	 * Mail opstellen en één keer per dag versturen.
	 *
	 * @param array  $d     Dossier.
	 * @param string $token Token.
	 * @param string $why   user|card.
	 * @return string|\WP_Error
	 */
	private static function mail( array $d, $token, $why ) {
		$m   = self::compose( $d, self::url( $token ) );
		$out = Mailer::once( 'client_portal:' . (int) $d['id'] . ':' . substr( hash( 'sha256', $token ), 0, 16 ) . ':' . wp_date( 'Y-m-d' ), (int) $d['id'], 'client_portal', (string) $d['email'], $m['subject'], $m['html'] );
		if ( 'sent' === $out ) {
			Util::audit( (int) $d['id'], 'client_portal.sent', array( '_actor' => 'card' === $why ? 'client' : 'system', 'via' => $why ), 'dossier', (int) $d['id'] );
		}
		if ( 'user' === $why && ! in_array( $out, array( 'sent', 'duplicate' ), true ) ) {
			return new \WP_Error( 'mail', __( 'The email could not be sent. Check the email address and your mail settings, then send it again.', 'zeplanix-flow' ), array( 'status' => 502 ) );
		}
		return $out;
	}

	/**
	 * Mail met de link.
	 *
	 * @param array  $d   Dossier.
	 * @param string $url Link.
	 * @return array{subject:string,html:string}
	 */
	public static function compose( array $d, $url ) {
		$company = (string) Util::setting( 'company' );
		$hello   = '' !== trim( (string) $d['first_name'] ) ? sprintf( /* translators: %s: first name */ __( 'Hello %s,', 'zeplanix-flow' ), $d['first_name'] ) : __( 'Hello,', 'zeplanix-flow' );
		$h       = '<p>' . esc_html( $hello ) . '</p>';
		$h      .= '<p>' . esc_html__( 'With this link you find your quotes, work orders, payment requests and appointments with us in one place, at any time.', 'zeplanix-flow' ) . '</p>';
		$h      .= '<p><a href="' . esc_url( $url ) . '" style="display:inline-block;background:#0e7c66;color:#fff;padding:12px 20px;border-radius:24px;text-decoration:none;font-weight:600">' . esc_html__( 'Open my customer page', 'zeplanix-flow' ) . '</a></p>';
		$h      .= '<p style="color:#5b6664;font-size:13px">' . esc_html__( 'Keep this email. Do not share the link: anyone with the link can see these documents. Lost it? Just ask us for a new link.', 'zeplanix-flow' ) . ' ' . esc_html( (string) $d['number'] ) . '</p>';
		return array(
			/* translators: %s: business name */
			'subject' => sprintf( __( 'Your customer page at %s', 'zeplanix-flow' ), $company ),
			'html'    => $h,
		);
	}

	/* ------------------------------------------------------------------ inhoud */

	/**
	 * Wat de klant ziet. Alleen verstuurde offertes, niet-geannuleerde werkbonnen, niet-geannuleerde betaalverzoeken,
	 * afspraken die er nog aan komen of afgewerkt zijn, en actieve onderhoudsreeksen van deze klant op dit adres.
	 *
	 * @param array $d Dossier.
	 * @return array{quotes:array,workorders:array,requests:array,upcoming:array,past:array,maintenance:array}
	 */
	public static function content( array $d ) {
		global $wpdb;
		$out = array(
			'quotes'      => array(),
			'workorders'  => array(),
			'requests'    => array(),
			'upcoming'    => array(),
			'past'        => array(),
			'maintenance' => array(),
		);
		foreach ( Quotes::for_dossier( (int) $d['id'] ) as $q ) {
			if ( (int) $q['current_version'] < 1 || 'draft' === $q['status'] ) {
				continue;
			}
			$token = Quotes::token( $q );
			$ver   = 'accepted' === $q['status'] && $q['accepted_version'] ? (int) $q['accepted_version'] : (int) $q['current_version'];
			$out['quotes'][] = array(
				'id'      => (int) $q['id'],
				'number'  => (string) $q['number'],
				'title'   => (string) $q['title'],
				'status'  => Quotes::shown_status( $q ),
				'version' => $ver,
				'url'     => '' !== $token ? Quotes::url( $token ) : '',
			);
		}
		foreach ( Workorders::for_dossier( (int) $d['id'] ) as $w ) {
			if ( 'cancelled' === $w['status'] ) {
				continue;
			}
			$link = '';
			if ( in_array( $w['status'], array( 'planned', 'in_progress' ), true ) && Workorders::proposal( (int) $w['id'] )['ids'] ) {
				$t    = Workorders::token( $w );
				$link = '' !== $t && (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'messages' ) . " WHERE dossier_id = %d AND template = 'workorder_extra'", (int) $d['id'] ) ) ? Workorders::url( $t ) : '';
			}
			$out['workorders'][] = array(
				'id'       => (int) $w['id'],
				'number'   => (string) $w['number'],
				'title'    => (string) $w['title'],
				'status'   => (string) $w['status'],
				'version'  => (int) $w['version'],
				'finished' => (string) $w['finished_gmt'],
				'extras'   => $link,
			);
		}
		foreach ( (array) PaymentRequests::for_dossier( (int) $d['id'] ) as $r ) {
			if ( 'cancelled' === $r['status'] ) {
				continue;
			}
			$out['requests'][] = array(
				'id'     => (int) $r['id'],
				'number' => (string) $r['number'],
				'status' => (string) $r['status'],
				'amount' => (int) $r['amount_cents'],
				'left'   => 'open' === $r['status'] ? PaymentRequests::remaining( $r ) : 0,
				'due'    => (string) $r['due_day'],
				'url'    => 'open' === $r['status'] ? PaymentRequests::link( $r ) : '',
			);
		}
		$ids = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'appointments' ) . " WHERE dossier_id = %d AND status IN ('pending_payment','confirmed','needs_reschedule','done') ORDER BY start_gmt", (int) $d['id'] ) );
		foreach ( $ids as $aid ) {
			$a = Booking::get( (int) $aid );
			if ( ! $a ) {
				continue;
			}
			$token = Crypto::open( (string) $a['token_enc'] );
			$row   = array(
				'id'     => (int) $a['id'],
				'when'   => Notify::when( $a ),
				'item'   => (string) $a['item_name'],
				'status' => (string) $a['status'],
				'url'    => '' !== $token && 'done' !== $a['status'] ? Notify::manage_url( $token ) : '',
			);
			if ( 'done' !== $a['status'] && strtotime( $a['end_gmt'] . ' UTC' ) >= time() ) {
				$out['upcoming'][] = $row;
			} elseif ( 'done' === $a['status'] ) {
				$out['past'][] = $row;
			}
		}
		$out['past'] = array_slice( array_reverse( $out['past'] ), 0, 5 );
		foreach ( (array) Series::for_contact( (int) $d['contact_id'] ) as $s ) {
			if ( 'active' !== $s['status'] || ( $d['address_id'] && $s['address_id'] && (int) $s['address_id'] !== (int) $d['address_id'] ) ) {
				continue;
			}
			$booked = Series::booked( $s );
			$out['maintenance'][] = array(
				'id'     => (int) $s['id'],
				'item'   => (string) $s['item_name'],
				'next'   => (string) $s['next_due'],
				'last'   => (string) $s['last_done'],
				'booked' => (bool) $booked,
				'url'    => $booked ? '' : Series::plan_url( $s ),
			);
		}
		return $out;
	}

	/**
	 * Pdf voor de klant via de klantomgeving: alleen documenten van dit dossier.
	 *
	 * @param string $token Klantlink.
	 * @param string $type  quote|workorder.
	 * @param int    $id    Offerte of werkbon.
	 * @param int    $ver   Versie.
	 * @return array|\WP_Error [ bytes, filename ]
	 */
	public static function document( $token, $type, $id, $ver ) {
		$d    = self::by_token( $token );
		$none = new \WP_Error( 'gone', __( 'This document cannot be shown. Please contact us.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		if ( ! $d || (int) $ver < 1 ) {
			return $none;
		}
		if ( 'quote' === $type ) {
			$q = Quotes::get( (int) $id );
			if ( ! $q || (int) $q['dossier_id'] !== (int) $d['id'] || 'draft' === $q['status'] || (int) $ver > (int) $q['current_version'] ) {
				return $none;
			}
			$bytes = Quotes::document_bytes( (int) $q['id'], (int) $ver );
			return is_wp_error( $bytes ) ? $none : array( $bytes, $q['number'] . '-v' . (int) $ver . '.pdf' );
		}
		if ( 'workorder' === $type ) {
			$w = Workorders::get( (int) $id );
			if ( ! $w || (int) $w['dossier_id'] !== (int) $d['id'] || 'cancelled' === $w['status'] || (int) $ver > (int) $w['version'] ) {
				return $none;
			}
			$bytes = Workorders::document_bytes( (int) $w['id'], (int) $ver );
			return is_wp_error( $bytes ) ? $none : array( $bytes, $w['number'] . '-v' . (int) $ver . '.pdf' );
		}
		return $none;
	}

	/** Url van een document in de klantomgeving. */
	public static function document_url( $token, $type, $id, $ver ) {
		return \Zeplanix\Flow\Front\Router::url(
			'client-pdf',
			$token,
			array(
				\Zeplanix\Flow\Front\Router::DOC => (string) $type,
				\Zeplanix\Flow\Front\Router::ID  => (int) $id,
				\Zeplanix\Flow\Front\Router::VER => (int) $ver,
			)
		);
	}

	/* ===================================================================== klantapp light (0.15.0) */

	/** Manifest van de klantapp (installeren op het beginscherm; de token zit in de start-url, net als in de link). */
	public static function manifest_url( $token ) {
		return \Zeplanix\Flow\Front\Router::url( 'client-app', $token );
	}

	/**
	 * "Wat staat er open": wat de klant nu zelf moet doen, het dringendste eerst. Alleen uit content(), dus alleen wat de
	 * klant al mag zien. Betaald, aanvaard of geboekt telt niet.
	 *
	 * @param array $c Uitkomst van content().
	 * @return array<int,array{kind:string,title:string,meta:string,url:string,label:string}>
	 */
	public static function open_items( array $c ) {
		$out = array();
		foreach ( $c['requests'] as $r ) {
			if ( 'open' === $r['status'] && (int) $r['left'] > 0 ) {
				$out[] = array(
					'kind'  => 'pay',
					/* translators: %s: amount */
					'title' => sprintf( __( 'Pay %s', 'zeplanix-flow' ), Quotes::money( (int) $r['left'] ) ),
					/* translators: 1: payment request number, 2: date */
					'meta'  => sprintf( __( '%1$s · by %2$s', 'zeplanix-flow' ), $r['number'], Quotes::date( $r['due'] ) ),
					'url'   => (string) $r['url'],
					'label' => __( 'Pay', 'zeplanix-flow' ),
				);
			}
		}
		foreach ( $c['upcoming'] as $a ) {
			if ( in_array( $a['status'], array( 'needs_reschedule', 'pending_payment' ), true ) ) {
				$out[] = array(
					'kind'  => 'needs_reschedule' === $a['status'] ? 'reschedule' : 'booking_pay',
					'title' => 'needs_reschedule' === $a['status'] ? __( 'Choose a new time', 'zeplanix-flow' ) : __( 'Complete the payment for your appointment', 'zeplanix-flow' ),
					'meta'  => $a['when'] . ' · ' . $a['item'],
					'url'   => (string) $a['url'],
					'label' => __( 'Open', 'zeplanix-flow' ),
				);
			}
		}
		foreach ( $c['quotes'] as $q ) {
			if ( 'sent' === $q['status'] && '' !== $q['url'] ) {
				$out[] = array(
					'kind'  => 'quote',
					'title' => __( 'A quote is waiting for your approval', 'zeplanix-flow' ),
					'meta'  => $q['number'] . ( '' !== $q['title'] ? ' · ' . $q['title'] : '' ),
					'url'   => (string) $q['url'],
					'label' => __( 'View', 'zeplanix-flow' ),
				);
			}
		}
		foreach ( $c['workorders'] as $w ) {
			if ( '' !== $w['extras'] ) {
				$out[] = array(
					'kind'  => 'extras',
					'title' => __( 'Extra work is waiting for your approval.', 'zeplanix-flow' ),
					'meta'  => $w['number'] . ( '' !== $w['title'] ? ' · ' . $w['title'] : '' ),
					'url'   => (string) $w['extras'],
					'label' => __( 'Decide', 'zeplanix-flow' ),
				);
			}
		}
		$limit = wp_date( 'Y-m-d', time() + max( 0, min( 365, (int) Util::setting( 'task_maint_days' ) ) ) * DAY_IN_SECONDS );
		foreach ( $c['maintenance'] as $m ) {
			if ( ! $m['booked'] && '' !== $m['url'] && '' !== (string) $m['next'] && (string) $m['next'] <= $limit ) {
				$out[] = array(
					'kind'  => 'maintenance',
					/* translators: %s: service name */
					'title' => sprintf( __( 'Time for maintenance: %s', 'zeplanix-flow' ), $m['item'] ),
					/* translators: %s: month and year */
					'meta'  => sprintf( __( 'Next maintenance around %s', 'zeplanix-flow' ), Series::month( $m['next'] ) ),
					'url'   => (string) $m['url'],
					'label' => __( 'Choose a time', 'zeplanix-flow' ),
				);
			}
		}
		return $out;
	}

	/**
	 * Contact met één tik: telefoon en e-mail van het bedrijf (Instellingen › Klantpagina). Leeg = geen knop.
	 *
	 * @return array{phone:string,tel:string,email:string}
	 */
	public static function contact() {
		$phone = trim( (string) Util::setting( 'client_phone' ) );
		// "+32 (0)14 …": de (0) valt weg bij internationaal bellen.
		$tel   = preg_replace( '/[^0-9+]/', '', 0 === strpos( $phone, '+' ) ? str_replace( array( '(0)', '( 0 )' ), '', $phone ) : $phone );
		$tel   = '' !== $tel ? ( '+' === $tel[0] ? '+' : '' ) . str_replace( '+', '', $tel ) : '';
		$email = sanitize_email( (string) Util::setting( 'client_email' ) );
		return array(
			'phone' => strlen( preg_replace( '/[^0-9]/', '', $tel ) ) >= 6 ? $phone : '',
			'tel'   => strlen( preg_replace( '/[^0-9]/', '', $tel ) ) >= 6 ? $tel : '',
			'email' => is_email( $email ) ? $email : '',
		);
	}

	/**
	 * Veelgestelde vragen uit de instellingen: vraag op de eerste regel, antwoord eronder, een lege regel tussen twee
	 * vragen. Hoogstens 20; tekst, geen html.
	 *
	 * @param string|null $raw Tekst (standaard de instelling).
	 * @return array<int,array{q:string,a:string}>
	 */
	public static function faq( $raw = null ) {
		$raw = str_replace( array( "\r\n", "\r" ), "\n", (string) ( null === $raw ? Util::setting( 'client_faq' ) : $raw ) );
		$out = array();
		foreach ( preg_split( '/\n[ \t]*\n+/', trim( $raw ) ) as $block ) {
			$lines = array_values( array_filter( array_map( 'trim', explode( "\n", $block ) ), 'strlen' ) );
			if ( count( $lines ) < 2 ) {
				continue; // Een vraag zonder antwoord helpt niemand.
			}
			$out[] = array(
				'q' => wp_strip_all_tags( array_shift( $lines ) ),
				'a' => wp_strip_all_tags( implode( "\n", $lines ) ),
			);
			if ( 20 === count( $out ) ) {
				break;
			}
		}
		return $out;
	}

	/** Privacy: link weg (hash NULL: de kolom is NULL-baar en de unieke sleutel staat meerdere NULL's toe). */
	public static function erase( $dossier_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'dossiers' ) . " SET client_token_hash = NULL, client_token_enc = '', client_token_gmt = NULL WHERE id = %d", (int) $dossier_id ) );
	}
}
