<?php
/**
 * Eén vaste allowlist voor HTML die Flow zelf naar de voorkant stuurt (shortcodes). WordPress.org vraagt `wp_kses()` als
 * laatste stap van elke shortcode die HTML teruggeeft (ook al is alles vooraf met esc_* opgebouwd). De lijst dekt alles
 * wat Flow toont: formulieren, svg-iconen, handtekeningvlak, uitklapblokken, data-* (voor de eigen scripts) en aria-*.
 *
 * @package Zeplanix\Flow
 */

namespace Zeplanix\Flow\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Allowlist en opschonen.
 */
final class Kses {

	/** @var array|null Opgebouwde allowlist (één keer per aanvraag). */
	private static $ui = null;

	/**
	 * HTML van een shortcode opschonen (laatste stap vóór de return).
	 *
	 * @param string $html Opgebouwde HTML.
	 * @return string
	 */
	public static function clean( $html ) {
		/*
		 * 0.15.3: WordPress 7.2 schoont met de HTML-API op (`wp_kses_force_legacy_parser` = false) en stopt bij elke
		 * <noscript>-starttag: de melding én alles erna (ook de afsluitende </div> van het blok) vallen weg. Daarom gaat elk
		 * noscript-blok apart door wp_kses (zonder noscript), krijgt de rest een plaatshouder en komt het blok daarna terug.
		 * Een binnenkant die na het opschonen nog "noscript" bevat, gaat weg: in een browser met scripts is noscript ruwe
		 * tekst, en een vroege </noscript> (bv. in een attribuut) zou anders HTML buiten het blok laten ontsnappen.
		 */
		$html   = (string) $html;
		$inner  = self::ui();
		$blocks = array();
		unset( $inner['noscript'] );
		$token = 'zfns' . strtolower( wp_generate_password( 12, false ) );
		$html  = (string) preg_replace_callback(
			'#<noscript\b[^>]*>(.*?)</noscript\s*>#is',
			static function ( $m ) use ( &$blocks, $inner, $token ) {
				$key = $token . 'x' . count( $blocks );
				$in  = wp_kses( $m[1], $inner );
				$blocks[ $key ] = false === stripos( $in, 'noscript' ) ? '<noscript>' . $in . '</noscript>' : '';
				return $key;
			},
			$html
		);
		$clean = wp_kses( $html, self::ui() );
		return $blocks ? strtr( $clean, $blocks ) : $clean;
	}

