<?php
/**
 * Front-end integration: mark editable blocks and load the editor assets.
 *
 * @package Frontpen
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds editing hooks to the live page for permitted users only.
 *
 * Indexing strategy
 * -----------------
 * Blocks are numbered by their post-order position among the *enabled* block
 * types (children before their parent — the exact order WordPress fires the
 * `render_block` filter). The REST layer reproduces the identical walk over
 * parse_blocks(), so an index on the page always resolves to the same source
 * block on the server, even for blocks nested inside groups or columns.
 *
 * Classic (non-block) content instead matches each rendered element back to
 * the identical element in the stored post_content by tag and normalised
 * text, and stamps that source position on the element. Elements the server
 * cannot verifiably locate in the stored content (theme or shortcode output,
 * nested lists) are simply not made editable.
 */
class Frontpen_Frontend {

	/**
	 * Post currently being rendered as the main singular query, or 0.
	 *
	 * @var int
	 */
	private $post_id = 0;

	/**
	 * Whether we are inside the main post's the_content pass.
	 *
	 * @var bool
	 */
	private $active = false;

	/**
	 * Post-order counter of enabled blocks for the current pass.
	 *
	 * @var int
	 */
	private $counter = 0;

	/**
	 * Whether to show the standard-editor fallback when no blocks are editable.
	 *
	 * @var bool
	 */
	private $show_fallback = false;

	/**
	 * Whether the target post is classic (non-block) content with editable text.
	 *
	 * @var bool
	 */
	private $classic = false;

