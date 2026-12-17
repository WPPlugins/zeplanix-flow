<?php
/**
 * Marge per opdracht (C5) in het beheer: kaart in het dossier (begroot, werkelijk, verschil). Alleen voor wie kostprijzen
 * mag zien; de rechten zitten in Domain\Margin (null zonder recht), de kaart toont dan niets.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Domain\Margin as M;
use Zeplanix\Flow\Domain\Quotes as Q;

defined( 'ABSPATH' ) || exit;

/**
 * Margekaart.
 */
final class Margin {

	/** Bedrag of streepje. */
	private static function cell( $data, $key ) {
		return $data ? Q::money( (int) $data[ $key ] ) : '—';
	}

	/** Verschil met teken (+/−). */
	private static function signed( $cents ) {
		return ( $cents > 0 ? '+' : '' ) . Q::money( (int) $cents );
	}

	/** Procent met één decimaal (taal van de site) of leeg. */
	public static function pct( $pct ) {
		return null === $pct ? '' : number_format_i18n( (float) $pct, 1 ) . '%';
	}

	/**
	 * Kaart in het dossier.
	 *
	 * @param array $d Dossier.
	 */
	public static function dossier_card( array $d ) {
		$m = M::for_dossier( (int) $d['id'] );
		if ( null === $m ) {
			return;
		}
		$b = $m['budget'];
		$a = $m['actual'];
		$x = $m['diff'];
		?>
		<section class="zfa-card zfa-wide zfa-margin" data-zf-margin>
			<h2><?php esc_html_e( 'Margin per job', 'zeplanix-flow' ); ?></h2>
			<div class="zfa-table-wrap">
				<table class="zfa-table">
					<thead><tr><th></th><th class="zfa-amt"><?php esc_html_e( 'Budgeted', 'zeplanix-flow' ); ?></th><th class="zfa-amt"><?php esc_html_e( 'Actual', 'zeplanix-flow' ); ?></th><th class="zfa-amt"><?php esc_html_e( 'Difference', 'zeplanix-flow' ); ?></th></tr></thead>
					<tbody>
						<tr data-zf-row="revenue"><th scope="row"><?php esc_html_e( 'Revenue excl. VAT', 'zeplanix-flow' ); ?></th><td class="zfa-amt"><?php echo esc_html( self::cell( $b, 'revenue' ) ); ?></td><td class="zfa-amt"><?php echo esc_html( self::cell( $a, 'revenue' ) ); ?></td><td class="zfa-amt"><?php echo esc_html( $x ? self::signed( $x['revenue'] ) : '—' ); ?></td></tr>
						<tr data-zf-row="cost"><th scope="row"><?php esc_html_e( 'Cost price', 'zeplanix-flow' ); ?></th><td class="zfa-amt"><?php echo esc_html( self::cell( $b, 'cost' ) ); ?></td><td class="zfa-amt"><?php echo esc_html( self::cell( $a, 'cost' ) ); ?></td><td class="zfa-amt"><?php echo esc_html( $x ? self::signed( $x['cost'] ) : '—' ); ?></td></tr>
						<tr data-zf-row="margin"><th scope="row"><strong><?php esc_html_e( 'Margin', 'zeplanix-flow' ); ?></strong></th>
							<td class="zfa-amt"><strong><?php echo esc_html( self::cell( $b, 'margin' ) ); ?></strong><?php echo $b && null !== $b['pct'] ? '<br><small>' . esc_html( self::pct( $b['pct'] ) ) . '</small>' : ''; ?></td>
							<td class="zfa-amt"><strong><?php echo esc_html( self::cell( $a, 'margin' ) ); ?></strong><?php echo $a && null !== $a['pct'] ? '<br><small>' . esc_html( self::pct( $a['pct'] ) ) . '</small>' : ''; ?></td>
							<td class="zfa-amt"><strong><?php echo esc_html( $x ? self::signed( $x['margin'] ) : '—' ); ?></strong></td></tr>
					</tbody>
				</table>
			</div>
			<?php if ( $b ) : ?>
				<p class="zfa-meta" data-zf-note="quotes"><?php echo esc_html( sprintf( /* translators: %s: quote number(s) */ __( 'Budgeted from the approved quote: %s', 'zeplanix-flow' ), implode( ', ', $b['quotes'] ) ) ); ?></p>
				<?php if ( $b['missing'] ) : ?>
					<p class="zfa-meta zfa-warn-text" data-zf-note="budget-missing"><?php echo esc_html( sprintf( /* translators: %d: number of quote lines */ _n( 'Budgeted: %d quote line has no cost price and counts as 0. Add it in the quote.', 'Budgeted: %d quote lines have no cost price and count as 0. Add them in the quote.', (int) $b['missing'], 'zeplanix-flow' ), (int) $b['missing'] ) ); ?></p>
				<?php endif; ?>
			<?php else : ?>
				<p class="zfa-meta" data-zf-note="no-budget"><?php esc_html_e( 'No approved quote yet: nothing is budgeted.', 'zeplanix-flow' ); ?></p>
			<?php endif; ?>
			<?php if ( $a ) : ?>
				<?php if ( $a['missing'] ) : ?>
					<p class="zfa-meta zfa-warn-text" data-zf-note="actual-missing"><?php echo esc_html( sprintf( /* translators: %d: number of work order lines */ _n( 'Actual: %d line has no cost price and counts as 0.', 'Actual: %d lines have no cost price and count as 0.', (int) $a['missing'], 'zeplanix-flow' ), (int) $a['missing'] ) ); ?></p>
				<?php endif; ?>
				<?php if ( $a['open'] ) : ?>
					<p class="zfa-meta" data-zf-note="open"><?php echo esc_html( sprintf( /* translators: %d: number of work orders */ _n( '%d work order is not completed yet: the actual figures can still change.', '%d work orders are not completed yet: the actual figures can still change.', (int) $a['open'], 'zeplanix-flow' ), (int) $a['open'] ) ); ?></p>
				<?php endif; ?>
			<?php else : ?>
				<p class="zfa-meta" data-zf-note="no-actual"><?php esc_html_e( 'No work order yet: no actual figures yet.', 'zeplanix-flow' ); ?></p>
			<?php endif; ?>
			<p class="zfa-meta"><?php esc_html_e( 'Only visible to whoever may see cost prices. Cost prices never go to the customer.', 'zeplanix-flow' ); ?></p>
		</section>
		<?php
	}
}
