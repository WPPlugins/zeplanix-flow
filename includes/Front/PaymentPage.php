<?php
/**
 * Klantpagina van een betaalverzoek via een geheime link (/?zflow=pay&zflow_k=<token>, Front\Router; 0.15.1):
 * bedrag, vervaldag, overschrijving met gestructureerde mededeling en online betalen via Mollie.
 * Eigen eenvoudige pagina zonder thema. Geen naam of adres van de klant (de link kan doorgestuurd worden).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Front;

use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Domain\Dossiers;
use Zeplanix\Flow\Domain\PaymentRequests as P;
use Zeplanix\Flow\Domain\Quotes;
use Zeplanix\Flow\Domain\Requests;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Betaalverzoek bij de klant.
 */
final class PaymentPage {

	const NONCE = 'zeplanix_flow_pay';

	/** Haken: de pagina loopt via Front\Router; "online betalen" post naar admin-post.php (nonce eerst). */
	public static function init() {
		add_action( 'admin_post_zeplanix_flow_payment_pay', array( __CLASS__, 'pay' ) );
		add_action( 'admin_post_nopriv_zeplanix_flow_payment_pay', array( __CLASS__, 'pay' ) );
	}

	/** Token uit het adres (query-var via de router; het token is het bewijs). */
	private static function token() {
		return Router::get( Router::KEY );
	}

	/** Pagina tonen; na terugkeer van Mollie eerst de status ophalen. */
	public static function view() {
		$token = self::token();
		$r     = P::by_token( $token );
		$back  = Router::get( Router::BACK ) === '1'; // Terug van Mollie: status zelf ophalen.
		if ( $r && $back ) {
			P::sync( (int) $r['id'] );
		}
		$err = Router::get( Router::ERR );
		if ( ! $r ) {
			status_header( 404 );
		}
		self::page( self::html( $token, $back, $err ) );
	}

