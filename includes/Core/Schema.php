<?php
/**
 * Databaseschema van Zeplanix Flow: genummerde stappen, elk precies één keer, in volgorde.
 *
 * Een stap die faalt wordt bij de volgende beheerpagina opnieuw geprobeerd; latere stappen wachten.
 * dbDelta wist nooit kolommen of gegevens, dus een update raakt bestaande klantgegevens niet.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Migraties.
 */
final class Schema {

	const OPTION = 'zeplanix_flow_db_version';

	/** Hoogste stapnummer. */
	const LATEST = 22;

	/**
	 * Voert openstaande stappen uit. Idempotent en goedkoop als alles al gebeurd is.
	 *
	 * @return int Bereikte versie.
	 */
	public static function migrate() {
		$done = (int) get_option( self::OPTION, 0 );
		if ( $done >= self::LATEST ) {
			return $done;
		}
		if ( get_transient( 'zeplanix_flow_migrating' ) ) {
			return $done; // Een ander verzoek is al bezig.
		}
		set_transient( 'zeplanix_flow_migrating', 1, 2 * MINUTE_IN_SECONDS );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$steps = self::steps();
		for ( $v = $done + 1; $v <= self::LATEST; $v++ ) {
			if ( ! isset( $steps[ $v ] ) || ! call_user_func( $steps[ $v ] ) ) {
				break;
			}
			update_option( self::OPTION, $v, false );
			$done = $v;
		}
		delete_transient( 'zeplanix_flow_migrating' );
		return $done;
	}

