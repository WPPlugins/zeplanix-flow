<?php
/**
 * Kleine, eigen PDF 1.4-generator (GPL, geen externe bibliotheek of dienst).
 *
 * Genoeg voor nette zakelijke documenten: tekst in Helvetica en Helvetica-Bold (WinAnsi, dus ook €, é, ë …),
 * lijnen, gevulde vlakken, polylijnen (handtekening) en paginanummers. Coördinaten in punten met de oorsprong
 * linksboven (y loopt naar beneden), zoals op het scherm; de omzetting naar PDF-coördinaten gebeurt hier.
 *
 * De uitvoer is deterministisch: zelfde invoer → zelfde bytes (geen klok, vaste /ID). Zo kan een document een
 * vaste sha256 krijgen.
 *
 * D8 (0.15.0): tekst buiten WinAnsi (Pools, Tsjechisch, Roemeens, Turks, Kroatisch, Grieks, Russisch …) krijgt een
 * ingesloten TrueType-lettertype (Noto Sans, OFL, als subset: Type0 + CIDFontType2 + ToUnicode, dus kopiëren en zoeken
 * werkt). Een document schakelt alleen over als het zo'n teken bevat dat het lettertype kent (Pdf::make bouwt dan een
 * tweede keer); documenten die volledig in WinAnsi passen, blijven byte voor byte gelijk aan vroeger.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

/**
 * PDF-document.
 */
final class Pdf {

	/** A4 in punten. */
	const W = 595.28;
	const H = 841.89;

	/** Plaatshouder voor het totaal aantal pagina's. */
	const NB = '{nb}';

	/** Breedtes (1/1000 em) van Helvetica voor tekens 32–255 in WinAnsi. */
	const W_REG = '278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,350,556,350,222,556,333,1000,556,556,333,1000,667,333,1000,350,611,350,350,222,222,333,333,350,556,1000,333,1000,500,333,944,350,500,667,278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500';

	/** Breedtes van Helvetica-Bold. */
	const W_BOLD = '278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,350,556,350,278,556,500,1000,556,556,333,1000,667,333,1000,350,611,350,350,278,278,500,500,350,556,1000,333,1000,556,333,944,350,500,667,278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556';

	/** Unicode → WinAnsi voor 0x80–0x9F. */
	const CP1252 = array(
		0x20AC => 0x80, 0x201A => 0x82, 0x0192 => 0x83, 0x201E => 0x84, 0x2026 => 0x85, 0x2020 => 0x86, 0x2021 => 0x87,
		0x02C6 => 0x88, 0x2030 => 0x89, 0x0160 => 0x8A, 0x2039 => 0x8B, 0x0152 => 0x8C, 0x017D => 0x8E, 0x2018 => 0x91,
		0x2019 => 0x92, 0x201C => 0x93, 0x201D => 0x94, 0x2022 => 0x95, 0x2013 => 0x96, 0x2014 => 0x97, 0x02DC => 0x98,
		0x2122 => 0x99, 0x0161 => 0x9A, 0x203A => 0x9B, 0x0153 => 0x9C, 0x017E => 0x9E, 0x0178 => 0x9F,
	);

	/** @var string[] Inhoud per pagina. */
	private $pages = array();

	/** @var bool Vet lettertype actief. */
	private $bold = false;

	/** @var float Lettergrootte. */
	private $size = 10;

	/** @var string Titel (metadata). */
	private $title;

	/** @var int Aanmaaktijd (metadata, vast gegeven: geen klok). */
	private $ts;

	/** @var array<int,int[]> Breedtetabellen. */
	private static $widths = array();

	/** @var array<string,array> Ingesloten afbeeldingen (sleutel = sha1 van de bytes; één object per afbeelding). */
	private $images = array();

	/** @var array<int,array<string,bool>> Afbeeldingen per pagina (index → sleutels). */
	private $page_images = array();

	/** @var bool Tekst met het ingesloten lettertype (Type0) in plaats van Helvetica. */
	private $unicode = false;

	/** @var PdfFont[] Lettertypen (0 = gewoon, 1 = vet) in unicode-modus. */
	private $fonts = array();

