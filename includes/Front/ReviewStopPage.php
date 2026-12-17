<?php
/**
 * Afmeldpagina voor reviewverzoeken (/?zflow=review-stop&zflow_k=<sleutel>, Front\Router; 0.15.4, F1).
 * De pagina verandert niets; pas de knop (POST naar admin-post.php, nonce eerst) meldt af. Geen persoonsgegevens op de pagina.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Front;

use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Domain\Requests;
use Zeplanix\Flow\Domain\ReviewOptout as R;

defined( 'ABSPATH' ) || exit;

/**
 * Afmelden voor reviewverzoeken.
 */
final class ReviewStopPage {

	const NONCE  = 'zeplanix_flow_review_stop';
	const ACTION = 'zeplanix_flow_review_stop';

	/** Haken: de pagina loopt via Front\Router; de knop post naar admin-post.php. */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'post' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'post' ) );
	}

	/** Pagina. */
	public static function view() {
		if ( ! Requests::rate_ok( 'review_stop', 30 ) ) {
			status_header( 429 );
			ClientPage::page( self::box( '<p class="zf-alert" role="alert">' . esc_html__( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) . '</p>' ) );
		}
		$token = Router::get( Router::KEY );
		$cid   = R::contact_for( $token );
		if ( ! $cid ) {
			status_header( 404 );
			ClientPage::page( self::box( '<p class="zf-alert" role="alert">' . esc_html__( 'This link is no longer valid.', 'zeplanix-flow' ) . '</p>' ) );
		}
		if ( '' !== R::since( $cid ) ) { // Ook na de knop (zflow_msg=stopped): alleen de echte stand telt.
			ClientPage::page( self::box( '<p class="zf-alert zf-ok" role="status">' . esc_html__( 'Done. We will not ask you for a review again.', 'zeplanix-flow' ) . '</p>' ) );
		}
		$h  = '<p>' . esc_html__( 'Do you no longer want to receive emails asking for a review?', 'zeplanix-flow' ) . '</p>';
		$h .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$h .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="c" value="' . esc_attr( $token ) . '">' . wp_nonce_field( self::NONCE, '_zfnonce', false, false );
		$h .= '<button class="zf-btn" type="submit">' . esc_html__( 'Stop review requests', 'zeplanix-flow' ) . '</button></form>';
		$h .= '<p class="zfq-note">' . esc_html__( 'Other emails about your appointments, quotes and work orders keep coming.', 'zeplanix-flow' ) . '</p>';
		ClientPage::page( self::box( $h ) );
	}

	/** Kader met de naam van de zaak. */
	private static function box( $inner ) {
		return '<div class="zf zfq"><header class="zfq-head"><p class="zfq-eyebrow">' . esc_html( (string) Util::setting( 'company' ) ) . '</p><h2 class="zf-title">' . esc_html__( 'Review requests', 'zeplanix-flow' ) . '</h2></header>' . $inner . '</div>';
	}

	/** Knop: afmelden (nonce eerst, dan snelheidsgrens, dan de sleutel). */
	public static function post() {
		if ( ! isset( $_POST['_zfnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_zfnonce'] ) ), self::NONCE ) ) {
			Router::expired();
		}
		$token = sanitize_text_field( wp_unslash( $_POST['c'] ?? '' ) );
		if ( ! Requests::rate_ok( 'review_stop_post', 10 ) ) {
			wp_die( esc_html__( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ), '', array( 'response' => 429, 'back_link' => true ) );
		}
		$r = R::stop( $token );
		if ( is_wp_error( $r ) ) {
			wp_die( esc_html( $r->get_error_message() ), '', array( 'response' => 404 ) );
		}
		wp_safe_redirect( Router::url( 'review-stop', $token, array( Router::MSG => 'stopped' ) ) );
		exit;
	}
}
