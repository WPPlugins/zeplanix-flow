<?php
/**
 * Berichten: elke mail krijgt een dedupe-sleutel (uniek in de database), zo gaat hetzelfde bericht nooit twee keer weg.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eigen tabellen (Db::t() = prefix + vaste naam) zonder WordPress-API; elke waarde gaat via $wpdb->prepare(), id-lijsten zijn int en plaatshouderlijsten komen uit array_fill(). Elk dynamisch stuk is nagekeken en bewaakt met tests/tools/sqlcheck.php in de ontwikkelversie (M9b).

/**
 * Verzendt en registreert e-mails.
 */
final class Mailer {

	/**
	 * Verstuur één keer.
	 *
	 * @param string   $dedupe   Unieke sleutel, bv. "request_received:12".
	 * @param int|null $dossier  Dossier.
	 * @param string   $template Sjabloonnaam.
	 * @param string   $to       Ontvanger.
	 * @param string   $subject  Onderwerp.
	 * @param string   $html     Inhoud (HTML-fragment, wordt in de huisstijl gezet).
	 * @return string sent|failed|duplicate|invalid
	 */
	public static function once( $dedupe, $dossier, $template, $to, $subject, $html ) {
		global $wpdb;
		$to = sanitize_email( $to );
		if ( ! is_email( $to ) ) {
			return 'invalid';
		}
		$key = hash( 'sha256', $dedupe );
		$now = Db::now();
		$ins = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . Db::t( 'messages' ) . ' (dossier_id, direction, channel, template, dedupe_key, recipient, subject, status, send_at_gmt, created_gmt) VALUES (%d, %s, %s, %s, %s, %s, %s, %s, %s, %s)',
				(int) $dossier,
				'out',
				'email',
				$template,
				$key,
				$to,
				$subject,
				'sending',
				$now,
				$now
			)
		);
		if ( 1 !== (int) $ins ) {
			return 'duplicate';
		}
		$id   = (int) $wpdb->insert_id;
		$body = self::wrap( $subject, $html );
		$sent = wp_mail( $to, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
		$wpdb->update(
			Db::t( 'messages' ),
			array(
				'status'   => $sent ? 'sent' : 'failed',
				'sent_gmt' => $sent ? Db::now() : null,
				'body'     => $body,
				'attempts' => 1,
			),
			array( 'id' => $id )
		);
		return $sent ? 'sent' : 'failed';
	}

	/** Eenvoudige, nette mailopmaak in de naam van de zaak. */
	public static function wrap( $title, $html ) {
		$company = esc_html( (string) Util::setting( 'company' ) );
		return '<!doctype html><html><body style="margin:0;background:#f4f6f5;font:15px/1.55 -apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#1b1f1e">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:28px 14px">'
			. '<table role="presentation" width="100%" style="max-width:560px;background:#fff;border-radius:16px" cellpadding="0" cellspacing="0">'
			. '<tr><td style="padding:26px 30px 6px;font-weight:700;font-size:17px">' . $company . '</td></tr>'
			. '<tr><td style="padding:6px 30px 28px"><h1 style="font-size:21px;margin:8px 0 14px">' . esc_html( $title ) . '</h1>' . wp_kses_post( $html ) . '</td></tr>'
			. '</table></td></tr></table></body></html>';
	}
}