	/** @var array<int,array<int,int>> Gebruikte glyphs per lettertype (glyph → codepunt). */
	private $used = array( 0 => array(), 1 => array() );

	/** @var bool Er kwam tekst voor die alleen het ingesloten lettertype goed toont. */
	private $want = false;

	/**
	 * Document opbouwen met de juiste lettertypen: eerst in WinAnsi; bevat de tekst tekens die alleen het ingesloten
	 * lettertype kent, dan een tweede keer in unicode-modus (de opmaak hangt af van de breedtes).
	 *
	 * @param string   $title Titel (metadata).
	 * @param int      $ts    Tijdstip (metadata).
	 * @param callable $draw  function( Pdf $pdf ): tekent het volledige document.
	 * @return string Bytes.
	 */
	public static function make( $title, $ts, callable $draw ) {
		$pdf = new self( $title, $ts );
		$draw( $pdf );
		if ( $pdf->want ) {
			$uni = new self( $title, $ts, true );
			if ( $uni->unicode ) {
				$draw( $uni );
				return $uni->output();
			}
		}
		return $pdf->output();
	}

	/**
	 * Paden naar de lettertypen (filter `zeplanix_flow/pdf_fonts`: array( 'regular' => pad, 'bold' => pad ), alleen
	 * TrueType met glyf-tabel).
	 *
	 * @return string[] 0 = gewoon, 1 = vet.
	 */
	public static function font_paths() {
		$dir  = defined( 'ZEPLANIX_FLOW_DIR' ) ? ZEPLANIX_FLOW_DIR : dirname( __DIR__, 2 ) . '/';
		$def  = array(
			'regular' => $dir . 'assets/fonts/NotoSans-Regular.ttf',
			'bold'    => $dir . 'assets/fonts/NotoSans-Bold.ttf',
		);
		$f    = function_exists( 'apply_filters' ) ? (array) apply_filters( 'zeplanix_flow/pdf_fonts', $def ) : $def;
		$reg  = isset( $f['regular'] ) ? (string) $f['regular'] : $def['regular'];
		$bold = isset( $f['bold'] ) && '' !== (string) $f['bold'] ? (string) $f['bold'] : $reg;
		return array( $reg, $bold );
	}

	/** Tekst bevatte tekens die alleen het ingesloten lettertype toont (na de eerste opbouw). */
	public function wants_font() {
		return $this->want;
	}

	/** Dit document gebruikt het ingesloten lettertype. */
	public function is_unicode() {
		return $this->unicode;
	}

	/**
	 * Nieuw document.
	 *
	 * @param string $title Titel in de metadata.
	 * @param int    $ts    Tijdstip voor CreationDate (UTC). 0 = geen datum.
	 * @param bool   $unicode Ingesloten lettertype gebruiken (valt terug op Helvetica als het niet laadt).
	 */
	public function __construct( $title = '', $ts = 0, $unicode = false ) {
		$this->title = (string) $title;
		$this->ts    = (int) $ts;
		if ( $unicode ) {
			$fonts = array();
			foreach ( self::font_paths() as $k => $path ) {
				$fonts[ $k ] = PdfFont::load( $path );
			}
			if ( $fonts[0] && $fonts[1] ) {
				$this->fonts   = $fonts;
				$this->unicode = true;
			}
		}
	}

	/** Nieuwe pagina. */
	public function add_page() {
		$this->pages[] = '';
		return count( $this->pages );
	}

	/** Huidig paginanummer. */
	public function page_no() {
		return count( $this->pages );
	}

	/**
	 * Lettertype kiezen.
	 *
	 * @param bool  $bold Vet.
	 * @param float $size Grootte in punten.
	 */
	public function font( $bold, $size ) {
		$this->bold = (bool) $bold;
		$this->size = (float) $size;
	}

