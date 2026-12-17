<?php
/**
 * Beheer van boeken: Agenda (vandaag, aangekomen, afgerond), Diensten, Team (werktijden, vestigingen, uitval).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Core\Req;
use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Domain\Booking as B;
use Zeplanix\Flow\Domain\Calendar;
use Zeplanix\Flow\Domain\Catalog;
use Zeplanix\Flow\Domain\Notify;
use Zeplanix\Flow\Domain\Staff;
use Zeplanix\Flow\Domain\Tasks;
use Zeplanix\Flow\Domain\Waitlist;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Beheerschermen voor boeken.
 */
final class Booking {

	const AGENDA   = 'zeplanix-flow-agenda';
	const SERVICES = 'zeplanix-flow-services';
	const TEAM     = 'zeplanix-flow-team';

	/** Haken. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 15 );
		foreach ( array( 'appt', 'service', 'staff', 'location', 'absence', 'resource', 'cover' ) as $a ) {
			add_action( 'admin_post_zeplanix_flow_' . $a, array( __CLASS__, 'save_' . $a ) );
		}
	}

	/** Menu-items. */
	public static function menu() {
		add_submenu_page( Dossiers::PAGE, __( 'Schedule', 'zeplanix-flow' ), __( 'Schedule', 'zeplanix-flow' ), Access::WORK, self::AGENDA, array( __CLASS__, 'agenda' ) );
		add_submenu_page( Dossiers::PAGE, __( 'Services', 'zeplanix-flow' ), __( 'Services', 'zeplanix-flow' ), Access::OWNER, self::SERVICES, array( __CLASS__, 'services' ) );
		add_submenu_page( Dossiers::PAGE, __( 'Team', 'zeplanix-flow' ), __( 'Team', 'zeplanix-flow' ), Access::PLAN, self::TEAM, array( __CLASS__, 'team' ) );
	}

