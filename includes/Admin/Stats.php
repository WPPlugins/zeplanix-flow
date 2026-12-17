<?php
/**
 * Beheer: statistieken (M9a). Alleen de eigenaar. Alleen lezen: geen formulieren, geen handlers.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Core\Req;
use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Domain\Quotes as Q;
use Zeplanix\Flow\Domain\Stats as S;
use Zeplanix\Flow\Domain\Workorders as W;

defined( 'ABSPATH' ) || exit;

/**
 * Scherm "Statistieken".
 */
final class Stats {

	const PAGE = 'zeplanix-flow-stats';

	/** Haken. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 13 );
	}

	/** Submenu (alleen de eigenaar). */
	public static function menu() {
		add_submenu_page( Dossiers::PAGE, __( 'Statistics', 'zeplanix-flow' ), __( 'Statistics', 'zeplanix-flow' ), Access::OWNER, self::PAGE, array( __CLASS__, 'page' ) );
	}

	/** Link naar een periode. */
	public static function url( array $p ) {
		return add_query_arg(
			array(
				'page' => self::PAGE,
				'p'    => $p['kind'],
				'd'    => $p['from'],
			),
			Req::nav( admin_url( 'admin.php' ) )
		);
	}

	/** Gekozen periode uit de adresbalk. */
	public static function current() {
		$kind = Req::key( 'p', 'month' );
		$ymd  = Req::arg( 'd', '' );
		return S::period( $kind, $ymd );
	}

	/** Percentage of "—". */
	private static function pct( $rate ) {
		if ( null === $rate ) {
			return '—';
		}
		// Onder 10 % één decimaal: 2 uur op een volle maand is 0,3 %, geen "0 %".
		return number_format_i18n( 100 * $rate, $rate > 0 && $rate < 0.1 ? 1 : 0 ) . ' %';
	}

	/** Vergelijking met de vorige periode. */
	private static function before( $text ) {
		/* translators: %s: value in the previous period */
		return '<small class="zfa-st-prev">' . esc_html( sprintf( __( 'previous period: %s', 'zeplanix-flow' ), $text ) ) . '</small>';
	}

	/** Eén kerncijfer. */
	private static function tile( $key, $label, $value, $raw, $extra = '' ) {
		echo '<div class="zfa-st-tile" data-zf-stat="' . esc_attr( $key ) . '" data-zf-value="' . esc_attr( (string) $raw ) . '"><span class="zfa-st-label">' . esc_html( $label ) . '</span><strong class="zfa-st-big">' . esc_html( $value ) . '</strong>' . $extra . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $extra is al ontsnapt.
	}

	/** Een regel in een lijstje. */
	private static function row( $key, $label, $value, $raw ) {
		echo '<li data-zf-stat="' . esc_attr( $key ) . '" data-zf-value="' . esc_attr( (string) $raw ) . '"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( $value ) . '</strong></li>';
	}