	/**
	 * Tekst op een basislijn.
	 *
	 * @param float  $x     Links (L), midden (C) of rechts (R) afhankelijk van $align.
	 * @param float  $y     Basislijn vanaf boven.
	 * @param string $s     Tekst (UTF-8).
	 * @param string $align L|C|R.
	 * @param int[]  $rgb   Kleur.
	 */
	public function text( $x, $y, $s, $align = 'L', array $rgb = array( 23, 32, 29 ) ) {
		$s = self::nfc( (string) $s );
		if ( '' === $s ) {
			return;
		}
		if ( $this->unicode ) {
			list( $hex, $w ) = $this->glyphs( $s, true );
			$str             = '<' . $hex . '>';
		} else {
			$this->scan( $s );
			$enc = self::encode( $s );
			$w   = $this->width_raw( $enc );
			$str = '(' . self::escape( $enc ) . ')';
		}
		if ( 'R' === $align ) {
			$x -= $w;
		} elseif ( 'C' === $align ) {
			$x -= $w / 2;
		}
		$this->out(
			sprintf(
				'BT %s rg /%s %s Tf %s %s Td %s Tj ET',
				self::rgb( $rgb ),
				$this->bold ? 'F2' : 'F1',
				self::n( $this->size ),
				self::n( $x ),
				self::n( self::H - $y ),
				$str
			)
		);
	}

	/**
	 * Breedte van een tekst in punten.
	 *
	 * @param string     $s    Tekst (UTF-8).
	 * @param bool|null  $bold Vet (null = huidig).
	 * @param float|null $size Grootte (null = huidig).
	 * @return float
	 */
	public function width( $s, $bold = null, $size = null ) {
		$keep = array( $this->bold, $this->size );
		if ( null !== $bold ) {
			$this->bold = (bool) $bold;
		}
		if ( null !== $size ) {
			$this->size = (float) $size;
		}
		$s = self::nfc( (string) $s );
		if ( $this->unicode ) {
			$w = $this->glyphs( $s, false )[1];
		} else {
			$this->scan( $s );
			$w = $this->width_raw( self::encode( $s ) );
		}
		list( $this->bold, $this->size ) = $keep;
		return $w;
	}

