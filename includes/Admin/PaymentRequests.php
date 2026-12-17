<?php
/**
 * Beheer: blok "Betaalverzoeken" in het dossier (M7b). Planner en eigenaar maken, versturen en annuleren verzoeken;
 * alleen de eigenaar registreert een ontvangst of laat online betalen opnieuw toe.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Core\Req;
use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Domain\Billing as B;
use Zeplanix\Flow\Domain\PaymentRequests as P;
use Zeplanix\Flow\Domain\Quotes;
use Zeplanix\Flow\Domain\Tasks;

defined( 'ABSPATH' ) || exit;

/**
 * Betaalverzoeken in het beheer.
 */
final class PaymentRequests {

	/** Haken. */
	public static function init() {
		add_action( 'admin_post_zeplanix_flow_pr', array( __CLASS__, 'action' ) );
	}

	/** Toestand van de verzending in mensentaal. */
	private static function sent_label( array $r ) {
		switch ( $r['send_state'] ) {
			case 'sent':
				/* translators: %s: date */
				return sprintf( __( 'sent on %s', 'zeplanix-flow' ), Tasks::when( $r['sent_gmt'] ) );
			case 'failed':
				return __( 'email not sent', 'zeplanix-flow' );
			case 'sending':
				return __( 'email being sent', 'zeplanix-flow' );
			default:
				return __( 'not sent yet', 'zeplanix-flow' );
		}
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
		$rows   = P::for_dossier( (int) $d['id'] );
		$closed = in_array( $d['stage'], array( 'closed', 'cancelled' ), true );
		if ( null === $rows ) {
			echo '<section class="zfa-card zfa-wide" id="zf-requests"><h2>' . esc_html__( 'Payment requests', 'zeplanix-flow' ) . '</h2><p class="zfa-note zfa-warn">' . esc_html__( 'The payment requests could not be checked. Nothing was changed. Please try again.', 'zeplanix-flow' ) . '</p></section>';
			return;
		}
		if ( $closed && ! $rows ) {
			return;
		}
		$owner = current_user_can( Access::OWNER );
		$ready = P::bank_ready() || P::online_ready();
		$st    = P::statuses();
		$b     = B::summary( (int) $d['id'] );
		$form  = static function ( $do, $id = 0 ) use ( $d ) {
			echo '<input type="hidden" name="action" value="zeplanix_flow_pr"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="dossier" value="' . (int) $d['id'] . '"><input type="hidden" name="id" value="' . (int) $id . '">';
			wp_nonce_field( 'zeplanix_flow_pr' );
		};
		$post = esc_url( admin_url( 'admin-post.php' ) );
		?>
		<section class="zfa-card zfa-wide zfa-prcard" id="zf-requests">
			<h2><?php esc_html_e( 'Payment requests', 'zeplanix-flow' ); ?></h2>
			<p class="zfa-meta"><?php esc_html_e( 'Ask for an advance, a partial payment or the balance. The customer pays by bank transfer or online. A payment request is not an invoice.', 'zeplanix-flow' ); ?>
				<?php if ( $b['deposits'] ) : ?>
					<strong><?php echo esc_html( sprintf( /* translators: %s: amount */ __( 'Received so far: %s.', 'zeplanix-flow' ), Quotes::money( $b['deposits'] ) ) ); ?></strong>
				<?php endif; ?>
			</p>
			<?php if ( $rows ) : ?>
				<ul class="zfa-prlist">
					<?php foreach ( $rows as $r ) : ?>
						<?php
						$got   = (int) P::received( (int) $r['id'] );
						$left  = max( 0, (int) $r['amount_cents'] - $got );
						$link  = 'open' === $r['status'] ? P::link( $r ) : '';
						$stuck = in_array( $r['checkout_state'], array( 'unknown', 'creating' ), true ) && ( ! $r['checkout_gmt'] || strtotime( $r['checkout_gmt'] . ' UTC' ) < time() - P::RETRY_WINDOW );
						?>
						<li class="zfa-pr" id="zf-pr-<?php echo (int) $r['id']; ?>" data-zf-pr="<?php echo esc_attr( $r['status'] ); ?>">
							<div class="zfa-pr-head">
								<strong><?php echo esc_html( $r['number'] . ' · ' . ( P::purposes()[ $r['purpose'] ] ?? '' ) ); ?></strong>
								<span class="zfa-pill zfa-pr-<?php echo esc_attr( $r['status'] ); ?>"><?php echo esc_html( $st[ $r['status'] ] ?? $r['status'] ); ?></span>
								<span class="zfa-pr-amount"><?php echo esc_html( Quotes::money( (int) $r['amount_cents'] ) ); ?></span>
							</div>
							<p class="zfa-meta">
								<?php
								$bits = array( sprintf( /* translators: %s: date */ __( 'due %s', 'zeplanix-flow' ), Quotes::date( $r['due_day'] ) ) );
								if ( 'open' === $r['status'] ) {
									$bits[] = self::sent_label( $r );
								}
								if ( $got ) {
									/* translators: %s: amount */
									$bits[] = sprintf( __( 'received %s', 'zeplanix-flow' ), Quotes::money( $got ) );
								}
								if ( 'open' === $r['status'] && $got && $left ) {
									/* translators: %s: amount */
									$bits[] = sprintf( __( 'still %s', 'zeplanix-flow' ), Quotes::money( $left ) );
								}
								$bits[] = sprintf( /* translators: %s: structured reference */ __( 'reference %s', 'zeplanix-flow' ), P::ogm( (int) $r['id'] ) );
								echo esc_html( implode( ' · ', $bits ) );
								?>
							</p>
							<?php if ( '' !== (string) $r['note'] ) : ?>
								<p class="zfa-meta"><?php echo esc_html( (string) $r['note'] ); ?></p>
							<?php endif; ?>
							<?php if ( $stuck ) : ?>
								<p class="zfa-note zfa-warn"><?php esc_html_e( 'The start of an online payment was unclear. Check in Mollie whether the customer paid before you allow a new online payment.', 'zeplanix-flow' ); ?></p>
							<?php endif; ?>
							<div class="zfa-pr-do">
								<?php
								// Een herinnering kan pas een dag na de vorige mail (de domeinlaag weigert eerder): dan geen knop tonen.
								$soon = 'sent' === $r['send_state'] && $r['sent_gmt'] && strtotime( $r['sent_gmt'] . ' UTC' ) > time() - P::REMIND_EVERY;
								?>
								<?php if ( 'open' === $r['status'] && $soon ) : ?>
									<span class="zfa-pr-wait"><?php esc_html_e( 'A reminder can be sent from tomorrow.', 'zeplanix-flow' ); ?></span>
								<?php elseif ( 'open' === $r['status'] ) : ?>
									<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hierboven ontsnapt. ?>" class="zfa-inline"><?php $form( 'send', (int) $r['id'] ); ?>
										<button class="zfa-btn"><?php echo esc_html( 'sent' === $r['send_state'] ? __( 'Send a reminder', 'zeplanix-flow' ) : ( 'ready' === $r['send_state'] ? __( 'Send to the customer', 'zeplanix-flow' ) : __( 'Send again', 'zeplanix-flow' ) ) ); ?></button></form>
								<?php endif; ?>
								<?php if ( 'open' === $r['status'] ) : ?>
									<?php if ( $link ) : ?>
										<label class="zfa-copy"><span><?php esc_html_e( 'Link for the customer', 'zeplanix-flow' ); ?></span><input type="text" readonly value="<?php echo esc_attr( $link ); ?>" onclick="this.select()"></label>
									<?php endif; ?>
								<?php endif; ?>
								<?php if ( $owner ) : ?>
									<?php
									// Open: de gewone knop. Betaald of geannuleerd: geen knop die om een betaling vraagt (LL 67), wel een
									// onopvallende weg voor geld dat toch nog binnenkwam (de domeinlaag aanvaardt dat; dan volgt een taak).
									$late = 'open' !== $r['status'];
									?>
									<details class="zfa-ignore zfa-pr-receive<?php echo $late ? ' is-late' : ''; ?>"><summary><?php echo esc_html( $late ? __( 'Received another bank transfer anyway?', 'zeplanix-flow' ) : __( 'Register a bank transfer…', 'zeplanix-flow' ) ); ?></summary>
										<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-form"><?php $form( 'receive', (int) $r['id'] ); ?>
											<?php if ( $late ) : ?>
												<p class="zfa-meta"><?php echo esc_html( 'paid' === $r['status'] ? __( 'This request is already paid. Only register money that really came in on top of it: Flow then creates a task to refund the difference or deduct it.', 'zeplanix-flow' ) : __( 'This request is cancelled. Only register money that really came in: Flow then creates a task to refund it or agree what happens with it.', 'zeplanix-flow' ) ); ?></p>
											<?php endif; ?>
											<label class="zfa-field"><span><?php esc_html_e( 'Amount received', 'zeplanix-flow' ); ?></span><input type="text" inputmode="decimal" name="amount" required value="<?php echo ! $late && $left ? esc_attr( number_format( $left / 100, 2, ',', '' ) ) : ''; ?>"></label>
											<label class="zfa-field"><span><?php esc_html_e( 'Reference of the bank transaction', 'zeplanix-flow' ); ?></span><input type="text" name="reference" required minlength="3" maxlength="100"></label>
											<label class="zfa-field"><span><?php esc_html_e( 'Date received', 'zeplanix-flow' ); ?></span><input type="date" name="date" required value="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>" max="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>"></label>
											<button class="zfa-btn zfa-sub"><?php esc_html_e( 'Register', 'zeplanix-flow' ); ?></button>
										</form>
									</details>
									<?php if ( $stuck && 'open' === $r['status'] ) : ?>
										<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-inline"><?php $form( 'allow', (int) $r['id'] ); ?>
											<button class="zfa-btn zfa-sub" onclick="return confirm(this.dataset.q)" data-q="<?php esc_attr_e( 'Did you check in Mollie that the customer did not pay? Then the customer can start a new online payment.', 'zeplanix-flow' ); ?>"><?php esc_html_e( 'Allow online payment again', 'zeplanix-flow' ); ?></button></form>
									<?php endif; ?>
								<?php endif; ?>
								<?php if ( 'open' === $r['status'] ) : ?>
									<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-inline"><?php $form( 'cancel', (int) $r['id'] ); ?>
										<button class="zfa-link" onclick="return confirm(this.dataset.q)" data-q="<?php echo esc_attr( sprintf( /* translators: %s: request number */ __( 'Cancel payment request %s? The customer can no longer pay it.', 'zeplanix-flow' ), $r['number'] ) ); ?>"><?php esc_html_e( 'Cancel request', 'zeplanix-flow' ); ?></button></form>
								<?php endif; ?>
							</div>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( ! $closed ) : ?>
				<?php if ( ! $ready ) : ?>
					<p class="zfa-note"><?php echo $owner ? wp_kses( sprintf( /* translators: %s: link to settings */ __( 'Enter your bank account (IBAN) in %s to ask for payments.', 'zeplanix-flow' ), '<a href="' . esc_url( admin_url( 'admin.php?page=zeplanix-flow-settings#zf-payments' ) ) . '">' . esc_html__( 'Settings', 'zeplanix-flow' ) . '</a>' ), array( 'a' => array( 'href' => true ) ) ) : esc_html__( 'Ask the owner to enter the bank account (IBAN) in the settings to ask for payments.', 'zeplanix-flow' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- door wp_kses ?></p>
				<?php else : ?>
					<details class="zfa-newpr" <?php echo $rows ? '' : 'open'; ?>><summary><?php esc_html_e( 'New payment request', 'zeplanix-flow' ); ?></summary>
						<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post = esc_url( admin_url() ) hierboven ?>" class="zfa-form zfa-prform"><?php $form( 'create' ); ?>
							<input type="hidden" name="k" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
							<div class="zfa-row">
								<label class="zfa-field"><span><?php esc_html_e( 'For', 'zeplanix-flow' ); ?></span>
									<select name="purpose">
										<?php foreach ( P::purposes() as $k => $label ) : ?>
											<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $k, $b['expected'] > 0 ? 'balance' : 'advance' ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</select></label>
								<?php $suggest = $b['expected'] > 0 ? P::limit( (int) $d['id'], 'balance' ) : 0; ?>
								<label class="zfa-field"><span><?php esc_html_e( 'Amount incl. VAT', 'zeplanix-flow' ); ?></span><input type="text" inputmode="decimal" name="amount" required value="<?php echo ! is_wp_error( $suggest ) && $suggest > 0 ? esc_attr( number_format( $suggest / 100, 2, ',', '' ) ) : ''; ?>"></label>
								<label class="zfa-field"><span><?php esc_html_e( 'Pay by', 'zeplanix-flow' ); ?></span><input type="date" name="due" required min="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>" value="<?php echo esc_attr( wp_date( 'Y-m-d', time() + 14 * DAY_IN_SECONDS ) ); ?>"></label>
							</div>
							<label class="zfa-field"><span><?php esc_html_e( 'Message for the customer (optional)', 'zeplanix-flow' ); ?></span><input type="text" name="note" maxlength="255"></label>
							<label class="zfa-check"><input type="checkbox" name="send" value="1" checked> <?php esc_html_e( 'Send to the customer by email right away', 'zeplanix-flow' ); ?></label>
							<button class="zfa-btn"><?php esc_html_e( 'Create payment request', 'zeplanix-flow' ); ?></button>
						</form>
					</details>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/** Acties (nonce hier, rechten in de domeinlaag). */
	public static function action() {
		check_admin_referer( 'zeplanix_flow_pr' );
		if ( ! Access::can_plan() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$p   = Req::post();
		$did = absint( $p['dossier'] ?? 0 );
		$id  = absint( $p['id'] ?? 0 );
		$do  = sanitize_key( $p['do'] ?? '' );
		$msg = '';
		switch ( $do ) {
			case 'create':
				$res = P::create(
					$did,
					array(
						'purpose' => (string) ( $p['purpose'] ?? '' ),
						'amount'  => (string) ( $p['amount'] ?? '' ),
						'due'     => (string) ( $p['due'] ?? '' ),
						'note'    => (string) ( $p['note'] ?? '' ),
					),
					(string) ( $p['k'] ?? '' )
				);
				$msg = 'prcreated';
				if ( ! is_wp_error( $res ) && ! empty( $p['send'] ) ) {
					$r = P::get( (int) $res );
					if ( $r && 'ready' === $r['send_state'] ) { // Dubbel versturen van het formulier mailt niet nog eens.
						$sent = P::send( (int) $res );
						$res  = is_wp_error( $sent ) ? $sent : $res;
						$msg  = 'prsent';
					}
				}
				break;
			case 'send':
				$res = P::send( $id );
				$msg = 'reminded' === $res ? 'prreminded' : 'prsent';
				break;
			case 'cancel':
				$res = P::cancel( $id );
				$msg = 'prcancelled';
				break;
			case 'receive':
				$res = P::record(
					$id,
					array(
						'amount'    => (string) ( $p['amount'] ?? '' ),
						'reference' => (string) ( $p['reference'] ?? '' ),
						'date'      => (string) ( $p['date'] ?? '' ),
					)
				);
				$msg = 'prreceived';
				break;
			case 'allow':
				$res = P::allow_online( $id );
				$msg = 'prallowed';
				break;
			default:
				$res = new \WP_Error( 'do', 'unknown action' );
		}
		if ( ! is_wp_error( $res ) ) {
			Tasks::scan( true );
		}
		$args = is_wp_error( $res ) ? array( 'zfe' => $res->get_error_message() ) : array( 'zfm' => $msg );
		// Vanuit de werkplek (Pro, B3b): terug naar Betalingen of naar de klantenkaart, niet naar het beheer.
		if ( 'werkplek' === sanitize_key( $p['back'] ?? '' ) && \Zeplanix\Flow\Plugin::ws_on() ) {
			$cu = 'klant' === sanitize_key( $p['ret'] ?? '' ) ? \Zeplanix\Flow\Front\WorkspaceCrm::url_for_dossier( $did ) : '';
			if ( '' !== $cu ) {
				wp_safe_redirect( add_query_arg( $args, $cu ) . '#zw-file-' . $did );
				exit;
			}
			$rid  = $id ? $id : ( is_int( $res ) ? $res : 0 );
			$now  = $rid ? P::get( $rid ) : null;
			$list = $now && 'open' !== $now['status'] && ! is_wp_error( $res ) ? array( 'f' => 'done' ) : array(); // Net betaald of geannuleerd: daar staat het nu.
			wp_safe_redirect( add_query_arg( $args, \Zeplanix\Flow\Front\WorkspaceInbox::pay_url( $list ) ) . ( $rid ? '#zw-pr-' . $rid : '' ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( $args, Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . $did ) ) ) . '#zf-requests' );
		exit;
	}
}
