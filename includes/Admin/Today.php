<?php
/**
 * Beheer: "Vandaag te doen" (M6). Wat aandacht vraagt, met de vervolgstap erbij. Afhandelen, uitstellen of
 * gemotiveerd negeren. Ook: taken in het dossier en de afsluitknop.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Core\Req;
use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Domain\Automations;
use Zeplanix\Flow\Domain\Dossiers as D;
use Zeplanix\Flow\Domain\Quotes as Q;
use Zeplanix\Flow\Domain\Tasks;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Scherm "Vandaag".
 */
final class Today {

	const PAGE = 'zeplanix-flow-today';

	/** Haken. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 11 );
		add_action( 'admin_post_zeplanix_flow_task', array( __CLASS__, 'action' ) );
	}

	/** Menu: bovenaan, met een teller van wat vandaag of eerder moest. */
	public static function menu() {
		$n     = current_user_can( Access::WORK ) || Access::can_plan() ? Tasks::count_due() : 0;
		$badge = $n ? ' <span class="awaiting-mod count-' . (int) $n . '"><span class="pending-count">' . (int) $n . '</span></span>' : '';
		add_submenu_page( Dossiers::PAGE, __( 'Today', 'zeplanix-flow' ), __( 'Today', 'zeplanix-flow' ) . $badge, Access::WORK, self::PAGE, array( __CLASS__, 'page' ), 0 );
	}