	/**
	 * Tekst afbreken op woorden binnen een breedte (huidig lettertype). Harde regeleinden blijven.
	 *
	 * @param string $s   Tekst.
	 * @param float  $max Maximale breedte.
	 * @return string[]
	 */
	public function wrap( $s, $max ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', self::nfc( (string) $s ) ) as $para ) {
			$words = preg_split( '/[ \t]+/', trim( $para ) );
			$line  = '';
			foreach ( $words as $word ) {
				if ( '' === $word ) {
					continue;
				}
				$try = '' === $line ? $word : $line . ' ' . $word;
				if ( $this->width( $try ) <= $max ) {
					$line = $try;
					continue;
				}
				if ( '' !== $line ) {
					$out[] = $line;
				}
				// Eén woord breder dan de kolom: hard knippen.
				while ( $this->width( $word ) > $max && self::len( $word ) > 1 ) {
					$cut = self::len( $word );
					while ( $cut > 1 && $this->width( self::sub( $word, 0, $cut ) ) > $max ) {
						--$cut;
					}
					$out[] = self::sub( $word, 0, $cut );
					$word  = self::sub( $word, $cut );
				}
				$line = $word;
			}
			$out[] = $line;
		}
		return $out;
	}

	/**
	 * Lijn.
	 *
	 * @param float $x1 Van x.
	 * @param float $y1 Van y.
	 * @param float $x2 Naar x.
	 * @param float $y2 Naar y.
	 * @param float $w  Dikte.
	 * @param int[] $rgb Kleur.
	 */
	public function line( $x1, $y1, $x2, $y2, $w = 0.5, array $rgb = array( 210, 216, 214 ) ) {
		$this->out( sprintf( '%s RG %s w %s %s m %s %s l S', self::rgb( $rgb ), self::n( $w ), self::n( $x1 ), self::n( self::H - $y1 ), self::n( $x2 ), self::n( self::H - $y2 ) ) );
	}

	/**
	 * Gevuld vlak.
	 *
	 * @param float $x   Links.
	 * @param float $y   Boven.
	 * @param float $w   Breedte.
	 * @param float $h   Hoogte.
	 * @param int[] $rgb Kleur.
	 */
	public function rect( $x, $y, $w, $h, array $rgb ) {
		$this->out( sprintf( '%s rg %s %s %s %s re f', self::rgb( $rgb ), self::n( $x ), self::n( self::H - $y - $h ), self::n( $w ), self::n( $h ) ) );
	}

	/**
	 * Polylijn (bv. een handtekeningstreek).
	 *
	 * @param float[] $pts Platte lijst x1,y1,x2,y2,… (bovenaan = 0).
	 * @param float   $w   Dikte.
	 * @param int[]   $rgb Kleur.
	 */
	public function polyline( array $pts, $w = 1.2, array $rgb = array( 20, 30, 60 ) ) {
		$n = count( $pts ) - ( count( $pts ) % 2 );
		if ( $n < 2 ) {
			return;
		}
		$ops = array( sprintf( '%s %s m', self::n( $pts[0] ), self::n( self::H - $pts[1] ) ) );
		if ( 2 === $n ) { // Eén punt: piepklein streepje zodat een stip zichtbaar blijft.
			$ops[] = sprintf( '%s %s l', self::n( $pts[0] + 0.3 ), self::n( self::H - $pts[1] ) );
		}
		for ( $i = 2; $i < $n; $i += 2 ) {
			$ops[] = sprintf( '%s %s l', self::n( $pts[ $i ] ), self::n( self::H - $pts[ $i + 1 ] ) );
		}
		$this->out( sprintf( "q %s RG %s w 1 J 1 j %s S Q", self::rgb( $rgb ), self::n( $w ), implode( " ", $ops ) ) );
	}

	/**
	 * Afbeelding (JPEG) in een vak. Coördinaten linksboven, zoals de rest.
	 *
	 * @param float $x   Links.
	 * @param float $y   Boven.
	 * @param float $w   Breedte van het vak.
	 * @param float $h   Hoogte van het vak.
	 * @param array $img Resultaat van Image::for_pdf (data, px_w, px_h, cs, invert, rot).
	 */
	public function image( $x, $y, $w, $h, array $img ) {
		if ( empty( $img['data'] ) || (int) $img['px_w'] < 1 || (int) $img['px_h'] < 1 ) {
			return;
		}
		$key = sha1( (string) $img['data'] );
		if ( ! isset( $this->images[ $key ] ) ) {
			$this->images[ $key ] = array( 'n' => count( $this->images ) + 1, 'img' => $img );
		}
		if ( ! $this->pages ) {
			$this->add_page();
		}
		$this->page_images[ count( $this->pages ) - 1 ][ $key ] = true;
		$yb  = self::H - $y - $h;
		$rot = (int) ( $img['rot'] ?? 0 );
		if ( 90 === $rot ) {
			$m = array( 0, -$h, $w, 0, $x, $yb + $h );
		} elseif ( 180 === $rot ) {
			$m = array( -$w, 0, 0, -$h, $x + $w, $yb + $h );
		} elseif ( 270 === $rot ) {
			$m = array( 0, $h, -$w, 0, $x + $w, $yb );
		} else {
			$m = array( $w, 0, 0, $h, $x, $yb );
		}
		$this->out( 'q ' . implode( ' ', array_map( array( __CLASS__, 'n' ), $m ) ) . ' cm /Im' . $this->images[ $key ]['n'] . ' Do Q' );
	}

	/**
	 * Het volledige document als bytes.
	 *
	 * @return string
	 */
	public function output() {
		if ( ! $this->pages ) {
			$this->add_page();
		}
		$total   = count( $this->pages );
		$objs    = array();
		$objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$kids    = array();
		$first   = 6;
		for ( $i = 0; $i < $total; $i++ ) {
			$kids[] = ( $first + 2 * $i ) . ' 0 R';
		}
		$objs[2] = sprintf( '<< /Type /Pages /Kids [%s] /Count %d /MediaBox [0 0 %s %s] >>', implode( ' ', $kids ), $total, self::n( self::W ), self::n( self::H ) );
		$objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		if ( $this->unicode ) {
			$this->pages = $this->page_numbers( $this->pages, $total );
		}
		$info    = '<< /Producer (Zeplanix Flow)';
		if ( '' !== $this->title ) {
			$info .= ' /Title ' . self::utf16( $this->title );
		}
		if ( $this->ts > 0 ) {
			$info .= ' /CreationDate (D:' . gmdate( 'YmdHis', $this->ts ) . "Z)";
		}
		$objs[5] = $info . ' >>';
		foreach ( $this->pages as $i => $content ) {
			$content = $this->unicode ? $content : str_replace( self::NB, (string) $total, $content );
			$filter  = '';
			if ( function_exists( 'gzcompress' ) ) {
				$content = gzcompress( $content, 6 );
				$filter  = ' /Filter /FlateDecode';
			}
			$page_obj = $first + 2 * $i;
			$xobj     = '';
			foreach ( array_keys( $this->page_images[ $i ] ?? array() ) as $key ) {
				$n     = $this->images[ $key ]['n'];
				$xobj .= sprintf( ' /Im%d %d 0 R', $n, $first + 2 * $total + $n - 1 );
			}
			$res = '/Font << /F1 3 0 R /F2 4 0 R >> /ProcSet [/PDF /Text' . ( '' !== $xobj ? ' /ImageC /ImageB' : '' ) . ']' . ( '' !== $xobj ? ' /XObject <<' . $xobj . ' >>' : '' );
			$objs[ $page_obj ]     = sprintf( '<< /Type /Page /Parent 2 0 R /Resources << %s >> /Contents %d 0 R >>', $res, $page_obj + 1 );
			$objs[ $page_obj + 1 ] = sprintf( "<< /Length %d%s >>\nstream\n", strlen( $content ), $filter ) . $content . "\nendstream";
		}
		foreach ( $this->images as $im ) {
			$img    = $im['img'];
			$decode = ! empty( $img['invert'] ) ? ' /Decode [1 0 1 0 1 0 1 0]' : '';
			$objs[ $first + 2 * $total + $im['n'] - 1 ] = sprintf( "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /%s /BitsPerComponent 8 /Filter /DCTDecode%s /Length %d >>\nstream\n", (int) $img['px_w'], (int) $img['px_h'], preg_replace( '/[^A-Za-z]/', '', (string) $img['cs'] ), $decode, strlen( (string) $img['data'] ) ) . $img['data'] . "\nendstream";
		}
		if ( $this->unicode ) {
			$next = max( array_keys( $objs ) ) + 1;
			foreach ( array( 0, 1 ) as $k ) {
				if ( $this->used[ $k ] ) {
					$next = $this->font_objects( $k, $objs, $next );
				}
			}
		}
		ksort( $objs );
		$pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $objs as $num => $body ) {
			$offsets[ $num ] = strlen( $pdf );
			$pdf            .= $num . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$max  = max( array_keys( $objs ) );
		$pdf .= 'xref' . "\n0 " . ( $max + 1 ) . "\n0000000000 65535 f \n";
		for ( $n = 1; $n <= $max; $n++ ) {
			$pdf .= isset( $offsets[ $n ] ) ? sprintf( "%010d 00000 n \n", $offsets[ $n ] ) : "0000000000 65535 f \n";
		}
		$id   = md5( $pdf );
		$pdf .= sprintf( "trailer\n<< /Size %d /Root 1 0 R /Info 5 0 R /ID [<%s> <%s>] >>\nstartxref\n%d\n%%%%EOF\n", $max + 1, $id, $id, $xref );
		return $pdf;
	}

	/* ------------------------------------------------------------------ intern */

	/** Opdracht aan de huidige pagina toevoegen. */
	private function out( $op ) {
		if ( ! $this->pages ) {
			$this->add_page();
		}
		$this->pages[ count( $this->pages ) - 1 ] .= $op . "\n";
	}

	/**
	 * Unicode-modus: tekst → glyph-nummers (4 hex per glyph) en breedte. Paginatotaal ({nb}) blijft als merkteken staan.
	 *
	 * @param string $s    Tekst (NFC).
	 * @param bool   $mark Gebruikte glyphs onthouden (voor de subset).
	 * @return array [hex, breedte in punten]
	 */
	private function glyphs( $s, $mark ) {
		$k    = $this->bold ? 1 : 0;
		$font = $this->fonts[ $k ];
		$q    = $font->gid( 0x3F );
		$hex  = '';
		$sum  = 0.0;
		foreach ( explode( self::NB, $s ) as $i => $part ) {
			if ( $i > 0 ) {
				$hex .= '{nb' . $k . '}';
				foreach ( str_split( self::NB ) as $ch ) {
					$sum += $font->width( $font->gid( ord( $ch ) ) );
				}
			}
			if ( '' === $part || ! preg_match_all( '/./us', $part, $m ) ) {
				if ( '' !== $part ) { // Geen geldige UTF-8: alleen ASCII.
					$m = array( str_split( preg_replace( '/[^\x20-\x7E]/', '?', $part ) ) );
				} else {
					continue;
				}
			}
			foreach ( $m[0] as $ch ) {
				$cp = self::ord( $ch );
				if ( 0x09 === $cp || in_array( $cp, array( 0xA0, 0x202F, 0x2009, 0x2007 ), true ) ) {
					$cp = 0x20;
				} elseif ( $cp < 0x20 || ( $cp >= 0x7F && $cp < 0xA0 ) ) {
					continue;
				}
				$g = $font->gid( $cp );
				if ( ! $g ) {
					$g  = $q;
					$cp = 0x3F;
				}
				if ( $mark && ! isset( $this->used[ $k ][ $g ] ) ) {
					$this->used[ $k ][ $g ] = $cp;
				}
				$hex .= sprintf( '%04X', $g );
				$sum += $font->width( $g );
			}
		}
		return array( $hex, $sum * $this->size / 1000 );
	}

	/**
	 * WinAnsi-modus: noteer of de tekst tekens bevat die WinAnsi niet kent maar het ingesloten lettertype wel.
	 *
	 * @param string $s Tekst (NFC).
	 */
	private function scan( $s ) {
		if ( $this->want || ! preg_match( '/[^\x00-\x7F]/', $s ) || ! preg_match_all( '/./us', $s, $m ) ) {
			return;
		}
		$font = null;
		foreach ( $m[0] as $ch ) {
			$cp = self::ord( $ch );
			if ( $cp < 0x80 || ( $cp >= 0xA0 && $cp <= 0xFF ) || isset( self::CP1252[ $cp ] ) || in_array( $cp, array( 0x202F, 0x2009, 0x2007, 0x2212, 0x2010, 0x2011 ), true ) ) {
				continue;
			}
			if ( null === $font ) {
				$font = PdfFont::load( self::font_paths()[0] );
				if ( ! $font ) {
					return;
				}
			}
			if ( $font->gid( $cp ) ) {
				$this->want = true;
				return;
			}
		}
	}

	/**
	 * Unicode-modus: merktekens {nb0}/{nb1} vervangen door het paginatotaal in glyphs.
	 *
	 * @param string[] $pages Inhoud per pagina.
	 * @param int      $total Aantal pagina's.
	 * @return string[]
	 */
	private function page_numbers( array $pages, $total ) {
		foreach ( array( 0, 1 ) as $k ) {
			$hex = '';
			foreach ( str_split( (string) $total ) as $d ) {
				$g    = $this->fonts[ $k ]->gid( ord( $d ) );
				$hex .= sprintf( '%04X', $g );
				$has  = false;
				foreach ( $pages as $c ) {
					if ( false !== strpos( $c, '{nb' . $k . '}' ) ) {
						$has = true;
						break;
					}
				}
				if ( $has && ! isset( $this->used[ $k ][ $g ] ) ) {
					$this->used[ $k ][ $g ] = ord( $d );
				}
			}
			foreach ( $pages as $i => $c ) {
				$pages[ $i ] = str_replace( '{nb' . $k . '}', $hex, $c );
			}
		}
		return $pages;
	}

	/**
	 * Objecten van een ingesloten lettertype: Type0 (object 3 of 4), CIDFontType2, FontDescriptor, FontFile2, ToUnicode.
	 *
	 * @param int   $k    0 = gewoon, 1 = vet.
	 * @param array $objs Objecten (wordt aangevuld).
	 * @param int   $next Eerste vrije objectnummer.
	 * @return int Volgende vrije objectnummer.
	 */
	private function font_objects( $k, array &$objs, $next ) {
		$font = $this->fonts[ $k ];
		$used = $this->used[ $k ];
		ksort( $used );
		$gids = array_keys( $used );
		$tag  = '';
		foreach ( str_split( substr( md5( $font->name . '|' . implode( ',', $gids ) ), 0, 6 ) ) as $h ) {
			$tag .= chr( 65 + hexdec( $h ) );
		}
		$base  = '/' . $tag . '+' . $font->name;
		$cid   = $next;
		$desc  = $next + 1;
		$file  = $next + 2;
		$tou   = $next + 3;
		$w     = '';
		foreach ( $gids as $g ) {
			$w .= sprintf( ' %d [%s]', $g, self::n( round( $font->width( $g ), 2 ) ) );
		}
		$m          = $font->metrics;
		$objs[ 3 + $k ] = sprintf( '<< /Type /Font /Subtype /Type0 /BaseFont %s /Encoding /Identity-H /DescendantFonts [%d 0 R] /ToUnicode %d 0 R >>', $base, $cid, $tou );
		$objs[ $cid ]   = sprintf( '<< /Type /Font /Subtype /CIDFontType2 /BaseFont %s /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor %d 0 R /DW %s /W [%s ] /CIDToGIDMap /Identity >>', $base, $desc, self::n( round( $font->width( 0 ), 2 ) ), $w );
		$objs[ $desc ]  = sprintf( '<< /Type /FontDescriptor /FontName %s /Flags 4 /FontBBox [%s] /ItalicAngle 0 /Ascent %d /Descent %d /CapHeight %d /StemV %d /FontFile2 %d 0 R >>', $base, implode( ' ', $m['bbox'] ), $m['ascent'], $m['descent'], $m['cap'], $k ? 120 : 80, $file );
		$ttf            = $font->subset( $gids );
		$objs[ $file ]  = self::stream( $ttf, ' /Length1 ' . strlen( $ttf ) );
		$cmap           = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
		foreach ( array_chunk( $used, 100, true ) as $chunk ) {
			$cmap .= count( $chunk ) . " beginbfchar\n";
			foreach ( $chunk as $g => $cp ) {
				$cmap .= sprintf( "<%04X> <%s>\n", $g, self::utf16_hex( $cp ) );
			}
			$cmap .= "endbfchar\n";
		}
		$cmap         .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
		$objs[ $tou ]  = self::stream( $cmap, '' );
		return $next + 4;
	}

	/** Stroom (gecomprimeerd als zlib er is). */
	private static function stream( $bytes, $extra ) {
		$filter = '';
		if ( function_exists( 'gzcompress' ) ) {
			$bytes  = gzcompress( $bytes, 6 );
			$filter = ' /Filter /FlateDecode';
		}
		return sprintf( "<< /Length %d%s%s >>\nstream\n", strlen( $bytes ), $filter, $extra ) . $bytes . "\nendstream";
	}

	/** Codepunt als UTF-16BE in hex. */
	private static function utf16_hex( $cp ) {
		if ( $cp >= 0x10000 ) {
			$cp -= 0x10000;
			return sprintf( '%04X%04X', 0xD800 | ( $cp >> 10 ), 0xDC00 | ( $cp & 0x3FF ) );
		}
		return sprintf( '%04X', $cp );
	}

	/**
	 * Unicode-normalisatie NFC (samengestelde tekens zoals "e" + accent → "é"), als intl beschikbaar is.
	 * Tekst die alleen uit WinAnsi-tekens bestaat, verandert nooit.
	 *
	 * @param string $s Tekst.
	 * @return string
	 */
	private static function nfc( $s ) {
		if ( '' === $s || ! preg_match( '/[^\x00-\x7F]/', $s ) || ! class_exists( '\Normalizer' ) ) {
			return $s;
		}
		$n = \Normalizer::normalize( $s, \Normalizer::FORM_C );
		return is_string( $n ) && '' !== $n ? $n : $s;
	}

	/** Breedte van al gecodeerde WinAnsi-tekst. */
	private function width_raw( $enc ) {
		$key = $this->bold ? 1 : 0;
		if ( ! isset( self::$widths[ $key ] ) ) {
			self::$widths[ $key ] = array_map( 'intval', explode( ',', $key ? self::W_BOLD : self::W_REG ) );
		}
		$t   = self::$widths[ $key ];
		$sum = 0;
		$len = strlen( $enc );
		for ( $i = 0; $i < $len; $i++ ) {
			$c    = ord( $enc[ $i ] );
			$sum += $c >= 32 ? $t[ $c - 32 ] : 0;
		}
		return $sum * $this->size / 1000;
	}

	/**
	 * UTF-8 → WinAnsi (cp1252). Onbekende tekens worden '?'; harde spaties worden gewone spaties.
	 *
	 * @param string $s Tekst.
	 * @return string
	 */
	public static function encode( $s ) {
		$s = (string) $s;
		if ( ! preg_match_all( '/./us', $s, $m ) ) {
			return preg_replace( '/[^\x20-\x7E]/', '?', $s ); // Geen geldige UTF-8: alleen ASCII behouden.
		}
		$out = '';
		foreach ( $m[0] as $ch ) {
			$cp = self::ord( $ch );
			if ( 0x09 === $cp ) {
				$out .= ' ';
			} elseif ( $cp < 0x20 ) {
				continue;
			} elseif ( $cp < 0x80 ) {
				$out .= chr( $cp );
			} elseif ( in_array( $cp, array( 0xA0, 0x202F, 0x2009, 0x2007 ), true ) ) {
				$out .= ' ';
			} elseif ( $cp >= 0xA1 && $cp <= 0xFF ) {
				$out .= chr( $cp );
			} elseif ( isset( self::CP1252[ $cp ] ) ) {
				$out .= chr( self::CP1252[ $cp ] );
			} elseif ( 0x2212 === $cp || 0x2010 === $cp || 0x2011 === $cp ) {
				$out .= '-';
			} else {
				$out .= '?';
			}
		}
		return $out;
	}

	/** Codepunt van één UTF-8-teken. */
	private static function ord( $ch ) {
		$b = array_values( unpack( 'C*', $ch ) );
		$n = count( $b );
		if ( 1 === $n ) {
			return $b[0];
		}
		if ( 2 === $n ) {
			return ( ( $b[0] & 0x1F ) << 6 ) | ( $b[1] & 0x3F );
		}
		if ( 3 === $n ) {
			return ( ( $b[0] & 0x0F ) << 12 ) | ( ( $b[1] & 0x3F ) << 6 ) | ( $b[2] & 0x3F );
		}
		return ( ( $b[0] & 0x07 ) << 18 ) | ( ( $b[1] & 0x3F ) << 12 ) | ( ( $b[2] & 0x3F ) << 6 ) | ( $b[3] & 0x3F );
	}

	/** Lengte in tekens (UTF-8). */
	private static function len( $s ) {
		return preg_match_all( '/./us', (string) $s );
	}

	/** Deel van een UTF-8-tekst. */
	private static function sub( $s, $start, $length = null ) {
		preg_match_all( '/./us', (string) $s, $m );
		return implode( '', array_slice( $m[0], $start, $length ) );
	}

	/** Tekst voor metadata: UTF-16BE met BOM als hexadecimale string (PDF-tekststring). */
	private static function utf16( $s ) {
		$hex = 'FEFF';
		if ( preg_match_all( '/./us', (string) $s, $m ) ) {
			foreach ( $m[0] as $ch ) {
				$cp = self::ord( $ch );
				if ( $cp >= 0x10000 ) {
					$cp  -= 0x10000;
					$hex .= sprintf( '%04X%04X', 0xD800 | ( $cp >> 10 ), 0xDC00 | ( $cp & 0x3FF ) );
				} elseif ( $cp >= 0x20 ) {
					$hex .= sprintf( '%04X', $cp );
				}
			}
		}
		return '<' . $hex . '>';
	}

	/** Haakjes en backslash ontsnappen in een PDF-tekst. */
	private static function escape( $s ) {
		return strtr( $s, array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '\\r' ) );
	}

	/** Getal zonder overbodige nullen, altijd met punt. */
	private static function n( $v ) {
		$s = rtrim( rtrim( sprintf( '%.2F', (float) $v ), '0' ), '.' );
		return '-0' === $s ? '0' : $s;
	}

	/** Kleur 0–255 → PDF-kleur. */
	private static function rgb( array $c ) {
		return sprintf( '%s %s %s', self::n( ( $c[0] ?? 0 ) / 255 ), self::n( ( $c[1] ?? 0 ) / 255 ), self::n( ( $c[2] ?? 0 ) / 255 ) );
	}
}
