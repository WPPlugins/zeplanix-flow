<?php
/**
 * Beheer (0.15.0-b10): klantenlijst en klantenkaart, ook in de gratis versie (besluit eigenaar, VRAGEN.md 10).
 *
 * Toont en verwerkt alleen formulieren; zoeken, rechten (R1), notities en labels zitten in Domain\Crm (dezelfde regels als
 * de klanten in de werkplek). Geen nieuwe tabel, geen schemawijziging.
 * - medewerker: alleen klanten met een dossier dat hij mag zien, daarvan alleen dat werk; geen bedragen, geen labels wijzigen;
 * - planner: alle klanten, labels wijzigen; geen waarde;
 * - eigenaar: alles, ook de waarde per klant.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Core\Req;
use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Domain\Crm;
use Zeplanix\Flow\Domain\ReviewOptout;
use Zeplanix\Flow\Domain\Dossiers as D;
use Zeplanix\Flow\Domain\Quotes as Q;

defined( 'ABSPATH' ) || exit;

/**
 * Scherm "Klanten".
 */
final class Customers {

	const PAGE   = 'zeplanix-flow-customers';
	const ACTION = 'zeplanix_flow_customer';
	const PER    = 50;

	/** Haken. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 10 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'action' ) );
	}

	/** Submenu, direct onder Dossiers (iedereen met Flow-toegang; wat hij ziet, bepaalt Crm). */
	public static function menu() {
		$hook = add_submenu_page( Dossiers::PAGE, __( 'Customers', 'zeplanix-flow' ), __( 'Customers', 'zeplanix-flow' ), Access::WORK, self::PAGE, array( __CLASS__, 'page' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'guard' ) );
		}
	}

	/** Vóór de beheerkop: geen toegang = een echte 403 (in page() is de kop al verstuurd en blijft de status 200). */
	public static function guard() {
		$id = Req::int( 'klant' );
		if ( 'none' === Access::scope() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		if ( $id && ! Crm::can_see( $id ) ) {
			wp_die( esc_html__( 'You are not allowed to view this customer.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
	}

	/** Link naar de lijst (met filters). */
	public static function list_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), array_filter( $args, 'strlen' ) ), Req::nav( admin_url( 'admin.php' ) ) );
	}

	/** Link naar een klantenkaart. */
	public static function url( $contact_id, array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'page'  => self::PAGE,
					'klant' => (int) $contact_id,
				),
				$args
			),
			Req::nav( admin_url( 'admin.php' ) )
		);
	}

	/** Lijst of kaart. */
	public static function page() {
		if ( 'none' === Access::scope() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$id = Req::int( 'klant' );
		if ( $id && ! Crm::can_see( $id ) ) {
			wp_die( esc_html__( 'You are not allowed to view this customer.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap zfa zfa-cust">';
		if ( $id ) {
			self::card( $id );
		} else {
			self::index();
		}
		echo '</div>';
	}

	/** Lijst: zoeken, label, gemeente, bladeren. */
	private static function index() {
		$q     = Req::arg( 's', '' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Crm::norm_label() doet sanitize_text_field()
		$label = Crm::norm_label( Req::arg( 'label' ) );
		$city  = Req::arg( 'city', '' );
		$paged = max( 1, Req::int( 'paged', 1 ) );
		$all   = 'all' === Access::scope();
		$rows  = Crm::search( $q, $label, $city, self::PER + 1, ( $paged - 1 ) * self::PER );
		$more  = count( $rows ) > self::PER;
		$rows  = array_slice( $rows, 0, self::PER );
		$filt  = array(
			's'     => $q,
			'label' => $label,
			'city'  => $city,
		);
		$labels = Crm::all_labels();
		$cities = $all ? Crm::cities() : array();
		?>
		<header class="zfa-head">
			<div>
				<h1><?php esc_html_e( 'Customers', 'zeplanix-flow' ); ?></h1>
				<p class="zfa-sub"><?php echo esc_html( $all ? __( 'Everyone who asked for something, booked or was imported. Search, filter and open a customer.', 'zeplanix-flow' ) : __( 'The customers of your own appointments and work orders.', 'zeplanix-flow' ) ); ?></p>
			</div>
			<form class="zfa-search" method="get" role="search">
				<input type="hidden" name="_zxv" value="<?php echo esc_attr( Req::nonce() ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<input type="search" name="s" value="<?php echo esc_attr( $q ); ?>" placeholder="<?php esc_attr_e( 'Name, phone, email or street', 'zeplanix-flow' ); ?>" aria-label="<?php esc_attr_e( 'Search customers', 'zeplanix-flow' ); ?>">
				<?php if ( $labels ) : ?>
					<select name="label" aria-label="<?php esc_attr_e( 'Label', 'zeplanix-flow' ); ?>">
						<option value=""><?php esc_html_e( 'All labels', 'zeplanix-flow' ); ?></option>
						<?php foreach ( $labels as $l ) : ?>
							<option value="<?php echo esc_attr( $l['label'] ); ?>" <?php selected( $label, $l['label'] ); ?>><?php echo esc_html( $all ? $l['label'] . ' (' . (int) $l['n'] . ')' : $l['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
				<?php endif; ?>
				<?php if ( $cities ) : ?>
					<select name="city" aria-label="<?php esc_attr_e( 'Municipality', 'zeplanix-flow' ); ?>">
						<option value=""><?php esc_html_e( 'All municipalities', 'zeplanix-flow' ); ?></option>
						<?php foreach ( $cities as $ci ) : ?>
							<option value="<?php echo esc_attr( $ci ); ?>" <?php selected( $city, $ci ); ?>><?php echo esc_html( $ci ); ?></option>
						<?php endforeach; ?>
					</select>
				<?php endif; ?>
				<button class="zfa-btn"><?php esc_html_e( 'Search', 'zeplanix-flow' ); ?></button>
			</form>
		</header>
		<?php if ( ! $rows ) : ?>
			<div class="zfa-empty" data-zf-empty="<?php echo '' !== $q . $label . $city || $paged > 1 ? 'filter' : 'none'; ?>">
				<?php if ( '' !== $q . $label . $city || $paged > 1 ) : ?>
					<h2><?php esc_html_e( 'No customers found.', 'zeplanix-flow' ); ?></h2>
					<p><a class="zfa-link" href="<?php echo esc_url( self::list_url() ); ?>"><?php esc_html_e( 'Show all customers', 'zeplanix-flow' ); ?></a></p>
				<?php else : ?>
					<h2><?php esc_html_e( 'No customers yet.', 'zeplanix-flow' ); ?></h2>
					<p><?php esc_html_e( 'A customer is added when someone sends a request or books online.', 'zeplanix-flow' ); ?></p>
					<?php if ( current_user_can( Access::OWNER ) ) : ?>
						<p><a class="zfa-btn zfa-btn-a" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Import::PAGE ) . '#zf-import' ); ?>"><?php esc_html_e( 'Import your existing customers', 'zeplanix-flow' ); ?></a></p>
					<?php endif; ?>
				<?php endif; ?>
			</div>
			<?php
			return;
		endif;
		?>
		<div class="zfa-card zfa-table-wrap">
			<table class="zfa-table zfa-cust-list">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Customer', 'zeplanix-flow' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Municipality', 'zeplanix-flow' ); ?></th>
					<?php if ( $all ) : ?>
						<th scope="col" class="zfa-num-r zfa-cust-opt"><?php esc_html_e( 'Files', 'zeplanix-flow' ); ?></th>
					<?php endif; ?>
					<th scope="col" class="zfa-cust-opt"><?php esc_html_e( 'Last activity', 'zeplanix-flow' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<?php $contact = trim( (string) $r['email'] . ( '' !== (string) $r['phone'] && '' !== (string) $r['email'] ? ' · ' : '' ) . (string) $r['phone'] ); ?>
					<tr data-zf-contact="<?php echo (int) $r['id']; ?>">
						<td>
							<a class="zfa-num" href="<?php echo esc_url( self::url( (int) $r['id'] ) ); ?>"><?php echo esc_html( D::display_name( $r ) ); ?></a>
							<?php if ( '' !== $contact ) : ?>
								<small><?php echo esc_html( $contact ); ?></small>
							<?php endif; ?>
							<?php self::tags( (array) $r['labels'] ); ?>
						</td>
						<td><?php echo esc_html( (string) $r['city'] ); ?></td>
						<?php if ( $all ) : ?>
							<td class="zfa-num-r zfa-cust-opt"><?php echo (int) $r['dossiers']; ?></td>
						<?php endif; ?>
						<td class="zfa-cust-opt"><?php echo esc_html( self::day( (string) $r['last_gmt'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php if ( $paged > 1 || $more ) : ?>
			<nav class="zfa-tabs zfa-cust-pages" aria-label="<?php esc_attr_e( 'Pages', 'zeplanix-flow' ); ?>">
				<?php if ( $paged > 1 ) : ?>
					<a href="<?php echo esc_url( self::list_url( $filt + array( 'paged' => $paged > 2 ? (string) ( $paged - 1 ) : '' ) ) ); ?>" data-zf-nav="prev">‹ <?php esc_html_e( 'Previous', 'zeplanix-flow' ); ?></a>
				<?php endif; ?>
				<?php if ( $more ) : ?>
					<a href="<?php echo esc_url( self::list_url( $filt + array( 'paged' => (string) ( $paged + 1 ) ) ) ); ?>" data-zf-nav="next"><?php esc_html_e( 'Next', 'zeplanix-flow' ); ?> ›</a>
				<?php endif; ?>
			</nav>
			<?php
		endif;
	}

	/** Klantenkaart: gegevens, labels, waarde (eigenaar), dossiers, notitie, tijdlijn. */
	private static function card( $cid ) {
		$c = Crm::get( $cid );
		if ( ! $c ) {
			echo '<div class="zfa-empty"><h2>' . esc_html__( 'Customer not found.', 'zeplanix-flow' ) . '</h2></div>';
			return;
		}
		$adr    = Crm::addresses( $cid );
		$labels = Crm::labels( $cid );
		$ds     = Crm::dossiers( $cid );
		$val    = Crm::value( $cid );
		$stages = D::stages();
		?>
		<a class="zfa-back" href="<?php echo esc_url( self::list_url() ); ?>">← <?php esc_html_e( 'All customers', 'zeplanix-flow' ); ?></a>
		<header class="zfa-head">
			<div>
				<p class="zfa-eyebrow"><?php esc_html_e( 'Customer', 'zeplanix-flow' ); ?></p>
				<h1><?php echo esc_html( D::display_name( $c ) ); ?></h1>
				<?php if ( $adr ) : ?>
					<p class="zfa-sub"><?php echo esc_html( (string) $adr[0]['city'] ); ?></p>
				<?php endif; ?>
				<?php self::tags( $labels ); ?>
			</div>
		</header>
		<?php Today::notice(); ?>
		<div class="zfa-cust-grid">
			<div class="zfa-cust-side">
				<section class="zfa-card" data-zf-section="contact">
					<h2><?php esc_html_e( 'Contact details', 'zeplanix-flow' ); ?></h2>
					<dl class="zfa-dl">
						<?php
						self::row( __( 'Email', 'zeplanix-flow' ), is_email( (string) $c['email'] ) ? (string) $c['email'] : '', 'mailto:' . $c['email'] );
						self::row( __( 'Phone', 'zeplanix-flow' ), (string) $c['phone'], 'tel:' . preg_replace( '/[^0-9+]/', '', (string) $c['phone'] ) );
						self::row( __( 'Company', 'zeplanix-flow' ), '' !== trim( (string) $c['first_name'] . (string) $c['last_name'] ) ? (string) $c['company'] : '' );
						foreach ( $adr as $a ) {
							self::row( __( 'Address', 'zeplanix-flow' ), trim( $a['street'] . ', ' . $a['postcode'] . ' ' . $a['city'], ', ' ) );
						}
						?>
					</dl>
					<?php if ( '' !== trim( (string) $c['notes'] ) ) : ?>
						<h3 class="zfa-h3"><?php esc_html_e( 'Note about this customer', 'zeplanix-flow' ); ?></h3>
						<div class="zfa-message"><?php echo nl2br( esc_html( (string) $c['notes'] ) ); ?></div>
					<?php endif; ?>
				</section>

				<?php if ( $val ) : ?>
					<section class="zfa-card" data-zf-section="value">
						<h2><?php esc_html_e( 'Value', 'zeplanix-flow' ); ?> <small class="zfa-meta"><?php esc_html_e( 'Only you see this', 'zeplanix-flow' ); ?></small></h2>
						<dl class="zfa-dl">
							<?php
							self::row( __( 'invoiced', 'zeplanix-flow' ), Q::money( $val['invoiced'] ) );
							self::row( __( 'paid via payment requests', 'zeplanix-flow' ), Q::money( $val['paid'] ) );
							self::row( __( 'still open', 'zeplanix-flow' ), Q::money( $val['open'] ) );
							self::row( __( 'last contact', 'zeplanix-flow' ), $val['last_gmt'] ? self::day( $val['last_gmt'] ) : '—' );
							?>
						</dl>
					</section>
				<?php endif; ?>

				<?php if ( Crm::can_label() ) : ?>
					<section class="zfa-card" data-zf-section="labels">
						<h2><?php esc_html_e( 'Labels', 'zeplanix-flow' ); ?></h2>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="zfa-form-labels">
							<?php self::fields( $cid, 'labels' ); ?>
							<label class="zfa-field"><span><?php esc_html_e( 'Labels, separated by commas', 'zeplanix-flow' ); ?></span>
								<input type="text" name="labels" value="<?php echo esc_attr( implode( ', ', $labels ) ); ?>" list="zfa-labels" maxlength="500" placeholder="<?php esc_attr_e( 'for example VIP, business', 'zeplanix-flow' ); ?>">
							</label>
							<datalist id="zfa-labels">
								<?php foreach ( Crm::all_labels() as $l ) : ?>
									<option value="<?php echo esc_attr( $l['label'] ); ?>"></option>
								<?php endforeach; ?>
							</datalist>
							<button class="zfa-btn"><?php esc_html_e( 'Save labels', 'zeplanix-flow' ); ?></button>
						</form>
					</section>
					<?php $zf_rs = ReviewOptout::since( $cid ); ?>
					<section class="zfa-card" data-zf-section="review-optout">
						<h2><?php esc_html_e( 'Review requests', 'zeplanix-flow' ); ?></h2>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php self::fields( $cid, 'review' ); ?>
							<label class="zfa-check"><input type="checkbox" name="stop" value="1"<?php checked( '' !== $zf_rs ); ?>> <span><?php esc_html_e( 'No review requests', 'zeplanix-flow' ); ?></span></label>
							<?php if ( '' !== $zf_rs ) : ?>
								<p class="zfa-meta"><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'Since %s. Applies to every customer with this email address.', 'zeplanix-flow' ), self::day( $zf_rs ) ) ); ?></p>
							<?php endif; ?>
							<button class="zfa-btn zfa-sub"><?php esc_html_e( 'Save', 'zeplanix-flow' ); ?></button>
						</form>
					</section>
				<?php endif; ?>

				<section class="zfa-card" data-zf-section="note" id="zf-cust-do">
					<h2><?php echo esc_html_x( 'Note', 'crm', 'zeplanix-flow' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php self::fields( $cid, 'note' ); ?>
						<label class="zfa-field"><span class="screen-reader-text"><?php echo esc_html_x( 'Note', 'crm', 'zeplanix-flow' ); ?></span>
							<textarea name="body" rows="3" maxlength="4000" required></textarea>
						</label>
						<?php if ( count( $ds ) > 1 ) : ?>
							<label class="zfa-field"><span><?php esc_html_e( 'About file (optional)', 'zeplanix-flow' ); ?></span>
								<select name="dossier">
									<option value="0">—</option>
									<?php foreach ( $ds as $d ) : ?>
										<option value="<?php echo (int) $d['id']; ?>"><?php echo esc_html( $d['number'] . ( '' !== (string) $d['title'] ? ' · ' . $d['title'] : '' ) ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
						<?php endif; ?>
						<button class="zfa-btn"><?php esc_html_e( 'Save note', 'zeplanix-flow' ); ?></button>
					</form>
				</section>
			</div>

			<div class="zfa-cust-main">
				<section class="zfa-card zfa-table-wrap" data-zf-section="files">
					<h2 class="zfa-st-h"><?php esc_html_e( 'Files', 'zeplanix-flow' ); ?></h2>
					<?php if ( ! $ds ) : ?>
						<p class="zfa-meta zfa-cust-pad"><?php esc_html_e( 'This customer has no file yet.', 'zeplanix-flow' ); ?></p>
					<?php else : ?>
						<table class="zfa-table">
							<thead><tr>
								<th scope="col"><?php esc_html_e( 'Number', 'zeplanix-flow' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Subject', 'zeplanix-flow' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Stage', 'zeplanix-flow' ); ?></th>
								<th scope="col" class="zfa-cust-opt"><?php esc_html_e( 'Updated', 'zeplanix-flow' ); ?></th>
							</tr></thead>
							<tbody>
								<?php foreach ( $ds as $d ) : ?>
									<tr data-zf-dossier="<?php echo (int) $d['id']; ?>">
										<td><a class="zfa-num" href="<?php echo esc_url( self::dossier_url( (int) $d['id'] ) ); ?>"><?php echo esc_html( $d['number'] ); ?></a></td>
										<td><?php echo esc_html( (string) $d['title'] ); ?></td>
										<td><span class="zfa-pill zfa-stage-<?php echo esc_attr( $d['stage'] ); ?>"><?php echo esc_html( $stages[ $d['stage'] ] ?? $d['stage'] ); ?></span></td>
										<td class="zfa-cust-opt"><?php echo esc_html( self::day( (string) $d['updated_gmt'] ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</section>

				<section class="zfa-card" data-zf-section="timeline">
					<h2><?php esc_html_e( 'Timeline', 'zeplanix-flow' ); ?></h2>
					<?php $items = Crm::timeline( $cid, 60 ); ?>
					<?php if ( ! $items ) : ?>
						<p class="zfa-meta"><?php esc_html_e( 'Nothing yet.', 'zeplanix-flow' ); ?></p>
					<?php else : ?>
						<ul class="zfa-timeline">
							<?php foreach ( $items as $it ) : ?>
								<li class="zfa-time-<?php echo esc_attr( $it['kind'] ); ?>" data-zf-kind="<?php echo esc_attr( $it['kind'] ); ?>">
									<strong><?php echo 'note' === $it['kind'] ? nl2br( esc_html( $it['title'] ) ) : esc_html( $it['title'] ); ?></strong>
									<small>
										<?php echo esc_html( self::when( (string) $it['gmt'] ) . ( '' !== (string) $it['sub'] ? ' · ' . $it['sub'] : '' ) ); ?>
										<?php if ( $it['dossier_id'] ) : ?>
											· <a href="<?php echo esc_url( self::dossier_url( (int) $it['dossier_id'] ) ); ?>"><?php esc_html_e( 'Open the file', 'zeplanix-flow' ); ?></a>
										<?php endif; ?>
									</small>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</section>
			</div>
		</div>
		<?php
	}

	/** Verborgen velden: actie, klant, soort, formuliersleutel (dubbel versturen = één effect), nonce per klant. */
	private static function fields( $cid, $do ) {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="c" value="' . (int) $cid . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="k" value="' . esc_attr( wp_generate_uuid4() ) . '">';
		wp_nonce_field( self::ACTION, '_wpnonce', false );
	}

	/** Labels als kleine pillen. */
	private static function tags( array $labels ) {
		if ( ! $labels ) {
			return;
		}
		echo '<span class="zfa-tags">';
		foreach ( $labels as $l ) {
			echo '<span class="zfa-pill zfa-tag">' . esc_html( $l ) . '</span>';
		}
		echo '</span>';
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

	/** Dossier in het beheer. */
	private static function dossier_url( $dossier_id ) {
		return Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . (int) $dossier_id ) );
	}

	/** UTC → datum van de site. */
	private static function day( $gmt ) {
		return $gmt ? wp_date( (string) get_option( 'date_format' ), strtotime( $gmt . ' UTC' ) ) : '';
	}

	/** UTC → datum en uur van de site. */
	private static function when( $gmt ) {
		return $gmt ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $gmt . ' UTC' ) ) : '';
	}

	/** Notitie en labels (eerst de nonce, dan pas een veld (0.15.1, LL 333); rechten per klant in Domain\Crm). Geen Pro nodig. */
	public static function action() {
		check_admin_referer( self::ACTION );
		$p   = Req::post();
		$cid = absint( $p['c'] ?? 0 );
		if ( 'none' === Access::scope() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$do  = sanitize_key( $p['do'] ?? '' );
		$key = (string) ( $p['k'] ?? '' );
		switch ( $do ) {
			case 'note':
				$res = Crm::add_note( $cid, (string) ( $p['body'] ?? '' ), $key, absint( $p['dossier'] ?? 0 ) );
				$msg = 'noted';
				break;
			case 'labels':
				$res = Crm::set_labels( $cid, (string) ( $p['labels'] ?? '' ) );
				$msg = 'labeled';
				break;
			case 'review': // 0.15.4: vakje "geen reviewverzoeken".
				$res = ReviewOptout::set( $cid, ! empty( $p['stop'] ) );
				$msg = 'reviewset';
				break;
			default:
				$res = new \WP_Error( 'do', 'unknown action' );
				$msg = '';
		}
		if ( is_wp_error( $res ) ) {
			$st = (array) $res->get_error_data();
			if ( in_array( (int) ( $st['status'] ?? 0 ), array( 403, 404 ), true ) ) {
				wp_die( esc_html( $res->get_error_message() ), '', array( 'response' => (int) $st['status'] ) );
			}
			wp_safe_redirect( self::url( $cid, array( 'zfe' => rawurlencode( $res->get_error_message() ) ) ) . '#zf-cust-do' );
			exit;
		}
		wp_safe_redirect( self::url( $cid, array( 'zfm' => $msg ) ) . ( 'note' === $do ? '#zf-cust-do' : '' ) );
		exit;
	}
}
