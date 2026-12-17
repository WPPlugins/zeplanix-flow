<?php
/**
 * Beheer van werkbonnen (M5), gemaakt voor de gsm: lijst "Mijn werkbonnen" en één werkbon met werk afvinken, klok,
 * uren, materiaal, meerwerk met handtekening van de klant, foto's, vaststellingen en afronden.
 *
 * Elke handeling is een gewoon formulier (werkt ook bij een haperende verbinding; opnieuw versturen maakt dankzij de
 * formuliersleutel geen dubbele regel). Medewerkers zien alleen hun eigen werkbonnen; kostprijzen alleen met het
 * recht "kosten".
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Core\Req;
use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Files;
use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Domain\Booking;
use Zeplanix\Flow\Domain\Catalog;
use Zeplanix\Flow\Domain\Dossiers as D;
use Zeplanix\Flow\Domain\Notify;
use Zeplanix\Flow\Domain\Quotes as Q;
use Zeplanix\Flow\Domain\Staff;
use Zeplanix\Flow\Domain\Workorders as W;

defined( 'ABSPATH' ) || exit;

/**
 * Werkbonschermen.
 */
final class Workorders {

	const PAGE = 'zeplanix-flow-workorders';

	/** Haken. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 13 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_zeplanix_flow_wo', array( __CLASS__, 'action' ) );
		add_action( 'admin_post_zeplanix_flow_wo_open', array( __CLASS__, 'action_open' ) );
		add_action( 'admin_post_zeplanix_flow_wo_doc', array( __CLASS__, 'action_doc' ) );
	}

	/** Menu-item "Werkbonnen" (ook voor medewerkers). */
	public static function menu() {
		add_submenu_page( Dossiers::PAGE, __( 'Work orders', 'zeplanix-flow' ), __( 'Work orders', 'zeplanix-flow' ), Access::WORK, self::PAGE, array( __CLASS__, 'page' ) );
	}

