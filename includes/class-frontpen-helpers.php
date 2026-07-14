<?php
/**
 * Shared helpers: block support rules and inline sanitisation.
 *
 * @package Frontpen
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stateless helper methods used by both the front end and the REST layer.
 *
 * Keeping the "what is editable" and "how do we clean it" rules in one place
 * guarantees the browser and the server agree on the exact same contract.
 */
class Frontpen_Helpers {

	/**
	 * Supported blocks cached for the current request.
	 *
	 * @var array|null
	 */
	private static $supported_blocks = null;

	/**
	 * Enabled block lookup cached for the current request.
	 *
	 * @var array|null
	 */
	private static $enabled_blocks = null;

	/**
	 * Block names this plugin can edit, mapped to the HTML tag that carries
	 * the editable text. Headings resolve their level at runtime.
	 *
	 * @return array<string,string>
	 */
	public static function supported_blocks() {
		if ( null !== self::$supported_blocks ) {
			return self::$supported_blocks;
		}

		$blocks = array(
			'core/paragraph' => 'p',
			'core/heading'   => 'heading',
			'core/list-item' => 'li',
		);

		/**
		 * Filter the map of editable block names to their text tag.
		 *
		 * @param array $blocks Block name => tag.
		 */
		self::$supported_blocks = apply_filters( 'frontpen_supported_blocks', $blocks );
		return self::$supported_blocks;
	}

	/**
	 * Whether a given block name is enabled both in code and in settings.
	 *
	 * @param string $block_name Full block name, e.g. "core/paragraph".
	 * @return bool
	 */
	public static function is_block_enabled( $block_name ) {
		$supported = self::supported_blocks();
		if ( ! isset( $supported[ $block_name ] ) ) {
			return false;
		}

		if ( null === self::$enabled_blocks ) {
			$enabled = (array) Frontpen_Settings::get( 'enabled_blocks' );
			self::$enabled_blocks = array_fill_keys( $enabled, true );
		}

		return isset( self::$enabled_blocks[ $block_name ] );
	}

	/**
	 * Whether parsed content contains at least one enabled block.
	 *
	 * @param string $content Serialized post content.
	 * @return bool
	 */
	public static function content_has_enabled_blocks( $content ) {
		return self::blocks_have_enabled_block( parse_blocks( (string) $content ) );
	}

