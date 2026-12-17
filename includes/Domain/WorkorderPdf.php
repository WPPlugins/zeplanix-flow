<?php
/**
 * Opmaak van een werkbon als pdf (eigen generator Core\Pdf), in dezelfde stijl als de offerte.
 *
 * Gebruikt alleen de vaste inhoud van een afgeronde versie (of een voorbeeld). Nooit kostprijzen.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Files;
use Zeplanix\Flow\Core\Image;
use Zeplanix\Flow\Core\Pdf;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Werkbon-pdf.
 */
final class WorkorderPdf {

	const L   = 50;
	const R   = 545.28;
	const TOP = 56;
	const BOT = 780;

	/** @var Pdf */
	private $pdf;

	/** @var float */
	private $y = 0;

	/** @var array */
	private $c;

	/** @var bool */
	private $draft;

	/** @var string */
	private $sha;

	/**
	 * Pdf opbouwen.
	 *
	 * @param array  $c     Vaste inhoud.
	 * @param bool   $draft Voorbeeld (nog niet afgerond).
	 * @param string $sha   Sha256 van de vaste inhoud.
	 * @param int    $ts    Tijdstip (metadata).
	 * @return string
	 */
	public static function render( array $c, $draft = false, $sha = '', $ts = 0 ) {
		return Pdf::make(
			( $c['number'] ?? '' ) . ' · ' . ( $c['title'] ?? '' ),
			(int) $ts,
			function ( Pdf $pdf ) use ( $c, $draft, $sha ) {
				$me        = new self();
				$me->c     = $c;
				$me->draft = (bool) $draft;
				$me->sha   = (string) $sha;
				$me->pdf   = $pdf;
				$me->build();
			}
		);
	}

	/** Datum en uur (UTC → site). */
	private static function when( $gmt, $time = true ) {
		$t = $gmt ? strtotime( $gmt . ' UTC' ) : 0;
		return $t ? wp_date( get_option( 'date_format' ) . ( $time ? ' ' . get_option( 'time_format' ) : '' ), $t ) : '';
	}

