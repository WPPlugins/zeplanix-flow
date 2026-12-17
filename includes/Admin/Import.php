<?php
/**
 * Beheer (C4, 0.15.0-b6): "Aan de slag". Wat staat er al klaar (bedrijf, diensten, team, klanten, betalen, klantomgeving,
 * werkplek) en klanten importeren uit csv of Excel: bestand kiezen → kolommen koppelen → voorbeeld → importeren →
 * resultaat (ongedaan te maken). Alleen de eigenaar; rechten ook in de domeinlaag (Domain\Import::can).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Admin;

use Zeplanix\Flow\Core\Req;
use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Util;
use Zeplanix\Flow\Domain\Catalog;
use Zeplanix\Flow\Domain\Import as I;
use Zeplanix\Flow\Domain\Staff;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Ingebruikname en import.
 */
final class Import {

	const PAGE = 'zeplanix-flow-start';

	/** Rijen in het voorbeeld (alle rijen die niet "nieuw" zijn, worden hoe dan ook getoond tot deze grens). */
	const SHOW = 300;

	/** Haken. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_zeplanix_flow_import', array( __CLASS__, 'action' ) );
		add_action( 'admin_post_zeplanix_flow_import_template', array( __CLASS__, 'template' ) );
	}

	/** Submenu. */
	public static function menu() {
		add_submenu_page( Dossiers::PAGE, __( 'Get started', 'zeplanix-flow' ), __( 'Get started', 'zeplanix-flow' ), Access::OWNER, self::PAGE, array( __CLASS__, 'page' ) );
	}

