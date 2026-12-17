<?php
/**
 * Beheer: dossiers zoeken en openen. Eigen menu "Flow", eigen vormgeving.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Core\Req;
use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Files;
use Zeplanix\Flow\Domain\Dossiers as D;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Dossierschermen.
 */
final class Dossiers {

	const PAGE = 'zeplanix-flow';

	/** Haken. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/** Menu. */
	public static function menu() {
		// Menu-icoon: het Klok-vink-beeldmerk (wijzers vormen het vinkje); WordPress kleurt het mee met het beheerkleurenschema.
		$icon = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><path d="M81.8 41.7A36 36 0 1 1 59.1 19.8" fill="none" stroke="black" stroke-width="9" stroke-linecap="round"/><path d="M30 53L45 68L84 24" fill="none" stroke="black" stroke-width="12" stroke-linecap="round" stroke-linejoin="round"/></svg>' );
		add_menu_page( __( 'Zeplanix Flow', 'zeplanix-flow' ), __( 'Zeplanix Flow', 'zeplanix-flow' ), Access::WORK, self::PAGE, array( __CLASS__, 'page' ), $icon ); // Geen positie: onder de kernitems van WordPress (WordPress.org-review 0.15.5).
		add_submenu_page( self::PAGE, __( 'Files', 'zeplanix-flow' ), __( 'Files', 'zeplanix-flow' ), Access::WORK, self::PAGE, array( __CLASS__, 'page' ) );
	}

