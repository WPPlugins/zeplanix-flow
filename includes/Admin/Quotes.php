<?php
/**
 * Beheer van offertes: lijst, opstellen (regels, keuzepakketten, extra's, interne notitie), versturen, versies,
 * akkoorden en pdf. Alleen voor wie mag plannen (eigenaar, planner). Medewerkers zien in hun eigen dossier een
 * alleen-lezen overzicht zonder interne notitie.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Core\Req;
use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Domain\Catalog;
use Zeplanix\Flow\Domain\Dossiers as D;
use Zeplanix\Flow\Domain\Quotes as Q;
use Zeplanix\Flow\Front\QuotePage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Offerteschermen.
 */
final class Quotes {

	const PAGE = 'zeplanix-flow-quotes';

	/** Haken. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 12 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( array( 'new', 'save', 'doc' ) as $a ) {
			add_action( 'admin_post_zeplanix_flow_quote_' . $a, array( __CLASS__, 'action_' . $a ) );
		}
	}

	/** Menu-item "Quotes". */
	public static function menu() {
		add_submenu_page( Dossiers::PAGE, __( 'Quotes', 'zeplanix-flow' ), __( 'Quotes', 'zeplanix-flow' ), Access::PLAN, self::PAGE, array( __CLASS__, 'page' ) );
	}

