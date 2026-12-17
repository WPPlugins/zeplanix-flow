<?php
/**
 * QR-servicekaarten (M8): een printbare kaart of sticker per adres, eventueel per toestel ("Condensatieketel zolder").
 * De QR-code wijst naar een eigen servicepagina van die kaart, niet rechtstreeks naar de klantomgeving.
 *
 * Waarom niet rechtstreeks: een sticker op een toestel wordt gescand door wie er toevallig staat (huurder, bezoeker,
 * volgende eigenaar). De klantomgeving toont offertes met prijzen, ondertekende werkbonnen en betaallinks. Daarom toont de
 * servicepagina alleen de bedrijfsnaam, het label, de datum van het laatste werk en de volgende onderhoudsmaand, met:
 * - een aanvraagformulier met het adres al ingevuld (onderhoud of herstelling);
 * - "Ik ben de klant: stuur mij mijn klantomgeving": de link gaat per e-mail naar het adres van het laatste dossier van de
 *   klant van de kaart (zie latest_dossier), nooit naar het scherm. Zo komt de klant met één scan in zijn klantomgeving,
 *   en een ander niet.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Crypto;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Pdf;
use Zeplanix\Flow\Core\Qr;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Servicekaarten.
 */
final class ServiceCards {

	/** Eén kaart. */
	public static function get( $id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT k.*, a.street, a.postcode, a.city FROM ' . Db::t( 'service_cards' ) . ' k LEFT JOIN ' . Db::t( 'addresses' ) . ' a ON a.id = k.address_id WHERE k.id = %d', (int) $id ), ARRAY_A );
		return $r ? $r : null;
	}

