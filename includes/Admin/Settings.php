<?php
/**
 * Huisstijlbalk (zelfde familie als One en Estate, eigen accent) en het instellingenscherm.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Core\Req;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Instellingen.
 */
final class Settings {

	const PAGE = 'zeplanix-flow-settings';

	/** Haken. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'in_admin_header', array( __CLASS__, 'bar' ) );
		add_action( 'admin_post_zeplanix_flow_settings', array( __CLASS__, 'save' ) );
	}

	/** Submenu. */
	public static function menu() {
		add_submenu_page( Dossiers::PAGE, __( 'Settings', 'zeplanix-flow' ), __( 'Settings', 'zeplanix-flow' ), 'zeplanix_flow_manage', self::PAGE, array( __CLASS__, 'page' ) );
	}

	/** Is dit een scherm van Flow? */
	public static function is_flow_screen() {
		$s = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $s && false !== strpos( (string) $s->id, 'zeplanix-flow' );
	}

	/** Zwarte balk met logo, pakket en versie bovenaan de eigen schermen. */
	public static function bar() {
		if ( ! self::is_flow_screen() ) {
			return;
		}
		$plan = apply_filters( 'zeplanix_flow/plan_label', __( 'Free', 'zeplanix-flow' ) );
		echo '<div class="zfa-bar"><img src="' . esc_url( ZEPLANIX_FLOW_URL . 'assets/brand/zeplanix-flow-logo-wit.svg' ) . '" alt="Zeplanix Flow" width="235" height="28">'
			. '<em>' . esc_html( $plan ) . '</em><small>v' . esc_html( ZEPLANIX_FLOW_VERSION ) . '</small></div>';
	}