	/**
	 * Wire up the hooks.
	 */
	public function init() {
		add_action( 'wp', array( $this, 'resolve_target' ) );
		add_filter( 'render_block', array( $this, 'annotate_block' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Decide, once per request, whether this page is an editable singular post.
	 */
	public function resolve_target() {
		if ( is_admin() || ! is_singular() ) {
			return;
		}

		$post_id = get_queried_object_id();
		if ( ! $post_id || Frontpen_Locks::is_post_locked( $post_id ) ) {
			return;
		}

		if ( Frontpen_Locks::user_can_edit( $post_id ) ) {
			$post_type = get_post_type( $post_id );
			$show_fallback = in_array( $post_type, array( 'post', 'page' ), true );

			/**
			 * Whether normal posts/pages without supported blocks show an editor link.
			 *
			 * Custom post types default to no fallback because their visible content
			 * commonly comes from custom fields or templates rather than post_content.
			 *
			 * @param bool $show_fallback Whether to show the fallback.
			 * @param int  $post_id       Current post ID.
			 */
			$this->show_fallback = (bool) apply_filters( 'frontpen_show_editor_fallback', $show_fallback, $post_id );

			$post = get_post( $post_id );

			$this->classic = $post
				&& ! has_blocks( $post->post_content )
				&& Frontpen_Helpers::content_has_classic_candidates( $post->post_content );

			if ( ! $this->show_fallback
				&& ! $this->classic
				&& ( ! $post || ! Frontpen_Helpers::content_has_enabled_blocks( $post->post_content ) ) ) {
				return;
			}

			$this->post_id = $post_id;

			// Scope the render_block annotation to this post's own content only.
			add_filter( 'the_content', array( $this, 'scope_open' ), 0 );
			add_filter( 'the_content', array( $this, 'scope_close' ), 11 );

			if ( $this->classic ) {
				// After wpautop (10) and do_shortcode (11) so the final markup is seen.
				add_filter( 'the_content', array( $this, 'annotate_classic' ), 12 );
			}
		}
	}

	/**
	 * Begin annotating: only for the main post's content.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function scope_open( $content ) {
		if ( (int) get_the_ID() === $this->post_id ) {
			$this->active  = true;
			$this->counter = 0;
		}
		return $content;
	}

	/**
	 * Stop annotating once the post content has rendered.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function scope_close( $content ) {
		$this->active = false;
		return $content;
	}

	/**
	 * Annotate classic (non-block) content: mark each rendered element that
	 * can be verifiably matched to an element in the stored post_content.
	 *
	 * Identical texts are claimed in source order via a per-tag pointer, so
	 * two paragraphs with the same wording still map to distinct elements.
	 *
	 * @param string $content Rendered post content.
	 * @return string
	 */
	public function annotate_classic( $content ) {
		if ( ! $this->classic || (int) get_the_ID() !== $this->post_id ) {
			return $content;
		}

		$post = get_post( $this->post_id );
		$tags = Frontpen_Helpers::classic_tags();
		if ( ! $post || ! $tags ) {
			return $content;
		}

		$candidates = array();
		$pointer    = array();
		foreach ( $tags as $tag ) {
			$candidates[ $tag ] = Frontpen_Helpers::classic_candidates( $post->post_content, $tag );
			$pointer[ $tag ]    = 0;
		}

		$index   = 0;
		$pattern = '/(<(' . implode( '|', array_map( 'preg_quote', $tags ) ) . ')\b[^>]*>)(.*?)(<\/\2\s*>)/is';

		// Named so containers can recurse: a rejected wrapper (e.g. an <li>
		// holding a <p>) must still have its inner elements annotated.
		$annotate = null;
		$annotate = function ( $html ) use ( &$annotate, &$candidates, &$pointer, &$index, $pattern ) {
			return preg_replace_callback(
				$pattern,
				function ( $m ) use ( &$annotate, &$candidates, &$pointer, &$index ) {
					$open  = $m[1];
					$tag   = strtolower( $m[2] );
					$inner = $m[3];

					if ( false !== strpos( $open, 'data-frontpen-' ) ) {
						return $m[0];
					}

					// Opting out a container locks its whole subtree.
					if ( Frontpen_Helpers::classic_opts_out( $open ) ) {
						return $m[0];
					}

					// Containers aren't editable themselves, but their nested
					// text elements are — descend instead of skipping them.
					if ( ! Frontpen_Helpers::classic_inner_is_flat( $inner ) ) {
						return $open . $annotate( $inner ) . $m[4];
					}

					$norm = Frontpen_Helpers::normalize_text( $inner );
					if ( '' === $norm ) {
						return $m[0];
					}

					$source = -1;
					$total  = count( $candidates[ $tag ] );
					for ( $k = $pointer[ $tag ]; $k < $total; $k++ ) {
						if ( $candidates[ $tag ][ $k ]['editable'] && $candidates[ $tag ][ $k ]['norm'] === $norm ) {
							$source          = $k;
							$pointer[ $tag ] = $k + 1;
							break;
						}
					}

					if ( $source < 0 ) {
						return $m[0];
					}

					$attrs = sprintf(
						' data-frontpen-editable="1" data-frontpen-mode="classic" data-frontpen-index="%d" data-frontpen-source="%d" data-frontpen-tag="%s" data-frontpen-block="frontpen/classic" data-frontpen-locked="0" data-frontpen-hash="%s"',
						$index++,
						$source,
						esc_attr( $tag ),
						esc_attr( hash( 'sha256', $candidates[ $tag ][ $source ]['inner'] ) )
					);

					return substr( $open, 0, -1 ) . $attrs . '>' . $inner . $m[4];
				},
				$html
			);
		};

		return $annotate( $content );
	}

	/**
	 * Inject data attributes into each enabled block as it renders.
	 *
	 * @param string $html  Rendered block HTML.
	 * @param array  $block Parsed block.
	 * @return string
	 */
	public function annotate_block( $html, $block ) {
		if ( ! $this->active || empty( $block['blockName'] ) ) {
			return $html;
		}

		if ( ! Frontpen_Helpers::is_block_enabled( $block['blockName'] ) ) {
			return $html;
		}

		$index = $this->counter;
		$this->counter++;

		$tag = self::block_tag( $block );
		if ( ! $tag ) {
			return $html;
		}

		$locked = Frontpen_Locks::is_block_locked( $block ) || ! empty( $block['innerBlocks'] );

		// WordPress' HTML API is resilient to attribute order and unusual spacing.
		$processor = new WP_HTML_Tag_Processor( $html );
		if ( ! $processor->next_tag( array( 'tag_name' => $tag ) ) ) {
			return $html;
		}

		$processor->set_attribute( 'data-frontpen-editable', '1' );
		$processor->set_attribute( 'data-frontpen-index', (string) $index );
		$processor->set_attribute( 'data-frontpen-hash', hash( 'sha256', $block['innerHTML'] ) );
		$processor->set_attribute( 'data-frontpen-block', $block['blockName'] );
		$processor->set_attribute( 'data-frontpen-tag', $tag );
		$processor->set_attribute( 'data-frontpen-locked', $locked ? '1' : '0' );

		return $processor->get_updated_html();
	}

	/**
	 * Resolve the HTML tag that carries a block's editable text.
	 *
	 * @param array $block Parsed block.
	 * @return string Tag name, or '' if unknown.
	 */
	public static function block_tag( $block ) {
		switch ( $block['blockName'] ) {
			case 'core/paragraph':
				return 'p';
			case 'core/list-item':
				return 'li';
			case 'core/heading':
				$level = isset( $block['attrs']['level'] ) ? (int) $block['attrs']['level'] : 2;
				$level = min( 6, max( 1, $level ) );
				return 'h' . $level;
		}
		return '';
	}

	/**
	 * Enqueue the editor script and styles for permitted users.
	 */
	public function enqueue() {
		if ( ! $this->post_id ) {
			return;
		}

		wp_enqueue_style(
			'frontpen-editor',
			FRONTPEN_URL . 'assets/css/frontpen-editor.css',
			array(),
			FRONTPEN_VERSION
		);

		wp_enqueue_script(
			'frontpen-links',
			FRONTPEN_URL . 'assets/js/frontpen-links.js',
			array( 'wp-api-fetch' ),
			FRONTPEN_VERSION,
			array( 'in_footer' => true, 'strategy' => 'defer' )
		);

		wp_enqueue_script(
			'frontpen-editor',
			FRONTPEN_URL . 'assets/js/frontpen-editor.js',
			array( 'wp-api-fetch', 'frontpen-links' ),
			FRONTPEN_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_localize_script(
			'frontpen-editor',
			'FRONTPEN_CONFIG',
			array(
				'restUrl'       => esc_url_raw( rest_url( 'frontpen/v1' ) ),
				'nonce'         => wp_create_nonce( 'wp_rest' ),
				'postId'        => $this->post_id,
				'editUrl'       => esc_url_raw( get_edit_post_link( $this->post_id, 'raw' ) ),
				'showFallback'  => $this->show_fallback,
				'autosave'      => (int) Frontpen_Settings::get( 'autosave' ),
				'autosaveDelay' => (int) Frontpen_Settings::get( 'autosave_delay' ),
				'hasAI'=>function_exists('wp_ai_client_prompt'),
                'i18n'          => array(
                    'review'=>__('Review text','frontpen'),
                    'dismiss'=>__('Close','frontpen'),
                    'before'=>__('At start of session','frontpen'),
                    'current'=>__('Current text','frontpen'),
                    'noLinks'=>__('No local links or sample too long.','frontpen'),
                    'checkLocal'=>__('Check local post links','frontpen'),
                    'grammar'=>__('Suggest corrections','frontpen'),
                    'suggest'=>__('Suggest links','frontpen'),
                    'language'=>__('Target language','frontpen'),
                    'translate'=>__('Translate','frontpen'),
                    'aiNotice'=>__('AI actions send up to 4,000 characters to your configured provider. Link suggestions also send up to 40 public titles. Fees may apply. Copy edits manually after review.','frontpen'),
					'link'          => __( 'Insert/edit link', 'frontpen' ),
					'selectLinkText'=> __( 'Select the words to link, or click an existing link.', 'frontpen' ),
					'linkSelection' => __( 'Select text within one region without crossing an existing link.', 'frontpen' ),
					'linkHelp'      => __( 'Use descriptive link text so readers know where the link leads.', 'frontpen' ),
					'linkUrl'       => __( 'Link URL', 'frontpen' ),
					'linkSearch'    => __( 'Or search published posts and pages', 'frontpen' ),
					'linkNewTab'    => __( 'Open in a new tab', 'frontpen' ),
					'linkSponsored' => __( 'Sponsored or paid link', 'frontpen' ),
					'linkNofollow'  => __( 'Mark as nofollow', 'frontpen' ),
					'linkChanged'   => __( 'The text changed while this dialog was open. Cancel and select it again.', 'frontpen' ),
					'applyLink'     => __( 'Apply link', 'frontpen' ),
					'removeLink'    => __( 'Remove link', 'frontpen' ),
					'cancel'        => __( 'Cancel', 'frontpen' ),
					'invalidLink'   => __( 'Enter an http(s), mailto, tel, relative, or #anchor URL.', 'frontpen' ),
					'searching'     => __( 'Searching…', 'frontpen' ),
					'chooseLink'    => __( 'Choose a page to use its URL.', 'frontpen' ),
					'noLinkResults' => __( 'No matching published posts or pages.', 'frontpen' ),
					'searchFailed'  => __( 'Search is unavailable. You can paste the URL above.', 'frontpen' ),
					'save'         => __( 'Save changes', 'frontpen' ),
					'editableText' => __( 'Editable text', 'frontpen' ),
					'edit'         => __( 'Edit page', 'frontpen' ),
					'openEditor'   => __( 'Open editor', 'frontpen' ),
					'noBlocks'     => __( 'No inline-editable text blocks were found on this page.', 'frontpen' ),
					/* translators: %d: number of editable text regions. */
					'regions'      => __( '%d text regions editable — click any text to edit.', 'frontpen' ),
					'done'         => __( 'Done', 'frontpen' ),
					'saving'       => __( 'Saving…', 'frontpen' ),
					'saved'        => __( 'Saved', 'frontpen' ),
					'saveFailed'   => __( 'Save failed. Your changes are still here. Use Save changes to retry.', 'frontpen' ),
					'conflict'     => __( 'This content changed on the server. Copy your unsaved text before reloading.', 'frontpen' ),
					'locked'       => __( 'Locked', 'frontpen' ),
					'undo'         => __( 'Undo last save', 'frontpen' ),
					'unsaved'      => __( 'You have unsaved changes.', 'frontpen' ),
					'revertOk'     => __( 'Reverted. Reloading…', 'frontpen' ),
					'nothingToUndo' => __( 'Nothing to undo yet.', 'frontpen' ),
				),
			)
		);
	}
}
