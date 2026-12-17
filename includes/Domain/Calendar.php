<?php
/**
 * Agenda-koppeling (M3c) zonder app-registratie of OAuth.
 *
 * Export: elke medewerker heeft een geheime ICS-link die Google, Outlook of Apple abonneren (afspraken uit Flow
 * verschijnen daar). Import: de medewerker plakt het geheime iCal-adres van zijn eigen agenda; Flow haalt het elke
 * 15 minuten op en bewaart alleen bezette tijden (geen titels of namen). Mislukt het ophalen, dan blijft de laatste
 * goede kopie gelden en verschijnt een melding: een fout maakt nooit tijd vrij.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Crypto;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Engine\Ical;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Agenda-koppeling.
 */
final class Calendar {

	/** Om de hoeveel minuten importeren. */
	const SYNC_MINUTES = 15;

	/** Maximale grootte van een agenda (bytes). */
	const MAX_BYTES = 4194304;

	/* ------------------------------------------------------------ export */

	/**
	 * Geheime feedlink van een medewerker (wordt aangemaakt als ze nog niet bestaat).
	 *
	 * @param int  $staff_id Medewerker.
	 * @param bool $rotate   Nieuwe link (de oude werkt niet meer).
	 * @return string URL of lege tekst.
	 */
	public static function feed_url( $staff_id, $rotate = false ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, feed_enc FROM ' . Db::t( 'staff' ) . ' WHERE id = %d', (int) $staff_id ), ARRAY_A );
		if ( ! $row ) {
			return '';
		}
		$token = $rotate ? '' : Crypto::open( (string) $row['feed_enc'] );
		if ( ! $token ) {
			$token = Util::token();
			$wpdb->update( Db::t( 'staff' ), array( 'feed_hash' => hash( 'sha256', $token ), 'feed_enc' => Crypto::seal( $token ) ), array( 'id' => (int) $staff_id ) );
			if ( $rotate ) {
				Util::audit( null, 'calendar.feed_rotated', array( 'staff' => (int) $staff_id ) );
			}
		}
		return \Zeplanix\Flow\Front\Router::url( 'calendar', $token );
	}

