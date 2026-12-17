<?php
/**
 * Klantzijde van boeken: [zeplanix_flow_booking], [zeplanix_flow_manage] (Mijn afspraak) en [zeplanix_flow_checkin].
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Front;

use Zeplanix\Flow\Core\Kses;
use Zeplanix\Flow\Core\Qv;
use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Domain\Booking;
use Zeplanix\Flow\Domain\Catalog;
use Zeplanix\Flow\Domain\Notify;
use Zeplanix\Flow\Domain\Payments;
use Zeplanix\Flow\Domain\Requests;
use Zeplanix\Flow\Domain\Staff;
use Zeplanix\Flow\Domain\Waitlist;

defined( 'ABSPATH' ) || exit;

/**
 * Boekingsformulier en klantpagina's.
 */
final class BookingForm {

	const NONCE = 'zeplanix_flow_booking';

	/** Haken. */
	public static function init() {
		add_shortcode( 'zeplanix_flow_booking', array( __CLASS__, 'sc_booking' ) );
		add_shortcode( 'zeplanix_flow_manage', array( __CLASS__, 'sc_manage' ) );
		add_shortcode( 'zeplanix_flow_checkin', array( __CLASS__, 'sc_checkin' ) );
		foreach ( array( 'slots', 'book', 'manage', 'checkin', 'btoken', 'waitlist' ) as $a ) {
			add_action( 'wp_ajax_zeplanix_flow_' . $a, array( __CLASS__, 'ajax_' . $a ) );
			add_action( 'wp_ajax_nopriv_zeplanix_flow_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
		add_action( 'send_headers', array( __CLASS__, 'headers' ) );
	}

	/**
	 * Klantlinks niet doorgeven aan andere sites en niet in een cache.
	 *
	 * @param \WP $wp Aanvraag (query-vars al ontleed).
	 */
	public static function headers( $wp = null ) {
		if ( '' !== Qv::from_wp( $wp, Qv::BOOKING ) || '' !== Qv::from_wp( $wp, Qv::WAIT ) ) {
			header( 'Referrer-Policy: no-referrer' );
			nocache_headers();
		}
	}

	/** Script en stijl. */
	private static function assets( array $data ) {
		wp_enqueue_style( 'zeplanix-flow-front', ZEPLANIX_FLOW_URL . 'assets/front.css', array(), ZEPLANIX_FLOW_VERSION );
		wp_enqueue_script( 'zeplanix-flow-booking', ZEPLANIX_FLOW_URL . 'assets/booking.js', array(), ZEPLANIX_FLOW_VERSION, true );
		wp_localize_script(
			'zeplanix-flow-booking',
			'zeplanixFlowBooking',
			array_merge(
				array(
					'ajax'   => admin_url( 'admin-ajax.php' ),
					'locale' => str_replace( '_', '-', determine_locale() ),
					'i18n'   => self::i18n(),
				),
				$data
			)
		);
	}

	/** Teksten voor het script. */
	private static function i18n() {
		return array(
			'any'        => __( 'No preference', 'zeplanix-flow' ),
			'choose'     => __( 'Choose', 'zeplanix-flow' ),
			'noSlots'    => __( 'No free times on this day.', 'zeplanix-flow' ),
			'loading'    => __( 'Loading free times…', 'zeplanix-flow' ),
			'sending'    => __( 'One moment…', 'zeplanix-flow' ),
			'failed'     => __( 'Something went wrong. Please try again.', 'zeplanix-flow' ),
			'earlier'    => __( 'Earlier', 'zeplanix-flow' ),
			'later'      => __( 'Later', 'zeplanix-flow' ),
			'confirmCxl' => __( 'Do you really want to cancel this appointment?', 'zeplanix-flow' ),
			/* translators: %s: new day and time */
			'confirmMove' => __( 'Move your appointment to %s?', 'zeplanix-flow' ),
			'minutes'    => __( 'min', 'zeplanix-flow' ),
			'onsite'     => __( 'At my place', 'zeplanix-flow' ),
			'atShop'     => __( 'At your place', 'zeplanix-flow' ),
			'full'       => __( 'Full', 'zeplanix-flow' ),
			'fullDay'    => __( 'This day is fully booked.', 'zeplanix-flow' ),
			'joinWait'   => __( 'Join the waitlist', 'zeplanix-flow' ),
			/* translators: %d: free places */
			'left'       => __( '%d left', 'zeplanix-flow' ),
			'perPerson'  => __( 'per person', 'zeplanix-flow' ),
			/* translators: %d: persons */
			'persons'    => __( '%d persons', 'zeplanix-flow' ),
			'parts'      => array(
				'any'       => __( 'Any time', 'zeplanix-flow' ),
				'morning'   => __( 'Morning', 'zeplanix-flow' ),
				'afternoon' => __( 'Afternoon', 'zeplanix-flow' ),
				'evening'   => __( 'Evening', 'zeplanix-flow' ),
			),
		);
	}

	/** Diensten voor het formulier (alleen wat de klant mag zien). */
	private static function services( $only = 0 ) {
		$out = array();
		foreach ( Catalog::all( true ) as $it ) {
			if ( $only && (int) $it['id'] !== (int) $only ) {
				continue;
			}
			$staff = array_map(
				static function ( $m ) {
					return array( 'id' => (int) $m['id'], 'name' => $m['name'], 'role' => $m['role_label'] );
				},
				Staff::for_item( (int) $it['id'] )
			);
			if ( ! $staff ) {
				continue;
			}
			$due   = Payments::available() ? Catalog::due_now( $it, (int) $it['price_cents'] ) : 0;
			$out[] = array(
				'id'       => (int) $it['id'],
				'name'     => $it['name'],
				'desc'     => $it['description'],
				'category' => $it['category'],
				'duration' => (int) $it['duration'],
				'price'    => (int) $it['price_cents'] > 0 ? Catalog::money( (int) $it['price_cents'] ) : '',
				/* translators: %s: amount */
				'pay'      => $due <= 0 ? '' : ( $due >= (int) $it['price_cents'] ? __( 'Paid when booking', 'zeplanix-flow' ) : sprintf( __( 'Deposit %s when booking', 'zeplanix-flow' ), Catalog::money( $due ) ) ),
				'image'    => $it['image_id'] ? (string) wp_get_attachment_image_url( (int) $it['image_id'], 'medium_large' ) : '',
				'where'    => $it['location_mode'],
				'staff'    => $staff,
				'group'    => Booking::is_group( $it ),
				'maxParty' => Booking::max_party( $it ),
				'perPerson' => Booking::is_group( $it ) && (int) $it['price_cents'] > 0,
			);
		}
		return $out;
	}

	/**
	 * Shortcode: de HTML gaat als laatste stap door wp_kses met de vaste allowlist van Flow (0.15.1, WordPress.org).
	 * render() blijft voor tests en interne aanroepen.
	 *
	 * @param array|string $atts Attributen van de shortcode.
	 * @return string
	 */
	public static function sc_booking( $atts = array() ) {
		return Kses::clean( self::render( is_array( $atts ) ? $atts : array() ) );
	}

	/** Shortcode "boeking beheren" (zie sc_booking). */
	public static function sc_manage() {
		return Kses::clean( self::render_manage() );
	}

	/** Shortcode "aanmelden bij aankomst" (zie sc_booking). */
	public static function sc_checkin() {
		return Kses::clean( self::render_checkin() );
	}

	/**
	 * Boekingsformulier.
	 *
	 * @param array $atts service (id), title, style.
	 * @return string
	 */
	public static function render( $atts = array() ) {
		$atts     = shortcode_atts(
			array(
				'service' => 0,
				'title'   => __( 'Book an appointment', 'zeplanix-flow' ),
				'style'   => '',
			),
			$atts,
			'zeplanix_flow_booking'
		);
		$services = self::services( (int) $atts['service'] );
		if ( ! $services ) {
			return '<div class="zf"><p class="zf-alert">' . esc_html__( 'Online booking is not available at the moment.', 'zeplanix-flow' ) . '</p></div>';
		}
		$locations = array_map(
			static function ( $l ) {
				return array( 'id' => (int) $l['id'], 'name' => $l['name'], 'address' => trim( $l['street'] . ', ' . $l['postcode'] . ' ' . $l['city'], ' ,' ) );
			},
			Staff::locations()
		);
		self::assets( array() );
		$data = array(
			'services'  => $services,
			'locations' => $locations,
			'today'     => wp_date( 'Y-m-d' ),
			'horizon'   => (int) Util::setting( 'horizon_days' ),
			'idem'      => wp_generate_uuid4(),
			'waitlist'  => Waitlist::enabled(),
		);
		// M8: planlink van een onderhoudsreeks: dienst vooraf gekozen, afspraak gekoppeld aan de reeks.
		$mkey = Qv::get( Qv::SERIES ); // Geregistreerde query-var (de plansleutel is het bewijs, wordt hieronder nagekeken).
		if ( '' !== $mkey ) {
			$ser = \Zeplanix\Flow\Domain\Series::check_plan_key( $mkey );
			$svc = $ser ? array_values( array_filter( $services, static function ( $x ) use ( $ser ) { return (int) $x['id'] === (int) $ser['item_id']; } ) ) : array();
			if ( $svc ) {
				$data['pick']   = (int) $ser['item_id'];
				$data['series'] = $mkey;
				/* translators: %s: service */
				$data['notice'] = sprintf( __( 'Choose a time for your maintenance: %s.', 'zeplanix-flow' ), $svc[0]['name'] );
			} else {
				$data['notice'] = __( 'This planning link is no longer valid. You can still choose a free time below.', 'zeplanix-flow' );
			}
		}
		// E18: planlink van een aanvaarde offerte: de dienst uit de ondertekende keuze vooraf gekozen (terug kan altijd).
		$pkey = Qv::get( Qv::PLAN );
		if ( '' !== $pkey && empty( $data['pick'] ) ) {
			$pq  = \Zeplanix\Flow\Domain\Quotes::check_plan_key( $pkey );
			$pid = $pq ? \Zeplanix\Flow\Domain\Quotes::plan_item( $pq, wp_list_pluck( $services, 'id' ) ) : 0;
			if ( $pid ) {
				$data['pick'] = $pid;
			}
		}
		// Link uit een wachtlijstmail: aanbod openen of afmelden.
		$wtok = Qv::get( Qv::WAIT );
		if ( $wtok ) {
			$w = Waitlist::by_token( $wtok );
			if ( ! $w ) {
				$data['notice'] = __( 'This waitlist link is no longer valid.', 'zeplanix-flow' );
			} elseif ( Qv::has( Qv::STOP ) ) {
				$data['stop'] = $wtok; // Alle wachtlijstberichten voor dit e-mailadres stoppen (met bevestigingsknop).
			} elseif ( Qv::has( Qv::LEAVE ) ) {
				$data['leave'] = in_array( $w['status'], array( 'waiting', 'offered' ), true ) ? $wtok : '';
				if ( ! $data['leave'] ) {
					$data['notice'] = __( 'You are no longer on the waitlist.', 'zeplanix-flow' );
				}
			} elseif ( Waitlist::offer_open( $w ) && ( $held = $w['appointment_id'] ? Booking::get( (int) $w['appointment_id'] ) : null ) && 'held' === $held['status'] ) {
				// Aanbod met vastgehouden plaats: één knop bevestigt precies die afspraak.
				$due            = Payments::available() ? (int) $held['due_now_cents'] : 0;
				$data['accept'] = array(
					'token' => $wtok,
					'what'  => $w['item_name'] . ' · ' . Notify::when( $held ) . ( $held['staff_name'] ? ' · ' . $held['staff_name'] : '' ) . ( (int) $held['party_size'] > 1 ? ' · ' . sprintf( /* translators: %d: persons */ _n( '%d person', '%d persons', (int) $held['party_size'], 'zeplanix-flow' ), (int) $held['party_size'] ) : '' ),
					/* translators: %s: time */
					'until' => sprintf( __( 'We are holding this place for you until %s.', 'zeplanix-flow' ), wp_date( get_option( 'time_format' ), strtotime( $w['offer_until_gmt'] . ' UTC' ) ) ),
					/* translators: %s: amount */
					'pay'   => $due > 0 ? sprintf( __( 'You pay %s online when you confirm.', 'zeplanix-flow' ), Catalog::money( $due ) ) : '',
				);
			} elseif ( Waitlist::offer_open( $w ) ) {
				$data['offer'] = array(
					'item'  => (int) $w['item_id'],
					'staff' => (int) $w['staff_id'],
					'day'   => $w['day'],
					'party' => (int) $w['party'],
					/* translators: %s: time */
					'until' => sprintf( __( 'A place became free! This offer is reserved for you until %s.', 'zeplanix-flow' ), wp_date( get_option( 'time_format' ), strtotime( $w['offer_until_gmt'] . ' UTC' ) ) ),
				);
			} elseif ( 'booked' === $w['status'] ) {
				$data['notice'] = __( 'You already booked this place. Check your email for the confirmation.', 'zeplanix-flow' );
			} else {
				$data['notice'] = __( 'This offer has expired. You can still choose another free time below.', 'zeplanix-flow' );
			}
		}
		$style = sanitize_html_class( $atts['style'] );
		ob_start();
		?>
		<div class="zf zf-book<?php echo $style ? ' zf-style-' . esc_attr( $style ) : ''; ?>" data-zf-book="<?php echo esc_attr( wp_json_encode( $data ) ); ?>">
			<?php if ( '' !== trim( $atts['title'] ) && trim( $atts['title'] ) !== trim( (string) get_the_title() ) ) : // Geen dubbele titel als de pagina al zo heet. ?>
				<h2 class="zf-title"><?php echo esc_html( $atts['title'] ); ?></h2>
			<?php endif; ?>
			<ol class="zf-steps" aria-label="<?php esc_attr_e( 'Steps', 'zeplanix-flow' ); ?>">
				<li data-step="service"><?php esc_html_e( 'Service', 'zeplanix-flow' ); ?></li>
				<li data-step="time"><?php esc_html_e( 'Time', 'zeplanix-flow' ); ?></li>
				<li data-step="details"><?php esc_html_e( 'Your details', 'zeplanix-flow' ); ?></li>
			</ol>
			<p class="zf-alert zf-info" data-notice hidden></p>
			<section class="zf-pane" data-pane="accept" hidden>
				<h3><?php esc_html_e( 'A place is free for you', 'zeplanix-flow' ); ?></h3>
				<p class="zf-chosen"></p>
				<p class="zf-small" data-until></p>
				<p class="zf-pay-note" hidden></p>
				<p class="zf-alert" role="alert" hidden></p>
				<button type="button" class="zf-btn" data-accept><?php esc_html_e( 'Confirm this place', 'zeplanix-flow' ); ?></button>
				<button type="button" class="zf-btn zf-ghost" data-decline><?php esc_html_e( 'No thanks, give it to the next person', 'zeplanix-flow' ); ?></button>
			</section>
			<section class="zf-pane" data-pane="stop" hidden>
				<h3><?php esc_html_e( 'Stop all waitlist emails?', 'zeplanix-flow' ); ?></h3>
				<p><?php esc_html_e( 'You will no longer receive waitlist offers for any day or time. You can join a waitlist again later.', 'zeplanix-flow' ); ?></p>
				<p class="zf-alert" role="alert" hidden></p>
				<button type="button" class="zf-btn" data-stop><?php esc_html_e( 'Stop all waitlist emails', 'zeplanix-flow' ); ?></button>
			</section>
			<section class="zf-pane" data-pane="leave" hidden>
				<h3><?php esc_html_e( 'Leave the waitlist?', 'zeplanix-flow' ); ?></h3>
				<p class="zf-alert" role="alert" hidden></p>
				<button type="button" class="zf-btn" data-leave><?php esc_html_e( 'Remove me from the waitlist', 'zeplanix-flow' ); ?></button>
			</section>
			<section class="zf-pane" data-pane="wait" hidden>
				<button type="button" class="zf-back" data-back="time">← <?php esc_html_e( 'Back', 'zeplanix-flow' ); ?></button>
				<h3><?php esc_html_e( 'Join the waitlist', 'zeplanix-flow' ); ?></h3>
				<p class="zf-chosen"></p>
				<form class="zf-form" novalidate>
					<div class="zf-opt"><span class="zf-lbl"><?php esc_html_e( 'Which part of the day suits you?', 'zeplanix-flow' ); ?></span><div class="zf-chips" data-chips="part"></div></div>
					<div class="zf-grid">
						<?php self::field( 'first_name', __( 'First name', 'zeplanix-flow' ), 'text', 'given-name', true ); ?>
						<?php self::field( 'last_name', __( 'Last name', 'zeplanix-flow' ), 'text', 'family-name' ); ?>
						<?php self::field( 'email', __( 'Email', 'zeplanix-flow' ), 'email', 'email', true ); ?>
						<?php self::field( 'phone', __( 'Phone', 'zeplanix-flow' ), 'tel', 'tel', true ); ?>
					</div>
					<label class="zf-check-row" data-zf-field="resubscribe" hidden><input type="checkbox" name="resubscribe" value="1"><span><?php esc_html_e( 'Yes, I want to receive waitlist offers again.', 'zeplanix-flow' ); ?></span></label>
					<div class="zf-hp" aria-hidden="true"><label>Website<input type="text" name="zf_website" tabindex="-1" autocomplete="off"></label></div>
					<p class="zf-alert" role="alert" hidden></p>
					<button type="submit" class="zf-btn"><?php esc_html_e( 'Put me on the waitlist', 'zeplanix-flow' ); ?></button>
					<p class="zf-small"><?php esc_html_e( 'When a place becomes free, we hold it for you for a short time and email you a link to confirm it. The first person who fits gets the offer.', 'zeplanix-flow' ); ?></p>
					<p class="zf-small"><?php esc_html_e( 'You only get offers for this day and part of the day. Every email has a link to stop all waitlist emails.', 'zeplanix-flow' ); ?></p>
				</form>
			</section>
			<section class="zf-done" data-pane="waited" tabindex="-1" hidden>
				<span class="zf-check" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'You are on the waitlist', 'zeplanix-flow' ); ?></h3>
				<p class="zf-chosen"></p>
				<p><?php esc_html_e( 'We will email you as soon as a place becomes free.', 'zeplanix-flow' ); ?></p>
			</section>
			<section class="zf-pane" data-pane="service">
				<div class="zf-services" role="list"></div>
			</section>
			<section class="zf-pane" data-pane="time" hidden>
				<button type="button" class="zf-back" data-back="service">← <?php esc_html_e( 'Back', 'zeplanix-flow' ); ?></button>
				<p class="zf-chosen"></p>
				<div class="zf-opt" data-opt="staff" hidden><span class="zf-lbl"><?php esc_html_e( 'With whom?', 'zeplanix-flow' ); ?></span><div class="zf-chips" data-chips="staff"></div></div>
				<div class="zf-opt" data-opt="where" hidden><span class="zf-lbl"><?php esc_html_e( 'Where?', 'zeplanix-flow' ); ?></span><div class="zf-chips" data-chips="where"></div></div>
				<div class="zf-opt" data-opt="party" hidden><span class="zf-lbl"><?php esc_html_e( 'How many persons?', 'zeplanix-flow' ); ?></span>
					<div class="zf-stepper"><button type="button" class="zf-chip" data-party="-1" aria-label="<?php esc_attr_e( 'Fewer', 'zeplanix-flow' ); ?>">−</button><output class="zf-party" aria-live="polite">1</output><button type="button" class="zf-chip" data-party="1" aria-label="<?php esc_attr_e( 'More', 'zeplanix-flow' ); ?>">+</button></div></div>
				<div class="zf-days" role="group" aria-label="<?php esc_attr_e( 'Day', 'zeplanix-flow' ); ?>"></div>
				<div class="zf-slots" role="group" aria-live="polite"></div>
			</section>
			<section class="zf-pane" data-pane="details" hidden>
				<button type="button" class="zf-back" data-back="time">← <?php esc_html_e( 'Back', 'zeplanix-flow' ); ?></button>
				<p class="zf-chosen"></p>
				<form class="zf-form" novalidate>
					<div class="zf-grid">
						<?php self::field( 'first_name', __( 'First name', 'zeplanix-flow' ), 'text', 'given-name', true ); ?>
						<?php self::field( 'last_name', __( 'Last name', 'zeplanix-flow' ), 'text', 'family-name' ); ?>
						<?php self::field( 'email', __( 'Email', 'zeplanix-flow' ), 'email', 'email', true ); ?>
						<?php self::field( 'phone', __( 'Phone', 'zeplanix-flow' ), 'tel', 'tel', true ); ?>
					</div>
					<div class="zf-grid zf-addr" hidden>
						<?php self::field( 'street', __( 'Street and number', 'zeplanix-flow' ), 'text', 'street-address', true ); ?>
						<?php self::field( 'postcode', __( 'Postcode', 'zeplanix-flow' ), 'text', 'postal-code', true ); ?>
						<?php self::field( 'city', __( 'City', 'zeplanix-flow' ), 'text', 'address-level2', true ); ?>
					</div>
					<label class="zf-f" data-zf-field="note"><span><?php esc_html_e( 'Anything we should know? (optional)', 'zeplanix-flow' ); ?></span><textarea name="note" rows="3" maxlength="2000"></textarea><small class="zf-err" hidden></small></label>
					<div class="zf-hp" aria-hidden="true"><label>Website<input type="text" name="zf_website" tabindex="-1" autocomplete="off"></label></div>
					<p class="zf-pay-note" hidden></p>
					<p class="zf-alert" role="alert" hidden></p>
					<button type="submit" class="zf-btn"><?php esc_html_e( 'Confirm appointment', 'zeplanix-flow' ); ?></button>
					<p class="zf-small"><?php esc_html_e( 'We only use your details for this appointment.', 'zeplanix-flow' ); ?></p>
				</form>
			</section>
			<section class="zf-done" data-pane="done" tabindex="-1" hidden>
				<span class="zf-check" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'Your appointment is confirmed', 'zeplanix-flow' ); ?></h3>
				<p class="zf-chosen"></p>
				<p><?php esc_html_e( 'You will receive a confirmation by email with a link to change or cancel.', 'zeplanix-flow' ); ?></p>
				<p class="zf-ref"></p>
				<p><a class="zf-btn" data-manage href="#"><?php esc_html_e( 'View my appointment', 'zeplanix-flow' ); ?></a></p>
			</section>
			<noscript><p class="zf-alert"><?php esc_html_e( 'Please enable JavaScript to book online, or contact us.', 'zeplanix-flow' ); ?></p></noscript>
		</div>
		<?php
		return ob_get_clean();
	}