	/** Alleen op eigen schermen (alle Flow-schermen: hun haak bevat de menuslug). Script: dubbel versturen tegenhouden. */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'zeplanix-flow-admin', ZEPLANIX_FLOW_URL . 'assets/admin.css', array(), ZEPLANIX_FLOW_VERSION );
		wp_enqueue_script( 'zeplanix-flow-admin', ZEPLANIX_FLOW_URL . 'assets/admin.js', array(), ZEPLANIX_FLOW_VERSION, true );
		// Links uit e-mails dragen een anker (#zf-open-quote-12); admin.js maakt er een link met nonce van (0.15.1).
		wp_localize_script(
			'zeplanix-flow-admin',
			'zeplanixFlowNav',
			array(
				'open' => Req::open_templates(),
				'i18n' => array(
					'replaceDraft' => __( 'Replace your edited message with the draft for this solution?', 'zeplanix-flow' ),
				),
			)
		);
	}

	/** Lijst of detail. */
	public static function page() {
		if ( 'none' === Access::scope() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ) );
		}
		$id = Req::int( 'dossier' );
		if ( $id && ! Access::can_see_dossier( $id ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap zfa">';
		if ( $id ) {
			self::detail( $id );
		} else {
			self::index();
		}
		echo '</div>';
	}

	/** Overzicht met zoeken en fasefilter. */
	private static function index() {
		$q     = Req::arg( 's', '' );
		$stage = Req::key( 'stage', '' );
		$paged = max( 1, Req::int( 'paged', 1 ) );
		list( $rows, $total ) = D::search( $q, $stage, $paged, 25, 'own' === Access::scope() ? Access::my_staff_id() : 0 );
		$stages = D::stages();
		?>
		<header class="zfa-head">
			<h1><?php esc_html_e( 'Files', 'zeplanix-flow' ); ?></h1>
			<form class="zfa-search" method="get">
				<input type="hidden" name="_zxv" value="<?php echo esc_attr( Req::nonce() ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<input type="search" name="s" value="<?php echo esc_attr( $q ); ?>" placeholder="<?php esc_attr_e( 'Name, phone, address or number', 'zeplanix-flow' ); ?>" aria-label="<?php esc_attr_e( 'Search files', 'zeplanix-flow' ); ?>">
				<select name="stage" aria-label="<?php esc_attr_e( 'Stage', 'zeplanix-flow' ); ?>">
					<option value=""><?php esc_html_e( 'All stages', 'zeplanix-flow' ); ?></option>
					<?php foreach ( $stages as $k => $label ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $stage, $k ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<button class="zfa-btn"><?php esc_html_e( 'Search', 'zeplanix-flow' ); ?></button>
			</form>
		</header>
		<?php if ( ! $rows ) : ?>
			<div class="zfa-empty">
				<h2><?php echo $q || $stage ? esc_html__( 'No files found.', 'zeplanix-flow' ) : esc_html__( 'No requests yet.', 'zeplanix-flow' ); ?></h2>
				<p>
				<?php
				/* translators: %s: shortcode */
				printf( esc_html__( 'Place the request form on a page with the shortcode %s. Every request becomes a file here.', 'zeplanix-flow' ), '<code>[zeplanix_flow_request]</code>' );
				?>
				</p>
			</div>
		<?php else : ?>
			<div class="zfa-card zfa-table-wrap">
				<table class="zfa-table">
					<thead><tr>
						<th><?php esc_html_e( 'Number', 'zeplanix-flow' ); ?></th>
						<th><?php esc_html_e( 'Customer', 'zeplanix-flow' ); ?></th>
						<th><?php esc_html_e( 'Subject', 'zeplanix-flow' ); ?></th>
						<th><?php esc_html_e( 'Stage', 'zeplanix-flow' ); ?></th>
						<th><?php esc_html_e( 'Updated', 'zeplanix-flow' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $rows as $r ) : ?>
						<?php $url = Req::nav( admin_url( 'admin.php?page=' . self::PAGE . '&dossier=' . (int) $r['id'] ) ); ?>
						<tr>
							<td><a class="zfa-num" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $r['number'] ); ?></a></td>
							<td>
								<strong><?php echo esc_html( D::display_name( $r ) ); ?></strong>
								<small><?php echo esc_html( trim( $r['phone'] . ( $r['city'] ? ' · ' . $r['city'] : '' ), ' ·' ) ); ?></small>
							</td>
							<td>
								<?php echo esc_html( $r['title'] ); ?>
								<?php if ( $r['duplicate_of'] ) : ?>
									<span class="zfa-pill zfa-warn"><?php esc_html_e( 'Possible duplicate', 'zeplanix-flow' ); ?></span>
								<?php endif; ?>
							</td>
							<td><span class="zfa-pill zfa-stage-<?php echo esc_attr( $r['stage'] ); ?>"><?php echo esc_html( $stages[ $r['stage'] ] ?? $r['stage'] ); ?></span></td>
							<td><?php echo esc_html( self::when( $r['updated_gmt'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php
			$pages = (int) ceil( $total / 25 );
			if ( $pages > 1 ) {
				echo '<nav class="zfa-pages">' . wp_kses_post(
					paginate_links(
						array(
							'base'    => Req::nav( add_query_arg( array_filter( array( 's' => $q, 'stage' => $stage ), 'strlen' ), admin_url( 'admin.php?page=' . self::PAGE ) ) ) . '&paged=%#%', // %#% niet via add_query_arg: # = anker.
							'format'  => '',
							'current' => $paged,
							'total'   => $pages,
						)
					)
				) . '</nav>';
			}
		endif;
	}

	/** Detail van één dossier. */
	private static function detail( $id ) {
		global $wpdb;
		$d = D::get( $id );
		if ( ! $d ) {
			echo '<div class="zfa-empty"><h2>' . esc_html__( 'File not found.', 'zeplanix-flow' ) . '</h2></div>';
			return;
		}
		$stages   = D::stages();
		$requests = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'requests' ) . ' WHERE dossier_id = %d ORDER BY id ASC', $id ), ARRAY_A );
		$files    = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'attachments' ) . ' WHERE dossier_id = %d ORDER BY id ASC', $id ), ARRAY_A );
		$log      = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'audit' ) . ' WHERE dossier_id = %d ORDER BY id DESC LIMIT 50', $id ), ARRAY_A );
		$mails    = $wpdb->get_results( $wpdb->prepare( 'SELECT template, recipient, subject, status, sent_gmt, created_gmt FROM ' . Db::t( 'messages' ) . ' WHERE dossier_id = %d ORDER BY id DESC', $id ), ARRAY_A );
		$back     = admin_url( 'admin.php?page=' . self::PAGE );
		?>
		<a class="zfa-back" href="<?php echo esc_url( $back ); ?>">← <?php esc_html_e( 'All files', 'zeplanix-flow' ); ?></a>
		<header class="zfa-head">
			<div>
				<p class="zfa-eyebrow"><?php echo esc_html( $d['number'] ); ?></p>
				<h1><?php echo esc_html( D::display_name( $d ) ); ?></h1>
				<p class="zfa-sub"><?php echo esc_html( $d['title'] ); ?></p>
			</div>
			<span class="zfa-pill zfa-big zfa-stage-<?php echo esc_attr( $d['stage'] ); ?>"><?php echo esc_html( $stages[ $d['stage'] ] ?? $d['stage'] ); ?></span>
		</header>
		<?php Today::notice(); ?>
		<?php if ( $d['duplicate_of'] ) : ?>
			<?php $dup = D::get( (int) $d['duplicate_of'] ); ?>
			<div class="zfa-note zfa-warn">
				<?php esc_html_e( 'This customer sent another request recently. Check whether it is the same question:', 'zeplanix-flow' ); ?>
				<?php if ( $dup ) : ?>
					<a href="<?php echo esc_url( Req::nav( admin_url( 'admin.php?page=' . self::PAGE . '&dossier=' . (int) $dup['id'] ) ) ); ?>"><?php echo esc_html( $dup['number'] ); ?></a>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<div class="zfa-grid">
			<section class="zfa-card">
				<h2><?php esc_html_e( 'Customer', 'zeplanix-flow' ); ?></h2>
				<dl class="zfa-dl">
					<?php
					self::row( __( 'Email', 'zeplanix-flow' ), $d['email'], 'mailto:' . $d['email'] );
					self::row( __( 'Phone', 'zeplanix-flow' ), $d['phone'], 'tel:' . preg_replace( '/[^0-9+]/', '', (string) $d['phone'] ) );
					self::row( __( 'Company', 'zeplanix-flow' ), $d['company'] );
					self::row( __( 'Address', 'zeplanix-flow' ), trim( $d['street'] . ', ' . $d['postcode'] . ' ' . $d['city'], ', ' ) );
					?>
				</dl>
				<?php if ( ! empty( $d['contact_id'] ) && \Zeplanix\Flow\Domain\Crm::can_see( (int) $d['contact_id'] ) ) : ?>
					<p class="zfa-cust-link"><a class="zfa-link" href="<?php echo esc_url( Customers::url( (int) $d['contact_id'] ) ); ?>"><?php esc_html_e( 'Open the customer card', 'zeplanix-flow' ); ?></a></p>
				<?php endif; ?>
			</section>
			<section class="zfa-card zfa-wide">
				<h2><?php esc_html_e( 'Request', 'zeplanix-flow' ); ?></h2>
				<?php foreach ( $requests as $r ) : ?>
					<p class="zfa-meta"><?php echo esc_html( self::when( $r['created_gmt'] ) ); ?></p>
					<div class="zfa-message"><?php echo nl2br( esc_html( $r['message'] ) ); ?></div>
				<?php endforeach; ?>
				<?php if ( $files ) : ?>
					<ul class="zfa-files">
						<?php foreach ( $files as $f ) : ?>
							<?php $u = Files::admin_url( (int) $f['id'] ); ?>
							<li>
								<a href="<?php echo esc_url( $u ); ?>" target="_blank" rel="noopener">
									<?php if ( 'photo' === $f['kind'] ) : ?>
										<img src="<?php echo esc_url( $u ); ?>" alt="<?php echo esc_attr( $f['name'] ); ?>" loading="lazy">
									<?php else : ?>
										<span class="zfa-doc">PDF</span>
									<?php endif; ?>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</section>
			<?php
			global $wpdb;
			$appts = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . \Zeplanix\Flow\Core\Db::t( 'appointments' ) . ' WHERE dossier_id = %d ORDER BY start_gmt DESC', (int) $id ) );
			?>
			<?php if ( $appts ) : ?>
			<section class="zfa-card">
				<h2><?php esc_html_e( 'Appointments', 'zeplanix-flow' ); ?></h2>
				<ul class="zfa-timeline">
					<?php foreach ( $appts as $aid ) : ?>
						<?php $ap = \Zeplanix\Flow\Domain\Booking::get( (int) $aid ); ?>
						<li><strong><?php echo esc_html( \Zeplanix\Flow\Domain\Notify::when( $ap ) . ' · ' . $ap['item_name'] ); ?></strong>
							<small><?php echo esc_html( (string) $ap['staff_name'] . ' · ' . \Zeplanix\Flow\Domain\Booking::status_label( $ap['status'] ) ); ?>
							<?php foreach ( \Zeplanix\Flow\Domain\Payments::for_appointment( (int) $aid ) as $pay ) : ?>
								· <?php echo esc_html( \Zeplanix\Flow\Domain\Catalog::money( (int) $pay['amount_cents'] ) . ' ' . $pay['status'] . ( (int) $pay['refunded_cents'] ? ' (' . \Zeplanix\Flow\Domain\Catalog::money( (int) $pay['refunded_cents'] ) . ' ↩)' : '' ) . ( $pay['test_mode'] ? ' · test' : '' ) ); ?>
							<?php endforeach; ?></small></li>
					<?php endforeach; ?>
				</ul>
			</section>
			<?php endif; ?>
			<?php Quotes::dossier_card( $d ); ?>
			<?php Workorders::dossier_card( $d ); ?>
			<?php Margin::dossier_card( $d ); ?>
			<?php Billing::dossier_card( $d ); ?>
			<?php PaymentRequests::dossier_card( $d ); ?>
			<?php ClientPortal::dossier_card( $d ); ?>
			<?php Today::dossier_card( $d ); ?>
			<section class="zfa-card">
				<h2><?php esc_html_e( 'Messages', 'zeplanix-flow' ); ?></h2>
				<?php if ( ! $mails ) : ?>
					<p class="zfa-meta"><?php esc_html_e( 'No messages yet.', 'zeplanix-flow' ); ?></p>
				<?php endif; ?>
				<ul class="zfa-timeline">
					<?php foreach ( $mails as $m ) : ?>
						<li><strong><?php echo esc_html( $m['subject'] ); ?></strong><small><?php echo esc_html( $m['recipient'] . ' · ' . self::status_label( $m['status'] ) . ' · ' . self::when( $m['sent_gmt'] ? $m['sent_gmt'] : $m['created_gmt'] ) ); ?></small></li>
					<?php endforeach; ?>
				</ul>
			</section>
			<section class="zfa-card">
				<h2><?php esc_html_e( 'History', 'zeplanix-flow' ); ?></h2>
				<ul class="zfa-timeline">
					<?php foreach ( $log as $l ) : ?>
						<li><strong><?php echo esc_html( self::event_label( $l['event'] ) ); ?></strong><small><?php echo esc_html( self::actor_label( $l ) . ' · ' . self::when( $l['created_gmt'] ) ); ?></small></li>
					<?php endforeach; ?>
				</ul>
			</section>
		</div>
		<?php
	}

	/** Eén regel in een gegevenslijst. */
	private static function row( $label, $value, $href = '' ) {
		if ( '' === trim( (string) $value ) ) {
			return;
		}
		echo '<dt>' . esc_html( $label ) . '</dt><dd>';
		echo $href ? '<a href="' . esc_url( $href, array( 'mailto', 'tel' ) ) . '">' . esc_html( $value ) . '</a>' : esc_html( $value );
		echo '</dd>';
	}

	/** UTC → lokale datum en uur van de site. */
	private static function when( $gmt ) {
		if ( ! $gmt ) {
			return '';
		}
		$ts = strtotime( $gmt . ' UTC' );
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}

	/** Leesbare gebeurtenis. */
	private static function event_label( $event ) {
		$map = array(
			'dossier_created'              => __( 'File created from the website form', 'zeplanix-flow' ),
			'contact_differs'              => __( 'Customer entered details that differ from the known details', 'zeplanix-flow' ),
			'appointment_booked'           => __( 'Appointment booked online', 'zeplanix-flow' ),
			'appointment_rescheduled'      => __( 'Appointment moved', 'zeplanix-flow' ),
			'appointment_cancelled'        => __( 'Appointment cancelled', 'zeplanix-flow' ),
			'appointment_checked_in'       => __( 'Customer arrived', 'zeplanix-flow' ),
			'appointment_needs_reschedule' => __( 'Customer asked to choose a new time', 'zeplanix-flow' ),
			'appointment_done'             => __( 'Appointment done', 'zeplanix-flow' ),
			'appointment_no_show'          => __( 'Customer did not show up', 'zeplanix-flow' ),
			'appointment_paid_after_expiry' => __( 'Payment arrived after the time was released', 'zeplanix-flow' ),
			'payment_started'              => __( 'Payment started', 'zeplanix-flow' ),
			'payment_paid'                 => __( 'Payment received', 'zeplanix-flow' ),
			'payment_failed'               => __( 'Payment failed', 'zeplanix-flow' ),
			'payment_canceled'             => __( 'Payment stopped by the customer', 'zeplanix-flow' ),
			'payment_expired'              => __( 'Payment expired', 'zeplanix-flow' ),
			'payment_refunded'             => __( 'Payment refunded', 'zeplanix-flow' ),
			'payment_refund_failed'        => __( 'Refund failed: check Mollie', 'zeplanix-flow' ),
			'payment_amount_mismatch'      => __( 'Payment with a different amount: check Mollie', 'zeplanix-flow' ),
			'quote_created'                => __( 'Quote created', 'zeplanix-flow' ),
			'quote_edited'                 => __( 'Quote changed', 'zeplanix-flow' ),
			'quote_sent'                   => __( 'Quote sent to the customer', 'zeplanix-flow' ),
			'quote_accepted'               => __( 'Quote approved and signed by the customer', 'zeplanix-flow' ),
			'quote_declined'               => __( 'Quote declined by the customer', 'zeplanix-flow' ),
			'quote_new_link'               => __( 'New customer link for the quote', 'zeplanix-flow' ),
			'quote_planned'                => __( 'Appointment planned from the quote', 'zeplanix-flow' ),
			'document_failed'              => __( 'PDF could not be made', 'zeplanix-flow' ),
			'workorder_created'            => __( 'Work order created', 'zeplanix-flow' ),
			'workorder_started'            => __( 'Work started', 'zeplanix-flow' ),
			'workorder_line_added'         => __( 'Line added to the work order', 'zeplanix-flow' ),
			'workorder_line_removed'       => __( 'Line removed from the work order', 'zeplanix-flow' ),
			'workorder_line_changed'       => __( 'Line on the work order changed', 'zeplanix-flow' ),
			'workorder_photo_in_pdf'       => __( 'Photo shown in the work order PDF', 'zeplanix-flow' ),
			'workorder_photo_not_in_pdf'   => __( 'Photo removed from the work order PDF', 'zeplanix-flow' ),
			'workorder_clock'              => __( 'Time recorded with the clock', 'zeplanix-flow' ),
			'workorder_photos'             => __( 'Photos added to the work order', 'zeplanix-flow' ),
			'workorder_assigned'           => __( 'Work order assigned', 'zeplanix-flow' ),
			'workorder_extra_link'         => __( 'Extra work sent to the customer for approval', 'zeplanix-flow' ),
			'workorder_extra_accepted'     => __( 'Extra work approved by the customer', 'zeplanix-flow' ),
			'workorder_extra_declined'     => __( 'Extra work declined by the customer', 'zeplanix-flow' ),
			'workorder_completed'          => __( 'Work order completed', 'zeplanix-flow' ),
			'workorder_reopened'           => __( 'Work order reopened', 'zeplanix-flow' ),
			'workorder_cancelled'          => __( 'Work order cancelled', 'zeplanix-flow' ),
			'dossier_closed'               => __( 'File closed', 'zeplanix-flow' ),
			'dossier_reopened'             => __( 'File reopened', 'zeplanix-flow' ),
			'task_added'                   => __( 'Task added', 'zeplanix-flow' ),
			'task_done'                    => __( 'Task handled', 'zeplanix-flow' ),
			'task_ignored'                 => __( 'Task ignored, with a reason', 'zeplanix-flow' ),
			'task_snoozed'                 => __( 'Task postponed', 'zeplanix-flow' ),
			'task_reopened'                => __( 'Task put back', 'zeplanix-flow' ),
			'automation_sent'              => __( 'Automatic message sent', 'zeplanix-flow' ),
			'automation_failed'            => __( 'Automatic message could not be sent', 'zeplanix-flow' ),
			'billing_registered'           => __( 'Invoice or credit note registered', 'zeplanix-flow' ),
			'billing_removed'              => __( 'Invoice registration removed', 'zeplanix-flow' ),
			'billing_postpone'             => __( 'Invoicing postponed', 'zeplanix-flow' ),
			'billing_skip'                 => __( 'Marked as not invoiced, on purpose', 'zeplanix-flow' ),
			'billing_resumed'              => __( 'Invoicing resumed', 'zeplanix-flow' ),
			'payment_request_created'      => __( 'Payment request created', 'zeplanix-flow' ),
			'payment_request_sent'         => __( 'Payment request sent to the customer', 'zeplanix-flow' ),
			'payment_request_reminded'     => __( 'Reminder for the payment request sent', 'zeplanix-flow' ),
			'payment_request_send_failed'  => __( 'Payment request could not be sent', 'zeplanix-flow' ),
			'payment_request_cancelled'    => __( 'Payment request cancelled', 'zeplanix-flow' ),
			'payment_request_received'     => __( 'Bank transfer registered', 'zeplanix-flow' ),
			'payment_request_paid'         => __( 'Payment request paid', 'zeplanix-flow' ),
			'payment_request_checkout_unclear' => __( 'Start of an online payment was unclear: check Mollie', 'zeplanix-flow' ),
			'payment_request_online_allowed' => __( 'Online payment allowed again', 'zeplanix-flow' ),
			'client_portal_created'        => __( 'Link for the customer page made', 'zeplanix-flow' ),
			'client_portal_renewed'        => __( 'New link for the customer page (the old one no longer works)', 'zeplanix-flow' ),
			'client_portal_revoked'        => __( 'Customer page switched off', 'zeplanix-flow' ),
			'client_portal_sent'           => __( 'Link to the customer page emailed', 'zeplanix-flow' ),
			'service_card_created'         => __( 'QR service card made', 'zeplanix-flow' ),
			'service_card_revoked'         => __( 'QR service card switched off', 'zeplanix-flow' ),
			'service_card_portal_asked'    => __( 'Customer page asked via a service card', 'zeplanix-flow' ),
			'series_updated'               => __( 'Maintenance plan updated after a completed work order', 'zeplanix-flow' ),
			'series_moved'                 => __( 'Date of the next maintenance changed', 'zeplanix-flow' ),
			'series_stopped'               => __( 'Maintenance plan stopped', 'zeplanix-flow' ),
			'series_restarted'             => __( 'Maintenance plan started again', 'zeplanix-flow' ),
			'series_linked'                => __( 'Appointment linked to the maintenance plan', 'zeplanix-flow' ),
			'series_unlinked'              => __( 'Appointment unlinked from the maintenance plan', 'zeplanix-flow' ),
		);
		$key = str_replace( '.', '_', (string) $event );
		return $map[ $key ] ?? $event;
	}

	/** Wie. */
	private static function actor_label( array $l ) {
		if ( 'user' === $l['actor_type'] && $l['actor_id'] ) {
			$u = get_userdata( (int) $l['actor_id'] );
			return $u ? $u->display_name : __( 'User', 'zeplanix-flow' );
		}
		return 'client' === $l['actor_type'] ? __( 'Customer', 'zeplanix-flow' ) : __( 'System', 'zeplanix-flow' );
	}

	/** Verzendstatus. */
	private static function status_label( $s ) {
		$map = array(
			'sent'    => __( 'sent', 'zeplanix-flow' ),
			'failed'  => __( 'not sent', 'zeplanix-flow' ),
			'sending' => __( 'sending', 'zeplanix-flow' ),
			'queued'  => __( 'scheduled', 'zeplanix-flow' ),
		);
		return $map[ $s ] ?? $s;
	}
}
