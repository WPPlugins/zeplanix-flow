<?php
/**
 * Offertes (M4): opstellen met regels, keuzepakketten en losse extra's; versturen bevriest een vaste versie
 * (JSON + sha256); de klant gaat online akkoord met handtekening of weigert met reden.
 *
 * Bedragen in centen. Btw per tarief berekend op de som van de regels (één afronding per tarief, half weg van nul).
 * Interne notities staan in een eigen kolom en komen nooit in een versie, klantpagina, pdf of mail.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Crypto;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Files;
use Zeplanix\Flow\Core\Mailer;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Offertelogica.
 */
final class Quotes {

	/** Toegelaten btw-tarieven (België). */
	const RATES = array( 21, 12, 6, 0 );

	/** Grenzen (beschermen database, pdf en klantpagina). */
	const MAX_LINES    = 80;
	const MAX_PACKAGES = 4;
	const MAX_EXTRAS   = 20;

	/** Logische grootte van het handtekeningvlak. */
	const SIG_W = 600;
	const SIG_H = 200;

	/** Statussen met label. Verlopen wordt berekend (status blijft 'sent'). */
	public static function statuses() {
		return array(
			'draft'    => __( 'Draft', 'zeplanix-flow' ),
			'sent'     => __( 'Awaiting approval', 'zeplanix-flow' ),
			'accepted' => __( 'Accepted', 'zeplanix-flow' ),
			'declined' => __( 'Declined', 'zeplanix-flow' ),
			'expired'  => __( 'Expired', 'zeplanix-flow' ),
		);
	}

	/** Voorgestelde namen voor keuzepakketten. */
	public static function package_names() {
		return array( __( 'Basic', 'zeplanix-flow' ), __( 'Comfort', 'zeplanix-flow' ), __( 'Complete', 'zeplanix-flow' ) );
	}

	/** Eenheden met label (vrije tekst blijft mogelijk). */
	public static function units() {
		return array(
			'pc'   => __( 'pcs', 'zeplanix-flow' ),
			'h'    => __( 'hrs', 'zeplanix-flow' ),
			'day'  => __( 'days', 'zeplanix-flow' ),
			'm'    => 'm',
			'm2'   => 'm²',
			'm3'   => 'm³',
			'kg'   => 'kg',
			'lump' => __( 'lump sum', 'zeplanix-flow' ),
		);
	}

	/** Label van een eenheid. */
	public static function unit_label( $unit ) {
		$u = self::units();
		return $u[ $unit ] ?? (string) $unit;
	}

	/* ------------------------------------------------------------------ rekenen */

	/**
	 * Gehele deling, afgerond half weg van nul (12,5 → 13; −12,5 → −13).
	 *
	 * @param int $n Teller.
	 * @param int $d Noemer (> 0).
	 * @return int
	 */
	public static function div_round( $n, $d ) {
		$n = (int) $n;
		$d = (int) $d;
		$s = $n < 0 ? -1 : 1;
		return $s * intdiv( abs( $n ) + intdiv( $d, 2 ), $d );
	}

	/**
	 * Bedrag in centen uit invoer: "35", "35,50", "1.234,50", "-10". Negatief = korting.
	 *
	 * @param mixed $in Invoer.
	 * @return int
	 */
	public static function parse_cents( $in ) {
		if ( is_int( $in ) ) {
			return $in;
		}
		$s   = str_replace( array( ' ', "\u{00A0}", '€' ), '', trim( (string) $in ) );
		$neg = 0 === strpos( $s, '-' ) || 0 === strpos( $s, '−' );
		$s   = preg_replace( '/[^0-9,.]/', '', $s );
		if ( '' === $s ) {
			return 0;
		}
		if ( false !== strpos( $s, ',' ) ) { // 1.234,50 → komma is decimaal.
			$s = str_replace( array( '.', ',' ), array( '', '.' ), $s );
		} elseif ( preg_match( '/^\d{1,3}(\.\d{3})+$/', $s ) ) { // 3.450 of 1.234.567 → duizendtallen.
			$s = str_replace( '.', '', $s );
		}
		if ( ! preg_match( '/^(\d{0,10})(?:\.(\d*))?$/', $s, $m ) ) {
			return 0;
		}
		$c = (int) $m[1] * 100 + (int) substr( str_pad( $m[2] ?? '', 3, '0' ), 0, 2 );
		if ( (int) substr( str_pad( $m[2] ?? '', 3, '0' ), 2, 1 ) >= 5 ) {
			++$c; // Derde decimaal afronden.
		}
		$c = min( 100000000000, $c );
		return $neg ? -$c : $c;
	}

	/**
	 * Hoeveelheid in honderdsten uit invoer ("2", "2,5", "0.25"). Ongeldig of ≤ 0 → 0.
	 *
	 * @param mixed $in Invoer.
	 * @return int
	 */
	public static function parse_qty( $in ) {
		$s = str_replace( array( ' ', ',' ), array( '', '.' ), trim( (string) $in ) );
		if ( ! preg_match( '/^(\d{1,5})(?:\.(\d{1,2}))?$/', $s, $m ) ) {
			return 0;
		}
		$q = (int) $m[1] * 100 + (int) str_pad( $m[2] ?? '0', 2, '0' );
		return $q > 0 && $q <= 1000000 ? $q : 0;
	}

	/** Hoeveelheid in vaste vorm ("2.5", "1", "0.25") uit honderdsten. */
	public static function qty_canon( $qty_c ) {
		$qty_c = (int) $qty_c;
		$s     = intdiv( $qty_c, 100 ) . '.' . str_pad( (string) ( $qty_c % 100 ), 2, '0', STR_PAD_LEFT );
		return rtrim( rtrim( $s, '0' ), '.' );
	}

	/** Hoeveelheid tonen (2,5 · 1 · 0,25). */
	public static function qty_label( $qty ) {
		$qty_c = self::parse_qty( $qty );
		return number_format_i18n( $qty_c / 100, 0 === $qty_c % 100 ? 0 : ( 0 === $qty_c % 10 ? 1 : 2 ) );
	}

	/** Bedrag met twee decimalen (€ 1.234,50; −€ 10,00). */
	public static function money( $cents ) {
		$cents = (int) $cents;
		return ( $cents < 0 ? '−' : '' ) . '€ ' . number_format_i18n( abs( $cents ) / 100, 2 );
	}

	/**
	 * Totalen van regels: per btw-tarief basis en btw, totaal excl. en incl.
	 *
	 * @param array $lines Genormaliseerde regels (total, vat).
	 * @return array{excl:int,vat:array,vat_total:int,incl:int}
	 */
	public static function totals( array $lines ) {
		$by = array();
		foreach ( $lines as $l ) {
			$r        = (string) (int) $l['vat'];
			$by[ $r ] = ( $by[ $r ] ?? 0 ) + (int) $l['total'];
		}
		krsort( $by, SORT_NUMERIC );
		$vat   = array();
		$excl  = 0;
		$vtot  = 0;
		foreach ( $by as $rate => $base ) {
			$v            = self::div_round( $base * (int) $rate, 100 );
			$vat[ $rate ] = array( 'base' => $base, 'vat' => $v );
			$excl        += $base;
			$vtot        += $v;
		}
		return array(
			'excl'      => $excl,
			'vat'       => $vat,
			'vat_total' => $vtot,
			'incl'      => $excl + $vtot,
		);
	}

