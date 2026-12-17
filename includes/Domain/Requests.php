<?php
/**
 * Klantaanvragen: formulier → klant herkend → dossier → bijlagen beschermd → ontvangstbevestiging (één keer).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Files;
use Zeplanix\Flow\Core\Mailer;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Aanvragen verwerken.
 */
final class Requests {

	const ACTION = 'zeplanix_flow_request';

	/** Minimale invultijd (seconden) tegen bots. */
	const MIN_SECONDS = 3;

	/** Ondertekende tijdstempel voor het formulier. */
	public static function time_token() {
		$t = time();
		return $t . '.' . substr( hash_hmac( 'sha256', (string) $t, wp_salt( 'nonce' ) ), 0, 16 );
	}

	/** Is de tijdstempel echt en oud genoeg? */
	public static function time_ok( $token ) {
		$parts = explode( '.', (string) $token );
		if ( 2 !== count( $parts ) || ! preg_match( '/^\d+$/D', $parts[0] ) ) {
			return false;
		}
		$sig = substr( hash_hmac( 'sha256', $parts[0], wp_salt( 'nonce' ) ), 0, 16 );
		$age = time() - (int) $parts[0];
		return hash_equals( $sig, $parts[1] ) && $age >= self::MIN_SECONDS && $age <= DAY_IN_SECONDS;
	}