	/** Invoerveld. */
	private static function field( $name, $label, $type, $autocomplete, $required = false ) {
		?>
		<label class="zf-f" data-zf-field="<?php echo esc_attr( $name ); ?>">
			<span><?php echo esc_html( $label ); ?><?php echo $required ? ' <em aria-hidden="true">*</em>' : ''; ?></span>
			<input type="<?php echo esc_attr( $type ); ?>" name="<?php echo esc_attr( $name ); ?>" autocomplete="<?php echo esc_attr( $autocomplete ); ?>" <?php echo $required ? 'required' : ''; ?>>
			<small class="zf-err" hidden></small>
		</label>
		<?php
	}

	/** JSON-antwoord met foutvelden. */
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

	/** Verse nonce + tijdstempel (pagina's uit een cache). */
	public static function ajax_btoken() {
		wp_send_json_success(
			array(
				'nonce' => wp_create_nonce( self::NONCE ),
				't'     => Requests::time_token(),
			)
		);
	}

	/**
	 * Vrije momenten (POST met nonce; 0.15.1: geen $_GET). booking.js haalt de nonce vers op (btoken), ook op een pagina uit
	 * een cache; een verlopen nonce geeft code "nonce" en het script probeert één keer opnieuw met een verse.
	 */
	public static function ajax_slots() {
		if ( ! isset( $_POST['_zfnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_zfnonce'] ) ), self::NONCE ) ) {
			self::nonce_fail();
		}
		if ( ! Requests::rate_ok( 'slots', 120 ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) ), 429 );
		}
		$p     = \Zeplanix\Flow\Core\Req::post(); // Na de nonce; elk veld hieronder opgeschoond.
		$item  = absint( $p['item'] ?? 0 );
		$staff = absint( $p['staff'] ?? 0 );
		$from  = sanitize_text_field( (string) ( $p['from'] ?? '' ) );
		$d     = \DateTimeImmutable::createFromFormat( '!Y-m-d', $from, wp_timezone() );
		if ( ! $d ) {
			wp_send_json_error( array( 'message' => 'from' ), 400 );
		}
		$token = sanitize_text_field( (string) ( $p['t'] ?? '' ) );
		if ( $token ) { // Verzetten: eigen afspraak telt niet als bezet en dezelfde dienst geldt.
			$a = Booking::by_token( $token );
			if ( ! $a || ! Booking::customer_can_change( $a ) ) {
				wp_send_json_error( array( 'message' => 'token' ), 403 );
			}
			$item = (int) $a['item_id'];
		}
		$party  = max( 1, absint( $p['party'] ?? 1 ) );
		$where  = sanitize_key( (string) ( $p['where'] ?? '' ) );
		$onsite = '' === $where ? null : 'onsite' === $where; // Reistijd telt alleen bij afspraken op locatie.
		if ( $token ) {
			$party  = max( 1, (int) ( $a['party_size'] ?? 1 ) );
			$onsite = ! empty( $a['address_id'] );
		}
		$to  = $d->modify( '+13 days' )->format( 'Y-m-d' );
		$res = Booking::slots( $item, $staff, $d->format( 'Y-m-d' ), $to, $party, $onsite );
		if ( is_wp_error( $res ) ) {
			self::fail( $res );
		}
		// Volle werkdagen (voor de wachtlijst); niet bij verzetten.
		$full = ( ! $token && Waitlist::enabled() ) ? Booking::full_days( $item, $staff, $d->format( 'Y-m-d' ), $to, $res ) : array();
		wp_send_json_success( array( 'days' => $res, 'full' => $full ) );
	}

	/** Boeken. */
	public static function ajax_book() {
		if ( ! isset( $_POST['_zfnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_zfnonce'] ) ), self::NONCE ) ) { // 0.15.1: nonce eerst en apart (checklist #1, #2), dan pas de velden.
			self::nonce_fail();
		}
		$p = \Zeplanix\Flow\Core\Req::post();
		if ( ! empty( $p['zf_website'] ) || ! Requests::time_ok( $p['zf_t'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Please reload the page.', 'zeplanix-flow' ) ), 403 );
		}
		if ( ! Requests::rate_ok( 'book', 8 ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) ), 429 );
		}
		$res = Booking::book( is_array( $p ) ? $p : array() );
		if ( is_wp_error( $res ) ) {
			self::fail( $res );
		}
		$out = array(
			'status' => $res['status'],
			'number' => $res['number'],
		);
		if ( $res['token'] ) {
			$out['manage'] = Notify::manage_url( $res['token'] );
			if ( 'pending_payment' === $res['status'] ) {
				$pay = Payments::start( $res['id'], $res['token'] );
				if ( is_wp_error( $pay ) ) {
					Booking::release( $res['id'] );
					self::fail( $pay );
				}
				$out['redirect'] = $pay;
			}
		}
		wp_send_json_success( $out );
	}

	/** Wachtlijst: inschrijven (nonce + tijdstempel) of afmelden (token is het bewijs). */
	public static function ajax_waitlist() {
		if ( ! isset( $_POST['_zfnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_zfnonce'] ) ), self::NONCE ) ) {
			self::nonce_fail();
		}
		$p  = \Zeplanix\Flow\Core\Req::post(); // Na de nonce.
		$do = sanitize_key( $p['do'] ?? '' );
		if ( 'leave' === $do ) {
			if ( ! Requests::rate_ok( 'wl_leave', 20 ) ) {
				wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) ), 429 );
			}
			$r = Waitlist::leave( (string) ( $p['t'] ?? '' ) );
			if ( is_wp_error( $r ) ) {
				self::fail( $r );
			}
			wp_send_json_success( array( 'message' => __( 'You have been removed from the waitlist.', 'zeplanix-flow' ) ) );
		}
		if ( 'stop' === $do ) {
			if ( ! Requests::rate_ok( 'wl_leave', 20 ) ) {
				wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) ), 429 );
			}
			$r = Waitlist::stop_all( (string) ( $p['t'] ?? '' ) );
			if ( is_wp_error( $r ) ) {
				self::fail( $r );
			}
			wp_send_json_success( array( 'message' => __( 'Done. You will not receive any more waitlist emails at this address.', 'zeplanix-flow' ) ) );
		}
		if ( 'accept' === $do ) {
			// Het token is het bewijs (zoals Mijn afspraak); dubbelklik veilig, Waitlist::accept is idempotent.
			if ( ! Requests::rate_ok( 'wl_accept', 20 ) ) {
				wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) ), 429 );
			}
			$r = Waitlist::accept( (string) ( $p['t'] ?? '' ) );
			if ( is_wp_error( $r ) ) {
				self::fail( $r );
			}
			$out = array( 'status' => $r['status'], 'manage' => $r['token'] ? Notify::manage_url( $r['token'] ) : '' );
			if ( 'pending_payment' === $r['status'] && ! $r['repeated'] && $r['token'] ) {
				$pay = Payments::start( (int) $r['id'], $r['token'] ); // Bestaande betaalroute, buiten de vergrendeling.
				if ( is_wp_error( $pay ) ) {
					Waitlist::undo_accept( (int) $r['id'] );
					self::fail( $pay );
				}
				$out['redirect'] = $pay;
			}
			wp_send_json_success( $out );
		}
		if ( ! empty( $p['zf_website'] ) || ! Requests::time_ok( $p['zf_t'] ?? '' ) ) { // Nonce al bovenaan (nonce_fail).
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Please reload the page.', 'zeplanix-flow' ) ), 403 );
		}
		if ( ! Requests::rate_ok( 'waitlist', 6 ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) ), 429 );
		}
		$r = Waitlist::join( is_array( $p ) ? $p : array() );
		if ( is_wp_error( $r ) ) {
			self::fail( $r );
		}
		wp_send_json_success( array( 'number' => $r['number'] ) );
	}

	/**
	 * Antwoord bij een verlopen of ontbrekende nonce (0.15.1). Elke AJAX-handler controleert de nonce zelf als eerste stap
	 * (in de functie zelf, zodat ook Plugin Check het ziet); booking.js haalt bij code "nonce" een verse en probeert opnieuw.
	 */
	private static function nonce_fail() {
		wp_send_json_error( array( 'code' => 'nonce', 'message' => __( 'Your session has expired. Please reload the page.', 'zeplanix-flow' ) ), 403 );
	}

	/** Acties op Mijn afspraak: annuleren, verzetten, aanmelden. Nonce eerst; het token is het bewijs voor de afspraak. */
	public static function ajax_manage() {
		if ( ! isset( $_POST['_zfnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_zfnonce'] ) ), self::NONCE ) ) {
			self::nonce_fail();
		}
		$p = \Zeplanix\Flow\Core\Req::post(); // Na de nonce; velden hieronder opgeschoond of nagekeken.
		if ( ! Requests::rate_ok( 'manage', 20 ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) ), 429 );
		}
		$a = Booking::by_token( (string) ( $p['t'] ?? '' ) );
		if ( ! $a ) {
			wp_send_json_error( array( 'message' => __( 'This link is no longer valid.', 'zeplanix-flow' ) ), 404 );
		}
		$do = sanitize_key( $p['do'] ?? '' );
		if ( 'cancel' === $do ) {
			$r = Booking::cancel( (int) $a['id'], 'client' );
		} elseif ( 'move' === $do ) {
			$r = Booking::reschedule( (int) $a['id'], (string) ( $p['start'] ?? '' ), 0, 'client' );
		} elseif ( 'checkin' === $do ) {
			$r = Booking::check_in( (int) $a['id'] );
		} else {
			$r = new \WP_Error( 'do', 'do' );
		}
		if ( is_wp_error( $r ) ) {
			self::fail( $r );
		}
		wp_send_json_success( array( 'reload' => true ) );
	}

	/** Aanmelden aan de balie (QR). */
	public static function ajax_checkin() {
		if ( ! isset( $_POST['_zfnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_zfnonce'] ) ), self::NONCE ) ) {
			self::nonce_fail();
		}
		$p = \Zeplanix\Flow\Core\Req::post();
		if ( ! empty( $p['zf_website'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Please reload the page.', 'zeplanix-flow' ) ), 403 );
		}
		if ( ! Requests::rate_ok( 'checkin', 10 ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes.', 'zeplanix-flow' ) ), 429 );
		}
		$r = Booking::check_in_by_contact( (string) ( $p['who'] ?? '' ) );
		if ( is_wp_error( $r ) ) {
			self::fail( $r );
		}
		wp_send_json_success(
			array(
				/* translators: %s: staff name or business (no customer name: this page is public) */
				'message' => sprintf( __( 'Welcome! %s knows you are here.', 'zeplanix-flow' ), $r['staff_name'] ? $r['staff_name'] : (string) Util::setting( 'company' ) ),
			)
		);
	}

	/** Mijn afspraak. */
	public static function render_manage() {
		$token = Qv::get( Qv::BOOKING ); // Geregistreerde query-var; het token is het bewijs (hieronder nagekeken).
		$a     = $token ? Booking::by_token( $token ) : null;
		if ( ! $a ) {
			return '<div class="zf"><p class="zf-alert">' . esc_html__( 'Open this page with the link from your confirmation email.', 'zeplanix-flow' ) . '</p></div>';
		}
		if ( Qv::has( Qv::PAID ) && 'pending_payment' === $a['status'] ) { // Terug van de betaalpagina: status zelf ophalen.
			Payments::sync_appointment( (int) $a['id'] );
			$a = Booking::get( (int) $a['id'] );
		}
		self::assets( array( 'token' => $token, 'item' => (int) $a['item_id'], 'today' => wp_date( 'Y-m-d' ) ) );
		$can   = Booking::customer_can_change( $a );
		$place = Notify::place( $a );
		$paid  = 0;
		foreach ( Payments::for_appointment( (int) $a['id'] ) as $p ) {
			$paid += 'paid' === $p['status'] ? (int) $p['amount_cents'] - (int) $p['refunded_cents'] : 0;
		}
		ob_start();
		?>
		<div class="zf zf-manage" data-zf-manage>
			<div class="zf-form">
				<p class="zf-badge zf-badge-<?php echo esc_attr( $a['status'] ); ?>"><?php echo esc_html( Booking::status_label( $a['status'] ) ); ?></p>
				<h2 class="zf-title"><?php echo esc_html( $a['item_name'] ); ?></h2>
				<dl class="zf-dl">
					<dt><?php esc_html_e( 'When', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( Notify::when( $a ) ); ?></dd>
					<dt><?php esc_html_e( 'With', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( (string) $a['staff_name'] ); ?></dd>
					<?php if ( $place ) : ?><dt><?php esc_html_e( 'Where', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( $place ); ?></dd><?php endif; ?>
					<dt><?php esc_html_e( 'Reference', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( $a['number'] ); ?></dd>
					<?php if ( (int) $a['total_cents'] > 0 ) : ?><dt><?php esc_html_e( 'Price', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( Catalog::money( (int) $a['total_cents'] ) ); ?><?php echo $paid > 0 ? ' · ' . esc_html( sprintf( /* translators: %s: amount */ __( '%s paid', 'zeplanix-flow' ), Catalog::money( $paid ) ) ) : ''; ?></dd><?php endif; ?>
				</dl>
				<?php if ( 'pending_payment' === $a['status'] ) : ?>
					<p class="zf-alert"><?php esc_html_e( 'We are waiting for confirmation of your payment. Refresh this page in a moment.', 'zeplanix-flow' ); ?></p>
				<?php endif; ?>
				<p class="zf-alert" role="alert" hidden></p>
				<div class="zf-actions">
					<?php if ( 'confirmed' === $a['status'] && Booking::check_in_open( $a ) && ! $a['checked_in_gmt'] && Util::setting( 'checkin' ) ) : ?>
						<button type="button" class="zf-btn zf-big" data-do="checkin"><?php esc_html_e( 'I have arrived', 'zeplanix-flow' ); ?></button>
					<?php elseif ( $a['checked_in_gmt'] ) : ?>
						<p class="zf-ok"><?php esc_html_e( 'You are checked in. We will be with you shortly.', 'zeplanix-flow' ); ?></p>
					<?php endif; ?>
					<?php if ( in_array( $a['status'], array( 'confirmed', 'needs_reschedule' ), true ) ) : ?>
						<a class="zf-btn zf-ghost" href="<?php echo esc_url( Notify::ics_url( $token ) ); ?>"><?php esc_html_e( 'Add to calendar', 'zeplanix-flow' ); ?></a>
					<?php endif; ?>
					<?php if ( $can ) : ?>
						<button type="button" class="zf-btn zf-ghost" data-do="move"><?php echo esc_html( 'needs_reschedule' === $a['status'] ? __( 'Choose a new time', 'zeplanix-flow' ) : __( 'Change time', 'zeplanix-flow' ) ); ?></button>
						<button type="button" class="zf-btn zf-ghost zf-danger" data-do="cancel"><?php esc_html_e( 'Cancel appointment', 'zeplanix-flow' ); ?></button>
					<?php elseif ( 'confirmed' === $a['status'] ) : ?>
						<p class="zf-small"><?php echo esc_html( sprintf( /* translators: %d: hours */ __( 'Changes are possible up to %d hours before the appointment. Please contact us.', 'zeplanix-flow' ), (int) Util::setting( 'cancel_hours' ) ) ); ?></p>
					<?php endif; ?>
				</div>
				<div class="zf-move" hidden>
					<div class="zf-days" role="group" aria-label="<?php esc_attr_e( 'Day', 'zeplanix-flow' ); ?>"></div>
					<div class="zf-slots" role="group" aria-live="polite"></div>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/** Aanmelden aan de balie (pagina achter de QR-code). */
	public static function render_checkin() {
		self::assets( array() );
		ob_start();
		?>
		<div class="zf zf-checkin" data-zf-checkin>
			<form class="zf-form" novalidate>
				<h2 class="zf-title"><?php esc_html_e( 'Welcome! Let us know you have arrived', 'zeplanix-flow' ); ?></h2>
				<label class="zf-f" data-zf-field="who"><span><?php esc_html_e( 'Email address or phone number of your booking', 'zeplanix-flow' ); ?></span><input type="text" name="who" autocomplete="email" required><small class="zf-err" hidden></small></label>
				<div class="zf-hp" aria-hidden="true"><label>Website<input type="text" name="zf_website" tabindex="-1" autocomplete="off"></label></div>
				<p class="zf-alert" role="alert" hidden></p>
				<button type="submit" class="zf-btn zf-big"><?php esc_html_e( 'I have arrived', 'zeplanix-flow' ); ?></button>
			</form>
			<div class="zf-done" tabindex="-1" hidden><span class="zf-check" aria-hidden="true"></span><h3></h3></div>
		</div>
		<?php
		return ob_get_clean();
	}
}
