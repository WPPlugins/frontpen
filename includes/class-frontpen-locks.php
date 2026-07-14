<?php
/**
 * Locking rules: whole-post locks, per-block locks and access checks.
 *
 * @package Frontpen
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Central authority for "is this allowed to be edited?".
 *
 * The same methods are consulted when rendering (to decide what to expose)
 * and when saving (to decide what to accept), so the UI can never be tricked
 * into persisting something the rules forbid.
 */
class Frontpen_Locks {

	const META_LOCK = '_frontpen_locked';

	/**
	 * CSS class an author can add to a block to opt it out of editing.
	 */
	const NO_EDIT_CLASS = 'frontpen-no-edit';

	/**
	 * Register the per-post lock meta box.
	 */
	public function init() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'save_post', array( $this, 'save_meta_box' ), 10, 2 );
	}

	/**
	 * Whether the current user is permitted to use the front-end editor at all.
	 *
	 * WordPress' own per-post capability check always applies. On top of it,
	 * per-user lists take precedence over the role allow-list: blocked wins,
	 * then explicitly allowed users, then roles. Administrators can never be
	 * blocked, mirroring the role list's rule.
	 *
	 * @param int $post_id Post being viewed.
	 * @return bool
	 */
	public static function user_can_edit( $post_id ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}

		$user     = wp_get_current_user();
		$login    = strtolower( $user->user_login );
		$is_admin = in_array( 'administrator', (array) $user->roles, true );

		$blocked = array_map( 'strtolower', (array) Frontpen_Settings::get( 'blocked_users' ) );
		if ( ! $is_admin && in_array( $login, $blocked, true ) ) {
			return false;
		}

		$allowed_users = array_map( 'strtolower', (array) Frontpen_Settings::get( 'allowed_users' ) );
		if ( in_array( $login, $allowed_users, true ) ) {
			return true;
		}

		$allowed = (array) Frontpen_Settings::get( 'allowed_roles' );
		$matches = array_intersect( $allowed, (array) $user->roles );

		return ! empty( $matches );
	}

	/**
	 * Whether an entire post is locked from front-end editing.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_post_locked( $post_id ) {
		return (bool) get_post_meta( $post_id, self::META_LOCK, true );
	}

	/**
	 * Whether a single parsed block opts out via the no-edit CSS class.
	 *
	 * @param array $block Parsed block (from parse_blocks()).
	 * @return bool
	 */
	public static function is_block_locked( $block ) {
		$class = isset( $block['attrs']['className'] ) ? $block['attrs']['className'] : '';
		if ( '' === $class ) {
			return false;
		}

		$classes = preg_split( '/\s+/', $class );
		return in_array( self::NO_EDIT_CLASS, (array) $classes, true );
	}

	/**
	 * Add the "Lock front-end editing" meta box to public post types.
	 */
	public function add_meta_box() {
		foreach ( get_post_types( array( 'public' => true ), 'names' ) as $post_type ) {
			if ( 'attachment' === $post_type ) {
				continue;
			}
			add_meta_box(
				'frontpen_lock',
				__( 'Front-End Editing', 'frontpen' ),
				array( $this, 'render_meta_box' ),
				$post_type,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render the lock checkbox.
	 *
	 * @param WP_Post $post Current post.
	 */
	public function render_meta_box( $post ) {
		wp_nonce_field( 'frontpen_lock_save', 'frontpen_lock_nonce' );
		$locked = self::is_post_locked( $post->ID );
		?>
		<label>
			<input type="checkbox" name="frontpen_locked" value="1" <?php checked( $locked ); ?> />
			<?php echo esc_html__( 'Lock this content from front-end editing', 'frontpen' ); ?>
		</label>
		<p class="description" style="margin-top:8px;">
			<?php echo esc_html__( 'Editors can still open this in the block editor as usual.', 'frontpen' ); ?>
		</p>
		<?php
	}

	/**
	 * Persist the lock checkbox.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function save_meta_box( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! isset( $_POST['frontpen_lock_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['frontpen_lock_nonce'] ) ), 'frontpen_lock_save' ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( ! empty( $_POST['frontpen_locked'] ) ) {
			update_post_meta( $post_id, self::META_LOCK, 1 );
		} else {
			delete_post_meta( $post_id, self::META_LOCK );
		}
	}
}