	/**
	 * Maakt of werkt een tabel bij en controleert daarna of ze bestaat.
	 *
	 * @param string $short Korte naam.
	 * @param string $body  Kolommen en sleutels.
	 * @return bool
	 */
	public static function table( $short, $body ) {
		global $wpdb;
		$name = Db::t( $short );
		dbDelta( "CREATE TABLE {$name} (\n{$body}\n) " . $wpdb->get_charset_collate() . ';' );
		return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) );
	}

	/**
	 * Alle stappen.
	 *
	 * @return callable[]
	 */
	private static function steps() {
		return array(
			1 => array( __CLASS__, 'step_1' ),
			2 => array( __CLASS__, 'step_2' ),
			3 => array( __CLASS__, 'step_3' ),
			4 => array( __CLASS__, 'step_4' ),
			5 => array( Access::class, 'install' ),
			6 => array( __CLASS__, 'step_6' ),
			7 => array( __CLASS__, 'step_7' ),
			8 => array( __CLASS__, 'step_8' ),
			9 => array( __CLASS__, 'step_9' ),
			10 => array( __CLASS__, 'step_10' ),
			11 => array( __CLASS__, 'step_11' ),
			12 => array( __CLASS__, 'step_12' ),
			13 => array( __CLASS__, 'step_13' ),
			14 => array( __CLASS__, 'step_14' ),
			15 => array( __CLASS__, 'step_15' ),
			16 => array( __CLASS__, 'step_16' ),
			17 => array( __CLASS__, 'step_17' ),
			18 => array( __CLASS__, 'step_18' ),
			19 => array( __CLASS__, 'step_19' ),
			20 => array( __CLASS__, 'step_20' ),
			21 => array( __CLASS__, 'step_21' ),
			22 => array( __CLASS__, 'step_22' ),
		);
	}

	/** Stap 1: volledig datamodel v2 (dossier als middelpunt). */
	public static function step_1() {
		$ok = true;
		foreach ( self::tables_v2() as $short => $body ) {
			$ok = self::table( $short, $body ) && $ok;
		}
		return $ok;
	}

	/** Stap 2 (M3): boeken, vestigingen, aankomst, uitval. dbDelta voegt ontbrekende kolommen toe; bestaande gegevens blijven. */
	public static function step_2() {
		return self::step_1();
	}

	/** Stap 3 (M3b): plaatsen per tijdslot, groepsgrootte, slimme wachtlijst. Alleen kolommen erbij. */
	public static function step_3() {
		return self::step_1();
	}

	/** Stap 4 (M3c): agenda-koppeling per medewerker en bezette blokken uit externe agenda's. */
	public static function step_4() {
		return self::step_1();
	}

	/** Stap 6: reistijd per dienst (catalog.travel_minutes, leeg = algemene instelling) en afmelding voor wachtlijstaanbiedingen per klant. */
	public static function step_6() {
		return self::step_1();
	}

	/**
	 * Stap 7 (M4): offertes met keuzes, klantlink en online akkoord.
	 * quotes: title, draft, internal_note, token_hash (uniek), token_enc, created_by.
	 * approvals: details, total_cents, idem_key (uniek: één beslissing per versie).
	 */
	public static function step_7() {
		return self::step_1();
	}

	/**
	 * Stap 8 (M5): werkbonnen op de gsm.
	 * workorders: quote_id, quote_version, title, version, extra_round, clock_gmt, clock_staff, token_hash (uniek), token_enc,
	 * created_by, uniek per afspraak (appointment_uq).
	 * workorder_lines: unit, vat, cost_cents, source, ref, state, sort, idem_key (uniek: dubbel tikken = één regel), updated_gmt.
	 */
	public static function step_8() {
		return self::step_1();
	}

	/**
	 * Stap 9 (M6): "Vandaag te doen" en automatiseringen.
	 * tasks: subject_type, subject_id, source, reason, action, priority, snooze_until_gmt, resolution, note, created_by,
	 * decided_by, decided_gmt, run_id; sleutel subject en dossier.
	 * automations: template (uniek: één regel per ingebouwd sjabloon), since_gmt (niets van vóór het aanzetten).
	 * automation_runs: dossier_id, task_id, claimed_gmt, done_gmt.
	 * Daarna de ingebouwde automatiseringen aanmaken (uit, eerst ter goedkeuring).
	 */
	public static function step_9() {
		return self::step_1() && \Zeplanix\Flow\Domain\Automations::install();
	}

	/**
	 * Stap 10 (M7a): facturatie via het boekhoudpakket. Nieuwe tabel billing (geregistreerde facturen en creditnota's met
	 * het nummer uit het pakket, formuliersleutel uniek) en per dossier billing_mode (skip/postpone), billing_note,
	 * billing_until.
	 */
	public static function step_10() {
		// Facturatie wordt gevolgd voor werk dat vanaf nu afgerond wordt: oud werk is buiten Flow gefactureerd en mag na een
		// upgrade geen meldingen of afsluitblokkades geven.
		add_option( \Zeplanix\Flow\Domain\Billing::SINCE, Db::now(), '', false );
		return self::step_1();
	}

	/**
	 * Stap 11 (0.11.0): workorders.clock_user = WordPress-gebruiker die de klok startte. Nodig voor iemand zonder
	 * medewerkersrecord (bv. de eigenaar): de urenregel krijgt dan zijn naam in plaats van "Werk" of die van de toegewezen
	 * medewerker.
	 */
	public static function step_11() {
		return self::step_1();
	}

	/**
	 * Stap 12 (0.12.0, M7b): betaalverzoeken (tabel payment_requests). De kolommen zijn een uitbreiding van die van de
	 * parallelle tak 0.10.0-rc1, zodat een site die rc1 ooit draaide haar verzoeken behoudt. Zo'n site stond al op stap 10
	 * (van rc1) en sloeg daardoor de stap 10 van de hoofdlijn over: de startdatum van de facturatieopvolging wordt hier
	 * daarom gezet als ze nog ontbreekt (add_option overschrijft nooit), anders gaf al het oude werk meldingen.
	 */
	public static function step_12() {
		add_option( \Zeplanix\Flow\Domain\Billing::SINCE, Db::now(), '', false );
		return self::step_1();
	}

	/**
	 * Stap 13 (0.13.0, M8): klantomgeving, QR-servicekaarten en onderhoudsreeksen.
	 * dossiers: client_token_enc + client_token_gmt (de link opnieuw tonen), client_token_hash uniek (opzoeken).
	 * series: contact_id, address_id, series_key (uniek: één reeks per klant, adres en dienst), last_done,
	 * last_workorder_id, note.
	 * Nieuwe tabel service_cards (QR-kaart per adres of toestel). Daarna de nieuwe automatisering "onderhoud" (uit).
	 * Reeksen ontstaan alleen bij werkbonnen die na de upgrade afgerond worden: oude gegevens geven geen meldingen.
	 */
	public static function step_13() {
		return self::step_1() && \Zeplanix\Flow\Domain\Automations::install();
	}

	/**
	 * Stap 14 (0.14.0, B3): mini-CRM. Nieuwe tabellen contact_notes (notities bij een klant, idempotent per formulier) en
	 * contact_labels (labels per klant, uniek per klant en label). Bestaande gegevens blijven ongewijzigd; geen meldingen.
	 */
	public static function step_14() {
		return self::step_1();
	}

	/**
	 * Stap 15 (0.14.0, E16): de nieuwe automatisering "herinnering vóór een offerte vervalt" (uit, eerst goedkeuren).
	 * Geen nieuwe tabellen of kolommen (quotes.remind_after_days bestond al).
	 */
	public static function step_15() {
		return self::step_1() && \Zeplanix\Flow\Domain\Automations::install();
	}

	/**
	 * Stap 16 (0.15.0-b4, B4): pushmeldingen. Nieuwe tabellen push_subs (abonnement per toestel, endpoint-hash uniek) en
	 * push_queue (één melding per voorval en ontvanger, unieke sleutel). Bestaande gegevens blijven ongewijzigd; een upgrade
	 * maakt geen meldingen (de wachtrij vult pas bij een nieuw voorval).
	 */
	public static function step_16() {
		return self::step_1();
	}

	/**
	 * Stap 17 (0.15.0-b6, C4): klanten importeren. Nieuwe tabellen imports (één per bestand, inhoud alleen tot het importeren) en
	 * import_rows (afloop per regel, uniek per import en regel). Bestaande gegevens blijven ongewijzigd; geen meldingen.
	 */
	public static function step_17() {
		return self::step_1();
	}

	/**
	 * Stap 18 (0.15.0-b13, E17): tasks.i18n = recept van titel en reden (sleutel + taalneutrale argumenten), zodat elke lezer
	 * een melding in zijn eigen taal ziet. Bestaande rijen houden hun tekst (terugval); open meldingen krijgen het recept bij
	 * de volgende controle. Geen nieuwe meldingen.
	 */
	public static function step_18() {
		return self::step_1();
	}

	/**
	 * Stap 19 (0.15.0-b14, C5): quotes.costs = interne kostprijs per eenheid van de offerteregels (JSON: vingerafdruk van de
	 * regel → centen). Staat buiten het ontwerp en buiten elke versie (hash, klantpagina, pdf en mail blijven ongewijzigd).
	 * Bestaande offertes krijgen geen kostprijs (leeg = onbekend); geen meldingen.
	 */
	public static function step_19() {
		return self::step_1();
	}

	/**
	 * Stap 20 (0.15.0-b15, C6): meerdere middelen per dienst en per afspraak. Nieuwe koppeltabellen service_resources
	 * (dienst → middelen) en appointment_resources (afspraak → middelen; bron van waarheid voor de bezetting). Bestaande
	 * catalog.resource_id en appointments.resource_id worden overgenomen (alle statussen); de kolommen blijven bestaan en
	 * houden het kleinste id (oudere code, exports, terugkeer naar b14). Idempotent: INSERT IGNORE op de primaire sleutel.
	 * Geen meldingen, geen andere gegevens gewijzigd.
	 */
	public static function step_20() {
		return self::step_1() && self::backfill_resources();
	}

	/**
	 * Stap 21 (0.15.0-b17, C7): e-mails omzetten naar taken. Nieuwe tabel mail_in (inkomende mails: afzender, onderwerp,
	 * datum, ingekorte tekst, regel, koppeling, taak). Leeg na de upgrade; Flow haalt niets op tot de eigenaar het postvak
	 * instelt en aanzet (alleen mails van daarna). Geen meldingen, geen andere gegevens gewijzigd.
	 */
	public static function step_21() {
		return self::step_1();
	}

	/**
	 * Stap 22 (0.15.4, F1): contacts.review_optout_gmt = tijdstip waarop de klant zich afmeldde voor reviewverzoeken (link in
	 * de mail of vakje op de klantkaart). Leeg na de upgrade: niemand is afgemeld; geen meldingen, geen andere gegevens gewijzigd.
	 */
	public static function step_22() {
		return self::step_1();
	}

	/**
	 * Koppeltabellen vullen uit de oude kolommen (C6). Per rij in PHP met INSERT IGNORE (idempotent op de primaire sleutel),
	 * zonder INSERT … SELECT (de SQLite-vertaling van Playground, LL 10); per blok van 500 rijen gelezen. Alleen letterlijke
	 * tabelnamen (sqlcheck, M9b).
	 *
	 * @return bool
	 */
	public static function backfill_resources() {
		global $wpdb;
		$last = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, resource_id FROM ' . Db::t( 'catalog' ) . ' WHERE resource_id IS NOT NULL AND resource_id > 0 AND id > %d ORDER BY id LIMIT 500', $last ), ARRAY_A );
			if ( null === $rows || $wpdb->last_error ) {
				return false;
			}
			foreach ( $rows as $r ) {
				$last = (int) $r['id'];
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . Db::t( 'service_resources' ) . ' (item_id, resource_id) VALUES (%d, %d)', $last, (int) $r['resource_id'] ) );
				if ( $wpdb->last_error ) {
					return false;
				}
			}
		} while ( count( $rows ) === 500 );
		$last = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, resource_id FROM ' . Db::t( 'appointments' ) . ' WHERE resource_id IS NOT NULL AND resource_id > 0 AND id > %d ORDER BY id LIMIT 500', $last ), ARRAY_A );
			if ( null === $rows || $wpdb->last_error ) {
				return false;
			}
			foreach ( $rows as $r ) {
				$last = (int) $r['id'];
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . Db::t( 'appointment_resources' ) . ' (appointment_id, resource_id) VALUES (%d, %d)', $last, (int) $r['resource_id'] ) );
				if ( $wpdb->last_error ) {
					return false;
				}
			}
		} while ( count( $rows ) === 500 );
		return true;
	}

	/**
	 * Datamodel v2. Bedragen in centen, tijden in UTC (_gmt), vaste documentinhoud als JSON + sha256.
	 *
	 * @return array<string,string>
	 */
	public static function tables_v2() {
		$audit = "created_gmt datetime NOT NULL,\n  updated_gmt datetime NOT NULL,";
		return array(
			// Klanten en adressen.
			'contacts'         => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NULL,
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  company varchar(190) NOT NULL DEFAULT '',
  vat varchar(40) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  email_norm varchar(190) NOT NULL DEFAULT '',
  phone varchar(40) NOT NULL DEFAULT '',
  phone_norm varchar(20) NOT NULL DEFAULT '',
  locale varchar(20) NOT NULL DEFAULT '',
  notes text NULL,
  no_shows smallint(5) unsigned NOT NULL DEFAULT 0,
  waitlist_optout_gmt datetime NULL,
  review_optout_gmt datetime NULL,
  $audit
  PRIMARY KEY  (id),
  KEY email_norm (email_norm),
  KEY phone_norm (phone_norm),
  KEY user_id (user_id)",
			// Mini-CRM (B3): notities en labels per klant.
			'contact_notes'    => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  contact_id bigint(20) unsigned NOT NULL,
  dossier_id bigint(20) unsigned NULL,
  body text NOT NULL,
  idem_key char(64) NOT NULL,
  created_by bigint(20) unsigned NULL,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idem_key (idem_key),
  KEY contact_id (contact_id)",
			'contact_labels'   => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  contact_id bigint(20) unsigned NOT NULL,
  label varchar(40) NOT NULL,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY contact_label (contact_id,label),
  KEY label (label)",
			'push_subs'        => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  endpoint text NOT NULL,
  endpoint_hash char(64) NOT NULL,
  p256dh varchar(120) NOT NULL,
  auth varchar(40) NOT NULL,
  label varchar(60) NOT NULL DEFAULT '',
  fails int(10) unsigned NOT NULL DEFAULT 0,
  last_error varchar(60) NOT NULL DEFAULT '',
  last_ok_gmt datetime NULL,
  created_gmt datetime NOT NULL,
  updated_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY endpoint_hash (endpoint_hash),
  KEY user_id (user_id)",
			'push_queue'       => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dedupe_key char(64) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  event varchar(120) NOT NULL DEFAULT '',
  payload text NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'queued',
  attempts int(10) unsigned NOT NULL DEFAULT 0,
  send_at_gmt datetime NOT NULL,
  sent_gmt datetime NULL,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY dedupe_key (dedupe_key),
  KEY status_send (status,send_at_gmt),
  KEY user_id (user_id)",
			// Import van klanten (C4).
			'imports'          => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  idem_key char(64) NOT NULL,
  file_sha256 char(64) NOT NULL,
  file_name varchar(190) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'mapping',
  rows_total int(10) unsigned NOT NULL DEFAULT 0,
  data longtext NULL,
  mapping text NULL,
  options text NULL,
  counts text NULL,
  created_by bigint(20) unsigned NULL,
  created_gmt datetime NOT NULL,
  updated_gmt datetime NOT NULL,
  done_gmt datetime NULL,
  undone_gmt datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idem_key (idem_key),
  KEY file_sha256 (file_sha256),
  KEY status (status)",
			'import_rows'      => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  import_id bigint(20) unsigned NOT NULL,
  row_no int(10) unsigned NOT NULL,
  action varchar(20) NOT NULL DEFAULT 'claim',
  contact_id bigint(20) unsigned NULL,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY import_row (import_id,row_no),
  KEY contact_id (contact_id)",
			'addresses'        => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  contact_id bigint(20) unsigned NOT NULL,
  label varchar(60) NOT NULL DEFAULT '',
  street varchar(190) NOT NULL DEFAULT '',
  postcode varchar(20) NOT NULL DEFAULT '',
  city varchar(120) NOT NULL DEFAULT '',
  country char(2) NOT NULL DEFAULT 'BE',
  lat decimal(9,6) NULL,
  lng decimal(9,6) NULL,
  $audit
  PRIMARY KEY  (id),
  KEY contact_id (contact_id),
  KEY postcode (postcode)",
			// Dossier: middelpunt van alles.
			'dossiers'         => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  number varchar(30) NOT NULL,
  contact_id bigint(20) unsigned NOT NULL,
  address_id bigint(20) unsigned NULL,
  title varchar(190) NOT NULL DEFAULT '',
  stage varchar(20) NOT NULL DEFAULT 'new',
  owner_id bigint(20) unsigned NULL,
  sector varchar(40) NOT NULL DEFAULT '',
  source varchar(20) NOT NULL DEFAULT 'web',
  duplicate_of bigint(20) unsigned NULL,
  client_token_hash char(64) NULL,
  client_token_enc varchar(255) NOT NULL DEFAULT '',
  client_token_gmt datetime NULL,
  billing_mode varchar(10) NOT NULL DEFAULT '',
  billing_note varchar(500) NOT NULL DEFAULT '',
  billing_until date NULL,
  $audit
  closed_gmt datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY number (number),
  UNIQUE KEY client_token_hash (client_token_hash),
  KEY contact_id (contact_id),
  KEY stage_updated (stage,updated_gmt),
  KEY owner_id (owner_id)",
			'requests'         => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NOT NULL,
  form varchar(60) NOT NULL DEFAULT 'default',
  answers longtext NULL,
  message text NULL,
  idem_key char(64) NOT NULL,
  ip_hash char(64) NOT NULL DEFAULT '',
  locale varchar(20) NOT NULL DEFAULT '',
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idem_key (idem_key),
  KEY dossier_id (dossier_id)",
			'attachments'      => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NOT NULL,
  owner_type varchar(20) NOT NULL DEFAULT 'request',
  owner_id bigint(20) unsigned NULL,
  kind varchar(20) NOT NULL DEFAULT 'photo',
  file varchar(255) NOT NULL,
  name varchar(190) NOT NULL DEFAULT '',
  mime varchar(80) NOT NULL DEFAULT '',
  bytes int(10) unsigned NOT NULL DEFAULT 0,
  sha256 char(64) NOT NULL DEFAULT '',
  visible_client tinyint(1) NOT NULL DEFAULT 1,
  created_by varchar(40) NOT NULL DEFAULT 'client',
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY dossier_id (dossier_id),
  KEY owner (owner_type,owner_id)",
			// Catalogus: diensten, pakketten, materialen.
			'catalog'          => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(20) NOT NULL DEFAULT 'service',
  name varchar(190) NOT NULL,
  description text NULL,
  category varchar(120) NOT NULL DEFAULT '',
  unit varchar(20) NOT NULL DEFAULT 'pc',
  price_cents int(11) NOT NULL DEFAULT 0,
  vat_rate decimal(5,2) NOT NULL DEFAULT 21.00,
  duration smallint(5) unsigned NOT NULL DEFAULT 0,
  buffer_before smallint(5) unsigned NOT NULL DEFAULT 0,
  buffer_after smallint(5) unsigned NOT NULL DEFAULT 0,
  step smallint(5) unsigned NOT NULL DEFAULT 0,
  bookable tinyint(1) NOT NULL DEFAULT 0,
  pay_mode varchar(20) NOT NULL DEFAULT 'none',
  deposit_type varchar(10) NOT NULL DEFAULT 'fixed',
  deposit_value int(10) unsigned NOT NULL DEFAULT 0,
  resource_id bigint(20) unsigned NULL,
  prep_text text NULL,
  checklist longtext NULL,
  maintenance_months smallint(5) unsigned NOT NULL DEFAULT 0,
  image_id bigint(20) unsigned NULL,
  location_mode varchar(10) NOT NULL DEFAULT 'shop',
  seats smallint(5) unsigned NOT NULL DEFAULT 1,
  max_party smallint(5) unsigned NOT NULL DEFAULT 1,
  travel_minutes smallint(5) unsigned NULL,
  sort int(11) NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'active',
  $audit
  PRIMARY KEY  (id),
  KEY type_status (type,status,sort)",
			// Offertes met vaste versies.
			'quotes'           => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NOT NULL,
  number varchar(30) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'draft',
  current_version smallint(5) unsigned NOT NULL DEFAULT 0,
  accepted_version smallint(5) unsigned NULL,
  accepted_option varchar(40) NULL,
  valid_until date NULL,
  remind_after_days smallint(5) unsigned NOT NULL DEFAULT 0,
  title varchar(190) NOT NULL DEFAULT '',
  draft longtext NULL,
  internal_note text NULL,
  costs longtext NULL,
  token_hash char(64) NULL,
  token_enc varchar(255) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned NULL,
  $audit
  PRIMARY KEY  (id),
  UNIQUE KEY number (number),
  UNIQUE KEY token_hash (token_hash),
  KEY dossier_id (dossier_id),
  KEY status_valid (status,valid_until)",
			'quote_versions'   => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  quote_id bigint(20) unsigned NOT NULL,
  version smallint(5) unsigned NOT NULL,
  content longtext NOT NULL,
  sha256 char(64) NOT NULL,
  total_cents int(11) NOT NULL DEFAULT 0,
  sent_gmt datetime NULL,
  created_by bigint(20) unsigned NULL,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY quote_version (quote_id,version)",
			// Akkoorden: wat, welke versie, wie, wanneer.
			'approvals'        => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NOT NULL,
  subject_type varchar(20) NOT NULL,
  subject_id bigint(20) unsigned NOT NULL,
  version smallint(5) unsigned NOT NULL DEFAULT 1,
  sha256 char(64) NOT NULL,
  decision varchar(20) NOT NULL,
  choice varchar(40) NULL,
  signer_name varchar(190) NOT NULL DEFAULT '',
  signature longtext NULL,
  comment text NULL,
  ip_hash char(64) NOT NULL DEFAULT '',
  user_agent varchar(255) NOT NULL DEFAULT '',
  details longtext NULL,
  total_cents int(11) NOT NULL DEFAULT 0,
  idem_key char(64) NULL,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idem_key (idem_key),
  KEY subject (subject_type,subject_id,version),
  KEY dossier_id (dossier_id)",
			// Planning.
			'staff'            => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NULL,
  name varchar(190) NOT NULL,
  email varchar(190) NOT NULL DEFAULT '',
  phone varchar(40) NOT NULL DEFAULT '',
  role_label varchar(120) NOT NULL DEFAULT '',
  color varchar(9) NOT NULL DEFAULT '',
  weekly longtext NULL,
  home_postcode varchar(20) NOT NULL DEFAULT '',
  location_id bigint(20) unsigned NULL,
  feed_hash char(64) NOT NULL DEFAULT '',
  feed_enc varchar(255) NOT NULL DEFAULT '',
  ical_enc text NULL,
  ical_synced_gmt datetime NULL,
  ical_error varchar(255) NOT NULL DEFAULT '',
  sort int(11) NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'active',
  $audit
  PRIMARY KEY  (id),
  KEY user_id (user_id)",
			'staff_services'   => "staff_id bigint(20) unsigned NOT NULL,
  item_id bigint(20) unsigned NOT NULL,
  price_cents int(11) NULL,
  duration smallint(5) unsigned NULL,
  PRIMARY KEY  (staff_id,item_id),
  KEY item_id (item_id)",
			'mail_in'          => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  mailbox char(16) NOT NULL DEFAULT '',
  uidvalidity bigint(20) unsigned NULL,
  uid bigint(20) unsigned NULL,
  msg_key char(64) NOT NULL,
  thread_key char(64) NOT NULL DEFAULT '',
  from_email varchar(190) NOT NULL DEFAULT '',
  from_norm varchar(190) NOT NULL DEFAULT '',
  from_name varchar(190) NOT NULL DEFAULT '',
  subject varchar(255) NOT NULL DEFAULT '',
  sent_gmt datetime NULL,
  received_gmt datetime NOT NULL,
  body_text mediumtext NULL,
  truncated tinyint(1) unsigned NOT NULL DEFAULT 0,
  attachments text NULL,
  rule varchar(12) NOT NULL DEFAULT '',
  status varchar(12) NOT NULL DEFAULT 'new',
  source varchar(8) NOT NULL DEFAULT 'manual',
  contact_id bigint(20) unsigned NULL,
  dossier_id bigint(20) unsigned NULL,
  task_id bigint(20) unsigned NULL,
  created_by bigint(20) unsigned NULL,
  created_gmt datetime NOT NULL,
  updated_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY msg_key (msg_key),
  KEY thread_key (thread_key),
  KEY from_norm (from_norm),
  KEY task_id (task_id),
  KEY dossier_id (dossier_id),
  KEY received (received_gmt)",
			'service_resources' => "item_id bigint(20) unsigned NOT NULL,
  resource_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (item_id,resource_id),
  KEY resource_id (resource_id)",
			'exceptions'       => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  staff_id bigint(20) unsigned NULL,
  resource_id bigint(20) unsigned NULL,
  day date NOT NULL,
  ranges text NULL,
  note varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY staff_day (staff_id,day),
  KEY resource_day (resource_id,day)",
			'resources'        => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL,
  capacity smallint(5) unsigned NOT NULL DEFAULT 1,
  status varchar(20) NOT NULL DEFAULT 'active',
  PRIMARY KEY  (id)",
			'appointments'     => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NOT NULL,
  quote_id bigint(20) unsigned NULL,
  staff_id bigint(20) unsigned NOT NULL,
  resource_id bigint(20) unsigned NULL,
  address_id bigint(20) unsigned NULL,
  start_gmt datetime NOT NULL,
  end_gmt datetime NOT NULL,
  busy_start_gmt datetime NOT NULL,
  busy_end_gmt datetime NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  confirmed_gmt datetime NULL,
  hold_until_gmt datetime NULL,
  series_id bigint(20) unsigned NULL,
  token_hash char(64) NOT NULL,
  token_enc varchar(255) NOT NULL DEFAULT '',
  idem_key char(64) NULL,
  total_cents int(11) NOT NULL DEFAULT 0,
  due_now_cents int(11) NOT NULL DEFAULT 0,
  source varchar(20) NOT NULL DEFAULT 'web',
  location_id bigint(20) unsigned NULL,
  checked_in_gmt datetime NULL,
  cancelled_gmt datetime NULL,
  customer_note text NULL,
  party_size smallint(5) unsigned NOT NULL DEFAULT 1,
  $audit
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  UNIQUE KEY idem_key (idem_key),
  KEY staff_busy (staff_id,busy_start_gmt,busy_end_gmt),
  KEY resource_busy (resource_id,busy_start_gmt),
  KEY status_start (status,start_gmt),
  KEY dossier_id (dossier_id)",
			'appointment_items' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  appointment_id bigint(20) unsigned NOT NULL,
  item_id bigint(20) unsigned NULL,
  name varchar(190) NOT NULL,
  duration smallint(5) unsigned NOT NULL DEFAULT 0,
  price_cents int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY appointment_id (appointment_id)",
			'appointment_resources' => "appointment_id bigint(20) unsigned NOT NULL,
  resource_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (resource_id,appointment_id),
  KEY appointment_id (appointment_id)",
			// Werkbonnen.
			'workorders'       => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NOT NULL,
  appointment_id bigint(20) unsigned NULL,
  quote_id bigint(20) unsigned NULL,
  quote_version smallint(5) unsigned NULL,
  number varchar(30) NOT NULL,
  title varchar(190) NOT NULL DEFAULT '',
  staff_id bigint(20) unsigned NULL,
  status varchar(20) NOT NULL DEFAULT 'planned',
  version smallint(5) unsigned NOT NULL DEFAULT 0,
  extra_round smallint(5) unsigned NOT NULL DEFAULT 0,
  description text NULL,
  findings text NULL,
  followup text NULL,
  clock_gmt datetime NULL,
  clock_staff bigint(20) unsigned NULL,
  clock_user bigint(20) unsigned NULL,
  token_hash char(64) NULL,
  token_enc varchar(255) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned NULL,
  started_gmt datetime NULL,
  finished_gmt datetime NULL,
  $audit
  PRIMARY KEY  (id),
  UNIQUE KEY number (number),
  UNIQUE KEY appointment_uq (appointment_id),
  UNIQUE KEY token_hash (token_hash),
  KEY dossier_id (dossier_id),
  KEY quote_id (quote_id),
  KEY staff_status (staff_id,status)",
			'workorder_lines'  => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  workorder_id bigint(20) unsigned NOT NULL,
  type varchar(20) NOT NULL,
  item_id bigint(20) unsigned NULL,
  label varchar(255) NOT NULL DEFAULT '',
  qty decimal(10,2) NOT NULL DEFAULT 0,
  unit varchar(12) NOT NULL DEFAULT 'pc',
  minutes int(10) unsigned NOT NULL DEFAULT 0,
  price_cents int(11) NOT NULL DEFAULT 0,
  vat tinyint(3) unsigned NOT NULL DEFAULT 21,
  cost_cents int(11) NULL,
  done tinyint(1) NOT NULL DEFAULT 0,
  needs_approval tinyint(1) NOT NULL DEFAULT 0,
  approval_id bigint(20) unsigned NULL,
  state varchar(10) NOT NULL DEFAULT 'ok',
  source varchar(12) NOT NULL DEFAULT 'manual',
  ref varchar(60) NOT NULL DEFAULT '',
  sort int(11) NOT NULL DEFAULT 0,
  staff_id bigint(20) unsigned NULL,
  idem_key char(64) NULL,
  created_by bigint(20) unsigned NULL,
  created_gmt datetime NOT NULL,
  updated_gmt datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idem_key (idem_key),
  KEY workorder_type (workorder_id,type)",
			// Documenten: vaste versie per verzending.
			'documents'        => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NOT NULL,
  type varchar(30) NOT NULL,
  number varchar(30) NOT NULL,
  subject_type varchar(20) NOT NULL DEFAULT '',
  subject_id bigint(20) unsigned NULL,
  version smallint(5) unsigned NOT NULL DEFAULT 1,
  title varchar(190) NOT NULL DEFAULT '',
  content longtext NOT NULL,
  sha256 char(64) NOT NULL,
  file varchar(255) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'draft',
  auto_send tinyint(1) NOT NULL DEFAULT 0,
  sent_gmt datetime NULL,
  created_by bigint(20) unsigned NULL,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY number_version (number,version),
  KEY dossier_type (dossier_id,type)",
			// Facturen en creditnota's zoals gemaakt in het boekhoudpakket (Flow nummert zelf geen facturen).
			'billing'          => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NOT NULL,
  kind varchar(10) NOT NULL DEFAULT 'invoice',
  ext_number varchar(60) NOT NULL DEFAULT '',
  ext_date date NULL,
  amount_cents int(11) NOT NULL DEFAULT 0,
  note varchar(255) NOT NULL DEFAULT '',
  source varchar(12) NOT NULL DEFAULT 'manual',
  idem_key char(64) NULL,
  created_by bigint(20) unsigned NULL,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idem_key (idem_key),
  KEY dossier_id (dossier_id)",
			// Betaalverzoeken (voorschot, deel, saldo): overschrijving of Mollie. Geen factuur; het geld staat in payments.
			'payment_requests' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NOT NULL,
  number varchar(40) NOT NULL,
  purpose varchar(20) NOT NULL DEFAULT 'balance',
  amount_cents int(11) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'open',
  due_day date NOT NULL,
  note varchar(255) NOT NULL DEFAULT '',
  token_hash char(64) NOT NULL,
  token_enc text NOT NULL,
  idem_key char(64) NOT NULL,
  checkout_state varchar(20) NOT NULL DEFAULT 'none',
  checkout_url text NULL,
  checkout_ref varchar(64) NOT NULL DEFAULT '',
  checkout_attempt smallint(5) unsigned NOT NULL DEFAULT 0,
  checkout_gmt datetime NULL,
  send_state varchar(20) NOT NULL DEFAULT 'ready',
  send_attempt smallint(5) unsigned NOT NULL DEFAULT 0,
  sent_gmt datetime NULL,
  paid_reference varchar(100) NOT NULL DEFAULT '',
  paid_gmt datetime NULL,
  cancelled_gmt datetime NULL,
  created_by bigint(20) unsigned NULL,
  $audit
  PRIMARY KEY  (id),
  UNIQUE KEY number (number),
  UNIQUE KEY token_hash (token_hash),
  UNIQUE KEY idem_key (idem_key),
  KEY dossier_id (dossier_id),
  KEY status (status)",
			'number_series'    => "series varchar(40) NOT NULL,
  value int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (series)",
			// Betalingen (Mollie eerst).
			'payments'         => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NOT NULL,
  subject_type varchar(20) NOT NULL DEFAULT 'appointment',
  subject_id bigint(20) unsigned NULL,
  provider varchar(20) NOT NULL DEFAULT 'mollie',
  provider_ref varchar(64) NOT NULL,
  kind varchar(20) NOT NULL DEFAULT 'deposit',
  amount_cents int(11) NOT NULL,
  currency char(3) NOT NULL DEFAULT 'EUR',
  status varchar(20) NOT NULL DEFAULT 'open',
  refunded_cents int(11) NOT NULL DEFAULT 0,
  test_mode tinyint(1) NOT NULL DEFAULT 0,
  $audit
  PRIMARY KEY  (id),
  UNIQUE KEY provider_ref (provider,provider_ref),
  KEY dossier_id (dossier_id),
  KEY subject (subject_type,subject_id)",
			// Berichten, taken, automatiseringen.
			'messages'         => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NULL,
  direction varchar(5) NOT NULL DEFAULT 'out',
  channel varchar(10) NOT NULL DEFAULT 'email',
  template varchar(60) NOT NULL DEFAULT '',
  dedupe_key char(64) NOT NULL,
  recipient varchar(190) NOT NULL DEFAULT '',
  subject varchar(255) NOT NULL DEFAULT '',
  body longtext NULL,
  status varchar(20) NOT NULL DEFAULT 'queued',
  send_at_gmt datetime NOT NULL,
  sent_gmt datetime NULL,
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  appointment_id bigint(20) unsigned NULL,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY dedupe_key (dedupe_key),
  KEY due (status,send_at_gmt),
  KEY dossier_id (dossier_id),
  KEY appointment_id (appointment_id)",
			'tasks'            => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NULL,
  kind varchar(40) NOT NULL DEFAULT 'manual',
  source varchar(12) NOT NULL DEFAULT 'manual',
  subject_type varchar(20) NOT NULL DEFAULT '',
  subject_id bigint(20) unsigned NULL,
  dedupe_key char(64) NULL,
  title varchar(255) NOT NULL,
  reason text NULL,
  i18n longtext NULL,
  action varchar(40) NOT NULL DEFAULT '',
  priority tinyint(3) unsigned NOT NULL DEFAULT 2,
  assignee_id bigint(20) unsigned NULL,
  due_gmt datetime NULL,
  status varchar(20) NOT NULL DEFAULT 'open',
  snooze_until_gmt datetime NULL,
  resolution varchar(12) NOT NULL DEFAULT '',
  note text NULL,
  run_id bigint(20) unsigned NULL,
  created_by bigint(20) unsigned NULL,
  decided_by bigint(20) unsigned NULL,
  decided_gmt datetime NULL,
  done_gmt datetime NULL,
  $audit
  PRIMARY KEY  (id),
  UNIQUE KEY dedupe_key (dedupe_key),
  KEY status_due (status,due_gmt),
  KEY assignee (assignee_id,status),
  KEY subject (subject_type,subject_id),
  KEY dossier_id (dossier_id)",
			'automations'      => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  template varchar(40) NULL,
  name varchar(190) NOT NULL,
  event varchar(60) NOT NULL,
  conditions longtext NULL,
  action varchar(60) NOT NULL,
  params longtext NULL,
  delay_minutes int(11) NOT NULL DEFAULT 0,
  auto_send tinyint(1) NOT NULL DEFAULT 0,
  active tinyint(1) NOT NULL DEFAULT 1,
  since_gmt datetime NULL,
  $audit
  PRIMARY KEY  (id),
  UNIQUE KEY template (template),
  KEY event_active (event,active)",
			'automation_runs'  => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  automation_id bigint(20) unsigned NOT NULL,
  run_key char(64) NOT NULL,
  dossier_id bigint(20) unsigned NULL,
  subject_type varchar(20) NOT NULL,
  subject_id bigint(20) unsigned NOT NULL,
  due_gmt datetime NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'scheduled',
  result text NULL,
  task_id bigint(20) unsigned NULL,
  claimed_gmt datetime NULL,
  done_gmt datetime NULL,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY run_key (run_key),
  KEY due (status,due_gmt),
  KEY subject (subject_type,subject_id)",
			// Onderhoudsreeksen (M8): één per klant, adres en dienst; de volgende vervaldatum schuift bij elke afgeronde werkbon.
			'series'           => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NOT NULL,
  contact_id bigint(20) unsigned NOT NULL DEFAULT 0,
  address_id bigint(20) unsigned NULL,
  item_id bigint(20) unsigned NULL,
  series_key char(64) NULL,
  every_months smallint(5) unsigned NOT NULL DEFAULT 12,
  last_done date NULL,
  last_workorder_id bigint(20) unsigned NULL,
  next_due date NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  note varchar(255) NOT NULL DEFAULT '',
  $audit
  PRIMARY KEY  (id),
  UNIQUE KEY series_key (series_key),
  KEY contact_id (contact_id),
  KEY next_due (status,next_due)",
			// QR-servicekaarten (M8): per adres, eventueel per toestel (label). Geheime link, alleen de hash.
			'service_cards'    => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  address_id bigint(20) unsigned NOT NULL,
  contact_id bigint(20) unsigned NOT NULL,
  label varchar(120) NOT NULL DEFAULT '',
  token_hash char(64) NOT NULL,
  token_enc varchar(255) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'active',
  idem_key char(64) NULL,
  created_by bigint(20) unsigned NULL,
  $audit
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  UNIQUE KEY idem_key (idem_key),
  KEY address_id (address_id),
  KEY contact_id (contact_id)",
			'waitlist'         => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NOT NULL,
  item_id bigint(20) unsigned NOT NULL,
  staff_id bigint(20) unsigned NULL,
  day date NOT NULL,
  part varchar(10) NOT NULL DEFAULT 'any',
  party smallint(5) unsigned NOT NULL DEFAULT 1,
  token_hash char(64) NOT NULL,
  token_enc varchar(255) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'waiting',
  notified_gmt datetime NULL,
  offer_until_gmt datetime NULL,
  appointment_id bigint(20) unsigned NULL,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY day_status (day,status),
  KEY item_day (item_id,day,status)",
			// Bezet uit een externe agenda (Google, Outlook, Apple) per medewerker. Geen inhoud, alleen tijden.
			'external_busy'    => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  staff_id bigint(20) unsigned NOT NULL,
  start_gmt datetime NOT NULL,
  end_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY staff_time (staff_id,start_gmt,end_gmt)",
			// Vestigingen (keuze bij boeken).
			'locations'        => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL,
  street varchar(190) NOT NULL DEFAULT '',
  postcode varchar(20) NOT NULL DEFAULT '',
  city varchar(120) NOT NULL DEFAULT '',
  phone varchar(40) NOT NULL DEFAULT '',
  sort int(11) NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'active',
  PRIMARY KEY  (id)",
			// Wijzigingslog: wie heeft wat aangepast.
			'audit'            => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dossier_id bigint(20) unsigned NULL,
  actor_type varchar(20) NOT NULL DEFAULT 'system',
  actor_id bigint(20) unsigned NULL,
  event varchar(60) NOT NULL,
  subject_type varchar(20) NOT NULL DEFAULT '',
  subject_id bigint(20) unsigned NULL,
  data longtext NULL,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY dossier_time (dossier_id,created_gmt),
  KEY subject (subject_type,subject_id)",
		);
	}
}
