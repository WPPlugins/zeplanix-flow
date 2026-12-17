<?php
/**
 * Opmaak van een offerteversie als pdf (met de eigen generator Core\Pdf).
 *
 * Gebruikt alleen de vaste inhoud van de versie en, als die versie aanvaard is, het akkoord. Nooit de interne notitie.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * Pdf-opmaak.
 */
final class QuotePdf {

	const L   = 50;
	const R   = 545.28;
	const TOP = 56;
	const BOT = 780;

	/** @var Pdf */
	private $pdf;

	/** @var float Huidige y (basislijn van de volgende regel). */
	private $y = 0;

	/** @var array Inhoud. */
	private $c;

	/** @var bool Voorbeeld van een ontwerp. */
	private $draft;

	/** @var string Hash van de versie. */
	private $sha;

	/**
	 * Pdf opbouwen.
	 *
	 * @param array      $c        Vaste inhoud van een versie.
	 * @param array|null $approval Akkoord (rij uit approvals) of null.
	 * @param bool       $draft    Ontwerp (watermerktekst "Draft").
	 * @param string     $sha      Sha256 van de versie (staat in de voettekst).
	 * @param int        $ts       Verzendtijd (metadata).
	 * @return string
	 */
	public static function render( array $c, $approval = null, $draft = false, $sha = '', $ts = 0 ) {
		return Pdf::make(
			( $c['number'] ?? '' ) . ' · ' . ( $c['title'] ?? '' ),
			(int) $ts,
			function ( Pdf $pdf ) use ( $c, $approval, $draft, $sha ) {
				$me        = new self();
				$me->c     = $c;
				$me->draft = (bool) $draft;
				$me->sha   = (string) $sha;
				$me->pdf   = $pdf;
				$me->build( $approval );
			}
		);
	}

