<?php
/**
 * Klantpagina van een werkbon via een geheime link (/?zflow=workorder&zflow_k=<token>, Front\Router):
 * meerwerk bekijken en goedkeuren (handtekening) of weigeren, en de afgeronde werkbon als pdf downloaden.
 * Eigen eenvoudige pagina zonder thema: werkt ook als er geen WordPress-pagina voor bestaat. Nooit kostprijzen.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Front;

use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Domain\Dossiers;
use Zeplanix\Flow\Domain\Quotes;
use Zeplanix\Flow\Domain\Requests;
use Zeplanix\Flow\Domain\Workorders;

defined( 'ABSPATH' ) || exit;

/**
 * Werkbon bij de klant.
 */
final class WorkorderPage {

	const NONCE = 'zeplanix_flow_wo_client';

	/** Haken: pagina en pdf lopen via Front\Router; meerwerk goedkeuren post naar admin-post.php (nonce eerst). */
	public static function init() {
		add_action( 'admin_post_zeplanix_flow_wo_decide', array( __CLASS__, 'decide' ) );
		add_action( 'admin_post_nopriv_zeplanix_flow_wo_decide', array( __CLASS__, 'decide' ) );
	}

	/** Token uit het adres (query-var via de router; het token is het bewijs). */
	private static function token() {
		return Router::get( Router::KEY );
	}

	/**
	 * Inhoud van de pagina.
	 *
	 * @param string $token Klantlink.
	 * @param string $msg   Melding (code).
	 * @param string $err   Foutmelding (tekst).
	 * @return string
	 */
	public static function html( $token, $msg = '', $err = '' ) {
		$w = $token ? Workorders::by_token( $token ) : null;
		if ( ! $w || 'cancelled' === $w['status'] ) {
			return '<div class="zf zfq"><p class="zf-alert">' . esc_html__( 'This link is no longer valid. Please contact us.', 'zeplanix-flow' ) . '</p></div>';
		}
		$d    = Dossiers::get( (int) $w['dossier_id'] );
		$prop = Workorders::proposal( (int) $w['id'] );
		$open = $prop['ids'] && in_array( $w['status'], array( 'planned', 'in_progress' ), true );
		$h    = '<div class="zf zfq zfw-client">';
		$h   .= '<header class="zfq-head"><p class="zfq-eyebrow">' . esc_html( (string) Util::setting( 'company' ) . ' · ' . $w['number'] ) . '</p>';
		$h   .= '<h2 class="zf-title">' . esc_html( (string) $w['title'] ) . '</h2>';
		if ( $d ) {
			$h .= '<p class="zfq-meta">' . esc_html( Dossiers::display_name( $d ) ) . '</p>';
		}
		$h .= '</header>';
		$map = array(
			'accepted' => __( 'Thank you. Your approval has been recorded. We will carry out the extra work.', 'zeplanix-flow' ),
			'declined' => __( 'Your answer has been recorded. We will not carry out this extra work.', 'zeplanix-flow' ),
		);
		if ( isset( $map[ $msg ] ) ) {
			$h .= '<p class="zf-alert zf-ok" role="status">' . esc_html( $map[ $msg ] ) . '</p>';
		}
		if ( '' !== $err ) {
			$h .= '<p class="zf-alert" role="alert">' . esc_html( $err ) . '</p>';
		}
		if ( $open ) {
			$h .= '<section class="zfq-block"><h3>' . esc_html__( 'Extra work for your approval', 'zeplanix-flow' ) . '</h3>';
			$h .= '<p class="zfq-note">' . esc_html__( 'During the work we found extra work that is not in the quote. We only carry it out with your approval.', 'zeplanix-flow' ) . '</p><ul class="zfq-lines">';
			foreach ( $prop['lines'] as $l ) {
				$h .= '<li><span>' . esc_html( $l['desc'] ) . '</span><span class="zfq-a">' . esc_html( Quotes::money( (int) $l['total'] ) ) . '</span><small>' . esc_html( Quotes::qty_label( $l['qty'] ) . ' ' . Quotes::unit_label( $l['unit'] ) . ' × ' . Quotes::money( (int) $l['price'] ) . ' · ' . sprintf( /* translators: %d: VAT rate */ __( 'VAT %d%%', 'zeplanix-flow' ), (int) $l['vat'] ) ) . '</small></li>';
			}
			$h .= '</ul>' . QuotePage::totals_html( $prop['totals'] ) . '</section>';
			$action = esc_url( admin_url( 'admin-post.php' ) );
			$hidden = '<input type="hidden" name="action" value="zeplanix_flow_wo_decide"><input type="hidden" name="zf_wo" value="' . esc_attr( $token ) . '"><input type="hidden" name="sha" value="' . esc_attr( $prop['sha'] ) . '">' . wp_nonce_field( self::NONCE, '_zfnonce', false, false );
			$h     .= '<form method="post" action="' . $action . '" class="zfq-sign zfw-sign">' . $hidden . '<input type="hidden" name="do" value="accept">';
			$h     .= '<h3>' . esc_html__( 'Approve', 'zeplanix-flow' ) . '</h3>';
			$h     .= '<div class="zf-field"><label for="zfw-name">' . esc_html__( 'Your full name', 'zeplanix-flow' ) . '</label><input id="zfw-name" type="text" name="name" autocomplete="name" maxlength="190" required></div>';
			$h     .= '<div class="zfw-pad" data-zfw-sig><canvas aria-label="' . esc_attr__( 'Signature', 'zeplanix-flow' ) . '"></canvas><input type="hidden" name="signature" value=""><button type="button" class="zfw-link" data-zfw-clear>' . esc_html__( 'Clear', 'zeplanix-flow' ) . '</button></div>';
			$h     .= '<p class="zfq-note">' . esc_html__( 'Sign with your finger, a pen or the mouse.', 'zeplanix-flow' ) . '</p>';
			$h     .= '<button class="zf-btn" data-zfw-needsig>' . esc_html__( 'I approve the extra work', 'zeplanix-flow' ) . '</button></form>';
			$h     .= '<form method="post" action="' . $action . '" class="zfw-decline">' . $hidden . '<input type="hidden" name="do" value="decline">';
			$h     .= '<details><summary>' . esc_html__( 'I do not want this extra work', 'zeplanix-flow' ) . '</summary>';
			$h     .= '<div class="zf-field"><label for="zfw-reason">' . esc_html__( 'Reason (optional)', 'zeplanix-flow' ) . '</label><textarea id="zfw-reason" name="reason" rows="3"></textarea></div>';
			$h     .= '<button class="zf-btn zf-sub" data-confirm="' . esc_attr__( 'Decline this extra work?', 'zeplanix-flow' ) . '">' . esc_html__( 'Decline', 'zeplanix-flow' ) . '</button></details></form>';
		} elseif ( 'done' === $w['status'] && (int) $w['version'] ) {
			$h .= '<p>' . esc_html__( 'The work is done. You can download the work order with everything we did.', 'zeplanix-flow' ) . '</p>';
			$h .= '<p><a class="zf-btn" href="' . esc_url( Workorders::pdf_url( $token, (int) $w['version'] ) ) . '">' . esc_html__( 'Download the work order (PDF)', 'zeplanix-flow' ) . '</a></p>';
		} elseif ( '' === $msg ) {
			$h .= '<p>' . esc_html__( 'There is no extra work waiting for your approval.', 'zeplanix-flow' ) . '</p>';
		}
		return $h . '</div>';
	}