	/** Volledige opbouw. */
	private function build() {
		$p = $this->pdf;
		$c = $this->c;
		$this->page();
		$p->font( true, 16 );
		$p->text( self::L, $this->y, (string) ( $c['company']['name'] ?? '' ) );
		$p->font( true, 20 );
		$p->text( self::R, $this->y, $this->draft ? __( 'Work order (preview)', 'zeplanix-flow' ) : __( 'Work order', 'zeplanix-flow' ), 'R', array( 14, 124, 102 ) );
		$this->y += 22;
		$q    = is_array( $c['quote'] ?? null ) ? $c['quote'] : null;
		$meta = array(
			__( 'Number', 'zeplanix-flow' )      => (string) ( $c['number'] ?? '' ),
			__( 'Version', 'zeplanix-flow' )     => (int) ( $c['version'] ?? 1 ) > 1 ? (string) (int) $c['version'] : '',
			__( 'Completed', 'zeplanix-flow' )   => $this->draft ? '' : self::when( $c['finished'] ?? '', false ),
			__( 'Appointment', 'zeplanix-flow' ) => self::when( $c['appointment'] ?? '' ),
			__( 'File', 'zeplanix-flow' )        => (string) ( $c['dossier'] ?? '' ),
			__( 'Quote', 'zeplanix-flow' )       => $q ? $q['number'] . ( '' !== (string) $q['option'] ? ' · ' . $q['option'] : '' ) : '',
		);
		$my = $this->y;
		foreach ( $meta as $k => $v ) {
			if ( '' === $v ) {
				continue;
			}
			$p->font( false, 9 );
			$p->text( self::R - 120, $my, $k, 'R', array( 94, 107, 103 ) );
			$p->font( true, 9 );
			$p->text( self::R, $my, $p->wrap( $v, 115 )[0] ?? $v, 'R' );
			$my += 13;
		}
		$cu = (array) ( $c['customer'] ?? array() );
		$p->font( false, 8.5 );
		$p->text( self::L, $this->y, strtoupper( __( 'Customer', 'zeplanix-flow' ) ), 'L', array( 94, 107, 103 ) );
		$cy = $this->y + 14;
		$p->font( true, 10.5 );
		$p->text( self::L, $cy, (string) ( $cu['name'] ?? '' ) );
		$p->font( false, 9.5 );
		foreach ( array( $cu['company'] ?? '', $cu['phone'] ?? '', $cu['email'] ?? '' ) as $line ) {
			if ( '' !== trim( (string) $line ) ) {
				$cy += 13;
				$p->text( self::L, $cy, (string) $line );
			}
		}
		$site = (array) ( $c['site'] ?? array() );
		$addr = trim( (string) ( $site['street'] ?? '' ) . ', ' . trim( ( $site['postcode'] ?? '' ) . ' ' . ( $site['city'] ?? '' ) ), ' ,' );
		if ( '' !== $addr ) {
			$cy += 18;
			$p->font( false, 8.5 );
			$p->text( self::L, $cy, strtoupper( __( 'Work address', 'zeplanix-flow' ) ), 'L', array( 94, 107, 103 ) );
			$cy += 13;
			$p->font( false, 9.5 );
			$p->text( self::L, $cy, $addr );
		}
		$this->y = max( $cy, $my ) + 30;
		$p->font( true, 14 );
		$this->y -= 14;
		foreach ( $p->wrap( (string) ( $c['title'] ?? '' ), self::R - self::L ) as $l ) {
			$this->need( 18 );
			$p->text( self::L, $this->y + 14, $l );
			$this->y += 18;
		}
		$who = array_filter( array_unique( array_merge( array( (string) ( $c['staff'] ?? '' ) ), (array) ( $c['workers'] ?? array() ) ) ) );
		if ( $who ) {
			/* translators: %s: names */
			$this->para( sprintf( __( 'Carried out by: %s', 'zeplanix-flow' ), implode( ', ', $who ) ), 9, array( 94, 107, 103 ) );
		}
		if ( '' !== trim( (string) ( $c['description'] ?? '' ) ) ) {
			$this->y += 4;
			$this->para( (string) $c['description'], 9.5 );
		}
		$this->y += 6;
		$tasks = (array) ( $c['tasks'] ?? array() );
		$done  = array_values( array_filter( $tasks, static function ( $t ) { return ! empty( $t['done'] ); } ) );
		$open  = array_values( array_filter( $tasks, static function ( $t ) { return empty( $t['done'] ) && empty( $t['elsewhere'] ); } ) );
		$else  = array_values( array_filter( $tasks, static function ( $t ) { return empty( $t['done'] ) && ! empty( $t['elsewhere'] ); } ) );
		if ( $done ) {
			$this->heading( __( 'Work carried out', 'zeplanix-flow' ) );
			$this->table( $done );
		}
		if ( ! empty( $c['labour'] ) ) {
			$this->heading( sprintf( /* translators: %s: total duration */ __( 'Hours worked (%s)', 'zeplanix-flow' ), Workorders::duration( (int) ( $c['minutes'] ?? 0 ) ) ) );
			$this->labour( (array) $c['labour'] );
		}
		if ( ! empty( $c['materials'] ) ) {
			$this->heading( __( 'Materials', 'zeplanix-flow' ) );
			$this->table( (array) $c['materials'] );
		}
		$extras = array_values( array_filter( (array) ( $c['extras'] ?? array() ), static function ( $x ) { return 'accepted' === ( $x['state'] ?? '' ); } ) );
		if ( $extras ) {
			$this->heading( __( 'Extra work approved by the customer', 'zeplanix-flow' ) );
			$this->table( $extras );
			$seen = array();
			foreach ( $extras as $x ) {
				$k = (int) ( $x['approval'] ?? 0 );
				if ( isset( $seen[ $k ] ) || '' === (string) ( $x['by'] ?? '' ) ) {
					continue;
				}
				$seen[ $k ] = true;
				$this->para(
					sprintf(
						/* translators: 1: name, 2: date and time, 3: on site or via link */
						__( 'Approved by %1$s on %2$s (%3$s).', 'zeplanix-flow' ),
						$x['by'],
						self::when( $x['at'] ),
						'link' === ( $x['via'] ?? '' ) ? __( 'online via link', 'zeplanix-flow' ) : __( 'signed on site', 'zeplanix-flow' )
					),
					8.5,
					array( 94, 107, 103 )
				);
			}
		}
		$declined = array_values( array_filter( (array) ( $c['extras'] ?? array() ), static function ( $x ) { return 'declined' === ( $x['state'] ?? '' ); } ) );
		if ( $declined ) {
			$this->heading( __( 'Extra work declined by the customer (not carried out)', 'zeplanix-flow' ) );
			foreach ( $declined as $x ) {
				$this->para( '– ' . $x['desc'], 9 );
			}
		}
		if ( $else ) {
			$this->heading( __( 'Carried out on another work order', 'zeplanix-flow' ) );
			foreach ( $else as $t ) {
				$this->para( '– ' . $t['desc'] . ' (' . $t['elsewhere'] . ')', 9 );
			}
		}
		if ( $open ) {
			$this->heading( __( 'Not carried out', 'zeplanix-flow' ) );
			foreach ( $open as $t ) {
				$this->para( '– ' . $t['desc'], 9 );
			}
		}
		if ( ! empty( $c['totals']['vat'] ) || (int) ( $c['totals']['incl'] ?? 0 ) ) {
			$this->totals( (array) $c['totals'] );
		}
		foreach ( array( 'findings' => __( 'Findings', 'zeplanix-flow' ), 'followup' => __( 'Follow-up advice', 'zeplanix-flow' ) ) as $k => $label ) {
			if ( '' !== trim( (string) ( $c[ $k ] ?? '' ) ) ) {
				$this->heading( $label );
				$this->para( (string) $c[ $k ], 9.5 );
			}
		}
		$images = array_slice( array_values( (array) ( $c['images'] ?? array() ) ), 0, Workorders::MAX_PDF_PHOTOS );
		$rest   = max( 0, (int) ( $c['photos'] ?? 0 ) - count( $images ) );
		if ( $rest ) {
			$this->y += 6;
			/* translators: %d: number of photos */
			$this->para( sprintf( _n( '%d photo is kept in the file.', '%d photos are kept in the file.', $rest, 'zeplanix-flow' ), $rest ), 8.5, array( 94, 107, 103 ) );
		}
		if ( ! $this->draft ) {
			$this->signature( is_array( $c['signed'] ?? null ) ? $c['signed'] : null );
		}
		if ( $images ) {
			$this->photos( $images );
		}
	}