	/** Link naar het scherm. */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), Req::nav( admin_url( 'admin.php' ) ) );
	}

	/** Het scherm. */
	public static function page() {
		if ( 'none' === Access::scope() && ! current_user_can( Access::WORK ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ) );
		}
		if ( (int) get_option( Tasks::SCAN_OPTION, 0 ) < time() - 60 ) {
			Tasks::scan( true ); // Vers beeld bij het openen.
		}
		$mine  = ( '' !== Req::arg( 'mine' ) && '0' !== Req::arg( 'mine' ) ) || ! Access::can_plan();
		$board = Tasks::board( $mine );
		$total = count( $board['late'] ) + count( $board['today'] ) + count( $board['later'] );
		echo '<div class="wrap zfa zfa-today">';
		?>
		<header class="zfa-head">
			<div>
				<p class="zfa-eyebrow"><?php echo esc_html( wp_date( 'l j F Y' ) ); ?></p>
				<h1><?php esc_html_e( 'Today', 'zeplanix-flow' ); ?></h1>
				<p class="zfa-sub" data-zf-total="<?php echo (int) $total; ?>"><?php echo $total ? esc_html( sprintf( /* translators: %d: tasks */ _n( '%d thing needs your attention.', '%d things need your attention.', $total, 'zeplanix-flow' ), $total ) ) : esc_html__( 'Nothing needs your attention right now.', 'zeplanix-flow' ); ?></p>
			</div>
			<?php if ( Access::can_plan() ) : ?>
				<nav class="zfa-tabs">
					<a class="<?php echo $mine ? '' : 'is-on'; ?>" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Everything', 'zeplanix-flow' ); ?></a>
					<a class="<?php echo $mine ? 'is-on' : ''; ?>" href="<?php echo esc_url( self::url( array( 'mine' => 1 ) ) ); ?>"><?php esc_html_e( 'Only mine', 'zeplanix-flow' ); ?></a>
				</nav>
			<?php endif; ?>
		</header>
		<?php
		self::notice();
		$groups = array(
			'late'  => __( 'Overdue', 'zeplanix-flow' ),
			'today' => __( 'Today', 'zeplanix-flow' ),
			'later' => __( 'Coming up', 'zeplanix-flow' ),
		);
		if ( ! $total ) {
			echo '<div class="zfa-empty"><h2>' . esc_html__( 'All clear.', 'zeplanix-flow' ) . '</h2><p>' . esc_html__( 'Flow checks quotes, work orders, absences, payments and calendar links every few minutes and lists here what needs a decision.', 'zeplanix-flow' ) . '</p></div>';
		}
		foreach ( $groups as $key => $label ) {
			if ( ! $board[ $key ] ) {
				continue;
			}
			echo '<section class="zfa-tgroup zfa-tgroup-' . esc_attr( $key ) . '" data-zf-group="' . esc_attr( $key ) . '"><h2>' . esc_html( $label ) . ' <span class="zfa-count">' . count( $board[ $key ] ) . '</span></h2>';
			foreach ( $board[ $key ] as $t ) {
				self::card( $t, 'today' );
			}
			echo '</section>';
		}
		if ( $board['snoozed'] ) {
			echo '<details class="zfa-tgroup zfa-fold" data-zf-group="snoozed"><summary>' . esc_html__( 'Postponed', 'zeplanix-flow' ) . ' <span class="zfa-count">' . count( $board['snoozed'] ) . '</span></summary>';
			foreach ( $board['snoozed'] as $t ) {
				self::card( $t, 'today' );
			}
			echo '</details>';
		}
		if ( $board['recent'] ) {
			echo '<details class="zfa-tgroup zfa-fold" data-zf-group="recent"><summary>' . esc_html__( 'Handled in the last 7 days', 'zeplanix-flow' ) . ' <span class="zfa-count">' . count( $board['recent'] ) . '</span></summary><ul class="zfa-timeline">';
			foreach ( $board['recent'] as $t ) {
				echo '<li><strong>' . esc_html( Tasks::title( $t ) ) . '</strong><small>' . esc_html( Tasks::status_label( $t['status'] ) . ' · ' . self::who( (int) $t['decided_by'] ) . ' · ' . Tasks::when( $t['decided_gmt'], true ) . ( '' !== (string) $t['note'] ? ' · ' . $t['note'] : '' ) ) . '</small>';
				if ( Tasks::can_act( $t, 'reopen' ) && 'automation' !== $t['kind'] ) {
					self::button( $t, 'reopen', __( 'Put back', 'zeplanix-flow' ), 'zfa-link', 'today' );
				}
				echo '</li>';
			}
			echo '</ul></details>';
		}
		self::add_form( 0, 'today' );
		if ( class_exists( MailIn::class ) ) {
			MailIn::add_form();
		}
		echo '</div>';
	}

	/** Melding na een actie. */
	public static function notice() {
		$msg = Req::key( 'zfm', '' );
		$err = Req::arg( 'zfe', '' );
		$map = array(
			'done'     => __( 'Marked as handled.', 'zeplanix-flow' ),
			'ignored'  => __( 'Ignored. This will not come back.', 'zeplanix-flow' ),
			'snoozed'  => __( 'Postponed.', 'zeplanix-flow' ),
			'reopened' => __( 'Put back on the list.', 'zeplanix-flow' ),
			'added'    => __( 'Task added.', 'zeplanix-flow' ),
			'mail_task' => __( 'The email is now a task.', 'zeplanix-flow' ),
			'mail_dup'  => __( 'This email was already added. Nothing new was made.', 'zeplanix-flow' ),
			'mail_skip' => __( 'No task: this is an automatic reply, a newsletter or an email from your own business.', 'zeplanix-flow' ),
			'sent'     => __( 'Message sent.', 'zeplanix-flow' ),
			'asked'    => __( 'The customer has been asked to choose a new time.', 'zeplanix-flow' ),
			'skipped'  => __( 'Not sent: the situation changed in the meantime.', 'zeplanix-flow' ),
			'failed'   => __( 'The message could not be sent. A task was added.', 'zeplanix-flow' ),
			'closed'   => __( 'File closed.', 'zeplanix-flow' ),
			'unclosed' => __( 'File reopened.', 'zeplanix-flow' ),
			'billed'        => __( 'Invoice registered.', 'zeplanix-flow' ),
			'unbilled'      => __( 'Registration removed.', 'zeplanix-flow' ),
			'billpostponed' => __( 'Invoicing postponed.', 'zeplanix-flow' ),
			'billskipped'   => __( 'Marked as not invoiced, on purpose.', 'zeplanix-flow' ),
			'billresumed'   => __( 'This file will be invoiced after all.', 'zeplanix-flow' ),
			'prcreated'     => __( 'Payment request created.', 'zeplanix-flow' ),
			'prsent'        => __( 'Payment request sent to the customer.', 'zeplanix-flow' ),
			'prreminded'    => __( 'Reminder sent to the customer.', 'zeplanix-flow' ),
			'prcancelled'   => __( 'Payment request cancelled.', 'zeplanix-flow' ),
			'prreceived'    => __( 'Payment registered.', 'zeplanix-flow' ),
			'prallowed'     => __( 'The customer can pay online again.', 'zeplanix-flow' ),
			'cplink'        => __( 'Link for the customer page made.', 'zeplanix-flow' ),
			'cpsent'        => __( 'Link to the customer page sent to the customer.', 'zeplanix-flow' ),
			'cpalready'     => __( 'The link was already sent today. It was not sent again.', 'zeplanix-flow' ),
			'cprenewed'     => __( 'New link made. The old link no longer works.', 'zeplanix-flow' ),
			'cprevoked'     => __( 'Customer page switched off.', 'zeplanix-flow' ),
			'cardnew'       => __( 'Service card made. Print it with the PDF button.', 'zeplanix-flow' ),
			'cardoff'       => __( 'Service card switched off. Its QR code no longer works.', 'zeplanix-flow' ),
			'seriesmoved'   => __( 'Date of the next maintenance changed.', 'zeplanix-flow' ),
			'seriesstopped' => __( 'Maintenance plan stopped.', 'zeplanix-flow' ),
			'seriesstarted' => __( 'Maintenance plan started again.', 'zeplanix-flow' ),
			'serieslinked'  => __( 'Appointment linked. Flow no longer reminds you about this maintenance.', 'zeplanix-flow' ),
			'seriesunlinked' => __( 'Appointment unlinked from the maintenance plan.', 'zeplanix-flow' ),
			'noted'         => __( 'Note saved.', 'zeplanix-flow' ),
			'labeled'       => __( 'Labels saved.', 'zeplanix-flow' ),
			'reviewset'     => __( 'Review requests setting saved.', 'zeplanix-flow' ),
		);
		if ( $err ) {
			echo '<div class="zfa-note zfa-warn" role="alert">' . esc_html( $err ) . '</div>';
		} elseif ( isset( $map[ $msg ] ) ) {
			echo '<div class="zfa-note zfa-ok" role="status">' . esc_html( $map[ $msg ] ) . '</div>';
		}
	}

	/** Naam van een gebruiker. */
	private static function who( $user_id ) {
		$u = $user_id ? get_userdata( $user_id ) : null;
		return $u ? $u->display_name : __( 'System', 'zeplanix-flow' );
	}

	/**
	 * Eén taak als kaart: probleem, klant/opdracht, reden, verantwoordelijke, uiterste datum, vervolgstap, bron.
	 *
	 * @param array  $t    Taak.
	 * @param string $back Terug naar: today of dossier.
	 */
	public static function card( array $t, $back ) {
		$kinds = Tasks::kinds();
		$d     = $t['dossier_id'] ? D::get( (int) $t['dossier_id'] ) : null;
		$late  = $t['due_gmt'] && strtotime( $t['due_gmt'] . ' UTC' ) < time() && 'snoozed' !== $t['status'];
		$run   = 'automation' === $t['kind'] && $t['run_id'] ? Automations::run( (int) $t['run_id'] ) : null;
		$wait  = $run && 'approval' === $run['status'];
		?>
		<article class="zfa-task zfa-prio-<?php echo (int) $t['priority']; ?>" id="zf-task-<?php echo (int) $t['id']; ?>" data-zf-task="<?php echo (int) $t['id']; ?>" data-zf-kind="<?php echo esc_attr( $t['kind'] ); ?>">
			<div class="zfa-task-main">
				<h3><?php echo esc_html( Tasks::title( $t ) ); ?></h3>
				<p class="zfa-task-meta">
					<?php if ( $d && 'dossier' !== $back ) : ?>
						<a href="<?php echo esc_url( Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . (int) $d['id'] ) ) ); ?>"><?php echo esc_html( $d['number'] . ' · ' . D::display_name( $d ) ); ?></a>
					<?php endif; ?>
					<span><?php echo esc_html( $kinds[ $t['kind'] ]['label'] ?? $t['kind'] ); ?></span>
					<span><?php echo esc_html( $t['assignee_id'] ? self::who( (int) $t['assignee_id'] ) : __( 'Planner', 'zeplanix-flow' ) ); ?></span>
					<?php if ( 'snoozed' === $t['status'] ) : ?>
						<span><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'postponed until %s', 'zeplanix-flow' ), Tasks::when( $t['snooze_until_gmt'] ) ) ); ?></span>
					<?php elseif ( $t['due_gmt'] ) : ?>
						<span class="<?php echo $late ? 'zfa-late' : ''; ?>"><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'due %s', 'zeplanix-flow' ), Tasks::when( $t['due_gmt'] ) ) ); ?></span>
					<?php endif; ?>
				</p>
				<?php if ( '' !== trim( Tasks::reason( $t ) ) ) : ?>
					<p class="zfa-task-why"><?php echo nl2br( esc_html( Tasks::reason( $t ) ) ); ?></p>
				<?php endif; ?>
				<?php if ( class_exists( MailIn::class ) ) { MailIn::in_task( $t ); } ?>
				<?php if ( $wait ) : ?>
					<?php $m = Automations::compose( $run ); ?>
					<details class="zfa-preview"><summary><?php esc_html_e( 'View message', 'zeplanix-flow' ); ?></summary>
						<?php if ( is_wp_error( $m ) ) : ?>
							<p class="zfa-meta"><?php echo esc_html( $m->get_error_message() ); ?></p>
						<?php else : ?>
							<p class="zfa-meta"><?php echo esc_html( sprintf( /* translators: 1: recipient, 2: subject */ __( 'To %1$s · %2$s', 'zeplanix-flow' ), $m['to'], $m['subject'] ) ); ?></p>
							<div class="zfa-mailbody"><?php echo wp_kses_post( $m['html'] ); ?></div>
						<?php endif; ?>
					</details>
				<?php endif; ?>
			</div>
			<div class="zfa-task-do">
				<?php self::next_step( $t, $d, $back, $wait ); ?>
				<?php if ( ! $wait && Tasks::can_act( $t, 'done' ) ) : ?>
					<?php self::button( $t, 'done', __( 'Handled', 'zeplanix-flow' ), 'zfa-btn zfa-sub', $back ); ?>
				<?php endif; ?>
				<?php if ( Tasks::can_act( $t, 'snooze' ) && ! $wait ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="zfa-inline">
						<?php self::hidden( $t, 'snooze', $back ); ?>
						<select name="until" aria-label="<?php esc_attr_e( 'Postpone until', 'zeplanix-flow' ); ?>">
							<option value="1"><?php esc_html_e( 'Tomorrow', 'zeplanix-flow' ); ?></option>
							<option value="3"><?php esc_html_e( 'In 3 days', 'zeplanix-flow' ); ?></option>
							<option value="7"><?php esc_html_e( 'Next week', 'zeplanix-flow' ); ?></option>
						</select>
						<button class="zfa-btn zfa-sub"><?php esc_html_e( 'Postpone', 'zeplanix-flow' ); ?></button>
					</form>
					<details class="zfa-ignore zfa-snooze-date"><summary><?php esc_html_e( 'Until a date…', 'zeplanix-flow' ); ?></summary>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php self::hidden( $t, 'snooze', $back ); ?>
							<?php $tz = wp_timezone(); ?>
							<label class="zfa-field"><span><?php esc_html_e( 'Show again on', 'zeplanix-flow' ); ?></span>
								<input type="date" name="on" required min="<?php echo esc_attr( ( new \DateTimeImmutable( 'tomorrow', $tz ) )->format( 'Y-m-d' ) ); ?>" max="<?php echo esc_attr( ( new \DateTimeImmutable( 'today', $tz ) )->modify( '+365 days' )->format( 'Y-m-d' ) ); ?>"></label>
							<button class="zfa-btn zfa-sub"><?php esc_html_e( 'Postpone', 'zeplanix-flow' ); ?></button>
						</form>
					</details>
				<?php endif; ?>
				<?php if ( Tasks::can_act( $t, 'ignore' ) ) : ?>
					<details class="zfa-ignore"><summary><?php esc_html_e( 'Ignore…', 'zeplanix-flow' ); ?></summary>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php self::hidden( $t, 'ignore', $back ); ?>
							<label class="zfa-field"><span><?php esc_html_e( 'Why can this be ignored? (required)', 'zeplanix-flow' ); ?></span>
								<textarea name="reason" rows="2" required minlength="3"></textarea></label>
							<button class="zfa-btn zfa-sub"><?php esc_html_e( 'Ignore for good', 'zeplanix-flow' ); ?></button>
						</form>
					</details>
				<?php endif; ?>
			</div>
		</article>
		<?php
	}

	/** De vervolgstap: de knop die het probleem oplost. */
	private static function next_step( array $t, $d, $back, $wait ) {
		$a    = (string) $t['action'];
		$id   = (int) $t['subject_id'];
		$href = '';
		$text = '';
		if ( $wait ) {
			if ( Access::can_plan() ) {
				self::button( $t, 'send', __( 'Send', 'zeplanix-flow' ), 'zfa-btn', $back );
			}
			return;
		}
		if ( class_exists( MailIn::class ) && MailIn::next_step( $t, $back ) ) {
			return;
		}
		if ( 'settings' === $a && current_user_can( Access::OWNER ) ) {
			$href = admin_url( 'admin.php?page=' . Settings::PAGE ) . '#zf-mail';
			$text = __( 'Check the mailbox settings', 'zeplanix-flow' );
		} elseif ( 0 === strpos( $a, 'ask:' ) && 'resource_down' === $t['kind'] && Tasks::can_act( $t, 'ask' ) ) {
			self::ask_form( $t, $back );
			return;
		} elseif ( 0 === strpos( $a, 'cover:' ) ) {
			$href = Req::nav( admin_url( 'admin.php?page=' . Booking::TEAM . '&absent=' . rawurlencode( substr( $a, 6 ) ) . '#zf-appt-' . $id ) );
			$text = __( 'Choose a solution', 'zeplanix-flow' );
		} elseif ( 'quote' === $a ) {
			$href = Quotes::url( $id );
			$text = __( 'Open quote', 'zeplanix-flow' );
		} elseif ( 'plan' === $a ) {
			$q    = Q::get( $id );
			$href = $q ? Q::plan_url( $q ) : '';
			$text = __( 'Plan appointment', 'zeplanix-flow' );
		} elseif ( 'workorder' === $a ) {
			$href = Workorders::url( $id );
			$text = __( 'Open work order', 'zeplanix-flow' );
		} elseif ( 'billing' === $a && $d && Access::can_plan() ) {
			$href = Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . (int) $d['id'] ) ) . '#zf-billing';
			$text = __( 'Register invoice', 'zeplanix-flow' );
		} elseif ( 'request' === $a && $d && Access::can_plan() ) {
			$href = Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . (int) $d['id'] ) ) . '#zf-pr-' . $id;
			$text = __( 'Open payment request', 'zeplanix-flow' );
		} elseif ( 'maintenance' === $a && $d && Access::can_plan() ) {
			$href = Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . (int) $d['id'] ) ) . '#zf-series-' . $id;
			$text = __( 'Plan maintenance', 'zeplanix-flow' );
		} elseif ( 'staff' === $a ) {
			$href = Req::nav( admin_url( 'admin.php?page=' . Booking::TEAM . '&edit=' . $id ) );
			$text = __( 'Check the calendar link', 'zeplanix-flow' );
		} elseif ( 'close' === $a && $d && Access::can_plan() ) {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="zfa-inline">
				<input type="hidden" name="action" value="zeplanix_flow_task"><input type="hidden" name="do" value="close"><input type="hidden" name="dossier" value="<?php echo (int) $d['id']; ?>"><input type="hidden" name="back" value="<?php echo esc_attr( $back ); ?>">
				<?php wp_nonce_field( 'zeplanix_flow_task' ); ?>
				<button class="zfa-btn"><?php esc_html_e( 'Close file', 'zeplanix-flow' ); ?></button>
			</form>
			<?php
			return;
		} elseif ( $d && 'dossier' !== $back ) {
			$href = Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . (int) $d['id'] ) );
			$text = __( 'Open file', 'zeplanix-flow' );
		}
		if ( $href && ( Access::can_plan() || in_array( $a, array( 'workorder' ), true ) || ( $d && Access::can_see_dossier( (int) $d['id'] ) ) ) ) {
			echo '<a class="zfa-btn" href="' . esc_url( $href ) . '">' . esc_html( $text ) . '</a>';
		}
	}

	/**
	 * Uitgevallen middel (vraag 32): de klant vragen een nieuw moment te kiezen. Het bericht staat open in het formulier
	 * (nakijken = lezen wat er vertrekt); pas na "Bevestigen en versturen" wijzigt de afspraak en vertrekt de mail.
	 */
	private static function ask_form( array $t, $back ) {
		$appt = \Zeplanix\Flow\Domain\Booking::get( (int) $t['subject_id'] );
		if ( ! $appt ) {
			return;
		}
		if ( 'confirmed' !== $appt['status'] ) {
			echo '<p class="zfa-meta" data-zf-askwait>' . esc_html__( 'This booking is still waiting for payment. Decide after the payment, or contact the customer.', 'zeplanix-flow' ) . '</p>';
			return;
		}
		/* translators: 1: customer first name, 2: date and time */
		$text = sprintf( __( "Hello %1\$s,\n\nUnfortunately your appointment on %2\$s cannot go ahead because equipment we need is out of order. We are sorry. Please choose a new time that suits you with the button below.", 'zeplanix-flow' ), (string) $appt['first_name'], \Zeplanix\Flow\Domain\Notify::when( $appt ) );
		?>
		<details class="zfa-ignore zfa-ask" data-zf-ask><summary><?php esc_html_e( 'Let the customer choose a new time', 'zeplanix-flow' ); ?></summary>
			<form class="zfa-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::hidden( $t, 'ask', $back ); ?>
				<label class="zfa-field"><span><?php esc_html_e( 'Subject', 'zeplanix-flow' ); ?></span><input type="text" name="subject" required maxlength="190" value="<?php echo esc_attr( __( 'Please choose a new time for your appointment', 'zeplanix-flow' ) ); ?>"></label>
				<label class="zfa-field"><span><?php esc_html_e( 'Message to the customer (you can change it)', 'zeplanix-flow' ); ?></span><textarea name="message" rows="6" required><?php echo esc_textarea( $text ); ?></textarea></label>
				<p class="zfa-meta"><?php esc_html_e( 'Flow adds the appointment details and a button for the customer below the message.', 'zeplanix-flow' ); ?></p>
				<button class="zfa-btn"><?php esc_html_e( 'Confirm and send', 'zeplanix-flow' ); ?></button>
			</form>
		</details>
		<?php
	}

	/** Verborgen velden van een taakformulier. */
	private static function hidden( array $t, $do, $back ) {
		echo '<input type="hidden" name="action" value="zeplanix_flow_task"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="id" value="' . (int) $t['id'] . '"><input type="hidden" name="back" value="' . esc_attr( $back ) . '">';
		wp_nonce_field( 'zeplanix_flow_task' );
	}

	/** Eén knop als formulier. */
	private static function button( array $t, $do, $label, $class, $back ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="zfa-inline">';
		self::hidden( $t, $do, $back );
		echo '<button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Formulier "Taak toevoegen".
	 *
	 * @param int    $dossier_id Vast dossier (dossierscherm) of 0.
	 * @param string $back       Terug naar.
	 */
	public static function add_form( $dossier_id, $back ) {
		$plan  = Access::can_plan();
		$users = $plan ? get_users(
			array(
				'capability' => Access::WORK,
				'orderby'    => 'display_name',
				'fields'     => array( 'ID', 'display_name' ),
			)
		) : array();
		?>
		<details class="zfa-card zfa-addtask"<?php echo $dossier_id ? '' : ' open'; ?>>
			<summary><?php esc_html_e( 'Add a task', 'zeplanix-flow' ); ?></summary>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="zfa-form">
				<input type="hidden" name="action" value="zeplanix_flow_task"><input type="hidden" name="do" value="add"><input type="hidden" name="back" value="<?php echo esc_attr( $back ); ?>">
				<input type="hidden" name="k" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'zeplanix_flow_task' ); ?>
				<label class="zfa-field"><span><?php esc_html_e( 'What needs to be done?', 'zeplanix-flow' ); ?></span>
					<input type="text" name="title" required maxlength="255"></label>
				<?php if ( $dossier_id ) : ?>
					<input type="hidden" name="dossier" value="<?php echo (int) $dossier_id; ?>">
				<?php else : ?>
					<label class="zfa-field"><span><?php esc_html_e( 'File number (optional)', 'zeplanix-flow' ); ?></span>
						<input type="text" name="dossier_number" placeholder="D-<?php echo esc_attr( wp_date( 'Y' ) ); ?>-0001"></label>
				<?php endif; ?>
				<div class="zfa-row">
					<?php if ( $plan ) : ?>
						<label class="zfa-field"><span><?php esc_html_e( 'Responsible', 'zeplanix-flow' ); ?></span>
							<select name="assignee">
								<option value="0"><?php esc_html_e( 'Planner', 'zeplanix-flow' ); ?></option>
								<?php foreach ( $users as $u ) : ?>
									<option value="<?php echo (int) $u->ID; ?>"><?php echo esc_html( $u->display_name ); ?></option>
								<?php endforeach; ?>
							</select></label>
					<?php endif; ?>
					<label class="zfa-field"><span><?php esc_html_e( 'Due date (optional)', 'zeplanix-flow' ); ?></span>
						<input type="date" name="due"></label>
				</div>
				<label class="zfa-field"><span><?php esc_html_e( 'Note (optional)', 'zeplanix-flow' ); ?></span>
					<textarea name="note" rows="2"></textarea></label>
				<button class="zfa-btn"><?php esc_html_e( 'Add task', 'zeplanix-flow' ); ?></button>
			</form>
		</details>
		<?php
	}

	/**
	 * Blok in het dossier: openstaande taken, taak toevoegen, dossier afsluiten of heropenen.
	 *
	 * @param array $d Dossier.
	 */
	public static function dossier_card( array $d ) {
		$tasks = Tasks::for_dossier( (int) $d['id'] );
		$plan  = Access::can_plan();
		?>
		<section class="zfa-card zfa-wide zfa-dtasks" id="zf-tasks">
			<h2><?php esc_html_e( 'To do', 'zeplanix-flow' ); ?></h2>
			<?php if ( ! $tasks ) : ?><p class="zfa-meta"><?php esc_html_e( 'Nothing to do for this file.', 'zeplanix-flow' ); ?></p><?php endif; ?>
			<?php foreach ( $tasks as $t ) : ?>
				<?php self::card( $t, 'dossier' ); ?>
			<?php endforeach; ?>
			<?php self::add_form( (int) $d['id'], 'dossier' ); ?>
			<?php if ( $plan ) : ?>
				<div class="zfa-close" data-zf-close>
					<?php if ( 'closed' === $d['stage'] ) : ?>
						<p class="zfa-meta"><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'Closed on %s.', 'zeplanix-flow' ), Tasks::when( $d['closed_gmt'], true ) ) ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="zfa-inline">
							<input type="hidden" name="action" value="zeplanix_flow_task"><input type="hidden" name="do" value="reopen_file"><input type="hidden" name="dossier" value="<?php echo (int) $d['id']; ?>"><input type="hidden" name="back" value="dossier">
							<?php wp_nonce_field( 'zeplanix_flow_task' ); ?>
							<button class="zfa-btn zfa-sub"><?php esc_html_e( 'Reopen file', 'zeplanix-flow' ); ?></button>
						</form>
					<?php elseif ( 'cancelled' !== $d['stage'] ) : ?>
						<?php $block = D::close_blockers( (int) $d['id'] ); ?>
						<h3><?php esc_html_e( 'Close file', 'zeplanix-flow' ); ?></h3>
						<?php if ( $block ) : ?>
							<p class="zfa-meta"><?php esc_html_e( 'This file cannot be closed yet:', 'zeplanix-flow' ); ?></p>
							<ul class="zfa-reasons"><?php foreach ( $block as $b ) : ?><li><?php echo esc_html( $b ); ?></li><?php endforeach; ?></ul>
						<?php else : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="zfa-form">
								<input type="hidden" name="action" value="zeplanix_flow_task"><input type="hidden" name="do" value="close"><input type="hidden" name="dossier" value="<?php echo (int) $d['id']; ?>"><input type="hidden" name="back" value="dossier">
								<?php wp_nonce_field( 'zeplanix_flow_task' ); ?>
								<label class="zfa-field"><span><?php esc_html_e( 'Note (optional, e.g. customer did not go ahead)', 'zeplanix-flow' ); ?></span>
									<input type="text" name="note" maxlength="500"></label>
								<button class="zfa-btn"><?php esc_html_e( 'Close file', 'zeplanix-flow' ); ?></button>
							</form>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/** Eén actie-handler (nonce + rechten in de domeinlaag). */
	public static function action() {
		check_admin_referer( 'zeplanix_flow_task' );
		if ( ! current_user_can( Access::WORK ) && ! Access::can_plan() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$p    = Req::post();
		$do   = sanitize_key( $p['do'] ?? '' );
		$id   = absint( $p['id'] ?? 0 );
		$back = sanitize_key( $p['back'] ?? 'today' );
		$t    = $id ? Tasks::get( $id ) : null;
		$did  = absint( $p['dossier'] ?? 0 );
		if ( ! $did && $t && $t['dossier_id'] ) {
			$did = (int) $t['dossier_id'];
		}
		$msg = '';
		switch ( $do ) {
			case 'done':
				$res = Tasks::done( $id, $p['note'] ?? '' );
				$msg = 'done';
				break;
			case 'ignore':
				$res = Tasks::ignore( $id, $p['reason'] ?? '' );
				$msg = 'ignored';
				break;
			case 'snooze':
				if ( isset( $p['on'] ) && '' !== trim( (string) $p['on'] ) ) {
					$at = Tasks::day_start_gmt( (string) $p['on'] );
					$res = '' === $at ? new \WP_Error( 'until', __( 'Choose a date after today, at most one year ahead.', 'zeplanix-flow' ) ) : Tasks::snooze( $id, $at );
				} else {
					$days = in_array( (int) ( $p['until'] ?? 1 ), array( 1, 3, 7 ), true ) ? (int) $p['until'] : 1;
					$at   = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->modify( '+' . $days . ' days' )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
					$res  = Tasks::snooze( $id, $at );
				}
				$msg = 'snoozed';
				break;
			case 'ask':
				$res = Tasks::ask_new_time( $id, $p['subject'] ?? '', $p['message'] ?? '' );
				$msg = 'asked';
				break;
			case 'reopen':
				$res = Tasks::reopen( $id );
				$msg = 'reopened';
				break;
			case 'send':
				$res = $t && $t['run_id'] ? Automations::approve( (int) $t['run_id'] ) : new \WP_Error( 'task', __( 'Task not found.', 'zeplanix-flow' ) );
				$msg = is_wp_error( $res ) ? '' : (string) $res;
				break;
			case 'add':
				$in = array(
					'title'       => $p['title'] ?? '',
					'note'        => $p['note'] ?? '',
					'assignee_id' => $p['assignee'] ?? 0,
					'due'         => $p['due'] ?? '',
					'dossier_id'  => $did,
				);
				if ( ! $did && '' !== trim( (string) ( $p['dossier_number'] ?? '' ) ) ) {
					global $wpdb;
					$in['dossier_id'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . \Zeplanix\Flow\Core\Db::t( 'dossiers' ) . ' WHERE number = %s', strtoupper( trim( sanitize_text_field( $p['dossier_number'] ) ) ) ) );
					$res              = $in['dossier_id'] ? null : new \WP_Error( 'dossier', __( 'File not found.', 'zeplanix-flow' ) );
				}
				$res = isset( $res ) && is_wp_error( $res ) ? $res : Tasks::add( $in, (string) ( $p['k'] ?? '' ) );
				$did = is_wp_error( $res ) ? $did : (int) $in['dossier_id'];
				$msg = 'added';
				break;
			case 'close':
				$res = D::close( $did, $p['note'] ?? '' );
				$msg = 'closed';
				break;
			case 'reopen_file':
				$res = D::reopen( $did );
				$msg = 'unclosed';
				break;
			default:
				$res = new \WP_Error( 'do', 'unknown action' );
		}
		$args = is_wp_error( $res ) ? array( 'zfe' => $res->get_error_message() ) : array( 'zfm' => $msg );
		if ( 'werkplek' === $back && \Zeplanix\Flow\Plugin::ws_on() ) {
			$args = is_wp_error( $res ) ? array( 'zfe' => $res->get_error_message() ) : array( 'm' => $msg );
			wp_safe_redirect( \Zeplanix\Flow\Front\Workspace::url( $args ) . ( is_wp_error( $res ) && $id ? '#zw-task-' . $id : '' ) );
		} elseif ( 'dossier' === $back && $did ) {
			wp_safe_redirect( add_query_arg( $args, Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . $did ) ) ) . '#zf-tasks' );
		} else {
			wp_safe_redirect( self::url( $args ) );
		}
		exit;
	}
}
