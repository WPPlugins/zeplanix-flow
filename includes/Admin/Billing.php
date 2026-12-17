<?php
/**
 * Beheer: facturatie via het boekhoudpakket (M7a). Scherm met wat te factureren valt, CSV-voorstel, registratie van het
 * factuurnummer, bewust uitstellen of niet factureren. Alleen planner en eigenaar.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Core\Req;
use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Domain\Billing as B;
use Zeplanix\Flow\Domain\Catalog;
use Zeplanix\Flow\Domain\Dossiers as D;
use Zeplanix\Flow\Domain\Tasks;

defined( 'ABSPATH' ) || exit;

/**
 * Scherm "Facturatie".
 */
final class Billing {

	const PAGE = 'zeplanix-flow-billing';

	/** Haken. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 12 );
		add_action( 'admin_post_zeplanix_flow_billing', array( __CLASS__, 'action' ) );
		add_action( 'admin_post_zeplanix_flow_billing_csv', array( __CLASS__, 'csv' ) );
	}

	/** Submenu. */
	public static function menu() {
		add_submenu_page( Dossiers::PAGE, __( 'Invoicing', 'zeplanix-flow' ), __( 'Invoicing', 'zeplanix-flow' ), Access::PLAN, self::PAGE, array( __CLASS__, 'page' ) );
	}

