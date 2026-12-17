<?php

/**
 * Plugin Name:       Zeplanix Flow
 * Plugin URI:        https://zeplanix.com/flow/
 * Description:       From request to quote, appointment, work order and payment: one file per customer job, entered once.
 * Version:           0.15.5
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Zeplanix
 * Author URI:        https://zeplanix.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       zeplanix-flow
 * Domain Path:       /languages
 *
 *
 * @package Zeplanix\Flow
 */
defined( 'ABSPATH' ) || exit;
// Een tweede kopie (bv. gratis + Pro naast elkaar) stopt hier: de eerste blijft werken, geen fatale fout.
if ( defined( 'ZEPLANIX_FLOW_VERSION' ) ) {
    return;
}
define( 'ZEPLANIX_FLOW_VERSION', '0.15.5' );
define( 'ZEPLANIX_FLOW_FILE', __FILE__ );
define( 'ZEPLANIX_FLOW_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZEPLANIX_FLOW_URL', plugin_dir_url( __FILE__ ) );
spl_autoload_register( static function ( $class ) {
    $prefix = 'Zeplanix\\Flow\\';
    if ( 0 !== strpos( $class, $prefix ) ) {
        return;
    }
    $rel = str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
    // 0.15.1-b2: Pro-klassen staan onder includes/Pro/ (zelfde namespace); Freemius laat die map weg uit de gratis zip.
    foreach ( array('includes/', 'includes/Pro/') as $dir ) {
        if ( is_readable( ZEPLANIX_FLOW_DIR . $dir . $rel ) ) {
            require ZEPLANIX_FLOW_DIR . $dir . $rel;
            return;
        }
    }
} );
/**
 * Freemius (product 47844): licentie, proef en updates van Pro; in de gratis zip alleen opt-in en de link naar Pro.
 * Met `ZEPLANIX_FLOW_NO_FREEMIUS` (tests) of zonder SDK: Core\FsOff, nooit een fatale fout.
 *
 * @return Freemius|\Zeplanix\Flow\Core\FsOff
 */
function zeplanix_flow_fs() {
    global $zeplanix_flow_fs;
    if ( !isset( $zeplanix_flow_fs ) ) {
        if ( defined( 'ZEPLANIX_FLOW_NO_FREEMIUS' ) && ZEPLANIX_FLOW_NO_FREEMIUS || !is_readable( ZEPLANIX_FLOW_DIR . 'vendor/freemius/start.php' ) ) {
            $zeplanix_flow_fs = new Zeplanix\Flow\Core\FsOff();
        } else {
            require_once ZEPLANIX_FLOW_DIR . 'vendor/freemius/start.php';
            $zeplanix_flow_fs = fs_dynamic_init( array(
                'id'               => '47844',
                'slug'             => 'zeplanix-flow',
                'type'             => 'plugin',
                'public_key'       => 'pk_465a3289259c30135586fbdf741a0',
                'is_premium'       => false,
                'has_addons'       => false,
                'has_paid_plans'   => true,
                'is_org_compliant' => true,
                'trial'            => array(
                    'days'               => 3,
                    'is_require_payment' => true,
                ),
                'menu'             => array(
                    'slug'    => 'zeplanix-flow',
                    'support' => false,
                    'contact' => false,
                ),
                'is_live'          => true,
            ) );
            // WordPress.org-richtlijn 11 (checklist #15): na activeren niet doorsturen naar het opt-in-scherm van Freemius.
            $zeplanix_flow_fs->add_filter( 'redirect_on_activation', '__return_false' );
            $zeplanix_flow_fs->add_filter( 'plugin_icon', static function () {
                return ZEPLANIX_FLOW_DIR . 'assets/werkplek-192.png';
            } );
        }
        do_action( 'zeplanix_flow_fs_loaded' );
    }
    return $zeplanix_flow_fs;
}

zeplanix_flow_fs();
// 0.15.2: opruimen bij verwijderen via Freemius (geen uninstall.php, anders slaat WordPress de hook van de SDK over).
zeplanix_flow_fs()->add_action( 'after_uninstall', array('Zeplanix\\Flow\\Core\\Uninstall', 'run') );
register_activation_hook( __FILE__, array('Zeplanix\\Flow\\Plugin', 'activate') );
register_deactivation_hook( __FILE__, static function () {
    wp_clear_scheduled_hook( 'zeplanix_flow_tick' );
} );
Zeplanix\Flow\Plugin::boot();