<?php

/**
 * Start van Zeplanix Flow: haken, rechten, migraties.
 *
 * @package Zeplanix\Flow
 */
namespace Zeplanix\Flow;

use Zeplanix\Flow\Core\Files;
use Zeplanix\Flow\Core\Schema;
use Zeplanix\Flow\Domain\Requests;
defined( 'ABSPATH' ) || exit;
/**
 * Hoofdklasse.
 */
final class Plugin {
    /** Rechten per rol. Medewerkers krijgen later alleen eigen werk. */
    const CAPS = array('zeplanix_flow_manage');

    /** Alle haken. */
    public static function boot() {
        add_action( 'init', array(__CLASS__, 'textdomain'), 0 );
        // Ook op de voorkant: na een update via FTP of auto-update mag boeken nooit op het oude schema draaien.
        add_action( 'init', array(__CLASS__, 'maybe_migrate'), 1 );
        add_action( 'admin_post_nopriv_' . Requests::ACTION, array(Requests::class, 'handle') );
        add_action( 'admin_post_' . Requests::ACTION, array(Requests::class, 'handle') );
        add_action( 'wp_ajax_nopriv_zeplanix_flow_form_token', array(Requests::class, 'token') );
        add_action( 'wp_ajax_zeplanix_flow_form_token', array(Requests::class, 'token') );
        add_action( 'admin_post_zeplanix_flow_file', array(Files::class, 'serve') );
        if ( class_exists( Domain\Mollie::class ) ) {
            // Pro: de gratis zip heeft geen Mollie-eindpunt
            add_action( 'admin_post_nopriv_zeplanix_flow_mollie', array(Domain\Payments::class, 'webhook') );
            add_action( 'admin_post_zeplanix_flow_mollie', array(Domain\Payments::class, 'webhook') );
        }
        add_filter( 'cron_schedules', array(__CLASS__, 'schedules') );
        add_action( 'zeplanix_flow_tick', array(__CLASS__, 'tick') );
        add_action( 'init', array(__CLASS__, 'ensure_cron') );
        // WooCommerce weert gebruikers zonder winkelrechten uit wp-admin; Flow-medewerkers moeten er wel in.
        add_filter( 'woocommerce_prevent_admin_access', static function ( $prevent ) {
            return ( current_user_can( Core\Access::WORK ) ? false : $prevent );
        } );
        Core\Qv::init();
        Front\Router::init();
        if ( class_exists( Domain\Push::class ) ) {
            // Pro (0.15.1-b2: niet in de gratis zip)
            Domain\Push::init();
        }
        Front\RequestForm::init();
        Front\BookingForm::init();
        Front\QuotePage::init();
        Front\WorkorderPage::init();
        Front\PaymentPage::init();
        Front\ClientPage::init();
        Front\CardPage::init();
        Front\ReviewStopPage::init();
        if ( class_exists( Front\Workspace::class ) ) {
            Front\Workspace::init();
        } else {
            // Gratis zip: een pagina met de werkplekknop toont niets i.p.v. de ruwe shortcode.
            add_shortcode( 'zeplanix_flow_werkplek_knop', '__return_empty_string' );
        }
        Domain\Privacy::init();
        if ( is_admin() ) {
            Admin\Dossiers::init();
            Admin\Customers::init();
            Admin\Quotes::init();
            Admin\Workorders::init();
            Admin\Today::init();
            if ( class_exists( Admin\MailIn::class ) ) {
                Admin\MailIn::init();
            }
            Admin\Billing::init();
            Admin\Stats::init();
            Admin\PaymentRequests::init();
            Admin\ClientPortal::init();
            Admin\Settings::init();
            Admin\Import::init();
            Admin\Booking::init();
        }
    }

    /**
     * Pro-functies actief? 0.15.1-b2: via de licentie in Freemius (product 47844). Het blok hieronder haalt Freemius uit de
     * gratis zip, daar is dit altijd false. De filter `zeplanix_flow/pro` bestaat alleen in de Pro-zip (tests en ontwikkeling).
     */
    public static function pro() {
        $on = false;
        return $on;
    }

    /** Staat de werkplek aan? Zonder de Pro-code (gratis zip) nooit, zonder de klasse te laden. */
    public static function ws_on() {
        return class_exists( Front\Workspace::class ) && Front\Workspace::on();
    }

    /** Vertalingen (gratis: via translate.wordpress.org; Pro levert extra catalogi). */
    public static function textdomain() {
        static $hooked = false;
        if ( !$hooked ) {
            $hooked = true;
            add_action( 'change_locale', array(__CLASS__, 'relocale') );
        }
        // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- de plugin levert zelf nl_NL, nl_BE, fr_FR, de_DE, es_ES en it_IT (varianten via Plugin::relocale); nodig buiten WordPress.org
        load_plugin_textdomain( 'zeplanix-flow', false, dirname( plugin_basename( ZEPLANIX_FLOW_FILE ) ) . '/languages' );
        self::relocale( determine_locale() );
    }