	/**
	 * Foto's in twee kolommen, na de handtekening (bijlage). Alleen foto's die bij het afronden in de vaste inhoud stonden,
	 * met hetzelfde bestand (sha256). Ontbreekt of wijzigde het bestand (bv. gewist op vraag van de klant), dan een vak met
	 * uitleg in plaats van de foto.
	 *
	 * @param array $images Lijst van [ id, sha256 ].
	 */
	private function photos( array $images ) {
		global $wpdb;
		$p    = $this->pdf;
		$gap  = 12;
		$colw = ( self::R - self::L - $gap ) / 2;
		$maxh = 230;
		$cells = array();
		foreach ( $images as $im ) {
			$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT file, mime, sha256 FROM ' . Db::t( 'attachments' ) . " WHERE id = %d AND owner_type = 'workorder'", (int) ( $im['id'] ?? 0 ) ), ARRAY_A );
			$path = $row ? Files::path( (string) $row['file'] ) : '';
			$img  = null;
			$why  = __( 'This photo is no longer available.', 'zeplanix-flow' );
			if ( $path && hash_equals( (string) ( $im['sha256'] ?? '' ), (string) hash_file( 'sha256', $path ) ) ) {
				$img = Image::for_pdf( $path, (string) $row['mime'] );
				if ( ! $img ) {
					$why = __( 'This photo cannot be shown in the PDF. It is kept in the file.', 'zeplanix-flow' );
				}
			}
			if ( $img ) {
				$w = min( $colw, $maxh * $img['w'] / $img['h'] );
				$cells[] = array( 'img' => $img, 'w' => $w, 'h' => $w * $img['h'] / $img['w'] );
			} else {
				$cells[] = array( 'img' => null, 'w' => $colw, 'h' => 60, 'why' => $why );
			}
		}
		// Kop en eerste rij samen: geen losse kop "Foto's" onderaan een pagina.
		$first = max( array_column( array_slice( $cells, 0, 2 ), 'h' ) );
		$this->need( 44 + $first + 8 );
		$this->heading( __( 'Photos', 'zeplanix-flow' ) );
		$this->y += 4;
		foreach ( array_chunk( $cells, 2 ) as $pair ) {
			$rh = max( array_column( $pair, 'h' ) );
			if ( $this->need( $rh + 8 ) ) {
				$this->y += 4;
			}
			foreach ( $pair as $i => $cell ) {
				$x = self::L + $i * ( $colw + $gap );
				if ( $cell['img'] ) {
					$p->image( $x + ( $colw - $cell['w'] ) / 2, $this->y, $cell['w'], $cell['h'], $cell['img'] );
				} else {
					$p->rect( $x, $this->y, $colw, $cell['h'], array( 244, 246, 245 ) );
					$p->font( false, 8.5 );
					$ty = $this->y + 22;
					foreach ( $p->wrap( $cell['why'], $colw - 20 ) as $l ) {
						$p->text( $x + 10, $ty, $l, 'L', array( 94, 107, 103 ) );
						$ty += 11;
					}
				}
			}
			$this->y += $rh + 8;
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
		$foot = (string) ( $c['number'] ?? '' );
		if ( (int) ( $c['version'] ?? 1 ) > 1 ) {
			$foot .= ' · ' . sprintf( /* translators: %d: version */ __( 'version %d', 'zeplanix-flow' ), (int) $c['version'] );
		}
		if ( '' !== $this->sha ) {
			$foot .= ' · SHA-256 ' . substr( $this->sha, 0, 16 ) . '…';
		}
		$p->text( self::L, 818, $foot, 'L', array( 94, 107, 103 ) );
		/* translators: 1: page, 2: total pages */
		$p->text( self::R, 818, sprintf( __( 'Page %1$s of %2$s', 'zeplanix-flow' ), (string) $p->page_no(), Pdf::NB ), 'R', array( 94, 107, 103 ) );
		if ( $this->draft ) {
			$p->font( true, 9 );
			$p->text( self::R, 34, __( 'PREVIEW: work order not completed yet', 'zeplanix-flow' ), 'R', array( 180, 35, 42 ) );
		}
		if ( $p->page_no() > 1 ) {
			$p->font( false, 8.5 );
			$p->text( self::L, 36, ( $c['company']['name'] ?? '' ) . ' · ' . ( $c['number'] ?? '' ), 'L', array( 94, 107, 103 ) );
		}
	}

	/** Plaats of nieuwe pagina. */
	private function need( $h ) {
		if ( $this->y + $h > self::BOT ) {
			$this->page();
			return true;
		}
		return false;
	}

	/** Alinea. */
	private function para( $text, $size, array $rgb = array( 23, 32, 29 ) ) {
		$p = $this->pdf;
		$p->font( false, $size );
		foreach ( $p->wrap( $text, self::R - self::L ) as $l ) {
			$this->need( $size + 4 );
			$p->text( self::L, $this->y + $size, $l, 'L', $rgb );
			$this->y += $size + 4;
		}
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
	private function table_head( array $cols ) {
		$p = $this->pdf;
		$p->rect( self::L, $this->y, self::R - self::L, 18, array( 242, 246, 244 ) );
		$p->font( true, 8 );
		$b = $this->y + 12;
		foreach ( $cols as $col ) {
			$p->text( $col[0], $b, $col[1], $col[2], array( 94, 107, 103 ) );
		}
		$this->y += 18;
	}

	/** Kolommen van een gewone regeltabel. */
	private function cols() {
		return array(
			array( self::L + 6, __( 'Description', 'zeplanix-flow' ), 'L' ),
			array( 352, __( 'Qty', 'zeplanix-flow' ), 'R' ),
			array( 358, __( 'Unit', 'zeplanix-flow' ), 'L' ),
			array( 448, __( 'Price excl.', 'zeplanix-flow' ), 'R' ),
			array( 482, __( 'VAT', 'zeplanix-flow' ), 'R' ),
			array( self::R - 6, __( 'Total excl.', 'zeplanix-flow' ), 'R' ),
		);
	}

	/** Regels (omschrijving, aantal, eenheid, prijs, btw, totaal). */
	private function table( array $lines ) {
		$p = $this->pdf;
		$this->need( 40 );
		$this->table_head( $this->cols() );
		foreach ( $lines as $l ) {
			$p->font( false, 9 );
			$rows = $p->wrap( (string) $l['desc'], 285 - self::L );
			$h    = 6 + 12 * count( $rows ) + 2;
			if ( $this->need( $h ) ) {
				$this->table_head( $this->cols() );
			}
			$b = $this->y + 13;
			$p->font( false, 9 );
			foreach ( $rows as $i => $r ) {
				$p->text( self::L + 6, $b + 12 * $i, $r );
			}
			$p->text( 352, $b, Quotes::qty_label( $l['qty'] ), 'R' );
			$p->text( 358, $b, Quotes::unit_label( $l['unit'] ) );
			$p->text( 448, $b, (int) $l['price'] ? Quotes::money( (int) $l['price'] ) : '', 'R' );
			$p->text( 482, $b, (int) $l['vat'] . '%', 'R' );
			$p->font( true, 9 );
			$p->text( self::R - 6, $b, (int) $l['price'] ? Quotes::money( (int) $l['total'] ) : '', 'R' );
			$this->y += $h;
			$p->line( self::L, $this->y, self::R, $this->y, 0.4 );
		}
		$this->y += 4;
	}

	/** Urentabel (wie, dag, duur, tarief, totaal). */
	private function labour( array $lines ) {
		$p    = $this->pdf;
		$cols = array(
			array( self::L + 6, __( 'Who', 'zeplanix-flow' ), 'L' ),
			array( 230, __( 'Day', 'zeplanix-flow' ), 'L' ),
			array( 400, __( 'Duration', 'zeplanix-flow' ), 'R' ),
			array( 470, __( 'Rate excl.', 'zeplanix-flow' ), 'R' ),
			array( self::R - 6, __( 'Total excl.', 'zeplanix-flow' ), 'R' ),
		);
		$this->need( 40 );
		$this->table_head( $cols );
		foreach ( $lines as $l ) {
			if ( $this->need( 20 ) ) {
				$this->table_head( $cols );
			}
			$b = $this->y + 13;
			$p->font( false, 9 );
			$p->text( self::L + 6, $b, $p->wrap( (string) $l['desc'], 170 )[0] ?? '' );
			$p->text( 230, $b, Quotes::date( (string) ( $l['day'] ?? '' ) ) );
			$p->text( 400, $b, Workorders::duration( (int) $l['minutes'] ), 'R' );
			$p->text( 470, $b, (int) $l['price'] ? Quotes::money( (int) $l['price'] ) : '', 'R' );
			$p->font( true, 9 );
			$p->text( self::R - 6, $b, (int) $l['price'] ? Quotes::money( (int) $l['total'] ) : '', 'R' );
			$this->y += 20;
			$p->line( self::L, $this->y, self::R, $this->y, 0.4 );
		}
		$this->y += 4;
	}

	/** Totaalblok. */
	private function totals( array $t ) {
		$p    = $this->pdf;
		$rows = 2 + count( (array) ( $t['vat'] ?? array() ) );
		$this->need( 16 * $rows + 20 );
		$x  = 330;
		$lb = array( 94, 107, 103 );
		$p->font( false, 9 );
		$this->y += 12;
		$p->text( $x, $this->y, __( 'Total excl. VAT', 'zeplanix-flow' ), 'L', $lb );
		$p->text( self::R - 6, $this->y, Quotes::money( (int) ( $t['excl'] ?? 0 ) ), 'R' );
		foreach ( (array) ( $t['vat'] ?? array() ) as $rate => $v ) {
			$this->y += 14;
			/* translators: 1: VAT rate, 2: base amount */
			$p->text( $x, $this->y, sprintf( __( 'VAT %1$s%% on %2$s', 'zeplanix-flow' ), $rate, Quotes::money( (int) $v['base'] ) ), 'L', $lb );
			$p->text( self::R - 6, $this->y, Quotes::money( (int) $v['vat'] ), 'R' );
		}
		$this->y += 8;
		$p->rect( $x - 6, $this->y, self::R - $x + 6, 22, array( 14, 124, 102 ) );
		$p->font( true, 10.5 );
		$p->text( $x, $this->y + 15, __( 'Total incl. VAT', 'zeplanix-flow' ), 'L', array( 255, 255, 255 ) );
		$p->text( self::R - 6, $this->y + 15, Quotes::money( (int) ( $t['incl'] ?? 0 ) ), 'R', array( 255, 255, 255 ) );
		$this->y += 34;
	}

	/** Handtekening "voor akkoord uitgevoerd" of de vermelding dat de klant niet aanwezig was. */
	private function signature( $s ) {
		$p = $this->pdf;
		$this->need( 140 );
		$this->y += 14;
		$top = $this->y;
		$p->rect( self::L, $top, self::R - self::L, 2, array( 14, 124, 102 ) );
		$this->y += 20;
		$p->font( true, 12 );
		if ( ! $s ) {
			$p->text( self::L, $this->y, __( 'Completed without customer signature', 'zeplanix-flow' ), 'L', array( 94, 107, 103 ) );
			$this->y += 16;
			$this->para( __( 'The customer was not present when the work was completed.', 'zeplanix-flow' ), 9 );
			return;
		}
		$p->text( self::L, $this->y, __( 'Signed for completion', 'zeplanix-flow' ), 'L', array( 14, 124, 102 ) );
		$this->y += 18;
		foreach ( array( array( __( 'Signed by', 'zeplanix-flow' ), (string) ( $s['name'] ?? '' ) ), array( __( 'Date and time', 'zeplanix-flow' ), self::when( (string) ( $s['time'] ?? '' ) ) ) ) as $r ) {
			$p->font( false, 9 );
			$p->text( self::L, $this->y, $r[0], 'L', array( 94, 107, 103 ) );
			$p->font( true, 9.5 );
			$p->text( self::L + 95, $this->y, $p->wrap( $r[1], 180 )[0] ?? '' );
			$this->y += 15;
		}
		$bx = 330;
		$by = $top + 26;
		$bw = 210;
		$bh = 70;
		$p->rect( $bx, $by, $bw, $bh, array( 248, 250, 249 ) );
		$p->line( $bx + 10, $by + $bh - 12, $bx + $bw - 10, $by + $bh - 12, 0.5, array( 180, 190, 186 ) );
		$scale = $bw / Quotes::SIG_W;
		foreach ( Quotes::signature_strokes( (string) ( $s['signature'] ?? '' ) ) as $st ) {
			$pts = array();
			for ( $i = 0; $i + 1 < count( $st ); $i += 2 ) {
				$pts[] = $bx + $st[ $i ] * $scale;
				$pts[] = $by + $st[ $i + 1 ] * $scale;
			}
			$p->polyline( $pts, 1.3 );
		}
		$p->font( false, 7.5 );
		$p->text( $bx, $by + $bh + 11, __( 'Signature', 'zeplanix-flow' ), 'L', array( 94, 107, 103 ) );
		$this->y = max( $this->y, $by + $bh + 18 ) + 6;
		if ( '' !== $this->sha ) {
			$p->font( false, 7.5 );
			/* translators: %s: sha256 */
			$p->text( self::L, $this->y, sprintf( __( 'Fingerprint of this work order (SHA-256): %s', 'zeplanix-flow' ), $this->sha ), 'L', array( 94, 107, 103 ) );
			$this->y += 12;
		}
	}
}
