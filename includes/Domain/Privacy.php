<?php
/**
 * GDPR: Flow neemt deel aan Hulpmiddelen › Persoonsgegevens exporteren / wissen van WordPress.
 *
 * Wissen anonimiseert de klant, zijn aanvragen, berichten en adressen en verwijdert zijn bestanden.
 * Dossiernummers en betalingen blijven bestaan (boekhoudkundige bewaarplicht), zonder persoonsgegevens.
 * Offertes (M4): nummers, regels en bedragen blijven; klantgegevens in de vaste versies, naam, handtekening, IP-hash,
 * toestel en reden bij akkoorden, de klantlink en de pdf-bestanden verdwijnen.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Files;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Export en wissen.
 */
final class Privacy {

	/** Haken. */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	public static function register_exporter( $list ) {
		$list['zeplanix-flow'] = array(
			'exporter_friendly_name' => __( 'Zeplanix Flow', 'zeplanix-flow' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $list;
	}

	public static function register_eraser( $list ) {
		$list['zeplanix-flow'] = array(
			'eraser_friendly_name' => __( 'Zeplanix Flow', 'zeplanix-flow' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $list;
	}

	/** Klant-id's bij een e-mailadres. */
	private static function contacts( $email ) {
		global $wpdb;
		$norm = Util::norm_email( $email );
		if ( ! $norm ) {
			return array();
		}
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'contacts' ) . ' WHERE email_norm = %s', $norm ) ) );
	}