	/** Link naar het scherm. */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), Req::nav( admin_url( 'admin.php' ) ) );
	}

	/** Pakketnaam voor in teksten. */
	private static function package() {
		$p = trim( (string) Util::setting( 'accounting' ) );
		return '' !== $p ? $p : __( 'your accounting software', 'zeplanix-flow' );
	}

	/** Het scherm. */
	public static function page() {
		if ( ! Access::can_plan() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ) );
		}
		$tab  = Req::key( 'tab', 'todo' );
		$tab  = in_array( $tab, array( 'todo', 'postponed', 'done' ), true ) ? $tab : 'todo';
		$rows = B::overview( $tab );
		$st   = B::states();
		?>
		<div class="wrap zfa zfa-billing">
			<header class="zfa-head">
				<div>
					<h1><?php esc_html_e( 'Invoicing', 'zeplanix-flow' ); ?></h1>
					<p class="zfa-sub"><?php echo esc_html( sprintf( /* translators: %s: accounting software */ __( 'Flow does not number invoices itself. Make the invoice in %s, then register its number here. Flow then knows what is invoiced and warns you about forgotten invoices.', 'zeplanix-flow' ), self::package() ) ); ?></p>
				</div>
				<nav class="zfa-tabs">
					<?php foreach ( array( 'todo' => __( 'To invoice', 'zeplanix-flow' ), 'postponed' => __( 'Postponed or not invoiced', 'zeplanix-flow' ), 'done' => __( 'Invoiced', 'zeplanix-flow' ) ) as $k => $label ) : ?>
						<a class="<?php echo $k === $tab ? 'is-on' : ''; ?>" href="<?php echo esc_url( self::url( array( 'tab' => $k ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
					<?php endforeach; ?>
				</nav>
			</header>
			<?php Today::notice(); ?>
			<?php if ( ! $rows ) : ?>
				<div class="zfa-empty"><h2><?php esc_html_e( 'Nothing here.', 'zeplanix-flow' ); ?></h2></div>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-zf-repeat>
					<input type="hidden" name="action" value="zeplanix_flow_billing_csv">
					<?php wp_nonce_field( 'zeplanix_flow_billing_csv' ); ?>
					<div class="zfa-card zfa-table-wrap">
						<table class="zfa-table" data-zf-billing="<?php echo esc_attr( $tab ); ?>">
							<thead><tr>
								<th><input type="checkbox" aria-label="<?php esc_attr_e( 'Select all', 'zeplanix-flow' ); ?>" onclick="document.querySelectorAll('[name=&quot;d[]&quot;]').forEach(function(c){c.checked=this.checked}.bind(this))"></th>
								<th><?php esc_html_e( 'File', 'zeplanix-flow' ); ?></th>
								<th><?php esc_html_e( 'Customer', 'zeplanix-flow' ); ?></th>
								<th><?php esc_html_e( 'Completed', 'zeplanix-flow' ); ?></th>
								<th class="zfa-num-r"><?php esc_html_e( 'Work done', 'zeplanix-flow' ); ?></th>
								<th class="zfa-num-r"><?php esc_html_e( 'Invoiced', 'zeplanix-flow' ); ?></th>
								<th class="zfa-num-r"><?php esc_html_e( 'Still to invoice', 'zeplanix-flow' ); ?></th>
								<th><?php esc_html_e( 'Status', 'zeplanix-flow' ); ?></th>
							</tr></thead>
							<tbody>
							<?php foreach ( $rows as $r ) : ?>
								<?php $b = $r['billing']; ?>
								<tr data-zf-row="<?php echo (int) $r['id']; ?>">
									<td><input type="checkbox" name="d[]" value="<?php echo (int) $r['id']; ?>" aria-label="<?php echo esc_attr( $r['number'] ); ?>"></td>
									<td><a class="zfa-num" href="<?php echo esc_url( Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . (int) $r['id'] ) ) . '#zf-billing' ); ?>"><?php echo esc_html( $r['number'] ); ?></a></td>
									<td><?php echo esc_html( D::display_name( $r ) ); ?></td>
									<td><?php echo esc_html( Tasks::when( $b['finished'] ) ); ?></td>
									<td class="zfa-num-r"><?php echo esc_html( Catalog::money( $b['expected'] ) ); ?></td>
									<td class="zfa-num-r"><?php echo esc_html( Catalog::money( $b['invoiced'] ) ); ?></td>
									<td class="zfa-num-r"><strong><?php echo esc_html( Catalog::money( $b['open'] ) ); ?></strong></td>
									<td><span class="zfa-pill zfa-bill-<?php echo esc_attr( $b['state'] ); ?>"><?php echo esc_html( $st[ $b['state'] ] ?? $b['state'] ); ?></span><?php echo 'postponed' === $b['state'] && $b['until'] ? '<br><small>' . esc_html( sprintf( /* translators: %s: date */ __( 'until %s', 'zeplanix-flow' ), \Zeplanix\Flow\Domain\Quotes::date( $b['until'] ) ) ) . '</small>' : ''; ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
					<p><button class="zfa-btn"><?php esc_html_e( 'Download invoice proposal (CSV)', 'zeplanix-flow' ); ?></button>
						<span class="zfa-meta"><?php esc_html_e( 'One line per completed item, with quantity, unit price and VAT rate, to copy into your accounting software.', 'zeplanix-flow' ); ?></span></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Blok "Facturatie" in het dossier (planner).
	 *
	 * @param array $d Dossier.
	 */
	public static function dossier_card( array $d ) {
		if ( ! Access::can_plan() ) {
			return;
		}
		$b  = B::summary( (int) $d['id'] );
		$st = B::states();
		if ( 'none' === $b['state'] && ! $b['records'] && '' === $b['mode'] ) {
			return; // Nog niets afgerond: geen blok.
		}
		$form = static function ( $do, $extra = '' ) use ( $d ) {
			echo '<input type="hidden" name="action" value="zeplanix_flow_billing"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="dossier" value="' . (int) $d['id'] . '">' . $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- opgebouwd met esc_*
			wp_nonce_field( 'zeplanix_flow_billing' );
		};
		?>
		<section class="zfa-card zfa-wide zfa-billcard" id="zf-billing" data-zf-state="<?php echo esc_attr( $b['state'] ); ?>">
			<h2><?php esc_html_e( 'Invoicing', 'zeplanix-flow' ); ?> <span class="zfa-pill zfa-bill-<?php echo esc_attr( $b['state'] ); ?>"><?php echo esc_html( $st[ $b['state'] ] ?? $b['state'] ); ?></span></h2>
			<dl class="zfa-dl">
				<dt><?php esc_html_e( 'Work done (incl. VAT)', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( Catalog::money( $b['expected'] ) ); ?></dd>
				<dt><?php esc_html_e( 'Invoiced', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( Catalog::money( $b['invoiced'] ) ); ?></dd>
				<dt><?php esc_html_e( 'Still to invoice', 'zeplanix-flow' ); ?></dt><dd><strong data-zf-open="<?php echo (int) $b['open']; ?>"><?php echo esc_html( Catalog::money( $b['open'] ) ); ?></strong></dd>
				<?php if ( $b['deposits'] ) : ?>
					<dt><?php esc_html_e( 'Payments received', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( Catalog::money( $b['deposits'] ) ); ?> <small><?php esc_html_e( 'deduct on the invoice', 'zeplanix-flow' ); ?></small></dd>
				<?php endif; ?>
			</dl>
			<?php if ( $b['workorders'] ) : ?>
				<ul class="zfa-timeline">
					<?php foreach ( $b['workorders'] as $w ) : ?>
						<li><strong><?php echo esc_html( $w['number'] . ( $w['version'] > 1 ? ' · v' . $w['version'] : '' ) ); ?></strong><small><?php echo esc_html( Tasks::when( $w['finished'] ) . ' · ' . Catalog::money( (int) ( $w['totals']['incl'] ?? 0 ) ) ); ?></small></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( $b['records'] ) : ?>
				<h3><?php esc_html_e( 'Registered', 'zeplanix-flow' ); ?></h3>
				<ul class="zfa-timeline">
					<?php foreach ( $b['records'] as $r ) : ?>
						<li><strong><?php echo esc_html( ( 'credit' === $r['kind'] ? __( 'Credit note', 'zeplanix-flow' ) : __( 'Invoice', 'zeplanix-flow' ) ) . ' ' . $r['ext_number'] ); ?></strong>
							<small><?php echo esc_html( \Zeplanix\Flow\Domain\Quotes::date( $r['ext_date'] ) . ' · ' . ( 'credit' === $r['kind'] ? '− ' : '' ) . Catalog::money( (int) $r['amount_cents'] ) . ( '' !== $r['note'] ? ' · ' . $r['note'] : '' ) ); ?></small>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="zfa-inline"><?php $form( 'remove', '<input type="hidden" name="id" value="' . (int) $r['id'] . '">' ); ?><button class="zfa-link" onclick="return confirm(this.dataset.q)" data-q="<?php esc_attr_e( 'Remove this registration? The invoice itself stays in your accounting software.', 'zeplanix-flow' ); ?>"><?php esc_html_e( 'Remove', 'zeplanix-flow' ); ?></button></form>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( 'skipped' === $b['state'] || 'postponed' === $b['state'] ) : ?>
				<p class="zfa-note"><?php echo esc_html( ( 'skipped' === $b['state'] ? __( 'Not invoiced, on purpose:', 'zeplanix-flow' ) : sprintf( /* translators: %s: date */ __( 'Postponed until %s:', 'zeplanix-flow' ), \Zeplanix\Flow\Domain\Quotes::date( $b['until'] ) ) ) . ' ' . $b['note'] ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php $form( 'clear' ); ?><button class="zfa-btn zfa-sub"><?php esc_html_e( 'Invoice after all', 'zeplanix-flow' ); ?></button></form>
			<?php endif; ?>
			<div class="zfa-row">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="zfa-form zfa-regform">
					<?php $form( 'register', '<input type="hidden" name="k" value="' . esc_attr( wp_generate_uuid4() ) . '">' ); ?>
					<h3><?php echo esc_html( sprintf( /* translators: %s: accounting software */ __( 'Register an invoice from %s', 'zeplanix-flow' ), self::package() ) ); ?></h3>
					<label class="zfa-field"><span><?php esc_html_e( 'Type', 'zeplanix-flow' ); ?></span>
						<select name="kind"><option value="invoice"><?php esc_html_e( 'Invoice', 'zeplanix-flow' ); ?></option><option value="credit"><?php esc_html_e( 'Credit note', 'zeplanix-flow' ); ?></option></select></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Number', 'zeplanix-flow' ); ?></span><input type="text" name="number" required maxlength="60"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Date', 'zeplanix-flow' ); ?></span><input type="date" name="date" required value="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Amount incl. VAT', 'zeplanix-flow' ); ?></span><input type="text" inputmode="decimal" name="amount" required value="<?php echo $b['open'] ? esc_attr( number_format( $b['open'] / 100, 2, ',', '' ) ) : ''; ?>"></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Note (optional)', 'zeplanix-flow' ); ?></span><input type="text" name="note" maxlength="255"></label>
					<button class="zfa-btn"><?php esc_html_e( 'Register', 'zeplanix-flow' ); ?></button>
				</form>
				<div>
					<?php if ( in_array( $b['state'], array( 'open', 'partial', 'postponed' ), true ) ) : ?>
					<h3><?php esc_html_e( 'Not now', 'zeplanix-flow' ); ?></h3>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="zfa-form"><?php $form( 'postpone' ); ?>
						<label class="zfa-field"><span><?php esc_html_e( 'Postpone invoicing until', 'zeplanix-flow' ); ?></span><input type="date" name="until" required></label>
						<label class="zfa-field"><span><?php esc_html_e( 'Why (optional)', 'zeplanix-flow' ); ?></span><input type="text" name="note" maxlength="500"></label>
						<button class="zfa-btn zfa-sub"><?php esc_html_e( 'Postpone', 'zeplanix-flow' ); ?></button>
					</form>
					<details class="zfa-ignore"><summary><?php esc_html_e( 'Do not invoice…', 'zeplanix-flow' ); ?></summary>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php $form( 'skip' ); ?>
							<label class="zfa-field"><span><?php esc_html_e( 'Why is this file not invoiced? (required)', 'zeplanix-flow' ); ?></span><textarea name="note" rows="2" required minlength="3"></textarea></label>
							<button class="zfa-btn zfa-sub"><?php esc_html_e( 'Do not invoice', 'zeplanix-flow' ); ?></button>
						</form>
					</details>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-zf-repeat><input type="hidden" name="action" value="zeplanix_flow_billing_csv"><input type="hidden" name="d[]" value="<?php echo (int) $d['id']; ?>"><?php wp_nonce_field( 'zeplanix_flow_billing_csv' ); ?>
						<button class="zfa-link"><?php esc_html_e( 'Download invoice proposal (CSV)', 'zeplanix-flow' ); ?></button></form>
				</div>
			</div>
		</section>
		<?php
	}

	/** Acties uit het dossierblok (nonce + rechten in de domeinlaag). */
	public static function action() {
		check_admin_referer( 'zeplanix_flow_billing' );
		if ( ! Access::can_plan() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$p   = Req::post();
		$did = absint( $p['dossier'] ?? 0 );
		$do  = sanitize_key( $p['do'] ?? '' );
		$map = array(
			'register' => 'billed',
			'remove'   => 'unbilled',
			'postpone' => 'billpostponed',
			'skip'     => 'billskipped',
			'clear'    => 'billresumed',
		);
		switch ( $do ) {
			case 'register':
				$res = B::register( $did, array( 'kind' => $p['kind'] ?? '', 'number' => $p['number'] ?? '', 'date' => $p['date'] ?? '', 'amount' => $p['amount'] ?? '', 'note' => $p['note'] ?? '' ), (string) ( $p['k'] ?? '' ) );
				break;
			case 'remove':
				$res = B::remove( absint( $p['id'] ?? 0 ) );
				break;
			case 'postpone':
			case 'skip':
			case 'clear':
				$res = B::decide( $did, $do, (string) ( $p['note'] ?? '' ), (string) ( $p['until'] ?? '' ) );
				break;
			default:
				$res = new \WP_Error( 'do', 'unknown action' );
		}
		if ( ! is_wp_error( $res ) ) {
			Tasks::scan( true ); // Melding "niet gefactureerd" meteen bijwerken.
		}
		$args = is_wp_error( $res ) ? array( 'zfe' => $res->get_error_message() ) : array( 'zfm' => $map[ $do ] );
		wp_safe_redirect( add_query_arg( $args, Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . $did ) ) ) . '#zf-billing' );
		exit;
	}

	/** CSV-voorstel downloaden. */
	public static function csv() {
		check_admin_referer( 'zeplanix_flow_billing_csv' );
		if ( ! Access::can_plan() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$in  = Req::post();
		$ids = array_filter( array_map( 'absint', (array) ( $in['d'] ?? array() ) ) );
		if ( ! $ids ) {
			wp_safe_redirect( self::url( array( 'zfe' => __( 'Select at least one file.', 'zeplanix-flow' ) ) ) );
			exit;
		}
		Util::audit( null, 'billing.exported', array( 'files' => count( $ids ) ) );
		$body = B::csv( $ids );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="flow-factuurvoorstel-' . wp_date( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- csv-download (text/csv), geen HTML
		exit;
	}
}