	/** Volledige opbouw. */
	private function build( $approval ) {
		$p = $this->pdf;
		$c = $this->c;
		$this->page();
		// Kop: zaak links, documentgegevens rechts.
		$p->font( true, 16 );
		$p->text( self::L, $this->y, (string) ( $c['company']['name'] ?? '' ) );
		$p->font( true, 20 );
		$p->text( self::R, $this->y, $this->draft ? __( 'Quote (draft)', 'zeplanix-flow' ) : __( 'Quote', 'zeplanix-flow' ), 'R', array( 14, 124, 102 ) );
		$this->y += 22;
		$meta = array(
			__( 'Number', 'zeplanix-flow' )      => (string) ( $c['number'] ?? '' ),
			__( 'Version', 'zeplanix-flow' )     => (string) (int) ( $c['version'] ?? 1 ),
			__( 'Date', 'zeplanix-flow' )        => Quotes::date( $c['issued'] ?? '' ),
			__( 'Valid until', 'zeplanix-flow' ) => Quotes::date( $c['valid_until'] ?? '' ),
			__( 'File', 'zeplanix-flow' )        => (string) ( $c['dossier'] ?? '' ),
		);
		$my = $this->y;
		foreach ( $meta as $k => $v ) {
			if ( '' === $v ) {
				continue;
			}
			$p->font( false, 9 );
			$p->text( self::R - 110, $my, $k, 'R', array( 94, 107, 103 ) );
			$p->font( true, 9 );
			$p->text( self::R, $my, $v, 'R' );
			$my += 13;
		}
		// Klant.
		$cu = (array) ( $c['customer'] ?? array() );
		$p->font( false, 8.5 );
		$p->text( self::L, $this->y, strtoupper( __( 'For', 'zeplanix-flow' ) ), 'L', array( 94, 107, 103 ) );
		$cy = $this->y + 14;
		$p->font( true, 10.5 );
		$p->text( self::L, $cy, (string) ( $cu['name'] ?? '' ) );
		$p->font( false, 9.5 );
		foreach ( array( $cu['company'] ?? '', $cu['street'] ?? '', trim( ( $cu['postcode'] ?? '' ) . ' ' . ( $cu['city'] ?? '' ) ), $cu['email'] ?? '' ) as $line ) {
			if ( '' !== trim( (string) $line ) ) {
				$cy += 13;
				$p->text( self::L, $cy, (string) $line );
			}
		}
		$this->y = max( $cy, $my ) + 30;
		// Titel en inleiding.
		$p->font( true, 14 );
		$this->y -= 14;
		foreach ( $p->wrap( (string) ( $c['title'] ?? '' ), self::R - self::L ) as $l ) {
			$this->need( 18 );
			$p->text( self::L, $this->y + 14, $l );
			$this->y += 18;
		}
		if ( '' !== trim( (string) ( $c['intro'] ?? '' ) ) ) {
			$this->y += 4;
			$this->para( (string) $c['intro'], 9.5 );
		}
		$this->y += 10;
		$packages = (array) ( $c['packages'] ?? array() );
		$options  = Quotes::options( $c );
		if ( ! empty( $c['lines'] ) ) {
			$this->heading( $packages ? __( 'Included in every option', 'zeplanix-flow' ) : __( 'Description of the work', 'zeplanix-flow' ) );
			$this->table( $c['lines'] );
			if ( ! $packages ) {
				$this->totals( $options[0]['totals'], '' );
			}
		}
		foreach ( $packages as $i => $pk ) {
			// Pakket (kop, tabel en totaal) liefst samen op één pagina.
			$h = 40 + ( '' !== trim( (string) ( $pk['desc'] ?? '' ) ) ? 30 : 0 ) + $this->table_height( $pk['lines'] ) + 18 * ( 3 + count( $options[ $i ]['totals']['vat'] ) );
			if ( $h < self::BOT - self::TOP ) {
				$this->need( $h );
			}
			$this->heading( sprintf( /* translators: %s: option name */ __( 'Option: %s', 'zeplanix-flow' ), $pk['name'] ) );
			if ( '' !== trim( (string) ( $pk['desc'] ?? '' ) ) ) {
				$this->para( (string) $pk['desc'], 9 );
				$this->y += 4;
			}
			if ( $pk['lines'] ) {
				$this->table( $pk['lines'] );
			}
			$this->totals( $options[ $i ]['totals'], ! empty( $c['lines'] ) ? __( 'incl. the lines included in every option', 'zeplanix-flow' ) : '' );
		}
		if ( ! empty( $c['extras'] ) ) {
			$this->heading( __( 'Optional extras', 'zeplanix-flow' ) );
			$this->table( $c['extras'] );
		}
		if ( count( $options ) > 1 ) {
			$this->y += 4;
			$this->para( __( 'Choose one option. Optional extras are added to the chosen option.', 'zeplanix-flow' ), 8.5, array( 94, 107, 103 ) );
		}
		if ( $approval ) {
			$this->approval( $approval );
		} elseif ( ! $this->draft ) {
			$this->y += 8;
			$this->para( __( 'You can approve this quote online with the link in our email.', 'zeplanix-flow' ), 8.5, array( 94, 107, 103 ) );
		}
	}

	/** Nieuwe pagina met voettekst. */
	private function page() {
		$p = $this->pdf;
		$p->add_page();
		$this->y = self::TOP;
		$c       = $this->c;
		$p->line( self::L, 806, self::R, 806, 0.5 );
		$p->font( false, 7.5 );
		$foot = ( $c['number'] ?? '' ) . ' · ' . sprintf( /* translators: %d: version */ __( 'version %d', 'zeplanix-flow' ), (int) ( $c['version'] ?? 1 ) );
		if ( '' !== $this->sha ) {
			$foot .= ' · SHA-256 ' . substr( $this->sha, 0, 16 ) . '…';
		}
		$p->text( self::L, 818, $foot, 'L', array( 94, 107, 103 ) );
		/* translators: 1: page, 2: total pages */
		$p->text( self::R, 818, sprintf( __( 'Page %1$s of %2$s', 'zeplanix-flow' ), (string) $p->page_no(), Pdf::NB ), 'R', array( 94, 107, 103 ) );
		if ( $this->draft ) {
			$p->font( true, 9 );
			$p->text( self::R, 34, __( 'DRAFT: not sent to the customer', 'zeplanix-flow' ), 'R', array( 180, 35, 42 ) );
		}
		if ( $p->page_no() > 1 ) {
			$p->font( false, 8.5 );
			$p->text( self::L, 36, ( $c['company']['name'] ?? '' ) . ' · ' . ( $c['number'] ?? '' ), 'L', array( 94, 107, 103 ) );
		}
	}

	/** Zorgt voor plaats; anders een nieuwe pagina. */
	private function need( $h ) {
		if ( $this->y + $h > self::BOT ) {
			$this->page();
			return true;
		}
		return false;
	}