	/** Het scherm. */
	public static function page() {
		if ( ! S::allowed() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$p   = self::current();
		$rep = S::report( $p );
		if ( is_wp_error( $rep ) ) {
			wp_die( esc_html( $rep->get_error_message() ), '', array( 'response' => 403 ) );
		}
		$next   = S::next( $p );
		$kinds  = array(
			'month'   => __( 'Month', 'zeplanix-flow' ),
			'quarter' => __( 'Quarter', 'zeplanix-flow' ),
			'year'    => __( 'Year', 'zeplanix-flow' ),
		);
		$today  = wp_date( 'Y-m-d' );
		$rq     = $rep['requests'];
		$qt     = $rep['quotes'];
		$rv     = $rep['revenue'];
		$oc     = $rep['occupancy'];
		$mt     = $rep['maintenance'];
		$bf     = $rep['before'];
		$months = S::months( 12, $p['to'] );
		?>
		<div class="wrap zfa zfa-stats" data-zf-period="<?php echo esc_attr( $p['kind'] . ':' . $p['from'] . ':' . $p['to'] ); ?>">
			<header class="zfa-head">
				<div>
					<p class="zfa-eyebrow"><?php esc_html_e( 'Statistics', 'zeplanix-flow' ); ?></p>
					<h1><?php echo esc_html( S::label( $p ) ); ?></h1>
					<p class="zfa-sub"><?php esc_html_e( 'Figures from your requests, quotes, work orders and schedule. Amounts excluding VAT.', 'zeplanix-flow' ); ?></p>
				</div>
				<div class="zfa-st-nav">
					<nav class="zfa-tabs" aria-label="<?php esc_attr_e( 'Period', 'zeplanix-flow' ); ?>">
						<?php foreach ( $kinds as $k => $label ) : ?>
							<a class="<?php echo $k === $p['kind'] ? 'is-on' : ''; ?>" href="<?php echo esc_url( self::url( S::period( $k, $p['from'] <= $today && $today <= $p['to'] ? $today : $p['from'] ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
						<?php endforeach; ?>
					</nav>
					<nav class="zfa-tabs zfa-st-step">
						<a href="<?php echo esc_url( self::url( S::previous( $p ) ) ); ?>" data-zf-nav="prev">‹ <?php esc_html_e( 'Previous', 'zeplanix-flow' ); ?></a>
						<a href="<?php echo esc_url( self::url( S::period( $p['kind'], $today ) ) ); ?>" data-zf-nav="now"><?php esc_html_e( 'Now', 'zeplanix-flow' ); ?></a>
						<?php if ( ! S::is_future( $next ) ) : ?>
							<a href="<?php echo esc_url( self::url( $next ) ); ?>" data-zf-nav="next"><?php esc_html_e( 'Next', 'zeplanix-flow' ); ?> ›</a>
						<?php endif; ?>
					</nav>
				</div>
			</header>

			<div class="zfa-st-grid">
				<section class="zfa-card zfa-st-card" data-zf-section="requests">
					<h2><?php esc_html_e( 'Requests', 'zeplanix-flow' ); ?></h2>
					<?php self::tile( 'requests', __( 'New requests', 'zeplanix-flow' ), number_format_i18n( $rq['count'] ), $rq['count'], self::before( number_format_i18n( $bf['requests']['count'] ) ) ); ?>
					<ul class="zfa-st-list">
						<?php self::row( 'requests_quoted', __( 'Of which received a quote', 'zeplanix-flow' ), number_format_i18n( $rq['quoted'] ), $rq['quoted'] ); ?>
						<?php self::row( 'requests_accepted', __( 'Of which accepted a quote', 'zeplanix-flow' ), number_format_i18n( $rq['accepted'] ), $rq['accepted'] ); ?>
					</ul>
				</section>

				<section class="zfa-card zfa-st-card" data-zf-section="quotes">
					<h2><?php esc_html_e( 'Quotes', 'zeplanix-flow' ); ?></h2>
					<?php self::tile( 'quotes_value', __( 'Value accepted', 'zeplanix-flow' ), Q::money( $qt['value'] ), $qt['value'], self::before( Q::money( $bf['quotes']['value'] ) ) ); ?>
					<ul class="zfa-st-list">
						<?php self::row( 'quotes_sent', __( 'Sent', 'zeplanix-flow' ), number_format_i18n( $qt['sent'] ), $qt['sent'] ); ?>
						<?php self::row( 'quotes_accepted', __( 'Accepted', 'zeplanix-flow' ), number_format_i18n( $qt['accepted'] ), $qt['accepted'] ); ?>
						<?php self::row( 'quotes_declined', __( 'Declined', 'zeplanix-flow' ), number_format_i18n( $qt['declined'] ), $qt['declined'] ); ?>
						<?php self::row( 'quotes_expired', __( 'Expired', 'zeplanix-flow' ), number_format_i18n( $qt['expired'] ), $qt['expired'] ); ?>
						<?php self::row( 'quotes_rate', __( 'Success rate', 'zeplanix-flow' ), self::pct( $qt['rate'] ), null === $qt['rate'] ? '' : round( $qt['rate'], 4 ) ); ?>
					</ul>
				</section>

				<section class="zfa-card zfa-st-card" data-zf-section="revenue">
					<h2><?php esc_html_e( 'Revenue from work orders', 'zeplanix-flow' ); ?></h2>
					<?php self::tile( 'revenue', __( 'Completed work', 'zeplanix-flow' ), Q::money( $rv['excl'] ), $rv['excl'], self::before( Q::money( $bf['revenue']['excl'] ) ) ); ?>
					<ul class="zfa-st-list">
						<?php self::row( 'revenue_incl', __( 'Including VAT', 'zeplanix-flow' ), Q::money( $rv['incl'] ), $rv['incl'] ); ?>
						<?php self::row( 'revenue_count', __( 'Work orders completed', 'zeplanix-flow' ), number_format_i18n( $rv['count'] ), $rv['count'] ); ?>
						<?php self::row( 'revenue_average', __( 'Average per work order', 'zeplanix-flow' ), Q::money( $rv['average'] ), $rv['average'] ); ?>
						<?php self::row( 'revenue_minutes', __( 'Hours worked', 'zeplanix-flow' ), W::duration( $rv['minutes'] ), $rv['minutes'] ); ?>
					</ul>
				</section>

				<section class="zfa-card zfa-st-card" data-zf-section="occupancy">
					<h2><?php esc_html_e( 'Occupancy', 'zeplanix-flow' ); ?></h2>
					<?php
					/* translators: 1: booked hours, 2: available hours */
					$sub = '<small class="zfa-st-prev">' . esc_html( sprintf( __( '%1$s booked of %2$s working time', 'zeplanix-flow' ), W::duration( $oc['booked'] ), W::duration( $oc['available'] ) ) ) . '</small>';
					self::tile( 'occupancy', __( 'Booked working time', 'zeplanix-flow' ), self::pct( $oc['rate'] ), null === $oc['rate'] ? '' : round( $oc['rate'], 4 ), $sub );
					?>
					<ul class="zfa-st-list">
						<?php self::row( 'appointments', __( 'Appointments', 'zeplanix-flow' ), number_format_i18n( $oc['appointments'] ), $oc['appointments'] ); ?>
						<?php self::row( 'no_shows', __( 'No-shows', 'zeplanix-flow' ), number_format_i18n( $oc['no_shows'] ), $oc['no_shows'] ); ?>
					</ul>
					<?php if ( ! $oc['staff'] || ! $oc['available'] ) : ?>
						<p class="zfa-meta"><?php esc_html_e( 'Set working hours for your team to see the occupancy.', 'zeplanix-flow' ); ?></p>
					<?php elseif ( count( $oc['staff'] ) > 1 ) : ?>
						<ul class="zfa-st-list zfa-st-staff">
							<?php foreach ( $oc['staff'] as $s ) : ?>
								<li data-zf-staff="<?php echo (int) $s['id']; ?>" data-zf-value="<?php echo esc_attr( null === $s['rate'] ? '' : (string) round( $s['rate'], 4 ) ); ?>"><span><?php echo esc_html( $s['name'] ); ?></span><strong><?php echo esc_html( self::pct( $s['rate'] ) ); ?></strong><i class="zfa-st-bar" style="--zf-w:<?php echo esc_attr( (string) ( null === $s['rate'] ? 0 : min( 100, (int) round( 100 * $s['rate'] ) ) ) ); ?>%"></i></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</section>

				<section class="zfa-card zfa-st-card" data-zf-section="maintenance">
					<h2><?php esc_html_e( 'Maintenance', 'zeplanix-flow' ); ?></h2>
					<?php self::tile( 'maintenance_done', __( 'Maintenance visits done', 'zeplanix-flow' ), number_format_i18n( $mt['done'] ), $mt['done'] ); ?>
					<ul class="zfa-st-list">
						<?php self::row( 'maintenance_due', __( 'Due in this period', 'zeplanix-flow' ), number_format_i18n( $mt['due'] ), $mt['due'] ); ?>
						<?php self::row( 'maintenance_overdue', __( 'Overdue today', 'zeplanix-flow' ), number_format_i18n( $mt['overdue'] ), $mt['overdue'] ); ?>
						<?php self::row( 'maintenance_active', __( 'Active maintenance plans', 'zeplanix-flow' ), number_format_i18n( $mt['active'] ), $mt['active'] ); ?>
					</ul>
				</section>
			</div>

			<?php if ( ! is_wp_error( $months ) ) : ?>
				<?php $max = max( 1, max( wp_list_pluck( $months, 'excl' ) ) ); ?>
				<section class="zfa-card zfa-table-wrap zfa-st-months" data-zf-section="months">
					<h2 class="zfa-st-h"><?php esc_html_e( 'Last 12 months', 'zeplanix-flow' ); ?></h2>
					<table class="zfa-table">
						<thead><tr>
							<th scope="col"><?php esc_html_e( 'Month', 'zeplanix-flow' ); ?></th>
							<th scope="col" class="zfa-st-r"><?php esc_html_e( 'Requests', 'zeplanix-flow' ); ?></th>
							<th scope="col" class="zfa-st-r"><?php esc_html_e( 'Quotes accepted', 'zeplanix-flow' ); ?></th>
							<th scope="col" class="zfa-st-r"><?php esc_html_e( 'Work orders completed', 'zeplanix-flow' ); ?></th>
							<th scope="col" class="zfa-st-r"><?php esc_html_e( 'Revenue', 'zeplanix-flow' ); ?></th>
						</tr></thead>
						<tbody>
							<?php foreach ( $months as $m ) : ?>
								<tr data-zf-month="<?php echo esc_attr( substr( $m['period']['from'], 0, 7 ) ); ?>">
									<td><a href="<?php echo esc_url( self::url( $m['period'] ) ); ?>"><?php echo esc_html( S::label( $m['period'] ) ); ?></a></td>
									<td class="zfa-st-r"><?php echo esc_html( number_format_i18n( $m['requests'] ) ); ?></td>
									<td class="zfa-st-r"><?php echo esc_html( number_format_i18n( $m['accepted'] ) ); ?></td>
									<td class="zfa-st-r"><?php echo esc_html( number_format_i18n( $m['workorders'] ) ); ?></td>
									<td class="zfa-st-r zfa-st-money"><span><?php echo esc_html( Q::money( $m['excl'] ) ); ?></span><i class="zfa-st-bar" style="--zf-w:<?php echo esc_attr( (string) max( 0, (int) round( 100 * $m['excl'] / $max ) ) ); ?>%"></i></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</section>
			<?php endif; ?>
		</div>
		<?php
	}
}
