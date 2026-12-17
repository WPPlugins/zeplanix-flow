<?php
/**
 * Rollen en rechten (R1).
 *
 * Drie niveaus, opgebouwd uit WordPress-rechten zodat ze met elke rolplugin samenwerken:
 * - Eigenaar  (zeplanix_flow_manage + plan + work + costs): alles, ook instellingen, diensten en kostprijzen.
 * - Planner   (zeplanix_flow_plan + work): alle dossiers en de volledige agenda, team en afwezigheden; geen instellingen
 *   of kostprijzen.
 * - Medewerker (zeplanix_flow_work): alleen eigen afspraken en de dossiers waarin hij een afspraak heeft; mag
 *   aankomst, klaar en no-show zetten, niets annuleren of verplaatsen.
 * Een medewerker is gekoppeld via staff.user_id.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Toegang.
 */
final class Access {

	const OWNER = 'zeplanix_flow_manage';
	const PLAN  = 'zeplanix_flow_plan';
	const WORK  = 'zeplanix_flow_work';
	const COSTS = 'zeplanix_flow_costs';

	/** Rollen van Flow. */
	const ROLE_PLANNER = 'zeplanix_flow_planner';
	const ROLE_STAFF   = 'zeplanix_flow_staff';

	/** @var int|null */
	private static $me = null;

	/** Rollen aanmaken en rechten toekennen (idempotent). */
	public static function install() {
		foreach ( array( 'administrator', 'shop_manager' ) as $name ) {
			$role = get_role( $name );
			if ( $role ) {
				foreach ( array( self::OWNER, self::PLAN, self::WORK, self::COSTS ) as $cap ) {
					$role->add_cap( $cap );
				}
			}
		}
		if ( ! get_role( self::ROLE_PLANNER ) ) {
			add_role( self::ROLE_PLANNER, 'Flow planner', array( 'read' => true ) );
		}
		if ( ! get_role( self::ROLE_STAFF ) ) {
			add_role( self::ROLE_STAFF, 'Flow team member', array( 'read' => true ) );
		}
		$p = get_role( self::ROLE_PLANNER );
		$p->add_cap( self::PLAN );
		$p->add_cap( self::WORK );
		get_role( self::ROLE_STAFF )->add_cap( self::WORK );
		return true;
	}

	/** Rollen en rechten weg (bij verwijderen met "alles wissen"). */
	public static function uninstall() {
		remove_role( self::ROLE_PLANNER );
		remove_role( self::ROLE_STAFF );
		foreach ( array( 'administrator', 'shop_manager' ) as $name ) {
			$role = get_role( $name );
			if ( $role ) {
				foreach ( array( self::OWNER, self::PLAN, self::WORK, self::COSTS ) as $cap ) {
					$role->remove_cap( $cap );
				}
			}
		}
	}

	/** Mag alles plannen (alle dossiers en afspraken)? */
	public static function can_plan() {
		return current_user_can( self::PLAN ) || current_user_can( self::OWNER );
	}

	/** Mag kostprijzen en marges zien? */
	public static function can_see_costs() {
		return current_user_can( self::COSTS ) || current_user_can( self::OWNER );
	}

	/** Medewerker-id van de ingelogde gebruiker (0 = geen). */
	public static function my_staff_id() {
		if ( null === self::$me ) {
			global $wpdb;
			$uid      = get_current_user_id();
			self::$me = $uid ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'staff' ) . " WHERE user_id = %d AND status = 'active' LIMIT 1", $uid ) ) : 0;
		}
		return self::$me;
	}

	/** Na een wissel van gebruiker (tests) opnieuw bepalen. */
	public static function reset() {
		self::$me = null;
	}

	/**
	 * Bereik: 'all', 'own' (alleen eigen afspraken) of 'none'.
	 *
	 * @return string
	 */
	public static function scope() {
		if ( self::can_plan() ) {
			return 'all';
		}
		if ( current_user_can( self::WORK ) && self::my_staff_id() ) {
			return 'own';
		}
		return 'none';
	}

	/** Mag dit dossier zien? */
	public static function can_see_dossier( $dossier_id ) {
		$scope = self::scope();
		if ( 'all' === $scope ) {
			return true;
		}
		if ( 'own' !== $scope ) {
			return false;
		}
		global $wpdb;
		$me = self::my_staff_id();
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Db::t( 'appointments' ) . ' WHERE dossier_id = %d AND staff_id = %d LIMIT 1', (int) $dossier_id, $me ) ) ) {
			return true;
		}
		// Ook een werkbon die aan deze medewerker is toegewezen (zonder afspraak, bv. vervolgwerk) geeft toegang.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Db::t( 'workorders' ) . " WHERE dossier_id = %d AND staff_id = %d AND status <> 'cancelled' LIMIT 1", (int) $dossier_id, $me ) );
	}

	/**
	 * Mag deze actie op deze afspraak uitvoeren?
	 *
	 * @param array  $a      Afspraak (met staff_id).
	 * @param string $action arrived|done|noshow|ask|cancel|give.
	 * @return bool
	 */
	public static function can_act( array $a, $action ) {
		if ( self::can_plan() ) {
			return true;
		}
		return 'own' === self::scope() && (int) $a['staff_id'] === self::my_staff_id() && in_array( $action, array( 'arrived', 'done', 'noshow' ), true );
	}
}
