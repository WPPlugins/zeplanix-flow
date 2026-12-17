<?php
/**
 * Aanvraagformulier op de website: shortcode [zeplanix_flow_request].
 *
 * Werkt zonder JavaScript (gewone POST + terugkeer met een code); met JavaScript zonder herladen,
 * met foto-voorbeelden, één klik = één aanvraag (vaste sleutel per formulier) en duidelijke foutmeldingen per veld.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Front;

use Zeplanix\Flow\Core\Kses;
use Zeplanix\Flow\Core\Qv;
use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Domain\Requests;

defined( 'ABSPATH' ) || exit;

/**
 * Formulier.
 */
final class RequestForm {

	/** Registreert de shortcode en assets. */
	public static function init() {
		add_shortcode( 'zeplanix_flow_request', array( __CLASS__, 'sc_request' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	/** Assets registreren (pas laden als het formulier op de pagina staat). */
	public static function register_assets() {
		wp_register_style( 'zeplanix-flow-front', ZEPLANIX_FLOW_URL . 'assets/front.css', array(), ZEPLANIX_FLOW_VERSION );
		wp_register_script( 'zeplanix-flow-front', ZEPLANIX_FLOW_URL . 'assets/front.js', array(), ZEPLANIX_FLOW_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
	}

	/**
	 * Shortcode: de HTML gaat als laatste stap door wp_kses met de vaste allowlist van Flow (0.15.1, WordPress.org).
	 * render() blijft voor tests en interne aanroepen.
	 *
	 * @param array|string $atts Attributen van de shortcode.
	 * @return string
	 */
	public static function sc_request( $atts = array() ) {
		return Kses::clean( self::render( is_array( $atts ) ? $atts : array() ) );
	}

	/**
	 * HTML van het formulier.
	 *
	 * @param array $atts sector, title.
	 * @return string
	 */
	public static function render( $atts = array() ) {
		$atts = shortcode_atts(
			array(
				'sector' => '',
				'title'  => __( 'Tell us what you need', 'zeplanix-flow' ),
			),
			$atts,
			'zeplanix_flow_request'
		);
		if ( ! wp_style_is( 'zeplanix-flow-front', 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_style( 'zeplanix-flow-front' );
		wp_enqueue_script( 'zeplanix-flow-front' );
		wp_localize_script(
			'zeplanix-flow-front',
			'zeplanixFlowForm',
			array(
				'tokenUrl' => admin_url( 'admin-ajax.php?action=zeplanix_flow_form_token' ),
				'maxFiles' => (int) Util::setting( 'max_files' ),
				'maxMb'    => (int) Util::setting( 'max_mb' ),
				'i18n'     => array(
					'sending'  => __( 'Sending…', 'zeplanix-flow' ),
					/* translators: %d: maximum number of files */
					'tooMany'  => __( 'You can add at most %d files.', 'zeplanix-flow' ),
					/* translators: %d: maximum size in MB */
					'tooBig'   => __( 'Each file can be at most %d MB.', 'zeplanix-flow' ),
					'failed'   => __( 'Your request could not be sent. Please try again.', 'zeplanix-flow' ),
					'remove'   => __( 'Remove', 'zeplanix-flow' ),
				),
			)
		);

		$status = sanitize_key( Qv::get( Qv::SENT ) ); // Geregistreerde query-vars na het versturen (alleen tonen).
		$number = Qv::get( Qv::NUMBER );
		$idem   = wp_generate_uuid4();

		ob_start();
		?>
		<div class="zf" id="zeplanix-flow-request">
			<div class="zf-done" role="status" tabindex="-1" <?php echo 'ok' === $status ? '' : 'hidden'; ?>>
				<span class="zf-check" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'Thank you, we received your request.', 'zeplanix-flow' ); ?></h3>
				<p><?php esc_html_e( 'You will receive a confirmation by email. We will get back to you as soon as possible.', 'zeplanix-flow' ); ?></p>
				<p class="zf-ref"><?php esc_html_e( 'Your reference:', 'zeplanix-flow' ); ?> <strong data-zf-number><?php echo esc_html( preg_replace( '/[^A-Z0-9-]/', '', $number ) ); ?></strong></p>
			</div>
			<form class="zf-form" method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" novalidate <?php echo 'ok' === $status ? 'hidden' : ''; ?>>
				<h3 class="zf-title"><?php echo esc_html( $atts['title'] ); ?></h3>
				<?php if ( $status && 'ok' !== $status ) : ?>
					<p class="zf-alert" role="alert"><?php esc_html_e( 'Your request could not be sent. Please check the fields and try again.', 'zeplanix-flow' ); ?></p>
				<?php else : ?>
					<p class="zf-alert" role="alert" hidden></p>
				<?php endif; ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( Requests::ACTION ); ?>">
				<input type="hidden" name="_zfnonce" value="<?php echo esc_attr( wp_create_nonce( Requests::ACTION ) ); ?>">
				<input type="hidden" name="zf_t" value="<?php echo esc_attr( Requests::time_token() ); ?>">
				<input type="hidden" name="zf_idem" value="<?php echo esc_attr( $idem ); ?>">
				<input type="hidden" name="sector" value="<?php echo esc_attr( sanitize_key( $atts['sector'] ) ); ?>">
				<div class="zf-hp" aria-hidden="true"><label><?php esc_html_e( 'Website', 'zeplanix-flow' ); ?><input type="text" name="zf_website" tabindex="-1" autocomplete="off"></label></div>

				<div class="zf-grid">
					<?php
					self::field( 'first_name', __( 'First name', 'zeplanix-flow' ), 'text', 'given-name', true );
					self::field( 'last_name', __( 'Last name', 'zeplanix-flow' ), 'text', 'family-name' );
					self::field( 'email', __( 'Email', 'zeplanix-flow' ), 'email', 'email', true );
					self::field( 'phone', __( 'Phone', 'zeplanix-flow' ), 'tel', 'tel' );
					self::field( 'company', __( 'Company (optional)', 'zeplanix-flow' ), 'text', 'organization' );
					self::field( 'street', __( 'Street and number', 'zeplanix-flow' ), 'text', 'street-address' );
					self::field( 'postcode', __( 'Postcode', 'zeplanix-flow' ), 'text', 'postal-code' );
					self::field( 'city', __( 'City', 'zeplanix-flow' ), 'text', 'address-level2' );
					?>
				</div>
				<label class="zf-f zf-full" data-zf-field="message">
					<span><?php esc_html_e( 'What can we do for you?', 'zeplanix-flow' ); ?> <em aria-hidden="true">*</em></span>
					<textarea name="message" rows="5" required></textarea>
					<small class="zf-err" hidden></small>
				</label>
				<div class="zf-f zf-full zf-drop" data-zf-field="files">
					<span><?php esc_html_e( 'Photos or documents (optional)', 'zeplanix-flow' ); ?></span>
					<label class="zf-drop-zone">
						<input type="file" name="zf_files[]" accept="image/jpeg,image/png,image/webp,application/pdf" multiple>
						<strong><?php esc_html_e( 'Add photos', 'zeplanix-flow' ); ?></strong>
						<small>
						<?php
						/* translators: 1: number of files, 2: size in MB */
						echo esc_html( sprintf( __( 'Up to %1$d files, %2$d MB each. JPG, PNG, WEBP or PDF.', 'zeplanix-flow' ), (int) Util::setting( 'max_files' ), (int) Util::setting( 'max_mb' ) ) );
						?>
						</small>
					</label>
					<ul class="zf-thumbs" aria-live="polite"></ul>
					<small class="zf-err" hidden></small>
				</div>
				<label class="zf-check-row" data-zf-field="consent">
					<input type="checkbox" name="consent" value="1" required>
					<span><?php esc_html_e( 'I agree that my details are used to handle this request.', 'zeplanix-flow' ); ?></span>
					<small class="zf-err" hidden></small>
				</label>
				<button class="zf-btn" type="submit"><?php esc_html_e( 'Send request', 'zeplanix-flow' ); ?></button>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/** Eén invoerveld. */
	private static function field( $name, $label, $type, $autocomplete, $required = false ) {
		?>
		<label class="zf-f" data-zf-field="<?php echo esc_attr( $name ); ?>">
			<span><?php echo esc_html( $label ); ?><?php echo $required ? ' <em aria-hidden="true">*</em>' : ''; ?></span>
			<input type="<?php echo esc_attr( $type ); ?>" name="<?php echo esc_attr( $name ); ?>" autocomplete="<?php echo esc_attr( $autocomplete ); ?>" <?php echo $required ? 'required' : ''; ?>>
			<small class="zf-err" hidden></small>
		</label>
		<?php
	}
}