	/** Stijl en script op het werkbonscherm. */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'zeplanix-flow-admin', ZEPLANIX_FLOW_URL . 'assets/admin.css', array(), ZEPLANIX_FLOW_VERSION );
		wp_enqueue_style( 'zeplanix-flow-workorder', ZEPLANIX_FLOW_URL . 'assets/workorder.css', array( 'zeplanix-flow-admin' ), ZEPLANIX_FLOW_VERSION );
		wp_enqueue_script( 'zeplanix-flow-workorder', ZEPLANIX_FLOW_URL . 'assets/workorder.js', array(), ZEPLANIX_FLOW_VERSION, true );
		wp_localize_script( 'zeplanix-flow-workorder', 'zeplanixFlowWo', self::js_texts() );
	}

	/** Teksten voor workorder.js (beheer en de werkbonpagina van de klant; JS-object zeplanixFlowWo, voorvoegsel van 4+ tekens). */
	public static function js_texts() {
		return array(
			'noSign'  => __( 'Please sign in the box.', 'zeplanix-flow' ),
			'noName'  => __( 'Type your full name.', 'zeplanix-flow' ),
			'sending' => __( 'One moment…', 'zeplanix-flow' ),
			/* translators: %s: time on the clock, e.g. 1:25 */
			'running' => __( 'running for %s', 'zeplanix-flow' ),
		);
	}

	/** Link naar een werkbon of de lijst. */
	public static function url( $id = 0, array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $id ? array( 'wo' => (int) $id ) : array(), $args ), Req::nav( admin_url( 'admin.php' ) ) );
	}

	/** Beheerlink naar een pdf (versie 0 = voorbeeld). */
	public static function doc_url( $id, $version ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=zeplanix_flow_wo_doc&id=' . (int) $id . '&v=' . (int) $version ), 'zeplanix_flow_wo_doc' );
	}

	/** Statusbolletje. */
	public static function pill( array $w ) {
		return '<span class="zfa-pill zfw-st-' . esc_attr( $w['status'] ) . '">' . esc_html( W::statuses()[ $w['status'] ] ?? $w['status'] ) . '</span>';
	}

	/** UTC → lokale datum en uur. */
	private static function when( $gmt ) {
		return $gmt ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $gmt . ' UTC' ) ) : '';
	}

	/** Bedrag tonen (leeg bij 0). */
	private static function money( $cents ) {
		return (int) $cents ? Q::money( (int) $cents ) : '';
	}

	/** Meldingen na een handeling. */
	private static function notice() {
		$msg = Req::key( 'zfm', '' );
		$err = Req::arg( 'zfe', '' );
		$map = array(
			'saved'     => __( 'Saved.', 'zeplanix-flow' ),
			'added'     => __( 'Added.', 'zeplanix-flow' ),
			'removed'   => __( 'Removed.', 'zeplanix-flow' ),
			'clock'     => __( 'The clock is running. Stop it when you finish; the time is added automatically.', 'zeplanix-flow' ),
			'stopped'   => __( 'Clock stopped. The time has been added under Hours.', 'zeplanix-flow' ),
			'photos'    => __( 'Photos added.', 'zeplanix-flow' ),
			'accepted'  => __( 'The customer approved the extra work.', 'zeplanix-flow' ),
			'declined'  => __( 'The customer declined the extra work. Do not carry it out.', 'zeplanix-flow' ),
			'linksent'  => __( 'The customer received an email to approve the extra work. You will see the decision here.', 'zeplanix-flow' ),
			'linkcopy'  => __( 'The customer has no valid email address. Send the link below yourself (for example by text message).', 'zeplanix-flow' ),
			'completed' => __( 'Work order completed. The customer received the work order by email.', 'zeplanix-flow' ),
			'nomail'    => __( 'Work order completed. The customer has no valid email address, so no email was sent.', 'zeplanix-flow' ),
			'mailfail'  => __( 'Work order completed, but the email to the customer could not be sent. The PDF is in the file; send it to the customer yourself.', 'zeplanix-flow' ),
			'reopened'  => __( 'Work order reopened. Completing it again makes a new version; the previous one is kept.', 'zeplanix-flow' ),
			'cancelled' => __( 'Work order cancelled.', 'zeplanix-flow' ),
			'changed'   => __( 'Line changed.', 'zeplanix-flow' ),
			'inpdf'     => __( 'The photo is shown in the PDF for the customer.', 'zeplanix-flow' ),
			'notinpdf'  => __( 'The photo is no longer shown in the PDF. It stays in the file.', 'zeplanix-flow' ),
		);
		if ( isset( $map[ $msg ] ) ) {
			$warn = in_array( $msg, array( 'declined', 'linkcopy', 'nomail', 'mailfail' ), true );
			echo '<div class="zfa-note ' . ( $warn ? 'zfa-warn' : 'zfa-ok' ) . '" role="status">' . esc_html( $map[ $msg ] ) . '</div>';
		}
		if ( '' !== $err ) {
			echo '<div class="zfa-note zfa-warn" role="alert">' . esc_html( $err ) . '</div>';
		}
	}

	/** Pagina: lijst of werkbon. */
	public static function page() {
		if ( 'none' === Access::scope() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$id = Req::int( 'wo' );
		echo '<div class="wrap zfa zfw">';
		if ( $id ) {
			$w = W::get( $id );
			if ( ! $w || ! W::can_see( $w ) ) {
				echo '<div class="zfa-empty"><h2>' . esc_html__( 'You are not allowed to view this work order.', 'zeplanix-flow' ) . '</h2></div></div>';
				return;
			}
			self::detail( $w );
		} else {
			self::index();
		}
		echo '</div>';
	}

	/* ------------------------------------------------------------------ lijst */

	/** Overzicht: medewerkers zien alleen hun eigen werkbonnen. */
	private static function index() {
		$status = Req::key( 'status', 'open' );
		$mine   = 'own' === Access::scope() ? Access::my_staff_id() : 0;
		$rows   = W::search( $status, $mine );
		$tabs   = array( 'open' => _x( 'Open', 'status', 'zeplanix-flow' ), 'done' => __( 'Completed', 'zeplanix-flow' ), '' => __( 'All', 'zeplanix-flow' ) );
		?>
		<header class="zfa-head">
			<h1><?php echo $mine ? esc_html__( 'My work orders', 'zeplanix-flow' ) : esc_html__( 'Work orders', 'zeplanix-flow' ); ?></h1>
			<nav class="zfw-tabs">
				<?php foreach ( $tabs as $k => $label ) : ?>
					<a class="<?php echo $status === $k ? 'is-on' : ''; ?>" href="<?php echo esc_url( self::url( 0, array( 'status' => $k ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
		</header>
		<?php self::notice(); ?>
		<?php if ( ! $rows ) : ?>
			<div class="zfa-empty">
				<h2><?php esc_html_e( 'No work orders here.', 'zeplanix-flow' ); ?></h2>
				<p><?php esc_html_e( 'Open a work order from an appointment in the schedule, or from a file with an approved quote.', 'zeplanix-flow' ); ?></p>
			</div>
		<?php else : ?>
			<ul class="zfw-list">
				<?php foreach ( $rows as $r ) : ?>
					<li>
						<a href="<?php echo esc_url( self::url( (int) $r['id'] ) ); ?>">
							<span class="zfw-list-top"><b><?php echo esc_html( $r['start_gmt'] ? self::when( $r['start_gmt'] ) : $r['number'] ); ?></b><?php echo self::pill( $r ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pill() ontsnapt zelf met esc_* ?></span>
							<strong><?php echo esc_html( D::display_name( $r ) ); ?></strong>
							<span><?php echo esc_html( $r['title'] ); ?></span>
							<small><?php echo esc_html( trim( implode( ' · ', array_filter( array( $r['number'], trim( $r['street'] . ', ' . $r['city'], ' ,' ), $mine ? '' : (string) $r['staff_name'] ) ) ) ) ); ?></small>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php
	}

	/* ------------------------------------------------------------------ werkbon */

	/** Begin van een actieformulier. */
	private static function form( array $w, $do, $class = '', $multipart = false ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="' . esc_attr( $class ) . '"' . ( $multipart ? ' enctype="multipart/form-data"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="zeplanix_flow_wo"><input type="hidden" name="id" value="' . (int) $w['id'] . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		echo '<input type="hidden" name="k" value="' . esc_attr( wp_generate_uuid4() ) . '">';
		wp_nonce_field( 'zeplanix_flow_wo' );
	}

	/** Eén knop als formulier. */
	private static function button( array $w, $do, $label, array $fields = array(), $class = 'zfa-btn zfa-sub', $confirm = '' ) {
		self::form( $w, $do, 'zfw-inline' );
		foreach ( $fields as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $v ) . '">';
		}
		echo '<button class="' . esc_attr( $class ) . '"' . ( '' !== $confirm ? ' data-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
	}

	/** Handtekeningvlak (vinger, pen of muis) met naam. */
	private static function signature_fields( $name_label ) {
		?>
		<label class="zfa-field"><span><?php echo esc_html( $name_label ); ?></span><input type="text" name="name" autocomplete="name" maxlength="190"></label>
		<div class="zfw-pad" data-zfw-sig>
			<canvas aria-label="<?php esc_attr_e( 'Signature', 'zeplanix-flow' ); ?>"></canvas>
			<input type="hidden" name="signature" value="">
			<button type="button" class="zfw-link" data-zfw-clear><?php esc_html_e( 'Clear', 'zeplanix-flow' ); ?></button>
		</div>
		<p class="zfa-meta"><?php esc_html_e( 'Let the customer sign with a finger in the box.', 'zeplanix-flow' ); ?></p>
		<?php
	}

	/** Eén werkbon. */
	private static function detail( array $w ) {
		$d      = D::get( (int) $w['dossier_id'] );
		$a      = $w['appointment_id'] ? Booking::get( (int) $w['appointment_id'] ) : null;
		$q      = $w['quote_id'] ? Q::get( (int) $w['quote_id'] ) : null;
		$lines  = W::lines( (int) $w['id'] );
		$edit   = W::can_edit( $w );
		$plan   = Access::can_plan();
		$costs  = Access::can_see_costs();
		$by     = array( 'task' => array(), 'labour' => array(), 'material' => array(), 'extra' => array() );
		foreach ( $lines as $l ) {
			$by[ $l['type'] ][] = $l;
		}
		$place = $a ? Notify::place( $a ) : '';
		if ( '' === $place && $d ) {
			$place = trim( $d['street'] . ', ' . $d['postcode'] . ' ' . $d['city'], ' ,' );
		}
		$tot  = W::totals( $lines );
		$prop = W::proposal( (int) $w['id'] );
		?>
		<a class="zfa-back" href="<?php echo esc_url( self::url() ); ?>">← <?php esc_html_e( 'Work orders', 'zeplanix-flow' ); ?></a>
		<header class="zfa-head zfw-head">
			<div>
				<p class="zfa-eyebrow"><?php echo esc_html( $w['number'] ); ?> <?php echo self::pill( $w ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pill() ontsnapt zelf met esc_* ?></p>
				<h1><?php echo esc_html( $d ? D::display_name( $d ) : '' ); ?></h1>
				<p class="zfa-sub"><?php echo esc_html( $w['title'] ); ?></p>
			</div>
		</header>
		<?php self::notice(); ?>
		<section class="zfa-card zfw-card zfw-info">
			<dl class="zfa-dl">
				<?php if ( $a ) : ?><dt><?php esc_html_e( 'Appointment', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( Notify::when( $a ) ); ?></dd><?php endif; ?>
				<?php if ( '' !== $place ) : ?><dt><?php esc_html_e( 'Address', 'zeplanix-flow' ); ?></dt><dd><a href="<?php echo esc_url( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $place ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $place ); ?></a></dd><?php endif; ?>
				<?php if ( $d && '' !== trim( (string) $d['phone'] ) ) : ?><dt><?php esc_html_e( 'Phone', 'zeplanix-flow' ); ?></dt><dd><a href="<?php echo esc_url( 'tel:' . preg_replace( '/[^0-9+]/', '', (string) $d['phone'] ) ); ?>"><?php echo esc_html( $d['phone'] ); ?></a></dd><?php endif; ?>
				<?php if ( $q ) : ?><dt><?php esc_html_e( 'Quote', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( $q['number'] ); ?></dd><?php endif; ?>
				<dt><?php esc_html_e( 'File', 'zeplanix-flow' ); ?></dt><dd><a href="<?php echo esc_url( Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . (int) $w['dossier_id'] ) ) ); ?>"><?php echo esc_html( $d ? $d['number'] : '' ); ?></a></dd>
			</dl>
			<?php if ( '' !== trim( (string) $w['description'] ) ) : ?><div class="zfa-message"><?php echo nl2br( esc_html( $w['description'] ) ); ?></div><?php endif; ?>
			<?php if ( $plan && $edit ) : ?>
				<?php self::form( $w, 'assign', 'zfw-row' ); ?>
					<label class="zfa-field"><span><?php esc_html_e( 'Carried out by', 'zeplanix-flow' ); ?></span>
						<select name="staff_id"><option value="0">—</option>
							<?php foreach ( Staff::all() as $s ) : ?><option value="<?php echo (int) $s['id']; ?>" <?php selected( (int) $w['staff_id'], (int) $s['id'] ); ?>><?php echo esc_html( $s['name'] ); ?></option><?php endforeach; ?>
						</select></label>
					<button class="zfa-btn zfa-sub"><?php esc_html_e( 'Save', 'zeplanix-flow' ); ?></button>
				</form>
			<?php endif; ?>
		</section>

		<?php if ( 'done' === $w['status'] || 'cancelled' === $w['status'] ) : ?>
			<?php self::closed_view( $w, $plan ); ?>
		<?php endif; ?>

		<section class="zfa-card zfw-card" id="zfw-work">
			<h2><?php esc_html_e( 'Work', 'zeplanix-flow' ); ?></h2>
			<?php if ( ! $by['task'] ) : ?><p class="zfa-meta"><?php esc_html_e( 'No work lines from a quote or appointment.', 'zeplanix-flow' ); ?></p><?php endif; ?>
			<?php $else = W::done_elsewhere( $w ); ?>
			<ul class="zfw-tasks">
				<?php foreach ( $by['task'] as $l ) : ?>
					<?php $other = ! (int) $l['done'] && '' !== (string) $l['ref'] && isset( $else[ (string) $l['ref'] ] ) ? $else[ (string) $l['ref'] ] : ''; ?>
					<li class="<?php echo (int) $l['done'] ? 'is-done' : ( '' !== $other ? 'is-elsewhere' : '' ); ?>">
						<?php if ( $edit && '' === $other ) : ?>
							<?php self::form( $w, 'done', 'zfw-inline' ); ?>
								<input type="hidden" name="line" value="<?php echo (int) $l['id']; ?>"><input type="hidden" name="v" value="<?php echo (int) $l['done'] ? 0 : 1; ?>">
								<button class="zfw-tick" aria-pressed="<?php echo (int) $l['done'] ? 'true' : 'false'; ?>" aria-label="<?php echo (int) $l['done'] ? esc_attr__( 'Mark as not done', 'zeplanix-flow' ) : esc_attr__( 'Mark as done', 'zeplanix-flow' ); ?>"></button>
							</form>
						<?php else : ?>
							<span class="zfw-tick" aria-hidden="true"></span>
						<?php endif; ?>
						<span class="zfw-l"><?php echo esc_html( $l['label'] ); ?><small><?php echo esc_html( Q::qty_label( $l['qty'] ) . ' ' . Q::unit_label( $l['unit'] ) . ( (int) $l['price_cents'] ? ' × ' . Q::money( (int) $l['price_cents'] ) : '' ) ); ?><?php if ( '' !== $other ) : ?> · <?php echo esc_html( sprintf( /* translators: %s: work order number */ __( 'done on work order %s', 'zeplanix-flow' ), $other ) ); ?><?php endif; ?></small></span>
						<span class="zfw-a"><?php echo esc_html( self::money( W::line_total( $l ) ) ); ?></span>
						<?php if ( $edit && $plan ) : ?><?php self::edit_form( $w, $l, $costs ); ?><?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $edit && $plan ) : ?>
				<details class="zfw-add"><summary><?php esc_html_e( 'Add work', 'zeplanix-flow' ); ?></summary>
					<?php self::form( $w, 'add_task' ); ?>
						<?php self::line_fields( false ); ?>
						<button class="zfa-btn"><?php esc_html_e( 'Add', 'zeplanix-flow' ); ?></button>
					</form>
				</details>
			<?php endif; ?>
		</section>

		<section class="zfa-card zfw-card" id="zfw-hours">
			<h2><?php esc_html_e( 'Hours', 'zeplanix-flow' ); ?> <small><?php echo esc_html( W::duration( W::minutes( $lines ) ) ); ?></small></h2>
			<?php if ( $edit ) : ?>
				<?php if ( $w['clock_gmt'] ) : ?>
					<div class="zfw-clock is-on">
						<span><?php esc_html_e( 'Clock running', 'zeplanix-flow' ); ?> · <b data-zfw-since="<?php echo esc_attr( (string) ( strtotime( $w['clock_gmt'] . ' UTC' ) * 1000 ) ); ?>"><?php echo esc_html( wp_date( get_option( 'time_format' ), strtotime( $w['clock_gmt'] . ' UTC' ) ) ); ?></b></span>
						<?php self::button( $w, 'clock_stop', __( 'Stop clock', 'zeplanix-flow' ), array(), 'zfa-btn zfw-big' ); ?>
					</div>
				<?php else : ?>
					<div class="zfw-clock"><?php self::button( $w, 'clock_start', __( 'Start clock', 'zeplanix-flow' ), array(), 'zfa-btn zfw-big' ); ?></div>
				<?php endif; ?>
			<?php endif; ?>
			<?php self::lines_list( $w, $by['labour'], $edit, $costs ); ?>
			<?php if ( $edit ) : ?>
				<details class="zfw-add"><summary><?php esc_html_e( 'Add hours by hand', 'zeplanix-flow' ); ?></summary>
					<?php self::form( $w, 'add_labour' ); ?>
						<label class="zfa-field"><span><?php esc_html_e( 'Time worked (hours:minutes)', 'zeplanix-flow' ); ?></span><input type="text" name="minutes" inputmode="numeric" placeholder="1:30" required></label>
						<?php if ( $plan ) : ?>
							<label class="zfa-field"><span><?php esc_html_e( 'Who', 'zeplanix-flow' ); ?></span><select name="staff_id">
								<?php if ( ! Access::my_staff_id() ) : ?><option value="me" <?php selected( ! (int) $w['staff_id'] ); ?>><?php echo esc_html( sprintf( /* translators: %s: name */ __( 'Myself (%s)', 'zeplanix-flow' ), W::user_name( get_current_user_id() ) ) ); ?></option><?php endif; ?>
								<?php foreach ( Staff::all() as $s ) : ?><option value="<?php echo (int) $s['id']; ?>" <?php selected( (int) $w['staff_id'], (int) $s['id'] ); ?>><?php echo esc_html( $s['name'] ); ?></option><?php endforeach; ?></select></label>
						<?php endif; ?>
						<button class="zfa-btn"><?php esc_html_e( 'Add', 'zeplanix-flow' ); ?></button>
					</form>
				</details>
			<?php endif; ?>
		</section>

		<section class="zfa-card zfw-card" id="zfw-material">
			<h2><?php esc_html_e( 'Materials', 'zeplanix-flow' ); ?></h2>
			<?php self::lines_list( $w, $by['material'], $edit, $costs ); ?>
			<?php if ( $edit ) : ?>
				<details class="zfw-add" <?php echo $by['material'] ? '' : 'open'; ?>><summary><?php esc_html_e( 'Add material', 'zeplanix-flow' ); ?></summary>
					<?php self::form( $w, 'add_material' ); ?>
						<?php $cat = Catalog::all(); ?>
						<?php if ( $cat ) : ?>
							<label class="zfa-field"><span><?php esc_html_e( 'From the list (optional)', 'zeplanix-flow' ); ?></span><select name="item_id"><option value="0">—</option><?php foreach ( $cat as $c ) : ?><option value="<?php echo (int) $c['id']; ?>"><?php echo esc_html( $c['name'] ); ?></option><?php endforeach; ?></select></label>
						<?php endif; ?>
						<?php self::line_fields( $costs, false ); ?>
						<button class="zfa-btn"><?php esc_html_e( 'Add', 'zeplanix-flow' ); ?></button>
					</form>
				</details>
			<?php endif; ?>
		</section>

		<section class="zfa-card zfw-card" id="zfw-extra">
			<h2><?php esc_html_e( 'Extra work', 'zeplanix-flow' ); ?></h2>
			<p class="zfa-meta"><?php esc_html_e( 'Work that is not in the quote needs the customer\'s approval before you do it.', 'zeplanix-flow' ); ?></p>
			<?php self::lines_list( $w, $by['extra'], $edit, $costs ); ?>
			<?php if ( $edit && $prop['ids'] ) : ?>
				<div class="zfw-ask">
					<p><strong><?php echo esc_html( sprintf( /* translators: %s: amount */ __( 'Waiting for approval: %s incl. VAT', 'zeplanix-flow' ), Q::money( (int) $prop['totals']['incl'] ) ) ); ?></strong></p>
					<?php self::form( $w, 'extra_accept', 'zfw-sign' ); ?>
						<input type="hidden" name="sha" value="<?php echo esc_attr( $prop['sha'] ); ?>">
						<?php self::signature_fields( __( 'Name of the customer', 'zeplanix-flow' ) ); ?>
						<button class="zfa-btn zfw-big" data-zfw-needsig><?php esc_html_e( 'Customer approves the extra work', 'zeplanix-flow' ); ?></button>
					</form>
					<div class="zfw-actions">
						<?php self::button( $w, 'extra_decline', __( 'Customer declines', 'zeplanix-flow' ), array( 'sha' => $prop['sha'] ), 'zfa-btn zfa-sub', __( 'Record that the customer declines this extra work?', 'zeplanix-flow' ) ); ?>
						<?php self::button( $w, 'extra_link', __( 'Customer not here: send link', 'zeplanix-flow' ) ); ?>
					</div>
					<?php $tok = W::token( $w ); ?>
					<?php if ( '' !== $tok && 'linkcopy' === Req::key( 'zfm' ) ) : ?>
						<input type="text" class="zfw-copy" readonly value="<?php echo esc_attr( W::url( $tok ) ); ?>" onclick="this.select()">
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ( $edit ) : ?>
				<details class="zfw-add"><summary><?php esc_html_e( 'Add extra work', 'zeplanix-flow' ); ?></summary>
					<?php self::form( $w, 'add_extra' ); ?>
						<?php self::line_fields( $costs, true ); ?>
						<button class="zfa-btn"><?php esc_html_e( 'Add', 'zeplanix-flow' ); ?></button>
					</form>
				</details>
			<?php endif; ?>
		</section>

		<section class="zfa-card zfw-card" id="zfw-photos">
			<h2><?php esc_html_e( 'Photos', 'zeplanix-flow' ); ?></h2>
			<?php $photos = W::photos( (int) $w['id'] ); ?>
			<?php if ( $photos ) : ?>
				<ul class="zfa-files">
					<?php foreach ( $photos as $f ) : ?>
						<?php $u = Files::admin_url( (int) $f['id'] ); ?>
						<li class="zfw-photo-item"><a href="<?php echo esc_url( $u ); ?>" target="_blank" rel="noopener"><?php if ( 'photo' === $f['kind'] ) : ?><img src="<?php echo esc_url( $u ); ?>" alt="<?php echo esc_attr( $f['name'] ); ?>" loading="lazy"><?php else : ?><span class="zfa-doc">PDF</span><?php endif; ?></a>
							<?php if ( 'photo' === $f['kind'] ) : ?>
								<?php if ( $edit ) : ?>
									<?php self::button( $w, 'photo_pdf', (int) $f['visible_client'] ? __( 'In PDF ✓', 'zeplanix-flow' ) : __( 'Not in PDF', 'zeplanix-flow' ), array( 'photo' => (int) $f['id'], 'v' => (int) $f['visible_client'] ? 0 : 1 ), 'zfw-pdf' . ( (int) $f['visible_client'] ? ' is-on' : '' ) ); ?>
								<?php else : ?>
									<small class="zfw-pdf<?php echo (int) $f['visible_client'] ? ' is-on' : ''; ?>"><?php echo (int) $f['visible_client'] ? esc_html__( 'In PDF ✓', 'zeplanix-flow' ) : esc_html__( 'Not in PDF', 'zeplanix-flow' ); ?></small>
								<?php endif; ?>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( $edit ) : ?>
				<?php self::form( $w, 'photos', 'zfw-photo', true ); ?>
					<label class="zfw-file"><input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp,application/pdf" capture="environment" multiple required><span><?php esc_html_e( 'Take or choose photos', 'zeplanix-flow' ); ?></span></label>
					<label class="zfa-check"><input type="checkbox" name="in_pdf" value="1" checked> <span><?php esc_html_e( 'Also show in the PDF for the customer', 'zeplanix-flow' ); ?></span></label>
					<button class="zfa-btn"><?php esc_html_e( 'Upload', 'zeplanix-flow' ); ?></button>
				</form>
			<?php endif; ?>
		</section>

		<section class="zfa-card zfw-card" id="zfw-notes">
			<h2><?php esc_html_e( 'Findings', 'zeplanix-flow' ); ?></h2>
			<?php if ( $edit ) : ?>
				<?php self::form( $w, 'notes' ); ?>
					<?php if ( $plan ) : ?>
						<label class="zfa-field"><span><?php esc_html_e( 'Description of the job', 'zeplanix-flow' ); ?></span><textarea name="description" rows="3"><?php echo esc_textarea( (string) $w['description'] ); ?></textarea></label>
					<?php endif; ?>
					<label class="zfa-field"><span><?php esc_html_e( 'What did you find and do?', 'zeplanix-flow' ); ?></span><textarea name="findings" rows="5"><?php echo esc_textarea( (string) $w['findings'] ); ?></textarea></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Follow-up advice for the customer', 'zeplanix-flow' ); ?></span><textarea name="followup" rows="3"><?php echo esc_textarea( (string) $w['followup'] ); ?></textarea></label>
					<p class="zfa-meta"><?php esc_html_e( 'Tip: tap the microphone on your keyboard to dictate instead of typing.', 'zeplanix-flow' ); ?></p>
					<button class="zfa-btn"><?php esc_html_e( 'Save', 'zeplanix-flow' ); ?></button>
				</form>
			<?php else : ?>
				<?php foreach ( array( 'findings', 'followup' ) as $k ) : ?>
					<?php if ( '' !== trim( (string) $w[ $k ] ) ) : ?><div class="zfa-message"><?php echo nl2br( esc_html( $w[ $k ] ) ); ?></div><?php endif; ?>
				<?php endforeach; ?>
			<?php endif; ?>
		</section>

		<section class="zfa-card zfw-card zfw-total">
			<h2><?php esc_html_e( 'Total', 'zeplanix-flow' ); ?></h2>
			<dl class="zfa-dl">
				<dt><?php esc_html_e( 'Total excl. VAT', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( Q::money( (int) $tot['excl'] ) ); ?></dd>
				<?php foreach ( $tot['vat'] as $rate => $v ) : ?>
					<dt><?php echo esc_html( sprintf( /* translators: 1: VAT rate, 2: base amount */ __( 'VAT %1$s%% on %2$s', 'zeplanix-flow' ), $rate, Q::money( (int) $v['base'] ) ) ); ?></dt><dd><?php echo esc_html( Q::money( (int) $v['vat'] ) ); ?></dd>
				<?php endforeach; ?>
				<dt><strong><?php esc_html_e( 'Total incl. VAT', 'zeplanix-flow' ); ?></strong></dt><dd><strong><?php echo esc_html( Q::money( (int) $tot['incl'] ) ); ?></strong></dd>
				<?php if ( $costs ) : ?>
					<?php $mg = \Zeplanix\Flow\Domain\Margin::workorder( $w, $lines ); ?>
					<dt><?php esc_html_e( 'Cost price (internal)', 'zeplanix-flow' ); ?></dt><dd data-zfw-cost><?php echo esc_html( Q::money( (int) $mg['cost'] ) ); ?></dd>
					<dt><?php esc_html_e( 'Margin (internal)', 'zeplanix-flow' ); ?></dt><dd data-zfw-margin><?php echo esc_html( trim( Q::money( (int) $mg['margin'] ) . ' ' . ( null !== $mg['pct'] ? '(' . Margin::pct( $mg['pct'] ) . ')' : '' ) ) ); ?></dd>
					<?php if ( $mg['missing'] ) : ?>
						<dd class="zfa-meta" data-zfw-cost-missing><?php echo esc_html( sprintf( /* translators: %d: number of work order lines */ _n( 'Actual: %d line has no cost price and counts as 0.', 'Actual: %d lines have no cost price and count as 0.', (int) $mg['missing'], 'zeplanix-flow' ), (int) $mg['missing'] ) ); ?></dd>
					<?php endif; ?>
				<?php endif; ?>
			</dl>
			<p class="zfa-meta"><?php esc_html_e( 'Counts: work that is ticked off, hours, materials and approved extra work.', 'zeplanix-flow' ); ?></p>
			<p><a href="<?php echo esc_url( self::doc_url( (int) $w['id'], 0 ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Preview the work order (PDF)', 'zeplanix-flow' ); ?></a></p>
		</section>

		<?php if ( $edit ) : ?>
			<section class="zfa-card zfw-card zfw-finish" id="zfw-finish">
				<h2><?php esc_html_e( 'Finish', 'zeplanix-flow' ); ?></h2>
				<?php if ( $prop['ids'] ) : ?>
					<div class="zfa-note zfa-warn"><?php esc_html_e( 'There is still extra work waiting for the customer. Let the customer decide first, or remove those lines.', 'zeplanix-flow' ); ?></div>
				<?php else : ?>
					<?php self::form( $w, 'complete', 'zfw-sign' ); ?>
						<p><?php esc_html_e( 'The customer signs for the work carried out. After completing, the work order can no longer be changed and the customer receives it by email.', 'zeplanix-flow' ); ?></p>
						<label class="zfa-check"><input type="checkbox" name="absent" value="1" data-zfw-absent> <span><?php esc_html_e( 'The customer is not present (complete without signature)', 'zeplanix-flow' ); ?></span></label>
						<div data-zfw-sigblock><?php self::signature_fields( __( 'Name of the customer', 'zeplanix-flow' ) ); ?></div>
						<button class="zfa-btn zfw-big" data-zfw-needsig data-confirm="<?php esc_attr_e( 'Complete the work order? It can no longer be changed afterwards.', 'zeplanix-flow' ); ?>"><?php esc_html_e( 'Complete work order', 'zeplanix-flow' ); ?></button>
					</form>
				<?php endif; ?>
				<?php if ( $plan ) : ?>
					<div class="zfw-actions"><?php self::button( $w, 'cancel', __( 'Cancel work order', 'zeplanix-flow' ), array(), 'zfw-link zfw-danger', __( 'Cancel this work order? Everything stays saved.', 'zeplanix-flow' ) ); ?></div>
				<?php endif; ?>
			</section>
		<?php endif; ?>
		<?php
	}

	/** Afgerond of geannuleerd: documenten en heropenen. */
	private static function closed_view( array $w, $plan ) {
		$docs = W::documents( (int) $w['id'] );
		?>
		<section class="zfa-card zfw-card zfw-closed">
			<?php if ( 'done' === $w['status'] ) : ?>
				<h2><?php echo esc_html( sprintf( /* translators: %s: date and time */ __( 'Completed on %s', 'zeplanix-flow' ), self::when( $w['finished_gmt'] ) ) ); ?></h2>
			<?php else : ?>
				<h2><?php esc_html_e( 'Cancelled', 'zeplanix-flow' ); ?></h2>
			<?php endif; ?>
			<ul class="zfa-timeline">
				<?php foreach ( $docs as $doc ) : ?>
					<li><strong><a href="<?php echo esc_url( self::doc_url( (int) $w['id'], (int) $doc['version'] ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( sprintf( /* translators: %d: version */ __( 'Work order version %d (PDF)', 'zeplanix-flow' ), (int) $doc['version'] ) ); ?></a></strong><small><?php echo esc_html( $doc['number'] . ' · ' . ( 'signed' === $doc['status'] ? __( 'signed by the customer', 'zeplanix-flow' ) : __( 'without signature', 'zeplanix-flow' ) ) . ' · ' . self::when( $doc['created_gmt'] ) ); ?></small></li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $plan && 'done' === $w['status'] ) : ?>
				<?php self::button( $w, 'reopen', __( 'Reopen', 'zeplanix-flow' ), array(), 'zfa-btn zfa-sub', __( 'Reopen this work order? Completing it again makes a new version.', 'zeplanix-flow' ) ); ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/** Invoervelden voor een regel. */
	private static function line_fields( $costs, $extra = false ) {
		$units = Q::units();
		?>
		<label class="zfa-field"><span><?php esc_html_e( 'Description', 'zeplanix-flow' ); ?></span><input type="text" name="label" maxlength="255"></label>
		<div class="zfw-row3">
			<label class="zfa-field"><span><?php esc_html_e( 'Qty', 'zeplanix-flow' ); ?></span><input type="text" name="qty" value="1" inputmode="decimal"></label>
			<label class="zfa-field"><span><?php esc_html_e( 'Unit', 'zeplanix-flow' ); ?></span><select name="unit"><?php foreach ( $units as $k => $u ) : ?><option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $u ); ?></option><?php endforeach; ?></select></label>
			<label class="zfa-field"><span><?php esc_html_e( 'Price excl. VAT', 'zeplanix-flow' ); ?></span><input type="text" name="price" inputmode="decimal" placeholder="0,00" <?php echo $extra ? 'required' : ''; ?>></label>
		</div>
		<div class="zfw-row3">
			<label class="zfa-field"><span><?php esc_html_e( 'VAT', 'zeplanix-flow' ); ?></span><select name="vat"><option value=""><?php esc_html_e( 'Default', 'zeplanix-flow' ); ?></option><?php foreach ( Q::RATES as $r ) : ?><option value="<?php echo (int) $r; ?>"><?php echo (int) $r; ?>%</option><?php endforeach; ?></select></label>
			<?php if ( $costs ) : ?>
				<label class="zfa-field"><span><?php esc_html_e( 'Cost price per unit (internal)', 'zeplanix-flow' ); ?></span><input type="text" name="cost" inputmode="decimal" placeholder="0,00"></label>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Inklapbaar formulier "Wijzigen" voor één regel. De rechten zelf zitten in W::update_line.
	 *
	 * @param array $w     Werkbon.
	 * @param array $l     Regel.
	 * @param bool  $costs Kostprijs tonen.
	 */
	private static function edit_form( array $w, array $l, $costs ) {
		$plan  = Access::can_plan();
		$units = Q::units();
		if ( ! isset( $units[ $l['unit'] ] ) ) {
			$units[ $l['unit'] ] = (string) $l['unit'];
		}
		$cents = static function ( $c ) {
			return null === $c ? '' : number_format( (int) $c / 100, 2, ',', '' );
		};
		echo '<details class="zfw-edit"><summary>' . esc_html__( 'Change', 'zeplanix-flow' ) . '</summary>';
		self::form( $w, 'edit_line' );
		echo '<input type="hidden" name="line" value="' . (int) $l['id'] . '"><input type="hidden" name="stamp" value="' . esc_attr( W::line_stamp( $l ) ) . '">';
		if ( 'labour' === $l['type'] ) {
			echo '<label class="zfa-field"><span>' . esc_html__( 'Time worked (hours:minutes)', 'zeplanix-flow' ) . '</span><input type="text" name="minutes" inputmode="numeric" required value="' . esc_attr( intdiv( (int) $l['minutes'], 60 ) . ':' . str_pad( (string) ( (int) $l['minutes'] % 60 ), 2, '0', STR_PAD_LEFT ) ) . '"></label>';
			if ( $plan ) {
				$staff = Staff::all();
				if ( $staff ) {
					echo '<label class="zfa-field"><span>' . esc_html__( 'Who', 'zeplanix-flow' ) . '</span><select name="staff_id">';
					if ( ! $l['staff_id'] ) {
						echo '<option value="0">' . esc_html( $l['label'] ) . '</option>';
					}
					foreach ( $staff as $s ) {
						echo '<option value="' . (int) $s['id'] . '" ' . selected( (int) $l['staff_id'], (int) $s['id'], false ) . '>' . esc_html( $s['name'] ) . '</option>';
					}
					echo '</select></label>';
				}
				echo '<label class="zfa-field"><span>' . esc_html__( 'Hourly rate excl. VAT', 'zeplanix-flow' ) . '</span><input type="text" name="price" inputmode="decimal" value="' . esc_attr( $cents( $l['price_cents'] ) ) . '"></label>';
			}
		} else {
			echo '<label class="zfa-field"><span>' . esc_html__( 'Description', 'zeplanix-flow' ) . '</span><input type="text" name="label" maxlength="255" required value="' . esc_attr( $l['label'] ) . '"></label>';
			echo '<div class="zfw-row3"><label class="zfa-field"><span>' . esc_html__( 'Qty', 'zeplanix-flow' ) . '</span><input type="text" name="qty" inputmode="decimal" value="' . esc_attr( str_replace( '.', ',', Q::qty_canon( Q::parse_qty( (string) $l['qty'] ) ) ) ) . '"></label>';
			echo '<label class="zfa-field"><span>' . esc_html__( 'Unit', 'zeplanix-flow' ) . '</span><select name="unit">';
			foreach ( $units as $k => $u ) {
				echo '<option value="' . esc_attr( $k ) . '" ' . selected( (string) $l['unit'], (string) $k, false ) . '>' . esc_html( $u ) . '</option>';
			}
			echo '</select></label>';
			echo '<label class="zfa-field"><span>' . esc_html__( 'Price excl. VAT', 'zeplanix-flow' ) . '</span><input type="text" name="price" inputmode="decimal" value="' . esc_attr( $cents( $l['price_cents'] ) ) . '"></label></div>';
			echo '<div class="zfw-row3"><label class="zfa-field"><span>' . esc_html__( 'VAT', 'zeplanix-flow' ) . '</span><select name="vat">';
			foreach ( Q::RATES as $r ) {
				echo '<option value="' . (int) $r . '" ' . selected( (int) $l['vat'], (int) $r, false ) . '>' . (int) $r . '%</option>';
			}
			echo '</select></label>';
			if ( $costs && 'task' !== $l['type'] ) {
				echo '<label class="zfa-field"><span>' . esc_html__( 'Cost price per unit (internal)', 'zeplanix-flow' ) . '</span><input type="text" name="cost" inputmode="decimal" placeholder="0,00" value="' . esc_attr( $cents( $l['cost_cents'] ) ) . '"></label>';
			}
			echo '</div>';
			if ( 'quote' === $l['source'] ) {
				echo '<p class="zfa-meta">' . esc_html__( 'This line comes from the approved quote. A changed price counts for this work order and the invoice; the quote itself stays as the customer signed it.', 'zeplanix-flow' ) . '</p>';
			}
			if ( 'extra' === $l['type'] && 'pending' === $l['state'] ) {
				echo '<p class="zfa-meta">' . esc_html__( 'The customer has not decided yet. After a change, the customer approves the new proposal.', 'zeplanix-flow' ) . '</p>';
			}
		}
		echo '<button class="zfa-btn">' . esc_html__( 'Save', 'zeplanix-flow' ) . '</button></form></details>';
	}

	/** Regels met (eventueel) verwijderknop. */
	private static function lines_list( array $w, array $lines, $edit, $costs ) {
		if ( ! $lines ) {
			return;
		}
		echo '<ul class="zfw-lines">';
		foreach ( $lines as $l ) {
			$sub = 'labour' === $l['type'] ? W::duration( (int) $l['minutes'] ) . ' · ' . wp_date( get_option( 'date_format' ), strtotime( $l['created_gmt'] . ' UTC' ) ) : Q::qty_label( $l['qty'] ) . ' ' . Q::unit_label( $l['unit'] ) . ( (int) $l['price_cents'] ? ' × ' . Q::money( (int) $l['price_cents'] ) : '' );
			if ( $costs && null !== $l['cost_cents'] ) {
				$sub .= ' · ' . sprintf( /* translators: %s: amount */ __( 'cost %s', 'zeplanix-flow' ), Q::money( (int) $l['cost_cents'] ) );
			}
			echo '<li><span class="zfw-l">' . esc_html( $l['label'] );
			if ( 'extra' === $l['type'] ) {
				echo ' <span class="zfa-pill zfw-x-' . esc_attr( $l['state'] ) . '">' . esc_html( W::state_label( $l['state'] ) ) . '</span>';
			}
			echo '<small>' . esc_html( $sub ) . '</small></span><span class="zfw-a">' . esc_html( self::money( W::line_total( $l ) ) ) . '</span>';
			$mine = (int) $l['created_by'] === get_current_user_id();
			if ( $edit && in_array( $l['state'], array( 'ok', 'pending' ), true ) && 'task' !== $l['type'] && ( Access::can_plan() || $mine ) ) {
				self::button( $w, 'remove', '×', array( 'line' => (int) $l['id'] ), 'zfw-x', __( 'Remove this line?', 'zeplanix-flow' ) );
				self::edit_form( $w, $l, $costs );
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/* ------------------------------------------------------------------ dossier en agenda */

	/**
	 * Blok in het dossier: werkbonnen (medewerker: alleen eigen) en "Nieuwe werkbon" (planner).
	 *
	 * @param array $d Dossier.
	 */
	public static function dossier_card( array $d ) {
		$all  = array_values( array_filter( W::for_dossier( (int) $d['id'] ), array( W::class, 'can_see' ) ) );
		$plan = Access::can_plan();
		if ( ! $all && ! $plan ) {
			return;
		}
		?>
		<section class="zfa-card">
			<h2><?php esc_html_e( 'Work orders', 'zeplanix-flow' ); ?></h2>
			<?php if ( ! $all ) : ?><p class="zfa-meta"><?php esc_html_e( 'No work order yet. Open one from the appointment in the schedule.', 'zeplanix-flow' ); ?></p><?php endif; ?>
			<ul class="zfa-timeline">
				<?php foreach ( $all as $w ) : ?>
					<li><strong><a href="<?php echo esc_url( self::url( (int) $w['id'] ) ); ?>"><?php echo esc_html( $w['number'] ); ?></a> <?php echo self::pill( $w ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pill() ontsnapt zelf met esc_* ?></strong><small><?php echo esc_html( $w['title'] ); ?></small></li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $plan ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="zeplanix_flow_wo_open"><input type="hidden" name="dossier" value="<?php echo (int) $d['id']; ?>">
					<?php wp_nonce_field( 'zeplanix_flow_wo_open' ); ?>
					<button class="zfa-btn zfa-sub"><?php esc_html_e( 'New work order', 'zeplanix-flow' ); ?></button>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Knop "Werkbon" bij een afspraak in de agenda.
	 *
	 * @param array $r Afspraak (agenda-rij).
	 */
	public static function agenda_button( array $r ) {
		if ( ! in_array( $r['status'], array( 'confirmed', 'done', 'needs_reschedule' ), true ) ) {
			return;
		}
		if ( ! Access::can_plan() && (int) $r['staff_id'] !== Access::my_staff_id() ) {
			return;
		}
		$have = W::for_appointment( (int) $r['id'] );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"><input type="hidden" name="action" value="zeplanix_flow_wo_open"><input type="hidden" name="appointment" value="' . (int) $r['id'] . '">';
		wp_nonce_field( 'zeplanix_flow_wo_open' );
		echo '<button class="zfa-btn" type="submit">' . esc_html( $have ? __( 'Work order', 'zeplanix-flow' ) . ' · ' . ( W::statuses()[ $have['status'] ] ?? '' ) : __( 'Open work order', 'zeplanix-flow' ) ) . '</button></form> ';
	}

	/* ------------------------------------------------------------------ acties */

	/**
	 * Kwam het formulier uit de werkplek op de website (Pro, 0.14.0)? Dan gaat het antwoord daarheen terug.
	 * Staat de werkplek uit, dan gewoon naar het beheer.
	 */
	private static function to_workspace() {
		return 'werkplek' === self::$back && \Zeplanix\Flow\Plugin::ws_on();
	}

	/**
	 * Veld "back" van het formulier, gezet in action()/action_open() ná de nonce (0.15.1: geen $_POST buiten de handler).
	 *
	 * @var string
	 */
	private static $back = '';

	/** Terug naar de werkbon (in het beheer of in de werkplek). */
	private static function back( $id, array $args = array(), $anchor = '' ) {
		if ( self::to_workspace() ) {
			if ( in_array( $args['zfm'] ?? '', array( 'clock', 'stopped' ), true ) ) {
				$anchor = 'zw-clock'; // In de werkplek staat de klok bovenaan, niet bij de uren.
			}
			wp_safe_redirect( \Zeplanix\Flow\Front\WorkspaceWork::wo_url( (int) $id, $args ) . ( '' !== $anchor ? '#' . $anchor : '' ) );
			exit;
		}
		wp_safe_redirect( self::url( $id, $args ) . ( '' !== $anchor ? '#' . $anchor : '' ) );
		exit;
	}

	/** Werkbon openen of maken (vanuit agenda of dossier). */
	public static function action_open() {
		check_admin_referer( 'zeplanix_flow_wo_open' );
		if ( 'none' === Access::scope() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$p          = Req::post();
		self::$back = sanitize_key( $p['back'] ?? '' );
		$aid        = absint( $p['appointment'] ?? 0 );
		$res = $aid ? W::open_for_appointment( $aid ) : W::create( absint( $p['dossier'] ?? 0 ) );
		if ( is_wp_error( $res ) ) {
			$to = self::to_workspace() ? \Zeplanix\Flow\Front\Workspace::url( array( 'v' => 'agenda', 'zfe' => $res->get_error_message() ) ) : add_query_arg( array( 'page' => self::PAGE, 'zfe' => $res->get_error_message() ), Req::nav( admin_url( 'admin.php' ) ) );
			wp_safe_redirect( $to );
			exit;
		}
		self::back( (int) $res );
	}

	/** Alle handelingen op een werkbon (nonce eerst; rechten per werkbon in de domeinlaag). */
	public static function action() {
		check_admin_referer( 'zeplanix_flow_wo' ); // Eerst de nonce, dan pas een veld (0.15.1, LL 333); rechten per werkbon in de domeinlaag.
		$p          = Req::post();
		self::$back = sanitize_key( $p['back'] ?? '' );
		$id         = absint( $p['id'] ?? 0 );
		if ( 'none' === Access::scope() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$do  = sanitize_key( $p['do'] ?? '' );
		$key = (string) ( $p['k'] ?? '' );
		$msg = 'saved';
		$anc = '';
		switch ( $do ) {
			case 'add_task':
			case 'add_labour':
			case 'add_material':
			case 'add_extra':
				$type = substr( $do, 4 );
				$res  = W::add_line( $id, $type, $p, $key );
				$msg  = 'added';
				$anc  = array( 'task' => 'zfw-work', 'labour' => 'zfw-hours', 'material' => 'zfw-material', 'extra' => 'zfw-extra' )[ $type ];
				break;
			case 'done':
				$res = W::set_done( absint( $p['line'] ?? 0 ), ! empty( $p['v'] ) );
				$anc = 'zfw-work';
				break;
			case 'remove':
				$res = W::delete_line( absint( $p['line'] ?? 0 ) );
				$msg = 'removed';
				break;
			case 'edit_line':
				$l   = W::line( absint( $p['line'] ?? 0 ) );
				$res = W::update_line( absint( $p['line'] ?? 0 ), $p );
				$msg = 'changed';
				$anc = $l ? ( array( 'task' => 'zfw-work', 'labour' => 'zfw-hours', 'material' => 'zfw-material', 'extra' => 'zfw-extra' )[ $l['type'] ] ?? '' ) : '';
				break;
			case 'photo_pdf':
				$res = W::set_photo_pdf( absint( $p['photo'] ?? 0 ), ! empty( $p['v'] ) );
				$msg = ! empty( $p['v'] ) ? 'inpdf' : 'notinpdf';
				$anc = 'zfw-photos';
				break;
			case 'clock_start':
				$res = W::clock_start( $id );
				$msg = 'clock';
				$anc = 'zfw-hours';
				break;
			case 'clock_stop':
				$res = W::clock_stop( $id );
				$msg = 'stopped';
				$anc = 'zfw-hours';
				break;
			case 'notes':
				$res = W::save_notes( $id, $p );
				$anc = 'zfw-notes';
				break;
			case 'assign':
				$res = W::assign( $id, absint( $p['staff_id'] ?? 0 ) );
				break;
			case 'photos':
				$res = W::add_photos( $id, self::files( 'photos' ), true, ! empty( $p['in_pdf'] ) );
				$msg = 'photos';
				$anc = 'zfw-photos';
				if ( ! is_wp_error( $res ) && $res['errors'] ) {
					$res = new \WP_Error( 'photos', implode( ' ', $res['errors'] ) );
				}
				break;
			case 'extra_accept':
			case 'extra_decline':
				$dec = 'extra_accept' === $do ? 'accepted' : 'declined';
				$res = W::decide_extras( $id, (string) ( $p['sha'] ?? '' ), $dec, $p, 'onsite' );
				$msg = $dec;
				$anc = 'zfw-extra';
				break;
			case 'extra_link':
				$res = W::send_extras_link( $id );
				$msg = ! is_wp_error( $res ) && in_array( $res['mail'], array( 'sent', 'duplicate' ), true ) ? 'linksent' : 'linkcopy';
				$anc = 'zfw-extra';
				break;
			case 'complete':
				$res = W::complete( $id, $p );
				$msg = is_wp_error( $res ) ? 'completed' : self::mail_msg( (string) $res['mail'] );
				break;
			case 'reopen':
				$res = W::reopen( $id );
				$msg = 'reopened';
				break;
			case 'cancel':
				$res = W::cancel( $id );
				$msg = 'cancelled';
				break;
			default:
				$res = new \WP_Error( 'do', 'unknown action' );
		}
		if ( is_wp_error( $res ) ) {
			$st = (array) $res->get_error_data();
			if ( 403 === (int) ( $st['status'] ?? 0 ) ) {
				wp_die( esc_html( $res->get_error_message() ), '', array( 'response' => 403 ) );
			}
			$args = array( 'zfe' => $res->get_error_message() );
			if ( self::to_workspace() && in_array( $do, array( 'complete', 'extra_accept' ), true ) ) {
				$args['teken'] = 'complete' === $do ? 'af' : 'meer'; // Het onderblad opnieuw open, met de fout erin.
				$anc           = 'zw-sheet-' . $args['teken'];
			}
			self::back( $id, $args, $anc );
		}
		if ( 'complete' === $do && self::to_workspace() ) {
			wp_safe_redirect( \Zeplanix\Flow\Front\Workspace::url( array( 'v' => 'klaar', 'wo' => $id, 'zfm' => $msg ) ) );
			exit;
		}
		self::back( $id, array( 'zfm' => $msg ), $anc );
	}

	/**
	 * Melding na het afronden volgens het resultaat van de mail. "failed" zei vroeger ook "de klant kreeg de werkbon".
	 *
	 * @param string $mail sent|duplicate|invalid|failed.
	 * @return string
	 */
	public static function mail_msg( $mail ) {
		if ( 'invalid' === $mail ) {
			return 'nomail';
		}
		return 'failed' === $mail ? 'mailfail' : 'completed';
	}

	/**
	 * Geüploade bestanden van een meervoudig veld (0.15.5: via Core\Req::files, elk element opgeschoond).
	 * Alleen aangeroepen vanuit action(), na check_admin_referer().
	 *
	 * @param string $field Veldnaam.
	 */
	private static function files( $field ) {
		if ( ! did_action( 'check_admin_referer' ) ) {
			return array();
		}
		return Req::files( $field );
	}

	/** Pdf in het beheer (nonce + recht). */
	public static function action_doc() {
		// Eerst de nonce, dan pas een veld lezen (WordPress.org, LL 333); rechten per werkbon hieronder.
		check_admin_referer( 'zeplanix_flow_wo_doc' );
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		$v  = isset( $_GET['v'] ) ? absint( wp_unslash( $_GET['v'] ) ) : 0;
		$w = W::get( $id );
		if ( ! $w || ! W::can_see( $w ) ) {
			wp_die( esc_html__( 'You are not allowed to view this file.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$bytes = 0 === $v ? W::pdf( $id, 0 ) : W::document_bytes( $id, $v );
		if ( is_wp_error( $bytes ) ) {
			wp_die( esc_html( $bytes->get_error_message() ), '', array( 'response' => 404 ) );
		}
		Q::stream_pdf( $bytes, $w['number'] . ( $v ? '-v' . $v : '-preview' ) . '.pdf' );
	}
}
