<?php
/**
 * Beheer (M8): blok "Klantomgeving en onderhoud" in het dossier: link voor de klant, QR-servicekaarten voor het adres en
 * de onderhoudsreeksen van de klant. Alleen planner en eigenaar; rechten ook in de domeinlaag.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Core\Req;
use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Qr;
use Zeplanix\Flow\Domain\ClientPortal as C;
use Zeplanix\Flow\Domain\Quotes;
use Zeplanix\Flow\Domain\Series;
use Zeplanix\Flow\Domain\ServiceCards as K;
use Zeplanix\Flow\Domain\Tasks;

defined( 'ABSPATH' ) || exit;

/**
 * Klantomgeving, servicekaarten en onderhoud in het beheer.
 */
final class ClientPortal {

	/** Haken. */
	public static function init() {
		add_action( 'admin_post_zeplanix_flow_cp', array( __CLASS__, 'action' ) );
		add_action( 'admin_post_zeplanix_flow_card_pdf', array( __CLASS__, 'card_pdf' ) );
	}

	/**
	 * Url van de printbare kaart (met nonce).
	 *
	 * @param int    $card_id Kaart.
	 * @param string $format  Vel (E20); '' = tien kaarten zoals vroeger.
	 * @return string
	 */
	public static function card_pdf_url( $card_id, $format = '' ) {
		$args = array( 'action' => 'zeplanix_flow_card_pdf', 'id' => (int) $card_id );
		if ( '' !== $format && 'cards10' !== $format ) {
			$args['f'] = $format;
		}
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'zeplanix_flow_card_pdf' );
	}

	/**
	 * Blok in het dossier.
	 *
	 * @param array $d Dossier.
	 */
	public static function dossier_card( array $d ) {
		if ( ! Access::can_plan() ) {
			return;
		}
		$link   = C::link( $d );
		$cards  = $d['address_id'] ? K::for_address( (int) $d['address_id'] ) : array();
		$series = Series::for_contact( (int) $d['contact_id'] );
		$post   = esc_url( admin_url( 'admin-post.php' ) );
		$form   = static function ( $do, $id = 0 ) use ( $d ) {
			echo '<input type="hidden" name="action" value="zeplanix_flow_cp"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="dossier" value="' . (int) $d['id'] . '"><input type="hidden" name="id" value="' . (int) $id . '">';
			wp_nonce_field( 'zeplanix_flow_cp' );
		};
		$has_addr = $d['address_id'] && '' !== trim( (string) $d['street'] . (string) $d['postcode'] );
		?>
		<section class="zfa-card zfa-wide zfa-cpcard" id="zf-client">
			<h2><?php esc_html_e( 'Customer page and maintenance', 'zeplanix-flow' ); ?></h2>
			<h3 class="zfa-h3"><?php esc_html_e( 'Customer page', 'zeplanix-flow' ); ?></h3>
			<p class="zfa-meta"><?php esc_html_e( 'One secret link where the customer finds the quotes, work orders with PDF, payment requests, appointments and the next maintenance of this file. No personal details, internal notes or costs.', 'zeplanix-flow' ); ?></p>
			<?php if ( $link ) : ?>
				<div class="zfa-pr-do" data-zf-portal="on">
					<label class="zfa-copy"><span><?php esc_html_e( 'Link for the customer', 'zeplanix-flow' ); ?></span><input type="text" readonly value="<?php echo esc_attr( $link ); ?>" onclick="this.select()"></label>
					<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hierboven ontsnapt. ?>" class="zfa-inline"><?php $form( 'send' ); ?><button class="zfa-btn"><?php esc_html_e( 'Send to the customer', 'zeplanix-flow' ); ?></button></form>
					<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-inline"><?php $form( 'renew' ); ?><button class="zfa-btn zfa-sub" onclick="return confirm(this.dataset.q)" data-q="<?php esc_attr_e( 'Make a new link? The old link stops working right away.', 'zeplanix-flow' ); ?>"><?php esc_html_e( 'New link', 'zeplanix-flow' ); ?></button></form>
					<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-inline"><?php $form( 'revoke' ); ?><button class="zfa-link" onclick="return confirm(this.dataset.q)" data-q="<?php esc_attr_e( 'Switch off the customer page? The link stops working until you make a new one.', 'zeplanix-flow' ); ?>"><?php esc_html_e( 'Switch off', 'zeplanix-flow' ); ?></button></form>
				</div>
			<?php else : ?>
				<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-form zfa-cpnew" data-zf-portal="off"><?php $form( 'create' ); ?>
					<label class="zfa-check"><input type="checkbox" name="send" value="1" <?php checked( (bool) is_email( (string) $d['email'] ) ); // is_email() geeft het adres terug, geen true. ?> <?php disabled( ! is_email( (string) $d['email'] ) ); ?>> <?php esc_html_e( 'Send the link to the customer by email right away', 'zeplanix-flow' ); ?></label>
					<button class="zfa-btn"><?php esc_html_e( 'Make a link for the customer', 'zeplanix-flow' ); ?></button>
				</form>
			<?php endif; ?>

			<h3 class="zfa-h3"><?php esc_html_e( 'QR service cards', 'zeplanix-flow' ); ?></h3>
			<p class="zfa-meta"><?php esc_html_e( 'A card or sticker for this address or a device. A scan opens the service page. There, anyone who scans can ask for maintenance or a repair with the address filled in, or have the link to the customer page emailed. It only goes to the email address in the file. The service page shows no personal details, documents or prices.', 'zeplanix-flow' ); ?></p>
			<?php if ( ! $has_addr ) : ?>
				<p class="zfa-note"><?php esc_html_e( 'This file has no address. A service card belongs to an address.', 'zeplanix-flow' ); ?></p>
			<?php else : ?>
				<?php if ( $cards ) : ?>
					<ul class="zfa-prlist">
						<?php foreach ( $cards as $k ) : ?>
							<?php $url = K::link( $k ); ?>
							<li class="zfa-pr zfa-cardrow" id="zf-card-<?php echo (int) $k['id']; ?>" data-zf-card="<?php echo (int) $k['id']; ?>">
								<div class="zfa-cardqr" aria-hidden="true"><?php echo $url ? Qr::svg( $url, 72 ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- eigen svg zonder invoer van buiten. ?></div>
								<div>
									<strong><?php echo esc_html( '' !== (string) $k['label'] ? $k['label'] : __( 'Service card', 'zeplanix-flow' ) ); ?></strong>
									<p class="zfa-meta"><?php echo esc_html( trim( $d['street'] . ', ' . $d['postcode'] . ' ' . $d['city'], ', ' ) ); ?></p>
									<div class="zfa-pr-do">
										<a class="zfa-btn" href="<?php echo esc_url( self::card_pdf_url( (int) $k['id'] ) ); ?>" target="_blank" rel="noopener" title="<?php echo esc_attr( K::format_label( 'cards10' ) ); ?>"><?php esc_html_e( 'Print cards (PDF)', 'zeplanix-flow' ); ?></a>
										<span class="zfa-meta zfa-stickers"><?php esc_html_e( 'Stickers (PDF):', 'zeplanix-flow' ); ?>
											<?php $sep = ''; foreach ( array_keys( K::formats() ) as $fk ) : ?>
												<?php if ( 'cards10' === $fk ) { continue; } ?>
												<?php echo esc_html( $sep ); $sep = ' · '; ?><a class="zfa-link" href="<?php echo esc_url( self::card_pdf_url( (int) $k['id'], $fk ) ); ?>" target="_blank" rel="noopener" data-zf-sheet="<?php echo esc_attr( $fk ); ?>"><?php echo esc_html( K::format_label( $fk ) ); ?></a>
											<?php endforeach; ?>
										</span>
										<?php if ( $url ) : ?><a class="zfa-link" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the service page', 'zeplanix-flow' ); ?></a><?php endif; ?>
										<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-inline"><?php $form( 'card_revoke', (int) $k['id'] ); ?><button class="zfa-link" onclick="return confirm(this.dataset.q)" data-q="<?php esc_attr_e( 'Switch off this card? Its QR code stops working (for example when the device was replaced).', 'zeplanix-flow' ); ?>"><?php esc_html_e( 'Switch off', 'zeplanix-flow' ); ?></button></form>
									</div>
								</div>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<details class="zfa-newpr" <?php echo $cards ? '' : 'open'; ?>><summary><?php esc_html_e( 'New service card', 'zeplanix-flow' ); ?></summary>
					<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-form"><?php $form( 'card_new' ); ?>
						<input type="hidden" name="k" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
						<label class="zfa-field"><span><?php esc_html_e( 'Device or place (optional, shown on the card)', 'zeplanix-flow' ); ?></span><input type="text" name="label" maxlength="120" placeholder="<?php esc_attr_e( 'Boiler in the attic', 'zeplanix-flow' ); ?>"></label>
						<button class="zfa-btn"><?php esc_html_e( 'Make service card', 'zeplanix-flow' ); ?></button>
					</form>
				</details>
			<?php endif; ?>

			<h3 class="zfa-h3" id="zf-maint"><?php esc_html_e( 'Maintenance', 'zeplanix-flow' ); ?></h3>
			<?php if ( null === $series ) : ?>
				<p class="zfa-note zfa-warn"><?php esc_html_e( 'The maintenance plans could not be checked. Please try again.', 'zeplanix-flow' ); ?></p>
			<?php elseif ( ! $series ) : ?>
				<p class="zfa-meta"><?php esc_html_e( 'No maintenance plans yet. Set "Maintenance every … months" on a service. As soon as you complete a work order with that service, Flow starts a plan by itself.', 'zeplanix-flow' ); ?></p>
			<?php else : ?>
				<ul class="zfa-prlist">
					<?php foreach ( $series as $s ) : ?>
						<?php
						$booked = 'active' === $s['status'] && Series::booked( $s );
						$plan   = 'active' === $s['status'] && ! $booked ? Series::plan_url( $s ) : '';
						?>
						<li class="zfa-pr" id="zf-series-<?php echo (int) $s['id']; ?>" data-zf-series="<?php echo esc_attr( $s['status'] ); ?>">
							<div class="zfa-pr-head">
								<strong><?php echo esc_html( (string) $s['item_name'] ); ?></strong>
								<span class="zfa-pill zfa-series-<?php echo esc_attr( $s['status'] ); ?>"><?php echo esc_html( Series::statuses()[ $s['status'] ] ?? $s['status'] ); ?></span>
							</div>
							<p class="zfa-meta">
								<?php
								$bits = array();
								/* translators: %d: months */
								$bits[] = sprintf( _n( 'every %d month', 'every %d months', (int) $s['every_months'], 'zeplanix-flow' ), (int) $s['every_months'] );
								if ( $s['last_done'] ) {
									/* translators: %s: date */
									$bits[] = sprintf( __( 'last done %s', 'zeplanix-flow' ), Quotes::date( $s['last_done'] ) );
								}
								if ( 'active' === $s['status'] && $s['next_due'] ) {
									/* translators: %s: date */
									$bits[] = sprintf( __( 'next by %s', 'zeplanix-flow' ), Quotes::date( $s['next_due'] ) );
								}
								$lnk = $booked ? Series::linked( $s ) : null;
								if ( $booked ) {
									$bits[] = $lnk ? sprintf( /* translators: %s: date and time */ __( 'appointment on %s', 'zeplanix-flow' ), wp_date( 'j M Y · H:i', strtotime( $lnk['start_gmt'] . ' UTC' ) ) ) : __( 'appointment made', 'zeplanix-flow' );
								}
								if ( '' !== trim( (string) $s['street'] ) ) {
									$bits[] = trim( $s['street'] . ', ' . $s['city'], ', ' );
								}
								echo esc_html( implode( ' · ', $bits ) );
								?>
							</p>
							<div class="zfa-pr-do">
								<?php if ( $plan ) : ?>
									<label class="zfa-copy"><span><?php esc_html_e( 'Planning link for the customer', 'zeplanix-flow' ); ?></span><input type="text" readonly value="<?php echo esc_attr( $plan ); ?>" onclick="this.select()"></label>
								<?php endif; ?>
								<?php
								// E15: een afspraak die met de hand gepland werd, aan deze reeks koppelen (of de koppeling ongedaan maken).
								$cand = 'active' === $s['status'] && ! $booked ? Series::candidates( $s ) : array();
								?>
								<?php if ( $cand ) : ?>
									<details class="zfa-ignore zfa-series-link"><summary><?php esc_html_e( 'Link an appointment…', 'zeplanix-flow' ); ?></summary>
										<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-form"><?php $form( 'series_link', (int) $s['id'] ); ?>
											<p class="zfa-meta"><?php esc_html_e( 'Did you plan the maintenance yourself? Link that appointment, so Flow no longer reminds you or sends the customer a planning link.', 'zeplanix-flow' ); ?></p>
											<label class="zfa-field"><span><?php esc_html_e( 'Appointment', 'zeplanix-flow' ); ?></span><select name="appointment">
												<?php foreach ( $cand as $c ) : ?>
													<option value="<?php echo (int) $c['id']; ?>"><?php echo esc_html( wp_date( 'D j M Y · H:i', strtotime( $c['start_gmt'] . ' UTC' ) ) . ( '' !== (string) $c['item_name'] ? ' · ' . $c['item_name'] : '' ) . ( '' !== (string) $c['staff_name'] ? ' · ' . $c['staff_name'] : '' ) ); ?></option>
												<?php endforeach; ?>
											</select></label>
											<button class="zfa-btn zfa-sub"><?php esc_html_e( 'Link', 'zeplanix-flow' ); ?></button>
										</form>
									</details>
								<?php elseif ( $lnk ) : ?>
									<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-inline"><?php $form( 'series_unlink', (int) $s['id'] ); ?><input type="hidden" name="appointment" value="<?php echo (int) $lnk['id']; ?>"><button class="zfa-link" onclick="return confirm(this.dataset.q)" data-q="<?php esc_attr_e( 'Unlink this appointment from the maintenance plan? The appointment itself stays.', 'zeplanix-flow' ); ?>"><?php esc_html_e( 'Unlink appointment', 'zeplanix-flow' ); ?></button></form>
								<?php endif; ?>
								<?php if ( 'active' === $s['status'] ) : ?>
									<details class="zfa-ignore"><summary><?php esc_html_e( 'Change the date…', 'zeplanix-flow' ); ?></summary>
										<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-form"><?php $form( 'series_next', (int) $s['id'] ); ?>
											<label class="zfa-field"><span><?php esc_html_e( 'Next maintenance by', 'zeplanix-flow' ); ?></span><input type="date" name="date" required min="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>" value="<?php echo esc_attr( max( (string) $s['next_due'], wp_date( 'Y-m-d' ) ) ); ?>"></label>
											<button class="zfa-btn zfa-sub"><?php esc_html_e( 'Save', 'zeplanix-flow' ); ?></button>
										</form>
									</details>
									<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-inline"><?php $form( 'series_stop', (int) $s['id'] ); ?><button class="zfa-link" onclick="return confirm(this.dataset.q)" data-q="<?php esc_attr_e( 'Stop this maintenance plan? Flow no longer reminds you or the customer.', 'zeplanix-flow' ); ?>"><?php esc_html_e( 'Stop', 'zeplanix-flow' ); ?></button></form>
								<?php else : ?>
									<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-inline"><?php $form( 'series_start', (int) $s['id'] ); ?><button class="zfa-btn zfa-sub"><?php esc_html_e( 'Start again', 'zeplanix-flow' ); ?></button></form>
								<?php endif; ?>
							</div>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</section>
		<?php
	}

	/** Acties (nonce hier, rechten in de domeinlaag). */
	public static function action() {
		check_admin_referer( 'zeplanix_flow_cp' );
		if ( ! Access::can_plan() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$p    = Req::post();
		$did  = absint( $p['dossier'] ?? 0 );
		$id   = absint( $p['id'] ?? 0 );
		$do   = sanitize_key( $p['do'] ?? '' );
		$hash = '#zf-client';
		$msg  = '';
		switch ( $do ) {
			case 'create':
				$res = C::create( $did, false );
				$msg = 'cplink';
				if ( ! is_wp_error( $res ) && ! empty( $p['send'] ) ) {
					$sent = C::send( $did );
					$res  = is_wp_error( $sent ) ? $sent : $res;
					$msg  = 'cpsent';
				}
				break;
			case 'renew':
				$res = C::create( $did, true );
				$msg = 'cprenewed';
				break;
			case 'revoke':
				$res = C::revoke( $did );
				$msg = 'cprevoked';
				break;
			case 'send':
				$res = C::send( $did );
				$msg = 'duplicate' === $res ? 'cpalready' : 'cpsent';
				break;
			case 'card_new':
				$res  = K::create( $did, (string) ( $p['label'] ?? '' ), (string) ( $p['k'] ?? '' ) );
				$msg  = 'cardnew';
				$hash = is_wp_error( $res ) ? $hash : '#zf-card-' . (int) $res;
				break;
			case 'card_revoke':
				$res = K::revoke( $id, $did );
				$msg = 'cardoff';
				break;
			case 'series_next':
				$res  = Series::set_next( $id, (string) ( $p['date'] ?? '' ) );
				$msg  = 'seriesmoved';
				$hash = '#zf-series-' . $id;
				break;
			case 'series_link':
				$res  = Series::link( $id, absint( $p['appointment'] ?? 0 ) );
				$msg  = 'serieslinked';
				$hash = '#zf-series-' . $id;
				break;
			case 'series_unlink':
				$res  = Series::unlink( $id, absint( $p['appointment'] ?? 0 ) );
				$msg  = 'seriesunlinked';
				$hash = '#zf-series-' . $id;
				break;
			case 'series_stop':
			case 'series_start':
				$res  = Series::set_active( $id, 'series_start' === $do );
				$msg  = 'series_start' === $do ? 'seriesstarted' : 'seriesstopped';
				$hash = '#zf-series-' . $id;
				break;
			default:
				$res = new \WP_Error( 'do', 'unknown action' );
		}
		if ( ! is_wp_error( $res ) && 0 === strpos( $do, 'series' ) ) {
			Tasks::scan( true );
		}
		$args = is_wp_error( $res ) ? array( 'zfe' => $res->get_error_message() ) : array( 'zfm' => $msg );
		// Vanuit de werkplek (Pro, B3): terug naar de klantenkaart; vanaf een taak op Vandaag (E15) terug naar Vandaag.
		$ws = 'werkplek' === sanitize_key( $p['back'] ?? '' ) && \Zeplanix\Flow\Plugin::ws_on();
		if ( $ws && 'vandaag' === sanitize_key( $p['ret'] ?? '' ) ) {
			wp_safe_redirect( \Zeplanix\Flow\Front\Workspace::url( $args ) );
			exit;
		}
		$cu = $ws ? \Zeplanix\Flow\Front\WorkspaceCrm::url_for_dossier( $did ) : '';
		if ( '' !== $cu ) {
			wp_safe_redirect( add_query_arg( $args, $cu ) . '#zw-file-' . $did );
			exit;
		}
		wp_safe_redirect( add_query_arg( $args, Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . $did ) ) ) . $hash );
		exit;
	}

	/** Printbare kaarten (planner, nonce per kaart). */
	public static function card_pdf() {
		// Eerst de nonce, dan pas een veld lezen (WordPress.org, LL 333); de kaart zelf controleert K::pdf().
		check_admin_referer( 'zeplanix_flow_card_pdf' );
		$id    = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		$fmt   = isset( $_GET['f'] ) ? sanitize_key( wp_unslash( $_GET['f'] ) ) : 'cards10';
		$fmt   = isset( K::formats()[ $fmt ] ) ? $fmt : 'cards10';
		$bytes = K::pdf( $id, $fmt );
		if ( is_wp_error( $bytes ) ) {
			wp_die( esc_html( $bytes->get_error_message() ), '', array( 'response' => (int) ( $bytes->get_error_data()['status'] ?? 400 ) ) );
		}
		Quotes::stream_pdf( $bytes, 'service-card-' . $id . ( 'cards10' === $fmt ? '' : '-' . $fmt ) . '.pdf' );
	}
}
