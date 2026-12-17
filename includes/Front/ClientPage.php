<?php
/**
 * Klantomgeving via een geheime link (?action=zeplanix_flow_client&k=<token>): offertes, werkbonnen met pdf,
 * betaalverzoeken, afspraken en het volgende onderhoud van één dossier. Eigen pagina zonder thema, noindex, geen referrer.
 * Geen naam, e-mail of telefoon van de klant: de link kan doorgestuurd worden.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Front;

use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Domain\ClientPortal as C;
use Zeplanix\Flow\Domain\PaymentRequests;
use Zeplanix\Flow\Domain\Quotes;
use Zeplanix\Flow\Domain\Requests;
use Zeplanix\Flow\Domain\Series;
use Zeplanix\Flow\Domain\Workorders;

defined( 'ABSPATH' ) || exit;

/**
 * Klantomgeving bij de klant.
 */
final class ClientPage {

	/** Haken: de pagina's lopen via Front\Router (voorkantadres, query-vars). */
	public static function init() {}

	/** Token uit het adres (query-var via de router; het token is het bewijs). */
	private static function token() {
		return Router::get( Router::KEY );
	}

	/** Pagina tonen. */
	public static function view() {
		if ( ! Requests::rate_ok( 'client_view', 60 ) ) {
			status_header( 429 );
			self::page( '<div class="zf zfq"><p class="zf-alert">' . esc_html__( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) . '</p></div>' );
		}
		$token = self::token();
		$ok    = (bool) C::by_token( $token );
		if ( ! $ok ) {
			status_header( 404 );
		}
		self::page( self::html( $token ), $ok ? $token : '' );
	}

	/** Een regel in een lijst. */
	private static function li( $title, $meta, $action = '', $attr = '' ) {
		return '<li' . $attr . '><span>' . esc_html( $title ) . ( '' !== $meta ? '<small>' . esc_html( $meta ) . '</small>' : '' ) . '</span><span class="zfq-a">' . $action . '</span></li>';
	}

	/** Knoplink. */
	private static function a( $url, $label, $class = 'zfc-link' ) {
		return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '" rel="noopener">' . esc_html( $label ) . '</a>';
	}