	/** Alinea met afbreken. */
	private function para( $text, $size, array $rgb = array( 23, 32, 29 ) ) {
		$p = $this->pdf;
		$p->font( false, $size );
		foreach ( $p->wrap( $text, self::R - self::L ) as $l ) {
			$this->need( $size + 4 );
			$p->text( self::L, $this->y + $size, $l, 'L', $rgb );
			$this->y += $size + 4;
		}
	}

	/** Geschatte hoogte van een tabel. */
	private function table_height( array $lines ) {
		$this->pdf->font( false, 9 );
		$h = 22;
		foreach ( $lines as $l ) {
			$h += 8 + 12 * count( $this->pdf->wrap( (string) $l['desc'], 285 - self::L ) );
		}
		return $lines ? $h : 0;
	}

	/** Tussenkop. */
	private function heading( $text ) {
		$this->need( 60 );
		$this->y += 10;
		$this->pdf->font( true, 11.5 );
		$this->pdf->text( self::L, $this->y + 11.5, $text );
		$this->y += 19;
	}

	/** Tabelkop. */
	private function table_head() {
		$p = $this->pdf;
		$p->rect( self::L, $this->y, self::R - self::L, 18, array( 242, 246, 244 ) );
		$p->font( true, 8 );
		$b = $this->y + 12;
		$g = array( 94, 107, 103 );
		$p->text( self::L + 6, $b, __( 'Description', 'zeplanix-flow' ), 'L', $g );
		$p->text( 352, $b, __( 'Qty', 'zeplanix-flow' ), 'R', $g );
		$p->text( 358, $b, __( 'Unit', 'zeplanix-flow' ), 'L', $g );
		$p->text( 448, $b, __( 'Price excl.', 'zeplanix-flow' ), 'R', $g );
		$p->text( 482, $b, __( 'VAT', 'zeplanix-flow' ), 'R', $g );
		$p->text( self::R - 6, $b, __( 'Total excl.', 'zeplanix-flow' ), 'R', $g );
		$this->y += 18;
	}

	/** Regels als tabel (met kop herhaald na een paginawissel). */
	private function table( array $lines ) {
		$p = $this->pdf;
		$this->need( 40 );
		$this->table_head();
		foreach ( $lines as $l ) {
			$p->font( false, 9 );
			$rows = $p->wrap( (string) $l['desc'], 285 - self::L );
			$h    = 6 + 12 * count( $rows ) + 2;
			if ( $this->need( $h ) ) {
				$this->table_head();
			}
			$b = $this->y + 13;
			$p->font( false, 9 );
			foreach ( $rows as $i => $r ) {
				$p->text( self::L + 6, $b + 12 * $i, $r );
			}
			$p->text( 352, $b, Quotes::qty_label( $l['qty'] ), 'R' );
			$p->text( 358, $b, Quotes::unit_label( $l['unit'] ) );
			$p->text( 448, $b, Quotes::money( (int) $l['price'] ), 'R' );
			$p->text( 482, $b, (int) $l['vat'] . '%', 'R' );
			$p->font( true, 9 );
			$p->text( self::R - 6, $b, Quotes::money( (int) $l['total'] ), 'R' );
			$this->y += $h;
			$p->line( self::L, $this->y, self::R, $this->y, 0.4 );
		}
		$this->y += 4;
	}

	/** Totaalblok rechts. */
	private function totals( array $t, $note ) {
		$p    = $this->pdf;
		$rows = 2 + count( $t['vat'] );
		$this->need( 16 * $rows + 20 );
		$x  = 330;
		$lb = array( 94, 107, 103 );
		$p->font( false, 9 );
		$this->y += 12;
		$p->text( $x, $this->y, __( 'Total excl. VAT', 'zeplanix-flow' ), 'L', $lb );
		$p->text( self::R - 6, $this->y, Quotes::money( $t['excl'] ), 'R' );
		foreach ( $t['vat'] as $rate => $v ) {
			$this->y += 14;
			/* translators: 1: VAT rate, 2: base amount */
			$p->text( $x, $this->y, sprintf( __( 'VAT %1$s%% on %2$s', 'zeplanix-flow' ), $rate, Quotes::money( $v['base'] ) ), 'L', $lb );
			$p->text( self::R - 6, $this->y, Quotes::money( $v['vat'] ), 'R' );
		}
		$this->y += 8;
		$p->rect( $x - 6, $this->y, self::R - $x + 6, 22, array( 14, 124, 102 ) );
		$p->font( true, 10.5 );
		$p->text( $x, $this->y + 15, __( 'Total incl. VAT', 'zeplanix-flow' ), 'L', array( 255, 255, 255 ) );
		$p->text( self::R - 6, $this->y + 15, Quotes::money( $t['incl'] ), 'R', array( 255, 255, 255 ) );
		$this->y += 22;
		if ( '' !== $note ) {
			$this->y += 12;
			$p->font( false, 7.5 );
			$p->text( self::R - 6, $this->y, $note, 'R', $lb );
		}
		$this->y += 12;
	}

