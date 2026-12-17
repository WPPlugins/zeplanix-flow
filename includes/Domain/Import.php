<?php
/**
 * C4 (0.15.0-b6): klanten importeren uit een csv- of Excel-bestand (.xlsx). Kolommen koppelen, voorbeeld vóór opslaan,
 * dubbels signaleren en niets overschrijven: een bestaande klant (zelfde e-mail of telefoon, of zelfde naam en postcode)
 * blijft zoals hij is. Eén keer per bestand (sha256), dubbel versturen = één effect, hervatbaar na een time-out, en
 * ongedaan te maken zolang een geïmporteerde klant nog niet gebruikt werd. Alleen de eigenaar.
 *
 * De inhoud van het bestand staat alleen tijdens het koppelen en het voorbeeld in de database (hoogstens 24 uur) en
 * wordt gewist zodra de import klaar of geannuleerd is.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Access;
use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Import van klanten.
 */
final class Import {

	const MAX_BYTES  = 5242880; // 5 MB.
	const MAX_ROWS   = 5000;
	const MAX_COLS   = 40;
	const CELL_MAX   = 500;
	const DATA_MAX   = 3145728; // 3 MB JSON in de database.
	const XML_MAX    = 41943040; // 40 MB uitgepakt per XML-onderdeel van een .xlsx (zipbom).
	const KEEP_HOURS = 24;
	const NOTE_MAX   = 2000;

	/** Velden waarnaar een kolom kan wijzen. */
	public static function fields() {
		return array(
			'first_name' => __( 'First name', 'zeplanix-flow' ),
			'last_name'  => __( 'Last name', 'zeplanix-flow' ),
			'full_name'  => __( 'Full name (first name first)', 'zeplanix-flow' ),
			'company'    => __( 'Company', 'zeplanix-flow' ),
			'vat'        => __( 'VAT number', 'zeplanix-flow' ),
			'email'      => __( 'Email', 'zeplanix-flow' ),
			'phone'      => __( 'Phone', 'zeplanix-flow' ),
			'phone2'     => __( 'Second phone (mobile)', 'zeplanix-flow' ),
			'street'     => __( 'Street (or street and number)', 'zeplanix-flow' ),
			'number'     => __( 'House number', 'zeplanix-flow' ),
			'box'        => __( 'Box', 'zeplanix-flow' ),
			'postcode'   => __( 'Postcode', 'zeplanix-flow' ),
			'city'       => __( 'City', 'zeplanix-flow' ),
			'pc_city'    => __( 'Postcode and city in one column', 'zeplanix-flow' ),
			'country'    => __( 'Country', 'zeplanix-flow' ),
			'locale'     => __( 'Language', 'zeplanix-flow' ),
			'note'       => __( 'Note', 'zeplanix-flow' ),
			'labels'     => __( 'Labels', 'zeplanix-flow' ),
		);
	}

	/** Status van een rij in het voorbeeld en het resultaat. */
	public static function row_statuses() {
		return array(
			'new'      => __( 'New customer', 'zeplanix-flow' ),
			'exists'   => __( 'Already a customer: not changed', 'zeplanix-flow' ),
			'maybe'    => __( 'Possible duplicate: same name and postcode', 'zeplanix-flow' ),
			'dup_file' => __( 'Twice in the file: only the first row counts', 'zeplanix-flow' ),
			'invalid'  => __( 'No name or company: skipped', 'zeplanix-flow' ),
		);
	}

	/** Mag de huidige gebruiker importeren? (alleen de eigenaar) */
	public static function can() {
		return current_user_can( Access::OWNER );
	}

	/* ------------------------------------------------------------------ Bestand lezen */