    /**
     * Taalvariant zonder eigen vertaling → de vertaling van dezelfde taal (nl_NL_formal → nl_NL; fr_BE, fr_CA → fr_FR;
     * de_AT, de_CH, de_DE_formal → de_DE; es_MX, es_AR → es_ES; it_CH → it_IT). nl_BE heeft sinds 0.15.0-b21 een eigen
     * bestand (VRAGEN 43). Volgorde: een bestand waarmee de taal begint (nl_NL_formal → nl_NL, nooit nl_BE), dan de
     * hoofdvariant van de taal (nl_NL, fr_FR, de_DE …), dan een andere variant. Zonder dit stond Flow op een Belgische site
     * volledig in het Engels.
     *
     * @param string $locale Taal van de site of de gebruiker.
     * @return string Taal waarvan Flow een vertaling heeft (of de gevraagde taal).
     */
    public static function lang_locale( $locale ) {
        $locale = (string) $locale;
        $dir = ZEPLANIX_FLOW_DIR . 'languages/zeplanix-flow-';
        $own = WP_LANG_DIR . '/plugins/zeplanix-flow-' . $locale;
        // Een echte vertaling voor deze taal (bv. via translate.wordpress.org) gaat voor.
        if ( '' === $locale || is_readable( $dir . $locale . '.mo' ) || is_readable( $dir . $locale . '.l10n.php' ) || is_readable( $own . '.mo' ) || is_readable( $own . '.l10n.php' ) ) {
            return $locale;
        }
        $lang = strtolower( (string) strtok( $locale, '_' ) );
        $have = array();
        foreach ( (array) glob( $dir . $lang . '_*.mo' ) as $f ) {
            $have[] = substr( basename( (string) $f, '.mo' ), strlen( 'zeplanix-flow-' ) );
        }
        foreach ( $have as $h ) {
            if ( 0 === strpos( $locale, $h . '_' ) ) {
                return $h;
                // nl_NL_formal → nl_NL, de_DE_formal → de_DE.
            }
        }
        $main = $lang . '_' . strtoupper( $lang );
        if ( in_array( $main, $have, true ) ) {
            return $main;
            // fr_BE → fr_FR, de_AT → de_DE, es_MX → es_ES.
        }
        return ( $have ? $have[0] : $locale );
    }

    /**
     * Terugval toepassen: het bestand van de verwante taal laden ONDER de gevraagde taal. WordPress 6.5+ bewaart vertalingen
     * per taal; een bestand dat als nl_NL geladen is, wordt op een nl_BE-site niet gebruikt (zo gezien op 7.1.5, LL 104).
     * Ook na switch_to_locale (meldingen in de sitetaal, LL 42).
     *
     * @param string $locale Taal.
     */
    public static function relocale( $locale ) {
        $locale = (string) $locale;
        $use = self::lang_locale( $locale );
        if ( $use !== $locale ) {
            unload_textdomain( 'zeplanix-flow', true );
            load_textdomain( 'zeplanix-flow', ZEPLANIX_FLOW_DIR . 'languages/zeplanix-flow-' . $use . '.mo', $locale );
        }
    }

    /** Activeren: tabellen, rechten, beschermde map, pagina's, planner. */
    public static function activate() {
        Schema::migrate();
        self::grant_caps();
        Files::base_dir();
        self::pages();
        self::ensure_cron();
    }

    /** Planner elke 5 minuten (herinneringen, verlopen betaalreserveringen). */
    public static function schedules( $s ) {
        $s['zeplanix_flow_5min'] = array(
            'interval' => 5 * MINUTE_IN_SECONDS,
            'display'  => 'Zeplanix Flow (5 min)',
        );
        return $s;
    }

    /** Planner aanwezig? */
    public static function ensure_cron() {
        if ( !wp_next_scheduled( 'zeplanix_flow_tick' ) ) {
            wp_schedule_event( time() + 60, 'zeplanix_flow_5min', 'zeplanix_flow_tick' );
        }
    }

    /** Werk van de planner. */
    public static function tick() {
        Domain\Booking::expire_holds();
        Domain\Payments::reconcile();
        Domain\PaymentRequests::reconcile();
        Domain\Waitlist::process();
        Domain\Calendar::sync_due();
        Domain\Notify::run_due();
        if ( class_exists( Domain\Push::class ) ) {
            Domain\Push::run_due();
        }
        Domain\Automations::process();
        Domain\Tasks::scan();
        Domain\Import::purge();
        if ( class_exists( Domain\MailIn::class ) ) {
            Domain\MailIn::fetch();
        }
        Domain\MailStore::purge();
        // ook zonder Pro: oude mailtekst blijft niet staan na een downgrade
    }

    /** Pagina's "Afspraak maken", "Mijn afspraak", "Aanmelden" en "Offerte" (alleen als ze nog niet bestaan). */
    public static function pages() {
        $all = (array) get_option( Core\Util::SETTINGS, array() );
        $pages = array(
            'page_booking' => array(__( 'Book an appointment', 'zeplanix-flow' ), '[zeplanix_flow_booking]'),
            'page_manage'  => array(__( 'My appointment', 'zeplanix-flow' ), '[zeplanix_flow_manage]'),
            'page_checkin' => array(__( 'Check in', 'zeplanix-flow' ), '[zeplanix_flow_checkin]'),
            'page_quote'   => array(__( 'Your quote', 'zeplanix-flow' ), '[zeplanix_flow_quote]'),
        );
        $changed = false;
        foreach ( $pages as $key => $p ) {
            if ( !empty( $all[$key] ) && get_post_status( (int) $all[$key] ) ) {
                continue;
            }
            $id = wp_insert_post( array(
                'post_type'    => 'page',
                'post_status'  => 'publish',
                'post_title'   => $p[0],
                'post_content' => $p[1],
            ) );
            if ( $id && !is_wp_error( $id ) ) {
                $all[$key] = (int) $id;
                $changed = true;
            }
        }
        if ( $changed ) {
            update_option( Core\Util::SETTINGS, $all );
        }
    }

    /** Bij elk verzoek: openstaande migraties (één optie lezen als alles klaar is). */
    public static function maybe_migrate() {
        if ( (int) get_option( Schema::OPTION, 0 ) < Schema::LATEST ) {
            Schema::migrate();
            self::grant_caps();
            self::pages();
        }
    }

    /** Beheerders en (indien aanwezig) winkelbeheerders krijgen toegang. */
    public static function grant_caps() {
        Core\Access::install();
    }

}
