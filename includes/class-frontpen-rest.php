<?php
/**
 * REST endpoints for saving an inline edit and undoing the last save.
 *
 * @package Frontpen
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Server-side authority for persisting edits.
 *
 * Nothing the browser sends is trusted: capabilities, locks, block type and
 * the block's current text are all re-checked here before a single character
 * is written back to post_content.
 */
class Frontpen_REST {

	const NS = 'frontpen/v1';

	/**
	 * Register routes.
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Route definitions.
	 */
	public function register_routes() {
		register_rest_route(
			self::NS,
			'/save',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'args'                => array(
					'post_id'    => array( 'required' => true, 'type' => 'integer', 'minimum' => 1 ),
					'index'      => array( 'required' => true, 'type' => 'integer', 'minimum' => 0 ),
					'block_name' => array( 'required' => true, 'type' => 'string' ),
					'original'   => array( 'required' => false, 'type' => 'string' ),
					'source_hash'=> array( 'required' => false, 'type' => 'string', 'default' => '' ),
					'content'    => array( 'required' => true, 'type' => 'string' ),
					'mode'       => array( 'required' => false, 'type' => 'string', 'enum' => array( 'block', 'classic' ), 'default' => 'block' ),
					'tag'        => array( 'required' => false, 'type' => 'string' ),
					'source'     => array( 'required' => false, 'type' => 'integer', 'minimum' => 0 ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/revert',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'revert' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'args'                => array(
					'post_id' => array( 'required' => true, 'type' => 'integer', 'minimum' => 1 ),
				),
			)
		);
	}