	/**
	 * Inhoud van de pagina.
	 *
	 * @param string $token Klantlink.
	 * @return string
	 */
	public static function html( $token ) {
		$d = C::by_token( $token );
		if ( ! $d ) {
			return '<div class="zf zfq"><p class="zf-alert">' . esc_html__( 'This link is no longer valid. Please contact us for a new link.', 'zeplanix-flow' ) . '</p></div>';
		}
		$c  = C::content( $d );
		$co = Look::company();
		$h  = '<div class="zf zfq zfc-client zfc-app">';
		$h .= '<header class="zfc-top">' . self::brand( $co ) . '<span class="zfc-top-txt"><b>' . esc_html( $co ) . '</b><small>' . esc_html( (string) $d['number'] ) . '</small></span></header>';
		$h .= '<header class="zfq-head"><h2 class="zf-title">' . esc_html__( 'Your customer page', 'zeplanix-flow' ) . '</h2>';
		if ( '' !== trim( (string) $d['title'] ) ) {
			$h .= '<p class="zfq-meta">' . esc_html( (string) $d['title'] ) . '</p>';
		}
		$h .= '</header>';
		$filled = $c['upcoming'] || $c['requests'] || $c['quotes'] || $c['workorders'] || $c['maintenance'] || $c['past'];
		if ( $filled ) {
			$h .= self::open_block( C::open_items( $c ) );
		}
		$h .= self::contact_block();
		$any = false;
		if ( $c['upcoming'] ) {
			$any = true;
			$h  .= '<section class="zfq-block" data-zf-section="appointments"><h3>' . esc_html__( 'Appointments', 'zeplanix-flow' ) . '</h3><ul class="zfq-lines">';
			foreach ( $c['upcoming'] as $a ) {
				$meta = 'needs_reschedule' === $a['status'] ? __( 'Please choose a new time.', 'zeplanix-flow' ) : ( 'pending_payment' === $a['status'] ? __( 'Waiting for payment', 'zeplanix-flow' ) : '' );
				$h   .= self::li( $a['when'] . ' · ' . $a['item'], $meta, $a['url'] ? self::a( $a['url'], __( 'Change or cancel', 'zeplanix-flow' ) ) : '' );
			}
			$h .= '</ul></section>';
		}
		$open = array_filter( $c['requests'], static function ( $r ) { return 'open' === $r['status']; } );
		if ( $c['requests'] ) {
			$any = true;
			$h  .= '<section class="zfq-block" data-zf-section="requests"><h3>' . esc_html__( 'Payment requests', 'zeplanix-flow' ) . '</h3><ul class="zfq-lines">';
			foreach ( $c['requests'] as $r ) {
				if ( 'open' === $r['status'] ) {
					/* translators: 1: amount, 2: date */
					$h .= self::li( $r['number'], sprintf( __( '%1$s to pay by %2$s', 'zeplanix-flow' ), Quotes::money( $r['left'] ), Quotes::date( $r['due'] ) ), $r['url'] ? self::a( $r['url'], __( 'Pay', 'zeplanix-flow' ), 'zfc-link zfc-strong' ) : '', ' data-zf-request="open"' );
				} else {
					/* translators: %s: amount */
					$h .= self::li( $r['number'], sprintf( __( '%s, paid. Thank you.', 'zeplanix-flow' ), Quotes::money( $r['amount'] ) ), '', ' data-zf-request="paid"' );
				}
			}
			$h .= '</ul>' . ( $open ? '<p class="zfq-note">' . esc_html__( 'A payment request is not an invoice.', 'zeplanix-flow' ) . '</p>' : '' ) . '</section>';
		}
		if ( $c['quotes'] ) {
			$any = true;
			$st  = Quotes::statuses();
			$h  .= '<section class="zfq-block" data-zf-section="quotes"><h3>' . esc_html__( 'Quotes', 'zeplanix-flow' ) . '</h3><ul class="zfq-lines">';
			foreach ( $c['quotes'] as $q ) {
				$act = '';
				if ( 'sent' === $q['status'] && $q['url'] ) {
					$act = self::a( $q['url'], __( 'View and approve', 'zeplanix-flow' ), 'zfc-link zfc-strong' );
				} else {
					$act = self::a( C::document_url( $token, 'quote', $q['id'], $q['version'] ), __( 'PDF', 'zeplanix-flow' ) );
				}
				$h .= self::li( $q['number'] . ( '' !== $q['title'] ? ' · ' . $q['title'] : '' ), $st[ $q['status'] ] ?? $q['status'], $act );
			}
			$h .= '</ul></section>';
		}
		if ( $c['workorders'] ) {
			$any = true;
			$st  = Workorders::statuses();
			$h  .= '<section class="zfq-block" data-zf-section="workorders"><h3>' . esc_html__( 'Work orders', 'zeplanix-flow' ) . '</h3><ul class="zfq-lines">';
			foreach ( $c['workorders'] as $w ) {
				$act  = '';
				$meta = $st[ $w['status'] ] ?? $w['status'];
				if ( $w['extras'] ) {
					$act  = self::a( $w['extras'], __( 'Extra work: decide', 'zeplanix-flow' ), 'zfc-link zfc-strong' );
					$meta = __( 'Extra work is waiting for your approval.', 'zeplanix-flow' );
				} elseif ( $w['version'] >= 1 ) {
					$act = self::a( C::document_url( $token, 'workorder', $w['id'], $w['version'] ), __( 'PDF', 'zeplanix-flow' ) );
					if ( 'done' === $w['status'] && $w['finished'] ) {
						/* translators: %s: date */
						$meta = sprintf( __( 'Completed on %s', 'zeplanix-flow' ), wp_date( get_option( 'date_format' ), strtotime( $w['finished'] . ' UTC' ) ) );
					}
				}
				$h .= self::li( $w['number'] . ( '' !== $w['title'] ? ' · ' . $w['title'] : '' ), $meta, $act );
			}
			$h .= '</ul></section>';
		}
		if ( $c['maintenance'] ) {
			$any = true;
			$h  .= '<section class="zfq-block" data-zf-section="maintenance"><h3>' . esc_html__( 'Maintenance', 'zeplanix-flow' ) . '</h3><ul class="zfq-lines">';
			foreach ( $c['maintenance'] as $m ) {
				/* translators: %s: month and year */
				$meta = $m['booked'] ? __( 'An appointment has been made.', 'zeplanix-flow' ) : sprintf( __( 'Next maintenance around %s', 'zeplanix-flow' ), Series::month( $m['next'] ) );
				$h   .= self::li( $m['item'], $meta, $m['url'] ? self::a( $m['url'], __( 'Choose a time', 'zeplanix-flow' ) ) : '' );
			}
			$h .= '</ul></section>';
		}
		if ( $c['past'] ) {
			$any = true;
			$h  .= '<section class="zfq-block" data-zf-section="past"><h3>' . esc_html__( 'Earlier appointments', 'zeplanix-flow' ) . '</h3><ul class="zfq-lines">';
			foreach ( $c['past'] as $a ) {
				$h .= self::li( $a['when'] . ' · ' . $a['item'], '' );
			}
			$h .= '</ul></section>';
		}
		if ( ! $any ) {
			$h .= '<p class="zfq-note">' . esc_html__( 'There is nothing here yet. As soon as we send you a quote, an appointment or a document, you will find it here.', 'zeplanix-flow' ) . '</p>';
		}
		$h .= self::faq_block() . self::home_tip();
		$h .= '<p class="zfq-note">' . esc_html__( 'Do not share this link: anyone with the link can see these documents.', 'zeplanix-flow' ) . '</p>';
		return $h . '</div>';
	}