	/** Stijl op alle Flow-schermen (fasebolletje in de dossierlijst), script alleen op het offertescherm. */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'zeplanix-flow' ) ) {
			return;
		}
		wp_enqueue_style( 'zeplanix-flow-quote-admin', ZEPLANIX_FLOW_URL . 'assets/quote-admin.css', array(), ZEPLANIX_FLOW_VERSION );
		if ( false !== strpos( (string) $hook, self::PAGE ) ) {
			wp_enqueue_style( 'zeplanix-flow-front', ZEPLANIX_FLOW_URL . 'assets/front.css', array(), ZEPLANIX_FLOW_VERSION );
			wp_enqueue_style( 'zeplanix-flow-quote', ZEPLANIX_FLOW_URL . 'assets/quote.css', array( 'zeplanix-flow-front' ), ZEPLANIX_FLOW_VERSION );
			wp_enqueue_script( 'zeplanix-flow-quote-admin', ZEPLANIX_FLOW_URL . 'assets/quote-admin.js', array(), ZEPLANIX_FLOW_VERSION, true );
		}
	}

	/** Recht + nonce voor schrijfacties. */
	private static function guard( $action ) {
		check_admin_referer( $action );
		if ( ! Access::can_plan() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		return Req::post( array( 'draft_json' => 'json' ) );
	}

	/** Terug naar het offertescherm. */
	private static function back( array $args ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), Req::nav( admin_url( 'admin.php' ) ) ) );
		exit;
	}

	/** Link naar het offertescherm. */
	public static function url( $id = 0, array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $id ? array( 'quote' => (int) $id ) : array(), $args ), Req::nav( admin_url( 'admin.php' ) ) );
	}

	/** Beheerlink naar een pdf (versie 0 = voorbeeld van het ontwerp). */
	public static function doc_url( $id, $version ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=zeplanix_flow_quote_doc&id=' . (int) $id . '&v=' . (int) $version ), 'zeplanix_flow_quote_doc' );
	}

	/** Statusbolletje. */
	private static function pill( array $q ) {
		$s = Q::shown_status( $q );
		return '<span class="zfa-pill zfq-st-' . esc_attr( $s ) . '">' . esc_html( Q::statuses()[ $s ] ?? $s ) . '</span>';
	}

	/** UTC → lokale datum en uur. */
	private static function when( $gmt ) {
		return $gmt ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $gmt . ' UTC' ) ) : '';
	}

	/** Meldingen. */
	private static function notice() {
		$msg = Req::key( 'zfm', '' );
		$err = Req::arg( 'zfe', '' );
		$map = array(
			'saved'   => __( 'Draft saved. The customer does not see changes until you send the quote.', 'zeplanix-flow' ),
			'sent'    => __( 'The quote has been sent to the customer.', 'zeplanix-flow' ),
			'nomail'  => __( 'The quote is ready, but the customer has no valid email address. Copy the customer link below and send it yourself.', 'zeplanix-flow' ),
			'mailfail' => __( 'The quote is ready, but the email could not be sent. Copy the customer link below and send it yourself.', 'zeplanix-flow' ),
			'resent'  => __( 'Nothing changed, so no new version was made. The customer has been reminded (at most once a day).', 'zeplanix-flow' ),
			'link'    => __( 'New customer link made. The old link no longer works.', 'zeplanix-flow' ),
		);
		if ( isset( $map[ $msg ] ) ) {
			echo '<div class="zfa-note ' . ( in_array( $msg, array( 'nomail', 'mailfail' ), true ) ? 'zfa-warn' : 'zfa-ok' ) . '" role="status">' . esc_html( $map[ $msg ] ) . '</div>';
		}
		if ( '' !== $err ) {
			echo '<div class="zfa-note zfa-warn" role="alert">' . esc_html( $err ) . '</div>';
		}
	}

	/** Pagina: lijst, offerte of versie. */
	public static function page() {
		if ( ! Access::can_plan() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$id = Req::int( 'quote' );
		echo '<div class="wrap zfa zfq-admin">';
		if ( $id && Req::has( 'v' ) ) {
			self::version_view( $id, Req::int( 'v' ) );
		} elseif ( $id ) {
			self::editor( $id );
		} else {
			self::index();
		}
		echo '</div>';
	}

	/* ------------------------------------------------------------------ lijst */

	/** Overzicht. */
	private static function index() {
		global $wpdb;
		$status = Req::key( 'status', '' );
		$rows   = Q::search( $status );
		$open   = (array) $wpdb->get_results( 'SELECT d.id, d.number, d.title, c.first_name, c.last_name, c.company FROM ' . Db::t( 'dossiers' ) . ' d JOIN ' . Db::t( 'contacts' ) . " c ON c.id = d.contact_id WHERE d.stage NOT IN ('closed','cancelled') ORDER BY d.updated_gmt DESC LIMIT 100", ARRAY_A );
		?>
		<header class="zfa-head">
			<h1><?php esc_html_e( 'Quotes', 'zeplanix-flow' ); ?></h1>
			<form class="zfa-search" method="get">
				<input type="hidden" name="_zxv" value="<?php echo esc_attr( Req::nonce() ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<select name="status" aria-label="<?php esc_attr_e( 'Status', 'zeplanix-flow' ); ?>">
					<option value=""><?php esc_html_e( 'All statuses', 'zeplanix-flow' ); ?></option>
					<?php foreach ( Q::statuses() as $k => $label ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $status, $k ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<button class="zfa-btn zfa-sub"><?php esc_html_e( 'Filter', 'zeplanix-flow' ); ?></button>
			</form>
		</header>
		<?php self::notice(); ?>
		<?php if ( $open ) : ?>
			<form class="zfa-card zfq-newbar" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="zeplanix_flow_quote_new">
				<?php wp_nonce_field( 'zeplanix_flow_quote_new' ); ?>
				<label class="zfa-field"><span><?php esc_html_e( 'New quote for file', 'zeplanix-flow' ); ?></span>
					<select name="dossier" required>
						<?php foreach ( $open as $d ) : ?>
							<option value="<?php echo (int) $d['id']; ?>"><?php echo esc_html( $d['number'] . ' · ' . D::display_name( $d ) . ( $d['title'] ? ' · ' . $d['title'] : '' ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<button class="zfa-btn"><?php esc_html_e( 'New quote', 'zeplanix-flow' ); ?></button>
			</form>
		<?php endif; ?>
		<?php if ( ! $rows ) : ?>
			<div class="zfa-empty"><h2><?php esc_html_e( 'No quotes yet.', 'zeplanix-flow' ); ?></h2><p><?php esc_html_e( 'Open a file and click "New quote", or choose a file above.', 'zeplanix-flow' ); ?></p></div>
		<?php else : ?>
			<div class="zfa-card zfa-table-wrap"><table class="zfa-table">
				<thead><tr>
					<th><?php esc_html_e( 'Number', 'zeplanix-flow' ); ?></th>
					<th><?php esc_html_e( 'Customer', 'zeplanix-flow' ); ?></th>
					<th><?php esc_html_e( 'Subject', 'zeplanix-flow' ); ?></th>
					<th><?php esc_html_e( 'Status', 'zeplanix-flow' ); ?></th>
					<th><?php esc_html_e( 'Version', 'zeplanix-flow' ); ?></th>
					<th><?php esc_html_e( 'Valid until', 'zeplanix-flow' ); ?></th>
					<th><?php esc_html_e( 'Updated', 'zeplanix-flow' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td><a class="zfa-num" href="<?php echo esc_url( self::url( (int) $r['id'] ) ); ?>"><?php echo esc_html( $r['number'] ); ?></a></td>
						<td><strong><?php echo esc_html( D::display_name( $r ) ); ?></strong><small><a href="<?php echo esc_url( Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . (int) $r['dossier_id'] ) ) ); ?>"><?php echo esc_html( $r['dossier_number'] ); ?></a></small></td>
						<td><?php echo esc_html( $r['title'] ); ?></td>
						<td><?php echo self::pill( $r ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pill() ontsnapt zelf met esc_* ?></td>
						<td><?php echo (int) $r['current_version'] ? (int) $r['current_version'] : '–'; ?></td>
						<td><?php echo esc_html( $r['valid_until'] ? Q::date( $r['valid_until'] ) : '' ); ?></td>
						<td><?php echo esc_html( self::when( $r['updated_gmt'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
		<?php endif; ?>
		<?php
	}

	/* ------------------------------------------------------------------ opstellen */

	/** Offerte opstellen en opvolgen. */
	private static function editor( $id ) {
		$q = Q::get( $id );
		if ( ! $q ) {
			echo '<div class="zfa-empty"><h2>' . esc_html__( 'Quote not found.', 'zeplanix-flow' ) . '</h2></div>';
			return;
		}
		$d        = D::get( (int) $q['dossier_id'] );
		$draft    = Q::draft( $q );
		$versions = Q::versions( $id );
		$apps     = Q::approvals( $id );
		$dirty    = (int) $q['current_version'] > 0 && Q::dirty( $q );
		$token    = Q::token( $q );
		$cur_dec  = (int) $q['current_version'] ? Q::decision( $id, (int) $q['current_version'] ) : null;
		$catalog  = array();
		foreach ( Catalog::all() as $it ) {
			$catalog[] = array(
				'id'    => (int) $it['id'],
				'name'  => $it['name'],
				'desc'  => (string) $it['description'],
				'unit'  => $it['unit'] ? $it['unit'] : 'pc',
				'price' => (int) $it['price_cents'],
				'vat'   => (int) round( (float) $it['vat_rate'] ),
			);
		}
		global $wp_locale;
		$cfg = array(
			'draft'   => array(
				'lines'    => $draft['lines'],
				'packages' => $draft['packages'],
				'extras'   => $draft['extras'],
			),
			'catalog' => $catalog,
			'units'   => Q::units(),
			'rates'   => Q::RATES,
			'names'   => Q::package_names(),
			'max'     => array( 'packages' => Q::MAX_PACKAGES, 'extras' => Q::MAX_EXTRAS, 'lines' => Q::MAX_LINES ),
			'fmt'     => array( 'dec' => $wp_locale->number_format['decimal_point'], 'th' => $wp_locale->number_format['thousands_sep'] ),
			'i18n'    => array(
				'desc'       => __( 'Description', 'zeplanix-flow' ),
				'qty'        => __( 'Qty', 'zeplanix-flow' ),
				'unit'       => __( 'Unit', 'zeplanix-flow' ),
				'price'      => __( 'Price excl. VAT', 'zeplanix-flow' ),
				'vat'        => __( 'VAT', 'zeplanix-flow' ),
				'total'      => __( 'Total excl.', 'zeplanix-flow' ),
				'remove'     => __( 'Remove', 'zeplanix-flow' ),
				'addLine'    => __( '+ Line', 'zeplanix-flow' ),
				'fromCat'    => __( '+ From services…', 'zeplanix-flow' ),
				'pkgName'    => __( 'Package name', 'zeplanix-flow' ),
				'pkgDesc'    => __( 'Short description for the customer (optional)', 'zeplanix-flow' ),
				'rmPkg'      => __( 'Remove package', 'zeplanix-flow' ),
				'option'     => __( 'Option', 'zeplanix-flow' ),
				'base'       => __( 'Quote', 'zeplanix-flow' ),
				'excl'       => __( 'Excl. VAT', 'zeplanix-flow' ),
				'vatAmt'     => __( 'VAT', 'zeplanix-flow' ),
				'incl'       => __( 'Incl. VAT', 'zeplanix-flow' ),
				'extrasNote' => __( 'Optional extras (if all are ticked):', 'zeplanix-flow' ),
				'exclShort'  => __( 'excl. VAT', 'zeplanix-flow' ),
				'inclShort'  => __( 'incl. VAT', 'zeplanix-flow' ),
				'confirmRm'  => __( 'Remove this package and its lines?', 'zeplanix-flow' ),
				'confirmSend' => __( 'Send this quote to the customer? The content is then fixed as a version.', 'zeplanix-flow' ),
				'empty'      => __( 'No lines yet.', 'zeplanix-flow' ),
			),
		);
		if ( Access::can_see_costs() ) { // C5: kostprijs per regel, alleen in deze editor en alleen met recht op kosten.
			$map  = Q::costs( $q );
			$with = static function ( array $lines ) use ( $map ) {
				foreach ( $lines as $i => $l ) {
					$lines[ $i ]['cost'] = Q::line_cost( $map, $l );
				}
				return $lines;
			};
			$cfg['draft']['lines']  = $with( $cfg['draft']['lines'] );
			$cfg['draft']['extras'] = $with( $cfg['draft']['extras'] );
			foreach ( $cfg['draft']['packages'] as $i => $p ) {
				$cfg['draft']['packages'][ $i ]['lines'] = $with( (array) $p['lines'] );
			}
			$cfg['costs']                = true;
			$cfg['i18n']['cost']         = __( 'Cost price per unit (internal)', 'zeplanix-flow' );
			$cfg['i18n']['costTotal']    = __( 'Cost price', 'zeplanix-flow' );
			$cfg['i18n']['margin']       = __( 'Margin', 'zeplanix-flow' );
			$cfg['i18n']['costMissing']  = __( '* Lines without a cost price count as 0. Cost prices are internal: they never go to the customer.', 'zeplanix-flow' );
		}
		$accepted = null;
		foreach ( $apps as $a ) {
			if ( 'accepted' === $a['decision'] && (int) $a['version'] === (int) $q['accepted_version'] ) {
				$accepted = $a;
				break;
			}
		}
		$file_url = Req::nav( admin_url( 'admin.php?page=' . Dossiers::PAGE . '&dossier=' . (int) $q['dossier_id'] ) );
		?>
		<a class="zfa-back" href="<?php echo esc_url( $file_url ); ?>">← <?php echo esc_html( sprintf( /* translators: %s: file number */ __( 'File %s', 'zeplanix-flow' ), $d ? $d['number'] : '' ) ); ?></a>
		<header class="zfa-head">
			<div>
				<p class="zfa-eyebrow"><?php echo esc_html( $q['number'] . ( (int) $q['current_version'] ? ' · ' . sprintf( /* translators: %d: version */ __( 'version %d', 'zeplanix-flow' ), (int) $q['current_version'] ) : '' ) ); ?></p>
				<h1><?php echo esc_html( '' !== $q['title'] ? $q['title'] : __( 'New quote', 'zeplanix-flow' ) ); ?></h1>
				<p class="zfa-sub"><?php echo esc_html( $d ? D::display_name( $d ) . ( $d['email'] ? ' · ' . $d['email'] : '' ) : '' ); ?></p>
			</div>
			<?php echo self::pill( $q ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pill() ontsnapt zelf met esc_* ?>
		</header>
		<?php self::notice(); ?>
		<?php if ( 'accepted' === $q['status'] && $accepted ) : ?>
			<?php $det = json_decode( (string) $accepted['details'], true ) ?: array(); ?>
			<div class="zfa-note zfa-ok zfq-accepted">
				<p><strong><?php echo esc_html( sprintf( /* translators: 1: version, 2: name, 3: date */ __( 'Version %1$d approved by %2$s on %3$s', 'zeplanix-flow' ), (int) $accepted['version'], $accepted['signer_name'], self::when( $accepted['created_gmt'] ) ) ); ?></strong><br>
				<?php echo esc_html( trim( ( ! empty( $det['option_name'] ) ? $det['option_name'] . ' · ' : '' ) . ( ! empty( $det['extra_names'] ) ? sprintf( /* translators: %d: number of extras */ _n( '%d extra', '%d extras', count( $det['extra_names'] ), 'zeplanix-flow' ), count( $det['extra_names'] ) ) . ' · ' : '' ) . sprintf( /* translators: %s: amount */ __( '%s incl. VAT', 'zeplanix-flow' ), Q::money( (int) $accepted['total_cents'] ) ) ) ); ?></p>
				<p>
					<a class="zfa-btn" href="<?php echo esc_url( Q::plan_url( $q ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Plan appointment', 'zeplanix-flow' ); ?></a>
					<a class="zfa-btn zfa-sub" href="<?php echo esc_url( self::doc_url( $id, (int) $accepted['version'] ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Signed PDF', 'zeplanix-flow' ); ?></a>
				</p>
			</div>
		<?php elseif ( $cur_dec && 'declined' === $cur_dec['decision'] ) : ?>
			<div class="zfa-note zfa-warn"><strong><?php echo esc_html( sprintf( /* translators: 1: version, 2: date */ __( 'The customer declined version %1$d on %2$s.', 'zeplanix-flow' ), (int) $cur_dec['version'], self::when( $cur_dec['created_gmt'] ) ) ); ?></strong><br><?php echo esc_html( sprintf( /* translators: %s: reason */ __( 'Reason: %s', 'zeplanix-flow' ), $cur_dec['comment'] ) ); ?></div>
		<?php elseif ( 'expired' === Q::shown_status( $q ) ) : ?>
			<div class="zfa-note zfa-warn"><?php esc_html_e( 'This quote has expired: the customer can no longer approve it. Change the valid-until date and send it again.', 'zeplanix-flow' ); ?></div>
		<?php endif; ?>
		<?php if ( $dirty ) : ?>
			<div class="zfa-note zfa-warn"><?php echo esc_html( sprintf( /* translators: 1: sent version, 2: next version */ __( 'You changed the quote after sending version %1$d. The customer still sees version %1$d. Send it again to create version %2$d; the customer then has to approve again.', 'zeplanix-flow' ), (int) $q['current_version'], (int) $q['current_version'] + 1 ) ); ?></div>
		<?php endif; ?>

		<div class="zfq-layout">
		<form class="zfq-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-zfq-editor="<?php echo esc_attr( wp_json_encode( $cfg ) ); ?>">
			<input type="hidden" name="action" value="zeplanix_flow_quote_save">
			<input type="hidden" name="id" value="<?php echo (int) $id; ?>">
			<input type="hidden" name="draft_json" value="">
			<?php wp_nonce_field( 'zeplanix_flow_quote_save' ); ?>
			<section class="zfa-card">
				<h2><?php esc_html_e( 'Quote', 'zeplanix-flow' ); ?></h2>
				<div class="zfa-row">
					<label class="zfa-field zfq-grow"><span><?php esc_html_e( 'Title', 'zeplanix-flow' ); ?></span><input type="text" name="title" value="<?php echo esc_attr( $draft['title'] ); ?>" maxlength="190" required></label>
					<label class="zfa-field"><span><?php esc_html_e( 'Valid until', 'zeplanix-flow' ); ?></span><input type="date" name="valid_until" value="<?php echo esc_attr( $draft['valid_until'] ); ?>" required></label>
				</div>
				<?php $rem = \Zeplanix\Flow\Domain\Automations::all()['quote_reminder'] ?? null; ?>
				<label class="zfa-field zfa-remind"><span><?php esc_html_e( 'Remind the customer after (days)', 'zeplanix-flow' ); ?></span><input type="number" name="remind_after_days" min="0" max="60" step="1" inputmode="numeric" value="<?php echo (int) $q['remind_after_days'] ? (int) $q['remind_after_days'] : ''; ?>" placeholder="<?php echo esc_attr( (string) ( $rem ? max( 1, (int) round( (int) $rem['delay_minutes'] / 1440 ) ) : 5 ) ); ?>">
					<small class="zfa-meta"><?php echo $rem && (int) $rem['active'] ? esc_html__( 'Empty = the default of the automatic reminder. Only when the customer has not answered.', 'zeplanix-flow' ) : esc_html__( 'Only used when "Reminder for quotes without an answer" is switched on in the settings.', 'zeplanix-flow' ); ?></small></label>
				<label class="zfa-field"><span><?php esc_html_e( 'Introduction for the customer (optional)', 'zeplanix-flow' ); ?></span><textarea name="intro" rows="3" maxlength="4000"><?php echo esc_textarea( $draft['intro'] ); ?></textarea></label>
			</section>
			<section class="zfa-card">
				<h2><?php esc_html_e( 'Lines', 'zeplanix-flow' ); ?></h2>
				<p class="zfa-meta"><?php esc_html_e( 'Always part of the quote. With packages, these lines are included in every package.', 'zeplanix-flow' ); ?></p>
				<div data-zfq-lines="lines"></div>
			</section>
			<section class="zfa-card">
				<h2><?php esc_html_e( 'Packages (optional)', 'zeplanix-flow' ); ?></h2>
				<p class="zfa-meta"><?php esc_html_e( 'Let the customer choose one package, for example Basic, Comfort or Complete.', 'zeplanix-flow' ); ?></p>
				<div data-zfq-packages></div>
				<button type="button" class="zfa-btn zfa-sub" data-zfq-add-pkg><?php esc_html_e( '+ Package', 'zeplanix-flow' ); ?></button>
			</section>
			<section class="zfa-card">
				<h2><?php esc_html_e( 'Optional extras', 'zeplanix-flow' ); ?></h2>
				<p class="zfa-meta"><?php esc_html_e( 'The customer can tick these on top of the chosen package.', 'zeplanix-flow' ); ?></p>
				<div data-zfq-lines="extras"></div>
			</section>
			<section class="zfa-card">
				<h2><?php esc_html_e( 'Totals', 'zeplanix-flow' ); ?></h2>
				<div data-zfq-totals></div>
			</section>
			<section class="zfa-card zfq-internal">
				<h2><?php esc_html_e( 'Internal note', 'zeplanix-flow' ); ?></h2>
				<p class="zfa-meta"><?php esc_html_e( 'Only for your team. Never shown to the customer, never in the PDF or in emails.', 'zeplanix-flow' ); ?></p>
				<textarea name="internal_note" rows="3" maxlength="5000" class="large-text"><?php echo esc_textarea( (string) $q['internal_note'] ); ?></textarea>
			</section>
			<noscript><div class="zfa-note zfa-warn"><?php esc_html_e( 'Enable JavaScript to edit the lines of a quote.', 'zeplanix-flow' ); ?></div></noscript>
			<div class="zfq-actions">
				<button class="zfa-btn zfa-sub" name="do" value="save"><?php esc_html_e( 'Save draft', 'zeplanix-flow' ); ?></button>
				<button class="zfa-btn" name="do" value="send" data-zfq-send><?php echo esc_html( (int) $q['current_version'] ? ( $dirty ? sprintf( /* translators: %d: version */ __( 'Save and send as version %d', 'zeplanix-flow' ), (int) $q['current_version'] + 1 ) : __( 'Send again', 'zeplanix-flow' ) ) : __( 'Save and send to customer', 'zeplanix-flow' ) ); ?></button>
				<a class="zfa-btn zfa-sub" href="<?php echo esc_url( self::doc_url( $id, 0 ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Preview PDF (saved draft)', 'zeplanix-flow' ); ?></a>
			</div>
		</form>
		<aside class="zfq-side">
			<?php if ( '' !== $token ) : ?>
				<section class="zfa-card">
					<h2><?php esc_html_e( 'Customer link', 'zeplanix-flow' ); ?></h2>
					<input type="text" class="large-text" readonly value="<?php echo esc_attr( Q::url( $token ) ); ?>" onclick="this.select()">
					<p>
						<a class="zfa-btn zfa-sub" href="<?php echo esc_url( Q::url( $token ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open', 'zeplanix-flow' ); ?></a>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm(this.dataset.c)" data-c="<?php esc_attr_e( 'Make a new link? The old link stops working.', 'zeplanix-flow' ); ?>">
						<input type="hidden" name="action" value="zeplanix_flow_quote_save"><input type="hidden" name="id" value="<?php echo (int) $id; ?>"><input type="hidden" name="do" value="link">
						<?php wp_nonce_field( 'zeplanix_flow_quote_save' ); ?>
						<button class="button-link"><?php esc_html_e( 'New link', 'zeplanix-flow' ); ?></button>
					</form>
				</section>
			<?php endif; ?>
			<section class="zfa-card">
				<h2><?php esc_html_e( 'Versions', 'zeplanix-flow' ); ?></h2>
				<?php if ( ! $versions ) : ?>
					<p class="zfa-meta"><?php esc_html_e( 'Not sent yet. Sending fixes the content as version 1.', 'zeplanix-flow' ); ?></p>
				<?php endif; ?>
				<ul class="zfa-timeline">
					<?php foreach ( $versions as $v ) : ?>
						<?php $vd = Q::decision( $id, (int) $v['version'] ); ?>
						<li>
							<strong><a href="<?php echo esc_url( self::url( $id, array( 'v' => (int) $v['version'] ) ) ); ?>"><?php echo esc_html( sprintf( /* translators: %d: version */ __( 'Version %d', 'zeplanix-flow' ), (int) $v['version'] ) ); ?></a></strong>
							<?php if ( $vd ) : ?>
								<span class="zfa-pill zfq-st-<?php echo esc_attr( $vd['decision'] ); ?>"><?php echo esc_html( 'accepted' === $vd['decision'] ? __( 'Accepted', 'zeplanix-flow' ) : __( 'Declined', 'zeplanix-flow' ) ); ?></span>
							<?php elseif ( (int) $v['version'] < (int) $q['current_version'] ) : ?>
								<span class="zfa-pill"><?php esc_html_e( 'Replaced', 'zeplanix-flow' ); ?></span>
							<?php endif; ?>
							<small><?php echo esc_html( self::when( $v['sent_gmt'] ) . ' · ' . sprintf( /* translators: %s: amount */ __( 'from %s', 'zeplanix-flow' ), Q::money( (int) $v['total_cents'] ) ) ); ?> · <a href="<?php echo esc_url( self::doc_url( $id, (int) $v['version'] ) ); ?>" target="_blank" rel="noopener">PDF</a></small>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
		</aside>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ versie bekijken */

	/** Eén vaste versie, alleen lezen. */
	private static function version_view( $id, $version ) {
		$q = Q::get( $id );
		$v = $q ? Q::version( $id, $version ) : null;
		if ( ! $v ) {
			echo '<div class="zfa-empty"><h2>' . esc_html__( 'Version not found.', 'zeplanix-flow' ) . '</h2></div>';
			return;
		}
		$a   = Q::decision( $id, $version );
		$sel = array();
		if ( $a && 'accepted' === $a['decision'] ) {
			$det = json_decode( (string) $a['details'], true ) ?: array();
			$sel = array( 'option' => (string) ( $det['option'] ?? '' ), 'extras' => (array) ( $det['extras'] ?? array() ) );
		}
		?>
		<a class="zfa-back" href="<?php echo esc_url( self::url( $id ) ); ?>">← <?php echo esc_html( $q['number'] ); ?></a>
		<header class="zfa-head">
			<div>
				<p class="zfa-eyebrow"><?php echo esc_html( $q['number'] . ' · ' . sprintf( /* translators: %d: version */ __( 'version %d', 'zeplanix-flow' ), $version ) ); ?></p>
				<h1><?php echo esc_html( $v['data']['title'] ?? '' ); ?></h1>
				<p class="zfa-sub"><?php echo esc_html( sprintf( /* translators: 1: date, 2: date */ __( 'Sent %1$s · valid until %2$s', 'zeplanix-flow' ), self::when( $v['sent_gmt'] ), Q::date( $v['data']['valid_until'] ?? '' ) ) ); ?></p>
			</div>
			<a class="zfa-btn" href="<?php echo esc_url( self::doc_url( $id, $version ) ); ?>" target="_blank" rel="noopener">PDF</a>
		</header>
		<?php if ( $version < (int) $q['current_version'] ) : ?>
			<div class="zfa-note"><?php echo esc_html( sprintf( /* translators: %d: version */ __( 'This is an older version. The customer now sees version %d.', 'zeplanix-flow' ), (int) $q['current_version'] ) ); ?></div>
		<?php endif; ?>
		<?php if ( ! $v['intact'] ) : ?>
			<div class="zfa-note zfa-warn"><?php esc_html_e( 'Warning: the stored content does not match its fingerprint.', 'zeplanix-flow' ); ?></div>
		<?php endif; ?>
		<?php if ( $a ) : ?>
			<section class="zfa-card zfq-approval">
				<h2><?php echo esc_html( 'accepted' === $a['decision'] ? __( 'Approved by the customer', 'zeplanix-flow' ) : __( 'Declined by the customer', 'zeplanix-flow' ) ); ?></h2>
				<dl class="zfa-dl">
					<dt><?php esc_html_e( 'When', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( self::when( $a['created_gmt'] ) ); ?></dd>
					<?php if ( '' !== $a['signer_name'] ) : ?><dt><?php esc_html_e( 'Name', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( $a['signer_name'] ); ?></dd><?php endif; ?>
					<?php if ( 'accepted' === $a['decision'] ) : ?>
						<dt><?php esc_html_e( 'Total incl. VAT', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( Q::money( (int) $a['total_cents'] ) ); ?></dd>
					<?php else : ?>
						<dt><?php esc_html_e( 'Reason', 'zeplanix-flow' ); ?></dt><dd><?php echo esc_html( (string) $a['comment'] ); ?></dd>
					<?php endif; ?>
					<dt><?php esc_html_e( 'Device', 'zeplanix-flow' ); ?></dt><dd><small><?php echo esc_html( $a['user_agent'] ); ?></small></dd>
				</dl>
				<?php if ( 'accepted' === $a['decision'] && 0 === strpos( (string) $a['signature'], '<svg' ) ) : ?>
					<img class="zfq-sigimg" alt="<?php esc_attr_e( 'Signature', 'zeplanix-flow' ); ?>" src="data:image/svg+xml;base64,<?php echo esc_attr( base64_encode( (string) $a['signature'] ) ); ?>">
				<?php endif; ?>
			</section>
		<?php endif; ?>
		<div class="zfa-card"><div class="zf zfq">
			<?php echo QuotePage::content_html( $v['data'], false, $sel ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- opgebouwd met esc_* ?>
			<?php
			if ( $sel ) {
				$calc = Q::compute( $v['data'], $sel['option'], $sel['extras'] );
				if ( ! is_wp_error( $calc ) ) {
					echo '<div class="zfq-total">' . QuotePage::totals_html( $calc['totals'] ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- opgebouwd met esc_*
				}
			}
			?>
		</div></div>
		<p class="zfa-meta">SHA-256: <code><?php echo esc_html( $v['sha256'] ); ?></code></p>
		<?php
	}

	/* ------------------------------------------------------------------ dossierdetail */

	/**
	 * Blok "Offertes" in het dossierdetail. Planners: alles + "Nieuwe offerte"; medewerkers: alleen lezen.
	 *
	 * @param array $d Dossier.
	 */
	public static function dossier_card( array $d ) {
		$plan = Access::can_plan();
		$all  = Q::for_dossier( (int) $d['id'] );
		if ( ! $plan ) {
			$all = array_values( array_filter( $all, static function ( $q ) { return (int) $q['current_version'] > 0; } ) );
			if ( ! $all ) {
				return;
			}
		}
		?>
		<section class="zfa-card zfq-card">
			<h2><?php esc_html_e( 'Quotes', 'zeplanix-flow' ); ?></h2>
			<?php if ( ! $all ) : ?>
				<p class="zfa-meta"><?php esc_html_e( 'No quote yet.', 'zeplanix-flow' ); ?></p>
			<?php endif; ?>
			<ul class="zfa-timeline">
				<?php foreach ( $all as $q ) : ?>
					<li>
						<strong>
							<?php if ( $plan ) : ?><a href="<?php echo esc_url( self::url( (int) $q['id'] ) ); ?>"><?php echo esc_html( $q['number'] ); ?></a><?php else : ?><?php echo esc_html( $q['number'] ); ?><?php endif; ?>
							<?php echo self::pill( $q ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pill() ontsnapt zelf met esc_* ?>
						</strong>
						<small>
							<?php echo esc_html( $q['title'] ); ?>
							<?php if ( (int) $q['current_version'] ) : ?>
								· <?php echo esc_html( sprintf( /* translators: %d: version */ __( 'version %d', 'zeplanix-flow' ), (int) $q['current_version'] ) ); ?>
								· <a href="<?php echo esc_url( self::doc_url( (int) $q['id'], (int) $q['current_version'] ) ); ?>" target="_blank" rel="noopener">PDF</a>
							<?php endif; ?>
						</small>
						<?php if ( $plan && 'accepted' === $q['status'] ) : ?>
							<a class="zfa-btn zfa-sub zfq-plan" href="<?php echo esc_url( Q::plan_url( $q ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Plan appointment', 'zeplanix-flow' ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $plan ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="zeplanix_flow_quote_new">
					<input type="hidden" name="dossier" value="<?php echo (int) $d['id']; ?>">
					<?php wp_nonce_field( 'zeplanix_flow_quote_new' ); ?>
					<button class="zfa-btn"><?php esc_html_e( 'New quote', 'zeplanix-flow' ); ?></button>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	/* ------------------------------------------------------------------ acties */

	/** Nieuwe offerte → editor. */
	public static function action_new() {
		$p   = self::guard( 'zeplanix_flow_quote_new' );
		$res = Q::create( absint( $p['dossier'] ?? 0 ) );
		if ( is_wp_error( $res ) ) {
			self::back( array( 'zfe' => $res->get_error_message() ) );
		}
		self::back( array( 'quote' => (int) $res ) );
	}

	/** Bewaren, versturen of nieuwe klantlink. */
	public static function action_save() {
		$p  = self::guard( 'zeplanix_flow_quote_save' );
		$id = absint( $p['id'] ?? 0 );
		$q  = Q::get( $id );
		if ( ! $q ) {
			self::back( array() );
		}
		$do = sanitize_key( $p['do'] ?? 'save' );
		if ( 'link' === $do ) {
			Q::new_token( $id );
			self::back( array( 'quote' => $id, 'zfm' => 'link' ) );
		}
		$json = json_decode( (string) ( $p['draft_json'] ?? '' ), true );
		if ( ! is_array( $json ) ) { // Zonder script geen regels: niets overschrijven.
			self::back( array( 'quote' => $id, 'zfe' => __( 'The lines could not be read. Nothing was changed. Reload the page and try again.', 'zeplanix-flow' ) ) );
		}
		$draft = array(
			'title'       => $p['title'] ?? '',
			'intro'       => $p['intro'] ?? '',
			'valid_until' => $p['valid_until'] ?? '',
			'lines'       => $json['lines'] ?? array(),
			'packages'    => $json['packages'] ?? array(),
			'extras'      => $json['extras'] ?? array(),
		);
		$res = Q::save_draft( $id, $draft, (string) ( $p['internal_note'] ?? '' ), isset( $p['remind_after_days'] ) ? absint( $p['remind_after_days'] ) : null );
		if ( is_wp_error( $res ) ) {
			self::back( array( 'quote' => $id, 'zfe' => $res->get_error_message() ) );
		}
		if ( Access::can_see_costs() ) { // C5: interne kostprijzen apart van het ontwerp (nooit in een versie).
			Q::save_costs( $id, $json );
		}
		if ( 'send' !== $do ) {
			self::back( array( 'quote' => $id, 'zfm' => 'saved' ) );
		}
		$sent = Q::send( $id );
		if ( is_wp_error( $sent ) ) {
			self::back( array( 'quote' => $id, 'zfe' => $sent->get_error_message() ) );
		}
		$msg = 'resent';
		if ( $sent['new'] ) {
			$msg = in_array( $sent['mail'], array( 'sent', 'duplicate' ), true ) ? 'sent' : ( 'invalid' === $sent['mail'] ? 'nomail' : 'mailfail' );
		}
		self::back( array( 'quote' => $id, 'zfm' => $msg ) );
	}

	/** Pdf in het beheer (nonce + recht; medewerkers alleen eigen dossier en geen ontwerp). */
	public static function action_doc() {
		// Eerst de nonce, dan pas een veld lezen (WordPress.org, LL 333); rechten per offerte hieronder.
		check_admin_referer( 'zeplanix_flow_quote_doc' );
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		$v  = isset( $_GET['v'] ) ? absint( wp_unslash( $_GET['v'] ) ) : 0;
		$q = Q::get( $id );
		if ( ! $q || ! ( Access::can_plan() || ( $v > 0 && Access::can_see_dossier( (int) $q['dossier_id'] ) ) ) ) {
			wp_die( esc_html__( 'You are not allowed to view this file.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$bytes = 0 === $v ? Q::pdf( $id, 0 ) : Q::document_bytes( $id, $v );
		if ( is_wp_error( $bytes ) ) {
			wp_die( esc_html( $bytes->get_error_message() ), '', array( 'response' => 404 ) );
		}
		Q::stream_pdf( $bytes, $q['number'] . ( $v ? '-v' . $v : '-draft' ) . '.pdf' );
	}
}