	/**
	 * Actieve kaarten van een adres.
	 *
	 * @param int $address_id Adres.
	 * @return array
	 */
	public static function for_address( $address_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'service_cards' ) . " WHERE address_id = %d AND status = 'active' ORDER BY id", (int) $address_id ), ARRAY_A );
	}

	/** Kaart bij een link (32 hextekens), alleen actief. */
	public static function by_token( $token ) {
		global $wpdb;
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{32}$/D', $token ) ) {
			return null;
		}
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'service_cards' ) . " WHERE token_hash = %s AND status = 'active'", hash( 'sha256', $token ) ) );
		return $id ? self::get( $id ) : null;
	}

	/** Link van de QR-code (kort gehouden: een kleinere code scant beter). */
	public static function url( $token ) {
		return \Zeplanix\Flow\Front\Router::url( 'card', $token );
	}

	/** Link van een opgeslagen kaart, of ''. */
	public static function link( array $k ) {
		$t = Crypto::open( (string) $k['token_enc'] );
		return preg_match( '/^[a-f0-9]{32}$/D', $t ) ? self::url( $t ) : '';
	}

	/** Geen toegang. */
	private static function denied() {
		return new \WP_Error( 'denied', __( 'You are not allowed to do this.', 'zeplanix-flow' ), array( 'status' => 403 ) );
	}

	/**
	 * Nieuwe kaart voor het adres van een dossier (planner). Formuliersleutel → dubbel versturen = één kaart.
	 *
	 * @param int    $dossier_id Dossier.
	 * @param string $label      Label (toestel, plaats), optioneel.
	 * @param string $form_key   Formuliersleutel.
	 * @return int|\WP_Error Kaart.
	 */
	public static function create( $dossier_id, $label, $form_key ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$d = Dossiers::get( (int) $dossier_id );
		if ( ! $d ) {
			return new \WP_Error( 'dossier', __( 'File not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		if ( ! $d['address_id'] || '' === trim( (string) $d['street'] . (string) $d['postcode'] ) ) {
			return new \WP_Error( 'address', __( 'This file has no address. A service card belongs to an address.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$form_key = preg_replace( '/[^a-zA-Z0-9-]/', '', (string) $form_key );
		if ( strlen( $form_key ) < 16 ) {
			return new \WP_Error( 'form', __( 'The form has expired. Reload the page and try again.', 'zeplanix-flow' ), array( 'status' => 400 ) );
		}
		$label = \Zeplanix\Flow\Core\Str::sub( trim( sanitize_text_field( (string) $label ) ), 0, 120 );
		$idem  = hash( 'sha256', 'card|' . (int) $d['id'] . '|' . $form_key );
		$had   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'service_cards' ) . ' WHERE idem_key = %s', $idem ) );
		if ( $had ) {
			return $had;
		}
		$token = Util::token( 16 );
		$enc   = Crypto::seal( $token );
		if ( '' === $enc ) {
			return new \WP_Error( 'crypto', __( 'The card could not be made. Nothing was changed. Please try again.', 'zeplanix-flow' ), array( 'status' => 500 ) );
		}
		$n = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . Db::t( 'service_cards' ) . " (address_id, contact_id, label, token_hash, token_enc, status, idem_key, created_by, created_gmt, updated_gmt) VALUES (%d, %d, %s, %s, %s, 'active', %s, %d, %s, %s)",
				(int) $d['address_id'],
				(int) $d['contact_id'],
				$label,
				hash( 'sha256', $token ),
				$enc,
				$idem,
				get_current_user_id(),
				Db::now(),
				Db::now()
			)
		);
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'service_cards' ) . ' WHERE idem_key = %s', $idem ) );
		if ( ! $id ) {
			return new \WP_Error( 'db', __( 'The card could not be made. Nothing was changed. Please try again.', 'zeplanix-flow' ), array( 'status' => 500 ) );
		}
		if ( 1 === (int) $n ) {
			Util::audit( (int) $d['id'], 'service_card.created', array( 'label' => $label ), 'service_card', $id );
		}
		return $id;
	}

	/**
	 * Kaart intrekken (planner): de QR-code werkt niet meer (bv. toestel vervangen, sticker verloren).
	 *
	 * @param int $id         Kaart.
	 * @param int $dossier_id Dossier (voor de geschiedenis).
	 * @return true|\WP_Error
	 */
	public static function revoke( $id, $dossier_id = 0 ) {
		global $wpdb;
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$k = self::get( $id );
		if ( ! $k ) {
			return new \WP_Error( 'card', __( 'Service card not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'service_cards' ) . " SET status = 'revoked', updated_gmt = %s WHERE id = %d AND status = 'active'", Db::now(), (int) $k['id'] ) );
		if ( $n ) {
			Util::audit( $dossier_id ? (int) $dossier_id : null, 'service_card.revoked', array( 'label' => $k['label'] ), 'service_card', (int) $k['id'] );
		}
		return true;
	}

	/**
	 * Adressen die als "dezelfde plaats" gelden: het adres van de kaart en, voor een andere klant op hetzelfde adres
	 * (nieuwe bewoner), adressen met dezelfde straat en postcode.
	 *
	 * @param array $k Kaart (met street, postcode).
	 * @return int[]
	 */
	private static function addresses( array $k ) {
		global $wpdb;
		$ids = array( (int) $k['address_id'] );
		if ( '' !== trim( (string) $k['street'] ) && '' !== trim( (string) $k['postcode'] ) ) {
			$more = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'addresses' ) . ' WHERE postcode = %s AND LOWER(TRIM(street)) = %s LIMIT 200', (string) $k['postcode'], \Zeplanix\Flow\Core\Str::lower( trim( (string) $k['street'] ) ) ) );
			$ids  = array_unique( array_merge( $ids, array_map( 'intval', $more ) ) );
		}
		return $ids;
	}

	/**
	 * Dossier voor "stuur mij mijn klantomgeving": het laatste (niet geannuleerde) dossier van de klant voor wie de kaart
	 * gemaakt is, bij voorkeur op dit adres. Niet zomaar het laatste dossier op het adres: elke aanvraag via de kaart (een
	 * bezoeker, een nieuwe bewoner) maakt een nieuw dossier, en dan kreeg de klant zelf zijn link niet meer. Heeft die klant
	 * geen dossier meer, dan het laatste dossier op het adres. De mail gaat altijd naar het e-mailadres van dat dossier.
	 *
	 * @param array $k Kaart.
	 * @return array|null
	 */
	public static function latest_dossier( array $k ) {
		global $wpdb;
		$ids = self::addresses( $k );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$t   = Db::t( 'dossiers' );
		$id  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE contact_id = %d AND stage <> 'cancelled' ORDER BY CASE WHEN address_id IN ({$in}) THEN 0 ELSE 1 END, id DESC LIMIT 1", array_merge( array( (int) $k['contact_id'] ), $ids ) ) );
		if ( ! $id ) {
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE address_id IN ({$in}) AND stage <> 'cancelled' ORDER BY id DESC LIMIT 1", $ids ) );
		}
		return $id ? Dossiers::get( $id ) : null;
	}

	/**
	 * Wat de servicepagina toont: geen persoonsgegevens, alleen de plaats (gemeente), het laatste werk en het volgende
	 * onderhoud.
	 *
	 * @param array $k Kaart.
	 * @return array{label:string,city:string,last:string,next:string,next_item:string}
	 */
	public static function info( array $k ) {
		global $wpdb;
		$ids  = self::addresses( $k );
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$last = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(w.finished_gmt) FROM ' . Db::t( 'workorders' ) . ' w JOIN ' . Db::t( 'dossiers' ) . " d ON d.id = w.dossier_id WHERE w.status = 'done' AND d.address_id IN ({$in})", $ids ) );
		$next = $wpdb->get_row( $wpdb->prepare( 'SELECT s.next_due, c.name FROM ' . Db::t( 'series' ) . ' s LEFT JOIN ' . Db::t( 'catalog' ) . " c ON c.id = s.item_id WHERE s.status = 'active' AND s.address_id IN ({$in}) ORDER BY s.next_due LIMIT 1", $ids ), ARRAY_A );
		return array(
			'label'     => (string) $k['label'],
			'city'      => (string) $k['city'],
			'last'      => '' !== $last ? wp_date( get_option( 'date_format' ), strtotime( $last . ' UTC' ) ) : '',
			'next'      => $next ? Series::month( $next['next_due'] ) : '',
			'next_item' => $next ? (string) $next['name'] : '',
		);
	}

	/**
	 * "Ik ben de klant": de link naar de klantomgeving van het dossier uit latest_dossier() mailen naar het e-mailadres
	 * van dat dossier. Hoogstens één mail per dag. Het antwoord op het scherm is altijd hetzelfde (verraadt niets).
	 *
	 * @param string $token Kaartlink.
	 * @return string sent|duplicate|none
	 */
	public static function send_portal( $token ) {
		$k = self::by_token( $token );
		$d = $k ? self::latest_dossier( $k ) : null;
		if ( ! $d ) {
			return 'none';
		}
		$out = ClientPortal::send_system( (int) $d['id'] );
		Util::audit( (int) $d['id'], 'service_card.portal_asked', array( '_actor' => 'client', 'card' => (int) $k['id'], 'mail' => $out ), 'service_card', (int) $k['id'] );
		return in_array( $out, array( 'sent', 'duplicate' ), true ) ? $out : 'none';
	}

	/**
	 * Aanvraag via de servicepagina: het gewone aanvraagformulier (zelfde controles, idempotent) met het adres van de kaart.
	 *
	 * @param string $token Kaartlink.
	 * @param array  $post  Formulier (met nonce, tijdstempel, formuliersleutel, toestemming).
	 * @return array|\WP_Error Resultaat van Requests::submit.
	 */
	public static function request( $token, array $post ) {
		$k = self::by_token( $token );
		if ( ! $k ) {
			return new \WP_Error( 'card', __( 'This service card is no longer valid. Please contact us.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$msg = trim( (string) wp_unslash( $post['message'] ?? '' ) );
		/* translators: %s: label of the service card */
		$pre  = '' !== (string) $k['label'] ? sprintf( __( 'Service card: %s', 'zeplanix-flow' ), $k['label'] ) : __( 'Service card', 'zeplanix-flow' );
		$post = array_merge(
			$post,
			array(
				'street'   => wp_slash( (string) $k['street'] ),
				'postcode' => wp_slash( (string) $k['postcode'] ),
				'city'     => wp_slash( (string) $k['city'] ),
				'form'     => 'service_card',
				'message'  => wp_slash( '' !== $msg ? $msg . "\n\n(" . $pre . ')' : '' ),
			)
		);
		return Requests::submit( $post, array(), false );
	}

	/* ------------------------------------------------------------------ printbare kaart */

	/**
	 * Vellen (E20). Maten in mm. cards10: tien kaarten van 85 × 55 mm, gecentreerd, met snijlijnen (zoals vroeger, zelfde
	 * bytes). Stickervellen: de gangbare A4-vellen met voorgestanste etiketten (marges en steek van het vel, geen
	 * snijlijnen); de inhoud blijft minstens 3 mm binnen de rand, omdat een printer een vel tot ±1 mm verschuift.
	 * qr = zijde van de QR-code incl. stille zone, qpad = afstand tot de rechterrand, tpad/ttop = begin van de tekst,
	 * hb = afstand van de onderste regel tot de onderrand, s = schaal van de letters.
	 *
	 * @return array<string,array>
	 */
	public static function formats() {
		return array(
			'cards10'    => array( 'n' => 10, 'w' => 85, 'h' => 55, 'cols' => 2, 'rows' => 5, 'left' => null, 'top' => null, 'px' => 85, 'py' => 55, 'cut' => true, 'qr' => 40, 'qpad' => 4, 'tpad' => 5, 'ttop' => 9, 'hb' => 5, 's' => 1.0 ),
			'stickers8'  => array( 'n' => 8, 'w' => 99.1, 'h' => 67.7, 'cols' => 2, 'rows' => 4, 'left' => 4.65, 'top' => 13.1, 'px' => 101.6, 'py' => 67.7, 'cut' => false, 'qr' => 52, 'qpad' => 5, 'tpad' => 6, 'ttop' => 11, 'hb' => 6, 's' => 1.1 ),
			'stickers21' => array( 'n' => 21, 'w' => 63.5, 'h' => 38.1, 'cols' => 3, 'rows' => 7, 'left' => 7.2, 'top' => 15.15, 'px' => 66.04, 'py' => 38.1, 'cut' => false, 'qr' => 31, 'qpad' => 3.5, 'tpad' => 4, 'ttop' => 6.5, 'hb' => 4, 's' => 0.72 ),
		);
	}

	/**
	 * Naam van een vel in de taal van de lezer.
	 *
	 * @param string $format Sleutel uit formats().
	 * @return string
	 */
	public static function format_label( $format ) {
		$f = self::formats()[ $format ] ?? null;
		if ( ! $f ) {
			return '';
		}
		$w = number_format_i18n( $f['w'], floor( $f['w'] ) == $f['w'] ? 0 : 1 ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- float tegen afgerond getal
		$h = number_format_i18n( $f['h'], floor( $f['h'] ) == $f['h'] ? 0 : 1 ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- float tegen afgerond getal
		return $f['cut']
			/* translators: 1: number of cards, 2: width, 3: height (millimetres) */
			? sprintf( _n( '%1$d card of %2$s × %3$s mm (cut lines)', '%1$d cards of %2$s × %3$s mm (cut lines)', $f['n'], 'zeplanix-flow' ), $f['n'], $w, $h )
			/* translators: 1: number of stickers, 2: width, 3: height (millimetres) */
			: sprintf( _n( '%1$d sticker of %2$s × %3$s mm', '%1$d stickers of %2$s × %3$s mm', $f['n'], 'zeplanix-flow' ), $f['n'], $w, $h );
	}

	/**
	 * Pdf met een vel kaarten of stickers op A4 (standaard tien kaarten van 85 × 55 mm met snijlijnen). Alleen planner.
	 *
	 * @param int    $id     Kaart.
	 * @param string $format Vel uit formats(); onbekend = cards10.
	 * @return string|\WP_Error Pdf-bytes.
	 */
	public static function pdf( $id, $format = 'cards10' ) {
		if ( ! Access::can_plan() ) {
			return self::denied();
		}
		$k = self::get( $id );
		if ( ! $k || 'active' !== $k['status'] ) {
			return new \WP_Error( 'card', __( 'Service card not found.', 'zeplanix-flow' ), array( 'status' => 404 ) );
		}
		$url = self::link( $k );
		$m   = '' !== $url ? Qr::matrix( $url ) : null;
		if ( ! $m ) {
			return new \WP_Error( 'qr', __( 'The QR code could not be made. Please try again.', 'zeplanix-flow' ), array( 'status' => 500 ) );
		}
		return self::render( $k, $m, $format );
	}

	/**
	 * Kaarten of stickers tekenen.
	 *
	 * @param array   $k      Kaart.
	 * @param int[][] $m      QR-matrix.
	 * @param string  $format Vel uit formats(); onbekend = cards10.
	 * @return string
	 */
	public static function render( array $k, array $m, $format = 'cards10' ) {
		$all = self::formats();
		$f   = $all[ $format ] ?? $all['cards10'];
		$mm  = 72 / 25.4;
		$cw  = $f['w'] * $mm;
		$ch  = $f['h'] * $mm;
		$px  = $f['px'] * $mm;
		$py  = $f['py'] * $mm;
		$x0  = null === $f['left'] ? ( Pdf::W - ( $f['cols'] - 1 ) * $px - $cw ) / 2 : $f['left'] * $mm;
		$y0  = null === $f['top'] ? ( Pdf::H - ( $f['rows'] - 1 ) * $py - $ch ) / 2 : $f['top'] * $mm;
		return Pdf::make(
			(string) Util::setting( 'company' ),
			0,
			function ( Pdf $pdf ) use ( $k, $m, $mm, $cw, $ch, $px, $py, $x0, $y0, $f ) {
				$pdf->add_page();
				if ( $f['cut'] ) { // Snijlijnen (alleen bij kaarten zonder tussenruimte: steek = maat).
					$grey = array( 205, 211, 209 );
					for ( $i = 0; $i <= $f['cols']; $i++ ) {
						$pdf->line( $x0 + $i * $cw, $y0 - 14, $x0 + $i * $cw, $y0 + $f['rows'] * $ch + 14, 0.3, $grey );
					}
					for ( $j = 0; $j <= $f['rows']; $j++ ) {
						$pdf->line( $x0 - 14, $y0 + $j * $ch, $x0 + $f['cols'] * $cw + 14, $y0 + $j * $ch, 0.3, $grey );
					}
				}
				$n    = count( $m );
				$side = $f['qr'] * $mm;
				$mod  = $side / ( $n + 8 );
				$runs = Qr::runs( $m );
				$s    = (float) $f['s'];
				$company = (string) Util::setting( 'company' );
				$label   = '' !== (string) $k['label'] ? (string) $k['label'] : __( 'Service card', 'zeplanix-flow' );
				for ( $r = 0; $r < $f['rows']; $r++ ) {
					for ( $c = 0; $c < $f['cols']; $c++ ) {
						$x  = $x0 + $c * $px;
						$y  = $y0 + $r * $py;
						$qx = $x + $cw - $side - $f['qpad'] * $mm;
						$qy = $y + ( $ch - $side ) / 2;
						foreach ( $runs as $run ) {
							$pdf->rect( $qx + ( $run[1] + 4 ) * $mod, $qy + ( $run[0] + 4 ) * $mod, $run[2] * $mod + 0.05, $mod + 0.05, array( 0, 0, 0 ) );
						}
						$tx  = $x + $f['tpad'] * $mm;
						$tw  = $qx - $tx - 2 * $mm;
						$ty  = $y + $f['ttop'] * $mm;
						$pdf->font( true, 9.5 * $s );
						foreach ( array_slice( $pdf->wrap( $company, $tw ), 0, 2 ) as $line ) {
							$pdf->text( $tx, $ty, $line, 'L', array( 23, 32, 29 ) );
							$ty += 11.5 * $s;
						}
						$ty += 3 * $s;
						$pdf->font( false, 8.5 * $s );
						foreach ( array_slice( $pdf->wrap( $label, $tw ), 0, 3 ) as $line ) {
							$pdf->text( $tx, $ty, $line, 'L', array( 23, 32, 29 ) );
							$ty += 10.5 * $s;
						}
						$pdf->font( false, 7 * $s );
						$hint = $pdf->wrap( __( 'Scan for maintenance or a repair', 'zeplanix-flow' ), $tw );
						$hy   = $y + $ch - $f['hb'] * $mm - ( count( $hint ) - 1 ) * 8.5 * $s;
						foreach ( $hint as $line ) {
							$pdf->text( $tx, $hy, $line, 'L', array( 14, 124, 102 ) );
							$hy += 8.5 * $s;
						}
					}
				}
			}
		);
	}

	/** Privacy: kaarten van een klant ongeldig en zonder label (unieke token → willekeurige hash, LL 11). */
	public static function erase( $contact_id ) {
		global $wpdb;
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'service_cards' ) . ' WHERE contact_id = %d', (int) $contact_id ) ) as $id ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'service_cards' ) . " SET token_hash = %s, token_enc = '', label = '', status = 'revoked', updated_gmt = %s WHERE id = %d", hash( 'sha256', 'erased|' . $id . '|' . wp_generate_password( 40, false ) ), Db::now(), (int) $id ) );
		}
	}
}