	/* ===================================================================== klantapp light (0.15.0) */

	/** Logo van het thema of het site-icoon, anders de beginletters (zoals de werkplek). */
	private static function brand( $name ) {
		$logo = (int) get_theme_mod( 'custom_logo' );
		$url  = $logo ? (string) wp_get_attachment_image_url( $logo, 'medium' ) : '';
		if ( '' === $url && get_site_icon_url() ) {
			$url = (string) get_site_icon_url( 128 );
		}
		if ( '' !== $url ) {
			return '<img class="zfc-logo" src="' . esc_url( $url ) . '" alt="">';
		}
		return '<span class="zfc-mono" aria-hidden="true">' . esc_html( Look::initials( $name ) ) . '</span>';
	}

	/**
	 * "Wat staat er open" bovenaan: wat de klant nu zelf moet doen, met één knop per punt.
	 *
	 * @param array $items Uitkomst van ClientPortal::open_items().
	 */
	private static function open_block( array $items ) {
		$h = '<section class="zfc-open" data-zf-app="open"><h3>' . esc_html__( 'What is open', 'zeplanix-flow' ) . '</h3>';
		if ( ! $items ) {
			return $h . '<p class="zfc-allok">' . Look::icon( 'check', 22 ) . '<span>' . esc_html__( 'Nothing to do for you right now.', 'zeplanix-flow' ) . '</span></p></section>';
		}
		$icons = array( 'pay' => 'euro', 'booking_pay' => 'euro', 'reschedule' => 'cal', 'quote' => 'doc', 'extras' => 'tool', 'maintenance' => 'cal' );
		$h    .= '<ul class="zfc-open-list">';
		foreach ( $items as $i ) {
			$h .= '<li data-zf-open="' . esc_attr( $i['kind'] ) . '"><span class="zfc-ico">' . Look::icon( $icons[ $i['kind'] ] ?? 'dot', 20 ) . '</span><span class="zfc-open-txt"><b>' . esc_html( $i['title'] ) . '</b><small>' . esc_html( $i['meta'] ) . '</small></span>';
			$h .= '' !== $i['url'] ? self::a( $i['url'], $i['label'], 'zfc-link zfc-strong' ) : '';
			$h .= '</li>';
		}
		return $h . '</ul></section>';
	}

	/** Contact met één tik (alleen wat de eigenaar invulde). */
	private static function contact_block() {
		$c = C::contact();
		if ( '' === $c['tel'] && '' === $c['email'] ) {
			return '';
		}
		$h = '<nav class="zfc-contact" data-zf-app="contact" aria-label="' . esc_attr__( 'Contact', 'zeplanix-flow' ) . '">';
		if ( '' !== $c['tel'] ) {
			$h .= '<a class="zfc-cbtn" href="' . esc_url( 'tel:' . $c['tel'], array( 'tel' ) ) . '">' . Look::icon( 'phone', 22 ) . '<span><b>' . esc_html__( 'Call', 'zeplanix-flow' ) . '</b><small>' . esc_html( $c['phone'] ) . '</small></span></a>';
		}
		if ( '' !== $c['email'] ) {
			$h .= '<a class="zfc-cbtn" href="' . esc_url( 'mailto:' . $c['email'], array( 'mailto' ) ) . '">' . Look::icon( 'mail', 22 ) . '<span><b>' . esc_html__( 'Email', 'zeplanix-flow' ) . '</b><small>' . esc_html( $c['email'] ) . '</small></span></a>';
		}
		return $h . '</nav>';
	}

	/** Veelgestelde vragen (werkt zonder JavaScript: details/summary). */
	private static function faq_block() {
		$faq = C::faq();
		if ( ! $faq ) {
			return '';
		}
		$h = '<section class="zfq-block zfc-faq" data-zf-app="faq"><h3>' . esc_html__( 'Frequently asked questions', 'zeplanix-flow' ) . '</h3>';
		foreach ( $faq as $f ) {
			$h .= '<details><summary>' . esc_html( $f['q'] ) . '</summary><p>' . nl2br( esc_html( $f['a'] ), false ) . '</p></details>';
		}
		return $h . '</section>';
	}