	/** Feed uitleveren (voorkantadres via Front\Router, zonder login; het token is het bewijs). */
	public static function serve_feed() {
		global $wpdb;
		$k = \Zeplanix\Flow\Core\Qv::get( \Zeplanix\Flow\Front\Router::KEY ); // Via de router (query-var); het token is het bewijs.
		$s = preg_match( '/^[A-Za-z0-9_-]{20,80}$/', $k ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT id, name FROM ' . Db::t( 'staff' ) . " WHERE feed_hash = %s AND feed_hash <> '' AND status = 'active'", hash( 'sha256', $k ) ), ARRAY_A ) : null;
		if ( ! $s ) {
			status_header( 404 );
			nocache_headers();
			exit;
		}
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="flow-' . sanitize_file_name( $s['name'] ) . '.ics"' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		echo self::feed( (int) $s['id'], $s['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- iCalendar, eigen escaping.
		exit;
	}

	/**
	 * ICS met de afspraken van een medewerker (30 dagen terug tot de boekingshorizon).
	 *
	 * @param int    $staff_id Medewerker.
	 * @param string $name     Naam (voor de agendanaam).
	 * @return string
	 */
	public static function feed( $staff_id, $name ) {
		global $wpdb;
		$esc  = static function ( $s ) {
			return str_replace( array( '\\', ';', ',', "\r\n", "\n" ), array( '\\\\', '\\;', '\\,', '\\n', '\\n' ), (string) $s );
		};
		$fmt  = static function ( $gmt ) {
			return gmdate( 'Ymd\THis\Z', strtotime( $gmt . ' UTC' ) );
		};
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$ids  = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM ' . Db::t( 'appointments' ) . " WHERE staff_id = %d AND start_gmt BETWEEN %s AND %s
				AND ( status IN ('confirmed','needs_reschedule','done') OR ( status IN ('pending_payment','held') AND hold_until_gmt > %s ) ) ORDER BY start_gmt LIMIT 2000",
				(int) $staff_id,
				gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ),
				gmdate( 'Y-m-d H:i:s', time() + ( (int) Util::setting( 'horizon_days' ) + 1 ) * DAY_IN_SECONDS ),
				Db::now()
			)
		);
		$out = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Zeplanix//Flow//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'X-WR-CALNAME:' . $esc( 'Flow · ' . $name ),
			'REFRESH-INTERVAL;VALUE=DURATION:PT15M',
			'X-PUBLISHED-TTL:PT15M',
		);
		foreach ( $ids as $id ) {
			$a = Booking::get( (int) $id );
			if ( ! $a ) {
				continue;
			}
			$who   = trim( $a['first_name'] . ' ' . \Zeplanix\Flow\Core\Str::sub( (string) $a['last_name'], 0, 1 ) . ( $a['last_name'] ? '.' : '' ) );
			$party = (int) ( $a['party_size'] ?? 1 ) > 1 ? ' (' . (int) $a['party_size'] . ')' : '';
			$out[] = 'BEGIN:VEVENT';
			$out[] = 'UID:zeplanix-flow-' . (int) $a['id'] . '@' . $host;
			$out[] = 'DTSTAMP:' . $fmt( $a['updated_gmt'] );
			$out[] = 'DTSTART:' . $fmt( $a['start_gmt'] );
			$out[] = 'DTEND:' . $fmt( $a['end_gmt'] );
			$out[] = 'SUMMARY:' . $esc( $a['item_name'] . ' · ' . $who . $party );
			$out[] = 'LOCATION:' . $esc( Notify::place( $a ) );
			$out[] = 'DESCRIPTION:' . $esc( $a['number'] . ( $a['phone'] ? ' · ' . $a['phone'] : '' ) . ( $a['customer_note'] ? "\n" . $a['customer_note'] : '' ) );
			$out[] = 'STATUS:' . ( in_array( $a['status'], array( 'pending_payment', 'held' ), true ) ? 'TENTATIVE' : 'CONFIRMED' );
			$out[] = 'END:VEVENT';
		}
		$out[] = 'END:VCALENDAR';
		return implode( "\r\n", array_map( array( __CLASS__, 'fold' ), $out ) ) . "\r\n";
	}

	/** Regels langer dan 75 bytes vouwen (RFC 5545), zonder UTF-8-tekens te breken. */
	public static function fold( $line ) {
		if ( strlen( $line ) <= 75 ) {
			return $line;
		}
		$out = '';
		$cur = '';
		foreach ( preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
			if ( strlen( $cur . $ch ) > ( '' === $out ? 75 : 74 ) ) {
				$out .= ( '' === $out ? '' : "\r\n " ) . $cur;
				$cur  = '';
			}
			$cur .= $ch;
		}
		return $out . "\r\n " . $cur;
	}

	/* ------------------------------------------------------------ import */

	/**
	 * Iemands externe agenda instellen (of wissen met lege tekst). Haalt meteen op.
	 *
	 * @param int    $staff_id Medewerker.
	 * @param string $url      Geheim iCal-adres (https of webcal).
	 * @return true|\WP_Error
	 */
	public static function set_import( $staff_id, $url ) {
		global $wpdb;
		$url = trim( (string) $url );
		if ( '' === $url ) {
			$wpdb->update( Db::t( 'staff' ), array( 'ical_enc' => null, 'ical_synced_gmt' => null, 'ical_error' => '' ), array( 'id' => (int) $staff_id ) );
			$wpdb->delete( Db::t( 'external_busy' ), array( 'staff_id' => (int) $staff_id ) );
			return true;
		}
		$url = preg_replace( '#^webcals?://#i', 'https://', $url );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$ip   = filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP );
		// Structureel controleren; wp_safe_remote_get weigert bij het ophalen ook namen die naar interne adressen wijzen.
		if ( 0 !== stripos( $url, 'https://' ) || '' === $host || 'localhost' === $host || ( $ip && ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) ) {
			return new \WP_Error( 'url', __( 'Paste the secret address in iCal format (starts with https:// or webcal://).', 'zeplanix-flow' ) );
		}
		$wpdb->update( Db::t( 'staff' ), array( 'ical_enc' => Crypto::seal( esc_url_raw( $url ) ), 'ical_synced_gmt' => null, 'ical_error' => '' ), array( 'id' => (int) $staff_id ) );
		$r = self::sync( (int) $staff_id );
		return is_wp_error( $r ) ? $r : true;
	}

	/**
	 * Eén medewerker ophalen. Fout = laatste goede kopie houden + melding.
	 *
	 * @param int $staff_id Medewerker.
	 * @return int|\WP_Error Aantal bezette blokken.
	 */
	public static function sync( $staff_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, ical_enc FROM ' . Db::t( 'staff' ) . ' WHERE id = %d', (int) $staff_id ), ARRAY_A );
		$url = $row ? Crypto::open( (string) $row['ical_enc'] ) : '';
		if ( ! $url ) {
			return 0;
		}
		$res = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 3,
				'limit_response_size' => self::MAX_BYTES,
				'headers'             => array( 'Accept' => 'text/calendar' ),
			)
		);
		$err = '';
		$raw = '';
		if ( is_wp_error( $res ) ) {
			$raw = $res->get_error_message(); // Technisch detail alleen in de geschiedenis.
			$err = __( 'The calendar could not be reached. Check the address or try again later.', 'zeplanix-flow' );
		} elseif ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			/* translators: %d: HTTP status */
			$err = sprintf( __( 'The calendar answered with code %d. Check the address.', 'zeplanix-flow' ), (int) wp_remote_retrieve_response_code( $res ) );
		}
		$blocks = array();
		if ( ! $err ) {
			try {
				$from   = time() - DAY_IN_SECONDS;
				$to     = time() + ( (int) Util::setting( 'horizon_days' ) + 2 ) * DAY_IN_SECONDS;
				$blocks = ( new Ical( wp_timezone() ) )->busy( (string) wp_remote_retrieve_body( $res ), $from, $to );
			} catch ( \Exception $e ) {
				$err = __( 'This address does not return a calendar. Use the secret address in iCal format.', 'zeplanix-flow' );
			}
		}
		if ( $err ) {
			$wpdb->update( Db::t( 'staff' ), array( 'ical_error' => \Zeplanix\Flow\Core\Str::sub( $err, 0, 250 ), 'ical_synced_gmt' => Db::now() ), array( 'id' => (int) $staff_id ) );
			Util::audit( null, 'calendar.sync_failed', array( 'staff' => (int) $staff_id, 'error' => \Zeplanix\Flow\Core\Str::sub( $raw ? $raw : $err, 0, 160 ) ) );
			return new \WP_Error( 'sync', $err );
		}
		$t  = Db::t( 'external_busy' );
		$ok = Db::tx(
			function () use ( $wpdb, $t, $staff_id, $blocks ) {
				$wpdb->delete( $t, array( 'staff_id' => (int) $staff_id ) );
				foreach ( $blocks as $b ) {
					if ( ! $wpdb->insert( $t, array( 'staff_id' => (int) $staff_id, 'start_gmt' => gmdate( 'Y-m-d H:i:s', $b[0] ), 'end_gmt' => gmdate( 'Y-m-d H:i:s', $b[1] ) ) ) ) {
						throw new \RuntimeException( 'insert' );
					}
				}
				return true;
			}
		);
		if ( true !== $ok ) {
			$wpdb->update( Db::t( 'staff' ), array( 'ical_error' => __( 'The calendar could not be saved. The previous copy is still used.', 'zeplanix-flow' ) ), array( 'id' => (int) $staff_id ) );
			return new \WP_Error( 'db', 'db' );
		}
		$wpdb->update( Db::t( 'staff' ), array( 'ical_error' => '', 'ical_synced_gmt' => Db::now() ), array( 'id' => (int) $staff_id ) );
		return count( $blocks );
	}

	/**
	 * Cron: medewerkers waarvan de agenda aan de beurt is (max. 5 per tick).
	 *
	 * @return int Aantal opgehaald.
	 */
	public static function sync_due() {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM ' . Db::t( 'staff' ) . " WHERE status = 'active' AND ical_enc IS NOT NULL AND ical_enc <> '' AND ( ical_synced_gmt IS NULL OR ical_synced_gmt < %s ) ORDER BY ical_synced_gmt LIMIT 5",
				gmdate( 'Y-m-d H:i:s', time() - self::SYNC_MINUTES * MINUTE_IN_SECONDS + 30 )
			)
		) ?: array();
		foreach ( $ids as $id ) {
			self::sync( (int) $id );
		}
		return count( $ids );
	}

	/**
	 * Bezette blokken uit de externe agenda (voor de beschikbaarheid).
	 *
	 * @param int    $staff_id Medewerker.
	 * @param string $from     UTC Y-m-d H:i:s.
	 * @param string $to       UTC Y-m-d H:i:s.
	 * @return array [ [ start, end ], … ] als DateTimeImmutable.
	 */
	public static function busy( $staff_id, $from, $to ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT start_gmt, end_gmt FROM ' . Db::t( 'external_busy' ) . ' WHERE staff_id = %d AND end_gmt > %s AND start_gmt < %s', (int) $staff_id, $from, $to ), ARRAY_A );
		$utc  = new \DateTimeZone( 'UTC' );
		if ( null === $rows || $wpdb->last_error ) {
			return array( array( new \DateTimeImmutable( $from, $utc ), new \DateTimeImmutable( $to, $utc ) ) ); // Dicht falen.
		}
		return array_map(
			static function ( $r ) use ( $utc ) {
				return array( new \DateTimeImmutable( $r['start_gmt'], $utc ), new \DateTimeImmutable( $r['end_gmt'], $utc ) );
			},
			$rows
		);
	}

	/**
	 * Status voor het beheer.
	 *
	 * @param int $staff_id Medewerker.
	 * @return array{set:bool,synced:?string,error:string}
	 */
	public static function status( $staff_id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT ical_enc, ical_synced_gmt, ical_error FROM ' . Db::t( 'staff' ) . ' WHERE id = %d', (int) $staff_id ), ARRAY_A );
		return array(
			'set'    => $r && ! empty( $r['ical_enc'] ),
			'synced' => $r ? $r['ical_synced_gmt'] : null,
			'error'  => $r ? (string) $r['ical_error'] : '',
		);
	}
}