	/**
	 * Leest een csv- of .xlsx-bestand.
	 *
	 * @param string $path Pad.
	 * @param string $name Oorspronkelijke naam (extensie).
	 * @return array|\WP_Error [ header => string[], rows => [ [ regelnummer, string[] ], … ] ]
	 */
	public static function read_file( $path, $name ) {
		$ext  = strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) );
		$size = is_readable( $path ) ? (int) filesize( $path ) : 0;
		if ( $size <= 0 ) {
			return new \WP_Error( 'import_empty', __( 'The file is empty.', 'zeplanix-flow' ) );
		}
		if ( $size > self::MAX_BYTES ) {
			/* translators: %d: maximum size in MB */
			return new \WP_Error( 'import_size', sprintf( __( 'The file can be at most %d MB. Split it into smaller files.', 'zeplanix-flow' ), (int) ( self::MAX_BYTES / MB_IN_BYTES ) ) );
		}
		$head = (string) file_get_contents( $path, false, null, 0, 8 );
		if ( 'xlsx' === $ext || 0 === strpos( $head, "PK\x03\x04" ) ) {
			$table = self::read_xlsx( $path );
		} elseif ( in_array( $ext, array( 'csv', 'txt', 'tsv' ), true ) ) {
			$table = self::read_csv( (string) file_get_contents( $path ) );
		} elseif ( 'xls' === $ext || 0 === strpos( $head, "\xD0\xCF\x11\xE0" ) ) {
			return new \WP_Error( 'import_xls', __( 'Old Excel files (.xls) cannot be read. In Excel, choose Save as › Excel workbook (.xlsx) or CSV.', 'zeplanix-flow' ) );
		} else {
			return new \WP_Error( 'import_type', __( 'Only CSV and Excel files (.csv, .xlsx) can be imported.', 'zeplanix-flow' ) );
		}
		return is_wp_error( $table ) ? $table : self::tidy( $table );
	}

	/**
	 * Csv lezen: BOM weg, Windows-1252 → UTF-8, scheidingsteken raden (; , tab), velden met regeleinden tussen aanhalingstekens.
	 *
	 * @param string $bytes Inhoud.
	 * @return array Rijen (string[]), nog zonder kop.
	 */
	public static function read_csv( $bytes ) {
		$bytes = (string) $bytes;
		if ( 0 === strpos( $bytes, "\xEF\xBB\xBF" ) ) {
			$bytes = substr( $bytes, 3 );
		} elseif ( 0 === strpos( $bytes, "\xFF\xFE" ) || 0 === strpos( $bytes, "\xFE\xFF" ) ) {
			$bytes = self::utf16( $bytes );
		}
		if ( 1 !== preg_match( '//u', $bytes ) ) { // Niet seems_utf8(): verouderd sinds WordPress 6.9 (melding in debug.log).
			$bytes = self::cp1252( $bytes );
		}
		$bytes = str_replace( array( "\r\n", "\r" ), "\n", $bytes );
		$first = (string) strtok( $bytes, "\n" );
		$delim = ';';
		$best  = -1;
		foreach ( array( ';', ',', "\t", '|' ) as $d ) {
			$n = substr_count( preg_replace( '/"[^"]*"/', '', $first ), $d );
			if ( $n > $best ) {
				$best  = $n;
				$delim = $d;
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- stroom in het geheugen (php://temp/php://output), geen bestand op schijf
		$h = fopen( 'php://temp', 'r+' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- stroom in het geheugen (php://temp/php://output), geen bestand op schijf
		fwrite( $h, $bytes );
		rewind( $h );
		$rows = array();
		$no   = 0;
		while ( false !== ( $r = fgetcsv( $h, 0, $delim, '"', '' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition -- lus over de csv-regels
			$no++;
			$rows[ $no ] = array_map( 'strval', (array) $r );
			if ( count( $rows ) > self::MAX_ROWS + 1 ) {
				break;
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stroom in het geheugen (php://temp/php://output), geen bestand op schijf
		fclose( $h );
		return $rows;
	}

	/** UTF-16 met BOM → UTF-8 (Excel "Unicode-tekst"). */
	private static function utf16( $bytes ) {
		$le  = 0 === strpos( $bytes, "\xFF\xFE" );
		$out = '';
		$len = strlen( $bytes );
		for ( $i = 2; $i + 1 < $len; $i += 2 ) {
			$c = $le ? ord( $bytes[ $i ] ) | ( ord( $bytes[ $i + 1 ] ) << 8 ) : ( ord( $bytes[ $i ] ) << 8 ) | ord( $bytes[ $i + 1 ] );
			if ( $c >= 0xD800 && $c <= 0xDBFF && $i + 3 < $len ) {
				$d = $le ? ord( $bytes[ $i + 2 ] ) | ( ord( $bytes[ $i + 3 ] ) << 8 ) : ( ord( $bytes[ $i + 2 ] ) << 8 ) | ord( $bytes[ $i + 3 ] );
				$c = 0x10000 + ( ( $c - 0xD800 ) << 10 ) + ( $d - 0xDC00 );
				$i += 2;
			}
			$out .= self::chr( $c );
		}
		return $out;
	}

	/** Eén codepunt als UTF-8. */
	private static function chr( $c ) {
		if ( $c < 0x80 ) {
			return chr( $c );
		}
		if ( $c < 0x800 ) {
			return chr( 0xC0 | ( $c >> 6 ) ) . chr( 0x80 | ( $c & 0x3F ) );
		}
		if ( $c < 0x10000 ) {
			return chr( 0xE0 | ( $c >> 12 ) ) . chr( 0x80 | ( ( $c >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $c & 0x3F ) );
		}
		return chr( 0xF0 | ( $c >> 18 ) ) . chr( 0x80 | ( ( $c >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $c >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $c & 0x3F ) );
	}

	/** Windows-1252 → UTF-8 zonder mbstring of iconv (Excel op Windows bewaart csv zo). */
	public static function cp1252( $bytes ) {
		static $map = array(
			0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E, 0x85 => 0x2026, 0x86 => 0x2020, 0x87 => 0x2021,
			0x88 => 0x02C6, 0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152, 0x8E => 0x017D, 0x91 => 0x2018,
			0x92 => 0x2019, 0x93 => 0x201C, 0x94 => 0x201D, 0x95 => 0x2022, 0x96 => 0x2013, 0x97 => 0x2014, 0x98 => 0x02DC,
			0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A, 0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178,
		);
		$out = '';
		$len = strlen( $bytes );
		for ( $i = 0; $i < $len; $i++ ) {
			$b    = ord( $bytes[ $i ] );
			$out .= $b < 0x80 ? $bytes[ $i ] : self::chr( $map[ $b ] ?? ( $b >= 0xA0 ? $b : 0xFFFD ) );
		}
		return $out;
	}

	/**
	 * Eerste werkblad van een .xlsx lezen met ZipArchive en SimpleXML (geen composer). Geen externe entiteiten, geen DOCTYPE,
	 * grens op de uitgepakte grootte.
	 *
	 * @param string $path Pad.
	 * @return array|\WP_Error Rijen (string[]).
	 */
	public static function read_xlsx( $path ) {
		if ( ! class_exists( '\ZipArchive' ) || ! function_exists( 'simplexml_load_string' ) ) {
			return new \WP_Error( 'import_noxlsx', __( 'This server cannot read Excel files. In Excel, choose Save as › CSV and import that file.', 'zeplanix-flow' ) );
		}
		$bad = new \WP_Error( 'import_badxlsx', __( 'This Excel file could not be read. In Excel, choose Save as › CSV and import that file.', 'zeplanix-flow' ) );
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return $bad;
		}
		$get = static function ( $name ) use ( $zip ) {
			$st = $zip->statName( $name );
			if ( ! $st || (int) $st['size'] > self::XML_MAX ) {
				return null;
			}
			$x = $zip->getFromName( $name );
			if ( false === $x || false !== stripos( $x, '<!DOCTYPE' ) || false !== stripos( $x, '<!ENTITY' ) ) {
				return null;
			}
			// Geen externe entiteiten: DOCTYPE/ENTITY hierboven geweigerd, geen LIBXML_NOENT, LIBXML_NONET (0.15.5).
			$old  = libxml_use_internal_errors( true );
			$xml  = simplexml_load_string( $x, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT );
			libxml_clear_errors();
			libxml_use_internal_errors( $old );
			return false === $xml ? null : $xml;
		};
		// Eerste werkblad volgens workbook.xml en de relaties; terugval: sheet1.xml.
		$sheet = 'xl/worksheets/sheet1.xml';
		$wb    = $get( 'xl/workbook.xml' );
		$rels  = $get( 'xl/_rels/workbook.xml.rels' );
		if ( $wb && $rels && isset( $wb->sheets->sheet[0] ) ) {
			$rid = (string) $wb->sheets->sheet[0]->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' )->id;
			foreach ( $rels->Relationship as $rel ) {
				if ( (string) $rel['Id'] === $rid ) {
					$t     = ltrim( (string) $rel['Target'], '/' );
					$t     = 0 === strpos( $t, 'xl/' ) ? $t : 'xl/' . $t;
					$sheet = false === strpos( $t, '..' ) ? $t : $sheet;
				}
			}
		}
		$shared = array();
		$ss     = $get( 'xl/sharedStrings.xml' );
		if ( $ss ) {
			foreach ( $ss->si as $si ) {
				$shared[] = self::xlsx_text( $si );
			}
		}
		$ws = $get( $sheet );
		$zip->close();
		if ( ! $ws || ! isset( $ws->sheetData ) ) {
			return $bad;
		}
		$rows = array();
		$auto = 0;
		foreach ( $ws->sheetData->row as $row ) {
			$no   = isset( $row['r'] ) ? (int) $row['r'] : $auto + 1;
			$auto = $no;
			$out  = array();
			$col  = 0;
			foreach ( $row->c as $c ) {
				$ref = (string) $c['r'];
				$col = '' !== $ref ? self::col_index( $ref ) : $col + 1;
				if ( $col < 1 || $col > self::MAX_COLS ) {
					continue;
				}
				$type = (string) $c['t'];
				if ( 's' === $type ) {
					$v = $shared[ (int) $c->v ] ?? '';
				} elseif ( 'inlineStr' === $type ) {
					$v = self::xlsx_text( $c->is );
				} elseif ( 'b' === $type ) {
					$v = '1' === (string) $c->v ? '1' : '0';
				} else {
					$v = (string) $c->v;
					if ( '' === $type || 'n' === $type ) {
						$v = self::xlsx_number( $v );
					}
				}
				$out[ $col - 1 ] = $v;
			}
			if ( $out ) {
				$max  = max( array_keys( $out ) );
				$full = array_fill( 0, $max + 1, '' );
				foreach ( $out as $i => $v ) {
					$full[ $i ] = $v;
				}
				$rows[ $no ] = $full;
			}
			if ( count( $rows ) > self::MAX_ROWS + 1 ) {
				break;
			}
		}
		return $rows;
	}

	/** Tekst van een gedeelde of inline tekst (ook met opmaakstukken r/t). */
	private static function xlsx_text( $node ) {
		if ( ! $node ) {
			return '';
		}
		if ( isset( $node->t ) && ! isset( $node->r ) ) {
			return (string) $node->t;
		}
		$s = '';
		foreach ( $node->r as $r ) {
			$s .= (string) $r->t;
		}
		return $s;
	}

	/** Getal uit Excel als tekst: geen "4.78E+8" en geen ".0" bij een geheel getal (telefoonnummers, postcodes). */
	private static function xlsx_number( $v ) {
		if ( preg_match( '/^-?\d+(\.\d+)?[eE][+-]?\d+$/', $v ) ) {
			$f = (float) $v;
			return floor( $f ) === $f && abs( $f ) < 1e15 ? sprintf( '%.0f', $f ) : $v;
		}
		return preg_match( '/^(-?\d+)\.0+$/', $v, $m ) ? $m[1] : $v;
	}

	/** "AB12" → 28. */
	private static function col_index( $ref ) {
		$n = 0;
		if ( preg_match( '/^([A-Z]+)/', strtoupper( $ref ), $m ) ) {
			foreach ( str_split( $m[1] ) as $ch ) {
				$n = $n * 26 + ( ord( $ch ) - 64 );
			}
		}
		return $n;
	}

	/**
	 * Kop en rijen opschonen: eerste niet-lege rij = kop, lege rijen weg, cellen bijgesneden en zonder stuurtekens.
	 *
	 * @param array $rows Regelnummer => cellen.
	 * @return array|\WP_Error
	 */
	private static function tidy( array $rows ) {
		$header = null;
		$out    = array();
		foreach ( $rows as $no => $cells ) {
			$cells = array_slice( array_map( array( __CLASS__, 'cell' ), (array) $cells ), 0, self::MAX_COLS );
			if ( '' === implode( '', $cells ) ) {
				continue;
			}
			if ( null === $header ) {
				$header = $cells;
				continue;
			}
			$out[] = array( (int) $no, $cells );
			if ( count( $out ) > self::MAX_ROWS ) {
				/* translators: %d: maximum number of rows */
				return new \WP_Error( 'import_rows', sprintf( __( 'The file has more than %d rows. Split it into smaller files.', 'zeplanix-flow' ), self::MAX_ROWS ) );
			}
		}
		if ( null === $header || ! $out ) {
			return new \WP_Error( 'import_norows', __( 'No rows found. The first row must contain the column names, the customers start on the second row.', 'zeplanix-flow' ) );
		}
		$width = count( $header );
		foreach ( $out as $r ) {
			$width = max( $width, count( $r[1] ) );
		}
		$header = array_pad( $header, $width, '' );
		foreach ( $out as $i => $r ) {
			$out[ $i ][1] = array_pad( $r[1], $width, '' );
		}
		return array(
			'header' => $header,
			'rows'   => $out,
		);
	}

	/** Eén cel: geldige UTF-8, zonder stuurtekens, bijgesneden en ingekort. */
	public static function cell( $v ) {
		$v = (string) $v;
		if ( '' !== $v && 1 !== preg_match( '//u', $v ) ) {
			// Ongeldige bytes weg, geldige UTF-8 behouden (zonder iconv: dat geeft een notice in debug.log).
			preg_match_all( '/[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}/', $v, $m );
			$v = implode( '', $m[0] );
		}
		$v = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $v );
		$v = trim( str_replace( "\xC2\xA0", ' ', $v ) );
		return \Zeplanix\Flow\Core\Str::sub( $v, 0, self::CELL_MAX );
	}

	/* ------------------------------------------------------------------ Kolommen koppelen */

	/** Kolomnaam in vaste vorm: kleine letters, zonder accenten, leestekens of spaties. */
	private static function key( $s ) {
		return preg_replace( '/[^a-z0-9]+/', '', strtolower( remove_accents( (string) $s ) ) );
	}

	/**
	 * Kolommen raden uit de kop (Nederlands, Frans, Engels, Duits, Spaans, Italiaans). Elk veld hoogstens één keer.
	 *
	 * @param string[] $header Kop.
	 * @return array Kolomindex => veld ('' = niet importeren).
	 */
	public static function guess( array $header ) {
		$words = array(
			'first_name' => array( 'voornaam', 'firstname', 'prenom', 'vorname', 'givenname', 'voornamen', 'nombre', 'nome' ),
			'last_name'  => array( 'achternaam', 'familienaam', 'lastname', 'surname', 'nom', 'nomdefamille', 'nachname', 'naam', 'apellido', 'apellidos', 'cognome' ),
			'full_name'  => array( 'volledigenaam', 'fullname', 'naamklant', 'klantnaam', 'klant', 'contactpersoon', 'contact', 'name', 'nomcomplet', 'customer', 'nombrecompleto', 'nomecompleto', 'cliente' ),
			'company'    => array( 'bedrijf', 'bedrijfsnaam', 'firma', 'firmanaam', 'company', 'companyname', 'organisatie', 'organization', 'societe', 'entreprise', 'firmenname', 'empresa', 'azienda', 'ragionesociale' ),
			'vat'        => array( 'btw', 'btwnummer', 'btwnr', 'ondernemingsnummer', 'vat', 'vatnumber', 'tva', 'numerotva', 'ustid', 'nif', 'cif', 'partitaiva', 'piva' ),
			'email'      => array( 'email', 'emailadres', 'mail', 'emailaddress', 'courriel', 'adresseemail', 'mailadres', 'correo', 'correoelectronico' ),
			'phone'      => array( 'telefoon', 'tel', 'telefoonnummer', 'telnr', 'phone', 'phonenumber', 'telephone', 'telefon', 'vast', 'vastetelefoon', 'telefono' ),
			'phone2'     => array( 'gsm', 'mobiel', 'mobile', 'gsmnummer', 'mobielnummer', 'portable', 'handy', 'cell', 'cellphone', 'movil', 'cellulare' ),
			'street'     => array( 'straat', 'adres', 'straatennummer', 'straatnr', 'address', 'street', 'rue', 'adresse', 'strasse', 'address1', 'adresregel1', 'calle', 'direccion', 'domicilio', 'indirizzo', 'via' ),
			'number'     => array( 'huisnummer', 'nr', 'nummer', 'number', 'housenumber', 'numero', 'hausnummer' ),
			'box'        => array( 'bus', 'busnummer', 'box', 'boite' ),
			'postcode'   => array( 'postcode', 'postnummer', 'zip', 'zipcode', 'postalcode', 'codepostal', 'cp', 'plz', 'codigopostal', 'cap' ),
			'city'       => array( 'gemeente', 'stad', 'plaats', 'woonplaats', 'city', 'town', 'ville', 'localite', 'commune', 'ort', 'ciudad', 'localidad', 'poblacion', 'municipio', 'citta', 'comune', 'localita' ),
			'pc_city'    => array( 'postcodeengemeente', 'postcodegemeente', 'postcodeplaats', 'postcodeenplaats', 'postcodeenwoonplaats', 'cpville', 'zipcity' ),
			'country'    => array( 'land', 'country', 'pays', 'pais', 'paese', 'nazione' ),
			'locale'     => array( 'taal', 'language', 'langue', 'sprache', 'idioma', 'lingua' ),
			'note'       => array( 'opmerking', 'opmerkingen', 'notitie', 'notities', 'notes', 'note', 'remarque', 'remarques', 'commentaar', 'info', 'nota', 'notas', 'observaciones' ),
			'labels'     => array( 'labels', 'label', 'tags', 'tag', 'groep', 'categorie', 'category', 'etiqueta', 'etiquetas', 'etichetta', 'etichette' ),
		);
		$map  = array();
		$used = array();
		foreach ( $header as $i => $h ) {
			$k        = self::key( $h );
			$map[ $i ] = '';
			foreach ( $words as $field => $list ) {
				if ( '' !== $k && ! isset( $used[ $field ] ) && in_array( $k, $list, true ) ) {
					$map[ $i ]       = $field;
					$used[ $field ] = true;
					break;
				}
			}
		}
		// "Naam" zonder voornaamkolom is meestal de volledige naam.
		if ( isset( $used['last_name'] ) && ! isset( $used['first_name'] ) && ! isset( $used['full_name'] ) ) {
			foreach ( $map as $i => $f ) {
				if ( 'last_name' === $f && 'naam' === self::key( $header[ $i ] ) ) {
					$map[ $i ] = 'full_name';
				}
			}
		}
		return $map;
	}

	/**
	 * Koppeling opschonen: alleen bekende velden, elk veld één keer (de eerste kolom wint).
	 *
	 * @param array $map   Kolomindex => veld.
	 * @param int   $width Aantal kolommen.
	 * @return array
	 */
	public static function clean_map( array $map, $width ) {
		$fields = self::fields();
		$out    = array();
		$used   = array();
		for ( $i = 0; $i < (int) $width; $i++ ) {
			$f = sanitize_key( (string) ( $map[ $i ] ?? '' ) );
			if ( '' !== $f && isset( $fields[ $f ] ) && ! isset( $used[ $f ] ) ) {
				$out[ $i ]  = $f;
				$used[ $f ] = true;
			} else {
				$out[ $i ] = '';
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ Waarden van een rij */

	/** Landcode uit "BE", "België", "Belgium", "Nederland", …; leeg = land van de zaak. */
	private static function country( $v ) {
		$k = self::key( $v );
		if ( '' === $k ) {
			return strtoupper( (string) Util::setting( 'country' ) );
		}
		$names = array(
			'BE' => array( 'be', 'bel', 'belgie', 'belgium', 'belgique', 'belgien' ),
			'NL' => array( 'nl', 'nld', 'nederland', 'netherlands', 'paysbas', 'niederlande', 'holland' ),
			'FR' => array( 'fr', 'fra', 'frankrijk', 'france', 'frankreich' ),
			'DE' => array( 'de', 'deu', 'duitsland', 'germany', 'allemagne', 'deutschland' ),
			'LU' => array( 'lu', 'lux', 'luxemburg', 'luxembourg' ),
			'ES' => array( 'es', 'esp', 'spanje', 'spain', 'espagne', 'spanien', 'espana' ),
			'IT' => array( 'it', 'ita', 'italie', 'italy', 'italien', 'italia' ),
		);
		foreach ( $names as $cc => $list ) {
			if ( in_array( $k, $list, true ) ) {
				return $cc;
			}
		}
		return preg_match( '/^[A-Za-z]{2}$/D', $k ) ? strtoupper( $k ) : strtoupper( (string) Util::setting( 'country' ) );
	}

	/** Taal: "nl", "NL", "Nederlands", "fr_BE", … → WordPress-taalcode; onbekend = leeg. */
	private static function locale( $v, $cc ) {
		$v = trim( (string) $v );
		if ( preg_match( '/^([a-z]{2})[_-]([A-Za-z]{2})$/', $v, $m ) ) {
			return $m[1] . '_' . strtoupper( $m[2] );
		}
		$k     = self::key( $v );
		$langs = array(
			'nl' => array( 'nl', 'nederlands', 'dutch', 'vlaams', 'neerlandais' ),
			'fr' => array( 'fr', 'frans', 'french', 'francais' ),
			'de' => array( 'de', 'duits', 'german', 'deutsch', 'allemand' ),
			'en' => array( 'en', 'engels', 'english', 'anglais' ),
			'es' => array( 'es', 'spaans', 'spanish', 'espagnol', 'spanisch', 'espanol', 'castellano' ),
			'it' => array( 'it', 'italiaans', 'italian', 'italien', 'italienisch', 'italiano' ),
		);
		foreach ( $langs as $l => $list ) {
			if ( in_array( $k, $list, true ) ) {
				$full = array(
					'nl' => 'BE' === $cc ? 'nl_BE' : 'nl_NL',
					'fr' => 'BE' === $cc ? 'fr_BE' : 'fr_FR',
					'de' => 'de_DE',
					'en' => 'en_GB',
					'es' => 'es_ES',
					'it' => 'it_IT',
				);
				return $full[ $l ];
			}
		}
		return '';
	}

	/**
	 * Telefoon zoals bewaard. Excel laat de 0 vooraan weg als de kolom een getal is (478123456): 8 of 9 cijfers zonder 0,
	 * + of 00 in België of Nederland krijgen de 0 terug.
	 */
	public static function phone( $v, $cc ) {
		$v = trim( (string) $v );
		if ( preg_match( '/^[1-9]\d{7,8}$/', $v ) && in_array( $cc, array( 'BE', 'NL' ), true ) ) {
			return '0' . $v;
		}
		return $v;
	}

	/**
	 * Contactgegevens uit één rij volgens de koppeling.
	 *
	 * @param string[] $cells Cellen.
	 * @param array    $map   Kolomindex => veld.
	 * @return array first_name, last_name, company, vat, email, phone, street, postcode, city, country, locale, note,
	 *               labels (string[]), warnings (string[]).
	 */
	public static function values( array $cells, array $map ) {
		$v = array_fill_keys( array_keys( self::fields() ), '' );
		foreach ( $map as $i => $f ) {
			if ( '' !== $f && isset( $cells[ $i ] ) && '' === $v[ $f ] ) {
				$v[ $f ] = self::cell( $cells[ $i ] );
			}
		}
		$warn  = array();
		$notes = array();
		$first = sanitize_text_field( $v['first_name'] );
		$last  = sanitize_text_field( $v['last_name'] );
		if ( '' === $first && '' === $last && '' !== $v['full_name'] ) {
			$parts = preg_split( '/\s+/u', sanitize_text_field( $v['full_name'] ), 2 );
			$first = (string) $parts[0];
			$last  = (string) ( $parts[1] ?? '' );
		}
		$cc    = self::country( $v['country'] );
		$email = '';
		if ( '' !== $v['email'] ) {
			$e = sanitize_email( $v['email'] );
			if ( $e && is_email( $e ) ) {
				$email = $e;
			} else {
				$warn[]  = 'email';
				/* translators: %s: the email address from the file */
				$notes[] = sprintf( __( 'Email from the import (not valid): %s', 'zeplanix-flow' ), sanitize_text_field( $v['email'] ) );
			}
		}
		$p1    = self::phone( sanitize_text_field( $v['phone'] ), $cc );
		$p2    = self::phone( sanitize_text_field( $v['phone2'] ), $cc );
		$n1    = Util::norm_phone( $p1, $cc );
		$n2    = Util::norm_phone( $p2, $cc );
		$phone = '' !== $n1 ? $p1 : ( '' !== $n2 ? $p2 : '' );
		if ( '' !== $n1 && '' !== $n2 && $n1 !== $n2 ) {
			/* translators: %s: phone number */
			$notes[] = sprintf( __( 'Second phone: %s', 'zeplanix-flow' ), $p2 );
		}
		$short = array_filter( array( '' !== $p1 && '' === $n1 ? $p1 : '', '' !== $p2 && '' === $n2 ? $p2 : '' ) );
		if ( $short ) {
			$warn[]  = 'phone';
			/* translators: %s: the phone number from the file */
			$notes[] = sprintf( __( 'Phone from the import (too short): %s', 'zeplanix-flow' ), implode( ' ', $short ) );
		}
		$street = sanitize_text_field( $v['street'] );
		if ( '' !== $v['number'] ) {
			$street = trim( $street . ' ' . sanitize_text_field( $v['number'] ) );
		}
		if ( '' !== $v['box'] ) {
			/* translators: %s: box number of an address */
			$street = trim( $street . ' ' . sprintf( __( 'box %s', 'zeplanix-flow' ), sanitize_text_field( $v['box'] ) ) );
		}
		$pc   = sanitize_text_field( $v['postcode'] );
		$city = sanitize_text_field( $v['city'] );
		if ( '' !== $v['pc_city'] && preg_match( '/^\s*((?:[A-Z]{1,2}-)?\d{4,5}(?:\s?[A-Z]{2}(?=\s))?)\s+(.+)$/u', sanitize_text_field( $v['pc_city'] ), $m ) ) {
			$pc   = '' !== $pc ? $pc : $m[1];
			$city = '' !== $city ? $city : trim( $m[2] );
		} elseif ( '' !== $v['pc_city'] && '' === $city ) {
			$city = sanitize_text_field( $v['pc_city'] );
		}
		$note = sanitize_textarea_field( $v['note'] );
		if ( $notes ) {
			$note = trim( $note . "\n" . implode( "\n", $notes ) );
		}
		$labels = array();
		foreach ( preg_split( '/[,;|]/', (string) $v['labels'] ) as $l ) {
			$l = Crm::norm_label( $l );
			if ( '' !== $l && ! in_array( \Zeplanix\Flow\Core\Str::lower( $l ), array_map( array( 'Zeplanix\\Flow\\Core\\Str', 'lower' ), $labels ), true ) ) {
				$labels[] = $l;
			}
		}
		return array(
			'first_name' => \Zeplanix\Flow\Core\Str::sub( $first, 0, 100 ),
			'last_name'  => \Zeplanix\Flow\Core\Str::sub( $last, 0, 100 ),
			'company'    => \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( $v['company'] ), 0, 190 ),
			'vat'        => \Zeplanix\Flow\Core\Str::sub( sanitize_text_field( $v['vat'] ), 0, 40 ),
			'email'      => \Zeplanix\Flow\Core\Str::sub( $email, 0, 190 ),
			'phone'      => \Zeplanix\Flow\Core\Str::sub( $phone, 0, 40 ),
			'street'     => \Zeplanix\Flow\Core\Str::sub( $street, 0, 190 ),
			'postcode'   => \Zeplanix\Flow\Core\Str::sub( strtoupper( preg_replace( '/\s+/', '', $pc ) ), 0, 20 ),
			'city'       => \Zeplanix\Flow\Core\Str::sub( $city, 0, 120 ),
			'country'    => $cc,
			'locale'     => self::locale( $v['locale'], $cc ),
			'note'       => \Zeplanix\Flow\Core\Str::sub( $note, 0, self::NOTE_MAX ),
			'labels'     => array_slice( $labels, 0, Crm::LABELS_MAX ),
			'warnings'   => $warn,
		);
	}

	/** Naam als sleutel voor "zelfde naam en postcode": kleine letters, zonder accenten; zonder naam het bedrijf. */
	public static function name_key( $first, $last, $company ) {
		$n = trim( preg_replace( '/\s+/u', ' ', $first . ' ' . $last ) );
		$n = '' !== $n ? $n : trim( preg_replace( '/\s+/u', ' ', (string) $company ) );
		return \Zeplanix\Flow\Core\Str::lower( remove_accents( $n ) );
	}

	/**
	 * Beslissing voor één rij.
	 *
	 * @param array    $v     values().
	 * @param callable $find  function( $email_norm, $phone_norm, $postcode, $name_key ): ?array [ id, how ].
	 * @param array    $seen  Sleutels van eerdere rijen in het bestand (by ref).
	 * @param int      $no    Regelnummer.
	 * @return array [ status, match (contact-id of regelnummer), how ]
	 */
	public static function decide( array $v, callable $find, array &$seen, $no ) {
		if ( '' === $v['first_name'] . $v['last_name'] . $v['company'] ) {
			return array( 'invalid', 0, '' );
		}
		$cc    = $v['country'];
		$en    = Util::norm_email( $v['email'] );
		$pn    = Util::norm_phone( $v['phone'], $cc );
		$nk    = self::name_key( $v['first_name'], $v['last_name'], $v['company'] );
		$pc    = $v['postcode'];
		$keys  = array_filter( array( $en ? 'e:' . $en : '', $pn ? 'p:' . $pn : '', ( '' !== $pc && '' !== $nk ) ? 'n:' . $pc . '|' . $nk : '' ) );
		$hit   = $find( $en, $pn, $pc, $nk );
		$first = 0;
		foreach ( $keys as $k ) {
			if ( isset( $seen[ $k ] ) ) {
				$first = $seen[ $k ];
				break;
			}
		}
		foreach ( $keys as $k ) {
			if ( ! isset( $seen[ $k ] ) ) {
				$seen[ $k ] = (int) $no;
			}
		}
		if ( $hit && 'name' !== $hit['how'] ) {
			return array( 'exists', (int) $hit['id'], $hit['how'] );
		}
		if ( $first ) {
			return array( 'dup_file', $first, '' );
		}
		if ( $hit ) {
			return array( 'maybe', (int) $hit['id'], 'name' );
		}
		return array( 'new', 0, '' );
	}

	/**
	 * Bestaande klant zoeken in de database: e-mail, dan telefoon, dan zelfde naam en postcode.
	 *
	 * @return array|null [ id, how ]
	 */
	public static function find_live( $en, $pn, $pc, $nk ) {
		global $wpdb;
		$t = Db::t( 'contacts' );
		if ( $en ) {
			$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE email_norm = %s ORDER BY id ASC LIMIT 1", $en ) );
			if ( $id ) {
				return array( 'id' => (int) $id, 'how' => 'email' );
			}
		}
		if ( $pn ) {
			$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE phone_norm = %s ORDER BY id ASC LIMIT 1", $pn ) );
			if ( $id ) {
				return array( 'id' => (int) $id, 'how' => 'phone' );
			}
		}
		if ( '' !== $pc && '' !== $nk ) {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT c.id, c.first_name, c.last_name, c.company FROM {$t} c JOIN " . Db::t( 'addresses' ) . ' a ON a.contact_id = c.id WHERE a.postcode = %s ORDER BY c.id ASC LIMIT 500', $pc ), ARRAY_A );
			foreach ( $rows as $r ) {
				if ( self::name_key( $r['first_name'], $r['last_name'], $r['company'] ) === $nk ) {
					return array( 'id' => (int) $r['id'], 'how' => 'name' );
				}
			}
		}
		return null;
	}

	/**
	 * Zoeker voor het voorbeeld: alle e-mails, telefoons en postcodes van het bestand in enkele query's.
	 *
	 * @param array $vals Lijst van values().
	 * @return callable
	 */
	private static function finder_batch( array $vals ) {
		global $wpdb;
		$t      = Db::t( 'contacts' );
		$emails = array();
		$phones = array();
		$pcs    = array();
		foreach ( $vals as $v ) {
			$en = Util::norm_email( $v['email'] );
			$pn = Util::norm_phone( $v['phone'], $v['country'] );
			if ( $en ) {
				$emails[ $en ] = true;
			}
			if ( $pn ) {
				$phones[ $pn ] = true;
			}
			if ( '' !== $v['postcode'] ) {
				$pcs[ $v['postcode'] ] = true;
			}
		}
		$by = array(
			'email' => array(),
			'phone' => array(),
			'name'  => array(),
		);
		$in = static function ( $col, array $list, $sql ) use ( $wpdb ) {
			$out = array();
			foreach ( array_chunk( array_keys( $list ), 400 ) as $chunk ) {
				$ph  = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- plaatshouders per waarde
				$out = array_merge( $out, (array) $wpdb->get_results( $wpdb->prepare( str_replace( '{IN}', $ph, $sql ), $chunk ), ARRAY_A ) );
			}
			return $out;
		};
		foreach ( $in( 'email_norm', $emails, "SELECT id, email_norm AS k FROM {$t} WHERE email_norm IN ({IN}) ORDER BY id ASC" ) as $r ) {
			$by['email'][ $r['k'] ] = $by['email'][ $r['k'] ] ?? (int) $r['id'];
		}
		foreach ( $in( 'phone_norm', $phones, "SELECT id, phone_norm AS k FROM {$t} WHERE phone_norm IN ({IN}) ORDER BY id ASC" ) as $r ) {
			$by['phone'][ $r['k'] ] = $by['phone'][ $r['k'] ] ?? (int) $r['id'];
		}
		foreach ( $in( 'postcode', $pcs, "SELECT c.id, c.first_name, c.last_name, c.company, a.postcode FROM {$t} c JOIN " . Db::t( 'addresses' ) . ' a ON a.contact_id = c.id WHERE a.postcode IN ({IN}) ORDER BY c.id ASC' ) as $r ) {
			$k                = $r['postcode'] . '|' . self::name_key( $r['first_name'], $r['last_name'], $r['company'] );
			$by['name'][ $k ] = $by['name'][ $k ] ?? (int) $r['id'];
		}
		return static function ( $en, $pn, $pc, $nk ) use ( $by ) {
			if ( $en && isset( $by['email'][ $en ] ) ) {
				return array( 'id' => $by['email'][ $en ], 'how' => 'email' );
			}
			if ( $pn && isset( $by['phone'][ $pn ] ) ) {
				return array( 'id' => $by['phone'][ $pn ], 'how' => 'phone' );
			}
			if ( '' !== $pc && '' !== $nk && isset( $by['name'][ $pc . '|' . $nk ] ) ) {
				return array( 'id' => $by['name'][ $pc . '|' . $nk ], 'how' => 'name' );
			}
			return null;
		};
	}

	/* ------------------------------------------------------------------ Verloop */

	/**
	 * Bestand opladen: lezen, kolommen raden en bewaren tot het voorbeeld. Dubbel versturen (zelfde formuliersleutel) = dezelfde
	 * import; een bestand dat al geïmporteerd werd (sha256) wordt geweigerd; hetzelfde bestand dat nog op koppelen wacht,
	 * wordt hergebruikt.
	 *
	 * @param array  $file     Element uit $_FILES.
	 * @param string $form_key Uuid van het formulier.
	 * @param bool   $uploaded true = echte HTTP-upload.
	 * @return int|\WP_Error Import-id.
	 */
	public static function upload( array $file, $form_key, $uploaded = true ) {
		global $wpdb;
		if ( ! self::can() ) {
			return new \WP_Error( 'denied', __( 'Only the owner can import customers.', 'zeplanix-flow' ), array( 'status' => 403 ) );
		}
		$key = (string) $form_key;
		if ( ! wp_is_uuid( $key ) ) {
			return new \WP_Error( 'form', __( 'This form has expired. Reload the page and try again.', 'zeplanix-flow' ) );
		}
		$idem = hash( 'sha256', 'import-upload|' . $key );
		$t    = Db::t( 'imports' );
		$id   = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE idem_key = %s", $idem ) );
		if ( $id ) {
			return (int) $id;
		}
		$tmp = (string) ( $file['tmp_name'] ?? '' );
		if ( ! empty( $file['error'] ) || '' === $tmp || ! is_readable( $tmp ) || ( $uploaded && ! is_uploaded_file( $tmp ) ) ) {
			return new \WP_Error( 'import_upload', __( 'The file could not be uploaded.', 'zeplanix-flow' ) );
		}
		$name  = sanitize_file_name( (string) ( $file['name'] ?? 'import.csv' ) );
		$table = self::read_file( $tmp, $name );
		if ( is_wp_error( $table ) ) {
			return $table;
		}
		$sha  = hash_file( 'sha256', $tmp );
		$done = $wpdb->get_row( $wpdb->prepare( "SELECT id, done_gmt FROM {$t} WHERE file_sha256 = %s AND status IN ('running','done') ORDER BY id DESC LIMIT 1", $sha ), ARRAY_A );
		if ( $done ) {
			return new \WP_Error(
				'import_again',
				/* translators: %s: date */
				sprintf( __( 'This file was already imported (%s). Nothing was changed. Undo that import first if you want to import it again.', 'zeplanix-flow' ), $done['done_gmt'] ? wp_date( get_option( 'date_format' ), strtotime( $done['done_gmt'] . ' UTC' ) ) : __( 'still busy', 'zeplanix-flow' ) ),
				array( 'import' => (int) $done['id'] )
			);
		}
		$open = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE file_sha256 = %s AND status IN ('mapping','preview') ORDER BY id DESC LIMIT 1", $sha ) );
		if ( $open ) {
			return (int) $open;
		}
		$data = wp_json_encode( $table );
		if ( ! $data || strlen( $data ) > self::DATA_MAX ) {
			return new \WP_Error( 'import_size', __( 'The file has too much data. Split it into smaller files.', 'zeplanix-flow' ) );
		}
		$now = Db::now();
		$ok  = $wpdb->insert(
			$t,
			array(
				'idem_key'    => $idem,
				'file_sha256' => $sha,
				'file_name'   => \Zeplanix\Flow\Core\Str::sub( $name, 0, 190 ),
				'status'      => 'mapping',
				'rows_total'  => count( $table['rows'] ),
				'data'        => $data,
				'mapping'     => wp_json_encode( self::guess( $table['header'] ) ),
				'created_by'  => get_current_user_id(),
				'created_gmt' => $now,
				'updated_gmt' => $now,
			)
		);
		if ( ! $ok ) {
			$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE idem_key = %s", $idem ) );
			return $id ? (int) $id : new \WP_Error( 'import_db', __( 'The import could not be saved. Please try again.', 'zeplanix-flow' ) );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Eén import met ontcijferde velden.
	 *
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'imports' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
		if ( ! $r ) {
			return null;
		}
		$r['table']   = $r['data'] ? json_decode( (string) $r['data'], true ) : null;
		$r['map']     = $r['mapping'] ? (array) json_decode( (string) $r['mapping'], true ) : array();
		$r['opts']    = wp_parse_args( $r['options'] ? (array) json_decode( (string) $r['options'], true ) : array(), array( 'label' => '', 'maybe' => 0 ) );
		$r['result']  = $r['counts'] ? (array) json_decode( (string) $r['counts'], true ) : array();
		unset( $r['data'] );
		return $r;
	}

	/**
	 * Koppeling en keuzes bewaren; de import gaat naar het voorbeeld.
	 *
	 * @param int   $id   Import.
	 * @param array $map  Kolomindex => veld.
	 * @param array $opts label (voor alle nieuwe klanten), maybe (mogelijke dubbels toch toevoegen).
	 * @return true|\WP_Error
	 */
	public static function set_mapping( $id, array $map, array $opts ) {
		global $wpdb;
		if ( ! self::can() ) {
			return new \WP_Error( 'denied', __( 'Only the owner can import customers.', 'zeplanix-flow' ), array( 'status' => 403 ) );
		}
		$imp = self::get( $id );
		if ( ! $imp || ! in_array( $imp['status'], array( 'mapping', 'preview' ), true ) || ! is_array( $imp['table'] ) ) {
			return new \WP_Error( 'import_state', __( 'This import can no longer be changed.', 'zeplanix-flow' ) );
		}
		$map  = self::clean_map( $map, count( $imp['table']['header'] ) );
		$have = array_filter( $map );
		if ( ! array_intersect( $have, array( 'first_name', 'last_name', 'full_name', 'company' ) ) ) {
			return new \WP_Error( 'import_noname', __( 'Link at least one column to a name or a company.', 'zeplanix-flow' ) );
		}
		$label = Crm::norm_label( (string) ( $opts['label'] ?? '' ) );
		$wpdb->update(
			Db::t( 'imports' ),
			array(
				'mapping'     => wp_json_encode( $map ),
				'options'     => wp_json_encode( array( 'label' => $label, 'maybe' => empty( $opts['maybe'] ) ? 0 : 1 ) ),
				'status'      => 'preview',
				'updated_gmt' => Db::now(),
			),
			array( 'id' => (int) $id )
		);
		return true;
	}

	/**
	 * Voorbeeld: per rij de waarden en wat er zal gebeuren. Er wordt niets bewaard.
	 *
	 * @return array|\WP_Error [ rows => [ no, status, match, how, v ], counts => status => aantal ]
	 */
	public static function analyse( $id ) {
		$imp = self::get( $id );
		if ( ! $imp || ! is_array( $imp['table'] ) ) {
			return new \WP_Error( 'import_state', __( 'This import is no longer available.', 'zeplanix-flow' ) );
		}
		$vals = array();
		foreach ( $imp['table']['rows'] as $r ) {
			$vals[] = self::values( (array) $r[1], $imp['map'] );
		}
		$find   = self::finder_batch( $vals );
		$seen   = array();
		$out    = array();
		$counts = array_fill_keys( array_keys( self::row_statuses() ), 0 );
		foreach ( $imp['table']['rows'] as $i => $r ) {
			list( $st, $match, $how ) = self::decide( $vals[ $i ], $find, $seen, (int) $r[0] );
			$counts[ $st ]++;
			$out[] = array(
				'no'     => (int) $r[0],
				'status' => $st,
				'match'  => $match,
				'how'    => $how,
				'v'      => $vals[ $i ],
			);
		}
		return array(
			'rows'   => $out,
			'counts' => $counts,
			'add'    => $counts['new'] + ( $imp['opts']['maybe'] ? $counts['maybe'] : 0 ),
		);
	}

	/**
	 * Importeren. Elke rij wordt eerst geclaimd (uniek per import en regel): dubbel versturen of twee tabbladen maken geen
	 * dubbele klanten. Stopt na $budget seconden; opnieuw oproepen gaat verder waar het stopte. Bestaande klanten worden
	 * nooit gewijzigd.
	 *
	 * @param int $id     Import.
	 * @param int $budget Seconden.
	 * @param int $limit  Hoogstens zoveel rijen in deze oproep (0 = geen grens).
	 * @return array|\WP_Error [ done => bool, handled => int, total => int ]
	 */
	public static function run( $id, $budget = 20, $limit = 0 ) {
		global $wpdb;
		if ( ! self::can() ) {
			return new \WP_Error( 'denied', __( 'Only the owner can import customers.', 'zeplanix-flow' ), array( 'status' => 403 ) );
		}
		$t = Db::t( 'imports' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'running', updated_gmt = %s WHERE id = %d AND status = 'preview'", Db::now(), (int) $id ) );
		$imp = self::get( $id );
		if ( ! $imp ) {
			return new \WP_Error( 'import_state', __( 'This import is no longer available.', 'zeplanix-flow' ) );
		}
		if ( 'done' === $imp['status'] ) {
			return array( 'done' => true, 'handled' => (int) $imp['rows_total'], 'total' => (int) $imp['rows_total'] );
		}
		if ( 'running' !== $imp['status'] || ! is_array( $imp['table'] ) ) {
			return new \WP_Error( 'import_state', __( 'This import can no longer be started.', 'zeplanix-flow' ) );
		}
		$rt = Db::t( 'import_rows' );
		// Een claim zonder afloop (proces gestopt midden in een rij): na 2 minuten opnieuw beslissen.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$rt} WHERE import_id = %d AND action = 'claim' AND created_gmt < %s", (int) $id, gmdate( 'Y-m-d H:i:s', time() - 120 ) ) );
		$start = microtime( true );
		$seen  = array();
		$opts  = $imp['opts'];
		$mine  = static function ( $cid ) use ( $wpdb, $rt, $id ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT row_no FROM {$rt} WHERE import_id = %d AND contact_id = %d AND action = 'created' LIMIT 1", (int) $id, (int) $cid ) );
		};
		$did   = 0;
		foreach ( $imp['table']['rows'] as $r ) {
			if ( microtime( true ) - $start > $budget || ( $limit && $did >= $limit ) ) {
				break;
			}
			$no = (int) $r[0];
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$rt} (import_id, row_no, action, created_gmt) VALUES (%d, %d, 'claim', %s)", (int) $id, $no, Db::now() ) );
			if ( 1 !== (int) $wpdb->rows_affected ) {
				continue; // Al behandeld (of door een ander verzoek geclaimd).
			}
			$v = self::values( (array) $r[1], $imp['map'] );
			list( $st, $match ) = self::decide( $v, array( __CLASS__, 'find_live' ), $seen, $no );
			// Een treffer die deze import zelf maakte, is een dubbel in het bestand (zoals in het voorbeeld).
			if ( in_array( $st, array( 'exists', 'maybe' ), true ) && $match && $mine( $match ) ) {
				$st = 'dup_file';
			}
			$cid = null;
			if ( 'new' === $st || ( 'maybe' === $st && $opts['maybe'] ) ) {
				$cid = self::create_contact( $v, (string) $opts['label'] );
				$st  = 'created';
			} elseif ( in_array( $st, array( 'exists', 'maybe' ), true ) ) {
				$cid = $match;
			}
			$wpdb->update( $rt, array( 'action' => $st, 'contact_id' => $cid ), array( 'import_id' => (int) $id, 'row_no' => $no ) );
			$did++;
		}
		$handled = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$rt} WHERE import_id = %d AND action <> 'claim'", (int) $id ) );
		$total   = count( $imp['table']['rows'] );
		if ( $handled < $total ) {
			return array( 'done' => false, 'handled' => $handled, 'total' => $total );
		}
		$counts = self::counts( $id );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'done', data = NULL, counts = %s, done_gmt = %s, updated_gmt = %s WHERE id = %d AND status = 'running'", wp_json_encode( $counts ), Db::now(), Db::now(), (int) $id ) );
		if ( 1 === (int) $wpdb->rows_affected ) {
			Util::audit( null, 'import.done', array( 'import' => (int) $id, 'counts' => $counts ), 'import', (int) $id );
		}
		return array( 'done' => true, 'handled' => $handled, 'total' => $total );
	}

	/** Aantallen per afloop. */
	public static function counts( $id ) {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT action, COUNT(*) AS n FROM ' . Db::t( 'import_rows' ) . ' WHERE import_id = %d GROUP BY action', (int) $id ), ARRAY_A ) as $r ) {
			$out[ $r['action'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Nieuwe klant met adres, labels en notitie.
	 *
	 * @return int Contact-id.
	 */
	private static function create_contact( array $v, $label ) {
		global $wpdb;
		$now = Db::now();
		$wpdb->insert(
			Db::t( 'contacts' ),
			array(
				'first_name'  => $v['first_name'],
				'last_name'   => $v['last_name'],
				'company'     => $v['company'],
				'vat'         => $v['vat'],
				'email'       => $v['email'],
				'email_norm'  => Util::norm_email( $v['email'] ),
				'phone'       => $v['phone'],
				'phone_norm'  => Util::norm_phone( $v['phone'], $v['country'] ),
				'locale'      => $v['locale'],
				'notes'       => '' !== $v['note'] ? $v['note'] : null,
				'created_gmt' => $now,
				'updated_gmt' => $now,
			)
		);
		$cid = (int) $wpdb->insert_id;
		Dossiers::address(
			$cid,
			array(
				'street'   => $v['street'],
				'postcode' => $v['postcode'],
				'city'     => $v['city'],
				'country'  => $v['country'],
			)
		);
		$labels = $v['labels'];
		if ( '' !== $label ) {
			array_unshift( $labels, $label );
		}
		$known = array();
		foreach ( Crm::all_labels() as $r ) {
			$known[ \Zeplanix\Flow\Core\Str::lower( $r['label'] ) ] = $r['label'];
		}
		$done = array();
		foreach ( $labels as $l ) {
			$l  = $known[ \Zeplanix\Flow\Core\Str::lower( $l ) ] ?? $l;
			$lk = \Zeplanix\Flow\Core\Str::lower( $l );
			if ( isset( $done[ $lk ] ) || count( $done ) >= Crm::LABELS_MAX ) {
				continue;
			}
			$done[ $lk ] = true;
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . Db::t( 'contact_labels' ) . ' (contact_id, label, created_gmt) VALUES (%d, %s, %s)', $cid, $l, $now ) );
		}
		return $cid;
	}

	/**
	 * Annuleren vóór het importeren: de inhoud van het bestand wordt meteen gewist.
	 *
	 * @return true|\WP_Error
	 */
	public static function cancel( $id ) {
		global $wpdb;
		if ( ! self::can() ) {
			return new \WP_Error( 'denied', __( 'Only the owner can import customers.', 'zeplanix-flow' ), array( 'status' => 403 ) );
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'imports' ) . " SET status = 'cancelled', data = NULL, updated_gmt = %s WHERE id = %d AND status IN ('mapping','preview')", Db::now(), (int) $id ) );
		return $n ? true : new \WP_Error( 'import_state', __( 'This import can no longer be cancelled.', 'zeplanix-flow' ) );
	}

	/**
	 * Ongedaan maken: verwijdert de klanten die deze import maakte, behalve wie intussen gebruikt of gewijzigd werd (dossier,
	 * onderhoudsreeks, servicekaart, notitie, gebruikersaccount of een wijziging). Bestaande klanten werden nooit gewijzigd.
	 * Opnieuw oproepen probeert de bewaarde klanten opnieuw.
	 *
	 * @return array|\WP_Error [ removed => int, kept => int[] contact-id's ]
	 */
	public static function undo( $id ) {
		global $wpdb;
		if ( ! self::can() ) {
			return new \WP_Error( 'denied', __( 'Only the owner can import customers.', 'zeplanix-flow' ), array( 'status' => 403 ) );
		}
		$imp = self::get( $id );
		if ( ! $imp || ! in_array( $imp['status'], array( 'done', 'undone' ), true ) ) {
			return new \WP_Error( 'import_state', __( 'Only a finished import can be undone.', 'zeplanix-flow' ) );
		}
		$rt      = Db::t( 'import_rows' );
		$removed = 0;
		$kept    = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT row_no, contact_id FROM {$rt} WHERE import_id = %d AND action = 'created'", (int) $id ), ARRAY_A ) as $r ) {
			$cid = (int) $r['contact_id'];
			if ( ! self::removable( $cid ) ) {
				$kept[] = $cid;
				continue;
			}
			$wpdb->delete( Db::t( 'addresses' ), array( 'contact_id' => $cid ) );
			$wpdb->delete( Db::t( 'contact_labels' ), array( 'contact_id' => $cid ) );
			$wpdb->delete( Db::t( 'contacts' ), array( 'id' => $cid ) );
			$wpdb->update( $rt, array( 'action' => 'undone' ), array( 'import_id' => (int) $id, 'row_no' => (int) $r['row_no'] ) );
			$removed++;
		}
		$counts = self::counts( $id );
		$wpdb->update( Db::t( 'imports' ), array( 'status' => 'undone', 'counts' => wp_json_encode( $counts ), 'undone_gmt' => Db::now(), 'updated_gmt' => Db::now() ), array( 'id' => (int) $id ) );
		Util::audit( null, 'import.undone', array( 'import' => (int) $id, 'removed' => $removed, 'kept' => count( $kept ) ), 'import', (int) $id );
		return array( 'removed' => $removed, 'kept' => $kept );
	}

	/** Mag een geïmporteerde klant weg? Niet als hij intussen gebruikt of gewijzigd werd. */
	public static function removable( $cid ) {
		global $wpdb;
		$c = $wpdb->get_row( $wpdb->prepare( 'SELECT id, user_id, created_gmt, updated_gmt FROM ' . Db::t( 'contacts' ) . ' WHERE id = %d', (int) $cid ), ARRAY_A );
		if ( ! $c || $c['user_id'] || $c['updated_gmt'] !== $c['created_gmt'] ) {
			return false;
		}
		foreach ( array( 'dossiers', 'series', 'service_cards', 'contact_notes' ) as $tb ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Db::t( $tb ) . ' WHERE contact_id = %d LIMIT 1', (int) $cid ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Laatste imports (zonder inhoud).
	 *
	 * @return array
	 */
	public static function recent( $limit = 10 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, file_name, status, rows_total, counts, created_gmt, done_gmt, undone_gmt FROM ' . Db::t( 'imports' ) . " WHERE status <> 'cancelled' ORDER BY id DESC LIMIT %d", max( 1, (int) $limit ) ), ARRAY_A );
	}

	/** Rijen van een afgewerkte import, met de klant (voor het resultaat). */
	public static function rows( $id, $limit = 500 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT r.row_no, r.action, r.contact_id, c.first_name, c.last_name, c.company, c.email FROM ' . Db::t( 'import_rows' ) . ' r LEFT JOIN ' . Db::t( 'contacts' ) . ' c ON c.id = r.contact_id WHERE r.import_id = %d ORDER BY r.row_no LIMIT %d', (int) $id, (int) $limit ), ARRAY_A );
	}

	/**
	 * Opruimen (cron): imports die langer dan 24 uur op koppelen of het voorbeeld wachten, verliezen hun inhoud.
	 *
	 * @return int Aantal.
	 */
	public static function purge() {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'imports' ) . " SET status = 'expired', data = NULL, updated_gmt = %s WHERE status IN ('mapping','preview') AND updated_gmt < %s", Db::now(), gmdate( 'Y-m-d H:i:s', time() - self::KEEP_HOURS * HOUR_IN_SECONDS ) ) );
	}

	/** Privacy: koppeling van een klant aan een import wissen. */
	public static function erase_contact( $cid ) {
		global $wpdb;
		$wpdb->update( Db::t( 'import_rows' ), array( 'contact_id' => null ), array( 'contact_id' => (int) $cid ) );
	}

	/** Privacy: datum van de import voor de export. */
	public static function export_contact( $cid ) {
		global $wpdb;
		$d = $wpdb->get_var( $wpdb->prepare( 'SELECT i.done_gmt FROM ' . Db::t( 'import_rows' ) . ' r JOIN ' . Db::t( 'imports' ) . " i ON i.id = r.import_id WHERE r.contact_id = %d AND r.action = 'created' ORDER BY r.id ASC LIMIT 1", (int) $cid ) );
		return $d ? array( array( 'name' => __( 'Imported on', 'zeplanix-flow' ), 'value' => (string) $d ) ) : array();
	}
}