	/** Recht en nonce. */
	private static function guard( $action, $cap = Access::OWNER ) {
		check_admin_referer( $action );
		if ( ! current_user_can( $cap ) && ! current_user_can( Access::OWNER ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		return Req::post( array( 'ical_url' => 'url' ) );
	}

	/** Terug naar een scherm met een melding. */
	private static function back( $page, array $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $page ), $args ), Req::nav( admin_url( 'admin.php' ) ) ) );
		exit;
	}

	/** Melding bovenaan. */
	private static function notice() {
		$msg = Req::key( 'zfm', '' );
		$err = Req::arg( 'zfe', '' );
		$map = array(
			'saved'    => __( 'Saved.', 'zeplanix-flow' ),
			'done'     => __( 'Done.', 'zeplanix-flow' ),
			'absent'   => __( 'Absence saved. Check the appointments below.', 'zeplanix-flow' ),
			'asked'    => __( 'The customer has been asked to choose a new time.', 'zeplanix-flow' ),
			'moved'    => __( 'The appointment has been moved. The customer has been informed.', 'zeplanix-flow' ),
			'covered'  => __( 'Done. The change is saved and your message has been sent to the customer.', 'zeplanix-flow' ),
			'stale'    => __( 'This proposal was already handled or has expired. Nothing was changed.', 'zeplanix-flow' ),
			'archived' => __( 'Removed from the list. Existing appointments stay.', 'zeplanix-flow' ),
			'down'     => __( 'Out of order today. Appointments of today that need it are listed in Today.', 'zeplanix-flow' ),
			'up'       => __( 'Back in use. Customers can book it again today.', 'zeplanix-flow' ),
		);
		if ( isset( $map[ $msg ] ) ) {
			echo '<div class="zfa-note zfa-ok" role="status">' . esc_html( $map[ $msg ] ) . '</div>';
		}
		if ( '' !== $err ) {
			echo '<div class="zfa-note zfa-warn" role="alert">' . esc_html( $err ) . '</div>';
		}
	}

	/** Kleine POST-knop. */
	private static function action_button( $action, array $fields, $label, $class = 'zfa-btn zfa-sub' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
		echo '<input type="hidden" name="action" value="zeplanix_flow_' . esc_attr( $action ) . '">';
		wp_nonce_field( 'zeplanix_flow_' . $action );
		foreach ( $fields as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $v ) . '">';
		}
		echo '<button class="' . esc_attr( $class ) . '" type="submit">' . esc_html( $label ) . '</button></form> ';
	}

	/* ------------------------------------------------------------------ Agenda */

	/** Dagoverzicht. */
	public static function agenda() {
		if ( 'none' === Access::scope() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ) );
		}
		$day = Req::arg( 'day', '' );
		$d   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() ) ?: new \DateTimeImmutable( 'today', wp_timezone() );
		$day = $d->format( 'Y-m-d' );
		$url = static function ( $x ) { return Req::nav( admin_url( 'admin.php?page=' . self::AGENDA . '&day=' . $x ) ); };
		$rows    = B::day( $day );
		if ( 'own' === Access::scope() ) { // Medewerker: alleen eigen afspraken.
			$mine = Access::my_staff_id();
			$rows = array_values( array_filter( $rows, static function ( $r ) use ( $mine ) { return (int) $r['staff_id'] === $mine; } ) );
		}
		$arrived = count( array_filter( $rows, static function ( $r ) { return $r['checked_in_gmt'] && 'confirmed' === $r['status']; } ) );
		?>
		<div class="wrap zfa">
			<header class="zfa-head">
				<h1><?php esc_html_e( 'Schedule', 'zeplanix-flow' ); ?> · <?php echo esc_html( wp_date( 'l j F Y', $d->getTimestamp() ) ); ?></h1>
				<p>
					<a class="zfa-btn zfa-sub" href="<?php echo esc_url( $url( $d->modify( '-1 day' )->format( 'Y-m-d' ) ) ); ?>">‹ <?php esc_html_e( 'Previous', 'zeplanix-flow' ); ?></a>
					<a class="zfa-btn zfa-sub" href="<?php echo esc_url( $url( wp_date( 'Y-m-d' ) ) ); ?>"><?php esc_html_e( 'Today', 'zeplanix-flow' ); ?></a>
					<a class="zfa-btn zfa-sub" href="<?php echo esc_url( $url( $d->modify( '+1 day' )->format( 'Y-m-d' ) ) ); ?>"><?php esc_html_e( 'Next', 'zeplanix-flow' ); ?> ›</a>
				</p>
			</header>
			<?php self::notice(); ?>
			<?php if ( Access::can_plan() ) { self::why_view( $day ); } ?>
			<?php if ( $rows ) : ?>
				<p class="zfa-meta"><?php echo esc_html( sprintf( /* translators: 1: appointments, 2: arrived */ __( 'Appointments: %1$d · arrived: %2$d', 'zeplanix-flow' ), count( $rows ), $arrived ) ); ?></p>
			<?php endif; ?>
			<div class="zfa-table-wrap"><table class="zfa-table">
				<thead><tr><th><?php esc_html_e( 'Time', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Customer', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Service', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'With', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Status', 'zeplanix-flow' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="6" class="zfa-empty"><?php esc_html_e( 'No appointments on this day.', 'zeplanix-flow' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $r ) : ?>
					<?php $place = Notify::place( $r ); ?>
					<tr>
						<td><b><?php echo esc_html( B::local( $r )->format( 'H:i' ) ); ?></b>–<?php echo esc_html( B::local( $r, 'end_gmt' )->format( 'H:i' ) ); ?></td>
						<td><a href="<?php echo esc_url( Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . (int) $r['dossier_id'] ) ) ); ?>"><?php echo esc_html( trim( $r['first_name'] . ' ' . $r['last_name'] ) ); ?></a><br><small><?php echo esc_html( $r['phone'] ); ?></small><?php echo $r['customer_note'] ? '<br><small>“' . esc_html( $r['customer_note'] ) . '”</small>' : ''; ?></td>
						<td><?php echo esc_html( (string) $r['item_name'] ); ?><?php echo (int) ( $r['party_size'] ?? 1 ) > 1 ? ' <span class="zfa-pill">' . esc_html( sprintf( /* translators: %d: persons */ _n( '%d person', '%d persons', (int) $r['party_size'], 'zeplanix-flow' ), (int) $r['party_size'] ) ) . '</span>' : ''; ?><?php echo $place ? '<br><small>' . esc_html( $place ) . '</small>' : ''; ?></td>
						<td><?php echo esc_html( (string) $r['staff_name'] ); ?></td>
						<td><span class="zfa-pill zfa-st-<?php echo esc_attr( $r['status'] ); ?>"><?php echo esc_html( B::status_label( $r['status'] ) ); ?></span>
							<?php if ( 'held' === $r['status'] && $r['hold_until_gmt'] ) : ?><br><small><?php echo esc_html( sprintf( /* translators: %s: time */ __( 'until %s', 'zeplanix-flow' ), wp_date( 'H:i', strtotime( $r['hold_until_gmt'] . ' UTC' ) ) ) ); ?></small><?php endif; ?>
							<?php if ( $r['checked_in_gmt'] && 'confirmed' === $r['status'] ) : ?><span class="zfa-pill zfa-st-in"><?php esc_html_e( 'Arrived', 'zeplanix-flow' ); ?> <?php echo esc_html( wp_date( 'H:i', strtotime( $r['checked_in_gmt'] . ' UTC' ) ) ); ?></span><?php endif; ?></td>
						<td>
							<?php Workorders::agenda_button( $r ); ?>
							<?php if ( 'confirmed' === $r['status'] ) : ?>
								<?php if ( ! $r['checked_in_gmt'] ) { self::action_button( 'appt', array( 'id' => $r['id'], 'do' => 'arrived', 'day' => $day ), __( 'Arrived', 'zeplanix-flow' ) ); } ?>
								<?php if ( true === \Zeplanix\Flow\Domain\Workorders::appointment_can_close( (int) $r['id'], 'done' ) ) { self::action_button( 'appt', array( 'id' => $r['id'], 'do' => 'done', 'day' => $day ), __( 'Done', 'zeplanix-flow' ) ); } ?>
								<?php self::action_button( 'appt', array( 'id' => $r['id'], 'do' => 'noshow', 'day' => $day ), __( 'No-show', 'zeplanix-flow' ) ); ?>
								<?php if ( Access::can_plan() ) : ?>
								<?php self::action_button( 'appt', array( 'id' => $r['id'], 'do' => 'ask', 'day' => $day ), __( 'Ask for a new time', 'zeplanix-flow' ) ); ?>
								<?php self::action_button( 'appt', array( 'id' => $r['id'], 'do' => 'cancel', 'day' => $day ), __( 'Cancel', 'zeplanix-flow' ) ); ?>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
			<?php $wl = Access::can_plan() ? Waitlist::for_day( $day ) : array(); ?>
			<?php $fill = Access::can_plan() ? Waitlist::fill_day( $day ) : array( 'freed' => 0, 'refilled' => 0 ); ?>
			<?php if ( $wl || $fill['freed'] || $fill['refilled'] ) : ?>
				<h2 class="zfa-h2"><?php esc_html_e( 'Waitlist', 'zeplanix-flow' ); ?></h2>
				<p class="zfa-meta" data-zf-fill><?php echo esc_html( Waitlist::fill_text( $fill, __( 'Waitlist on this day', 'zeplanix-flow' ) ) ); ?></p>
			<?php endif; ?>
			<?php if ( $wl ) : ?>
				<div class="zfa-table-wrap"><table class="zfa-table">
					<thead><tr><th><?php esc_html_e( 'Customer', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Service', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'When', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Status', 'zeplanix-flow' ); ?></th><th></th></tr></thead>
					<tbody>
					<?php foreach ( $wl as $w ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . (int) $w['dossier_id'] ) ) ); ?>"><?php echo esc_html( trim( $w['first_name'] . ' ' . $w['last_name'] ) ); ?></a><br><small><?php echo esc_html( $w['phone'] ); ?></small></td>
							<td><?php echo esc_html( (string) $w['item_name'] ); ?><?php echo (int) $w['party'] > 1 ? ' <span class="zfa-pill">' . esc_html( sprintf( /* translators: %d: persons */ _n( '%d person', '%d persons', (int) $w['party'], 'zeplanix-flow' ), (int) $w['party'] ) ) . '</span>' : ''; ?><?php echo $w['staff_name'] ? '<br><small>' . esc_html( $w['staff_name'] ) . '</small>' : ''; ?></td>
							<td><?php echo esc_html( Waitlist::part_label( $w['part'] ) ); ?></td>
							<td><span class="zfa-pill zfa-wl-<?php echo esc_attr( $w['status'] ); ?>"><?php echo esc_html( Waitlist::status_label( $w['status'] ) ); ?></span>
								<?php if ( 'offered' === $w['status'] && $w['offer_until_gmt'] ) : ?><br><small><?php echo esc_html( sprintf( /* translators: %s: time */ __( 'until %s', 'zeplanix-flow' ), wp_date( 'H:i', strtotime( $w['offer_until_gmt'] . ' UTC' ) ) ) ); ?></small><?php endif; ?></td>
							<td><?php if ( in_array( $w['status'], array( 'waiting', 'offered' ), true ) ) { self::action_button( 'appt', array( 'id' => 0, 'wl' => $w['id'], 'do' => 'wl_remove', 'day' => $day ), __( 'Remove', 'zeplanix-flow' ) ); } ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Acties op een afspraak. */
	public static function save_appt() {
		global $wpdb;
		$p   = self::guard( 'zeplanix_flow_appt', Access::WORK );
		$id  = absint( $p['id'] ?? 0 );
		$day = sanitize_text_field( $p['day'] ?? '' );
		$do  = sanitize_key( $p['do'] ?? '' );
		if ( 'wl_remove' === $do ) {
			if ( ! Access::can_plan() ) {
				wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
			}
			Waitlist::remove( absint( $p['wl'] ?? 0 ) );
			self::back( self::AGENDA, array( 'day' => $day, 'zfm' => 'done' ) );
		}
		$a   = B::get( $id );
		if ( ! $a ) {
			self::back( self::AGENDA, array( 'day' => $day ) );
		}
		if ( ! Access::can_act( $a, $do ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$set = null;
		if ( 'arrived' === $do ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . ' SET checked_in_gmt = %s WHERE id = %d AND checked_in_gmt IS NULL', Db::now(), $id ) );
			Util::audit( (int) $a['dossier_id'], 'appointment.checked_in', array( '_actor' => 'staff' ), 'appointment', $id );
		} elseif ( 'done' === $do || 'noshow' === $do ) {
			$set = 'done' === $do ? 'done' : 'no_show';
			$ok  = \Zeplanix\Flow\Domain\Workorders::appointment_can_close( $id, $set );
			if ( is_wp_error( $ok ) ) {
				self::back( self::AGENDA, array( 'day' => $day, 'zfe' => $ok->get_error_message() ) );
			}
			$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = %s, updated_gmt = %s WHERE id = %d AND status = 'confirmed'", $set, Db::now(), $id ) );
			if ( $n ) {
				Notify::cancel_queue( $id );
				Util::audit( (int) $a['dossier_id'], 'appointment.' . $set, array( '_actor' => 'staff' ), 'appointment', $id );
				if ( 'no_show' === $set ) {
					\Zeplanix\Flow\Domain\Workorders::on_no_show( $id );
				}
			}
		} elseif ( 'ask' === $do ) {
			B::ask_new_time( $id );
			self::back( self::AGENDA, array( 'day' => $day, 'zfm' => 'asked' ) );
		} elseif ( 'cancel' === $do ) {
			B::cancel( $id, 'staff' );
		}
		// "Overdragen aan een collega" voert niets meer meteen uit: dat loopt via het voorstel (save_cover).
		self::back( self::AGENDA, array( 'day' => $day, 'zfm' => 'done' ) );
	}

	/* ------------------------------------------------------------------ Diensten */

	/** Lijst + formulier. */
	public static function services() {
		if ( ! current_user_can( 'zeplanix_flow_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ) );
		}
		$edit = ( Req::has( 'edit' ) ? Req::int( 'edit' ) : null );
		$it   = $edit ? Catalog::get( $edit ) : null;
		wp_enqueue_media();
		$list = Catalog::all();
		$res  = self::resources();
		$it   = $it ?: array( 'id' => 0, 'name' => '', 'description' => '', 'category' => '', 'price_cents' => 0, 'duration' => 30, 'buffer_before' => 0, 'buffer_after' => 0, 'bookable' => 1, 'pay_mode' => 'none', 'deposit_type' => 'fixed', 'deposit_value' => 0, 'resource_id' => null, 'prep_text' => '', 'image_id' => null, 'location_mode' => 'shop', 'sort' => 0, 'seats' => 1, 'max_party' => 1, 'step' => 0, 'travel_minutes' => null, 'maintenance_months' => 0 );
		$euro = static function ( $c ) { return 0 === (int) $c ? '' : number_format_i18n( $c / 100, 0 === $c % 100 ? 0 : 2 ); };
		?>
		<div class="wrap zfa">
			<header class="zfa-head"><h1><?php esc_html_e( 'Services', 'zeplanix-flow' ); ?></h1>
				<a class="zfa-btn" href="<?php echo esc_url( Req::nav( admin_url( 'admin.php?page=' . self::SERVICES . '&edit=0' ) ) ); ?>"><?php esc_html_e( 'New service', 'zeplanix-flow' ); ?></a></header>
			<?php self::notice(); ?>
			<div class="zfa-split">
				<div class="zfa-table-wrap"><table class="zfa-table">
					<thead><tr><th><?php esc_html_e( 'Service', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Duration', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Price', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Online', 'zeplanix-flow' ); ?></th></tr></thead>
					<tbody>
					<?php if ( ! $list ) : ?><tr><td colspan="4" class="zfa-empty"><?php esc_html_e( 'No services yet. Add your first service.', 'zeplanix-flow' ); ?></td></tr><?php endif; ?>
					<?php foreach ( $list as $row ) : ?>
						<tr><td><a href="<?php echo esc_url( Req::nav( admin_url( 'admin.php?page=' . self::SERVICES . '&edit=' . (int) $row['id'] ) ) ); ?>"><b><?php echo esc_html( $row['name'] ); ?></b></a><?php echo $row['category'] ? '<br><small>' . esc_html( $row['category'] ) . '</small>' : ''; ?></td>
							<td><?php echo esc_html( (int) $row['duration'] . ' min' ); ?></td>
							<td><?php echo esc_html( Catalog::money( (int) $row['price_cents'] ) ); ?><?php echo 'none' !== $row['pay_mode'] ? '<br><small>' . esc_html( 'full' === $row['pay_mode'] ? __( 'Paid when booking', 'zeplanix-flow' ) : __( 'Deposit when booking', 'zeplanix-flow' ) ) . '</small>' : ''; ?></td>
							<td><?php echo $row['bookable'] ? '✓' : '–'; ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table></div>
				<?php if ( null !== $edit ) : ?>
				<form class="zfa-card zfa-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="zeplanix_flow_service"><input type="hidden" name="id" value="<?php echo esc_attr( (string) $it['id'] ); ?>">
					<?php wp_nonce_field( 'zeplanix_flow_service' ); ?>
					<h2><?php echo $it['id'] ? esc_html__( 'Edit service', 'zeplanix-flow' ) : esc_html__( 'New service', 'zeplanix-flow' ); ?></h2>
					<label class="zfa-field"><span><?php esc_html_e( 'Name', 'zeplanix-flow' ); ?></span><input type="text" name="name" required value="<?php echo esc_attr( $it['name'] ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Description (shown to customers)', 'zeplanix-flow' ); ?></span><textarea name="description" rows="3"><?php echo esc_textarea( (string) $it['description'] ); ?></textarea></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Category (optional)', 'zeplanix-flow' ); ?></span><input type="text" name="category" value="<?php echo esc_attr( $it['category'] ); ?>"></label>
					<div class="zfa-row">
						<label class="zfa-field"><span><?php esc_html_e( 'Duration (minutes)', 'zeplanix-flow' ); ?></span><input type="number" min="5" max="1440" step="5" name="duration" value="<?php echo esc_attr( (string) $it['duration'] ); ?>"></label>
						<label class="zfa-field"><span><?php esc_html_e( 'Price (€)', 'zeplanix-flow' ); ?></span><input type="text" inputmode="decimal" name="price" value="<?php echo esc_attr( $euro( (int) $it['price_cents'] ) ); ?>"></label>
					</div>
					<div class="zfa-row">
						<label class="zfa-field"><span><?php esc_html_e( 'Preparation time before (min)', 'zeplanix-flow' ); ?></span><input type="number" min="0" max="240" name="buffer_before" value="<?php echo esc_attr( (string) $it['buffer_before'] ); ?>"></label>
						<label class="zfa-field"><span><?php esc_html_e( 'Clean-up time after (min)', 'zeplanix-flow' ); ?></span><input type="number" min="0" max="240" name="buffer_after" value="<?php echo esc_attr( (string) $it['buffer_after'] ); ?>"></label>
					</div>
					<label class="zfa-field"><span><?php esc_html_e( 'Where', 'zeplanix-flow' ); ?></span><select name="location_mode">
						<option value="shop" <?php selected( $it['location_mode'], 'shop' ); ?>><?php esc_html_e( 'At your business', 'zeplanix-flow' ); ?></option>
						<option value="onsite" <?php selected( $it['location_mode'], 'onsite' ); ?>><?php esc_html_e( 'At the customer (on location)', 'zeplanix-flow' ); ?></option>
						<option value="both" <?php selected( $it['location_mode'], 'both' ); ?>><?php esc_html_e( 'Customer chooses', 'zeplanix-flow' ); ?></option></select></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Travel time on location (min, empty = general setting)', 'zeplanix-flow' ); ?></span><input type="number" min="0" max="240" step="5" name="travel_minutes" value="<?php echo isset( $it['travel_minutes'] ) && null !== $it['travel_minutes'] ? esc_attr( (string) (int) $it['travel_minutes'] ) : ''; ?>" placeholder="<?php echo esc_attr( (string) (int) Util::setting( 'travel_minutes' ) ); ?>"></label>
					<fieldset class="zfa-field"><legend><?php esc_html_e( 'Group or table bookings', 'zeplanix-flow' ); ?></legend>
						<div class="zfa-row">
							<label class="zfa-field"><span><?php esc_html_e( 'Places per time slot', 'zeplanix-flow' ); ?></span><input type="number" min="1" max="500" name="seats" value="<?php echo esc_attr( (string) (int) ( $it['seats'] ?? 1 ) ); ?>"></label>
							<label class="zfa-field"><span><?php esc_html_e( 'Max. persons per booking', 'zeplanix-flow' ); ?></span><input type="number" min="1" max="500" name="max_party" value="<?php echo esc_attr( (string) (int) ( $it['max_party'] ?? 1 ) ); ?>"></label>
							<label class="zfa-field"><span><?php esc_html_e( 'Start every (min, empty = automatic)', 'zeplanix-flow' ); ?></span><input type="number" min="0" max="240" step="5" name="step" value="<?php echo (int) ( $it['step'] ?? 0 ) ? esc_attr( (string) (int) $it['step'] ) : ''; ?>"></label>
						</div>
						<small><?php esc_html_e( 'Leave places at 1 for normal appointments. For a group class or tables, enter how many places there are: bookings then share them and the price is per person.', 'zeplanix-flow' ); ?></small>
					</fieldset>
					<?php
					// C6: meerdere middelen per dienst. Een gekoppeld middel dat buiten gebruik ging, blijft zichtbaar en aangevinkt
					// (anders zou bewaren het stil weghalen en werd de dienst boekbaar zonder dat middel).
					$linked = $it['id'] ? (array) Catalog::resources( (int) $it['id'] ) : array();
					$opts   = self::resource_options( $res, $linked );
					?>
					<?php if ( $opts ) : ?>
					<fieldset class="zfa-field" data-zfa-resources><legend><?php esc_html_e( 'Needs room or equipment', 'zeplanix-flow' ); ?></legend>
						<input type="hidden" name="resource_ids[]" value="0">
						<?php foreach ( $opts as $r ) : ?>
							<label class="zfa-check"><input type="checkbox" name="resource_ids[]" value="<?php echo esc_attr( (string) $r['id'] ); ?>" <?php checked( in_array( (int) $r['id'], $linked, true ) ); ?>><span><?php echo esc_html( 'active' === $r['status'] ? $r['name'] : sprintf( /* translators: %s: room or equipment */ __( '%s (not in use)', 'zeplanix-flow' ), $r['name'] ) ); ?></span></label>
						<?php endforeach; ?>
						<p class="zfa-meta"><?php esc_html_e( 'All ticked rooms and equipment must be free at the same time.', 'zeplanix-flow' ); ?></p>
					</fieldset>
					<?php endif; ?>
					<label class="zfa-field"><span><?php esc_html_e( 'Maintenance every … months (empty = no regular maintenance)', 'zeplanix-flow' ); ?></span><input type="number" min="0" max="120" name="maintenance_months" value="<?php echo (int) ( $it['maintenance_months'] ?? 0 ) ? esc_attr( (string) (int) $it['maintenance_months'] ) : ''; ?>"></label>
					<p class="zfa-meta"><?php esc_html_e( 'After a completed work order with this service, Flow keeps track of the next maintenance and shows it in Today before it is due.', 'zeplanix-flow' ); ?></p>
					<label class="zfa-field"><span><?php esc_html_e( 'Good to know (in confirmation and reminder)', 'zeplanix-flow' ); ?></span><textarea name="prep_text" rows="2"><?php echo esc_textarea( (string) $it['prep_text'] ); ?></textarea></label>
					<div class="zfa-field"><span><?php esc_html_e( 'Photo', 'zeplanix-flow' ); ?></span>
						<input type="hidden" name="image_id" value="<?php echo esc_attr( (string) $it['image_id'] ); ?>" data-zfa-img>
						<div data-zfa-img-prev><?php echo $it['image_id'] ? wp_get_attachment_image( (int) $it['image_id'], 'thumbnail' ) : ''; ?></div>
						<button type="button" class="zfa-btn zfa-sub" data-zfa-img-pick><?php esc_html_e( 'Choose photo', 'zeplanix-flow' ); ?></button></div>
					<label class="zfa-check"><input type="checkbox" name="bookable" value="1" <?php checked( (int) $it['bookable'], 1 ); ?>><span><?php esc_html_e( 'Customers can book this service online', 'zeplanix-flow' ); ?></span></label>
					<fieldset class="zfa-field"><legend><?php esc_html_e( 'Payment when booking', 'zeplanix-flow' ); ?> <span class="zfa-pill">Pro</span></legend>
						<select name="pay_mode"><option value="none" <?php selected( $it['pay_mode'], 'none' ); ?>><?php esc_html_e( 'No payment online', 'zeplanix-flow' ); ?></option>
						<option value="deposit" <?php selected( $it['pay_mode'], 'deposit' ); ?>><?php esc_html_e( 'Deposit', 'zeplanix-flow' ); ?></option>
						<option value="full" <?php selected( $it['pay_mode'], 'full' ); ?>><?php esc_html_e( 'Full amount', 'zeplanix-flow' ); ?></option></select>
						<div class="zfa-row"><label class="zfa-field"><span><?php esc_html_e( 'Deposit', 'zeplanix-flow' ); ?></span><input type="text" inputmode="decimal" name="deposit_value" value="<?php echo esc_attr( 'percent' === $it['deposit_type'] ? (string) $it['deposit_value'] : $euro( (int) $it['deposit_value'] ) ); ?>"></label>
						<label class="zfa-field"><span>&nbsp;</span><select name="deposit_type"><option value="fixed" <?php selected( $it['deposit_type'], 'fixed' ); ?>>€</option><option value="percent" <?php selected( $it['deposit_type'], 'percent' ); ?>>%</option></select></label></div>
					</fieldset>
					<p><button class="zfa-btn" type="submit"><?php esc_html_e( 'Save', 'zeplanix-flow' ); ?></button>
					<?php if ( $it['id'] ) : ?> <button class="zfa-btn zfa-sub" type="submit" name="archive" value="1"><?php esc_html_e( 'Remove', 'zeplanix-flow' ); ?></button><?php endif; ?></p>
				</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/** Dienst bewaren of verwijderen. */
	public static function save_service() {
		$p = self::guard( 'zeplanix_flow_service' );
		if ( ! empty( $p['archive'] ) && ! empty( $p['id'] ) ) {
			Catalog::archive( absint( $p['id'] ) );
			self::back( self::SERVICES, array( 'zfm' => 'archived' ) );
		}
		$r = Catalog::save( $p );
		if ( is_wp_error( $r ) ) {
			self::back( self::SERVICES, array( 'edit' => absint( $p['id'] ?? 0 ), 'zfe' => $r->get_error_message() ) );
		}
		self::back( self::SERVICES, array( 'zfm' => 'saved', 'edit' => $r ) );
	}

	/* ------------------------------------------------------------------ Team */

	/**
	 * Keuzes voor het dienstformulier (C6): actieve middelen plus de gekoppelde die buiten gebruik zijn.
	 *
	 * @param array $active Actieve middelen.
	 * @param int[] $linked Ids gekoppeld aan de dienst.
	 * @return array
	 */
	private static function resource_options( array $active, array $linked ) {
		global $wpdb;
		$have  = array_map( 'intval', wp_list_pluck( $active, 'id' ) );
		$extra = array_values( array_diff( array_map( 'intval', $linked ), $have ) );
		if ( ! $extra ) {
			return $active;
		}
		$ph   = implode( ', ', array_fill( 0, count( $extra ), '%d' ) );
		$more = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'resources' ) . " WHERE id IN ({$ph}) ORDER BY name", $extra ), ARRAY_A ) ?: array();
		return array_merge( $active, $more );
	}

	/** Middelen (ruimtes, toestellen). */
	private static function resources() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . Db::t( 'resources' ) . " WHERE status = 'active' ORDER BY name", ARRAY_A ) ?: array();
	}

	/** Middelen die vandaag buiten gebruik staan: [ id => true ]. */
	private static function down_today() {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT resource_id FROM ' . Db::t( 'exceptions' ) . ' WHERE resource_id IS NOT NULL AND day = %s', wp_date( 'Y-m-d' ) ) ) ?: array();
		return array_fill_keys( array_map( 'intval', $ids ), true );
	}

	/** Team, werktijden, vestigingen, uitval. */
	public static function team() {
		if ( ! Access::can_plan() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ) );
		}
		$edit    = ( Req::has( 'edit' ) ? Req::int( 'edit' ) : null );
		$absent  = Req::arg( 'absent', '' );
		$staff   = Staff::all();
		$m       = $edit ? Staff::get( $edit ) : null;
		$m       = $m ?: array( 'id' => 0, 'name' => '', 'email' => '', 'phone' => '', 'role_label' => '', 'color' => '', 'weekly' => array(), 'services' => array(), 'location_id' => null );
		$items   = Catalog::all();
		$locs    = Staff::locations();
		$days    = array( 1 => __( 'Monday', 'zeplanix-flow' ), 2 => __( 'Tuesday', 'zeplanix-flow' ), 3 => __( 'Wednesday', 'zeplanix-flow' ), 4 => __( 'Thursday', 'zeplanix-flow' ), 5 => __( 'Friday', 'zeplanix-flow' ), 6 => __( 'Saturday', 'zeplanix-flow' ), 7 => __( 'Sunday', 'zeplanix-flow' ) );
		?>
		<div class="wrap zfa">
			<header class="zfa-head"><h1><?php esc_html_e( 'Team', 'zeplanix-flow' ); ?></h1>
				<a class="zfa-btn" href="<?php echo esc_url( Req::nav( admin_url( 'admin.php?page=' . self::TEAM . '&edit=0' ) ) ); ?>"><?php esc_html_e( 'New team member', 'zeplanix-flow' ); ?></a></header>
			<?php self::notice(); ?>
			<?php if ( '' !== $absent ) : ?>
				<?php self::affected_view( $absent ); ?>
			<?php endif; ?>
			<div class="zfa-split">
				<div>
					<div class="zfa-table-wrap"><table class="zfa-table">
						<thead><tr><th><?php esc_html_e( 'Name', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Services', 'zeplanix-flow' ); ?></th></tr></thead><tbody>
						<?php if ( ! $staff ) : ?><tr><td colspan="2" class="zfa-empty"><?php esc_html_e( 'Add yourself or your first team member to start taking bookings.', 'zeplanix-flow' ); ?></td></tr><?php endif; ?>
						<?php foreach ( $staff as $s ) : ?>
							<tr><td><a href="<?php echo esc_url( Req::nav( admin_url( 'admin.php?page=' . self::TEAM . '&edit=' . (int) $s['id'] ) ) ); ?>"><b><?php echo esc_html( $s['name'] ); ?></b></a><?php echo $s['role_label'] ? '<br><small>' . esc_html( $s['role_label'] ) . '</small>' : ''; ?></td><td><?php echo esc_html( (string) count( $s['services'] ) ); ?></td></tr>
						<?php endforeach; ?>
					</tbody></table></div>

					<?php if ( $staff ) : ?>
					<form class="zfa-card zfa-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="zeplanix_flow_absence"><?php wp_nonce_field( 'zeplanix_flow_absence' ); ?>
						<h2><?php esc_html_e( 'Sick or absent', 'zeplanix-flow' ); ?></h2>
						<p class="zfa-meta"><?php esc_html_e( 'Flow closes the agenda for these days and shows which appointments are affected, with colleagues who are free at the same time.', 'zeplanix-flow' ); ?></p>
						<label class="zfa-field"><span><?php esc_html_e( 'Who', 'zeplanix-flow' ); ?></span><select name="staff_id"><?php foreach ( $staff as $s ) : ?><option value="<?php echo esc_attr( (string) $s['id'] ); ?>"><?php echo esc_html( $s['name'] ); ?></option><?php endforeach; ?></select></label>
						<div class="zfa-row"><label class="zfa-field"><span><?php esc_html_e( 'From', 'zeplanix-flow' ); ?></span><input type="date" name="from" required value="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>"></label>
						<label class="zfa-field"><span><?php esc_html_e( 'Until', 'zeplanix-flow' ); ?></span><input type="date" name="to" required value="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>"></label></div>
						<label class="zfa-field"><span><?php esc_html_e( 'Note (internal)', 'zeplanix-flow' ); ?></span><input type="text" name="note"></label>
						<p><button class="zfa-btn" type="submit"><?php esc_html_e( 'Mark absent and show affected appointments', 'zeplanix-flow' ); ?></button></p>
					</form>
					<?php endif; ?>

					<section class="zfa-card">
						<h2><?php esc_html_e( 'Locations', 'zeplanix-flow' ); ?></h2>
						<?php foreach ( $locs as $l ) : ?><p><b><?php echo esc_html( $l['name'] ); ?></b> · <?php echo esc_html( trim( $l['street'] . ', ' . $l['postcode'] . ' ' . $l['city'], ' ,' ) ); ?></p><?php endforeach; ?>
						<form class="zfa-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="zeplanix_flow_location"><?php wp_nonce_field( 'zeplanix_flow_location' ); ?>
							<div class="zfa-row"><label class="zfa-field"><span><?php esc_html_e( 'Name', 'zeplanix-flow' ); ?></span><input type="text" name="name" required></label>
							<label class="zfa-field"><span><?php esc_html_e( 'Street and number', 'zeplanix-flow' ); ?></span><input type="text" name="street"></label></div>
							<div class="zfa-row"><label class="zfa-field"><span><?php esc_html_e( 'Postcode', 'zeplanix-flow' ); ?></span><input type="text" name="postcode"></label>
							<label class="zfa-field"><span><?php esc_html_e( 'City', 'zeplanix-flow' ); ?></span><input type="text" name="city"></label></div>
							<p><button class="zfa-btn zfa-sub" type="submit"><?php esc_html_e( 'Add location', 'zeplanix-flow' ); ?></button></p>
						</form>
					</section>

					<section class="zfa-card">
						<h2><?php esc_html_e( 'Rooms and equipment', 'zeplanix-flow' ); ?></h2>
						<?php $down_today = self::down_today(); ?>
						<?php foreach ( self::resources() as $r ) : ?>
							<p data-zf-resource="<?php echo (int) $r['id']; ?>"><b><?php echo esc_html( $r['name'] ); ?></b> · <?php echo esc_html( sprintf( /* translators: %d: capacity */ __( '%d at the same time', 'zeplanix-flow' ), (int) $r['capacity'] ) ); ?>
							<?php if ( isset( $down_today[ (int) $r['id'] ] ) ) : ?>
								<span class="zfa-pill zfa-wl-missed" data-zf-down><?php esc_html_e( 'Out of order today', 'zeplanix-flow' ); ?></span>
								<?php self::action_button( 'resource', array( 'id' => $r['id'], 'do' => 'up' ), __( 'Back in use', 'zeplanix-flow' ) ); ?>
							<?php else : ?>
								<?php self::action_button( 'resource', array( 'id' => $r['id'], 'do' => 'down' ), __( 'Out of order today', 'zeplanix-flow' ) ); ?>
							<?php endif; ?></p>
						<?php endforeach; ?>
						<form class="zfa-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="zeplanix_flow_resource"><?php wp_nonce_field( 'zeplanix_flow_resource' ); ?>
							<div class="zfa-row"><label class="zfa-field"><span><?php esc_html_e( 'Name', 'zeplanix-flow' ); ?></span><input type="text" name="name" required placeholder="<?php esc_attr_e( 'Treatment room 1', 'zeplanix-flow' ); ?>"></label>
							<label class="zfa-field"><span><?php esc_html_e( 'How many at the same time', 'zeplanix-flow' ); ?></span><input type="number" min="1" max="99" name="capacity" value="1"></label></div>
							<p><button class="zfa-btn zfa-sub" type="submit"><?php esc_html_e( 'Add', 'zeplanix-flow' ); ?></button></p>
						</form>
					</section>
				</div>

				<?php if ( null !== $edit ) : ?>
				<form class="zfa-card zfa-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="zeplanix_flow_staff"><input type="hidden" name="id" value="<?php echo esc_attr( (string) $m['id'] ); ?>">
					<?php wp_nonce_field( 'zeplanix_flow_staff' ); ?>
					<h2><?php echo $m['id'] ? esc_html( $m['name'] ) : esc_html__( 'New team member', 'zeplanix-flow' ); ?></h2>
					<div class="zfa-row"><label class="zfa-field"><span><?php esc_html_e( 'Name', 'zeplanix-flow' ); ?></span><input type="text" name="name" required value="<?php echo esc_attr( $m['name'] ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Role (shown to customers)', 'zeplanix-flow' ); ?></span><input type="text" name="role_label" value="<?php echo esc_attr( $m['role_label'] ); ?>"></label></div>
					<div class="zfa-row"><label class="zfa-field"><span><?php esc_html_e( 'Email (for arrival messages)', 'zeplanix-flow' ); ?></span><input type="email" name="email" value="<?php echo esc_attr( $m['email'] ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Phone', 'zeplanix-flow' ); ?></span><input type="tel" name="phone" value="<?php echo esc_attr( $m['phone'] ); ?>"></label></div>
					<?php if ( count( $locs ) > 1 ) : ?>
					<label class="zfa-field"><span><?php esc_html_e( 'Location', 'zeplanix-flow' ); ?></span><select name="location_id"><option value="0">–</option><?php foreach ( $locs as $l ) : ?><option value="<?php echo esc_attr( (string) $l['id'] ); ?>" <?php selected( (int) $m['location_id'], (int) $l['id'] ); ?>><?php echo esc_html( $l['name'] ); ?></option><?php endforeach; ?></select></label>
					<?php endif; ?>
					<fieldset class="zfa-field"><legend><?php esc_html_e( 'Working hours', 'zeplanix-flow' ); ?></legend>
						<table class="zfa-hours">
						<?php foreach ( $days as $n => $label ) : ?>
							<?php $r = $m['weekly'][ $n ] ?? array(); ?>
							<tr><th scope="row"><?php echo esc_html( $label ); ?></th>
							<?php for ( $i = 0; $i < 2; $i++ ) : ?>
								<td><input type="time" name="weekly[<?php echo (int) $n; ?>][<?php echo (int) $i; ?>][0]" value="<?php echo esc_attr( $r[ $i ][0] ?? '' ); ?>" aria-label="<?php echo esc_attr( $label . ' ' . __( 'from', 'zeplanix-flow' ) ); ?>"> – <input type="time" name="weekly[<?php echo (int) $n; ?>][<?php echo (int) $i; ?>][1]" value="<?php echo esc_attr( $r[ $i ][1] ?? '' ); ?>" aria-label="<?php echo esc_attr( $label . ' ' . __( 'until', 'zeplanix-flow' ) ); ?>"></td>
							<?php endfor; ?></tr>
						<?php endforeach; ?>
						</table>
						<p class="zfa-meta"><?php esc_html_e( 'Two blocks per day, for example 09:00–12:30 and 13:30–18:00. Leave empty for a day off.', 'zeplanix-flow' ); ?></p>
					</fieldset>
					<fieldset class="zfa-field"><legend><?php esc_html_e( 'Services this person does', 'zeplanix-flow' ); ?></legend>
						<?php if ( ! $items ) : ?><p class="zfa-meta"><?php esc_html_e( 'Add services first.', 'zeplanix-flow' ); ?></p><?php endif; ?>
						<?php foreach ( $items as $it ) : ?>
							<label class="zfa-check"><input type="checkbox" name="services[]" value="<?php echo esc_attr( (string) $it['id'] ); ?>" <?php checked( in_array( (int) $it['id'], $m['services'], true ) ); ?>><span><?php echo esc_html( $it['name'] ); ?></span></label>
						<?php endforeach; ?>
					</fieldset>
					<?php if ( $m['id'] && current_user_can( Access::OWNER ) ) : ?>
						<?php
						$linked = (int) ( $m['user_id'] ?? 0 );
						$users  = get_users( array( 'role__in' => array( 'administrator', 'shop_manager', Access::ROLE_PLANNER, Access::ROLE_STAFF ), 'fields' => array( 'ID', 'display_name', 'user_email' ), 'number' => 200 ) );
						?>
						<fieldset class="zfa-field"><legend><?php esc_html_e( 'Login and rights', 'zeplanix-flow' ); ?></legend>
							<label class="zfa-field"><span><?php esc_html_e( 'This person logs in as', 'zeplanix-flow' ); ?></span><select name="user_link">
								<option value="0"><?php esc_html_e( 'No login (only in the schedule)', 'zeplanix-flow' ); ?></option>
								<?php foreach ( $users as $u ) : ?><option value="<?php echo esc_attr( (string) $u->ID ); ?>" <?php selected( $linked, (int) $u->ID ); ?>><?php echo esc_html( $u->display_name . ' · ' . $u->user_email ); ?></option><?php endforeach; ?>
								<?php if ( ! $linked ) : ?><option value="new_staff"><?php esc_html_e( 'Create a login: team member (sees only own appointments)', 'zeplanix-flow' ); ?></option>
								<option value="new_planner"><?php esc_html_e( 'Create a login: planner (all files and the full schedule, no settings or costs)', 'zeplanix-flow' ); ?></option><?php endif; ?>
							</select></label>
							<small><?php esc_html_e( 'A new login gets an email to choose a password. Team members see only their own appointments and files, and can only mark arrived, done or no-show.', 'zeplanix-flow' ); ?></small>
						</fieldset>
					<?php endif; ?>
					<?php if ( $m['id'] ) : ?>
						<?php $cal = Calendar::status( (int) $m['id'] ); ?>
						<fieldset class="zfa-field zfa-cal"><legend><?php esc_html_e( 'Calendar (Google, Outlook, Apple)', 'zeplanix-flow' ); ?></legend>
							<label class="zfa-field"><span><?php esc_html_e( 'Subscribe to this link in your calendar app to see your Flow appointments there', 'zeplanix-flow' ); ?></span>
								<input type="text" readonly value="<?php echo esc_attr( Calendar::feed_url( (int) $m['id'] ) ); ?>" onclick="this.select()"></label>
							<p><button class="zfa-btn zfa-sub" type="submit" name="rotate_feed" value="1"><?php esc_html_e( 'Make a new link (the old one stops working)', 'zeplanix-flow' ); ?></button></p>
							<label class="zfa-field"><span><?php esc_html_e( 'Busy times from your own calendar: paste its secret address in iCal format', 'zeplanix-flow' ); ?></span>
								<input type="url" name="ical_url" value="" autocomplete="off" placeholder="<?php echo esc_attr( $cal['set'] ? __( 'Set. Leave empty to keep it.', 'zeplanix-flow' ) : 'https://calendar.google.com/calendar/ical/…/basic.ics' ); ?>"></label>
							<small><?php esc_html_e( 'Google: Settings › your calendar › Secret address in iCal format. Outlook: Settings › Calendar › Shared calendars › Publish a calendar › ICS. Only busy times are stored, never titles.', 'zeplanix-flow' ); ?></small>
							<?php if ( $cal['set'] ) : ?>
								<p class="zfa-meta">
									<?php if ( $cal['error'] ) : ?>
										<span class="zfa-pill zfa-wl-missed"><?php esc_html_e( 'Problem', 'zeplanix-flow' ); ?></span> <?php echo esc_html( $cal['error'] ); ?> <?php esc_html_e( 'The last good copy is still used.', 'zeplanix-flow' ); ?>
									<?php elseif ( $cal['synced'] ) : ?>
										<span class="zfa-pill zfa-wl-booked"><?php esc_html_e( 'Connected', 'zeplanix-flow' ); ?></span> <?php echo esc_html( sprintf( /* translators: %s: time */ __( 'Last checked %s', 'zeplanix-flow' ), wp_date( get_option( 'time_format' ), strtotime( $cal['synced'] . ' UTC' ) ) ) ); ?>
									<?php endif; ?>
								</p>
								<p><button class="zfa-btn zfa-sub" type="submit" name="sync_ical" value="1"><?php esc_html_e( 'Check now', 'zeplanix-flow' ); ?></button>
								<label class="zfa-check"><input type="checkbox" name="remove_ical" value="1"><span><?php esc_html_e( 'Disconnect this calendar', 'zeplanix-flow' ); ?></span></label></p>
							<?php endif; ?>
						</fieldset>
					<?php endif; ?>
					<p><button class="zfa-btn" type="submit"><?php esc_html_e( 'Save', 'zeplanix-flow' ); ?></button>
					<?php if ( $m['id'] ) : ?> <button class="zfa-btn zfa-sub" type="submit" name="archive" value="1"><?php esc_html_e( 'Remove', 'zeplanix-flow' ); ?></button><?php endif; ?></p>
				</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ Uitval: voorstel, nakijken, bevestigen */

	/** Sleutel van het concept per planner en afspraak (zo zien twee planners elkaars concept niet). */
	private static function cover_key( $id ) {
		return 'zf_cover_' . get_current_user_id() . '_' . (int) $id;
	}

	/** Datum en uur van een UTC-tijdstip in de taal van de site. */
	private static function when_ts( $ts ) {
		return wp_date( get_option( 'date_format' ) . ' · ' . get_option( 'time_format' ), (int) $ts );
	}

	/**
	 * Mogelijke oplossingen voor één getroffen afspraak, elk met een conceptbericht.
	 * Volgorde: overdragen op hetzelfde moment, de eerstvolgende 3 vrije momenten bij collega's, klant laat kiezen.
	 *
	 * @param array $a Afspraak.
	 * @return array [ key => [ type, staff, start, label, subject, text ] ]
	 */
	public static function cover_options( array $a ) {
		$absent = (string) $a['staff_name'];
		$first  = (string) $a['first_name'];
		$when   = Notify::when( $a );
		$start  = strtotime( $a['start_gmt'] . ' UTC' );
		$down   = (bool) Tasks::down_names( $a ); // Valt die dag ook een middel uit (samengevoegde taak), dan zegt het concept dat ook.
		$out    = array();
		foreach ( B::replacements( $a ) as $m ) {
			$out[ 'give:' . $m['id'] ] = array(
				'type'    => 'give',
				'staff'   => (int) $m['id'],
				'start'   => $start,
				/* translators: %s: colleague */
				'label'   => sprintf( __( 'Give to %s at the same time', 'zeplanix-flow' ), $m['name'] ),
				'subject' => __( 'Change to your appointment', 'zeplanix-flow' ),
				/* translators: 1: customer first name, 2: absent team member, 3: date and time, 4: colleague */
				'text'    => sprintf( __( "Hello %1\$s,\n\nUnfortunately %2\$s cannot be there for your appointment on %3\$s. %4\$s will take over at the same time, so you do not need to do anything.\n\nWe are sorry for the change.", 'zeplanix-flow' ), $first, $absent, $when, $m['name'] ),
				'name'    => $m['name'],
			);
		}
		foreach ( B::alternatives( $a, 3 ) as $s ) {
			$ts                                        = strtotime( $s['start'] );
			$out[ 'move:' . $ts . ':' . $s['staff_id'] ] = array(
				'type'    => 'move',
				'staff'   => (int) $s['staff_id'],
				'start'   => $ts,
				/* translators: 1: date and time, 2: colleague */
				'label'   => sprintf( __( 'Move to %1$s with %2$s', 'zeplanix-flow' ), self::when_ts( $ts ), $s['name'] ),
				'subject' => __( 'Your appointment has been moved', 'zeplanix-flow' ),
				'text'    => $down
					/* translators: 1: customer first name, 2: absent team member, 3: old date and time, 4: new date and time, 5: colleague */
					? sprintf( __( "Hello %1\$s,\n\nUnfortunately %2\$s cannot be there for your appointment on %3\$s, and equipment we need is out of order that day. We have planned you on %4\$s with %5\$s instead. Does this not suit you? Use the button below to choose another time.\n\nWe are sorry for the change.", 'zeplanix-flow' ), $first, $absent, $when, self::when_ts( $ts ), $s['name'] )
					/* translators: 1: customer first name, 2: absent team member, 3: old date and time, 4: new date and time, 5: colleague */
					: sprintf( __( "Hello %1\$s,\n\nUnfortunately %2\$s cannot be there for your appointment on %3\$s. We have planned you on %4\$s with %5\$s instead. Does this not suit you? Use the button below to choose another time.\n\nWe are sorry for the change.", 'zeplanix-flow' ), $first, $absent, $when, self::when_ts( $ts ), $s['name'] ),
				'name'    => $s['name'],
			);
		}
		$out['ask'] = array(
			'type'    => 'ask',
			'staff'   => 0,
			'start'   => $start,
			'label'   => __( 'Let the customer choose a new time', 'zeplanix-flow' ),
			'subject' => __( 'Please choose a new time for your appointment', 'zeplanix-flow' ),
			'text'    => $down
				/* translators: 1: customer first name, 2: date and time, 3: absent team member */
				? sprintf( __( "Hello %1\$s,\n\nUnfortunately your appointment on %2\$s cannot go ahead because %3\$s is absent and equipment we need is out of order. We are sorry. Please choose a new time that suits you with the button below.", 'zeplanix-flow' ), $first, $when, $absent )
				/* translators: 1: customer first name, 2: date and time, 3: absent team member */
				: sprintf( __( "Hello %1\$s,\n\nUnfortunately your appointment on %2\$s cannot go ahead because %3\$s is absent. We are sorry. Please choose a new time that suits you with the button below.", 'zeplanix-flow' ), $first, $when, $absent ),
			'name'    => '',
		);
		return $out;
	}

	/** Wat er gebeurt als de planner bevestigt (één zin). */
	private static function cover_summary( array $a, array $o ) {
		$who = trim( $a['first_name'] . ' ' . $a['last_name'] );
		if ( 'give' === $o['type'] ) {
			/* translators: 1: customer, 2: date and time, 3: absent team member, 4: colleague */
			return sprintf( __( 'The appointment of %1$s on %2$s moves from %3$s to %4$s, at the same time.', 'zeplanix-flow' ), $who, Notify::when( $a ), $a['staff_name'], $o['name'] );
		}
		if ( 'move' === $o['type'] ) {
			/* translators: 1: customer, 2: old date and time, 3: new date and time, 4: colleague */
			return sprintf( __( 'The appointment of %1$s moves from %2$s to %3$s with %4$s.', 'zeplanix-flow' ), $who, Notify::when( $a ), self::when_ts( $o['start'] ), $o['name'] );
		}
		/* translators: 1: customer, 2: date and time */
		return sprintf( __( 'The appointment of %1$s on %2$s gets the status "needs a new time" and the customer is asked to choose a new time.', 'zeplanix-flow' ), $who, Notify::when( $a ) );
	}

	/** Getroffen afspraken na een afwezigheid: per afspraak een voorstel met conceptbericht. Niets wordt meteen uitgevoerd. */
	private static function affected_view( $absent ) {
		$parts = explode( '_', $absent );
		if ( 3 !== count( $parts ) ) {
			return;
		}
		list( $sid, $from, $to ) = $parts;
		$list                    = B::affected( absint( $sid ), $from, $to );
		$asked                   = B::waiting_for_customer( absint( $sid ), $from, $to );
		$who                     = Staff::get( absint( $sid ) );
		$review                  = Req::int( 'review' );
		$cards                   = array();
		$open                    = 0;
		foreach ( $list as $row ) {
			$a     = $row['appointment'];
			$opts  = 'confirmed' === $a['status'] ? self::cover_options( $a ) : array();
			$give  = array_filter( $opts, static function ( $o ) { return 'give' === $o['type']; } );
			$open += $give ? 0 : 1;
			$cards[] = array( 'a' => $a, 'opts' => $opts, 'proposal' => $give ? (string) key( $give ) : 'ask', 'solved' => (bool) $give );
		}
		$draft = $review ? get_transient( self::cover_key( $review ) ) : false;
		?>
		<section class="zfa-card zfa-cover" data-zf-cover>
			<h2><?php echo esc_html( sprintf( /* translators: 1: name, 2: count */ __( 'Affected appointments of %1$s: %2$d', 'zeplanix-flow' ), $who ? $who['name'] : '', count( $list ) ) ); ?></h2>
			<?php if ( ! $list ) : ?><p class="zfa-meta"><?php esc_html_e( 'No appointments are affected.', 'zeplanix-flow' ); ?></p><?php endif; ?>
			<?php if ( $list ) : ?>
				<p class="zfa-meta"><?php esc_html_e( 'Flow changes nothing on its own. Per appointment you see a proposal and a draft message. Check it, adjust it if needed and confirm: only then is the change saved and the message sent.', 'zeplanix-flow' ); ?></p>
				<p class="zfa-note <?php echo $open ? 'zfa-warn' : 'zfa-ok'; ?>" data-zf-open="<?php echo (int) $open; ?>"><?php echo esc_html( sprintf( /* translators: 1: appointments still to decide, 2: without a colleague */ __( 'Still to decide: %1$d. Without a colleague free at the same time (no solution yet): %2$d.', 'zeplanix-flow' ), count( $list ), $open ) ); ?></p>
			<?php endif; ?>

			<?php
			if ( $review && is_array( $draft ) ) :
				$ra = B::get( $review );
				if ( $ra ) :
					?>
				<div class="zfa-review" id="zf-review" data-zf-review>
					<h3><?php esc_html_e( 'Check and confirm', 'zeplanix-flow' ); ?></h3>
					<p><b><?php esc_html_e( 'Change', 'zeplanix-flow' ); ?>:</b> <?php echo esc_html( self::cover_summary( $ra, $draft['option'] ) ); ?></p>
					<p><b><?php echo esc_html( sprintf( /* translators: 1: customer, 2: email */ __( 'Message to %1$s (%2$s)', 'zeplanix-flow' ), trim( $ra['first_name'] . ' ' . $ra['last_name'] ), $ra['email'] ) ); ?>:</b></p>
					<div class="zfa-mail"><p><b><?php echo esc_html( $draft['subject'] ); ?></b></p><?php echo wp_kses_post( wpautop( esc_html( $draft['text'] ) ) ); ?>
						<p class="zfa-meta"><?php esc_html_e( 'Flow adds the appointment details and a button for the customer below the message.', 'zeplanix-flow' ); ?></p></div>
					<p>
						<?php self::action_button( 'cover', array( 'id' => $review, 'do' => 'confirm', 'absent' => $absent ), __( 'Confirm and send', 'zeplanix-flow' ), 'zfa-btn' ); ?>
						<a class="zfa-btn zfa-sub" href="<?php echo esc_url( Req::nav( admin_url( 'admin.php?page=' . self::TEAM . '&absent=' . rawurlencode( $absent ) . '#zf-appt-' . $review ) ) ); ?>"><?php esc_html_e( 'Edit', 'zeplanix-flow' ); ?></a>
						<?php self::action_button( 'cover', array( 'id' => $review, 'do' => 'discard', 'absent' => $absent ), _x( 'Cancel', 'discard a proposal', 'zeplanix-flow' ) ); ?>
					</p>
				</div>
					<?php
				endif;
			endif;
			?>

			<?php foreach ( $cards as $c ) : ?>
				<?php
				$a      = $c['a'];
				$saved  = get_transient( self::cover_key( (int) $a['id'] ) );
				$choice = is_array( $saved ) && isset( $c['opts'][ $saved['key'] ] ) ? $saved['key'] : $c['proposal'];
				$cur    = $c['opts'][ $choice ] ?? null;
				$subj   = is_array( $saved ) && $saved['key'] === $choice ? $saved['subject'] : ( $cur ? $cur['subject'] : '' );
				$text   = is_array( $saved ) && $saved['key'] === $choice ? $saved['text'] : ( $cur ? $cur['text'] : '' );
				$drafts = array();
				foreach ( $c['opts'] as $k => $o ) {
					$drafts[ $k ] = array( 's' => $o['subject'], 't' => $o['text'] );
				}
				?>
				<div class="zfa-affected" id="zf-appt-<?php echo (int) $a['id']; ?>" data-zf-appt="<?php echo (int) $a['id']; ?>">
					<p><b><?php echo esc_html( Notify::when( $a ) ); ?></b> · <?php echo esc_html( trim( $a['first_name'] . ' ' . $a['last_name'] ) ); ?> · <?php echo esc_html( (string) $a['item_name'] ); ?>
						<?php if ( 'confirmed' !== $a['status'] ) : ?>
							<span class="zfa-pill zfa-st-<?php echo esc_attr( $a['status'] ); ?>"><?php echo esc_html( B::status_label( $a['status'] ) ); ?></span>
						<?php elseif ( $c['solved'] ) : ?>
							<span class="zfa-pill zfa-wl-booked"><?php esc_html_e( 'Proposal ready', 'zeplanix-flow' ); ?></span>
						<?php else : ?>
							<span class="zfa-pill zfa-wl-missed" data-zf-nosolution><?php esc_html_e( 'No solution yet', 'zeplanix-flow' ); ?></span>
						<?php endif; ?>
					</p>
					<?php if ( 'confirmed' !== $a['status'] ) : ?>
						<p class="zfa-meta"><?php esc_html_e( 'This booking is still waiting for payment. Decide after the payment, or contact the customer.', 'zeplanix-flow' ); ?></p>
					<?php else : ?>
						<p class="zfa-meta"><b><?php esc_html_e( 'Proposal', 'zeplanix-flow' ); ?>:</b> <?php echo esc_html( $c['opts'][ $c['proposal'] ]['label'] ); ?>
							<?php if ( ! $c['solved'] ) : ?> · <?php esc_html_e( 'No colleague is free at the same time.', 'zeplanix-flow' ); ?><?php endif; ?></p>
						<form class="zfa-form zfa-cover-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-drafts="<?php echo esc_attr( wp_json_encode( $drafts ) ); ?>">
							<input type="hidden" name="action" value="zeplanix_flow_cover"><?php wp_nonce_field( 'zeplanix_flow_cover' ); ?>
							<input type="hidden" name="id" value="<?php echo (int) $a['id']; ?>"><input type="hidden" name="do" value="review"><input type="hidden" name="absent" value="<?php echo esc_attr( $absent ); ?>">
							<fieldset class="zfa-field"><legend><?php esc_html_e( 'Solution', 'zeplanix-flow' ); ?></legend>
								<?php foreach ( $c['opts'] as $k => $o ) : ?>
									<label class="zfa-check"><input type="radio" name="choice" value="<?php echo esc_attr( $k ); ?>" <?php checked( $choice, $k ); ?>><span><?php echo esc_html( $o['label'] ); ?></span></label>
								<?php endforeach; ?>
								<?php if ( ! array_filter( $c['opts'], static function ( $o ) { return 'move' === $o['type']; } ) ) : ?>
									<small><?php esc_html_e( 'No free alternative times with colleagues were found.', 'zeplanix-flow' ); ?></small>
								<?php endif; ?>
							</fieldset>
							<label class="zfa-field"><span><?php esc_html_e( 'Subject', 'zeplanix-flow' ); ?></span><input type="text" name="subject" value="<?php echo esc_attr( $subj ); ?>" maxlength="190"></label>
							<label class="zfa-field"><span><?php esc_html_e( 'Message to the customer (you can change it)', 'zeplanix-flow' ); ?></span><textarea name="message" rows="7"><?php echo esc_textarea( $text ); ?></textarea></label>
							<p><button class="zfa-btn" type="submit"><?php esc_html_e( 'Review before sending', 'zeplanix-flow' ); ?></button></p>
						</form>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>

			<?php if ( $asked ) : ?>
				<h3><?php esc_html_e( 'Waiting for the customer to choose a new time', 'zeplanix-flow' ); ?></h3>
				<?php foreach ( $asked as $a ) : ?>
					<p class="zfa-meta" data-zf-asked><?php echo esc_html( Notify::when( $a ) . ' · ' . trim( $a['first_name'] . ' ' . $a['last_name'] ) . ' · ' . $a['item_name'] ); ?></p>
				<?php endforeach; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/** Uitval: voorstel nakijken, bevestigen (uitvoeren + bericht sturen) of weggooien. Alleen planner/eigenaar. */
	public static function save_cover() {
		$p      = self::guard( 'zeplanix_flow_cover', Access::PLAN );
		$id     = absint( $p['id'] ?? 0 );
		$absent = sanitize_text_field( $p['absent'] ?? '' );
		$do     = sanitize_key( $p['do'] ?? '' );
		$key    = self::cover_key( $id );
		$a      = B::get( $id );
		if ( ! Access::can_plan() || ! $a ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		if ( 'discard' === $do ) {
			delete_transient( $key );
			self::back( self::TEAM, array( 'absent' => $absent ) );
		}
		if ( 'review' === $do ) {
			if ( 'confirmed' !== $a['status'] ) {
				self::back( self::TEAM, array( 'absent' => $absent, 'zfm' => 'stale' ) );
			}
			$opts   = self::cover_options( $a ); // Opnieuw berekenen: wat er nu nog vrij is.
			$choice = sanitize_text_field( $p['choice'] ?? '' );
			if ( ! isset( $opts[ $choice ] ) ) {
				self::back( self::TEAM, array( 'absent' => $absent, 'zfe' => __( 'This solution is no longer available. Choose another one.', 'zeplanix-flow' ) ) );
			}
			$subject = sanitize_text_field( $p['subject'] ?? '' );
			$text    = sanitize_textarea_field( $p['message'] ?? '' );
			// Zonder JavaScript: ongewijzigd concept van een andere keuze → concept van de gekozen oplossing.
			foreach ( $opts as $k => $o ) {
				if ( $k !== $choice && trim( $text ) === trim( sanitize_textarea_field( $o['text'] ) ) ) {
					$text    = $opts[ $choice ]['text'];
					$subject = $subject === $o['subject'] ? $opts[ $choice ]['subject'] : $subject;
				}
			}
			if ( '' === trim( $text ) || '' === trim( $subject ) ) {
				self::back( self::TEAM, array( 'absent' => $absent, 'zfe' => __( 'The subject and the message to the customer cannot be empty.', 'zeplanix-flow' ) ) );
			}
			set_transient(
				$key,
				array(
					'key'     => $choice,
					'option'  => $opts[ $choice ],
					'subject' => $subject,
					'text'    => $text,
					'edited'  => trim( $text ) !== trim( sanitize_textarea_field( $opts[ $choice ]['text'] ) ),
				),
				HOUR_IN_SECONDS
			);
			wp_safe_redirect( add_query_arg( array( 'page' => self::TEAM, 'absent' => $absent, 'review' => $id ), Req::nav( admin_url( 'admin.php' ) ) ) . '#zf-review' );
			exit;
		}
		if ( 'confirm' !== $do ) {
			self::back( self::TEAM, array( 'absent' => $absent ) );
		}
		$d = get_transient( $key );
		if ( ! is_array( $d ) ) {
			self::back( self::TEAM, array( 'absent' => $absent, 'zfm' => 'stale' ) ); // Dubbel bevestigd of verlopen: niets doen.
		}
		delete_transient( $key ); // Eerst weg: een tweede klik voert niets dubbel uit.
		$o   = $d['option'];
		$msg = array( 'subject' => $d['subject'], 'text' => $d['text'] );
		if ( 'ask' === $o['type'] ) {
			if ( ! B::ask_new_time( $id, $msg ) ) {
				self::back( self::TEAM, array( 'absent' => $absent, 'zfm' => 'stale' ) );
			}
		} else {
			$r = B::reschedule( $id, gmdate( 'Y-m-d\TH:i:s\Z', (int) $o['start'] ), (int) $o['staff'], 'staff', false );
			if ( is_wp_error( $r ) ) {
				// Intussen bezet of gewijzigd: niets verstuurd.
				self::back( self::TEAM, array( 'absent' => $absent, 'zfe' => __( 'This solution is no longer possible (the time was taken or the appointment changed). Nothing was sent. Choose another solution.', 'zeplanix-flow' ) ) );
			}
			Notify::cancel_queue( $id );
			Notify::custom( $id, 'give' === $o['type'] ? 'reassigned' : 'moved', $msg['subject'], $msg['text'] );
			$fresh = B::get( $id );
			if ( $fresh ) {
				Notify::queue_reminders( $fresh );
			}
		}
		Util::audit( (int) $a['dossier_id'], 'appointment.cover_confirmed', array( 'type' => $o['type'], 'staff' => (int) $o['staff'], 'start' => gmdate( 'c', (int) $o['start'] ), 'edited' => ! empty( $d['edited'] ) ), 'appointment', $id );
		self::back( self::TEAM, array( 'absent' => $absent, 'zfm' => 'covered' ) );
	}

	/* ------------------------------------------------------------------ Waarom is dit tijdstip niet vrij? */

	/** Kleine controle in de agenda (alleen planner/eigenaar). */
	private static function why_view( $day ) {
		$items = Catalog::all();
		$staff = Staff::all();
		if ( ! $items || ! $staff ) {
			return;
		}
		$asked = Req::has( 'why' );
		$item  = $asked ? Req::int( 'why_item' ) : (int) $items[0]['id'];
		$sid   = $asked ? Req::int( 'why_staff' ) : (int) $staff[0]['id'];
		$time  = $asked ? Req::arg( 'why_time' ) : '09:00';
		$time  = preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ? $time : '09:00';
		$on    = $asked && '' !== Req::arg( 'why_onsite' ) && '0' !== Req::arg( 'why_onsite' );
		?>
		<details class="zfa-card zfa-why" <?php echo $asked ? 'open' : ''; ?>>
			<summary><?php esc_html_e( 'Why is this time not free?', 'zeplanix-flow' ); ?></summary>
			<form class="zfa-form zfa-row" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="_zxv" value="<?php echo esc_attr( Req::nonce() ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::AGENDA ); ?>"><input type="hidden" name="why" value="1">
				<label class="zfa-field"><span><?php esc_html_e( 'Service', 'zeplanix-flow' ); ?></span><select name="why_item"><?php foreach ( $items as $it ) : ?><option value="<?php echo (int) $it['id']; ?>" <?php selected( $item, (int) $it['id'] ); ?>><?php echo esc_html( $it['name'] ); ?></option><?php endforeach; ?></select></label>
				<label class="zfa-field"><span><?php esc_html_e( 'Team member', 'zeplanix-flow' ); ?></span><select name="why_staff"><?php foreach ( $staff as $s ) : ?><option value="<?php echo (int) $s['id']; ?>" <?php selected( $sid, (int) $s['id'] ); ?>><?php echo esc_html( $s['name'] ); ?></option><?php endforeach; ?></select></label>
				<label class="zfa-field"><span><?php esc_html_e( 'Date', 'zeplanix-flow' ); ?></span><input type="date" name="day" value="<?php echo esc_attr( $day ); ?>"></label>
				<label class="zfa-field"><span><?php esc_html_e( 'Time', 'zeplanix-flow' ); ?></span><input type="time" name="why_time" value="<?php echo esc_attr( $time ); ?>"></label>
				<label class="zfa-check"><input type="checkbox" name="why_onsite" value="1" <?php checked( $on ); ?>><span><?php esc_html_e( 'At the customer (on location)', 'zeplanix-flow' ); ?></span></label>
				<p><button class="zfa-btn zfa-sub" type="submit"><?php esc_html_e( 'Check', 'zeplanix-flow' ); ?></button></p>
			</form>
			<?php
			if ( $asked ) :
				$it      = Catalog::get( $item );
				$onsite  = $on || ( $it && 'onsite' === $it['location_mode'] );
				$start   = ( new \DateTimeImmutable( $day . ' ' . $time, wp_timezone() ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
				$reasons = B::explain( $item, $sid, $start, $onsite );
				?>
				<div data-zf-why>
				<?php if ( ! $reasons ) : ?>
					<p class="zfa-note zfa-ok"><?php esc_html_e( 'This time is free: customers can book it.', 'zeplanix-flow' ); ?></p>
				<?php else : ?>
					<ul class="zfa-reasons">
						<?php foreach ( $reasons as $r ) : ?><li data-code="<?php echo esc_attr( $r['code'] ); ?>"><?php echo esc_html( $r['text'] ); ?></li><?php endforeach; ?>
					</ul>
				<?php endif; ?>
				</div>
			<?php endif; ?>
		</details>
		<?php
	}

	/**
	 * Medewerker aan een WordPress-gebruiker koppelen, of een login aanmaken met uitnodiging.
	 *
	 * @param int    $staff_id Medewerker.
	 * @param string $choice   0, gebruikers-id, new_staff of new_planner.
	 * @return true|\WP_Error
	 */
	private static function link_user( $staff_id, $choice ) {
		global $wpdb;
		$t   = Db::t( 'staff' );
		$cur = (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$t} WHERE id = %d", $staff_id ) );
		if ( '0' === $choice || '' === $choice ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET user_id = NULL WHERE id = %d", $staff_id ) );
			return true;
		}
		if ( in_array( $choice, array( 'new_staff', 'new_planner' ), true ) ) {
			if ( $cur ) {
				return true;
			}
			$m = Staff::get( $staff_id );
			if ( ! $m || ! is_email( $m['email'] ) ) {
				return new \WP_Error( 'email', __( 'Enter an email address for this person first.', 'zeplanix-flow' ) );
			}
			if ( email_exists( $m['email'] ) ) {
				return new \WP_Error( 'exists', __( 'A login with this email address already exists. Choose it in the list.', 'zeplanix-flow' ) );
			}
			$login = sanitize_user( strtolower( strtok( $m['email'], '@' ) ), true );
			$base  = $login ? $login : 'flow';
			for ( $i = 2; username_exists( $login ); $i++ ) {
				$login = $base . $i;
			}
			$uid = wp_insert_user(
				array(
					'user_login'   => $login,
					'user_email'   => $m['email'],
					'display_name' => $m['name'],
					'user_pass'    => wp_generate_password( 32 ),
					'role'         => 'new_planner' === $choice ? Access::ROLE_PLANNER : Access::ROLE_STAFF,
				)
			);
			if ( is_wp_error( $uid ) ) {
				return $uid;
			}
			wp_new_user_notification( $uid, null, 'user' );
			$choice = (string) $uid;
		}
		$uid = absint( $choice );
		if ( ! $uid || ! get_userdata( $uid ) ) {
			return new \WP_Error( 'user', __( 'This login does not exist.', 'zeplanix-flow' ) );
		}
		$other = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE user_id = %d AND id <> %d AND status = 'active'", $uid, $staff_id ) );
		if ( $other ) {
			return new \WP_Error( 'taken', __( 'This login is already linked to another team member.', 'zeplanix-flow' ) );
		}
		$wpdb->update( $t, array( 'user_id' => $uid ), array( 'id' => $staff_id ) );
		Util::audit( null, 'staff.login_linked', array( 'staff' => $staff_id, 'user' => $uid ) );
		return true;
	}

	/** Medewerker bewaren. */
	public static function save_staff() {
		$p = self::guard( 'zeplanix_flow_staff', Access::PLAN );
		if ( ! empty( $p['archive'] ) && ! empty( $p['id'] ) ) {
			Staff::archive( absint( $p['id'] ) );
			self::back( self::TEAM, array( 'zfm' => 'archived' ) );
		}
		$r = Staff::save( $p );
		if ( is_wp_error( $r ) ) {
			self::back( self::TEAM, array( 'edit' => absint( $p['id'] ?? 0 ), 'zfe' => $r->get_error_message() ) );
		}
		// Login en rechten (R1, alleen de eigenaar).
		if ( isset( $p['user_link'] ) && current_user_can( Access::OWNER ) ) {
			$link = self::link_user( (int) $r, (string) $p['user_link'] );
			if ( is_wp_error( $link ) ) {
				self::back( self::TEAM, array( 'edit' => $r, 'zfe' => $link->get_error_message() ) );
			}
		}
		// Agenda-koppeling (M3c).
		$cal = true;
		if ( ! empty( $p['rotate_feed'] ) ) {
			Calendar::feed_url( (int) $r, true );
		}
		if ( ! empty( $p['remove_ical'] ) ) {
			Calendar::set_import( (int) $r, '' );
		} elseif ( '' !== trim( (string) ( $p['ical_url'] ?? '' ) ) ) {
			$cal = Calendar::set_import( (int) $r, (string) $p['ical_url'] );
		} elseif ( ! empty( $p['sync_ical'] ) ) {
			$cal = Calendar::sync( (int) $r );
		}
		if ( is_wp_error( $cal ) ) {
			self::back( self::TEAM, array( 'edit' => $r, 'zfe' => $cal->get_error_message() ) );
		}
		self::back( self::TEAM, array( 'zfm' => 'saved', 'edit' => $r ) );
	}

	/** Vestiging bewaren. */
	public static function save_location() {
		$p = self::guard( 'zeplanix_flow_location' );
		$r = Staff::save_location( $p );
		self::back( self::TEAM, is_wp_error( $r ) ? array( 'zfe' => $r->get_error_message() ) : array( 'zfm' => 'saved' ) );
	}

	/** Afwezigheid melden. */
	public static function save_absence() {
		$p    = self::guard( 'zeplanix_flow_absence', Access::PLAN );
		$sid  = absint( $p['staff_id'] ?? 0 );
		$from = sanitize_text_field( $p['from'] ?? '' );
		$to   = sanitize_text_field( $p['to'] ?? '' );
		$n    = Staff::mark_absent( $sid, $from, $to, (string) ( $p['note'] ?? '' ) );
		if ( ! $n ) {
			self::back( self::TEAM, array( 'zfe' => __( 'Check the dates (at most two months).', 'zeplanix-flow' ) ) );
		}
		Util::audit( null, 'staff.absent', array( 'staff' => $sid, 'from' => $from, 'to' => $to ) );
		self::back( self::TEAM, array( 'zfm' => 'absent', 'absent' => $sid . '_' . $from . '_' . $to ) );
	}

	/** Ruimte of toestel toevoegen of vandaag buiten gebruik zetten. */
	public static function save_resource() {
		global $wpdb;
		$p = self::guard( 'zeplanix_flow_resource' );
		$do = sanitize_key( $p['do'] ?? '' );
		if ( 'down' === $do || 'up' === $do ) {
			$rid = intval( $p['id'] ?? 0 );
			$day = wp_date( 'Y-m-d' );
			$ok  = $rid > 0 && (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'resources' ) . ' WHERE id = %d', $rid ) );
			if ( ! $ok ) {
				self::back( self::TEAM, array( 'zfe' => __( 'This room or equipment no longer exists.', 'zeplanix-flow' ) ) );
			}
			$has = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'exceptions' ) . ' WHERE resource_id = %d AND day = %s LIMIT 1', $rid, $day ) );
			if ( 'down' === $do && ! $has ) { // Een tweede klik voegt geen tweede uitvalrij toe.
				$wpdb->insert( Db::t( 'exceptions' ), array( 'resource_id' => $rid, 'day' => $day, 'ranges' => '[]', 'note' => 'down' ) );
				Util::audit( null, 'resource.down', array( 'resource' => $rid, 'day' => $day ) );
			} elseif ( 'up' === $do && $has ) {
				$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Db::t( 'exceptions' ) . ' WHERE resource_id = %d AND day = %s', $rid, $day ) );
				Util::audit( null, 'resource.up', array( 'resource' => $rid, 'day' => $day ) );
			}
			\Zeplanix\Flow\Domain\Tasks::scan( true ); // Taken voor getroffen afspraken meteen bijwerken (vraag 32).
			self::back( self::TEAM, array( 'zfm' => $do ) );
		}
		$name = sanitize_text_field( $p['name'] ?? '' );
		if ( '' !== $name ) {
			$wpdb->insert( Db::t( 'resources' ), array( 'name' => $name, 'capacity' => max( 1, min( 99, absint( $p['capacity'] ?? 1 ) ) ) ) );
		}
		self::back( self::TEAM, array( 'zfm' => 'saved' ) );
	}
}