	/** Uitleg "op je beginscherm" (verborgen zodra de pagina als app geopend is). */
	private static function home_tip() {
		return '<section class="zfc-tip" data-zf-app="install"><b>' . esc_html__( 'Put this page on your home screen', 'zeplanix-flow' ) . '</b><p>' . esc_html__( 'iPhone: Share › Add to Home Screen. Android: menu ⋮ › Install app or Add to Home screen. You then open your customer page with one tap, like an app.', 'zeplanix-flow' ) . '</p></section>';
	}

	/**
	 * Web-app-manifest van de klantapp. Alleen bij een geldige link; de start-url is de link zelf (geen cookie, geen
	 * service worker, niets in een cache). Geen gegevens van de klant: alleen de naam van het bedrijf.
	 */
	public static function manifest() {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Content-Type-Options: nosniff' );
		if ( ! Requests::rate_ok( 'client_app', 60 ) ) {
			status_header( 429 );
			exit;
		}
		$token = self::token();
		if ( ! C::by_token( $token ) ) {
			status_header( 404 );
			exit;
		}
		header( 'Content-Type: application/manifest+json; charset=utf-8' );
		echo wp_json_encode( self::manifest_data( $token ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON
		exit;
	}

	/**
	 * Inhoud van het manifest (ook voor de test).
	 *
	 * @param string $token Geldige klantlink.
	 * @return array
	 */
	public static function manifest_data( $token ) {
		$co    = Look::company();
		$start = C::url( $token );
		return array(
			'id'               => $start,
			'name'             => $co,
			'short_name'       => \Zeplanix\Flow\Core\Str::sub( $co, 0, 12 ),
			'description'      => __( 'Your customer page', 'zeplanix-flow' ),
			'start_url'        => $start,
			'scope'            => home_url( '/' ), // 0.15.1: klantlink en pdf's staan op het voorkantadres (/?zflow=…); een scope kan niet op de query.
			'display'          => 'standalone',
			'background_color' => '#f4f6f5',
			'theme_color'      => '#f4f6f5',
			'lang'             => str_replace( '_', '-', determine_locale() ),
			'icons'            => array(
				array( 'src' => Look::app_icon( 192 ), 'sizes' => '192x192', 'type' => 'image/png' ),
				array( 'src' => Look::app_icon( 512 ), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any' ),
			),
		);
	}

	/** Pdf van een offerte of werkbon (token is het bewijs, snelheidsgrens). */
	public static function doc() {
		if ( ! Requests::rate_ok( 'client_doc', 40 ) ) {
			wp_die( esc_html__( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ), '', array( 'response' => 429 ) );
		}
		$type = sanitize_key( Router::get( Router::DOC ) );
		$id   = absint( Router::get( Router::ID ) );
		$ver  = absint( Router::get( Router::VER ) );
		$res  = C::document( self::token(), $type, $id, $ver );
		if ( is_wp_error( $res ) ) {
			wp_die( esc_html( $res->get_error_message() ), '', array( 'response' => 404 ) );
		}
		Quotes::stream_pdf( $res[0], $res[1] );
	}

	/**
	 * Html-document zonder thema (ook voor de servicekaart).
	 *
	 * @param string $body  Inhoud (al ontsnapt).
	 * @param string $token Geldige klantlink: de pagina kan dan als app op het beginscherm (manifest, icoon). Anders ''.
	 */
	public static function page( $body, $token = '' ) {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html ' . get_language_attributes() . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress-functie.
		echo '<title>' . esc_html( (string) Util::setting( 'company' ) ) . '</title>';
		Standalone::styles( '' !== $token ? array( 'front', 'quote', 'klantapp' ) : array( 'front', 'quote' ) );
		if ( '' !== $token ) {
			// Klantapp light (0.15.0): installeerbaar op het beginscherm. Geen service worker, niets in een cache.
			$co = Look::company();
			echo '<link rel="manifest" href="' . esc_url( C::manifest_url( $token ) ) . '"><link rel="apple-touch-icon" href="' . esc_url( Look::app_icon( 192 ) ) . '">';
			echo '<meta name="theme-color" content="#f4f6f5"><meta name="color-scheme" content="light"><meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-title" content="' . esc_attr( \Zeplanix\Flow\Core\Str::sub( $co, 0, 30 ) ) . '">';
		}
		// Eén klik per formulier: de knop wordt na het versturen uitgeschakeld (de server beschermt zich daarnaast zelf).
		echo '</head><body class="zfq-standalone' . ( '' !== $token ? ' zfc-app-body' : '' ) . '"><main>' . $body . '</main>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- in html() ontsnapt.
		Standalone::scripts( array( 'standalone' ) );
		echo '</body></html>';
		exit;
	}
}
