<?php
/**
 * Verwijderen van Zeplanix Flow (0.15.2: was uninstall.php).
 *
 * Freemius vraagt dat de plugin geen `uninstall.php` heeft: met dat bestand slaat WordPress de uninstall-hook van de SDK
 * over. De hoofdfile hangt `run()` aan de actie `after_uninstall` van Freemius; zonder SDK (Core\FsOff) registreert FsOff
 * dezelfde functie als gewone uninstall-hook van WordPress.
 *
 * Standaard blijft alles bewaard (een herinstallatie is niets kwijt). Alleen als "Alle Flow-gegevens wissen bij verwijderen"
 * aanstaat in Flow › Instellingen › Privacy, worden tabellen, instellingen en de beschermde bestanden gewist.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Opruimen bij het verwijderen van de plugin.
 */
final class Uninstall {

	/**
	 * Eigen tabellen (zonder prefix `zpfl_`). Elke nieuwe tabel hoort hier en in Domain\Privacy (LL 18).
	 *
	 * @return string[]
	 */
	public static function tables() {
		return array( 'contacts', 'contact_notes', 'contact_labels', 'addresses', 'dossiers', 'requests', 'attachments', 'catalog', 'quotes', 'quote_versions', 'approvals', 'staff', 'staff_services', 'service_resources', 'exceptions', 'resources', 'appointments', 'appointment_items', 'appointment_resources', 'workorders', 'workorder_lines', 'documents', 'billing', 'payment_requests', 'number_series', 'payments', 'messages', 'tasks', 'automations', 'automation_runs', 'series', 'service_cards', 'waitlist', 'locations', 'external_busy', 'audit', 'push_subs', 'push_queue', 'imports', 'import_rows', 'mail_in',
			// Tabellen van de parallelle tak 0.10.0-rc1 (nooit in de hoofdlijn, maar wel mogelijk op een site die rc1 draaide).
			'billing_entries', 'billing_deferrals' );
	}

	/**
	 * Uitvoeren bij het verwijderen (Freemius `after_uninstall`, of de uninstall-hook van WordPress zonder SDK).
	 */
	public static function run() {
		wp_clear_scheduled_hook( 'zeplanix_flow_tick' );

		$set = get_option( 'zeplanix_flow_settings', array() );
		if ( ! is_array( $set ) || empty( $set['erase_on_uninstall'] ) ) {
			return;
		}

		global $wpdb;
		foreach ( self::tables() as $t ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabel: prefix + vaste naam uit tables(), door esc_sql(); bewaakt met tests/tools/sqlcheck.php
			$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( $wpdb->prefix . 'zpfl_' . $t ) );
		}

		/* Rollen en rechten van Flow. */
		remove_role( 'zeplanix_flow_planner' );
		remove_role( 'zeplanix_flow_staff' );
		foreach ( array( 'administrator', 'shop_manager' ) as $r ) {
			$role = get_role( $r );
			if ( $role ) {
				foreach ( array( 'zeplanix_flow_manage', 'zeplanix_flow_plan', 'zeplanix_flow_work', 'zeplanix_flow_costs' ) as $c ) {
					$role->remove_cap( $c );
				}
			}
		}

		/* Beschermde bestanden van klanten. */
		$up  = wp_upload_dir( null, false );
		$dir = trailingslashit( $up['basedir'] ) . 'zeplanix-flow-private';
		if ( is_dir( $dir ) ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $it as $f ) {
				if ( $f->isDir() ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- eigen privémap bij het verwijderen van de plugin; WP_Filesystem kan om FTP-gegevens vragen
					rmdir( $f->getPathname() );
				} else {
					wp_delete_file( $f->getPathname() );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- eigen privémap bij het verwijderen van de plugin; WP_Filesystem kan om FTP-gegevens vragen
			rmdir( $dir );
		}

		foreach ( array( 'zeplanix_flow_settings', 'zeplanix_flow_db_version', 'zeplanix_flow_billing_since', 'zeplanix_flow_tasks_scan', 'zeplanix_flow_vapid', 'zeplanix_flow_mail' ) as $o ) {
			delete_option( $o );
		}
		foreach ( wp_roles()->role_objects as $role ) {
			$role->remove_cap( 'zeplanix_flow_manage' );
		}
	}
}