	/** Eigen pagina. */
	public static function view() {
		$msg = sanitize_key( Router::get( Router::MSG ) );
		$err = Router::get( Router::ERR );
		self::page( self::html( self::token(), $msg, $err ) );
	}

	/** Html-document zonder thema. */
	private static function page( $body ) {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html ' . get_language_attributes() . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress-functie.
		echo '<title>' . esc_html( (string) Util::setting( 'company' ) ) . '</title>';
		Standalone::styles( array( 'front', 'quote', 'workorder' ) );
		echo '</head><body class="zfq-standalone"><main>' . $body . '</main>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- in html() ontsnapt.
		// 0.15.1: geen losse script-tags; de WordPress-API drukt script + vertaalde teksten af (zonder wp_head en zonder de
		// haak wp_print_scripts: alleen dit ene script, geen scripts van andere plugins op de pagina van de klant).
		Standalone::scripts( array( 'workorder' ), array( 'workorder' => array( 'zeplanixFlowWo', \Zeplanix\Flow\Admin\Workorders::js_texts() ) ) );
		echo '</body></html>';
		exit;
	}

	/** Beslissing van de klant (token + nonce + snelheidsgrens), daarna terug naar de pagina. */
	public static function decide() {
		if ( ! isset( $_POST['_zfnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_zfnonce'] ) ), self::NONCE ) ) {
			Router::expired();
		}
		$p     = \Zeplanix\Flow\Core\Req::post(); // Na de nonce; elk veld wordt hieronder of in de domeinlaag opgeschoond.
		$token = sanitize_text_field( (string) ( $p['zf_wo'] ?? '' ) );
		$back  = static function ( array $args ) use ( $token ) {
			$map = array( 'zfm' => Router::MSG, 'zfe' => Router::ERR );
			$out = array();
			foreach ( $args as $k => $v ) {
				$out[ $map[ $k ] ?? $k ] = $v;
			}
			wp_safe_redirect( Router::url( 'workorder', $token, $out ) );
			exit;
		};
		if ( ! Requests::rate_ok( 'wo_client', 20 ) ) {
			$back( array( 'zfe' => __( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) ) );
		}
		$w = Workorders::by_token( $token );
		if ( ! $w ) {
			$back( array() );
		}
		$dec = 'decline' === ( $p['do'] ?? '' ) ? 'declined' : 'accepted';
		$res = Workorders::decide_extras( (int) $w['id'], (string) ( $p['sha'] ?? '' ), $dec, $p, 'link' );
		if ( is_wp_error( $res ) ) {
			$back( array( 'zfe' => $res->get_error_message() ) );
		}
		$back( array( 'zfm' => $dec ) );
	}

	/** Pdf van een afgeronde versie voor de klant. */
	public static function pdf() {
		$ver = absint( Router::get( Router::VER ) );
		if ( ! Requests::rate_ok( 'wo_pdf', 40 ) ) {
			wp_die( esc_html__( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ), '', array( 'response' => 429 ) );
		}
		$w = Workorders::by_token( self::token() );
		if ( ! $w || $ver < 1 || $ver > (int) $w['version'] ) {
			wp_die( esc_html__( 'This link is no longer valid.', 'zeplanix-flow' ), '', array( 'response' => 404 ) );
		}
		$bytes = Workorders::document_bytes( (int) $w['id'], $ver );
		if ( is_wp_error( $bytes ) ) {
			wp_die( esc_html__( 'This work order cannot be shown. Please contact us.', 'zeplanix-flow' ), '', array( 'response' => 404 ) );
		}
		Quotes::stream_pdf( $bytes, $w['number'] . '-v' . $ver . '.pdf' );
	}
}