	/** Maximaal 6 aanvragen per 10 minuten per bezoeker. */
	public static function rate_ok( $bucket = 'rl', $max = 6 ) {
		$key   = 'zeplanix_flow_' . sanitize_key( $bucket ) . '_' . substr( Util::ip_hash(), 0, 32 );
		$count = (int) get_transient( $key );
		if ( $count >= (int) $max ) {
			return false;
		}
		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Verwerkt een aanvraag.
	 *
	 * @param array $post     Velden (niet ge-unslashed).
	 * @param array $files    $_FILES['zf_files'] in de standaard multi-vorm, of [].
	 * @param bool  $uploaded true bij echte HTTP-uploads.
	 * @return array|\WP_Error [ dossier_id, number, duplicate, repeated ]
	 */
	public static function submit( array $post, array $files = array(), $uploaded = true ) {
		global $wpdb;
		$p = wp_unslash( $post );

		// Losse controles na elkaar (checklist #2): nonce, honingpot, tijdstempel; elk met hetzelfde neutrale antwoord.
		$spam = new \WP_Error( 'zeplanix_flow_spam', __( 'Your request could not be sent. Please try again.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		if ( ! wp_verify_nonce( sanitize_text_field( (string) ( $p['_zfnonce'] ?? '' ) ), self::ACTION ) ) {
			return $spam;
		}
		if ( ! empty( $p['zf_website'] ) ) {
			return $spam;
		}
		if ( ! self::time_ok( $p['zf_t'] ?? '' ) ) {
			return $spam;
		}
		$idem_raw = (string) ( $p['zf_idem'] ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9-]{16,64}$/', $idem_raw ) ) {
			return new \WP_Error( 'zeplanix_flow_idem', __( 'Your request could not be sent. Please try again.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$idem = hash_hmac( 'sha256', $idem_raw, wp_salt( 'nonce' ) );

		// Hetzelfde formulier opnieuw verstuurd (dubbelklik, terugknop, trage verbinding): zelfde antwoord, niets dubbel.
		$prev = self::by_idem( $idem );
		if ( $prev ) {
			return $prev + array( 'repeated' => true );
		}
		if ( ! self::rate_ok() ) {
			return new \WP_Error( 'zeplanix_flow_rate', __( 'Too many requests in a short time. Please wait a few minutes.', 'zeplanix-flow' ), array( 'status' => 429 ) );
		}

		$in = array(
			'first_name' => sanitize_text_field( $p['first_name'] ?? '' ),
			'last_name'  => sanitize_text_field( $p['last_name'] ?? '' ),
			'company'    => sanitize_text_field( $p['company'] ?? '' ),
			'email'      => sanitize_email( $p['email'] ?? '' ),
			'phone'      => sanitize_text_field( $p['phone'] ?? '' ),
			'street'     => sanitize_text_field( $p['street'] ?? '' ),
			'postcode'   => sanitize_text_field( $p['postcode'] ?? '' ),
			'city'       => sanitize_text_field( $p['city'] ?? '' ),
			'message'    => sanitize_textarea_field( $p['message'] ?? '' ),
			'locale'     => determine_locale(),
		);
		$errors = array();
		if ( '' === $in['first_name'] && '' === $in['last_name'] && '' === $in['company'] ) {
			$errors['first_name'] = __( 'Please enter your name.', 'zeplanix-flow' );
		}
		if ( ! is_email( $in['email'] ) ) {
			$errors['email'] = __( 'Please enter a valid email address.', 'zeplanix-flow' );
		}
		if ( \Zeplanix\Flow\Core\Str::len( trim( $in['message'] ) ) < 5 ) {
			$errors['message'] = __( 'Please tell us briefly what we can do for you.', 'zeplanix-flow' );
		}
		if ( empty( $p['consent'] ) ) {
			$errors['consent'] = __( 'Please agree that we use your details to handle your request.', 'zeplanix-flow' );
		}
		$list = self::normalize_files( $files );
		if ( count( $list ) > (int) Util::setting( 'max_files' ) ) {
			/* translators: %d: maximum number of files */
			$errors['files'] = sprintf( __( 'You can add at most %d files.', 'zeplanix-flow' ), (int) Util::setting( 'max_files' ) );
		}
		if ( $errors ) {
			return new \WP_Error( 'zeplanix_flow_invalid', __( 'Please check the highlighted fields.', 'zeplanix-flow' ), array( 'status' => 422, 'fields' => $errors ) );
		}

		// Bestanden eerst controleren en apart zetten: een fout bestand → niets aangemaakt.
		$stored = array();
		foreach ( $list as $file ) {
			$res = Files::store( $file, 0, $uploaded );
			if ( is_wp_error( $res ) ) {
				self::discard( $stored );
				return new \WP_Error( $res->get_error_code(), $res->get_error_message(), array( 'status' => 422, 'fields' => array( 'files' => $res->get_error_message() ) ) );
			}
			$stored[] = $res;
		}

		$title  = wp_trim_words( $in['message'], 8, '…' );
		$result = Db::tx(
			function () use ( $wpdb, $in, $p, $idem, $title ) {
				$contact = Dossiers::find_or_create_contact( $in );
				$address = Dossiers::address( $contact, $in );
				$dossier = Dossiers::create( $contact, $address, $title, 'client', sanitize_key( $p['sector'] ?? '' ) );
				if ( is_wp_error( $dossier ) ) {
					return $dossier;
				}
				$wpdb->insert(
					Db::t( 'requests' ),
					array(
						'dossier_id'  => $dossier['id'],
						'form'        => sanitize_key( $p['form'] ?? 'default' ),
						'answers'     => wp_json_encode( array_diff_key( $in, array_flip( array( 'message', 'locale' ) ) ) ),
						'message'     => $in['message'],
						'idem_key'    => $idem,
						'ip_hash'     => Util::ip_hash(),
						'locale'      => $in['locale'],
						'created_gmt' => Db::now(),
					)
				);
				$dossier['request_id'] = (int) $wpdb->insert_id;
				return $dossier;
			}
		);

		if ( is_wp_error( $result ) ) {
			self::discard( $stored );
			$prev = self::by_idem( $idem ); // Gelijktijdige dubbele verzending: de andere won.
			return $prev ? $prev + array( 'repeated' => true ) : $result;
		}

		self::attach( $result['id'], $result['request_id'], $stored );

		$name = $in['first_name'] ? $in['first_name'] : $in['company'];
		/* translators: %s: request number */
		$subject = sprintf( __( 'We received your request (%s)', 'zeplanix-flow' ), $result['number'] );
		$html    = '<p>' . esc_html( sprintf( /* translators: %s: first name */ __( 'Hello %s,', 'zeplanix-flow' ), $name ) ) . '</p>'
			. '<p>' . esc_html__( 'Thank you for your request. We will get back to you as soon as possible.', 'zeplanix-flow' ) . '</p>'
			/* translators: %s: request number */
			. '<p>' . esc_html( sprintf( __( 'Your reference: %s', 'zeplanix-flow' ), $result['number'] ) ) . '</p>'
			. '<blockquote style="margin:16px 0;padding:12px 16px;background:#f4f6f5;border-radius:10px">' . nl2br( esc_html( $in['message'] ) ) . '</blockquote>';
		Mailer::once( 'request_received:' . $result['id'], $result['id'], 'request_received', $in['email'], $subject, $html );

		$owner = (string) Util::setting( 'notify_email' );
		if ( is_email( $owner ) ) {
			/* translators: 1: request number, 2: customer name */
			$osubject = sprintf( __( 'New request %1$s from %2$s', 'zeplanix-flow' ), $result['number'], trim( $in['first_name'] . ' ' . $in['last_name'] ) );
			$ohtml    = '<p>' . nl2br( esc_html( $in['message'] ) ) . '</p><p><a href="' . esc_url( \Zeplanix\Flow\Core\Req::open_url( 'dossier', (int) $result['id'] ) ) . '">' . esc_html__( 'Open the file', 'zeplanix-flow' ) . '</a></p>';
			Mailer::once( 'request_new_owner:' . $result['id'], $result['id'], 'request_new_owner', $owner, $osubject, $ohtml );
		}

		do_action( 'zeplanix_flow/request_created', $result['id'], $result['request_id'] );

		return array(
			'dossier_id' => $result['id'],
			'number'     => $result['number'],
			'duplicate'  => (bool) $result['duplicate_of'],
			'repeated'   => false,
		);
	}

	/** Eerder verwerkte aanvraag met dezelfde sleutel. */
	private static function by_idem( $idem ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT d.id, d.number, d.duplicate_of FROM ' . Db::t( 'requests' ) . ' r JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = r.dossier_id WHERE r.idem_key = %s', $idem ),
			ARRAY_A
		);
		return $row ? array(
			'dossier_id' => (int) $row['id'],
			'number'     => $row['number'],
			'duplicate'  => (bool) $row['duplicate_of'],
		) : null;
	}

	/** $_FILES multi-vorm → lijst van losse bestanden (lege velden overgeslagen). */
	public static function normalize_files( array $f ) {
		// 0.15.5: lijst van losse bestanden (Core\Req::files()).
		if ( isset( $f[0] ) && is_array( $f[0] ) ) {
			return array_values(
				array_filter(
					$f,
					static function ( $x ) {
						return is_array( $x ) && isset( $x['name'] ) && UPLOAD_ERR_NO_FILE !== (int) ( $x['error'] ?? 0 );
					}
				)
			);
		}
		if ( empty( $f ) || ! isset( $f['name'] ) ) {
			return array();
		}
		if ( ! is_array( $f['name'] ) ) {
			return UPLOAD_ERR_NO_FILE === (int) $f['error'] ? array() : array( $f );
		}
		$out = array();
		foreach ( array_keys( $f['name'] ) as $i ) {
			if ( UPLOAD_ERR_NO_FILE === (int) $f['error'][ $i ] ) {
				continue;
			}
			$out[] = array(
				'name'     => $f['name'][ $i ],
				'type'     => $f['type'][ $i ],
				'tmp_name' => $f['tmp_name'][ $i ],
				'error'    => $f['error'][ $i ],
				'size'     => $f['size'][ $i ],
			);
		}
		return $out;
	}

	/** Verplaatst apart gezette bestanden naar het dossier en registreert ze. */
	private static function attach( $dossier_id, $request_id, array $stored ) {
		global $wpdb;
		$base = Files::base_dir();
		$dir  = $base . '/' . (int) $dossier_id;
		if ( $stored && ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			Files::protect( $dir );
		}
		foreach ( $stored as $s ) {
			$rel = (int) $dossier_id . '/' . basename( $s['file'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- eigen privémap in uploads; WP_Filesystem kan om FTP-gegevens vragen
			if ( ! rename( $base . '/' . $s['file'], $base . '/' . $rel ) ) {
				continue;
			}
			$wpdb->insert(
				Db::t( 'attachments' ),
				array(
					'dossier_id'  => (int) $dossier_id,
					'owner_type'  => 'request',
					'owner_id'    => (int) $request_id,
					'kind'        => $s['kind'],
					'file'        => $rel,
					'name'        => $s['name'],
					'mime'        => $s['mime'],
					'bytes'       => $s['bytes'],
					'sha256'      => $s['sha256'],
					'created_by'  => 'client',
					'created_gmt' => Db::now(),
				)
			);
		}
	}

	/** Verwijdert apart gezette bestanden na een fout. */
	private static function discard( array $stored ) {
		foreach ( $stored as $s ) {
			$path = Files::base_dir() . '/' . $s['file'];
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
	}

	/** Verse nonce + tijdstempel voor pagina's uit een cache (het formulier vraagt ze op bij het laden). */
	public static function token() {
		wp_send_json_success(
			array(
				'nonce' => wp_create_nonce( self::ACTION ),
				't'     => self::time_token(),
			)
		);
	}

	/** Handler voor admin-post.php (werkt met en zonder JavaScript). */
	public static function handle() {
		$json = wp_is_json_request(); // front.js vraagt JSON (Accept); zonder JavaScript een gewone doorverwijzing.
		if ( ! isset( $_POST['_zfnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_zfnonce'] ) ), self::ACTION ) ) {
			$res = new \WP_Error( 'zeplanix_flow_spam', __( 'Your request could not be sent. Please try again.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		} else {
			// Na de nonce: opgeschoonde velden en bestanden (Core\Req); submit() verwacht velden met slashes, zoals elk WordPress-formulier.
			$res = self::submit( wp_slash( \Zeplanix\Flow\Core\Req::post() ), \Zeplanix\Flow\Core\Req::files( 'zf_files' ) );
		}
		if ( $json ) {
			if ( is_wp_error( $res ) ) {
				$data = (array) $res->get_error_data();
				wp_send_json_error(
					array(
						'message' => $res->get_error_message(),
						'fields'  => $data['fields'] ?? array(),
					),
					(int) ( $data['status'] ?? 400 )
				);
			}
			wp_send_json_success( array( 'number' => $res['number'] ) );
		}
		$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		$back = remove_query_arg( array( \Zeplanix\Flow\Core\Qv::SENT, \Zeplanix\Flow\Core\Qv::NUMBER ), $back );
		if ( is_wp_error( $res ) ) {
			wp_safe_redirect( add_query_arg( \Zeplanix\Flow\Core\Qv::SENT, sanitize_key( $res->get_error_code() ), $back ) . '#zeplanix-flow-request' );
		} else {
			wp_safe_redirect( add_query_arg( array( \Zeplanix\Flow\Core\Qv::SENT => 'ok', \Zeplanix\Flow\Core\Qv::NUMBER => rawurlencode( $res['number'] ) ), $back ) . '#zeplanix-flow-request' );
		}
		exit;
	}
}
