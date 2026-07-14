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
