<?php
/**
 * Klantpagina van een offerte via een geheime link: [zeplanix_flow_quote] (pagina "Offerte") met ?zf_q=<token>.
 *
 * De klant ziet altijd de laatst verstuurde versie, kiest een pakket en extra's (totaal live), tekent en gaat akkoord,
 * of weigert met reden. Nooit de interne notitie. Ook: pdf voor de klant en "Afspraak plannen" (vooringevuld boeken).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Front;

use Zeplanix\Flow\Core\Kses;
use Zeplanix\Flow\Core\Qv;
use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Domain\Dossiers;
use Zeplanix\Flow\Domain\Quotes;
use Zeplanix\Flow\Domain\Requests;

defined( 'ABSPATH' ) || exit;

/**
 * Offerte bij de klant.
 */
final class QuotePage {

	const NONCE = 'zeplanix_flow_quote';

	/** Haken. */
	public static function init() {
		add_shortcode( 'zeplanix_flow_quote', array( __CLASS__, 'sc_quote' ) );
		add_action( 'wp_ajax_zeplanix_flow_quote_decide', array( __CLASS__, 'ajax_decide' ) );
		add_action( 'wp_ajax_nopriv_zeplanix_flow_quote_decide', array( __CLASS__, 'ajax_decide' ) );
		add_action( 'send_headers', array( __CLASS__, 'headers' ) );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );
		add_action( 'wp_footer', array( __CLASS__, 'plan_prefill' ), 5 ); // Vóór wp_print_footer_scripts (20).
	}

	/**
	 * Klantlink niet doorgeven en niet cachen.
	 *
	 * @param \WP $wp Aanvraag (query-vars al ontleed).
	 */
	public static function headers( $wp = null ) {
		if ( '' !== Qv::from_wp( $wp, Qv::QUOTE ) || '' !== Qv::from_wp( $wp, Qv::PLAN ) ) {
			header( 'Referrer-Policy: no-referrer' );
			nocache_headers();
		}
	}

	/** Niet indexeren. */
	public static function robots( $robots ) {
		if ( Qv::has( Qv::QUOTE ) ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	/** Stijl en script. */
	private static function assets() {
		wp_enqueue_style( 'zeplanix-flow-front', ZEPLANIX_FLOW_URL . 'assets/front.css', array(), ZEPLANIX_FLOW_VERSION );
		wp_enqueue_style( 'zeplanix-flow-quote', ZEPLANIX_FLOW_URL . 'assets/quote.css', array( 'zeplanix-flow-front' ), ZEPLANIX_FLOW_VERSION );
		wp_enqueue_script( 'zeplanix-flow-quote', ZEPLANIX_FLOW_URL . 'assets/quote.js', array(), ZEPLANIX_FLOW_VERSION, true );
	}

	/**
	 * Shortcode: de HTML gaat als laatste stap door wp_kses met de vaste allowlist van Flow (0.15.1, WordPress.org).
	 * render() blijft voor tests en interne aanroepen.
	 *
	 * @param array|string $atts Attributen van de shortcode.
	 * @return string
	 */
	public static function sc_quote( $atts = array() ) {
		unset( $atts );
		return Kses::clean( self::render() );
	}

	/** Shortcode. */
	public static function render() {
		$token = Qv::get( Qv::QUOTE ); // Geregistreerde query-var; het token is het bewijs (html() kijkt het na).
		self::assets();
		return self::html( $token );
	}

	/**
	 * Inhoud van de klantpagina.
	 *
	 * @param string $token Klantlink.
	 * @return string
	 */
	public static function html( $token ) {
		$q = $token ? Quotes::by_token( $token ) : null;
		if ( ! $q || (int) $q['current_version'] < 1 ) {
			return '<div class="zf zfq"><p class="zf-alert">' . esc_html__( 'This link is no longer valid. Open the quote with the link from our most recent email, or contact us.', 'zeplanix-flow' ) . '</p></div>';
		}
		$ver = (int) $q['current_version'];
		$v   = Quotes::version( (int) $q['id'], $ver );
		if ( ! $v ) {
			return '<div class="zf zfq"><p class="zf-alert">' . esc_html__( 'This quote cannot be shown. Please contact us.', 'zeplanix-flow' ) . '</p></div>';
		}
		$c       = $v['data'];
		$dec     = Quotes::decision( (int) $q['id'], $ver );
		$expired = Quotes::expired( $c );
		$opts    = Quotes::options( $c );
		$older   = null; // Eerder akkoord op een oudere versie.
		foreach ( Quotes::approvals( (int) $q['id'] ) as $a ) {
			if ( 'accepted' === $a['decision'] && (int) $a['version'] < $ver ) {
				$older = $a;
				break;
			}
		}
		$open = ! $dec && ! $expired;
		$sel  = array();
		if ( $dec && 'accepted' === $dec['decision'] ) {
			$det = json_decode( (string) $dec['details'], true ) ?: array();
			$sel = array( 'option' => (string) ( $det['option'] ?? '' ), 'extras' => (array) ( $det['extras'] ?? array() ) );
		} elseif ( 1 === count( $opts ) ) {
			$sel = array( 'option' => $opts[0]['key'], 'extras' => array() );
		}
		$config = array(
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'token'   => $token,
			'version' => $ver,
			'open'    => $open,
			'options' => array_map(
				static function ( $o ) {
					return array(
						'key'   => $o['key'],
						'lines' => array_map(
							static function ( $l ) {
								return array( (int) $l['total'], (int) $l['vat'] );
							},
							$o['lines']
						),
					);
				},
				$opts
			),
			'extras'  => array_map(
				static function ( $x ) {
					return array( 'key' => $x['key'], 'total' => (int) $x['total'], 'vat' => (int) $x['vat'] );
				},
				$c['extras'] ?? array()
			),
			'fmt'     => self::number_format(),
			'i18n'    => array(
				'excl'       => __( 'Total excl. VAT', 'zeplanix-flow' ),
				/* translators: %s: VAT rate */
				'vat'        => __( 'VAT %s%%', 'zeplanix-flow' ),
				'incl'       => __( 'Total incl. VAT', 'zeplanix-flow' ),
				'choose'     => __( 'Choose an option to see your total.', 'zeplanix-flow' ),
				'noOption'   => __( 'Choose one of the options.', 'zeplanix-flow' ),
				'noName'     => __( 'Type your full name.', 'zeplanix-flow' ),
				'noSign'     => __( 'Please sign in the box.', 'zeplanix-flow' ),
				'noAgree'    => __( 'Tick the box to confirm your approval.', 'zeplanix-flow' ),
				'noReason'   => __( 'Tell us briefly why, so we can improve our offer.', 'zeplanix-flow' ),
				'sending'    => __( 'One moment…', 'zeplanix-flow' ),
				'failed'     => __( 'Something went wrong. Please try again.', 'zeplanix-flow' ),
				'reload'     => __( 'Show the new version', 'zeplanix-flow' ),
				'confirmNo'  => __( 'Do you really want to decline this quote?', 'zeplanix-flow' ),
			),
		);
		$name = trim( (string) ( $c['customer']['name'] ?? '' ) );
		ob_start();
		?>
		<div class="zf zfq" data-zf-quote="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
			<header class="zfq-head">
				<p class="zfq-eyebrow"><?php echo esc_html( ( $c['company']['name'] ?? '' ) . ' · ' . $c['number'] . ' · ' . sprintf( /* translators: %d: version */ __( 'version %d', 'zeplanix-flow' ), $ver ) ); ?></p>
				<h2 class="zf-title"><?php echo esc_html( $c['title'] ); ?></h2>
				<p class="zfq-meta">
					<?php if ( '' !== $name ) : ?><?php echo esc_html( sprintf( /* translators: %s: customer name */ __( 'For %s', 'zeplanix-flow' ), $name ) ); ?> · <?php endif; ?>
					<?php echo esc_html( sprintf( /* translators: %s: date */ __( 'Valid until %s', 'zeplanix-flow' ), Quotes::date( $c['valid_until'] ) ) ); ?>
				</p>
			</header>
			<?php if ( $dec && 'accepted' === $dec['decision'] ) : ?>
				<section class="zf-done zfq-state">
					<span class="zf-check" aria-hidden="true"></span>
					<h3><?php esc_html_e( 'Thank you, your approval has been recorded', 'zeplanix-flow' ); ?></h3>
					<p><?php echo esc_html( sprintf( /* translators: 1: name, 2: date and time */ __( 'Approved by %1$s on %2$s.', 'zeplanix-flow' ), $dec['signer_name'], self::when( $dec['created_gmt'] ) ) ); ?></p>
					<p class="zfq-big"><?php echo esc_html( sprintf( /* translators: %s: amount */ __( 'Total incl. VAT: %s', 'zeplanix-flow' ), Quotes::money( (int) $dec['total_cents'] ) ) ); ?></p>
					<p><?php esc_html_e( 'We will contact you to plan the work.', 'zeplanix-flow' ); ?></p>
					<p><a class="zf-btn" href="<?php echo esc_url( Quotes::pdf_url( $token, $ver ) ); ?>"><?php esc_html_e( 'Download the signed quote (PDF)', 'zeplanix-flow' ); ?></a></p>
				</section>
			<?php elseif ( $dec ) : ?>
				<p class="zf-alert zf-info"><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'You declined this quote on %s. Thank you for letting us know.', 'zeplanix-flow' ), self::when( $dec['created_gmt'] ) ) ); ?></p>
			<?php elseif ( $expired ) : ?>
				<p class="zf-alert"><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'This quote expired on %s and can no longer be approved online. Please contact us for a new quote.', 'zeplanix-flow' ), Quotes::date( $c['valid_until'] ) ) ); ?></p>
			<?php elseif ( $older ) : ?>
				<p class="zf-alert zf-info"><?php echo esc_html( sprintf( /* translators: 1: old version, 2: date, 3: new version */ __( 'You approved version %1$d on %2$s. We have changed the quote since then: please review version %3$d and approve it again.', 'zeplanix-flow' ), (int) $older['version'], self::when( $older['created_gmt'] ), $ver ) ); ?></p>
			<?php endif; ?>

			<?php echo self::content_html( $c, $open, $sel ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- in content_html ontsnapt. ?>

			<?php if ( $open ) : ?>
				<div class="zfq-total" data-total aria-live="polite">
					<?php echo self::totals_html( 1 === count( $opts ) ? $opts[0]['totals'] : null ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- opgebouwd met esc_* ?>
				</div>
				<section class="zf-form zfq-sign" data-sign>
					<h3><?php esc_html_e( 'Approve the quote', 'zeplanix-flow' ); ?></h3>
					<label class="zf-f" data-zf-field="name"><span><?php esc_html_e( 'Your full name', 'zeplanix-flow' ); ?> <em aria-hidden="true">*</em></span><input type="text" name="name" autocomplete="name" value="<?php echo esc_attr( $name ); ?>" required><small class="zf-err" hidden></small></label>
					<div class="zf-f" data-zf-field="signature">
						<span id="zfq-sig-l"><?php esc_html_e( 'Your signature', 'zeplanix-flow' ); ?> <em aria-hidden="true">*</em></span>
						<div class="zfq-pad"><canvas role="img" aria-labelledby="zfq-sig-l"></canvas><button type="button" class="zfq-clear" data-clear><?php esc_html_e( 'Clear', 'zeplanix-flow' ); ?></button></div>
						<small class="zf-small"><?php esc_html_e( 'Sign with your finger or mouse.', 'zeplanix-flow' ); ?></small>
						<small class="zf-err" hidden></small>
					</div>
					<label class="zf-check-row" data-zf-field="agree"><input type="checkbox" name="agree"> <span><?php esc_html_e( 'I approve this quote with the chosen option and extras.', 'zeplanix-flow' ); ?></span><small class="zf-err" hidden></small></label>
					<p class="zf-alert" role="alert" hidden></p>
					<button type="button" class="zf-btn zf-big" data-accept><?php esc_html_e( 'Approve quote', 'zeplanix-flow' ); ?></button>
					<p class="zfq-decline-q"><button type="button" class="zf-back" data-decline-open><?php esc_html_e( 'Not what you want? Decline this quote', 'zeplanix-flow' ); ?></button></p>
					<div class="zfq-decline" data-decline hidden>
						<label class="zf-f" data-zf-field="reason"><span><?php esc_html_e( 'Why do you decline? We use this to improve our offer.', 'zeplanix-flow' ); ?> <em aria-hidden="true">*</em></span><textarea name="reason" rows="3" maxlength="2000"></textarea><small class="zf-err" hidden></small></label>
						<button type="button" class="zf-btn zf-ghost zf-danger" data-decline-send><?php esc_html_e( 'Decline the quote', 'zeplanix-flow' ); ?></button>
					</div>
				</section>
			<?php endif; ?>
			<?php if ( ! ( $dec && 'accepted' === $dec['decision'] ) ) : ?>
				<p class="zfq-pdf"><a href="<?php echo esc_url( Quotes::pdf_url( $token, $ver ) ); ?>"><?php esc_html_e( 'Download as PDF', 'zeplanix-flow' ); ?></a></p>
			<?php endif; ?>
			<noscript><p class="zf-alert"><?php esc_html_e( 'Please enable JavaScript to approve the quote online, or contact us.', 'zeplanix-flow' ); ?></p></noscript>
		</div>
		<?php
		return ob_get_clean();
	}

	/** Getalnotatie van de site voor het script. */
	private static function number_format() {
		global $wp_locale;
		return array(
			'dec' => isset( $wp_locale ) ? $wp_locale->number_format['decimal_point'] : '.',
			'th'  => isset( $wp_locale ) ? $wp_locale->number_format['thousands_sep'] : ',',
		);
	}

	/** UTC → lokale datum en uur. */
	private static function when( $gmt ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $gmt . ' UTC' ) );
	}

	/**
	 * Totaalblok (of de vraag om te kiezen).
	 *
	 * @param array|null $t Totalen.
	 * @return string
	 */
	public static function totals_html( $t ) {
		if ( ! $t ) {
			return '<p class="zfq-choose">' . esc_html__( 'Choose an option to see your total.', 'zeplanix-flow' ) . '</p>';
		}
		$h = '<dl class="zfq-sum"><dt>' . esc_html__( 'Total excl. VAT', 'zeplanix-flow' ) . '</dt><dd>' . esc_html( Quotes::money( $t['excl'] ) ) . '</dd>';
		foreach ( $t['vat'] as $rate => $v ) {
			$h .= '<dt>' . esc_html( sprintf( /* translators: %s: VAT rate */ __( 'VAT %s%%', 'zeplanix-flow' ), $rate ) ) . '</dt><dd>' . esc_html( Quotes::money( $v['vat'] ) ) . '</dd>';
		}
		return $h . '<dt class="zfq-incl">' . esc_html__( 'Total incl. VAT', 'zeplanix-flow' ) . '</dt><dd class="zfq-incl">' . esc_html( Quotes::money( $t['incl'] ) ) . '</dd></dl>';
	}

	/** Lijst van regels. */
	private static function lines_html( array $lines ) {
		$h = '<ul class="zfq-lines">';
		foreach ( $lines as $l ) {
			$h .= '<li><span class="zfq-d">' . nl2br( esc_html( $l['desc'] ) ) . '</span><span class="zfq-a">' . esc_html( Quotes::money( (int) $l['total'] ) ) . '</span>'
				. '<small>' . esc_html( Quotes::qty_label( $l['qty'] ) . ' ' . Quotes::unit_label( $l['unit'] ) . ' × ' . Quotes::money( (int) $l['price'] ) . ' · ' . sprintf( /* translators: %d: VAT rate */ __( 'VAT %d%%', 'zeplanix-flow' ), (int) $l['vat'] ) ) . '</small></li>';
		}
		return $h . '</ul>';
	}

	/**
	 * Inhoud van een versie als HTML (klantpagina en beheer). Alleen klantgegevens uit de vaste versie.
	 *
	 * @param array $c           Inhoud.
	 * @param bool  $interactive Keuzes aanklikbaar.
	 * @param array $sel         option, extras (vooraf geselecteerd).
	 * @return string
	 */
	public static function content_html( array $c, $interactive, array $sel = array() ) {
		$opts = Quotes::options( $c );
		$dis  = $interactive ? '' : ' disabled';
		$h    = '';
		if ( '' !== trim( (string) ( $c['intro'] ?? '' ) ) ) {
			$h .= '<div class="zfq-intro">' . wpautop( esc_html( $c['intro'] ) ) . '</div>';
		}
		$note = '<p class="zfq-note">' . esc_html__( 'Amounts per line excl. VAT.', 'zeplanix-flow' ) . '</p>';
		if ( ! empty( $c['lines'] ) ) {
			$h .= '<section class="zfq-block"><h3>' . esc_html( $c['packages'] ? __( 'Included in every option', 'zeplanix-flow' ) : __( 'Description of the work', 'zeplanix-flow' ) ) . '</h3>' . $note . self::lines_html( $c['lines'] ) . '</section>';
		}
		if ( ! empty( $c['packages'] ) ) {
			$h .= '<fieldset class="zfq-block zfq-options"><legend><h3>' . esc_html( count( $c['packages'] ) > 1 ? __( 'Choose your option', 'zeplanix-flow' ) : __( 'Your option', 'zeplanix-flow' ) ) . '</h3></legend>';
			foreach ( $c['packages'] as $i => $p ) {
				$on = ( $sel['option'] ?? '' ) === $p['key'];
				$h .= '<label class="zfq-opt' . ( $on ? ' is-on' : '' ) . '"><input type="radio" name="option" value="' . esc_attr( $p['key'] ) . '"' . checked( $on, true, false ) . $dis . '>'
					. '<span class="zfq-opt-h"><b>' . esc_html( $p['name'] ) . '</b><span class="zfq-price">' . esc_html( Quotes::money( $opts[ $i ]['totals']['incl'] ) ) . ' <small>' . esc_html__( 'incl. VAT', 'zeplanix-flow' ) . '</small></span></span>';
				if ( '' !== trim( (string) $p['desc'] ) ) {
					$h .= '<span class="zfq-opt-d">' . nl2br( esc_html( $p['desc'] ) ) . '</span>';
				}
				if ( $p['lines'] ) {
					$h .= self::lines_html( $p['lines'] );
				}
				$h .= '</label>';
			}
			$h .= '</fieldset>';
		}
		if ( ! empty( $c['extras'] ) ) {
			$h .= '<fieldset class="zfq-block zfq-extras"><legend><h3>' . esc_html__( 'Optional extras', 'zeplanix-flow' ) . '</h3></legend>' . $note;
			foreach ( $c['extras'] as $x ) {
				$on = in_array( $x['key'], (array) ( $sel['extras'] ?? array() ), true );
				$h .= '<label class="zfq-x' . ( $on ? ' is-on' : '' ) . '"><input type="checkbox" name="extras[]" value="' . esc_attr( $x['key'] ) . '"' . checked( $on, true, false ) . $dis . '>'
					. '<span class="zfq-d">' . nl2br( esc_html( $x['desc'] ) ) . '<small>' . esc_html( Quotes::qty_label( $x['qty'] ) . ' ' . Quotes::unit_label( $x['unit'] ) . ' × ' . Quotes::money( (int) $x['price'] ) . ' · ' . sprintf( /* translators: %d: VAT rate */ __( 'VAT %d%%', 'zeplanix-flow' ), (int) $x['vat'] ) ) . '</small></span>'
					. '<span class="zfq-a">+ ' . esc_html( Quotes::money( (int) $x['total'] ) ) . '</span></label>';
			}
			$h .= '</fieldset>';
		}
		return $h;
	}

	/** JSON-fout. */
	private static function fail( \WP_Error $e ) {
		$d = (array) $e->get_error_data();
		wp_send_json_error(
			array(
				'code'    => $e->get_error_code(),
				'message' => $e->get_error_message(),
				'fields'  => $d['fields'] ?? array(),
			),
			(int) ( $d['status'] ?? 400 )
		);
	}

	/** Akkoord of weigering (token + nonce + snelheidsgrens). */
	public static function ajax_decide() {
		if ( ! isset( $_POST['_zfnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_zfnonce'] ) ), self::NONCE ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Please reload the page.', 'zeplanix-flow' ) ), 403 );
		}
		$p = \Zeplanix\Flow\Core\Req::post(); // Na de nonce; Quotes::decide schoont elk veld op.
		if ( ! Requests::rate_ok( 'quote', 20 ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) ), 429 );
		}
		$do  = 'decline' === ( $p['do'] ?? '' ) ? 'declined' : 'accepted';
		$res = Quotes::decide( (string) ( $p['t'] ?? '' ), absint( $p['v'] ?? 0 ), $do, is_array( $p ) ? $p : array() );
		if ( is_wp_error( $res ) ) {
			self::fail( $res );
		}
		wp_send_json_success( array( 'reload' => true, 'repeated' => $res['repeated'] ) );
	}

	/** Pdf voor de klant. */
	public static function serve_pdf() {
		$token = Router::get( Router::KEY ); // Via de router (query-var); het token is het bewijs.
		$ver   = absint( Router::get( Router::VER ) );
		if ( ! Requests::rate_ok( 'quote_pdf', 40 ) ) {
			wp_die( esc_html__( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ), '', array( 'response' => 429 ) );
		}
		$q = Quotes::by_token( $token );
		if ( ! $q || $ver < 1 || $ver > (int) $q['current_version'] ) {
			wp_die( esc_html__( 'This link is no longer valid.', 'zeplanix-flow' ), '', array( 'response' => 404 ) );
		}
		$bytes = Quotes::document_bytes( (int) $q['id'], $ver );
		if ( is_wp_error( $bytes ) ) {
			wp_die( esc_html__( 'This quote cannot be shown. Please contact us.', 'zeplanix-flow' ), '', array( 'response' => 404 ) );
		}
		Quotes::stream_pdf( $bytes, $q['number'] . '-v' . $ver . '.pdf' );
	}

	/** Eenvoudige eigen pagina als de pagina "Offerte" ontbreekt. */
	public static function standalone() {
		$token = Router::get( Router::KEY ); // Via de router (query-var); het token is het bewijs.
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html ' . get_language_attributes() . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress-functie.
		echo '<title>' . esc_html( (string) Util::setting( 'company' ) ) . '</title>';
		Standalone::styles( array( 'front', 'quote' ) );
		echo '</head><body class="zfq-standalone"><main>' . self::html( $token ) . '</main>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- in html() ontsnapt.
		Standalone::scripts( array( 'quote' ) );
		echo '</body></html>';
		exit;
	}

	/**
	 * "Afspraak plannen" vanuit een aanvaarde offerte: op de gewone boekingspagina de plansleutel meegeven
	 * (de boeking komt in hetzelfde dossier) en, voor een ingelogde planner, de klantgegevens invullen.
	 */
	public static function plan_prefill() {
		$key = Qv::get( Qv::PLAN );
		if ( '' === $key ) {
			return;
		}
		$q = Quotes::check_plan_key( $key );
		if ( ! $q ) {
			return;
		}
		$data = array( 'plan' => $key );
		if ( is_user_logged_in() && Access::can_plan() ) { // Persoonsgegevens alleen voor wie ze al mag zien.
			$d = Dossiers::get( (int) $q['dossier_id'] );
			if ( $d ) {
				$data['fill'] = array(
					'first_name' => (string) $d['first_name'],
					'last_name'  => (string) $d['last_name'],
					'email'      => (string) $d['email'],
					'phone'      => (string) $d['phone'],
					'street'     => (string) $d['street'],
					'postcode'   => (string) $d['postcode'],
					'city'       => (string) $d['city'],
				);
				/* translators: 1: file number, 2: quote number */
				$data['notice'] = sprintf( __( 'Planning for file %1$s (quote %2$s). The appointment is added to this file.', 'zeplanix-flow' ), $d['number'], $q['number'] );
			}
		}
		// 0.15.1: geen inline script met data; bestand + wp_localize_script, na booking.js als die op de pagina staat.
		$deps = wp_script_is( 'zeplanix-flow-booking', 'enqueued' ) ? array( 'zeplanix-flow-booking' ) : array();
		wp_enqueue_script( 'zeplanix-flow-plan', ZEPLANIX_FLOW_URL . 'assets/plan-prefill.js', $deps, ZEPLANIX_FLOW_VERSION, true );
		wp_localize_script( 'zeplanix-flow-plan', 'zeplanixFlowPlan', $data );
	}
}