	/**
	 * Inhoud van de pagina.
	 *
	 * @param string $token    Klantlink.
	 * @param bool   $returned Net terug van de betaalpagina.
	 * @param string $err      Foutmelding (tekst).
	 * @return string
	 */
	public static function html( $token, $returned = false, $err = '' ) {
		global $wpdb;
		$r = P::by_token( $token );
		if ( ! $r ) {
			return '<div class="zf zfq"><p class="zf-alert">' . esc_html__( 'This link is no longer valid. Please contact us.', 'zeplanix-flow' ) . '</p></div>';
		}
		$d    = Dossiers::get( (int) $r['dossier_id'] );
		$left = P::remaining( $r );
		$got  = P::received( (int) $r['id'] );
		$h    = '<div class="zf zfq zfp-client" data-zf-request="' . esc_attr( $r['status'] ) . '">';
		$h   .= '<header class="zfq-head"><p class="zfq-eyebrow">' . esc_html( (string) Util::setting( 'company' ) . ' · ' . $r['number'] ) . '</p>';
		$h   .= '<h2 class="zf-title">' . esc_html( P::purposes()[ $r['purpose'] ] ?? '' ) . '</h2>';
		$h   .= '<p class="zfq-big" data-zf-amount="' . (int) $r['amount_cents'] . '">' . esc_html( Quotes::money( (int) $r['amount_cents'] ) ) . '</p>';
		if ( $d ) {
			$h .= '<p class="zfq-meta">' . esc_html( sprintf( /* translators: %s: file number */ __( 'File %s', 'zeplanix-flow' ), $d['number'] ) ) . '</p>';
		}
		$h .= '</header>';
		if ( '' !== $err ) {
			$h .= '<p class="zf-alert" role="alert">' . esc_html( $err ) . '</p>';
		}
		if ( 'paid' === $r['status'] ) {
			return $h . '<p class="zf-alert zf-ok" role="status">' . esc_html__( 'This payment request has been paid. Thank you.', 'zeplanix-flow' ) . '</p>' . self::footer() . '</div>';
		}
		if ( 'cancelled' === $r['status'] ) {
			return $h . '<p class="zf-alert" role="status">' . esc_html__( 'This payment request has been cancelled. Do not pay it. If you already paid, please contact us.', 'zeplanix-flow' ) . '</p>' . self::footer() . '</div>';
		}
		$pending = '';
		if ( 'ready' === $r['checkout_state'] && '' !== (string) $r['checkout_ref'] ) {
			$pending = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . Db::t( 'payments' ) . " WHERE provider = 'mollie' AND provider_ref = %s", (string) $r['checkout_ref'] ) );
		}
		if ( $returned && in_array( $pending, array( 'open', 'pending', 'authorized', 'paid' ), true ) ) {
			$h .= '<p class="zf-alert zf-ok" role="status">' . esc_html__( 'Thank you. Your payment is being processed. You will receive a confirmation by email.', 'zeplanix-flow' ) . '</p>';
		} elseif ( $returned ) {
			$h .= '<p class="zf-alert" role="status">' . esc_html__( 'The online payment was not completed. You can try again or pay by bank transfer.', 'zeplanix-flow' ) . '</p>';
		}
		$h .= '<section class="zfq-block"><ul class="zfq-lines">';
		$h .= '<li><span>' . esc_html__( 'Still to pay', 'zeplanix-flow' ) . '</span><span class="zfq-a" data-zf-left="' . (int) $left . '"><strong>' . esc_html( Quotes::money( $left ) ) . '</strong></span></li>';
		if ( $got ) {
			$h .= '<li><span>' . esc_html__( 'Already received', 'zeplanix-flow' ) . '</span><span class="zfq-a">' . esc_html( Quotes::money( (int) $got ) ) . '</span></li>';
		}
		$h .= '<li><span>' . esc_html__( 'Due date', 'zeplanix-flow' ) . '</span><span class="zfq-a">' . esc_html( Quotes::date( $r['due_day'] ) ) . '</span></li>';
		$h .= '</ul>';
		if ( '' !== (string) $r['note'] ) {
			$h .= '<p class="zfq-note">' . esc_html( (string) $r['note'] ) . '</p>';
		}
		$h .= '</section>';
		$check = in_array( $r['checkout_state'], array( 'unknown', 'creating' ), true ) && ( ! $r['checkout_gmt'] || strtotime( $r['checkout_gmt'] . ' UTC' ) < time() - P::RETRY_WINDOW );
		if ( P::online_ready() && $left > 0 && ! $check ) {
			$h .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="zfp-online"><input type="hidden" name="action" value="zeplanix_flow_payment_pay"><input type="hidden" name="key" value="' . esc_attr( $token ) . '">' . wp_nonce_field( self::NONCE, '_zfnonce', false, false );
			$h .= '<button class="zf-btn" data-zf-pay>' . esc_html( sprintf( /* translators: %s: amount */ __( 'Pay %s online', 'zeplanix-flow' ), Quotes::money( $left ) ) ) . '</button>';
			$h .= '<p class="zfq-note">' . esc_html__( 'Bancontact, payment app or card, via Mollie.', 'zeplanix-flow' ) . '</p></form>';
		} elseif ( $check ) {
			$h .= '<p class="zf-alert" role="status">' . esc_html__( 'The online payment needs a check by the business. Please contact them before paying again.', 'zeplanix-flow' ) . '</p>';
		}
		if ( P::bank_ready() && $left > 0 ) {
			$holder = (string) Util::setting( 'bank_holder' );
			$h     .= '<section class="zfq-block zfp-bank"><h3>' . esc_html__( 'Pay by bank transfer', 'zeplanix-flow' ) . '</h3><ul class="zfq-lines">';
			$h     .= '<li><span>' . esc_html__( 'Account (IBAN)', 'zeplanix-flow' ) . '</span><span class="zfq-a" data-zf-iban>' . esc_html( P::iban_display( (string) Util::setting( 'bank_iban' ) ) ) . '</span></li>';
			if ( '' !== $holder ) {
				$h .= '<li><span>' . esc_html__( 'In the name of', 'zeplanix-flow' ) . '</span><span class="zfq-a">' . esc_html( $holder ) . '</span></li>';
			}
			$h .= '<li><span>' . esc_html__( 'Amount', 'zeplanix-flow' ) . '</span><span class="zfq-a">' . esc_html( Quotes::money( $left ) ) . '</span></li>';
			$h .= '<li><span>' . esc_html__( 'Structured reference', 'zeplanix-flow' ) . '</span><span class="zfq-a" data-zf-ogm><strong>' . esc_html( P::ogm( (int) $r['id'] ) ) . '</strong></span></li>';
			$h .= '</ul>';
			// E14: EPC-QR. De bankapp vult rekening, naam, bedrag en gestructureerde mededeling zelf in (geen tikfouten).
			$qr = \Zeplanix\Flow\Core\Qr::svg( P::epc( $r, $left ), 176 );
			if ( '' !== $qr ) {
				$h .= '<figure class="zfp-qr" data-zf-epc><div class="zfp-qr-code" aria-hidden="true">' . $qr . '</div><figcaption><strong>' . esc_html__( 'Scan with your banking app', 'zeplanix-flow' ) . '</strong><span>' . esc_html__( 'Account, amount and structured reference are filled in for you. Check them before you confirm.', 'zeplanix-flow' ) . '</span></figcaption></figure>';
			}
			$h .= '<p class="zfq-note">' . esc_html__( 'Use exactly this structured reference, so we can link your payment. A bank transfer can take one or two working days to arrive.', 'zeplanix-flow' ) . '</p></section>';
		}
		return $h . self::footer() . '</div>';
	}

	/** Vaste voetregel. */
	private static function footer() {
		return '<p class="zfq-note">' . esc_html__( 'This is a payment request, not an invoice.', 'zeplanix-flow' ) . '</p>';
	}

	/** Html-document zonder thema. */
	private static function page( $body ) {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html ' . get_language_attributes() . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress-functie.
		echo '<title>' . esc_html( (string) Util::setting( 'company' ) ) . '</title>';
		Standalone::styles( array( 'front', 'quote' ) );
		// Eén klik: de betaalknop wordt na het versturen gemarkeerd (assets/standalone.js; de server beschermt zich daarnaast zelf).
		echo '</head><body class="zfq-standalone" data-zf-busy="[data-zf-pay]"><main>' . $body . '</main>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- in html() ontsnapt.
		Standalone::scripts( array( 'standalone' ) );
		echo '</body></html>';
		exit;
	}

	/** Online betalen (token + nonce + snelheidsgrens), daarna naar Mollie of terug met een melding. */
	public static function pay() {
		if ( ! isset( $_POST['_zfnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_zfnonce'] ) ), self::NONCE ) ) {
			Router::expired();
		}
		$token = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) ); // Na de nonce.
		$back  = static function ( $err ) use ( $token ) {
			wp_safe_redirect( Router::url( 'pay', $token, array( Router::ERR => $err ) ) );
			exit;
		};
		if ( ! Requests::rate_ok( 'pay_client', 20 ) ) {
			$back( __( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) );
		}
		$url = P::checkout( $token );
		if ( is_wp_error( $url ) ) {
			$back( $url->get_error_message() );
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Mollie (https, *.mollie.com gecontroleerd).
		exit;
	}
}
