<?php
/**
 * Beschermde opslag voor foto's en documenten van klanten (GDPR).
 *
 * Bestanden staan in uploads/zeplanix-flow-private/<dossier>/ met een willekeurige naam, nooit met een publieke link.
 * Apache weigert de map via .htaccess; op nginx helpt de willekeurige naam + de gids in de instellingen.
 * Tonen gebeurt alleen via een beheerlink met nonce en rechtencontrole (of later een klantlink met token).
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Beschermde bestanden.
 */
final class Files {

	/** Toegelaten types: extensie => mime. */
	public static function allowed() {
		return array(
			'jpg|jpeg' => 'image/jpeg',
			'png'      => 'image/png',
			'webp'     => 'image/webp',
			'pdf'      => 'application/pdf',
		);
	}

	/** Basismap (wordt aangemaakt en afgeschermd). */
	public static function base_dir() {
		$up  = wp_upload_dir( null, false );
		$dir = trailingslashit( $up['basedir'] ) . 'zeplanix-flow-private';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		self::protect( $dir );
		return $dir;
	}

	/** Schrijft de afscherming (idempotent). */
	public static function protect( $dir ) {
		$ht = $dir . '/.htaccess';
		if ( ! file_exists( $ht ) ) {
			file_put_contents( $ht, "# Zeplanix Flow: private files\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Controleert en bewaart één geüpload bestand. De inhoud wordt gecontroleerd, niet alleen de naam.
	 *
	 * @param array $file       Eén element uit $_FILES (name, type, tmp_name, error, size).
	 * @param int   $dossier_id Dossier.
	 * @param bool  $uploaded   true = echte HTTP-upload (is_uploaded_file), false = interne aanroep/tests.
	 * @return array|\WP_Error  [ file, name, mime, bytes, sha256, kind ]
	 */
	public static function store( array $file, $dossier_id, $uploaded = true ) {
		$max = (int) Util::setting( 'max_mb' ) * MB_IN_BYTES;
		if ( ! empty( $file['error'] ) ) {
			return new \WP_Error( 'zeplanix_flow_upload', __( 'A file could not be uploaded.', 'zeplanix-flow' ) );
		}
		$tmp = (string) $file['tmp_name'];
		if ( ! is_readable( $tmp ) || ( $uploaded && ! is_uploaded_file( $tmp ) ) ) {
			return new \WP_Error( 'zeplanix_flow_upload', __( 'A file could not be uploaded.', 'zeplanix-flow' ) );
		}
		$size = (int) filesize( $tmp );
		if ( $size <= 0 || $size > $max ) {
			/* translators: %d: maximum size in MB */
			return new \WP_Error( 'zeplanix_flow_size', sprintf( __( 'Each file can be at most %d MB.', 'zeplanix-flow' ), (int) Util::setting( 'max_mb' ) ) );
		}
		$name  = sanitize_file_name( (string) $file['name'] );
		$check = wp_check_filetype_and_ext( $tmp, $name, self::allowed() );
		$mime  = (string) $check['type'];
		$ext   = (string) $check['ext'];
		if ( ! $mime || ! $ext || ! in_array( $mime, self::allowed(), true ) ) {
			return new \WP_Error( 'zeplanix_flow_type', __( 'Only photos (JPG, PNG, WEBP) and PDF files are allowed.', 'zeplanix-flow' ) );
		}
		// Echte inhoud: een afbeelding moet als afbeelding leesbaar zijn, een PDF moet met %PDF beginnen.
		if ( 0 === strpos( $mime, 'image/' ) ) {
			$info = wp_getimagesize( $tmp );
			if ( ! $info || $info['mime'] !== $mime ) {
				return new \WP_Error( 'zeplanix_flow_type', __( 'Only photos (JPG, PNG, WEBP) and PDF files are allowed.', 'zeplanix-flow' ) );
			}
		} else {
			$head = (string) file_get_contents( $tmp, false, null, 0, 5 );
			if ( '%PDF-' !== $head ) {
				return new \WP_Error( 'zeplanix_flow_type', __( 'Only photos (JPG, PNG, WEBP) and PDF files are allowed.', 'zeplanix-flow' ) );
			}
		}
		$base = self::base_dir();
		$dir  = $base . '/' . (int) $dossier_id;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		self::protect( $dir );
		$saved = self::handle( $file, $tmp, $name, $mime, $dir, Util::token( 16 ) . '.' . $ext, $uploaded );
		if ( '' === $saved ) {
			return new \WP_Error( 'zeplanix_flow_upload', __( 'A file could not be uploaded.', 'zeplanix-flow' ) );
		}
		$rel    = (int) $dossier_id . '/' . $saved;
		$target = $dir . '/' . $saved;
		return array(
			'file'   => $rel,
			'name'   => $name,
			'mime'   => $mime,
			'bytes'  => $size,
			'sha256' => hash_file( 'sha256', $target ),
			'kind'   => 0 === strpos( $mime, 'image/' ) ? 'photo' : 'document',
		);
	}

	/**
	 * Bestand opslaan met de bestandsfuncties van WordPress (0.15.5, WordPress.org-review).
	 * wp_handle_upload() voor een echte HTTP-upload, wp_handle_sideload() voor een interne aanroep (een kopie, zodat het
	 * bronbestand blijft bestaan). Doelmap: de afgeschermde privémap via een tijdelijk upload_dir-filter; de naam is
	 * willekeurig (geen naam van de klant op schijf); alleen jpg, png, webp en pdf.
	 *
	 * @return string Bestandsnaam in $dir, of '' bij een fout.
	 */
	private static function handle( array $file, $tmp, $name, $mime, $dir, $target_name, $uploaded ) {
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$to_dir = static function ( $u ) use ( $dir ) {
			$u['path']   = $dir;
			$u['subdir'] = '';
			$u['url']    = ''; // Privémap: geen publieke URL.
			$u['error']  = false;
			return $u;
		};
		$overrides = array(
			'test_form'                => false,
			'mimes'                    => self::allowed(),
			'unique_filename_callback' => static function () use ( $target_name ) {
				return $target_name;
			},
		);
		$src = array(
			'name'     => $name,
			'type'     => $mime,
			'tmp_name' => $tmp,
			'error'    => 0,
			'size'     => (int) filesize( $tmp ),
		);
		if ( ! $uploaded ) {
			$copy = wp_tempnam( $name );
			if ( ! $copy || ! copy( $tmp, $copy ) ) {
				return '';
			}
			$src['tmp_name'] = $copy;
		}
		add_filter( 'upload_dir', $to_dir, PHP_INT_MAX );
		$res = $uploaded ? wp_handle_upload( $src, $overrides ) : wp_handle_sideload( $src, $overrides );
		remove_filter( 'upload_dir', $to_dir, PHP_INT_MAX );
		if ( ! $uploaded && is_readable( $src['tmp_name'] ) ) {
			wp_delete_file( $src['tmp_name'] );
		}
		if ( ! is_array( $res ) || ! empty( $res['error'] ) || empty( $res['file'] ) ) {
			return '';
		}
		$saved = wp_basename( (string) $res['file'] );
		if ( $saved !== $target_name || wp_normalize_path( dirname( (string) $res['file'] ) ) !== wp_normalize_path( $dir ) ) {
			// Een andere plugin heeft het bestand verplaatst of hernoemd: niet aanvaarden in de privémap.
			wp_delete_file( (string) $res['file'] );
			return '';
		}
		return $saved;
	}

	/** Absoluut pad van een bewaard bestand, of '' als het pad niet klopt. */
	public static function path( $rel ) {
		$rel = (string) $rel;
		if ( ! preg_match( '#^\d+/[a-f0-9]{32}\.(jpg|jpeg|png|webp|pdf)$#', $rel ) ) {
			return '';
		}
		$path = self::base_dir() . '/' . $rel;
		return is_readable( $path ) ? $path : '';
	}

	/** Beheerlink om een bijlage te bekijken (nonce + rechtencontrole in de handler). */
	public static function admin_url( $attachment_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=zeplanix_flow_file&id=' . (int) $attachment_id ), 'zeplanix_flow_file' );
	}

	/** Handler: bijlage tonen aan bevoegde gebruikers. */
	public static function serve() {
		// Eerst de nonce, dan pas een veld lezen (WordPress.org, LL 333); rechten per bijlage hieronder.
		check_admin_referer( 'zeplanix_flow_file' );
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		global $wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT file, name, mime, dossier_id FROM ' . Db::t( 'attachments' ) . ' WHERE id = %d', $id ) );
		if ( ! $row || ! Access::can_see_dossier( (int) $row->dossier_id ) ) {
			wp_die( esc_html__( 'You are not allowed to view this file.', 'zeplanix-flow' ), '', array( 'response' => 403 ) );
		}
		$path = $row ? self::path( $row->file ) : '';
		if ( ! $path ) {
			wp_die( esc_html__( 'File not found.', 'zeplanix-flow' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: ' . $row->mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Content-Disposition: inline; filename="' . rawurlencode( $row->name ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- privébestand in delen naar de browser sturen, na rechtencontrole
		readfile( $path );
		exit;
	}
}
