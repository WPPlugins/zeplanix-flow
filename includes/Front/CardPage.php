<?php
/**
 * Servicepagina van een QR-servicekaart (/?zflow=card&zflow_k=<token>, Front\Router; 0.15.1). Zie Domain\ServiceCards voor waarom
 * de QR-code niet rechtstreeks naar de klantomgeving wijst. Geen persoonsgegevens op de pagina.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Front;

use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Domain\Requests;
use Zeplanix\Flow\Domain\ServiceCards as K;

defined( 'ABSPATH' ) || exit;

/**
 * Servicekaart bij de klant.
 */
final class CardPage {

	const NONCE = 'zeplanix_flow_card';

	/** Haken: de pagina loopt via Front\Router; de twee formulieren posten naar admin-post.php (nonce eerst). */
	public static function init() {
		foreach ( array( 'card_request' => 'request', 'card_link' => 'link' ) as $a => $m ) {
			add_action( 'admin_post_zeplanix_flow_' . $a, array( __CLASS__, $m ) );
			add_action( 'admin_post_nopriv_zeplanix_flow_' . $a, array( __CLASS__, $m ) );
		}
	}

	/** Token uit het adres (query-var via de router; het token is het bewijs). */
	private static function token() {
		return Router::get( Router::KEY );
	}