	/**
	 * Export.
	 *
	 * @param string $email E-mailadres.
	 * @param int    $page  Pagina.
	 * @return array
	 */
	public static function export( $email, $page = 1 ) {
		global $wpdb;
		$items = array();
		foreach ( self::contacts( $email ) as $cid ) {
			$c = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'contacts' ) . ' WHERE id = %d', $cid ), ARRAY_A );
			$items[] = array(
				'group_id'    => 'zeplanix-flow-customer',
				'group_label' => __( 'Customer details', 'zeplanix-flow' ),
				'item_id'     => 'zf-contact-' . $cid,
				'data'        => self::pairs(
					array(
						__( 'First name', 'zeplanix-flow' ) => $c['first_name'],
						__( 'Last name', 'zeplanix-flow' )  => $c['last_name'],
						__( 'Company', 'zeplanix-flow' )    => $c['company'],
						__( 'VAT number', 'zeplanix-flow' ) => $c['vat'],
						__( 'Email', 'zeplanix-flow' )      => $c['email'],
						__( 'Phone', 'zeplanix-flow' )      => $c['phone'],
					)
				),
			);
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'addresses' ) . ' WHERE contact_id = %d', $cid ), ARRAY_A ) as $a ) {
				$items[] = array(
					'group_id'    => 'zeplanix-flow-addresses',
					'group_label' => __( 'Addresses', 'zeplanix-flow' ),
					'item_id'     => 'zf-address-' . $a['id'],
					'data'        => self::pairs( array( __( 'Address', 'zeplanix-flow' ) => trim( $a['street'] . ', ' . $a['postcode'] . ' ' . $a['city'] . ' ' . $a['country'], ', ' ) ) ),
				);
			}
			$crm = array_merge( Crm::export( $cid ), Import::export_contact( $cid ) ); // B3: notities en labels; C4: datum van de import.
			if ( $crm ) {
				$items[] = array(
					'group_id'    => 'zeplanix-flow-notes',
					'group_label' => __( 'Notes and labels', 'zeplanix-flow' ),
					'item_id'     => 'zf-crm-' . $cid,
					'data'        => $crm,
				);
			}
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT k.*, a.street, a.postcode, a.city FROM ' . Db::t( 'service_cards' ) . ' k LEFT JOIN ' . Db::t( 'addresses' ) . ' a ON a.id = k.address_id WHERE k.contact_id = %d ORDER BY k.id', $cid ), ARRAY_A ) as $k ) {
				$items[] = array(
					'group_id'    => 'zeplanix-flow-service-cards',
					'group_label' => __( 'QR service cards', 'zeplanix-flow' ),
					'item_id'     => 'zf-card-' . $k['id'],
					'data'        => self::pairs(
						array(
							__( 'Device or place', 'zeplanix-flow' ) => $k['label'],
							__( 'Address', 'zeplanix-flow' )         => trim( $k['street'] . ', ' . $k['postcode'] . ' ' . $k['city'], ', ' ),
							__( 'Status', 'zeplanix-flow' )          => 'active' === $k['status'] ? __( 'Active', 'zeplanix-flow' ) : __( 'Switched off', 'zeplanix-flow' ),
							__( 'Date', 'zeplanix-flow' )            => $k['created_gmt'] . ' UTC',
						)
					),
				);
			}
			foreach ( (array) Series::for_contact( $cid ) as $s ) {
				$items[] = array(
					'group_id'    => 'zeplanix-flow-maintenance',
					'group_label' => __( 'Maintenance', 'zeplanix-flow' ),
					'item_id'     => 'zf-series-' . $s['id'],
					'data'        => self::pairs(
						array(
							__( 'Service', 'zeplanix-flow' )          => (string) $s['item_name'],
							__( 'Every (months)', 'zeplanix-flow' )   => (string) (int) $s['every_months'],
							__( 'Last done', 'zeplanix-flow' )        => (string) $s['last_done'],
							__( 'Next maintenance', 'zeplanix-flow' ) => (string) $s['next_due'],
							__( 'Status', 'zeplanix-flow' )           => Series::statuses()[ $s['status'] ] ?? $s['status'],
						)
					),
				);
			}
			$dossiers = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, number, title, created_gmt FROM ' . Db::t( 'dossiers' ) . ' WHERE contact_id = %d', $cid ), ARRAY_A );
			foreach ( $dossiers as $d ) {
				$msgs = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT message FROM ' . Db::t( 'requests' ) . ' WHERE dossier_id = %d', $d['id'] ) );
				$fils = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT name FROM ' . Db::t( 'attachments' ) . ' WHERE dossier_id = %d', $d['id'] ) );
				$items[] = array(
					'group_id'    => 'zeplanix-flow-files',
					'group_label' => __( 'Requests and files', 'zeplanix-flow' ),
					'item_id'     => 'zf-dossier-' . $d['id'],
					'data'        => self::pairs(
						array(
							__( 'Number', 'zeplanix-flow' )      => $d['number'],
							__( 'Date', 'zeplanix-flow' )        => $d['created_gmt'] . ' UTC',
							__( 'Request', 'zeplanix-flow' )     => implode( "\n\n", $msgs ),
							__( 'Attachments', 'zeplanix-flow' ) => implode( ', ', $fils ),
						)
					),
				);
				$appts = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT a.id, a.start_gmt, a.status, a.customer_note, a.total_cents, i.name AS item, s.name AS staff FROM ' . Db::t( 'appointments' ) . ' a LEFT JOIN ' . Db::t( 'appointment_items' ) . ' i ON i.appointment_id = a.id LEFT JOIN ' . Db::t( 'staff' ) . ' s ON s.id = a.staff_id WHERE a.dossier_id = %d ORDER BY a.start_gmt', $d['id'] ), ARRAY_A );
				foreach ( $appts as $a ) {
					$items[] = array(
						'group_id'    => 'zeplanix-flow-appointments',
						'group_label' => __( 'Appointments', 'zeplanix-flow' ),
						'item_id'     => 'zf-appointment-' . $a['id'],
						'data'        => self::pairs(
							array(
								__( 'Number', 'zeplanix-flow' )  => $d['number'],
								__( 'Service', 'zeplanix-flow' ) => (string) $a['item'],
								__( 'When', 'zeplanix-flow' )    => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $a['start_gmt'] . ' UTC' ) ),
								__( 'With', 'zeplanix-flow' )    => (string) $a['staff'],
								__( 'Status', 'zeplanix-flow' )  => Booking::status_label( $a['status'] ),
								__( 'Price', 'zeplanix-flow' )   => Catalog::money( (int) $a['total_cents'] ),
								__( 'Note', 'zeplanix-flow' )    => (string) $a['customer_note'],
							)
						),
					);
				}
				foreach ( Quotes::for_dossier( (int) $d['id'] ) as $q ) {
					if ( (int) $q['current_version'] < 1 ) {
						continue; // Ontwerpen zijn nooit naar de klant gegaan.
					}
					$dec = array();
					foreach ( Quotes::approvals( (int) $q['id'] ) as $ap ) {
						$det   = json_decode( (string) $ap['details'], true ) ?: array();
						$dec[] = sprintf( 'v%d %s %s · %s%s%s', (int) $ap['version'], 'accepted' === $ap['decision'] ? __( 'Accepted', 'zeplanix-flow' ) : __( 'Declined', 'zeplanix-flow' ), $ap['created_gmt'] . ' UTC', $ap['signer_name'], ! empty( $det['option_name'] ) ? ' · ' . $det['option_name'] . ' · ' . Quotes::money( (int) $ap['total_cents'] ) : '', $ap['comment'] ? ' · ' . $ap['comment'] : '' );
					}
					$items[] = array(
						'group_id'    => 'zeplanix-flow-quotes',
						'group_label' => __( 'Quotes', 'zeplanix-flow' ),
						'item_id'     => 'zf-quote-' . $q['id'],
						'data'        => self::pairs(
							array(
								__( 'Number', 'zeplanix-flow' )    => $q['number'],
								__( 'Subject', 'zeplanix-flow' )   => $q['title'],
								__( 'Status', 'zeplanix-flow' )    => Quotes::statuses()[ Quotes::shown_status( $q ) ] ?? $q['status'],
								__( 'Version', 'zeplanix-flow' )   => (string) (int) $q['current_version'],
								__( 'Decisions', 'zeplanix-flow' ) => implode( "\n", $dec ),
							)
						),
					);
				}
				foreach ( Billing::records( (int) $d['id'] ) as $b ) {
					$items[] = array(
						'group_id'    => 'zeplanix-flow-billing',
						'group_label' => __( 'Invoicing', 'zeplanix-flow' ),
						'item_id'     => 'zf-billing-' . $b['id'],
						'data'        => self::pairs(
							array(
								__( 'Type', 'zeplanix-flow' )   => 'credit' === $b['kind'] ? __( 'Credit note', 'zeplanix-flow' ) : __( 'Invoice', 'zeplanix-flow' ),
								__( 'Number', 'zeplanix-flow' ) => $b['ext_number'],
								__( 'Date', 'zeplanix-flow' )   => (string) $b['ext_date'],
								__( 'Amount', 'zeplanix-flow' ) => Catalog::money( (int) $b['amount_cents'] ),
							)
						),
					);
				}
				foreach ( (array) PaymentRequests::for_dossier( (int) $d['id'] ) as $pr ) {
					$items[] = array(
						'group_id'    => 'zeplanix-flow-payment-requests',
						'group_label' => __( 'Payment requests', 'zeplanix-flow' ),
						'item_id'     => 'zf-pr-' . $pr['id'],
						'data'        => self::pairs(
							array(
								__( 'Number', 'zeplanix-flow' )   => $pr['number'],
								__( 'Type', 'zeplanix-flow' )     => PaymentRequests::purposes()[ $pr['purpose'] ] ?? $pr['purpose'],
								__( 'Amount', 'zeplanix-flow' )   => Catalog::money( (int) $pr['amount_cents'] ),
								__( 'Status', 'zeplanix-flow' )   => PaymentRequests::statuses()[ $pr['status'] ] ?? $pr['status'],
								__( 'Due date', 'zeplanix-flow' ) => (string) $pr['due_day'],
								__( 'Received', 'zeplanix-flow' ) => Catalog::money( (int) PaymentRequests::received( (int) $pr['id'] ) ),
							)
						),
					);
				}
				$cp = $wpdb->get_row( $wpdb->prepare( 'SELECT client_token_hash, client_token_gmt FROM ' . Db::t( 'dossiers' ) . ' WHERE id = %d', (int) $d['id'] ), ARRAY_A );
				if ( $cp && $cp['client_token_hash'] ) {
					$items[] = array(
						'group_id'    => 'zeplanix-flow-client-page',
						'group_label' => __( 'Customer page', 'zeplanix-flow' ),
						'item_id'     => 'zf-client-' . $d['id'],
						'data'        => self::pairs(
							array(
								__( 'Number', 'zeplanix-flow' )       => $d['number'],
								__( 'Link made on', 'zeplanix-flow' ) => $cp['client_token_gmt'] ? $cp['client_token_gmt'] . ' UTC' : '',
							)
						),
					);
				}
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'tasks' ) . ' WHERE dossier_id = %d ORDER BY id', (int) $d['id'] ), ARRAY_A ) as $t ) {
					$items[] = array(
						'group_id'    => 'zeplanix-flow-tasks',
						'group_label' => __( 'Tasks', 'zeplanix-flow' ),
						'item_id'     => 'zf-task-' . $t['id'],
						'data'        => self::pairs(
							array(
								__( 'Task', 'zeplanix-flow' )   => Tasks::title( $t ),
								__( 'Status', 'zeplanix-flow' ) => Tasks::status_label( $t['status'] ),
								__( 'Date', 'zeplanix-flow' )   => $t['created_gmt'] . ' UTC',
								__( 'Note', 'zeplanix-flow' )   => (string) $t['note'],
							)
						),
					);
				}
				foreach ( Workorders::for_dossier( (int) $d['id'] ) as $w ) {
					$dec = array();
					foreach ( Workorders::approvals( (int) $w['id'] ) as $ap ) {
						$dec[] = trim( sprintf( '%s %s · %s%s', 'wo_done' === $ap['subject_type'] ? __( 'Signed for completion', 'zeplanix-flow' ) : ( 'accepted' === $ap['decision'] ? __( 'Extra work approved', 'zeplanix-flow' ) : __( 'Extra work declined', 'zeplanix-flow' ) ), $ap['created_gmt'] . ' UTC', $ap['signer_name'], $ap['comment'] ? ' · ' . $ap['comment'] : '' ) );
					}
					$items[] = array(
						'group_id'    => 'zeplanix-flow-workorders',
						'group_label' => __( 'Work orders', 'zeplanix-flow' ),
						'item_id'     => 'zf-workorder-' . $w['id'],
						'data'        => self::pairs(
							array(
								__( 'Number', 'zeplanix-flow' )           => $w['number'],
								__( 'Subject', 'zeplanix-flow' )          => $w['title'],
								__( 'Status', 'zeplanix-flow' )           => Workorders::statuses()[ $w['status'] ] ?? $w['status'],
								__( 'Findings', 'zeplanix-flow' )         => (string) $w['findings'],
								__( 'Follow-up advice', 'zeplanix-flow' ) => (string) $w['followup'],
								__( 'Decisions', 'zeplanix-flow' )        => implode( "\n", $dec ),
							)
						),
					);
				}
			}
		}
		// B4: toestellen met pushmeldingen van een gebruiker (medewerker, planner, eigenaar) met dit e-mailadres.
		$user = get_user_by( 'email', (string) $email );
		if ( $user ) {
			foreach ( PushData::devices( (int) $user->ID ) as $dev ) {
				$items[] = array(
					'group_id'    => 'zeplanix-flow-push',
					'group_label' => __( 'Devices with notifications', 'zeplanix-flow' ),
					'item_id'     => 'zf-push-' . $dev['id'],
					'data'        => self::pairs(
						array(
							__( 'Device', 'zeplanix-flow' )       => (string) $dev['label'],
							__( 'Turned on', 'zeplanix-flow' )    => $dev['created_gmt'] . ' UTC',
							__( 'Last delivered', 'zeplanix-flow' ) => $dev['last_ok_gmt'] ? $dev['last_ok_gmt'] . ' UTC' : '',
						)
					),
				);
			}
		}
		// C7: inkomende mails van dit adres (wat Flow bewaarde: afzender, onderwerp, datum, ingekorte tekst).
		foreach ( MailStore::by_email( $email ) as $m ) {
			$items[] = array(
				'group_id'    => 'zeplanix-flow-mail',
				'group_label' => __( 'Emails received', 'zeplanix-flow' ),
				'item_id'     => 'zf-mail-' . $m['id'],
				'data'        => self::pairs(
					array(
						__( 'From', 'zeplanix-flow' )     => trim( $m['from_name'] . ' <' . $m['from_email'] . '>' ),
						__( 'Subject', 'zeplanix-flow' )  => (string) $m['subject'],
						__( 'Received', 'zeplanix-flow' ) => $m['received_gmt'] . ' UTC',
						__( 'Text', 'zeplanix-flow' )     => (string) $m['body_text'],
					)
				),
			);
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Wissen (anonimiseren).
	 *
	 * @param string $email E-mailadres.
	 * @param int    $page  Pagina.
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		global $wpdb;
		$removed     = false;
		$retained    = false;
		$quotes_kept = false;
		$wo_kept     = false;
		$messages    = array();
		foreach ( self::contacts( $email ) as $cid ) {
			$dossier_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'dossiers' ) . ' WHERE contact_id = %d', $cid ) ) );
			foreach ( $dossier_ids as $did ) {
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, file FROM ' . Db::t( 'attachments' ) . ' WHERE dossier_id = %d', $did ), ARRAY_A ) as $f ) {
					$path = Files::path( $f['file'] );
					if ( $path ) {
						wp_delete_file( $path );
					}
				}
				$wpdb->delete( Db::t( 'attachments' ), array( 'dossier_id' => $did ) );
				$wpdb->update( Db::t( 'requests' ), array( 'answers' => null, 'message' => '', 'ip_hash' => '' ), array( 'dossier_id' => $did ) );
				$wpdb->update( Db::t( 'messages' ), array( 'recipient' => '', 'subject' => '', 'body' => null ), array( 'dossier_id' => $did ) );
				$wpdb->update( Db::t( 'dossiers' ), array( 'title' => '', 'updated_gmt' => Db::now() ), array( 'id' => $did ) );
				ClientPortal::erase( $did ); // Klantomgeving: link ongeldig (hash, versleutelde link en datum weg).
				// Afspraken: klantlink ongeldig, notitie weg, geplande herinneringen geschrapt. Tijdstip en dienst blijven voor de agenda.
				foreach ( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'appointments' ) . ' WHERE dossier_id = %d', $did ) ) ) as $aid ) {
					Notify::cancel_queue( $aid );
					// token_hash is verplicht en uniek: vervangen door een hash waar geen link bij hoort.
					$wpdb->update( Db::t( 'appointments' ), array( 'customer_note' => '', 'token_hash' => hash( 'sha256', 'erased:' . wp_generate_password( 32, false ) ), 'token_enc' => '', 'idem_key' => null, 'updated_gmt' => Db::now() ), array( 'id' => $aid ) );
				}
				if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'payments' ) . ' WHERE dossier_id = %d', $did ) ) ) {
					$retained = true;
				}
				// Wachtlijst: link ongeldig, geen aanbiedingen meer; een vastgehouden plaats komt vrij.
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'appointments' ) . " SET status = 'expired', updated_gmt = %s WHERE dossier_id = %d AND status = 'held'", Db::now(), $did ) );
				foreach ( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'waitlist' ) . ' WHERE dossier_id = %d', $did ) ) ) as $wid ) {
					$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'waitlist' ) . " SET status = CASE WHEN status IN ('waiting','offered') THEN 'removed' ELSE status END, token_hash = %s, token_enc = '' WHERE id = %d", hash( 'sha256', 'erased:' . wp_generate_password( 32, false ) ), $wid ) );
				}
				if ( self::erase_workorders( $did ) ) {
					$wo_kept = true;
				}
				if ( self::erase_quotes( $did ) ) {
					$quotes_kept = true;
				}
				// Taken: vrije tekst weg (titels van handmatige taken, notities, redenen); automatische berichten die nog
				// wachten, gaan niet meer weg.
				// C7: een mailtaak draagt afzender en onderwerp in titel en recept; die gaan ook weg.
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'tasks' ) . " SET title = CASE WHEN source IN ('manual','mail') THEN %s ELSE title END, reason = CASE WHEN source IN ('manual','mail') THEN '' ELSE reason END, i18n = CASE WHEN source = 'mail' THEN NULL ELSE i18n END, note = '', updated_gmt = %s WHERE dossier_id = %d", __( 'Task (details erased)', 'zeplanix-flow' ), Db::now(), $did ) );
				// Facturatie: nummers, datums en bedragen blijven (bewaarplicht), vrije tekst gaat weg.
				$wpdb->update( Db::t( 'billing' ), array( 'note' => '' ), array( 'dossier_id' => $did ) );
				PaymentRequests::erase( $did );
				$wpdb->update( Db::t( 'dossiers' ), array( 'billing_note' => '' ), array( 'id' => $did ) );
				foreach ( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::t( 'automation_runs' ) . " WHERE dossier_id = %d AND status IN ('scheduled','approval')", $did ) ) ) as $rid ) {
					Automations::skip( $rid, 'erased' );
				}
				Util::audit( $did, 'privacy.erased', array( '_actor' => 'system' ), 'dossier', $did );
			}
			// QR-servicekaarten ongeldig en zonder label; onderhoudsreeksen weg (geen bewaarplicht).
			ServiceCards::erase( $cid );
			Series::erase( $cid );
			Crm::erase( $cid ); // B3: notities en labels (geen bewaarplicht).
			Import::erase_contact( $cid ); // C4: koppeling met een import.
			$wpdb->update(
				Db::t( 'addresses' ),
				array( 'street' => '', 'postcode' => '', 'city' => '', 'lat' => null, 'lng' => null, 'updated_gmt' => Db::now() ),
				array( 'contact_id' => $cid )
			);
			$wpdb->update(
				Db::t( 'contacts' ),
				array(
					'first_name'  => '',
					'last_name'   => __( '(erased)', 'zeplanix-flow' ),
					'company'     => '',
					'vat'         => '',
					'email'       => '',
					'email_norm'  => '',
					'phone'       => '',
					'phone_norm'  => '',
					'notes'       => null,
					'updated_gmt' => Db::now(),
				),
				array( 'id' => $cid )
			);
			$removed = true;
		}
		// C7: inkomende mails van dit adres of van deze klanten (ook zonder dossier), en de taken zonder dossier ervan.
		foreach ( array_merge( array( 0 ), self::contacts( $email ) ) as $cid ) {
			$tids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT task_id FROM ' . Db::t( 'mail_in' ) . " WHERE task_id > 0 AND ( ( from_norm = %s AND from_norm <> '' ) OR ( contact_id = %d AND contact_id > 0 ) )", Util::norm_email( $email ), (int) $cid ) ) );
			if ( MailStore::erase( $email, $cid ) ) {
				$removed = true;
			}
			foreach ( $tids as $tid ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'tasks' ) . " SET title = %s, reason = '', i18n = NULL, note = '', updated_gmt = %s WHERE id = %d AND source = 'mail'", __( 'Task (details erased)', 'zeplanix-flow' ), Db::now(), $tid ) );
			}
		}
		// B4: pushabonnementen en wachtende meldingen van een gebruiker met dit e-mailadres.
		$user = get_user_by( 'email', (string) $email );
		if ( $user && ( PushData::devices( (int) $user->ID ) || (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::t( 'push_queue' ) . ' WHERE user_id = %d', (int) $user->ID ) ) ) ) {
			PushData::forget_user( (int) $user->ID );
			$removed = true;
		}
		if ( $retained ) {
			$messages[] = __( 'Payment records were kept without personal details because of the legal retention period for accounting.', 'zeplanix-flow' );
		}
		if ( $quotes_kept ) {
			$messages[] = __( 'Quotes were kept without personal details (numbers, lines and amounts only) because of the legal retention period for accounting.', 'zeplanix-flow' );
		}
		if ( $wo_kept ) {
			$messages[] = __( 'Work orders were kept without personal details (numbers, lines, hours and amounts only) because of the legal retention period for accounting.', 'zeplanix-flow' );
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained || $quotes_kept || $wo_kept,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Offertes van een dossier anonimiseren. Bedragen, regels, nummers en de oorspronkelijke hash blijven
	 * (bewijs dat er een document was), de persoonsgegevens niet.
	 *
	 * @param int $did Dossier.
	 * @return bool Er bleven offertegegevens bewaard.
	 */
	private static function erase_quotes( $did ) {
		global $wpdb;
		$kept   = false;
		$erased = array(
			'name'     => __( '(erased)', 'zeplanix-flow' ),
			'company'  => '',
			'email'    => '',
			'phone'    => '',
			'street'   => '',
			'postcode' => '',
			'city'     => '',
		);
		foreach ( Quotes::for_dossier( $did ) as $q ) {
			$draft          = json_decode( (string) $q['draft'], true ) ?: array();
			$draft['intro'] = '';
			$draft['title'] = '';
			$wpdb->update(
				Db::t( 'quotes' ),
				array(
					'title'         => '',
					'internal_note' => '',
					'draft'         => wp_json_encode( $draft ),
					'token_hash'    => hash( 'sha256', 'erased:' . wp_generate_password( 32, false ) ),
					'token_enc'     => '',
					'updated_gmt'   => Db::now(),
				),
				array( 'id' => (int) $q['id'] )
			);
			foreach ( Quotes::versions( (int) $q['id'] ) as $v ) {
				$c = json_decode( (string) $v['content'], true ) ?: array();
				$c['customer'] = $erased;
				$c['title']    = '';
				$c['intro']    = '';
				$wpdb->update( Db::t( 'quote_versions' ), array( 'content' => wp_json_encode( $c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ), array( 'id' => (int) $v['id'] ) );
				$kept = true;
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'approvals' ) . " SET signer_name = '', signature = NULL, comment = NULL, ip_hash = '', user_agent = '' WHERE subject_type = 'quote' AND subject_id = %d", (int) $q['id'] ) );
		}
		// Pdf-bestanden bevatten naam en adres: weg. De documentrij (nummer, hash, bedragen) blijft.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, file, content FROM ' . Db::t( 'documents' ) . ' WHERE dossier_id = %d', $did ), ARRAY_A ) as $doc ) {
			$path = $doc['file'] ? Files::path( $doc['file'] ) : '';
			if ( $path ) {
				wp_delete_file( $path );
			}
			$c = json_decode( (string) $doc['content'], true );
			if ( is_array( $c ) && isset( $c['customer'] ) ) {
				$c['customer'] = $erased;
				$c['title']    = '';
				$c['intro']    = '';
			}
			$wpdb->update( Db::t( 'documents' ), array( 'file' => '', 'title' => '', 'content' => is_array( $c ) ? wp_json_encode( $c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '' ), array( 'id' => (int) $doc['id'] ) );
		}
		return $kept;
	}

	/**
	 * Werkbonnen van een dossier anonimiseren: notities, klantlink, handtekeningen en de persoonsgegevens in de vaste
	 * inhoud gaan weg; nummers, regels, uren en bedragen blijven. De pdf-bestanden wist erase_quotes() (alle documenten
	 * van het dossier). Foto's zijn al gewist met de bijlagen.
	 *
	 * @param int $did Dossier.
	 * @return bool Er bleven werkbongegevens bewaard.
	 */
	private static function erase_workorders( $did ) {
		global $wpdb;
		$kept = false;
		foreach ( Workorders::for_dossier( $did ) as $w ) {
			$wpdb->update(
				Db::t( 'workorders' ),
				array(
					'title'       => '',
					'description' => '',
					'findings'    => '',
					'followup'    => '',
					'token_hash'  => hash( 'sha256', 'erased:' . wp_generate_password( 32, false ) ),
					'token_enc'   => '',
					'updated_gmt' => Db::now(),
				),
				array( 'id' => (int) $w['id'] )
			);
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'approvals' ) . " SET signer_name = '', signature = NULL, comment = NULL, ip_hash = '', user_agent = '' WHERE subject_type IN ('workorder','wo_done') AND subject_id = %d", (int) $w['id'] ) );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, content FROM ' . Db::t( 'documents' ) . " WHERE subject_type = 'workorder' AND subject_id = %d", (int) $w['id'] ), ARRAY_A ) as $doc ) {
				$c = json_decode( (string) $doc['content'], true );
				if ( is_array( $c ) ) {
					foreach ( array( 'title', 'description', 'findings', 'followup' ) as $k ) {
						$c[ $k ] = '';
					}
					$c['site']   = array( 'street' => '', 'postcode' => '', 'city' => '' );
					$c['signed'] = null;
					foreach ( (array) ( $c['extras'] ?? array() ) as $i => $x ) {
						$c['extras'][ $i ]['by'] = '';
					}
					$wpdb->update( Db::t( 'documents' ), array( 'content' => wp_json_encode( $c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ), array( 'id' => (int) $doc['id'] ) );
				}
			}
			$kept = true;
		}
		return $kept;
	}

	/** [ label => waarde ] → WordPress-exportformaat, lege waarden overgeslagen. */
	private static function pairs( array $map ) {
		$out = array();
		foreach ( $map as $name => $value ) {
			if ( '' !== trim( (string) $value ) ) {
				$out[] = array(
					'name'  => $name,
					'value' => $value,
				);
			}
		}
		return $out;
	}
}