	/**
	 * Recursively inspect parsed blocks for an enabled type.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return bool
	 */
	private static function blocks_have_enabled_block( $blocks ) {
		foreach ( $blocks as $block ) {
			if ( ! empty( $block['blockName'] ) && self::is_block_enabled( $block['blockName'] ) ) {
				return true;
			}

			if ( ! empty( $block['innerBlocks'] ) && self::blocks_have_enabled_block( $block['innerBlocks'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * HTML tags editable in classic (non-block) content, driven by the same
	 * block-type settings: paragraphs, headings and list items.
	 *
	 * @return string[] Lowercase tag names.
	 */
	public static function classic_tags() {
		$tags = array();
		if ( self::is_block_enabled( 'core/paragraph' ) ) {
			// Other plain-text passages ride on the paragraph toggle.
			$tags = array( 'p', 'td', 'th', 'figcaption', 'dt', 'dd' );
		}
		if ( self::is_block_enabled( 'core/heading' ) ) {
			for ( $level = 1; $level <= 6; $level++ ) {
				$tags[] = 'h' . $level;
			}
		}
		if ( self::is_block_enabled( 'core/list-item' ) ) {
			$tags[] = 'li';
		}

		/**
		 * Filter the HTML tags editable in classic (non-block) content.
		 *
		 * @param string[] $tags Lowercase tag names.
		 */
		return apply_filters( 'frontpen_classic_tags', $tags );
	}

	/**
	 * Whether an element's inner HTML is safe to edit as plain inline text.
	 *
	 * Two families are rejected: nested block-level markup, which the
	 * classic-mode regex cannot bound reliably (e.g. a list item containing a
	 * sub-list), and media or form elements, which the inline sanitiser would
	 * strip on save — editing the text around an image must never delete it.
	 *
	 * @param string $html Inner HTML.
	 * @return bool
	 */
	public static function classic_inner_is_flat( $html ) {
		return ! preg_match(
			'/<(?:p|h[1-6]|li|ul|ol|div|table|thead|tbody|tfoot|tr|td|th|dl|dt|dd|figcaption'
			. '|blockquote|figure|pre|section|article|aside|form|iframe|script|style'
			. '|img|picture|video|audio|svg|canvas|object|embed|input|button|select|textarea)\b/i',
			(string) $html
		);
	}

	/**
	 * Whether an opening tag carries the frontpen-no-edit opt-out class.
	 *
	 * @param string $open_tag Full opening tag markup.
	 * @return bool
	 */
	public static function classic_opts_out( $open_tag ) {
		if ( ! preg_match( '/\bclass\s*=\s*("([^"]*)"|\'([^\']*)\')/i', (string) $open_tag, $m ) ) {
			return false;
		}
		$classes = preg_split( '/\s+/', isset( $m[3] ) ? $m[3] : $m[2] );
		return in_array( Frontpen_Locks::NO_EDIT_CLASS, (array) $classes, true );
	}

	/**
	 * Elements of one tag inside raw classic post content, in source order.
	 *
	 * Each candidate records the exact inner-HTML span so a save can splice
	 * new text into place without touching the opening tag or anything
	 * around it.
	 *
	 * @param string $content Raw post content (no blocks).
	 * @param string $tag     Tag name (p, h1..h6, li).
	 * @return array[] Arrays of { open, inner, offset, editable, norm }.
	 */
	public static function classic_candidates( $content, $tag ) {
		$candidates = array();
		$pattern    = '/(<' . $tag . '\b[^>]*>)(.*?)(<\/' . $tag . '\s*>)/is';

		if ( ! preg_match_all( $pattern, (string) $content, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			return $candidates;
		}

		foreach ( $matches as $m ) {
			$open  = $m[1][0];
			$inner = $m[2][0];
			$norm  = self::normalize_text( $inner );

			$candidates[] = array(
				'open'     => $open,
				'inner'    => $inner,
				'offset'   => $m[2][1],
				'norm'     => $norm,
				'editable' => '' !== $norm
					&& self::classic_inner_is_flat( $inner )
					&& ! self::classic_opts_out( $open ),
			);
		}

		return $candidates;
	}

	/**
	 * Whether raw classic content has at least one editable element.
	 *
	 * @param string $content Raw post content.
	 * @return bool
	 */
	public static function content_has_classic_candidates( $content ) {
		if ( has_blocks( (string) $content ) ) {
			return false;
		}
		foreach ( self::classic_tags() as $tag ) {
			foreach ( self::classic_candidates( $content, $tag ) as $candidate ) {
				if ( $candidate['editable'] ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Reduce inner text to the same form WordPress renders in the browser.
	 *
	 * The rendered page runs through wptexturize (curly quotes, em dashes,
	 * entities) so it never matches the raw stored markup character for
	 * character. Applying the same typography transformations before comparing
	 * preserves punctuation in the conflict check without false mismatches.
	 *
	 * @param string $html HTML string.
	 * @return string
	 */
	public static function normalize_text( $html ) {
		$text = wp_strip_all_tags( wptexturize( (string) $html ) );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = str_replace( "\xc2\xa0", ' ', $text );
		$text = preg_replace( '/\s+/', ' ', $text );
		return trim( (string) $text );
	}

	/**
	 * The inline HTML tags an editor is allowed to keep inside a block.
	 *
	 * Everything block-level is intentionally excluded so a paragraph stays a
	 * paragraph — no smuggling in scripts, iframes or nested markup.
	 *
	 * @return array<string,array>
	 */
	public static function allowed_inline_html() {
		$tags = array(
			'a'      => array(
				'href'   => true,
				'title'  => true,
				'rel'    => true,
				'target' => true,
			),
			'strong' => array(),
			'b'      => array(),
			'em'     => array(),
			'i'      => array(),
			'u'      => array(),
			's'      => array(),
			'del'    => array(),
			'ins'    => array(),
			'mark'   => array(),
			'sub'    => array(),
			'sup'    => array(),
			'code'   => array(),
			'kbd'    => array(),
			'br'     => array(),
			'span'   => array( 'class' => true ),
		);

		/**
		 * Filter the allowed inline tags used when sanitising an edit.
		 *
		 * @param array $tags wp_kses-style allowed tag array.
		 */
		return apply_filters( 'frontpen_allowed_inline_html', $tags );
	}

	/**
	 * Clean submitted inline content down to the allowed tag set.
	 *
	 * @param string $html Raw content from the browser.
	 * @return string Safe inline HTML.
	 */
	public static function sanitize_inline( $html ) {
		$html = (string) $html;

		// Normalise non-breaking spaces the browser injects while editing.
		$html = str_replace( "\xc2\xa0", ' ', $html );
		$html = trim( $html );

		return wp_kses( $html, self::allowed_inline_html() );
	}
}