	/**
	 * De allowlist.
	 *
	 * @return array
	 */
	public static function ui() {
		if ( null !== self::$ui ) {
			return self::$ui;
		}
		$global = array_fill_keys(
			array(
				'class', 'id', 'style', 'title', 'role', 'hidden', 'lang', 'dir', 'tabindex', 'data-*',
				'aria-label', 'aria-labelledby', 'aria-describedby', 'aria-hidden', 'aria-live', 'aria-atomic', 'aria-busy',
				'aria-current', 'aria-expanded', 'aria-controls', 'aria-pressed', 'aria-selected', 'aria-checked',
				'aria-disabled', 'aria-invalid', 'aria-required', 'aria-haspopup', 'aria-modal', 'aria-valuenow',
				'aria-valuemin', 'aria-valuemax', 'aria-valuetext', 'aria-roledescription', 'aria-errormessage',
				'aria-orientation', 'aria-sort', 'aria-owns', 'aria-relevant',
			),
			true
		);
		$tags   = array(
			'a'          => array( 'href', 'target', 'rel', 'download', 'hreflang', 'type' ),
			'abbr'       => array(),
			'address'    => array(),
			'article'    => array(),
			'aside'      => array(),
			'b'          => array(),
			'blockquote' => array( 'cite' ),
			'br'         => array(),
			'button'     => array( 'type', 'name', 'value', 'disabled', 'form', 'formaction', 'formmethod', 'formnovalidate', 'autofocus' ),
			'canvas'     => array( 'width', 'height' ),
			'caption'    => array(),
			'code'       => array(),
			'dd'         => array(),
			'del'        => array( 'datetime' ),
			'details'    => array( 'open', 'name' ),
			'dialog'     => array( 'open' ),
			'div'        => array(),
			'dl'         => array(),
			'dt'         => array(),
			'em'         => array(),
			'fieldset'   => array( 'disabled', 'form', 'name' ),
			'figcaption' => array(),
			'figure'     => array(),
			'footer'     => array(),
			'form'       => array( 'action', 'method', 'enctype', 'novalidate', 'autocomplete', 'target', 'accept-charset', 'name' ),
			'h1'         => array(),
			'h2'         => array(),
			'h3'         => array(),
			'h4'         => array(),
			'h5'         => array(),
			'h6'         => array(),
			'header'     => array(),
			'hr'         => array(),
			'i'          => array(),
			'img'        => array( 'src', 'alt', 'width', 'height', 'loading', 'decoding', 'srcset', 'sizes', 'fetchpriority' ),
			'input'      => array(
				'type', 'name', 'value', 'checked', 'disabled', 'readonly', 'required', 'placeholder', 'min', 'max', 'step',
				'maxlength', 'minlength', 'pattern', 'autocomplete', 'inputmode', 'accept', 'multiple', 'size', 'form', 'list',
				'enterkeyhint', 'capture', 'autofocus', 'autocapitalize', 'spellcheck',
			),
			'ins'        => array( 'datetime' ),
			'label'      => array( 'for' ),
			'legend'     => array(),
			'li'         => array( 'value' ),
			'main'       => array(),
			'mark'       => array(),
			'nav'        => array(),
			'noscript'   => array(),
			'ol'         => array( 'start', 'reversed', 'type' ),
			'optgroup'   => array( 'label', 'disabled' ),
			'option'     => array( 'value', 'selected', 'disabled', 'label' ),
			'output'     => array( 'for', 'name', 'form' ),
			'p'          => array(),
			'picture'    => array(),
			'pre'        => array(),
			'progress'   => array( 'value', 'max' ),
			's'          => array(),
			'section'    => array(),
			'select'     => array( 'name', 'multiple', 'required', 'disabled', 'size', 'autocomplete', 'form' ),
			'small'      => array(),
			'source'     => array( 'srcset', 'type', 'media', 'sizes' ),
			'span'       => array(),
			'strong'     => array(),
			'sub'        => array(),
			'summary'    => array(),
			'sup'        => array(),
			'table'      => array(),
			'tbody'      => array(),
			'td'         => array( 'colspan', 'rowspan', 'headers' ),
			'textarea'   => array( 'name', 'rows', 'cols', 'placeholder', 'required', 'maxlength', 'minlength', 'disabled', 'readonly', 'autocomplete', 'form', 'spellcheck', 'wrap' ),
			'tfoot'      => array(),
			'th'         => array( 'colspan', 'rowspan', 'scope', 'headers', 'abbr' ),
			'thead'      => array(),
			'time'       => array( 'datetime' ),
			'tr'         => array(),
			'u'          => array(),
			'ul'         => array(),
			// Iconen (vaste svg's uit eigen code).
			'svg'        => array( 'xmlns', 'width', 'height', 'viewbox', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'focusable', 'preserveaspectratio' ),
			'g'          => array( 'fill', 'stroke', 'stroke-width', 'transform', 'opacity' ),
			'path'       => array( 'd', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'fill-rule', 'clip-rule', 'transform', 'opacity' ),
			'circle'     => array( 'cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width', 'opacity' ),
			'ellipse'    => array( 'cx', 'cy', 'rx', 'ry', 'fill', 'stroke', 'stroke-width' ),
			'rect'       => array( 'x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'transform' ),
			'line'       => array( 'x1', 'y1', 'x2', 'y2', 'stroke', 'stroke-width', 'stroke-linecap' ),
			'polyline'   => array( 'points', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin' ),
			'polygon'    => array( 'points', 'fill', 'stroke', 'stroke-width' ),
			'title'      => array(),
		);
		$ui = array();
		foreach ( $tags as $tag => $attrs ) {
			$ui[ $tag ] = $global + array_fill_keys( $attrs, true );
		}
		/**
		 * Allowlist voor de HTML van de shortcodes van Flow (bv. voor een uitbreiding die extra opmaak toevoegt).
		 *
		 * @param array $ui Tags en attributen zoals wp_kses() ze verwacht.
		 */
		self::$ui = (array) apply_filters( 'zeplanix_flow/kses_ui', $ui );
		return self::$ui;
	}
}
