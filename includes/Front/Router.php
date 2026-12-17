<?php
/**
 * Klantpagina's zonder thema op een voorkantadres met geregistreerde query-vars (0.15.1, WordPress.org: geen $_GET/$_REQUEST,
 * VRAGEN 47 = "geen klantsites": oude admin-post-links vervallen zonder doorverwijzing).
 *
 *   /?zflow=client&zflow_k=<token>                                          klantomgeving
 *   /?zflow=client-pdf&zflow_k=…&zflow_doc=quote&zflow_id=12&zflow_v=2       document uit de klantomgeving
 *   /?zflow=client-app&zflow_k=…                                             manifest van de klantapp
 *   /?zflow=card&zflow_k=…                                                   QR-servicekaart
 *   /?zflow=pay&zflow_k=…[&zflow_back=1]                                     betaalverzoek (terug van Mollie)
 *   /?zflow=workorder&zflow_k=… / workorder-pdf (&zflow_v=)                  werkbon bij de klant
 *   /?zflow=quote&zflow_k=… / quote-pdf (&zflow_v=)                          offerte zonder pagina "Offerte"
 *   /?zflow=ics&zflow_k=…                                                    agendabestand van een afspraak
 *   /?zflow=calendar&zflow_k=…                                               agenda-feed van een medewerker
 *   /?zflow=review-stop&zflow_k=…                                            afmelden voor reviewverzoeken (0.15.4)
 * Namen in het Engels (de plugin is meertalig); de klant ziet ze alleen in de adresbalk.
 * Meldingen na een formulier: zflow_msg (code), zflow_err (tekst). Het token is het bewijs; elke pagina kijkt het zelf na.
 * Formulieren (betalen, meerwerk goedkeuren, kaart) blijven POST naar admin-post.php met een nonce.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Front;

use Zeplanix\Flow\Core\Qv;

defined( 'ABSPATH' ) || exit;

/**
 * Router van de klantpagina's.
 */
final class Router {

	const KIND = 'zflow';
	const KEY  = 'zflow_k';
	const VER  = 'zflow_v';
	const ID   = 'zflow_id';
	const DOC  = 'zflow_doc';
	const MSG  = 'zflow_msg';
	const ERR  = 'zflow_err';
	const BACK = 'zflow_back';

	/** Haken. */
	public static function init() {
		add_filter( 'query_vars', array( __CLASS__, 'vars' ) );
		add_action( 'parse_request', array( __CLASS__, 'route' ), 1 ); // Na de werkplek (0).
	}

	/** Pagina's en hun afhandeling. */
	public static function routes() {
		return array(
			'client'        => array( ClientPage::class, 'view' ),
			'client-pdf'    => array( ClientPage::class, 'doc' ),
			'client-app'    => array( ClientPage::class, 'manifest' ),
			'card'          => array( CardPage::class, 'view' ),
			'pay'           => array( PaymentPage::class, 'view' ),
			'workorder'     => array( WorkorderPage::class, 'view' ),
			'workorder-pdf' => array( WorkorderPage::class, 'pdf' ),
			'quote'         => array( QuotePage::class, 'standalone' ),
			'quote-pdf'     => array( QuotePage::class, 'serve_pdf' ),
			'ics'           => array( \Zeplanix\Flow\Domain\Notify::class, 'serve_ics' ),
			'calendar'      => array( \Zeplanix\Flow\Domain\Calendar::class, 'serve_feed' ),
			'review-stop'   => array( ReviewStopPage::class, 'view' ), // 0.15.4: afmelden voor reviewverzoeken.
		);
	}

	/** Namen van de query-vars. */
	public static function names() {
		return array( self::KIND, self::KEY, self::VER, self::ID, self::DOC, self::MSG, self::ERR, self::BACK );
	}

	/**
	 * Registreren.
	 *
	 * @param array $vars Publieke query-vars.
	 * @return array
	 */
	public static function vars( $vars ) {
		return array_merge( (array) $vars, self::names() );
	}

	/**
	 * Adres van een klantpagina.
	 *
	 * @param string $kind Sleutel uit routes().
	 * @param string $key  Token.
	 * @param array  $args Extra query-vars (namen uit names()).
	 * @return string
	 */
	public static function url( $kind, $key, array $args = array() ) {
		$q = array(
			self::KIND => $kind,
			self::KEY  => (string) $key,
		);
		foreach ( $args as $k => $v ) {
			if ( in_array( $k, self::names(), true ) && '' !== (string) $v ) {
				$q[ $k ] = (string) $v;
			}
		}
		return add_query_arg( array_map( 'rawurlencode', $q ), home_url( '/' ) );
	}

	/**
	 * Een klantpagina? Dan de query-vars klaarzetten (get_query_var werkt vóór de hoofdquery nog niet) en afhandelen.
	 *
	 * @param \WP $wp Aanvraag.
	 */
	public static function route( $wp ) {
		$kind   = Qv::from_wp( $wp, self::KIND );
		$routes = self::routes();
		if ( '' === $kind || ! isset( $routes[ $kind ] ) ) {
			return;
		}
		foreach ( self::names() as $n ) {
			set_query_var( $n, Qv::from_wp( $wp, $n ) );
		}
		call_user_func( $routes[ $kind ] );
		exit;
	}

	/**
	 * Formulier met een verlopen of ontbrekende nonce: geen enkel ander veld gelezen, dus ook geen token om terug te sturen.
	 * WordPress toont de melding met een terugknop (de klant herlaadt de pagina).
	 */
	public static function expired() {
		wp_die( esc_html__( 'Your session has expired. Please reload the page.', 'zeplanix-flow' ), '', array( 'response' => 403, 'back_link' => true ) );
	}

	/**
	 * Waarde van een query-var (opgeschoond).
	 *
	 * @param string $name Naam uit names().
	 * @return string
	 */
	public static function get( $name ) {
		return Qv::get( $name );
	}
}