	/**
	 * Permission gate shared by both routes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function can_edit_post( WP_REST_Request $request ) {
		$post_id = absint( $request->get_param( 'post_id' ) );
		if ( ! $post_id || ! Frontpen_Locks::user_can_edit( $post_id ) ) {
			return new WP_Error(
				'frontpen_forbidden',
				__( 'You are not allowed to edit this content.', 'frontpen' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		if ( Frontpen_Locks::is_post_locked( $post_id ) ) {
			return new WP_Error(
				'frontpen_locked',
				__( 'This content is locked.', 'frontpen' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Persist a single block edit.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save( WP_REST_Request $request ) {
		$post_id    = absint( $request->get_param( 'post_id' ) );
		$index      = (int) $request->get_param( 'index' );
		$block_name = sanitize_text_field( $request->get_param( 'block_name' ) );
		$original   = (string) $request->get_param( 'original' );
		$content    = Frontpen_Helpers::sanitize_inline( $request->get_param( 'content' ) );

		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'frontpen_no_post', __( 'Post not found.', 'frontpen' ), array( 'status' => 404 ) );
		}

		if ( Frontpen_Locks::is_post_locked( $post_id ) ) {
			return new WP_Error( 'frontpen_locked', __( 'This content is locked.', 'frontpen' ), array( 'status' => 403 ) );
		}

		if ( 'classic' === $request->get_param( 'mode' ) ) {
			return $this->save_classic( $post, $request, $original, $content );
		}

		$blocks  = parse_blocks( $post->post_content );
		$counter = 0;
		$target  = null;

		// Post-order walk over enabled blocks — mirrors the front-end numbering.
		$this->walk( $blocks, $index, $counter, $target );

		if ( null === $target ) {
			return new WP_Error( 'frontpen_not_found', __( 'The edited block could not be located.', 'frontpen' ), array( 'status' => 409 ) );
		}

		$block =& $target['block'];
		$source_hash = (string) $request->get_param( 'source_hash' );
		if ( '' !== $source_hash && ! hash_equals( hash( 'sha256', $block['innerHTML'] ), $source_hash ) ) {
			return new WP_Error( 'frontpen_conflict', __( 'This content changed on the server. Please reload.', 'frontpen' ), array( 'status' => 409 ) );
		}

		if ( $block['blockName'] !== $block_name
			|| Frontpen_Locks::is_block_locked( $block )
			|| ! empty( $block['innerBlocks'] ) ) {
			return new WP_Error( 'frontpen_conflict', __( 'This content changed on the server. Please reload.', 'frontpen' ), array( 'status' => 409 ) );
		}

		$tag = Frontpen_Frontend::block_tag( $block );
		if ( ! $tag ) {
			return new WP_Error( 'frontpen_conflict', __( 'Unsupported block.', 'frontpen' ), array( 'status' => 409 ) );
		}

		// Optimistic-concurrency guard: the text on the page must still match
		// what is stored, otherwise we would overwrite someone else's change.
		if ( '' !== $original ) {
			$stored_inner = $this->extract_inner( $block['innerHTML'], $tag );
			if ( Frontpen_Helpers::normalize_text( $stored_inner ) !== Frontpen_Helpers::normalize_text( $original ) ) {
				return new WP_Error( 'frontpen_conflict', __( 'This content changed on the server. Please reload.', 'frontpen' ), array( 'status' => 409 ) );
			}
		}

		$new_html = $this->replace_inner( $block['innerHTML'], $content, $tag );
		if ( null === $new_html ) {
			return new WP_Error( 'frontpen_conflict', __( 'Could not update the block markup.', 'frontpen' ), array( 'status' => 409 ) );
		}

		// Keep the block array consistent so serialize_blocks() emits clean markup.
		$block['innerHTML'] = $new_html;
		if ( is_array( $block['innerContent'] ) ) {
			foreach ( $block['innerContent'] as $i => $chunk ) {
				if ( is_string( $chunk ) ) {
					$block['innerContent'][ $i ] = $new_html;
					break;
				}
			}
		} else {
			$block['innerContent'] = array( $new_html );
		}

		$serialized = serialize_blocks( $blocks );

		$result = wp_update_post(
			array(
				'ID'           => $post_id,
				// wp_update_post unslashes internally, so slash first.
				'post_content' => wp_slash( $serialized ),
			),
			true
		);

		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'frontpen_save_failed', $result->get_error_message(), array( 'status' => 500 ) );
		}

		return new WP_REST_Response(
			array(
				'saved'   => true,
				'index'   => $index,
				'content' => $content,
				'source_hash' => hash( 'sha256', $new_html ),
			),
			200
		);
	}

	/**
	 * Persist an edit to classic (non-block) content.
	 *
	 * The element is addressed by its tag and source position among that
	 * tag's elements in the stored content — the same enumeration the
	 * front end used when annotating — and the stored text must still match
	 * what the editor started from before anything is written.
	 *
	 * @param WP_Post         $post     Target post.
	 * @param WP_REST_Request $request  Request.
	 * @param string          $original Inner HTML the edit started from.
	 * @param string          $content  Sanitised replacement inner HTML.
	 * @return WP_REST_Response|WP_Error
	 */
	private function save_classic( $post, WP_REST_Request $request, $original, $content ) {
		$tag    = strtolower( sanitize_key( $request->get_param( 'tag' ) ) );
		$source = (int) $request->get_param( 'source' );

		if ( has_blocks( $post->post_content )
			|| ! in_array( $tag, Frontpen_Helpers::classic_tags(), true ) ) {
			return new WP_Error( 'frontpen_conflict', __( 'This content changed on the server. Please reload.', 'frontpen' ), array( 'status' => 409 ) );
		}

		$candidates = Frontpen_Helpers::classic_candidates( $post->post_content, $tag );

		if ( ! isset( $candidates[ $source ] ) || ! $candidates[ $source ]['editable'] ) {
			return new WP_Error( 'frontpen_not_found', __( 'The edited block could not be located.', 'frontpen' ), array( 'status' => 409 ) );
		}

		$candidate = $candidates[ $source ];
		$source_hash = (string) $request->get_param( 'source_hash' );
		if ( '' !== $source_hash && ! hash_equals( hash( 'sha256', $candidate['inner'] ), $source_hash ) ) {
			return new WP_Error( 'frontpen_conflict', __( 'This content changed on the server. Please reload.', 'frontpen' ), array( 'status' => 409 ) );
		}

		// Optimistic-concurrency guard, same contract as block saves. Classic
		// saves always require it: without a match we cannot prove the source
		// element still holds the text the editor started from.
		if ( '' === $original
			|| $candidate['norm'] !== Frontpen_Helpers::normalize_text( $original ) ) {
			return new WP_Error( 'frontpen_conflict', __( 'This content changed on the server. Please reload.', 'frontpen' ), array( 'status' => 409 ) );
		}

		$updated = substr_replace(
			$post->post_content,
			$content,
			$candidate['offset'],
			strlen( $candidate['inner'] )
		);

		$result = wp_update_post(
			array(
				'ID'           => $post->ID,
				// wp_update_post unslashes internally, so slash first.
				'post_content' => wp_slash( $updated ),
			),
			true
		);

		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'frontpen_save_failed', $result->get_error_message(), array( 'status' => 500 ) );
		}

		return new WP_REST_Response(
			array(
				'saved'   => true,
				'index'   => (int) $request->get_param( 'index' ),
				'content' => $content,
				'source_hash' => hash( 'sha256', $content ),
			),
			200
		);
	}

	/**
	 * Restore the most recent revision, undoing the last saved edit.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function revert( WP_REST_Request $request ) {
		$post_id = absint( $request->get_param( 'post_id' ) );

		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'frontpen_no_post', __( 'Post not found.', 'frontpen' ), array( 'status' => 404 ) );
		}

		// WordPress stores a snapshot of the *current* content as the newest
		// revision, so "undo" means the newest revision whose content differs.
		$revision = null;
		foreach ( wp_get_post_revisions( $post_id, array( 'numberposts' => 5 ) ) as $candidate ) {
			if ( $candidate->post_content !== $post->post_content ) {
				$revision = $candidate;
				break;
			}
		}

		if ( ! $revision ) {
			return new WP_Error( 'frontpen_no_revision', __( 'There is nothing to undo yet.', 'frontpen' ), array( 'status' => 404 ) );
		}

		$restored = wp_restore_post_revision( $revision->ID );

		if ( ! $restored ) {
			return new WP_Error( 'frontpen_revert_failed', __( 'Could not undo the last change.', 'frontpen' ), array( 'status' => 500 ) );
		}

		return new WP_REST_Response( array( 'reverted' => true ), 200 );
	}

	/**
	 * Post-order walk that locates the Nth enabled block.
	 *
	 * @param array $blocks   Blocks to walk (by reference).
	 * @param int   $index    Target index.
	 * @param int   $counter  Running counter (by reference).
	 * @param array $target   Set to array( 'block' => &$block ) when found.
	 * @return bool True once found.
	 */
	private function walk( array &$blocks, $index, &$counter, &$target ) {
		foreach ( $blocks as &$block ) {
			if ( ! empty( $block['innerBlocks'] ) ) {
				if ( $this->walk( $block['innerBlocks'], $index, $counter, $target ) ) {
					return true;
				}
			}

			if ( ! empty( $block['blockName'] ) && Frontpen_Helpers::is_block_enabled( $block['blockName'] ) ) {
				if ( $counter === $index ) {
					$target = array( 'block' => &$block );
					return true;
				}
				$counter++;
			}
		}
		return false;
	}

	/**
	 * Return the inner HTML of a single-element block wrapper.
	 *
	 * @param string $html Block innerHTML.
	 * @param string $tag  Expected outer tag.
	 * @return string
	 */
	private function extract_inner( $html, $tag ) {
		if ( preg_match( '/<' . $tag . '\b[^>]*>(.*)<\/' . $tag . '>/is', $html, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Replace the inner HTML of a single-element block wrapper, preserving the
	 * opening tag and all of its attributes.
	 *
	 * @param string $html    Block innerHTML.
	 * @param string $content New inner HTML (already sanitised).
	 * @param string $tag     Expected outer tag.
	 * @return string|null Updated markup, or null if the wrapper wasn't found.
	 */
	private function replace_inner( $html, $content, $tag ) {
		$pattern = '/(<' . $tag . '\b[^>]*>)(.*)(<\/' . $tag . '>)/is';
		if ( ! preg_match( $pattern, $html ) ) {
			return null;
		}
		return preg_replace_callback(
			$pattern,
			static function ( $m ) use ( $content ) {
				return $m[1] . $content . $m[3];
			},
			$html,
			1
		);
	}
}