	/**
	 * Eén regel normaliseren. Lege regels (geen omschrijving) → null.
	 *
	 * @param array $in item_id, desc, qty, unit, price, vat.
	 * @return array|null
	 */
	public static function line( array $in ) {
		$desc = trim( sanitize_textarea_field( (string) ( $in['desc'] ?? '' ) ) );
		if ( '' === $desc ) {
			return null;
		}
		$desc  = \Zeplanix\Flow\Core\Str::sub( $desc, 0, 1000 );
		$qty_c = self::parse_qty( $in['qty'] ?? '1' );
		if ( ! $qty_c ) {
			$qty_c = 100;
		}
		$price = self::parse_cents( $in['price'] ?? 0 );
		$price = max( -1000000000, min( 1000000000, $price ) );
		$vat   = (int) round( (float) ( $in['vat'] ?? 21 ) );
		$vat   = in_array( $vat, self::RATES, true ) ? $vat : 21;
		$unit  = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_text_field( (string) ( $in['unit'] ?? 'pc' ) ) ), 0, 12 );
		return array(
			'item_id' => absint( $in['item_id'] ?? 0 ),
			'desc'    => $desc,
			'qty'     => self::qty_canon( $qty_c ),
			'unit'    => '' === $unit ? 'pc' : $unit,
			'price'   => $price,
			'vat'     => $vat,
			'total'   => self::div_round( $qty_c * $price, 100 ),
		);
	}

	/** Lijst regels normaliseren. */
	private static function lines( $list, $max ) {
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $l ) {
			if ( count( $out ) >= $max ) {
				break;
			}
			$n = is_array( $l ) ? self::line( $l ) : null;
			if ( $n ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	/**
	 * Ontwerp normaliseren: alles gesaneerd, binnen grenzen, met berekende regeltotalen.
	 *
	 * @param array $in title, intro, valid_until, lines, packages[name, desc, lines], extras.
	 * @return array
	 */
	public static function normalize( array $in ) {
		$valid = (string) ( $in['valid_until'] ?? '' );
		$d     = \DateTimeImmutable::createFromFormat( '!Y-m-d', $valid, wp_timezone() );
		$out   = array(
			'title'       => \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( (string) ( $in['title'] ?? '' ) ), 0, 190 ),
			'intro'       => \Zeplanix\Flow\Core\Str::sub( sanitize_textarea_field( (string) ( $in['intro'] ?? '' ) ), 0, 4000 ),
			'valid_until' => $d && $d->format( 'Y-m-d' ) === $valid ? $valid : '',
			'lines'       => self::lines( $in['lines'] ?? array(), self::MAX_LINES ),
			'packages'    => array(),
			'extras'      => array(),
		);
		$i = 0;
		foreach ( is_array( $in['packages'] ?? null ) ? $in['packages'] : array() as $p ) {
			if ( ! is_array( $p ) || $i >= self::MAX_PACKAGES ) {
				continue;
			}
			$name  = \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( (string) ( $p['name'] ?? '' ) ), 0, 60 );
			$lines = self::lines( $p['lines'] ?? array(), self::MAX_LINES );
			if ( '' === $name && ! $lines ) {
				continue;
			}
			++$i;
			$out['packages'][] = array(
				'key'   => 'p' . $i,
				'name'  => '' === $name ? sprintf( /* translators: %d: package number */ __( 'Option %d', 'zeplanix-flow' ), $i ) : $name,
				'desc'  => \Zeplanix\Flow\Core\Str::sub( sanitize_textarea_field( (string) ( $p['desc'] ?? '' ) ), 0, 1000 ),
				'lines' => $lines,
			);
		}
		$i = 0;
		foreach ( self::lines( $in['extras'] ?? array(), self::MAX_EXTRAS ) as $x ) {
			++$i;
			$out['extras'][] = array( 'key' => 'x' . $i ) + $x;
		}
		return $out;
	}

	/**
	 * Keuzes van een inhoud: pakketten (elk inclusief de vaste regels) of één basisoptie.
	 *
	 * @param array $c Inhoud (ontwerp of versie).
	 * @return array[] [ key, name, desc, lines, totals ]
	 */
	public static function options( array $c ) {
		$common = $c['lines'] ?? array();
		$out    = array();
		foreach ( $c['packages'] ?? array() as $p ) {
			$lines = array_merge( $common, $p['lines'] );
			$out[] = array(
				'key'    => $p['key'],
				'name'   => $p['name'],
				'desc'   => $p['desc'] ?? '',
				'lines'  => $lines,
				'totals' => self::totals( $lines ),
			);
		}
		if ( ! $out ) {
			$out[] = array(
				'key'    => 'base',
				'name'   => '',
				'desc'   => '',
				'lines'  => $common,
				'totals' => self::totals( $common ),
			);
		}
		return $out;
	}

	/**
	 * Totaal voor een keuze + extra's. Onbekende sleutels → fout.
	 *
	 * @param array    $c      Inhoud.
	 * @param string   $option Pakketsleutel ('base' zonder pakketten).
	 * @param string[] $extras Sleutels van gekozen extra's.
	 * @return array|\WP_Error [ option, extras, totals ]
	 */
	public static function compute( array $c, $option, array $extras ) {
		$opt = null;
		foreach ( self::options( $c ) as $o ) {
			if ( $o['key'] === (string) $option ) {
				$opt = $o;
			}
		}
		if ( ! $opt ) {
			return new \WP_Error( 'option', __( 'Choose one of the options.', 'zeplanix-flow' ), array( 'fields' => array( 'option' ) ) );
		}
		$chosen = array();
		$lines  = $opt['lines'];
		$keys   = array_values( array_unique( array_map( 'strval', $extras ) ) );
		foreach ( $c['extras'] ?? array() as $x ) {
			if ( in_array( $x['key'], $keys, true ) ) {
				$chosen[] = $x;
				$lines[]  = $x;
			}
		}
		if ( count( $chosen ) !== count( $keys ) ) {
			return new \WP_Error( 'extras', __( 'One of the chosen extras is not part of this quote.', 'zeplanix-flow' ) );
		}
		return array(
			'option' => $opt,
			'extras' => $chosen,
			'totals' => self::totals( $lines ),
		);
	}

	/** Vaste JSON-vorm (zelfde inhoud → zelfde tekst → zelfde hash). */
	public static function canonical( array $c ) {
		return (string) wp_json_encode( $c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/* ------------------------------------------------------------------ kostprijs (C5, intern) */

	/**
	 * Vingerafdruk van een regel: omschrijving, eenheid, prijs en dienst. Een kostprijs hoort bij de regel zelf, niet bij
	 * zijn plaats: herschikken of een regel van een planner (die geen kostprijzen ziet) laat de andere kostprijzen staan.
	 *
	 * @param array $l Genormaliseerde regel (desc, unit, price, item_id).
	 * @return string 16 hex-tekens.
	 */
	public static function fp( array $l ) {
		return substr( hash( 'sha256', (string) wp_json_encode( array( (string) ( $l['desc'] ?? '' ), (string) ( $l['unit'] ?? 'pc' ), (int) ( $l['price'] ?? 0 ), (int) ( $l['item_id'] ?? 0 ) ), JSON_UNESCAPED_UNICODE ) ), 0, 16 );
	}

	/**
	 * Kostprijzen van een offerte (vingerafdruk → centen per eenheid). Nooit in een versie, klantpagina, pdf of mail.
	 *
	 * @param array $q Offerte.
	 * @return array<string,int>
	 */
	public static function costs( array $q ) {
		$m   = json_decode( (string) ( $q['costs'] ?? '' ), true );
		$out = array();
		foreach ( is_array( $m ) ? $m : array() as $k => $v ) {
			if ( is_string( $k ) && preg_match( '/^[0-9a-f]{16}$/', $k ) && is_int( $v ) && $v >= 0 ) {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	/**
	 * Kostprijs per eenheid van een regel (null = onbekend).
	 *
	 * @param array $map Kostprijzen.
	 * @param array $l   Regel.
	 * @return int|null
	 */
	public static function line_cost( array $map, array $l ) {
		$k = self::fp( $l );
		return isset( $map[ $k ] ) ? (int) $map[ $k ] : null;
	}

	/**
	 * Kostprijs van een regel in totaal: aantal × kostprijs per eenheid (null = onbekend).
	 *
	 * @param array $map Kostprijzen.
	 * @param array $l   Regel.
	 * @return int|null
	 */
	public static function line_cost_total( array $map, array $l ) {
		$c = self::line_cost( $map, $l );
		if ( null === $c ) {
			return null;
		}
		$q = self::parse_qty( (string) ( $l['qty'] ?? '1' ) );
		return self::div_round( ( $q ? $q : 100 ) * $c, 100 );
	}

	/**
	 * Kostprijzen bewaren uit het formulier van de editor (alleen met recht op kosten; R1 in de domeinlaag).
	 * Elke ingestuurde regel met een kostprijs zet die; een lege kostprijs wist ze. Daarna blijven alleen kostprijzen van
	 * regels die nog in het ontwerp of in een verstuurde versie staan.
	 *
	 * @param int   $id   Offerte.
	 * @param array $json lines, packages[lines], extras; elke regel met optioneel cost.
	 * @return array<string,int>|\WP_Error
	 */
	public static function save_costs( $id, array $json ) {
		global $wpdb;
		if ( ! \Zeplanix\Flow\Core\Access::can_see_costs() ) {
			return new \WP_Error( 'denied', __( 'You are not allowed to do this.', 'zeplanix-flow' ), array( 'status' => 403 ) );
		}
		$q = self::get( $id );
		if ( ! $q ) {
			return new \WP_Error( 'quote', __( 'Quote not found.', 'zeplanix-flow' ) );
		}
		$raw = (array) ( $json['lines'] ?? array() );
		foreach ( (array) ( $json['packages'] ?? array() ) as $p ) {
			$raw = array_merge( $raw, is_array( $p ) ? (array) ( $p['lines'] ?? array() ) : array() );
		}
		$raw = array_merge( $raw, (array) ( $json['extras'] ?? array() ) );
		$map = self::costs( $q );
		foreach ( $raw as $r ) {
			if ( ! is_array( $r ) || ! array_key_exists( 'cost', $r ) ) {
				continue;
			}
			$n = self::line( $r );
			if ( ! $n ) {
				continue;
			}
			$k = self::fp( $n );
			if ( '' === trim( (string) $r['cost'] ) ) {
				unset( $map[ $k ] );
			} else {
				$map[ $k ] = max( 0, min( 1000000000, self::parse_cents( $r['cost'] ) ) );
			}
		}
		$keep = array();
		$sets = array( self::draft( self::get( $id ) ) );
		foreach ( self::versions( $id ) as $v ) {
			$sets[] = json_decode( (string) $v['content'], true ) ?: array();
		}
		foreach ( $sets as $c ) {
			foreach ( self::all_lines( $c ) as $l ) {
				$keep[ self::fp( $l ) ] = true;
			}
		}
		$map = array_intersect_key( $map, $keep );
		ksort( $map );
		$wpdb->update( Db::t( 'quotes' ), array( 'costs' => $map ? (string) wp_json_encode( $map ) : null ), array( 'id' => (int) $id ) );
		return $map;
	}

	/**
	 * Alle regels van een inhoud: vaste regels, pakketregels en extra's.
	 *
	 * @param array $c Inhoud (ontwerp of versie).
	 * @return array[]
	 */
	public static function all_lines( array $c ) {
		$out = (array) ( $c['lines'] ?? array() );
		foreach ( (array) ( $c['packages'] ?? array() ) as $p ) {
			$out = array_merge( $out, (array) ( $p['lines'] ?? array() ) );
		}
		return array_merge( $out, (array) ( $c['extras'] ?? array() ) );
	}

	/* ------------------------------------------------------------------ lezen */

	/** Eén offerte. */
	public static function get( $id ) {
		global $wpdb;
		$q = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'quotes' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
		return $q ? $q : null;
	}

	/** Ontwerp van een offerte (genormaliseerd). */
	public static function draft( array $q ) {
		$d = json_decode( (string) $q['draft'], true );
		return self::normalize( is_array( $d ) ? $d : array() );
	}

	/** Offertes van een dossier (nieuwste eerst). */
	public static function for_dossier( $dossier_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'quotes' ) . ' WHERE dossier_id = %d ORDER BY id DESC', (int) $dossier_id ), ARRAY_A );
	}

	/**
	 * Lijst voor het beheer.
	 *
	 * @param string $status Status of ''.
	 * @return array
	 */
	public static function search( $status = '', $limit = 200 ) {
		global $wpdb;
		$where = '1=1';
		$args  = array();
		if ( 'expired' === $status ) {
			$where  = "q.status = 'sent' AND q.valid_until < %s";
			$args[] = wp_date( 'Y-m-d' );
		} elseif ( $status && isset( self::statuses()[ $status ] ) ) {
			$where  = 'q.status = %s';
			$args[] = $status;
		}
		$args[] = (int) $limit;
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT q.*, d.number AS dossier_number, c.first_name, c.last_name, c.company, c.email FROM ' . Db::t( 'quotes' ) . ' q
				JOIN ' . Db::t( 'dossiers' ) . ' d ON d.id = q.dossier_id JOIN ' . Db::t( 'contacts' ) . ' c ON c.id = d.contact_id
				WHERE ' . $where . ' ORDER BY q.updated_gmt DESC, q.id DESC LIMIT %d',
				$args
			),
			ARRAY_A
		);
	}

	/** Status om te tonen (verlopen berekend). */
	public static function shown_status( array $q ) {
		if ( 'sent' === $q['status'] && $q['valid_until'] && $q['valid_until'] < wp_date( 'Y-m-d' ) ) {
			return 'expired';
		}
		return $q['status'];
	}

	/** Alle versies (zonder inhoud te decoderen). */
	public static function versions( $quote_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'quote_versions' ) . ' WHERE quote_id = %d ORDER BY version DESC', (int) $quote_id ), ARRAY_A );
	}

	/**
	 * Eén versie met gedecodeerde inhoud en integriteitscontrole.
	 *
	 * @return array|null Rij + 'data' (array) + 'intact' (hash klopt).
	 */
	public static function version( $quote_id, $version ) {
		global $wpdb;
		$v = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'quote_versions' ) . ' WHERE quote_id = %d AND version = %d', (int) $quote_id, (int) $version ), ARRAY_A );
		if ( ! $v ) {
			return null;
		}
		$v['data']   = json_decode( (string) $v['content'], true ) ?: array();
		$v['intact'] = hash_equals( (string) $v['sha256'], hash( 'sha256', (string) $v['content'] ) );
		return $v;
	}

	/** Akkoorden en weigeringen van een offerte (nieuwste eerst). */
	public static function approvals( $quote_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'approvals' ) . " WHERE subject_type = 'quote' AND subject_id = %d ORDER BY id DESC", (int) $quote_id ), ARRAY_A );
	}

	/** Beslissing over één versie (of null). */
	public static function decision( $quote_id, $version ) {
		global $wpdb;
		$a = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'approvals' ) . " WHERE subject_type = 'quote' AND subject_id = %d AND version = %d ORDER BY id ASC LIMIT 1", (int) $quote_id, (int) $version ), ARRAY_A );
		return $a ? $a : null;
	}

	/** Klantlink-token van een offerte ('' als er nog geen is). */
	public static function token( array $q ) {
		return Crypto::open( (string) $q['token_enc'] );
	}

	/**
	 * Offerte bij een klantlink.
	 *
	 * @param string $token Token.
	 * @return array|null
	 */
	public static function by_token( $token ) {
		global $wpdb;
		$token = (string) $token;
		if ( ! preg_match( '/^[A-Za-z0-9_-]{20,80}$/', $token ) ) {
			return null;
		}
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'quotes' ) . ' WHERE token_hash = %s', hash( 'sha256', $token ) ) );
		return $id ? self::get( (int) $id ) : null;
	}

	/** Klantpagina. */
	public static function url( $token ) {
		$page = (int) Util::setting( 'page_quote' );
		if ( $page && 'publish' === get_post_status( $page ) ) {
			return add_query_arg( \Zeplanix\Flow\Core\Qv::QUOTE, rawurlencode( (string) $token ), get_permalink( $page ) );
		}
		// Geen pagina (verwijderd): eigen eenvoudige pagina (voorkantadres via Front\Router).
		return \Zeplanix\Flow\Front\Router::url( 'quote', $token );
	}

	/** Pdf voor de klant (token is het bewijs). */
	public static function pdf_url( $token, $version ) {
		return \Zeplanix\Flow\Front\Router::url( 'quote-pdf', $token, array( \Zeplanix\Flow\Front\Router::VER => (int) $version ) );
	}

	/** Is een versie verlopen (geldig-tot vóór vandaag in de tijdzone van de site)? */
	public static function expired( array $content ) {
		$until = (string) ( $content['valid_until'] ?? '' );
		return '' !== $until && $until < wp_date( 'Y-m-d' );
	}

	/** Is het ontwerp gewijzigd sinds de laatst verstuurde versie? */
	public static function dirty( array $q ) {
		if ( (int) $q['current_version'] < 1 ) {
			return true;
		}
		$v = self::version( (int) $q['id'], (int) $q['current_version'] );
		return ! $v || ( $v['data']['source_sha'] ?? '' ) !== hash( 'sha256', self::canonical( self::draft( $q ) ) );
	}

	/* ------------------------------------------------------------------ schrijven */

	/**
	 * Nieuwe offerte (ontwerp) voor een dossier.
	 *
	 * @param int    $dossier_id Dossier.
	 * @param string $title      Titel (standaard: onderwerp van het dossier).
	 * @return int|\WP_Error
	 */
	public static function create( $dossier_id, $title = '' ) {
		global $wpdb;
		$d = Dossiers::get( (int) $dossier_id );
		if ( ! $d ) {
			return new \WP_Error( 'dossier', __( 'File not found.', 'zeplanix-flow' ) );
		}
		$number = Util::next_number( 'quote' );
		if ( is_wp_error( $number ) ) {
			return $number;
		}
		$draft = self::normalize(
			array(
				'title'       => '' !== $title ? $title : $d['title'],
				'valid_until' => ( new \DateTimeImmutable( 'today', wp_timezone() ) )->modify( '+30 days' )->format( 'Y-m-d' ),
			)
		);
		$now = Db::now();
		$ok  = $wpdb->insert(
			Db::t( 'quotes' ),
			array(
				'dossier_id'  => (int) $dossier_id,
				'number'      => $number,
				'status'      => 'draft',
				'title'       => $draft['title'],
				'draft'       => self::canonical( $draft ),
				'valid_until' => $draft['valid_until'],
				'created_by'  => get_current_user_id() ? get_current_user_id() : null,
				'created_gmt' => $now,
				'updated_gmt' => $now,
			)
		);
		if ( ! $ok ) {
			return new \WP_Error( 'db', __( 'The change could not be saved. Nothing was changed.', 'zeplanix-flow' ) );
		}
		$id = (int) $wpdb->insert_id;
		Util::audit( (int) $dossier_id, 'quote.created', array( 'number' => $number ), 'quote', $id );
		return $id;
	}

	/**
	 * Ontwerp en interne notitie bewaren. Verstuurde versies blijven ongewijzigd.
	 *
	 * @param int        $id    Offerte.
	 * @param array      $draft Ontwerp (ruw).
	 * @param string|null $note Interne notitie (null = ongewijzigd).
	 * @return array|\WP_Error Genormaliseerd ontwerp.
	 */
	public static function save_draft( $id, array $draft, $note = null, $remind = null ) {
		global $wpdb;
		$q = self::get( $id );
		if ( ! $q ) {
			return new \WP_Error( 'quote', __( 'Quote not found.', 'zeplanix-flow' ) );
		}
		$n   = self::normalize( $draft );
		$row = array(
			'draft'       => self::canonical( $n ),
			'title'       => $n['title'],
			'updated_gmt' => Db::now(),
		);
		if ( 'draft' === $q['status'] ) {
			$row['valid_until'] = $n['valid_until'] ? $n['valid_until'] : null;
		}
		if ( null !== $note ) {
			$row['internal_note'] = \Zeplanix\Flow\Core\Str::sub( sanitize_textarea_field( (string) $note ), 0, 5000 );
		}
		if ( null !== $remind ) {
			// E16: herinneren na … dagen voor deze offerte (leeg of 0 = de standaard van de automatisering), hoogstens 60.
			$row['remind_after_days'] = max( 0, min( 60, (int) $remind ) );
		}
		$wpdb->update( Db::t( 'quotes' ), $row, array( 'id' => (int) $id ) );
		if ( (string) $q['draft'] !== $row['draft'] ) {
			Util::audit( (int) $q['dossier_id'], 'quote.edited', array(), 'quote', (int) $id );
		}
		return $n;
	}

	/**
	 * Controle vóór versturen.
	 *
	 * @param array $n Genormaliseerd ontwerp.
	 * @return true|\WP_Error
	 */
	public static function validate( array $n ) {
		if ( '' === $n['title'] ) {
			return new \WP_Error( 'title', __( 'Give the quote a title.', 'zeplanix-flow' ) );
		}
		$count = count( $n['lines'] );
		foreach ( $n['packages'] as $p ) {
			$count += count( $p['lines'] );
		}
		if ( ! $count ) {
			return new \WP_Error( 'lines', __( 'Add at least one line to the quote.', 'zeplanix-flow' ) );
		}
		if ( '' === $n['valid_until'] ) {
			return new \WP_Error( 'valid', __( 'Enter a valid-until date.', 'zeplanix-flow' ) );
		}
		if ( self::expired( $n ) ) {
			return new \WP_Error( 'valid', __( 'The valid-until date is in the past.', 'zeplanix-flow' ) );
		}
		foreach ( self::options( $n ) as $o ) {
			if ( $o['totals']['incl'] < 0 ) {
				return new \WP_Error( 'negative', __( 'The total of an option cannot be negative.', 'zeplanix-flow' ) );
			}
		}
		return true;
	}

	/**
	 * Vaste inhoud van een versie: het ontwerp + klant, zaak, nummer en totalen. Nooit de interne notitie.
	 *
	 * @param array $q       Offerte.
	 * @param array $n       Genormaliseerd ontwerp.
	 * @param int   $version Versienummer.
	 * @return array
	 */
	public static function snapshot( array $q, array $n, $version ) {
		$d       = Dossiers::get( (int) $q['dossier_id'] );
		$options = array();
		foreach ( self::options( $n ) as $o ) {
			$options[] = array(
				'key'    => $o['key'],
				'name'   => $o['name'],
				'totals' => $o['totals'],
			);
		}
		return array(
			'format'      => 1,
			'number'      => $q['number'],
			'version'     => (int) $version,
			'issued'      => wp_date( 'Y-m-d' ),
			'currency'    => 'EUR',
			'title'       => $n['title'],
			'intro'       => $n['intro'],
			'valid_until' => $n['valid_until'],
			'company'     => array( 'name' => (string) Util::setting( 'company' ) ),
			'customer'    => array(
				'name'     => trim( ( $d['first_name'] ?? '' ) . ' ' . ( $d['last_name'] ?? '' ) ),
				'company'  => (string) ( $d['company'] ?? '' ),
				'email'    => (string) ( $d['email'] ?? '' ),
				'phone'    => (string) ( $d['phone'] ?? '' ),
				'street'   => (string) ( $d['street'] ?? '' ),
				'postcode' => (string) ( $d['postcode'] ?? '' ),
				'city'     => (string) ( $d['city'] ?? '' ),
			),
			'dossier'     => (string) ( $d['number'] ?? '' ),
			'lines'       => $n['lines'],
			'packages'    => $n['packages'],
			'extras'      => $n['extras'],
			'options'     => $options,
			'source_sha'  => hash( 'sha256', self::canonical( $n ) ),
		);
	}

	/**
	 * Versturen: bevriest het ontwerp als nieuwe versie (als het gewijzigd is), maakt de klantlink, registreert de pdf
	 * en mailt de klant. Ongewijzigd opnieuw versturen maakt geen nieuwe versie (hoogstens één herinnering per dag).
	 *
	 * @param int $id Offerte.
	 * @return array|\WP_Error [ version, new, token, mail ]
	 */
	public static function send( $id ) {
		global $wpdb;
		$q = self::get( $id );
		if ( ! $q ) {
			return new \WP_Error( 'quote', __( 'Quote not found.', 'zeplanix-flow' ) );
		}
		$n  = self::draft( $q );
		$ok = self::validate( $n );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$token = self::token( $q );
		if ( ! self::dirty( $q ) ) { // Niets gewijzigd: zelfde versie, eventueel opnieuw mailen.
			if ( 'sent' !== $q['status'] ) {
				return new \WP_Error( 'unchanged', __( 'Nothing changed since the last version. Change the quote first.', 'zeplanix-flow' ) );
			}
			if ( '' === $token ) {
				$token = self::new_token( (int) $id );
			}
			$mail = self::mail_sent( self::get( $id ), (int) $q['current_version'], $token, true );
			return array( 'version' => (int) $q['current_version'], 'new' => false, 'token' => $token, 'mail' => $mail );
		}
		$old     = (int) $q['current_version'];
		$version = $old + 1;
		$content = self::canonical( self::snapshot( $q, $n, $version ) );
		$sha     = hash( 'sha256', $content );
		$first   = self::options( $n )[0];
		$fresh   = '' === $token ? Util::token() : '';
		$now     = Db::now();
		$res     = Db::tx(
			function () use ( $wpdb, $q, $n, $version, $old, $content, $sha, $first, $fresh, $now ) {
				$ins = $wpdb->insert(
					Db::t( 'quote_versions' ),
					array(
						'quote_id'    => (int) $q['id'],
						'version'     => $version,
						'content'     => $content,
						'sha256'      => $sha,
						'total_cents' => (int) $first['totals']['incl'],
						'sent_gmt'    => $now,
						'created_by'  => get_current_user_id() ? get_current_user_id() : null,
						'created_gmt' => $now,
					)
				);
				if ( ! $ins ) {
					return new \WP_Error( 'version', 'version insert failed' );
				}
				$set  = 'current_version = %d, status = %s, valid_until = %s, updated_gmt = %s';
				$args = array( $version, 'sent', $n['valid_until'], $now );
				if ( '' !== $fresh ) {
					$set   .= ', token_hash = %s, token_enc = %s';
					$args[] = hash( 'sha256', $fresh );
					$args[] = Crypto::seal( $fresh );
				}
				$args[] = (int) $q['id'];
				$args[] = $old;
				// Voorwaarde op de oude versie: twee gelijktijdige verzendingen maken nooit twee keer dezelfde versie.
				$upd = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'quotes' ) . " SET {$set} WHERE id = %d AND current_version = %d", $args ) );
				if ( 1 !== (int) $upd ) {
					return new \WP_Error( 'race', 'quote changed' );
				}
				return true;
			}
		);
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'send', __( 'The quote could not be sent. Nothing was changed. Please try again.', 'zeplanix-flow' ) );
		}
		if ( '' !== $fresh ) {
			$token = $fresh;
		}
		// Dossier naar "Offerte"; een eerder akkoord (fase accepted) vraagt nu een nieuw akkoord.
		self::stage( (int) $q['dossier_id'], array( 'new', 'accepted' ), 'quote' );
		Util::audit( (int) $q['dossier_id'], 'quote.sent', array( 'version' => $version, 'sha256' => $sha ), 'quote', (int) $q['id'] );
		self::register_document( (int) $q['id'], $version, 'quote' );
		$mail = self::mail_sent( self::get( $id ), $version, $token, false );
		return array( 'version' => $version, 'new' => true, 'token' => $token, 'mail' => $mail );
	}

	/** Nieuwe klantlink (de oude werkt niet meer). */
	public static function new_token( $id ) {
		global $wpdb;
		$token = Util::token();
		$wpdb->update( Db::t( 'quotes' ), array( 'token_hash' => hash( 'sha256', $token ), 'token_enc' => Crypto::seal( $token ) ), array( 'id' => (int) $id ) );
		$q = self::get( $id );
		if ( $q ) {
			Util::audit( (int) $q['dossier_id'], 'quote.new_link', array(), 'quote', (int) $id );
		}
		return $token;
	}

	/**
	 * Dossierfase wisselen, alleen vanuit de verwachte fasen (oude fase als voorwaarde).
	 *
	 * @param int      $dossier_id Dossier.
	 * @param string[] $from       Toegelaten huidige fasen.
	 * @param string   $to         Nieuwe fase.
	 */
	public static function stage( $dossier_id, array $from, $to ) {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'dossiers' ) . " SET stage = %s, updated_gmt = %s WHERE id = %d AND stage IN ({$in})", array_merge( array( $to, Db::now(), (int) $dossier_id ), $from ) ) );
	}

	/* ------------------------------------------------------------------ klant beslist */

	/**
	 * Handtekening uit streken (logische coördinaten 600×200) → SVG. Te weinig inkt → fout.
	 *
	 * @param mixed $strokes JSON-tekst of array: [[x,y,x,y,…], …].
	 * @return string|\WP_Error
	 */
	public static function signature_svg( $strokes ) {
		if ( is_string( $strokes ) ) {
			$strokes = json_decode( $strokes, true );
		}
		$err = new \WP_Error( 'signature', __( 'Please sign in the box.', 'zeplanix-flow' ), array( 'fields' => array( 'signature' ) ) );
		if ( ! is_array( $strokes ) || ! $strokes || count( $strokes ) > 80 ) {
			return $err;
		}
		$paths  = array();
		$points = 0;
		$length = 0.0;
		foreach ( $strokes as $s ) {
			if ( ! is_array( $s ) || count( $s ) < 2 || count( $s ) > 4000 ) {
				return $err;
			}
			$s   = array_values( $s );
			$d   = '';
			$px  = null;
			$py  = null;
			$cnt = count( $s ) - ( count( $s ) % 2 );
			for ( $i = 0; $i < $cnt; $i += 2 ) {
				if ( ! is_numeric( $s[ $i ] ) || ! is_numeric( $s[ $i + 1 ] ) ) {
					return $err;
				}
				$x  = max( 0, min( self::SIG_W, (int) round( (float) $s[ $i ] ) ) );
				$y  = max( 0, min( self::SIG_H, (int) round( (float) $s[ $i + 1 ] ) ) );
				$d .= ( '' === $d ? 'M' : 'L' ) . $x . ' ' . $y;
				if ( null !== $px ) {
					$length += sqrt( ( $x - $px ) ** 2 + ( $y - $py ) ** 2 );
				}
				$px = $x;
				$py = $y;
				++$points;
			}
			$paths[] = $d;
		}
		if ( $points > 12000 || $length < 40 ) {
			return $err;
		}
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . self::SIG_W . ' ' . self::SIG_H . '" width="' . self::SIG_W . '" height="' . self::SIG_H . '"><path d="' . implode( '', $paths ) . '" fill="none" stroke="#14203c" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg>';
	}

	/**
	 * Streken terug uit een door ons gemaakte SVG (voor de pdf).
	 *
	 * @param string $svg SVG.
	 * @return array[] Lijst van [x,y,x,y,…].
	 */
	public static function signature_strokes( $svg ) {
		if ( ! preg_match( '/ d="([MLml0-9 .\-]+)"/', (string) $svg, $m ) ) {
			return array();
		}
		$out = array();
		foreach ( preg_split( '/M/', $m[1], -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
			$nums = array();
			foreach ( preg_split( '/L/', $part ) as $pt ) {
				$xy = preg_split( '/\s+/', trim( $pt ) );
				if ( 2 === count( $xy ) ) {
					$nums[] = (float) $xy[0];
					$nums[] = (float) $xy[1];
				}
			}
			if ( $nums ) {
				$out[] = $nums;
			}
		}
		return $out;
	}

	/**
	 * Akkoord of weigering door de klant. Idempotent: per versie hoogstens één beslissing (unieke sleutel).
	 *
	 * @param string $token    Klantlink.
	 * @param int    $version  Versie die de klant zag.
	 * @param string $decision accepted|declined.
	 * @param array  $in       option, extras[], name, signature (streken), reason.
	 * @return array|\WP_Error [ approval_id, repeated, total ]
	 */
	public static function decide( $token, $version, $decision, array $in ) {
		global $wpdb;
		$q = self::by_token( $token );
		if ( ! $q ) {
			return self::err( 'token', __( 'This link is no longer valid.', 'zeplanix-flow' ), array(), 404 );
		}
		$decision = 'declined' === $decision ? 'declined' : 'accepted';
		$version  = (int) $version;
		$current  = (int) $q['current_version'];
		if ( $current < 1 ) {
			return self::err( 'draft', __( 'This quote is not available yet.', 'zeplanix-flow' ), array(), 404 );
		}
		// Een oudere versie: nooit (opnieuw) beslissen; een eerder akkoord blijft wel geldig voor die versie.
		if ( $version !== $current ) {
			return self::err( 'stale', __( 'This quote was changed in the meantime. Please review the new version before you decide.', 'zeplanix-flow' ), array(), 409 );
		}
		// Bestaat er al een beslissing voor deze versie? Dan nooit een tweede record (dubbelklik, tweede tabblad).
		$prev = self::decision( (int) $q['id'], $version );
		if ( $prev ) {
			if ( $prev['decision'] === $decision ) {
				return array( 'approval_id' => (int) $prev['id'], 'repeated' => true, 'total' => (int) $prev['total_cents'] );
			}
			return self::err( 'decided', 'accepted' === $prev['decision'] ? __( 'You already approved this version of the quote.', 'zeplanix-flow' ) : __( 'You already declined this version of the quote.', 'zeplanix-flow' ), array(), 409 );
		}
		$v = self::version( (int) $q['id'], $version );
		if ( ! $v || ! $v['intact'] ) {
			return self::err( 'version', __( 'This quote cannot be approved online. Please contact us.', 'zeplanix-flow' ), array(), 409 );
		}
		$c       = $v['data'];
		$details = array();
		$total   = 0;
		$choice  = null;
		$svg     = null;
		$name    = '';
		$comment = null;
		if ( 'accepted' === $decision ) {
			if ( self::expired( $c ) ) {
				return self::err( 'expired', __( 'This quote has expired and can no longer be approved. Please contact us for a new quote.', 'zeplanix-flow' ), array(), 410 );
			}
			$opts   = self::options( $c );
			$option = (string) ( $in['option'] ?? '' );
			if ( 1 === count( $opts ) && '' === $option ) {
				$option = $opts[0]['key'];
			}
			$extras = isset( $in['extras'] ) && is_array( $in['extras'] ) ? array_map( 'sanitize_key', $in['extras'] ) : array();
			$calc   = self::compute( $c, $option, $extras );
			if ( is_wp_error( $calc ) ) {
				return $calc;
			}
			$name = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) ), 0, 190 );
			if ( \Zeplanix\Flow\Core\Str::len( $name ) < 2 ) {
				return self::err( 'name', __( 'Type your full name.', 'zeplanix-flow' ), array( 'name' ) );
			}
			$svg = self::signature_svg( $in['signature'] ?? '' );
			if ( is_wp_error( $svg ) ) {
				return $svg;
			}
			$choice  = $calc['option']['key'];
			$total   = (int) $calc['totals']['incl'];
			$details = array(
				'option'      => $choice,
				'option_name' => $calc['option']['name'],
				'extras'      => wp_list_pluck( $calc['extras'], 'key' ),
				'extra_names' => wp_list_pluck( $calc['extras'], 'desc' ),
				'totals'      => $calc['totals'],
			);
		} else {
			$comment = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_textarea_field( (string) ( $in['reason'] ?? '' ) ) ), 0, 2000 );
			if ( \Zeplanix\Flow\Core\Str::len( $comment ) < 3 ) {
				return self::err( 'reason', __( 'Tell us briefly why, so we can improve our offer.', 'zeplanix-flow' ), array( 'reason' ) );
			}
			$name = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) ), 0, 190 );
		}
		$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
		$now = Db::now();
		$res = Db::tx(
			function () use ( $wpdb, $q, $version, $v, $decision, $choice, $name, $svg, $comment, $ua, $details, $total, $now ) {
				$ins = $wpdb->query(
					$wpdb->prepare(
						'INSERT IGNORE INTO ' . Db::t( 'approvals' ) . ' (dossier_id, subject_type, subject_id, version, sha256, decision, choice, signer_name, signature, comment, ip_hash, user_agent, details, total_cents, idem_key, created_gmt) VALUES (%d, %s, %d, %d, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s)',
						(int) $q['dossier_id'],
						'quote',
						(int) $q['id'],
						$version,
						$v['sha256'],
						$decision,
						(string) $choice,
						$name,
						(string) $svg,
						(string) $comment,
						Util::ip_hash(),
						$ua,
						(string) wp_json_encode( $details ),
						$total,
						self::idem( (int) $q['id'], $version ),
						$now
					)
				);
				if ( 1 !== (int) $ins ) {
					return 'duplicate';
				}
				$aid = (int) $wpdb->insert_id;
				if ( 'accepted' === $decision ) {
					$upd = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'quotes' ) . " SET status = 'accepted', accepted_version = %d, accepted_option = %s, updated_gmt = %s WHERE id = %d AND current_version = %d AND status = 'sent'", $version, (string) $choice, $now, (int) $q['id'], $version ) );
				} else {
					$upd = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'quotes' ) . " SET status = 'declined', updated_gmt = %s WHERE id = %d AND current_version = %d AND status = 'sent'", $now, (int) $q['id'], $version ) );
				}
				if ( 1 !== (int) $upd ) {
					return new \WP_Error( 'stale', 'quote changed' ); // Intussen nieuwe versie: alles terug.
				}
				return $aid;
			}
		);
		if ( 'duplicate' === $res ) { // Gelijktijdige dubbelklik: het eerste verzoek won.
			$prev = self::decision( (int) $q['id'], $version );
			if ( $prev && $prev['decision'] === $decision ) {
				return array( 'approval_id' => (int) $prev['id'], 'repeated' => true, 'total' => (int) $prev['total_cents'] );
			}
			return self::err( 'decided', __( 'A decision was already recorded for this version.', 'zeplanix-flow' ), array(), 409 );
		}
		if ( is_wp_error( $res ) ) {
			return self::err( 'stale', __( 'This quote was changed in the meantime. Please review the new version before you decide.', 'zeplanix-flow' ), array(), 409 );
		}
		$did = (int) $q['dossier_id'];
		if ( 'accepted' === $decision ) {
			self::stage( $did, array( 'new', 'quote' ), 'accepted' );
			Util::audit( $did, 'quote.accepted', array( '_actor' => 'client', 'version' => $version, 'option' => $choice, 'total' => $total, 'sha256' => $v['sha256'] ), 'quote', (int) $q['id'] );
			self::register_document( (int) $q['id'], $version, 'quote_signed' );
			self::mail_accepted( self::get( (int) $q['id'] ), $version, (int) $res );
		} else {
			Util::audit( $did, 'quote.declined', array( '_actor' => 'client', 'version' => $version ), 'quote', (int) $q['id'] );
			self::mail_declined( self::get( (int) $q['id'] ), $version, (string) $comment );
		}
		return array( 'approval_id' => (int) $res, 'repeated' => false, 'total' => $total );
	}

	/** Unieke sleutel: één beslissing per offerteversie. */
	public static function idem( $quote_id, $version ) {
		return hash( 'sha256', 'quote:' . (int) $quote_id . ':v' . (int) $version );
	}

	/** Fout met veldlijst en HTTP-status. */
	private static function err( $code, $msg, array $fields = array(), $status = 400 ) {
		return new \WP_Error( $code, $msg, array( 'fields' => $fields, 'status' => $status ) );
	}

	/* ------------------------------------------------------------------ documenten */

	/**
	 * Pdf van een versie (met akkoordblok als die versie aanvaard is). Deterministisch.
	 *
	 * @param int  $quote_id Offerte.
	 * @param int  $version  Versie (0 = voorbeeld van het huidige ontwerp, met "Draft").
	 * @return string|\WP_Error Bytes.
	 */
	public static function pdf( $quote_id, $version ) {
		$q = self::get( $quote_id );
		if ( ! $q ) {
			return new \WP_Error( 'quote', __( 'Quote not found.', 'zeplanix-flow' ) );
		}
		if ( 0 === (int) $version ) {
			$c = self::snapshot( $q, self::draft( $q ), (int) $q['current_version'] + 1 );
			return QuotePdf::render( $c, null, true );
		}
		$v = self::version( (int) $quote_id, (int) $version );
		if ( ! $v ) {
			return new \WP_Error( 'version', __( 'Version not found.', 'zeplanix-flow' ) );
		}
		$a = self::decision( (int) $quote_id, (int) $version );
		return QuotePdf::render( $v['data'], $a && 'accepted' === $a['decision'] ? $a : null, false, (string) $v['sha256'], strtotime( $v['sent_gmt'] . ' UTC' ) );
	}

	/**
	 * Pdf vastleggen in de beschermde map + rij in documents (vaste sha256). Idempotent per versie en type.
	 *
	 * @param int    $quote_id Offerte.
	 * @param int    $version  Versie.
	 * @param string $type     quote|quote_signed.
	 * @return int Document-id (0 bij een fout; de fout staat in de audit).
	 */
	public static function register_document( $quote_id, $version, $type ) {
		global $wpdb;
		$q = self::get( $quote_id );
		$v = $q ? self::version( (int) $quote_id, (int) $version ) : null;
		if ( ! $v ) {
			return 0;
		}
		$have = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'documents' ) . " WHERE subject_type = 'quote' AND subject_id = %d AND version = %d AND type = %s", (int) $quote_id, (int) $version, $type ) );
		if ( $have ) {
			return $have;
		}
		$pdf = self::pdf( (int) $quote_id, (int) $version );
		if ( is_wp_error( $pdf ) ) {
			Util::audit( (int) $q['dossier_id'], 'document.failed', array( 'type' => $type, 'version' => (int) $version ), 'quote', (int) $quote_id );
			return 0;
		}
		$dir = Files::base_dir() . '/' . (int) $q['dossier_id'];
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		Files::protect( $dir );
		$rel  = (int) $q['dossier_id'] . '/' . Util::token( 16 ) . '.pdf';
		$file = file_put_contents( Files::base_dir() . '/' . $rel, $pdf ) ? $rel : '';
		$num  = Util::next_number( 'document' );
		if ( is_wp_error( $num ) ) {
			$num = $q['number'] . '-' . $type;
		}
		$wpdb->insert(
			Db::t( 'documents' ),
			array(
				'dossier_id'   => (int) $q['dossier_id'],
				'type'         => $type,
				'number'       => $num,
				'subject_type' => 'quote',
				'subject_id'   => (int) $quote_id,
				'version'      => (int) $version,
				'title'        => \Zeplanix\Flow\Core\Str::sub( $q['number'] . ' · ' . $v['data']['title'], 0, 190 ),
				'content'      => (string) $v['content'],
				'sha256'       => hash( 'sha256', $pdf ),
				'file'         => $file,
				'status'       => 'quote_signed' === $type ? 'signed' : 'sent',
				'sent_gmt'     => Db::now(),
				'created_by'   => get_current_user_id() ? get_current_user_id() : null,
				'created_gmt'  => Db::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Vastgelegde pdf-bytes van een versie: de ondertekende als die er is, anders de verstuurde.
	 * Ontbreekt het bestand, dan wordt opnieuw opgebouwd (zelfde inhoud → zelfde bytes).
	 *
	 * @return string|\WP_Error
	 */
	public static function document_bytes( $quote_id, $version ) {
		global $wpdb;
		$doc = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'documents' ) . " WHERE subject_type = 'quote' AND subject_id = %d AND version = %d ORDER BY CASE WHEN type = 'quote_signed' THEN 0 ELSE 1 END, id DESC LIMIT 1", (int) $quote_id, (int) $version ), ARRAY_A );
		if ( $doc && $doc['file'] ) {
			$path = Files::path( $doc['file'] );
			if ( $path ) {
				$bytes = (string) file_get_contents( $path );
				if ( hash_equals( (string) $doc['sha256'], hash( 'sha256', $bytes ) ) ) {
					return $bytes;
				}
			}
		}
		return self::pdf( (int) $quote_id, (int) $version );
	}

	/** Documenten van een offerte. */
	public static function documents( $quote_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, type, number, version, sha256, file, status, created_gmt FROM ' . Db::t( 'documents' ) . " WHERE subject_type = 'quote' AND subject_id = %d ORDER BY id DESC", (int) $quote_id ), ARRAY_A );
	}

	/** Pdf naar de browser sturen. */
	public static function stream_pdf( $bytes, $filename ) {
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		header( 'Content-Disposition: inline; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binaire pdf.
		exit;
	}

	/* ------------------------------------------------------------------ mails (nooit de interne notitie) */

	/** Knop in een mail. */
	private static function button( $url, $label ) {
		return '<p><a href="' . esc_url( $url ) . '" style="display:inline-block;margin:4px 0;padding:11px 18px;border-radius:999px;background:#0e7c66;color:#fff;font-weight:600;text-decoration:none">' . esc_html( $label ) . '</a></p>';
	}

	/** Offerte verstuurd (of herinnering bij ongewijzigd opnieuw versturen: hoogstens één per dag). */
	private static function mail_sent( array $q, $version, $token, $reminder ) {
		$m = self::compose_sent( $q, $version, $token, $reminder );
		if ( ! $m ) {
			return 'invalid';
		}
		return Mailer::once( $m['key'], (int) $q['dossier_id'], 'quote_sent', $m['to'], $m['subject'], $m['html'] );
	}

	/**
	 * Mail met de offerte (of een herinnering) opstellen zonder te versturen.
	 *
	 * @param array  $q        Offerte.
	 * @param int    $version  Versie.
	 * @param string $token    Klantlink.
	 * @param bool   $reminder Herinnering (hoogstens één per dag).
	 * @return array|null [ to, subject, html, key ]
	 */
	public static function compose_sent( array $q, $version, $token, $reminder, $expiry = false ) {
		$d = Dossiers::get( (int) $q['dossier_id'] );
		$v = self::version( (int) $q['id'], (int) $version );
		if ( ! $d || ! $v || ! is_email( (string) $d['email'] ) ) {
			return null;
		}
		$c     = $v['data'];
		$hello = '' !== trim( (string) $d['first_name'] ) ? sprintf( /* translators: %s: first name */ __( 'Hello %s,', 'zeplanix-flow' ), $d['first_name'] ) : __( 'Hello,', 'zeplanix-flow' );
		$html  = '<p>' . esc_html( $hello ) . '</p>';
		if ( $expiry ) {
			// E16: herinnering kort voor de offerte vervalt.
			$html .= '<p>' . esc_html( sprintf( /* translators: %s: date */ __( 'A short reminder: your quote is valid until %s. After that date we cannot guarantee the prices and planning. Would you like to go ahead? You can approve it online.', 'zeplanix-flow' ), self::date( $c['valid_until'] ) ) ) . '</p>';
		} elseif ( $reminder && ! empty( $v['sent_gmt'] ) ) {
			$html .= '<p>' . esc_html( sprintf( /* translators: %s: date */ __( 'On %s we sent you a quote. Have you had a chance to look at it? If you have any questions, just reply to this email.', 'zeplanix-flow' ), wp_date( get_option( 'date_format' ), strtotime( $v['sent_gmt'] . ' UTC' ) ) ) ) . '</p>';
		} elseif ( (int) $version > 1 ) {
			$html .= '<p>' . esc_html__( 'We have updated your quote. The new version replaces the previous one and needs your approval.', 'zeplanix-flow' ) . '</p>';
		} else {
			$html .= '<p>' . esc_html( sprintf( /* translators: %s: quote title */ __( 'Thank you for your request. Here is our quote for: %s.', 'zeplanix-flow' ), $c['title'] ) ) . '</p>';
		}
		if ( count( $c['packages'] ?? array() ) > 1 ) {
			$html .= '<p>' . esc_html__( 'You can choose the option that suits you best and approve the quote online.', 'zeplanix-flow' ) . '</p>';
		}
		$html .= '<p>' . esc_html( sprintf( /* translators: %s: date */ __( 'This quote is valid until %s.', 'zeplanix-flow' ), self::date( $c['valid_until'] ) ) ) . '</p>';
		$html .= self::button( self::url( $token ), __( 'View and approve the quote', 'zeplanix-flow' ) );
		$html .= '<p style="font-size:13px;color:#5e6b67">' . esc_html( $q['number'] . ' · ' . sprintf( /* translators: %d: version */ __( 'version %d', 'zeplanix-flow' ), (int) $version ) ) . '</p>';
		$subject = $expiry
			/* translators: 1: quote number, 2: date */
			? sprintf( __( 'Your quote %1$s is valid until %2$s', 'zeplanix-flow' ), $q['number'], self::date( $c['valid_until'] ) )
			/* translators: 1: quote number, 2: business name */
			: sprintf( __( 'Your quote %1$s from %2$s', 'zeplanix-flow' ), $q['number'], (string) Util::setting( 'company' ) );
		$key     = 'quote_sent:' . (int) $q['id'] . ':v' . (int) $version . ( $expiry ? ':x' . (string) $c['valid_until'] : ( $reminder ? ':r' . wp_date( 'Y-m-d' ) : '' ) );
		return array(
			'to'      => (string) $d['email'],
			'subject' => $subject,
			'html'    => $html,
			'key'     => $key,
		);
	}

	/** Bevestiging na akkoord: klant (met pdf-link) en zaak. */
	private static function mail_accepted( array $q, $version, $approval_id ) {
		global $wpdb;
		$d = Dossiers::get( (int) $q['dossier_id'] );
		$a = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'approvals' ) . ' WHERE id = %d', (int) $approval_id ), ARRAY_A );
		if ( ! $d || ! $a ) {
			return;
		}
		$det     = json_decode( (string) $a['details'], true ) ?: array();
		$summary = '<ul>';
		if ( ! empty( $det['option_name'] ) ) {
			$summary .= '<li>' . esc_html( sprintf( /* translators: %s: option name */ __( 'Option: %s', 'zeplanix-flow' ), $det['option_name'] ) ) . '</li>';
		}
		foreach ( (array) ( $det['extra_names'] ?? array() ) as $x ) {
			$summary .= '<li>' . esc_html( sprintf( /* translators: %s: extra */ __( 'Extra: %s', 'zeplanix-flow' ), strtok( (string) $x, "\n" ) ) ) . '</li>';
		}
		$summary .= '<li><strong>' . esc_html( sprintf( /* translators: %s: amount */ __( 'Total incl. VAT: %s', 'zeplanix-flow' ), self::money( (int) $a['total_cents'] ) ) ) . '</strong></li></ul>';
		$token    = self::token( $q );
		if ( is_email( (string) $d['email'] ) ) {
			$html = '<p>' . esc_html( '' !== trim( (string) $d['first_name'] ) ? sprintf( /* translators: %s: first name */ __( 'Hello %s,', 'zeplanix-flow' ), $d['first_name'] ) : __( 'Hello,', 'zeplanix-flow' ) ) . '</p>'
				. '<p>' . esc_html( sprintf( /* translators: %s: quote number */ __( 'Thank you! We have received your approval of quote %s.', 'zeplanix-flow' ), $q['number'] ) ) . '</p>'
				. $summary
				. '<p>' . esc_html__( 'We will contact you to plan the work.', 'zeplanix-flow' ) . '</p>';
			if ( '' !== $token ) {
				$html .= self::button( self::pdf_url( $token, $version ), __( 'Download the signed quote (PDF)', 'zeplanix-flow' ) );
			}
			/* translators: %s: quote number */
			Mailer::once( 'quote_accepted_client:' . (int) $q['id'] . ':v' . (int) $version, (int) $q['dossier_id'], 'quote_accepted', (string) $d['email'], sprintf( __( 'Confirmation: quote %s approved', 'zeplanix-flow' ), $q['number'] ), $html );
		}
		$biz  = (string) Util::setting( 'notify_email' );
		$html = '<p>' . esc_html( sprintf( /* translators: 1: customer, 2: quote number, 3: version */ __( '%1$s approved quote %2$s (version %3$d).', 'zeplanix-flow' ), $a['signer_name'], $q['number'], (int) $version ) ) . '</p>'
			. $summary
			. self::button( \Zeplanix\Flow\Core\Req::open_url( 'quote', (int) $q['id'] ), __( 'Open the quote and plan the work', 'zeplanix-flow' ) );
		/* translators: 1: quote number, 2: customer */
		Mailer::once( 'quote_accepted_biz:' . (int) $q['id'] . ':v' . (int) $version, (int) $q['dossier_id'], 'quote_accepted_biz', $biz, sprintf( __( 'Quote %1$s approved by %2$s', 'zeplanix-flow' ), $q['number'], Dossiers::display_name( $d ) ), $html );
	}

	/** Weigering: bericht aan de zaak met de reden. */
	private static function mail_declined( array $q, $version, $reason ) {
		$d = Dossiers::get( (int) $q['dossier_id'] );
		if ( ! $d ) {
			return;
		}
		$html = '<p>' . esc_html( sprintf( /* translators: 1: customer, 2: quote number, 3: version */ __( '%1$s declined quote %2$s (version %3$d).', 'zeplanix-flow' ), Dossiers::display_name( $d ), $q['number'], (int) $version ) ) . '</p>'
			. '<p><strong>' . esc_html__( 'Reason:', 'zeplanix-flow' ) . '</strong><br>' . nl2br( esc_html( $reason ) ) . '</p>'
			. self::button( \Zeplanix\Flow\Core\Req::open_url( 'quote', (int) $q['id'] ), __( 'Open the quote', 'zeplanix-flow' ) );
		/* translators: %s: quote number */
		Mailer::once( 'quote_declined_biz:' . (int) $q['id'] . ':v' . (int) $version, (int) $q['dossier_id'], 'quote_declined_biz', (string) Util::setting( 'notify_email' ), sprintf( __( 'Quote %s declined', 'zeplanix-flow' ), $q['number'] ), $html );
	}

	/** Datum (Y-m-d) in het formaat van de site. */
	public static function date( $ymd ) {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $ymd, wp_timezone() );
		return $d ? wp_date( get_option( 'date_format' ), $d->getTimestamp() ) : '';
	}

	/* ------------------------------------------------------------------ planning */

	/**
	 * Sleutel voor "Afspraak plannen": koppelt een boeking via de gewone boekingspagina aan dit dossier en deze offerte.
	 * Geldig 7 dagen, ondertekend met de salts.
	 *
	 * @param array $q Offerte.
	 * @return string
	 */
	public static function plan_key( array $q ) {
		$exp = time() + 7 * DAY_IN_SECONDS;
		return (int) $q['id'] . '.' . $exp . '.' . substr( hash_hmac( 'sha256', 'plan|' . (int) $q['id'] . '|' . (int) $q['dossier_id'] . '|' . $exp, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Sleutel controleren.
	 *
	 * @param string $key Sleutel.
	 * @return array|null Offerte.
	 */
	public static function check_plan_key( $key ) {
		if ( ! preg_match( '/^(\d+)\.(\d+)\.([a-f0-9]{32})$/', (string) $key, $m ) || (int) $m[2] < time() ) {
			return null;
		}
		$q = self::get( (int) $m[1] );
		if ( ! $q ) {
			return null;
		}
		$sig = substr( hash_hmac( 'sha256', 'plan|' . (int) $q['id'] . '|' . (int) $q['dossier_id'] . '|' . $m[2], wp_salt( 'auth' ) ), 0, 32 );
		return hash_equals( $sig, $m[3] ) ? $q : null;
	}

	/**
	 * E18: dienst om te plannen uit een aanvaarde offerte. De regels van de keuze die de klant ondertekende (pakket met de
	 * vaste regels, dan de gekozen extra's), in de volgorde van de offerte; de eerste regel die naar een dienst in $allowed
	 * verwijst (online te boeken), wint. Niet aanvaard, versie aangetast of geen dienst: 0 (de klant kiest zelf).
	 *
	 * @param array $q       Offerte.
	 * @param int[] $allowed Diensten die gepland mogen worden.
	 * @return int Dienst (catalogus-id) of 0.
	 */
	public static function plan_item( array $q, array $allowed ) {
		$ver = (int) ( $q['accepted_version'] ?? 0 );
		if ( 'accepted' !== ( $q['status'] ?? '' ) || $ver < 1 ) {
			return 0;
		}
		$v = self::version( (int) $q['id'], $ver );
		$a = self::decision( (int) $q['id'], $ver );
		if ( ! $v || ! $v['intact'] || ! $a || 'accepted' !== $a['decision'] ) {
			return 0;
		}
		$det  = json_decode( (string) $a['details'], true );
		$det  = is_array( $det ) ? $det : array();
		$calc = self::compute( $v['data'], (string) ( $det['option'] ?? 'base' ), array_map( 'strval', (array) ( $det['extras'] ?? array() ) ) );
		if ( is_wp_error( $calc ) ) {
			return 0;
		}
		$allowed = array_map( 'intval', $allowed );
		foreach ( array_merge( $calc['option']['lines'], $calc['extras'] ) as $l ) {
			$id = (int) ( $l['item_id'] ?? 0 );
			if ( $id && in_array( $id, $allowed, true ) ) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * Link "Afspraak plannen": de gewone boekingspagina met de klantgegevens vooringevuld en de plansleutel.
	 * Zonder boekingspagina: de agenda.
	 *
	 * @param array $q Offerte.
	 * @return string
	 */
	public static function plan_url( array $q ) {
		$page = (int) Util::setting( 'page_booking' );
		if ( $page && 'publish' === get_post_status( $page ) ) {
			return add_query_arg( \Zeplanix\Flow\Core\Qv::PLAN, self::plan_key( $q ), get_permalink( $page ) );
		}
		return admin_url( 'admin.php?page=zeplanix-flow-agenda' );
	}
}