	/** Url van de pagina (of van één import). */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), Req::nav( admin_url( 'admin.php' ) ) );
	}

	/** Kolomnamen van het voorbeeldbestand (de raadfunctie herkent ze in elke taal van Flow). */
	public static function template_header() {
		return array(
			__( 'First name', 'zeplanix-flow' ),
			__( 'Last name', 'zeplanix-flow' ),
			__( 'Company', 'zeplanix-flow' ),
			__( 'VAT number', 'zeplanix-flow' ),
			__( 'Email', 'zeplanix-flow' ),
			__( 'Phone', 'zeplanix-flow' ),
			_x( 'Mobile', 'import column', 'zeplanix-flow' ),
			_x( 'Street', 'import column', 'zeplanix-flow' ),
			__( 'House number', 'zeplanix-flow' ),
			__( 'Box', 'zeplanix-flow' ),
			__( 'Postcode', 'zeplanix-flow' ),
			__( 'City', 'zeplanix-flow' ),
			__( 'Country', 'zeplanix-flow' ),
			__( 'Language', 'zeplanix-flow' ),
			__( 'Note', 'zeplanix-flow' ),
			__( 'Labels', 'zeplanix-flow' ),
		);
	}

	/** Voorbeeldbestand (csv met ; en BOM, zoals Excel het in België en Nederland opent). */
	public static function template() {
		check_admin_referer( 'zeplanix_flow_import_template' );
		if ( ! I::can() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$rows = array(
			self::template_header(),
			array( 'Jan', 'Janssens', '', '', 'jan.janssens@example.com', '014 12 34 56', '0470 12 34 56', 'Kerkstraat', '1', '', '2000', 'Antwerpen', 'BE', 'nl', __( 'Boiler in the basement', 'zeplanix-flow' ), __( 'maintenance', 'zeplanix-flow' ) ),
			array( '', '', 'Bakkerij Voorbeeld', 'BE0123456789', 'info@example.com', '+32 3 123 45 67', '', 'Marktplein 5', '', 'A', '2800', 'Mechelen', 'BE', 'nl', '', '' ),
		);
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="zeplanix-flow-klanten-voorbeeld.csv"' );
		$out = fopen( 'php://output', 'w' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- stroom in het geheugen (php://temp/php://output), geen bestand op schijf
		fwrite( $out, "\xEF\xBB\xBF" );
		foreach ( $rows as $r ) {
			fputcsv( $out, $r, ';', '"', '' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stroom in het geheugen (php://temp/php://output), geen bestand op schijf
		fclose( $out );
		exit;
	}

	/**
	 * Wat staat er al klaar. Afgeleid uit de gegevens, niets apart bewaard.
	 *
	 * @return array[] key, label, help, done, url
	 */
	public static function steps() {
		global $wpdb;
		$s     = static function ( $k ) {
			return Util::setting( $k );
		};
		$set   = Settings::PAGE;
		$steps = array(
			array(
				'key'   => 'company',
				'label' => __( 'Your business name and the address for new requests', 'zeplanix-flow' ),
				'done'  => '' !== trim( (string) $s( 'company' ) ) && (bool) is_email( (string) $s( 'notify_email' ) ),
				'url'   => self::admin( $set ),
			),
			array(
				'key'   => 'services',
				'label' => __( 'Your services, with price and duration', 'zeplanix-flow' ),
				'done'  => (bool) Catalog::all(),
				'url'   => self::admin( Booking::SERVICES ),
			),
			array(
				'key'   => 'team',
				'label' => __( 'Your team and their working hours', 'zeplanix-flow' ),
				'done'  => (bool) Staff::all(),
				'url'   => self::admin( Booking::TEAM ),
			),
			array(
				'key'   => 'customers',
				'label' => __( 'Your existing customers (import a file)', 'zeplanix-flow' ),
				'done'  => (bool) $wpdb->get_var( 'SELECT 1 FROM ' . Db::t( 'contacts' ) . " WHERE first_name <> '' OR company <> '' OR email <> '' LIMIT 1" ),
				'url'   => '#zf-import',
			),
			array(
				'key'   => 'payments',
				'label' => __( 'Your bank account for payment requests (IBAN)', 'zeplanix-flow' ),
				'done'  => '' !== trim( (string) $s( 'bank_iban' ) ),
				'url'   => self::admin( $set ) . '#zf-payments',
			),
			array(
				'key'   => 'clientapp',
				'label' => __( 'Phone or email for the Call and Email buttons on the customer page', 'zeplanix-flow' ),
				'done'  => '' !== (string) $s( 'client_phone' ) || '' !== (string) $s( 'client_email' ),
				'url'   => self::admin( $set ) . '#zf-clientapp',
			),
		);
		if ( \Zeplanix\Flow\Plugin::pro() ) {
			$steps[] = array(
				'key'   => 'workspace',
				'label' => __( 'The workspace on the phone for your team', 'zeplanix-flow' ),
				'done'  => (bool) $s( 'ws_on' ),
				'url'   => self::admin( $set ) . '#zf-workspace',
			);
		}
		return $steps;
	}

	/** Beheer-url van een Flow-scherm. */
	private static function admin( $page ) {
		return add_query_arg( 'page', $page, admin_url( 'admin.php' ) );
	}

	/** Pagina. */
	public static function page() {
		if ( ! I::can() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$id  = Req::int( 'import' );
		$imp = $id ? I::get( $id ) : null;
		echo '<div class="wrap zfa zfa-start">';
		echo '<header class="zfa-head"><h1>' . esc_html( $imp ? __( 'Import customers', 'zeplanix-flow' ) : __( 'Get started', 'zeplanix-flow' ) ) . '</h1></header>';
		self::notice();
		if ( $id && ! $imp ) {
			echo '<div class="zfa-note zfa-warn" role="alert">' . esc_html__( 'This import is no longer available.', 'zeplanix-flow' ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back', 'zeplanix-flow' ) . '</a></div>';
		} elseif ( $imp ) {
			self::show( $imp );
		} else {
			self::index();
		}
		echo '</div>';
	}

	/** Meldingen na een handeling. */
	private static function notice() {
		$msg = Req::key( 'zfm', '' );
		$err = Req::arg( 'zfe', '' );
		$map = array(
			'uploaded'  => __( 'File read. Check which column holds what, then look at the preview.', 'zeplanix-flow' ),
			'mapped'    => __( 'Preview ready. Nothing has been saved yet.', 'zeplanix-flow' ),
			'imported'  => __( 'Import finished.', 'zeplanix-flow' ),
			'cancelled' => __( 'Import cancelled. The contents of the file have been deleted.', 'zeplanix-flow' ),
			'undone'    => __( 'Import undone.', 'zeplanix-flow' ),
		);
		if ( isset( $map[ $msg ] ) ) {
			echo '<div class="zfa-note zfa-ok" role="status">' . esc_html( $map[ $msg ] ) . '</div>';
		}
		if ( '' !== $err ) {
			echo '<div class="zfa-note zfa-warn" role="alert">' . esc_html( $err ) . '</div>';
		}
	}

	/** Overzicht: wat staat klaar, bestand kiezen, vorige imports. */
	private static function index() {
		$steps = self::steps();
		$done  = count( array_filter( wp_list_pluck( $steps, 'done' ) ) );
		$post  = admin_url( 'admin-post.php' );
		?>
		<section class="zfa-card" id="zf-start" data-zf-steps="<?php echo (int) $done . '/' . count( $steps ); ?>">
			<h2><?php esc_html_e( 'What is ready', 'zeplanix-flow' ); ?></h2>
			<p class="zfa-meta">
				<?php
				echo esc_html(
					$done === count( $steps )
						? __( 'Everything is ready. You can change each part later.', 'zeplanix-flow' )
						/* translators: 1: steps done, 2: total steps */
						: sprintf( __( '%1$d of %2$d ready. Do the rest in any order.', 'zeplanix-flow' ), $done, count( $steps ) )
				);
				?>
			</p>
			<ol class="zfa-steps">
				<?php foreach ( $steps as $st ) : ?>
					<li class="<?php echo $st['done'] ? 'is-done' : 'is-open'; ?>" data-zf-step="<?php echo esc_attr( $st['key'] ); ?>">
						<span class="zfa-stepmark" aria-hidden="true"><?php echo $st['done'] ? '✓' : ''; ?></span>
						<a href="<?php echo esc_url( $st['url'] ); ?>"><?php echo esc_html( $st['label'] ); ?></a>
						<span class="screen-reader-text"><?php echo esc_html( $st['done'] ? __( 'ready', 'zeplanix-flow' ) : __( 'still to do', 'zeplanix-flow' ) ); ?></span>
					</li>
				<?php endforeach; ?>
			</ol>
		</section>

		<section class="zfa-card" id="zf-import">
			<h2><?php esc_html_e( 'Import customers', 'zeplanix-flow' ); ?></h2>
			<p class="zfa-meta"><?php esc_html_e( 'From a CSV or Excel file (.xlsx), for example an export from your old program or your own list. The first row holds the column names. You link the columns yourself and see a preview before anything is saved.', 'zeplanix-flow' ); ?></p>
			<p class="zfa-meta"><?php esc_html_e( 'Nothing is overwritten: a customer who is already in Flow (same email or phone, or same name and postcode) stays as it is. You can undo an import as long as the new customers have not been used.', 'zeplanix-flow' ); ?></p>
			<form method="post" action="<?php echo esc_url( $post ); ?>" enctype="multipart/form-data" class="zfa-form" data-zf-upload>
				<input type="hidden" name="action" value="zeplanix_flow_import">
				<input type="hidden" name="do" value="upload">
				<input type="hidden" name="k" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'zeplanix_flow_import' ); ?>
				<label class="zfa-field"><span><?php esc_html_e( 'File (CSV or .xlsx, at most 5 MB and 5000 customers)', 'zeplanix-flow' ); ?></span>
					<input type="file" name="file" accept=".csv,.txt,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></label>
				<button class="zfa-btn"><?php esc_html_e( 'Read the file', 'zeplanix-flow' ); ?></button>
			</form>
			<p class="zfa-meta"><a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'action', 'zeplanix_flow_import_template', $post ), 'zeplanix_flow_import_template' ) ); ?>" class="zfa-link" data-zf-repeat="1" data-zf-template><?php esc_html_e( 'Download an example file (CSV)', 'zeplanix-flow' ); ?></a></p>
		</section>
		<?php
		$recent = I::recent( 10 );
		if ( ! $recent ) {
			return;
		}
		$st = self::statuses();
		?>
		<section class="zfa-card zfa-imp-card" id="zf-imports">
			<h2><?php esc_html_e( 'Earlier imports', 'zeplanix-flow' ); ?></h2>
			<table class="zfa-table">
				<thead><tr><th><?php echo esc_html_x( 'File', 'uploaded import file', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Date', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Status', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'New customers', 'zeplanix-flow' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $recent as $r ) : ?>
						<?php $c = $r['counts'] ? (array) json_decode( (string) $r['counts'], true ) : array(); ?>
						<tr data-zf-import="<?php echo (int) $r['id']; ?>">
							<td><a class="zfa-num" href="<?php echo esc_url( self::url( array( 'import' => (int) $r['id'] ) ) ); ?>"><?php echo esc_html( (string) $r['file_name'] ); ?></a></td>
							<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $r['created_gmt'] . ' UTC' ) ) ); ?></td>
							<td><span class="zfa-pill zfa-imp-<?php echo esc_attr( $r['status'] ); ?>"><?php echo esc_html( $st[ $r['status'] ] ?? $r['status'] ); ?></span></td>
							<td><?php echo in_array( $r['status'], array( 'done', 'undone' ), true ) ? (int) ( $c['created'] ?? 0 ) : '–'; ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</section>
		<?php
	}

	/** Toestand van een import, voor mensen. */
	private static function statuses() {
		return array(
			'mapping'   => __( 'Link columns', 'zeplanix-flow' ),
			'preview'   => __( 'Preview', 'zeplanix-flow' ),
			'running'   => __( 'Busy', 'zeplanix-flow' ),
			'done'      => __( 'Imported', 'zeplanix-flow' ),
			'undone'    => __( 'Undone', 'zeplanix-flow' ),
			'cancelled' => __( 'Cancelled', 'zeplanix-flow' ),
			'expired'   => __( 'Expired', 'zeplanix-flow' ),
		);
	}

	/** Handtekening van koppeling en keuzes: het voorbeeld dat je bevestigt, is het voorbeeld dat geïmporteerd wordt. */
	public static function sig( array $imp ) {
		return substr( hash( 'sha256', wp_json_encode( array( (int) $imp['id'], $imp['map'], $imp['opts'] ) ) ), 0, 16 );
	}

	/** Verborgen velden van een formulier voor één import. */
	private static function form( $do, array $imp ) {
		echo '<input type="hidden" name="action" value="zeplanix_flow_import"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="id" value="' . (int) $imp['id'] . '">';
		wp_nonce_field( 'zeplanix_flow_import' );
	}

	/** Eén import, volgens zijn toestand. */
	private static function show( array $imp ) {
		$st = self::statuses();
		echo '<p class="zfa-meta zfa-imp-file" data-zf-imp-status="' . esc_attr( $imp['status'] ) . '">' . esc_html( (string) $imp['file_name'] ) . ' · <span class="zfa-pill zfa-imp-' . esc_attr( $imp['status'] ) . '">' . esc_html( $st[ $imp['status'] ] ?? $imp['status'] ) . '</span> · <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to Get started', 'zeplanix-flow' ) . '</a></p>';
		switch ( $imp['status'] ) {
			case 'mapping':
			case 'preview':
				self::mapping( $imp );
				if ( 'preview' === $imp['status'] ) {
					self::preview( $imp );
				}
				break;
			case 'running':
				self::running( $imp );
				break;
			case 'done':
			case 'undone':
				self::result( $imp );
				break;
			default:
				echo '<div class="zfa-note" role="status">' . esc_html__( 'This import was stopped. The contents of the file have been deleted. Choose the file again to start over.', 'zeplanix-flow' ) . '</div>';
		}
	}

	/** Kolommen koppelen. */
	private static function mapping( array $imp ) {
		$t      = (array) $imp['table'];
		$fields = I::fields();
		$post   = admin_url( 'admin-post.php' );
		$label  = 'mapping' === $imp['status'] && '' === $imp['opts']['label']
			/* translators: %s: date */
			? sprintf( __( 'Import %s', 'zeplanix-flow' ), wp_date( 'Y-m-d' ) )
			: (string) $imp['opts']['label'];
		?>
		<section class="zfa-card zfa-imp-card" id="zf-map">
			<h2><?php esc_html_e( '1. Which column holds what?', 'zeplanix-flow' ); ?></h2>
			<p class="zfa-meta">
				<?php
				/* translators: %d: number of rows */
				echo esc_html( sprintf( _n( '%d customer row found. Flow guessed the columns from their names; check them and change what is wrong.', '%d customer rows found. Flow guessed the columns from their names; check them and change what is wrong.', (int) $imp['rows_total'], 'zeplanix-flow' ), (int) $imp['rows_total'] ) );
				?>
			</p>
			<form method="post" action="<?php echo esc_url( $post ); ?>" class="zfa-form">
				<?php self::form( 'map', $imp ); ?>
				<table class="zfa-table zfa-imp-map">
					<thead><tr><th><?php esc_html_e( 'Column in your file', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Examples', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Put in Flow as', 'zeplanix-flow' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( (array) $t['header'] as $i => $h ) : ?>
							<?php
							$ex = array();
							foreach ( (array) $t['rows'] as $r ) {
								if ( '' !== (string) ( $r[1][ $i ] ?? '' ) ) {
									$ex[] = (string) $r[1][ $i ];
								}
								if ( count( $ex ) >= 3 ) {
									break;
								}
							}
							?>
							<tr data-zf-col="<?php echo (int) $i; ?>">
								<td><strong><?php echo esc_html( '' !== (string) $h ? (string) $h : sprintf( /* translators: %d: column number */ __( 'Column %d', 'zeplanix-flow' ), $i + 1 ) ); ?></strong></td>
								<td class="zfa-imp-ex"><?php echo esc_html( implode( ' · ', array_map( static function ( $x ) { return \Zeplanix\Flow\Core\Str::sub( $x, 0, 40 ); }, $ex ) ) ); ?></td>
								<td>
									<select name="map[<?php echo (int) $i; ?>]" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: column name */ __( 'Field for column %s', 'zeplanix-flow' ), (string) $h ) ); ?>">
										<option value=""><?php esc_html_e( '– do not import –', 'zeplanix-flow' ); ?></option>
										<?php foreach ( $fields as $k => $l ) : ?>
											<option value="<?php echo esc_attr( $k ); ?>" <?php selected( (string) ( $imp['map'][ $i ] ?? '' ), $k ); ?>><?php echo esc_html( $l ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<label class="zfa-field"><span><?php esc_html_e( 'Label for all new customers (optional; handy to find them later)', 'zeplanix-flow' ); ?></span>
					<input type="text" name="label" maxlength="40" value="<?php echo esc_attr( $label ); ?>"></label>
				<label class="zfa-check"><input type="checkbox" name="maybe" value="1" <?php checked( (bool) $imp['opts']['maybe'] ); ?>> <?php esc_html_e( 'Also add possible duplicates (same name and postcode as an existing customer, but a different or no email and phone)', 'zeplanix-flow' ); ?></label>
				<div class="zfa-pr-do">
					<button class="zfa-btn"><?php echo esc_html( 'preview' === $imp['status'] ? __( 'Update the preview', 'zeplanix-flow' ) : __( 'Show the preview', 'zeplanix-flow' ) ); ?></button>
				</div>
			</form>
			<form method="post" action="<?php echo esc_url( $post ); ?>" class="zfa-inline"><?php self::form( 'cancel', $imp ); ?><button class="zfa-link"><?php esc_html_e( 'Cancel this import', 'zeplanix-flow' ); ?></button></form>
		</section>
		<?php
	}

	/** Voorbeeld: wat gebeurt er met elke rij. */
	private static function preview( array $imp ) {
		$a = I::analyse( (int) $imp['id'] );
		if ( is_wp_error( $a ) ) {
			echo '<div class="zfa-note zfa-warn" role="alert">' . esc_html( $a->get_error_message() ) . '</div>';
			return;
		}
		$rs   = I::row_statuses();
		$post = admin_url( 'admin-post.php' );
		$show = array();
		foreach ( $a['rows'] as $r ) {
			if ( count( $show ) >= self::SHOW ) {
				break;
			}
			if ( 'new' !== $r['status'] || count( $show ) < 50 ) {
				$show[] = $r;
			}
		}
		$who = array();
		global $wpdb;
		$ids = array_unique( array_filter( array_map( static function ( $r ) { return in_array( $r['status'], array( 'exists', 'maybe' ), true ) ? (int) $r['match'] : 0; }, $show ) ) );
		if ( $ids ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- gehele getallen
			foreach ( (array) $wpdb->get_results( 'SELECT id, first_name, last_name, company, email FROM ' . Db::t( 'contacts' ) . ' WHERE id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')', ARRAY_A ) as $c ) {
				$who[ (int) $c['id'] ] = trim( trim( $c['first_name'] . ' ' . $c['last_name'] ) . ( '' !== $c['company'] ? ' · ' . $c['company'] : '' ) . ( '' !== $c['email'] ? ' · ' . $c['email'] : '' ), ' ·' );
			}
		}
		$how = array(
			'email' => __( 'same email', 'zeplanix-flow' ),
			'phone' => __( 'same phone', 'zeplanix-flow' ),
		);
		?>
		<section class="zfa-card zfa-imp-card" id="zf-preview" data-zf-add="<?php echo (int) $a['add']; ?>">
			<h2><?php esc_html_e( '2. Preview', 'zeplanix-flow' ); ?></h2>
			<ul class="zfa-imp-counts">
				<?php foreach ( $a['counts'] as $k => $n ) : ?>
					<?php if ( $n ) : ?>
						<li data-zf-count="<?php echo esc_attr( $k ); ?>"><span class="zfa-pill zfa-row-<?php echo esc_attr( $k ); ?>"><?php echo (int) $n; ?></span> <?php echo esc_html( $rs[ $k ] ); ?></li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
			<?php if ( count( $a['rows'] ) > count( $show ) ) : ?>
				<p class="zfa-meta">
					<?php
					/* translators: 1: rows shown, 2: total rows */
					echo esc_html( sprintf( __( 'Showing %1$d of %2$d rows: all rows that will not be added and the first new customers.', 'zeplanix-flow' ), count( $show ), count( $a['rows'] ) ) );
					?>
				</p>
			<?php endif; ?>
			<table class="zfa-table zfa-imp-prev">
				<thead><tr><th><?php esc_html_e( 'Row', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'What happens', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Customer', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Contact', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Address', 'zeplanix-flow' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $show as $r ) : ?>
						<?php
						$v     = $r['v'];
						$st    = $r['status'];
						$adds  = 'new' === $st || ( 'maybe' === $st && $imp['opts']['maybe'] );
						?>
						<tr data-zf-row="<?php echo (int) $r['no']; ?>" data-zf-status="<?php echo esc_attr( $st ); ?>">
							<td><?php echo (int) $r['no']; ?></td>
							<td>
								<span class="zfa-pill zfa-row-<?php echo esc_attr( $st ); ?>"><?php echo esc_html( 'maybe' === $st && $adds ? __( 'Possible duplicate: added anyway', 'zeplanix-flow' ) : $rs[ $st ] ); ?></span>
								<?php if ( in_array( $st, array( 'exists', 'maybe' ), true ) && isset( $who[ (int) $r['match'] ] ) ) : ?>
									<small><?php echo esc_html( ( 'maybe' === $st ? __( 'existing customer', 'zeplanix-flow' ) : $how[ $r['how'] ] ) . ': ' . $who[ (int) $r['match'] ] ); ?></small>
								<?php elseif ( 'dup_file' === $st ) : ?>
									<small>
										<?php
										/* translators: %d: row number */
										echo esc_html( sprintf( __( 'see row %d', 'zeplanix-flow' ), (int) $r['match'] ) );
										?>
									</small>
								<?php endif; ?>
								<?php foreach ( $v['warnings'] as $w ) : ?>
									<small class="zfa-imp-warn"><?php echo esc_html( 'email' === $w ? __( 'Email not valid: kept in the note', 'zeplanix-flow' ) : __( 'Phone too short: kept in the note', 'zeplanix-flow' ) ); ?></small>
								<?php endforeach; ?>
							</td>
							<td><?php echo esc_html( trim( $v['first_name'] . ' ' . $v['last_name'] ) ); ?><?php if ( '' !== $v['company'] ) : ?><small><?php echo esc_html( $v['company'] . ( '' !== $v['vat'] ? ' · ' . $v['vat'] : '' ) ); ?></small><?php endif; ?><?php if ( $v['labels'] ) : ?><small><?php echo esc_html( implode( ', ', $v['labels'] ) ); ?></small><?php endif; ?></td>
							<td><?php echo esc_html( $v['email'] ); ?><?php if ( '' !== $v['phone'] ) : ?><small><?php echo esc_html( $v['phone'] ); ?></small><?php endif; ?></td>
							<td><?php echo esc_html( trim( $v['street'] . ', ' . $v['postcode'] . ' ' . $v['city'], ', ' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $a['add'] > 0 ) : ?>
				<form method="post" action="<?php echo esc_url( $post ); ?>" class="zfa-form zfa-imp-go">
					<?php self::form( 'run', $imp ); ?>
					<input type="hidden" name="sig" value="<?php echo esc_attr( self::sig( $imp ) ); ?>">
					<p class="zfa-meta"><?php esc_html_e( 'Existing customers are not changed. No emails are sent.', 'zeplanix-flow' ); ?></p>
					<button class="zfa-btn">
						<?php
						/* translators: %d: number of customers */
						echo esc_html( sprintf( _n( 'Import %d customer', 'Import %d customers', (int) $a['add'], 'zeplanix-flow' ), (int) $a['add'] ) );
						?>
					</button>
				</form>
			<?php else : ?>
				<p class="zfa-note zfa-warn"><?php esc_html_e( 'There is nothing new to import in this file.', 'zeplanix-flow' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	/** Bezig (een vorige oproep stopte na zijn tijdsbudget): verder gaan, vanzelf of met de knop. */
	private static function running( array $imp ) {
		$c = I::counts( (int) $imp['id'] );
		$n = array_sum( $c ) - (int) ( $c['claim'] ?? 0 );
		?>
		<section class="zfa-card" id="zf-running">
			<h2><?php esc_html_e( 'Importing…', 'zeplanix-flow' ); ?></h2>
			<p>
				<?php
				/* translators: 1: rows done, 2: total rows */
				echo esc_html( sprintf( __( '%1$d of %2$d rows done.', 'zeplanix-flow' ), $n, (int) $imp['rows_total'] ) );
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="zf-imp-next" data-zf-autonext="800">
				<?php self::form( 'run', $imp ); ?>
				<input type="hidden" name="sig" value="<?php echo esc_attr( self::sig( $imp ) ); ?>">
				<button class="zfa-btn"><?php esc_html_e( 'Continue importing', 'zeplanix-flow' ); ?></button>
			</form>
		</section>
		<?php
	}

	/** Resultaat van een afgewerkte (of ongedane) import. */
	private static function result( array $imp ) {
		$c     = I::counts( (int) $imp['id'] );
		$rows  = I::rows( (int) $imp['id'] );
		$names = array(
			'created'  => __( 'New customer added', 'zeplanix-flow' ),
			'exists'   => __( 'Already a customer: not changed', 'zeplanix-flow' ),
			'maybe'    => __( 'Possible duplicate: not added', 'zeplanix-flow' ),
			'dup_file' => __( 'Twice in the file: only the first row counts', 'zeplanix-flow' ),
			'invalid'  => __( 'No name or company: skipped', 'zeplanix-flow' ),
			'undone'   => __( 'Added, then removed again (undone)', 'zeplanix-flow' ),
		);
		$kept = 'undone' === $imp['status'] ? (int) ( $c['created'] ?? 0 ) : 0;
		?>
		<section class="zfa-card zfa-imp-card" id="zf-result">
			<h2><?php esc_html_e( 'Result', 'zeplanix-flow' ); ?></h2>
			<p class="zfa-meta">
				<?php
				echo esc_html(
					'undone' === $imp['status']
						/* translators: %s: date and time */
						? sprintf( __( 'Undone on %s.', 'zeplanix-flow' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( (string) $imp['undone_gmt'] . ' UTC' ) ) )
						/* translators: %s: date and time */
						: sprintf( __( 'Imported on %s.', 'zeplanix-flow' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( (string) $imp['done_gmt'] . ' UTC' ) ) )
				);
				?>
			</p>
			<ul class="zfa-imp-counts">
				<?php foreach ( $names as $k => $l ) : ?>
					<?php if ( ! empty( $c[ $k ] ) ) : ?>
						<li data-zf-count="<?php echo esc_attr( $k ); ?>"><span class="zfa-pill zfa-row-<?php echo esc_attr( $k ); ?>"><?php echo (int) $c[ $k ]; ?></span> <?php echo esc_html( $l ); ?></li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
			<?php if ( $kept ) : ?>
				<p class="zfa-note zfa-warn" data-zf-kept="<?php echo (int) $kept; ?>">
					<?php
					/* translators: %d: number of customers */
					echo esc_html( sprintf( _n( '%d new customer was kept because it is already in use (file, maintenance, service card, note) or was changed.', '%d new customers were kept because they are already in use (file, maintenance, service card, note) or were changed.', $kept, 'zeplanix-flow' ), $kept ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( 'done' === $imp['status'] && ! empty( $c['created'] ) ) : ?>
				<p class="zfa-meta" data-zf-where="customers"><?php esc_html_e( 'You find the new customers under Customers, and Flow recognises them when they ask for a quote or book online.', 'zeplanix-flow' ); ?> <a class="zfa-link" href="<?php echo esc_url( Customers::list_url() ); ?>"><?php esc_html_e( 'Show the customers', 'zeplanix-flow' ); ?></a></p>
			<?php endif; ?>
			<table class="zfa-table zfa-imp-res">
				<thead><tr><th><?php esc_html_e( 'Row', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'What happened', 'zeplanix-flow' ); ?></th><th><?php esc_html_e( 'Customer', 'zeplanix-flow' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $rows as $r ) : ?>
						<tr data-zf-row="<?php echo (int) $r['row_no']; ?>" data-zf-action="<?php echo esc_attr( $r['action'] ); ?>">
							<td><?php echo (int) $r['row_no']; ?></td>
							<td><span class="zfa-pill zfa-row-<?php echo esc_attr( $r['action'] ); ?>"><?php echo esc_html( $names[ $r['action'] ] ?? $r['action'] ); ?></span></td>
							<td><?php echo esc_html( trim( trim( (string) $r['first_name'] . ' ' . (string) $r['last_name'] ) . ( '' !== (string) $r['company'] ? ' · ' . $r['company'] : '' ), ' ·' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( ! empty( $c['created'] ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="zfa-inline">
					<?php self::form( 'undo', $imp ); ?>
					<button class="zfa-btn zfa-sub" onclick="return confirm(this.dataset.q)" data-q="<?php esc_attr_e( 'Remove the customers this import added? Customers that are already in use are kept. Existing customers were never changed.', 'zeplanix-flow' ); ?>"><?php echo esc_html( 'undone' === $imp['status'] ? __( 'Try to remove the kept customers again', 'zeplanix-flow' ) : __( 'Undo this import', 'zeplanix-flow' ) ); ?></button>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	/** Handelingen. */
	public static function action() {
		check_admin_referer( 'zeplanix_flow_import' ); // Eerst de nonce, dan pas een veld (0.15.1, LL 333).
		$p  = Req::post();
		$do = sanitize_key( $p['do'] ?? '' );
		$id = absint( $p['id'] ?? 0 );
		if ( ! I::can() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$args = array();
		switch ( $do ) {
			case 'upload':
				$up  = Req::files( 'file' ); // Opgeschoond per element; Import::upload controleert daarna type en inhoud.
				$res = I::upload( $up ? $up[0] : array(), (string) ( $p['k'] ?? '' ) );
				if ( ! is_wp_error( $res ) ) {
					$id   = (int) $res;
					$args = array( 'zfm' => 'uploaded' );
				}
				break;
			case 'map':
				$res  = I::set_mapping( $id, is_array( $p['map'] ?? null ) ? $p['map'] : array(), array( 'label' => (string) ( $p['label'] ?? '' ), 'maybe' => ! empty( $p['maybe'] ) ) );
				$args = array( 'zfm' => 'mapped' );
				break;
			case 'run':
				$imp = I::get( $id );
				if ( $imp && 'done' !== $imp['status'] && ! hash_equals( self::sig( $imp ), (string) ( $p['sig'] ?? '' ) ) ) {
					$res = new \WP_Error( 'import_sig', __( 'The columns were changed in the meantime. Check the preview again.', 'zeplanix-flow' ) );
					break;
				}
				$res  = I::run( $id, (int) apply_filters( 'zeplanix_flow/import_budget', 20 ) );
				$args = is_wp_error( $res ) || $res['done'] ? array( 'zfm' => 'imported' ) : array();
				break;
			case 'cancel':
				$res  = I::cancel( $id );
				$args = array( 'zfm' => 'cancelled' );
				break;
			case 'undo':
				$res  = I::undo( $id );
				$args = array( 'zfm' => 'undone' );
				break;
			default:
				$res = new \WP_Error( 'do', 'unknown action' );
		}
		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			$args = array( 'zfe' => $res->get_error_message() );
			$id   = is_array( $data ) && ! empty( $data['import'] ) ? (int) $data['import'] : ( 'upload' === $do ? 0 : $id );
		}
		if ( $id && 'cancel' !== $do ) {
			$args['import'] = $id;
		}
		$hash = '';
		if ( ! is_wp_error( $res ) ) {
			$hash = 'map' === $do ? '#zf-preview' : ( 'upload' === $do ? '#zf-map' : '' );
		}
		wp_safe_redirect( self::url( $args ) . $hash );
		exit;
	}
}