	/** Instellingenscherm. */
	public static function page() {
		if ( ! current_user_can( 'zeplanix_flow_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ) );
		}
		$saved = Req::key( 'saved', '' ); // Alleen een statuscode, geen tekst.
		$s     = wp_parse_args( (array) get_option( Util::SETTINGS, array() ), Util::defaults() );
		?>
		<div class="wrap zfa">
			<header class="zfa-head"><h1><?php esc_html_e( 'Settings', 'zeplanix-flow' ); ?></h1></header>
			<?php if ( '1' === $saved ) : ?>
				<div class="zfa-note zfa-ok" role="status"><?php esc_html_e( 'Settings saved.', 'zeplanix-flow' ); ?></div>
			<?php endif; ?>
			<?php if ( '' !== Req::arg( 'zfe' ) ) : ?>
				<div class="zfa-note zfa-warn" role="alert"><?php echo esc_html( Req::arg( 'zfe' ) ); ?></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="zfa-form">
				<input type="hidden" name="action" value="zeplanix_flow_settings">
				<?php wp_nonce_field( 'zeplanix_flow_settings' ); ?>
				<section class="zfa-card">
					<h2><?php esc_html_e( 'Your business', 'zeplanix-flow' ); ?></h2>
					<label class="zfa-field"><span><?php esc_html_e( 'Business name in emails', 'zeplanix-flow' ); ?></span>
						<input type="text" name="company" value="<?php echo esc_attr( $s['company'] ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Send new requests to', 'zeplanix-flow' ); ?></span>
						<input type="email" name="notify_email" value="<?php echo esc_attr( $s['notify_email'] ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Country (for phone numbers)', 'zeplanix-flow' ); ?></span>
						<select name="country">
							<?php foreach ( array( 'BE' => 'België / Belgique', 'NL' => 'Nederland', 'FR' => 'France', 'DE' => 'Deutschland', 'LU' => 'Luxembourg', 'ES' => 'España' ) as $code => $name ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $s['country'], $code ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select></label>
				</section>
				<section class="zfa-card" id="zf-clientapp">
					<h2><?php esc_html_e( 'Customer page', 'zeplanix-flow' ); ?></h2>
					<p class="zfa-meta"><?php esc_html_e( 'Your customers open their customer page with the link from your emails and can put it on their home screen like an app: what is open, paying, documents, contact and your answers to frequent questions.', 'zeplanix-flow' ); ?></p>
					<label class="zfa-field"><span><?php esc_html_e( 'Phone number for customers (Call button)', 'zeplanix-flow' ); ?></span>
						<input type="tel" name="client_phone" value="<?php echo esc_attr( (string) $s['client_phone'] ); ?>" placeholder="+32 14 12 34 56"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Email address for customers (Email button)', 'zeplanix-flow' ); ?></span>
						<input type="email" name="client_email" value="<?php echo esc_attr( (string) $s['client_email'] ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Frequently asked questions', 'zeplanix-flow' ); ?></span>
						<textarea name="client_faq" rows="7" placeholder="<?php echo esc_attr__( 'How long does a maintenance take?', 'zeplanix-flow' ) . "\n" . esc_attr__( 'About an hour. We call you when we are on our way.', 'zeplanix-flow' ); ?>"><?php echo esc_textarea( (string) $s['client_faq'] ); ?></textarea></label>
					<p class="zfa-meta"><?php esc_html_e( 'Question on the first line, the answer below it, an empty line between two questions. At most 20.', 'zeplanix-flow' ); ?></p>
					<p class="zfa-meta" data-zf-appicon><?php echo esc_html( get_site_icon_url() ? __( 'Icon on the home screen: your site icon.', 'zeplanix-flow' ) : __( 'Icon on the home screen: the Zeplanix Flow icon. Set a site icon in Appearance › Customize › Site Identity to show your own logo.', 'zeplanix-flow' ) ); ?></p>
				</section>
				<section class="zfa-card">
					<h2><?php esc_html_e( 'Online booking', 'zeplanix-flow' ); ?></h2>
					<label class="zfa-field"><span><?php esc_html_e( 'Minimum notice before an appointment (minutes)', 'zeplanix-flow' ); ?></span>
						<input type="number" min="0" max="10080" name="lead_minutes" value="<?php echo esc_attr( (string) $s['lead_minutes'] ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Customers can book up to (days ahead)', 'zeplanix-flow' ); ?></span>
						<input type="number" min="1" max="730" name="horizon_days" value="<?php echo esc_attr( (string) $s['horizon_days'] ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Customers can change or cancel up to (hours before)', 'zeplanix-flow' ); ?></span>
						<input type="number" min="0" max="720" name="cancel_hours" value="<?php echo esc_attr( (string) $s['cancel_hours'] ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Reminders (hours before, separated by commas)', 'zeplanix-flow' ); ?></span>
						<input type="text" name="reminder_hours" value="<?php echo esc_attr( (string) $s['reminder_hours'] ); ?>" placeholder="24,2"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Service area for appointments on location (postcodes, ranges like 9000-9999 or prefixes like 90*; empty = everywhere)', 'zeplanix-flow' ); ?></span>
						<input type="text" name="service_postcodes" value="<?php echo esc_attr( (string) $s['service_postcodes'] ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Travel time between two appointments on location (minutes, 0 = off)', 'zeplanix-flow' ); ?></span>
						<input type="number" min="0" max="240" step="5" name="travel_minutes" value="<?php echo esc_attr( (string) (int) $s['travel_minutes'] ); ?>"></label>
					<p class="zfa-meta"><?php esc_html_e( 'Flow keeps this time free between two appointments at customers of the same team member. It is a fixed margin: real distances need a map service. You can set a different travel time per service.', 'zeplanix-flow' ); ?></p>
					<label class="zfa-check"><input type="checkbox" name="checkin" value="1" <?php checked( ! empty( $s['checkin'] ) ); ?>>
						<span><?php esc_html_e( 'Customers can tell you they have arrived (button in their link and QR page)', 'zeplanix-flow' ); ?></span></label>
					<label class="zfa-check"><input type="checkbox" name="waitlist" value="1" <?php checked( ! empty( $s['waitlist'] ) ); ?>>
						<span><?php esc_html_e( 'Waitlist: customers can join when a day is fully booked and get an offer as soon as a place becomes free', 'zeplanix-flow' ); ?></span></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Minutes a waitlist offer is reserved for one person before it goes to the next', 'zeplanix-flow' ); ?></span>
						<input type="number" min="10" max="1440" name="waitlist_offer_minutes" value="<?php echo esc_attr( (string) $s['waitlist_offer_minutes'] ); ?>"></label>
					<?php $fill = \Zeplanix\Flow\Domain\Waitlist::fill_recent( 30 ); ?>
					<p class="zfa-meta" data-zf-fill><?php echo esc_html( \Zeplanix\Flow\Domain\Waitlist::fill_text( $fill, __( 'Waitlist, last 30 days', 'zeplanix-flow' ) ) ); ?></p>
					<?php foreach ( array( 'page_booking' => __( 'Booking page', 'zeplanix-flow' ), 'page_manage' => __( 'My appointment page', 'zeplanix-flow' ), 'page_checkin' => __( 'Check-in page (for the QR code at your desk)', 'zeplanix-flow' ) ) as $key => $label ) : ?>
						<p class="zfa-meta"><?php echo esc_html( $label ); ?>: <?php echo ! empty( $s[ $key ] ) && get_post_status( (int) $s[ $key ] ) ? '<a href="' . esc_url( get_permalink( (int) $s[ $key ] ) ) . '">' . esc_html( get_permalink( (int) $s[ $key ] ) ) . '</a>' : esc_html__( 'not found', 'zeplanix-flow' ); ?></p>
					<?php endforeach; ?>
				</section>
				<section class="zfa-card">
					<h2><?php esc_html_e( 'Pay when booking (Mollie)', 'zeplanix-flow' ); ?> <span class="zfa-pill">Pro</span></h2>
					<?php if ( \Zeplanix\Flow\Plugin::pro() && class_exists( ProSettings::class ) ) : ?>
						<?php ProSettings::mollie( $s ); ?>
					<?php else : ?>
						<p class="zfa-meta"><?php esc_html_e( 'Available in Flow Pro: customers pay a deposit or the full amount when booking, with Bancontact, iDEAL or card.', 'zeplanix-flow' ); ?></p>
					<?php endif; ?>
				</section>
				<section class="zfa-card">
					<h2><?php esc_html_e( 'Work orders', 'zeplanix-flow' ); ?></h2>
					<?php $eur = static function ( $c ) { return (int) $c ? number_format_i18n( (int) $c / 100, 2 ) : ''; }; ?>
					<label class="zfa-field"><span><?php esc_html_e( 'Hourly rate for recorded hours, excl. VAT (empty = only record the time)', 'zeplanix-flow' ); ?></span>
						<input type="text" inputmode="decimal" name="hour_rate" value="<?php echo esc_attr( $eur( $s['hour_rate'] ) ); ?>" placeholder="0,00"></label>
					<p class="zfa-meta"><?php esc_html_e( 'Leave empty for jobs with a fixed price from the quote, so hours are not charged twice. The planner can still set a rate per line.', 'zeplanix-flow' ); ?></p>
					<label class="zfa-field"><span><?php esc_html_e( 'Internal cost per hour (only visible to the owner)', 'zeplanix-flow' ); ?></span>
						<input type="text" inputmode="decimal" name="hour_cost" value="<?php echo esc_attr( $eur( $s['hour_cost'] ) ); ?>" placeholder="0,00"></label>
				</section>
				<section class="zfa-card zfa-wide" id="zf-workspace">
					<h2><?php esc_html_e( 'Workspace on your website', 'zeplanix-flow' ); ?> <span class="zfa-pill">Pro</span></h2>
					<?php if ( \Zeplanix\Flow\Plugin::pro() && class_exists( ProSettings::class ) ) : ?>
						<?php ProSettings::workspace( $s ); ?>
					<?php else : ?>
						<p class="zfa-meta"><?php esc_html_e( 'Available in Flow Pro: your team logs in on your own website and handles today, the schedule and work orders on the phone, without WordPress.', 'zeplanix-flow' ); ?></p>
					<?php endif; ?>
				</section>
				<section class="zfa-card zfa-wide" id="zf-payments">
					<h2><?php esc_html_e( 'Payment requests', 'zeplanix-flow' ); ?></h2>
					<p class="zfa-meta"><?php esc_html_e( 'Customers can pay a payment request by bank transfer to this account, with a structured reference. Online payment uses Mollie (Pro).', 'zeplanix-flow' ); ?></p>
					<div class="zfa-row">
						<label class="zfa-field"><span><?php esc_html_e( 'Bank account (IBAN)', 'zeplanix-flow' ); ?></span>
							<input type="text" name="bank_iban" maxlength="42" autocomplete="off" value="<?php echo esc_attr( \Zeplanix\Flow\Domain\PaymentRequests::iban_display( (string) $s['bank_iban'] ) ); ?>" placeholder="BE68 5390 0754 7034"></label>
						<label class="zfa-field"><span><?php esc_html_e( 'Account holder', 'zeplanix-flow' ); ?></span>
							<input type="text" name="bank_holder" maxlength="100" value="<?php echo esc_attr( (string) $s['bank_holder'] ); ?>"></label>
					</div>
				</section>
				<section class="zfa-card zfa-wide" id="zf-automations">
					<h2><?php esc_html_e( 'Today and automations', 'zeplanix-flow' ); ?></h2>
					<div class="zfa-row">
						<label class="zfa-field"><span><?php esc_html_e( 'Flag a quote without an answer after (days)', 'zeplanix-flow' ); ?></span>
							<input type="number" min="1" max="60" name="task_quote_days" value="<?php echo esc_attr( (string) (int) $s['task_quote_days'] ); ?>"></label>
						<label class="zfa-field"><span><?php esc_html_e( 'Flag an approved quote without an appointment after (days)', 'zeplanix-flow' ); ?></span>
							<input type="number" min="0" max="60" name="task_plan_days" value="<?php echo esc_attr( (string) (int) $s['task_plan_days'] ); ?>"></label>
					</div>
					<div class="zfa-row">
						<label class="zfa-field"><span><?php esc_html_e( 'Your accounting software (name, optional)', 'zeplanix-flow' ); ?></span>
							<input type="text" name="accounting" maxlength="60" value="<?php echo esc_attr( (string) $s['accounting'] ); ?>" placeholder="OkiOki, Exact, Yuki …"></label>
						<label class="zfa-field"><span><?php esc_html_e( 'Flag a completed file that is not invoiced after (days)', 'zeplanix-flow' ); ?></span>
							<input type="number" min="0" max="60" name="task_invoice_days" value="<?php echo esc_attr( (string) (int) $s['task_invoice_days'] ); ?>"></label>
					</div>
					<label class="zfa-field"><span><?php esc_html_e( 'Flag maintenance that is due, this many days before the due date', 'zeplanix-flow' ); ?></span>
						<input type="number" min="0" max="365" name="task_maint_days" value="<?php echo esc_attr( (string) (int) $s['task_maint_days'] ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Link to your review page (Google, Trustpilot …, starts with https://)', 'zeplanix-flow' ); ?></span>
						<input type="url" name="review_url" value="<?php echo esc_attr( (string) $s['review_url'] ); ?>" placeholder="https://g.page/r/…/review"></label>
					<p class="zfa-meta"><?php esc_html_e( 'Automations only react to what happens after you switch them on. By default every message first appears in Today for approval; nothing is sent without your check unless you choose to send automatically.', 'zeplanix-flow' ); ?></p>
					<?php foreach ( \Zeplanix\Flow\Domain\Automations::all() as $slug => $a ) : ?>
						<?php $tpl = \Zeplanix\Flow\Domain\Automations::templates()[ $slug ]; ?>
						<fieldset class="zfa-auto" data-zf-auto="<?php echo esc_attr( $slug ); ?>">
							<label class="zfa-check"><input type="checkbox" name="auto[<?php echo esc_attr( $slug ); ?>][active]" value="1" <?php checked( (int) $a['active'] ); ?>>
								<span><strong><?php echo esc_html( $tpl['name'] ); ?></strong></span></label>
							<p class="zfa-meta"><?php echo esc_html( $tpl['help'] ); ?></p>
							<div class="zfa-row">
								<label class="zfa-field"><span><?php echo esc_html( $tpl['days_label'] ?? __( 'After (days)', 'zeplanix-flow' ) ); ?></span>
									<input type="number" min="1" max="60" name="auto[<?php echo esc_attr( $slug ); ?>][days]" value="<?php echo esc_attr( (string) max( 1, (int) round( (int) $a['delay_minutes'] / 1440 ) ) ); ?>"></label>
								<label class="zfa-field"><span><?php esc_html_e( 'Sending', 'zeplanix-flow' ); ?></span>
									<select name="auto[<?php echo esc_attr( $slug ); ?>][send]">
										<option value="0" <?php selected( (int) $a['auto_send'], 0 ); ?>><?php esc_html_e( 'First approve in Today', 'zeplanix-flow' ); ?></option>
										<option value="1" <?php selected( (int) $a['auto_send'], 1 ); ?>><?php esc_html_e( 'Send automatically', 'zeplanix-flow' ); ?></option>
									</select></label>
							</div>
						</fieldset>
					<?php endforeach; ?>
				</section>
				<section class="zfa-card">
					<h2><?php esc_html_e( 'Uploads', 'zeplanix-flow' ); ?></h2>
					<label class="zfa-field"><span><?php esc_html_e( 'Maximum number of files per request', 'zeplanix-flow' ); ?></span>
						<input type="number" min="0" max="20" name="max_files" value="<?php echo esc_attr( (string) $s['max_files'] ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Maximum size per file (MB)', 'zeplanix-flow' ); ?></span>
						<input type="number" min="1" max="25" name="max_mb" value="<?php echo esc_attr( (string) $s['max_mb'] ); ?>"></label>
					<p class="zfa-meta"><?php esc_html_e( 'Customer files are stored in a protected folder and can only be opened by signed-in staff.', 'zeplanix-flow' ); ?></p>
				</section>
				<section class="zfa-card">
					<h2><?php esc_html_e( 'Privacy', 'zeplanix-flow' ); ?></h2>
					<label class="zfa-check"><input type="checkbox" name="erase_on_uninstall" value="1" <?php checked( ! empty( $s['erase_on_uninstall'] ) ); ?>>
						<span><?php esc_html_e( 'Delete all Flow data (files, customers, documents and uploads) when Flow is deleted. Off by default: a reinstall keeps everything.', 'zeplanix-flow' ); ?></span></label>
					<p class="zfa-meta"><?php esc_html_e( 'Customers can ask for their data via Tools › Export Personal Data and Tools › Erase Personal Data; Flow takes part in both.', 'zeplanix-flow' ); ?></p>
				</section>
				<p><button class="zfa-btn" type="submit"><?php esc_html_e( 'Save settings', 'zeplanix-flow' ); ?></button></p>
			</form>
			<?php if ( class_exists( MailIn::class ) ) { MailIn::settings_block(); } ?>
		</div>
		<?php
	}

	/** Opslaan (nonce + recht, alles gesaneerd). */
	public static function save() {
		check_admin_referer( 'zeplanix_flow_settings' );
		if ( ! current_user_can( 'zeplanix_flow_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$cur = wp_parse_args( (array) get_option( Util::SETTINGS, array() ), Util::defaults() );
		$in  = Req::post( array( 'review_url' => 'url', 'notify_email' => 'email', 'client_email' => 'email', 'mollie_key' => 'secret' ) );
		$new = array_merge(
			$cur,
			array(
				'company'            => sanitize_text_field( $in['company'] ?? '' ),
				// Klantapp light (0.15.0): telefoon (alleen cijfers, spaties en + ( ) - . /), e-mail, veelgestelde vragen (tekst).
				'client_phone'       => \Zeplanix\Flow\Core\Str::sub( trim( preg_replace( '/[^0-9 +()\-.\/]/', '', sanitize_text_field( $in['client_phone'] ?? '' ) ) ), 0, 40 ),
				'client_email'       => is_email( sanitize_email( $in['client_email'] ?? '' ) ) ? sanitize_email( $in['client_email'] ) : '',
				'client_faq'         => \Zeplanix\Flow\Core\Str::sub( sanitize_textarea_field( $in['client_faq'] ?? '' ), 0, 6000 ),
				'notify_email'       => sanitize_email( $in['notify_email'] ?? '' ),
				'country'            => in_array( $in['country'] ?? '', array( 'BE', 'NL', 'FR', 'DE', 'LU', 'ES' ), true ) ? $in['country'] : 'BE',
				'max_files'          => max( 0, min( 20, absint( $in['max_files'] ?? 8 ) ) ),
				'max_mb'             => max( 1, min( 25, absint( $in['max_mb'] ?? 10 ) ) ),
				'erase_on_uninstall' => empty( $in['erase_on_uninstall'] ) ? 0 : 1,
				'lead_minutes'       => max( 0, min( 10080, absint( $in['lead_minutes'] ?? 120 ) ) ),
				'horizon_days'       => max( 1, min( 730, absint( $in['horizon_days'] ?? 90 ) ) ),
				'cancel_hours'       => max( 0, min( 720, absint( $in['cancel_hours'] ?? 24 ) ) ),
				'reminder_hours'     => implode( ',', array_slice( array_unique( array_filter( array_map( 'absint', explode( ',', (string) ( $in['reminder_hours'] ?? '' ) ) ), static function ( $h ) { return $h > 0 && $h <= 336; } ) ), 0, 4 ) ),
				'service_postcodes'  => sanitize_text_field( $in['service_postcodes'] ?? '' ),
				'travel_minutes'     => max( 0, min( 240, absint( $in['travel_minutes'] ?? 0 ) ) ),
				'hour_rate'          => max( 0, min( 10000000, \Zeplanix\Flow\Domain\Quotes::parse_cents( $in['hour_rate'] ?? '' ) ) ),
				'hour_cost'          => max( 0, min( 10000000, \Zeplanix\Flow\Domain\Quotes::parse_cents( $in['hour_cost'] ?? '' ) ) ),
				'checkin'            => empty( $in['checkin'] ) ? 0 : 1,
				'waitlist'           => empty( $in['waitlist'] ) ? 0 : 1,
				'waitlist_offer_minutes' => max( 10, min( 1440, absint( $in['waitlist_offer_minutes'] ?? 60 ) ) ),
				'task_quote_days'    => max( 1, min( 60, absint( $in['task_quote_days'] ?? 7 ) ) ),
				'task_plan_days'     => min( 60, absint( $in['task_plan_days'] ?? 2 ) ),
				'task_invoice_days'  => min( 60, absint( $in['task_invoice_days'] ?? 2 ) ),
				'task_maint_days'    => min( 365, absint( $in['task_maint_days'] ?? 30 ) ),
				'accounting'         => \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( $in['accounting'] ?? '' ), 0, 60 ),
				'bank_holder'        => \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( $in['bank_holder'] ?? '' ), 0, 100 ),
				'review_url'         => 0 === strpos( esc_url_raw( trim( (string) ( $in['review_url'] ?? '' ) ) ), 'https://' ) ? esc_url_raw( trim( (string) $in['review_url'] ) ) : '',
			)
		);
		$autos = isset( $in['auto'] ) && is_array( $in['auto'] ) ? $in['auto'] : array();
		foreach ( array_keys( \Zeplanix\Flow\Domain\Automations::all() ) as $slug ) {
			$x = isset( $autos[ $slug ] ) && is_array( $autos[ $slug ] ) ? $autos[ $slug ] : array();
			\Zeplanix\Flow\Domain\Automations::save( $slug, ! empty( $x['active'] ), absint( $x['days'] ?? 0 ) ?: \Zeplanix\Flow\Domain\Automations::templates()[ $slug ]['days'], ! empty( $x['send'] ) );
		}
		if ( \Zeplanix\Flow\Plugin::pro() && class_exists( ProSettings::class ) ) {
			// Werkplek en Mollie (Pro): zonder Pro blijven de opgeslagen waarden ongewijzigd.
			$new = ProSettings::save( $new, $in );
		}
		// IBAN: leeg mag (geen overschrijvingen); een ongeldig nummer wordt niet bewaard en gemeld.
		$iban    = strtoupper( preg_replace( '/\s+/', '', sanitize_text_field( $in['bank_iban'] ?? '' ) ) );
		$bad_iban = '' !== $iban && ! \Zeplanix\Flow\Domain\PaymentRequests::iban_valid( $iban );
		if ( ! $bad_iban ) {
			$new['bank_iban'] = $iban;
		}
		update_option( Util::SETTINGS, $new, false );
		Util::audit( null, 'settings.saved' );
		wp_safe_redirect( Req::nav( admin_url( 'admin.php?page=' . self::PAGE . ( $bad_iban ? '&zfe=' . rawurlencode( __( 'The bank account (IBAN) is not valid and was not saved. The other settings were saved.', 'zeplanix-flow' ) ) : '&saved=1' ) ) ) );
		exit;
	}
}
