<?php
/**
 * Gedeelde opbouw van de eigen pagina's (werkplek in Pro, klantapp gratis): bedrijfsnaam, beginletters, pictogrammen,
 * app-icoon. 0.15.1-b2: uit Front\Workspace gehaald, zodat de klantapp zonder de Pro-code werkt.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Front;

use Zeplanix\Flow\Core\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Opbouw.
 */
final class Look {

	/** Naam van het bedrijf. */
	public static function company() {
		$c = trim( (string) Util::setting( 'company' ) );
		return '' !== $c ? $c : get_bloginfo( 'name' );
	}

	/** Twee beginletters. */
	public static function initials( $name ) {
		$parts = preg_split( '/[\s\-_.@]+/u', trim( (string) $name ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $parts ) {
			return '';
		}
		$i = \Zeplanix\Flow\Core\Str::sub( $parts[0], 0, 1 ) . ( count( $parts ) > 1 ? \Zeplanix\Flow\Core\Str::sub( end( $parts ), 0, 1 ) : '' );
		return \Zeplanix\Flow\Core\Str::upper( $i );
	}

	/** Pictogrammen (lijn, currentColor). */
	public static function icon( $n, $size = 24 ) {
		$p = array(
			'home'   => '<path d="M4 12l8-8 8 8M6 10v10h12V10"/>',
			'cal'    => '<rect x="4" y="5" width="16" height="16" rx="3"/><path d="M4 10h16M9 3v4M15 3v4"/>',
			'wo'     => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6M9 12h6M9 16h3"/>',
			'folder' => '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
			'more'   => '<circle cx="5" cy="12" r="1.5"/><circle cx="12" cy="12" r="1.5"/><circle cx="19" cy="12" r="1.5"/>',
			'phone'  => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>',
			'nav'    => '<path d="M3 11l18-8-8 18-2-8z"/>',
			'clock'  => '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2M9 2h6"/>',
			'alert'  => '<path d="M12 4l9 16H3zM12 10v4M12 17v.01"/>',
			'tool'   => '<path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.4-.6-.6-2.4z"/>',
			'mail'   => '<path d="M4 6h16v12H4zM4 6l8 7 8-7"/>',
			'chev'   => '<path d="M9 6l6 6-6 6"/>',
			'globe'  => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>',
			'gear'   => '<circle cx="12" cy="12" r="3"/><path d="M19 12a7 7 0 0 0-.1-1.2l2-1.6-2-3.4-2.4 1a7 7 0 0 0-2-1.2L14 3h-4l-.5 2.6a7 7 0 0 0-2 1.2l-2.4-1-2 3.4 2 1.6a7 7 0 0 0 0 2.4l-2 1.6 2 3.4 2.4-1a7 7 0 0 0 2 1.2L10 21h4l.5-2.6a7 7 0 0 0 2-1.2l2.4 1 2-3.4-2-1.6c.1-.4.1-.8.1-1.2z"/>',
			'out'    => '<path d="M9 4H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h3M15 16l4-4-4-4M19 12H9"/>',
			'car'    => '<path d="M5 13l1.6-4.6A2 2 0 0 1 8.5 7h7a2 2 0 0 1 1.9 1.4L19 13M4 13h16v4a1 1 0 0 1-1 1h-1a1 1 0 0 1-1-1v-1H7v1a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1z"/>',
			'check'  => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
			'back'   => '<path d="M15 18l-6-6 6-6"/>',
			'plus'   => '<path d="M12 5v14M5 12h14"/>',
			'sign'   => '<path d="M3 17c3-1 4-6 6-6s1 5 3 5 3-3 4-3 2 2 5 2M3 21h18"/>',
			'camera' => '<path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/>',
			'search' => '<circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.2-4.2"/>',
			'users'  => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6 6 0 0 1 3.5 6"/>',
			'chat'   => '<path d="M4 20l1.5-4A8 8 0 1 1 9 19.3z"/>',
			'tag'    => '<path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="8.5" r="1.3"/>',
			'qr'     => '<rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><path d="M14 14h2v2M20 14v6h-6M17 17v3"/>',
			'doc'    => '<path d="M7 3h7l5 5v13H7zM14 3v5h5"/>',
			'euro'   => '<path d="M17 6.5A6.5 6.5 0 1 0 17 17.5M4 10h9M4 14h9"/>',
			'note'   => '<path d="M5 4h14v11l-5 5H5zM14 20v-5h5"/>',
			'dot'    => '<circle cx="12" cy="12" r="3"/>',
			'bell'   => '<path d="M6 16v-5a6 6 0 0 1 12 0v5l2 2H4zM10 21a2 2 0 0 0 4 0"/>',
		);
		return '<svg width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ( $p[ $n ] ?? '' ) . '</svg>';
	}

	/** Icoon voor het beginscherm: site-icoon, anders het icoon van Flow. */
	public static function app_icon( $size ) {
		$own = get_site_icon_url( (int) $size );
		return $own ? $own : ZEPLANIX_FLOW_URL . 'assets/werkplek-' . ( (int) $size >= 512 ? 512 : 192 ) . '.png';
	}
}