	/** Akkoordblok met keuze, totaal, naam, tijdstip en handtekening. */
	private function approval( array $a ) {
		$p   = $this->pdf;
		$det = json_decode( (string) $a['details'], true ) ?: array();
		$this->need( 190 );
		$this->y += 14;
		$top = $this->y;
		$p->rect( self::L, $top, self::R - self::L, 2, array( 14, 124, 102 ) );
		$this->y += 20;
		$p->font( true, 12 );
		$p->text( self::L, $this->y, __( 'Approved online', 'zeplanix-flow' ), 'L', array( 14, 124, 102 ) );
		$this->y += 18;
		$p->font( false, 9.5 );
		$rows = array();
		if ( ! empty( $det['option_name'] ) ) {
			$rows[] = array( __( 'Chosen option', 'zeplanix-flow' ), (string) $det['option_name'] );
		}
		$extras = array_map(
			static function ( $x ) {
				return strtok( (string) $x, "\n" );
			},
			(array) ( $det['extra_names'] ?? array() )
		);
		$rows[] = array( __( 'Extras', 'zeplanix-flow' ), $extras ? implode( ', ', $extras ) : __( 'none', 'zeplanix-flow' ) );
		$rows[] = array( __( 'Total incl. VAT', 'zeplanix-flow' ), Quotes::money( (int) $a['total_cents'] ) );
		$rows[] = array( __( 'Signed by', 'zeplanix-flow' ), (string) $a['signer_name'] );
		$rows[] = array( __( 'Date and time', 'zeplanix-flow' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $a['created_gmt'] . ' UTC' ) ) );
		foreach ( $rows as $r ) {
			$p->font( false, 9 );
			$p->text( self::L, $this->y, $r[0], 'L', array( 94, 107, 103 ) );
			$p->font( true, 9.5 );
			$lines = $p->wrap( $r[1], 210 );
			foreach ( $lines as $i => $l ) {
				$p->text( self::L + 95, $this->y + 12 * $i, $l );
			}
			$this->y += 12 * max( 1, count( $lines ) ) + 3;
		}
		// Handtekening rechts in een kader (600×200 → 210×70).
		$bx = 330;
		$by = $top + 26;
		$bw = 210;
		$bh = 70;
		$p->rect( $bx, $by, $bw, $bh, array( 248, 250, 249 ) );
		$p->line( $bx + 10, $by + $bh - 12, $bx + $bw - 10, $by + $bh - 12, 0.5, array( 180, 190, 186 ) );
		$scale = $bw / Quotes::SIG_W;
		foreach ( Quotes::signature_strokes( (string) $a['signature'] ) as $s ) {
			$pts = array();
			for ( $i = 0; $i + 1 < count( $s ); $i += 2 ) {
				$pts[] = $bx + $s[ $i ] * $scale;
				$pts[] = $by + $s[ $i + 1 ] * $scale;
			}
			$p->polyline( $pts, 1.3 );
		}
		$p->font( false, 7.5 );
		$p->text( $bx, $by + $bh + 11, __( 'Signature', 'zeplanix-flow' ), 'L', array( 94, 107, 103 ) );
		$this->y = max( $this->y, $by + $bh + 18 ) + 6;
		$p->font( false, 7.5 );
		/* translators: %s: sha256 */
		$p->text( self::L, $this->y, sprintf( __( 'Fingerprint of the approved version (SHA-256): %s', 'zeplanix-flow' ), (string) $a['sha256'] ), 'L', array( 94, 107, 103 ) );
		$this->y += 12;
	}
}
