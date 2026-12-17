<?php

/**
 * Vervanger van het Freemius-object als de SDK ontbreekt of bewust uit staat (`ZEPLANIX_FLOW_NO_FREEMIUS`, alleen voor
 * tests en ontwikkeling). Geen licentie, geen verbinding naar buiten. 0.15.1-b2.
 *
 * @package Zeplanix\Flow
 */
namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;
/**
 * Freemius uit.
 */
final class FsOff {
    /** Geldige licentie of proef? Zonder Freemius nooit. */
    public function can_use_premium_code() {
        return false;
    }

    /** Geen Freemius = geen menu-items, geen opt-in. */
    public function is_registered() {
        return false;
    }

    /**
     * Filters van Freemius: niets te doen.
     *
     * @param string   $tag      Naam.
     * @param callable $callback Functie.
     */
    public function add_filter( $tag, $callback ) {
        unset($tag, $callback);
    }

    /**
     * Acties van Freemius. Alleen `after_uninstall` telt (0.15.2): zonder SDK wordt die functie de gewone uninstall-hook van
     * WordPress (een vaste [klasse, methode], geen closure). Met de SDK registreert Freemius zijn eigen hook.
     *
     * @param string   $tag      Naam.
     * @param callable $callback Functie.
     */
    public function add_action( $tag, $callback ) {
        if ( 'after_uninstall' === $tag && defined( 'ZEPLANIX_FLOW_FILE' ) ) {
            register_uninstall_hook( ZEPLANIX_FLOW_FILE, $callback );
        }
    }

}