	/** Token uit een formulier, alleen na een geldige nonce. */
	private static function posted_token() {
		return sanitize_text_field( wp_unslash( $_POST['c'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- alleen aangeroepen na wp_verify_nonce in request()/link().
	}

	/** Pagina. */
	public static function view() {
		if ( ! Requests::rate_ok( 'card_view', 60 ) ) {
			status_header( 429 );
			ClientPage::page( '<div class="zf zfq"><p class="zf-alert">' . esc_html__( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) . '</p></div>' );
		}
		$token = self::token();
		if ( ! K::by_token( $token ) ) {
			status_header( 404 );
		}
		ClientPage::page( self::html( $token, sanitize_key( Router::get( Router::MSG ) ), Router::get( Router::ERR ) ) );
	}

	/**
	 * Inhoud.
	 *
	 * @param string $token Kaartlink.
	 * @param string $msg   Melding (code).
	 * @param string $err   Foutmelding (tekst).
	 * @return string
	 */
	public static function html( $token, $msg = '', $err = '' ) {
		$k = K::by_token( $token );
		if ( ! $k ) {
			return '<div class="zf zfq"><p class="zf-alert">' . esc_html__( 'This service card is no longer valid. Please contact us.', 'zeplanix-flow' ) . '</p></div>';
		}
		$i    = K::info( $k );
		$post = esc_url( admin_url( 'admin-post.php' ) );
		$h    = '<div class="zf zfq zfk-card">';
		$h   .= '<header class="zfq-head"><p class="zfq-eyebrow">' . esc_html( (string) Util::setting( 'company' ) ) . '</p>';
		$h   .= '<h2 class="zf-title">' . esc_html( '' !== $i['label'] ? $i['label'] : __( 'Service card', 'zeplanix-flow' ) ) . '</h2>';
		if ( '' !== $i['city'] ) {
			$h .= '<p class="zfq-meta">' . esc_html( $i['city'] ) . '</p>';
		}
		$h .= '</header>';
		if ( 'request' === $msg ) {
			$h .= '<p class="zf-alert zf-ok" role="status">' . esc_html__( 'Thank you. We received your request and will contact you soon.', 'zeplanix-flow' ) . '</p>';
		} elseif ( 'link' === $msg ) {
			$h .= '<p class="zf-alert zf-ok" role="status">' . esc_html__( 'If this address is known to us, the customer will receive an email with the link to their customer page in a few minutes. It only goes to the email address in our file. Check the spam folder too.', 'zeplanix-flow' ) . '</p>';
		}
		if ( '' !== $err ) {
			$h .= '<p class="zf-alert" role="alert">' . esc_html( $err ) . '</p>';
		}
		if ( '' !== $i['last'] || '' !== $i['next'] ) {
			$h .= '<section class="zfq-block"><ul class="zfq-lines">';
			if ( '' !== $i['last'] ) {
				$h .= '<li><span>' . esc_html__( 'Last work', 'zeplanix-flow' ) . '</span><span class="zfq-a" data-zf-last>' . esc_html( $i['last'] ) . '</span></li>';
			}
			if ( '' !== $i['next'] ) {
				$h .= '<li><span>' . esc_html__( 'Next maintenance', 'zeplanix-flow' ) . ( '' !== $i['next_item'] ? '<small>' . esc_html( $i['next_item'] ) . '</small>' : '' ) . '</span><span class="zfq-a" data-zf-next>' . esc_html( $i['next'] ) . '</span></li>';
			}
			$h .= '</ul></section>';
		}
		// Aanvraag (zelfde controles als het gewone aanvraagformulier: nonce, tijdstempel, honingpot, toestemming).
		$h .= '<section class="zfq-block zfk-request" id="zf-card-request"><h3>' . esc_html__( 'Ask for maintenance or a repair', 'zeplanix-flow' ) . '</h3>';
		$h .= '<form method="post" action="' . $post . '" class="zfk-form">';
		$h .= '<input type="hidden" name="action" value="zeplanix_flow_card_request"><input type="hidden" name="c" value="' . esc_attr( $token ) . '">';
		$h .= '<input type="hidden" name="_zfnonce" value="' . esc_attr( wp_create_nonce( Requests::ACTION ) ) . '"><input type="hidden" name="zf_t" value="' . esc_attr( Requests::time_token() ) . '"><input type="hidden" name="zf_idem" value="' . esc_attr( wp_generate_uuid4() ) . '">';
		$h .= '<p class="zf-hp" aria-hidden="true"><label>Website <input type="text" name="zf_website" tabindex="-1" autocomplete="off"></label></p>';
		$h .= '<label class="zf-f"><span>' . esc_html__( 'Name', 'zeplanix-flow' ) . '</span><input type="text" name="first_name" autocomplete="name" required></label>';
		$h .= '<label class="zf-f"><span>' . esc_html__( 'Email', 'zeplanix-flow' ) . '</span><input type="email" name="email" autocomplete="email" required></label>';
		$h .= '<label class="zf-f"><span>' . esc_html__( 'Phone', 'zeplanix-flow' ) . '</span><input type="tel" name="phone" autocomplete="tel"></label>';
		$h .= '<label class="zf-f"><span>' . esc_html__( 'What can we do for you?', 'zeplanix-flow' ) . '</span><textarea name="message" rows="3" required minlength="5"></textarea></label>';
		$h .= '<p class="zfq-note">' . esc_html__( 'The address of this card is filled in for you.', 'zeplanix-flow' ) . '</p>';
		$h .= '<label class="zfk-check"><input type="checkbox" name="consent" value="1" required> <span>' . esc_html__( 'I agree that my details are used to handle my request.', 'zeplanix-flow' ) . '</span></label>';
		$h .= '<button class="zf-btn" type="submit">' . esc_html__( 'Send request', 'zeplanix-flow' ) . '</button></form></section>';
		// Klantomgeving per e-mail (nooit op het scherm).
		$h .= '<section class="zfq-block zfk-portal"><h3>' . esc_html__( 'Are you the customer?', 'zeplanix-flow' ) . '</h3>';
		$h .= '<p class="zfq-note">' . esc_html__( 'Your customer page shows your quotes, work orders, payment requests and appointments. We only email the link to the email address in our file.', 'zeplanix-flow' ) . '</p>';
		$h .= '<form method="post" action="' . $post . '"><input type="hidden" name="action" value="zeplanix_flow_card_link"><input type="hidden" name="c" value="' . esc_attr( $token ) . '">' . wp_nonce_field( self::NONCE, '_zfnonce', false, false );
		$h .= '<button class="zf-btn zf-ghost" type="submit">' . esc_html__( 'Email me my customer page', 'zeplanix-flow' ) . '</button></form></section>';
		return $h . '</div>';
	}

	/** Terug naar de kaart met een melding. */
	private static function back( $token, array $args, $hash = '' ) {
		$map = array( 'zfm' => Router::MSG, 'zfe' => Router::ERR );
		$out = array();
		foreach ( $args as $k => $v ) {
			$out[ $map[ $k ] ?? $k ] = $v;
		}
		wp_safe_redirect( Router::url( 'card', $token, $out ) . $hash );
		exit;
	}

	/** Aanvraag versturen (nonce eerst: dezelfde nonce als het aanvraagformulier, Requests::submit kijkt ze nog eens na). */
	public static function request() {
		if ( ! isset( $_POST['_zfnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_zfnonce'] ) ), Requests::ACTION ) ) {
			Router::expired();
		}
		$token = self::posted_token();
		$res   = K::request( $token, wp_slash( \Zeplanix\Flow\Core\Req::post() ) ); // Na de nonce: opgeschoonde velden; Requests::submit verwacht ze met slashes.
		if ( is_wp_error( $res ) ) {
			$data   = (array) $res->get_error_data();
			$fields = array_values( (array) ( $data['fields'] ?? array() ) );
			self::back( $token, array( 'zfe' => $fields ? (string) $fields[0] : $res->get_error_message() ), '#zf-card-request' );
		}
		self::back( $token, array( 'zfm' => 'request' ) );
	}

	/** "Stuur mij mijn klantomgeving" (nonce + snelheidsgrens; antwoord altijd hetzelfde). */
	public static function link() {
		if ( ! isset( $_POST['_zfnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_zfnonce'] ) ), self::NONCE ) ) {
			Router::expired();
		}
		$token = self::posted_token();
		if ( ! Requests::rate_ok( 'card_link', 5 ) ) {
			self::back( $token, array( 'zfe' => __( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) ) );
		}
		K::send_portal( $token );
		self::back( $token, array( 'zfm' => 'link' ) );
	}
}
