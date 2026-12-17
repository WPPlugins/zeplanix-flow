<?php
/**
 * E-mails → taken: instellingen, opruimen en privacy, ook zonder Pro (gegevens van vóór een downgrade). 0.15.1-b2.
 * Ophalen en verwerken (IMAP) zit in Pro: `includes/Pro/Domain/MailIn.php`.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Domain;

use Zeplanix\Flow\Core\Db;
use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- eigen tabel (Db::t() = prefix + vaste naam), waarden via $wpdb->prepare().

/**
 * Gegevens van het postvak.
 */
final class MailStore {

	/** Optie met de instellingen (zonder autoload). */
	const OPTION = 'zeplanix_flow_mail';

	/** Tekst van mails ouder dan zoveel dagen wordt gewist. */
	const KEEP_DAYS = 90;

	/** Mislukte pogingen op rij voor er een taak komt. */
	const FAILS_TASK = 3;

	/**
	 * Instellingen met standaardwaarden.
	 *
	 * @return array
	 */
	public static function settings() {
		$s = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'active'      => 0,
				'host'        => '',
				'port'        => 993,
				'user'        => '',
				'pass_enc'    => '',
				'folder'      => 'INBOX',
				'since_gmt'   => '',
				'mailbox'     => '',
				'uidvalidity' => 0,
				'last_uid'    => 0,
				'error'       => '',
				'fails'       => 0,
				'checked_gmt' => '',
			),
			is_array( $s ) ? $s : array()
		);
	}

	/** Tekst van oude mails wissen (de taak en het onderwerp blijven). */
	public static function purge() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'mail_in' ) . " SET body_text = NULL, attachments = NULL, updated_gmt = %s WHERE body_text IS NOT NULL AND received_gmt < %s", Db::now(), gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Mails van een adres (privacy-export).
	 *
	 * @param string $email Adres.
	 * @return array
	 */
	public static function by_email( $email ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::t( 'mail_in' ) . ' WHERE from_norm = %s ORDER BY id', Util::norm_email( $email ) ), ARRAY_A );
	}

	/**
	 * Mails van een adres of klant wissen (privacy): rij blijft als gewist, zonder inhoud (dubbels blijven tegengehouden).
	 *
	 * @param string $email      Adres.
	 * @param int    $contact_id Klant.
	 * @return int Aantal rijen.
	 */
	public static function erase( $email, $contact_id = 0 ) {
		global $wpdb;
		$e = Util::norm_email( $email );
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::t( 'mail_in' ) . " SET from_email = '', from_norm = '', from_name = '', subject = '-', body_text = NULL, attachments = NULL, status = 'erased', updated_gmt = %s WHERE ( from_norm = %s AND from_norm <> '' ) OR ( contact_id = %d AND contact_id > 0 )", Db::now(), $e, (int) $contact_id ) );
	}
}
