<?php
/**
 * Settings storage and the Settings > Frontpen admin screen.
 *
 * @package Frontpen
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns the single option row and renders the options page.
 */
class Frontpen_Settings {

	const OPTION = 'frontpen_settings';

	/**
	 * Default settings shape.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled_blocks'   => array( 'core/paragraph', 'core/heading', 'core/list-item' ),
			'allowed_roles'    => array( 'administrator', 'editor' ),
			'allowed_users'    => array(),
			'blocked_users'    => array(),
			'autosave'         => 1,
			'autosave_delay'   => 1500,
		);
	}

	/**
	 * Write defaults on activation without clobbering an existing config.
	 */
	public static function install_defaults() {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, self::defaults() );
		}
	}

	/**
	 * Full settings array, merged over defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$stored = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
	}

	/**
	 * Read a single setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Hook the admin screen and Settings API registration.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register' ) );
	}

	/**
	 * Add the options page under Settings.
	 */
	public function add_menu() {
		add_options_page(
			__( 'Frontpen', 'frontpen' ),
			__( 'Front-End Editor', 'frontpen' ),
			'manage_options',
			'frontpen',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the setting with a strict sanitisation callback.
	 */
	public function register() {
		register_setting(
			'frontpen_settings_group',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Validate and normalise everything coming from the options form.
	 *
	 * @param mixed $input Raw $_POST value.
	 * @return array
	 */
	public function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$clean    = array();

		$supported = array_keys( Frontpen_Helpers::supported_blocks() );
		$blocks    = isset( $input['enabled_blocks'] ) ? (array) $input['enabled_blocks'] : array();
		$clean['enabled_blocks'] = array_values( array_intersect( $supported, array_map( 'sanitize_text_field', $blocks ) ) );

		$all_roles = array_keys( wp_roles()->roles );
		$roles     = isset( $input['allowed_roles'] ) ? (array) $input['allowed_roles'] : array();
		$clean['allowed_roles'] = array_values( array_intersect( $all_roles, array_map( 'sanitize_key', $roles ) ) );

		// Administrators can never be locked out of the editor.
		if ( ! in_array( 'administrator', $clean['allowed_roles'], true ) ) {
			$clean['allowed_roles'][] = 'administrator';
		}

		// Per-user lists: comma- or newline-separated usernames.
		foreach ( array( 'allowed_users', 'blocked_users' ) as $key ) {
			$raw   = isset( $input[ $key ] ) ? $input[ $key ] : '';
			$names = is_array( $raw ) ? $raw : preg_split( '/[,\n]+/', (string) $raw );
			$clean[ $key ] = array_values( array_unique( array_filter(
				array_map( 'sanitize_user', array_map( 'trim', (array) $names ) )
			) ) );
		}

		$clean['autosave']       = empty( $input['autosave'] ) ? 0 : 1;
		$clean['autosave_delay'] = isset( $input['autosave_delay'] )
			? min( 10000, max( 500, absint( $input['autosave_delay'] ) ) )
			: $defaults['autosave_delay'];

		return $clean;
	}

	/**
	 * Render the options page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings  = self::all();
		$supported = Frontpen_Helpers::supported_blocks();
		$roles     = wp_roles()->roles;
		$labels    = array(
			'core/paragraph' => __( 'Paragraphs', 'frontpen' ),
			'core/heading'   => __( 'Headings', 'frontpen' ),
			'core/list-item' => __( 'List items', 'frontpen' ),
		);
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Frontpen', 'frontpen' ); ?></h1>
			<h2><?php echo esc_html__( 'Start editing in three steps', 'frontpen' ); ?></h2>
			<ol>
				<li><?php echo esc_html__( 'While logged in, visit a post or page you can edit.', 'frontpen' ); ?></li>
				<li><?php echo esc_html__( 'Click Edit page, then click an outlined text region and type.', 'frontpen' ); ?></li>
				<li><?php echo esc_html__( 'Click Save changes, or Done to save and finish. Wait for Saved before leaving.', 'frontpen' ); ?></li>
			</ol>
			<p><?php echo esc_html__( 'To add a link, select words and click Insert/edit link, or press Ctrl/Cmd+K. Search published posts and pages or paste a URL. Click an existing link in edit mode to update or remove it.', 'frontpen' ); ?></p>
			<p><?php echo esc_html__( 'Changes to published pages go live immediately. Frontpen edits supported post content; page-builder fields and theme text may require the standard WordPress editor.', 'frontpen' ); ?></p>
			<p><?php echo esc_html__( 'Choose which blocks and which roles can edit content directly on the live site.', 'frontpen' ); ?></p>

			<form method="post" action="options.php">
				<?php settings_fields( 'frontpen_settings_group' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php echo esc_html__( 'Editable blocks', 'frontpen' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( $supported as $name => $tag ) : ?>
									<label style="display:block;margin-bottom:6px;">
										<input type="checkbox"
											name="<?php echo esc_attr( self::OPTION ); ?>[enabled_blocks][]"
											value="<?php echo esc_attr( $name ); ?>"
											<?php checked( in_array( $name, (array) $settings['enabled_blocks'], true ) ); ?> />
									<?php echo esc_html( isset( $labels[ $name ] ) ? $labels[ $name ] : $name ); ?>
									</label>
								<?php endforeach; ?>
							</fieldset>
							<p class="description"><?php echo esc_html__( 'Only text blocks are supported, so structure and layout stay intact.', 'frontpen' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( 'Roles that may edit', 'frontpen' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( $roles as $slug => $role ) : ?>
									<label style="display:block;margin-bottom:6px;">
										<input type="checkbox"
											name="<?php echo esc_attr( self::OPTION ); ?>[allowed_roles][]"
											value="<?php echo esc_attr( $slug ); ?>"
											<?php checked( in_array( $slug, (array) $settings['allowed_roles'], true ) ); ?>
											<?php disabled( 'administrator', $slug ); ?> />
										<?php echo esc_html( translate_user_role( $role['name'] ) ); ?>
									</label>
								<?php endforeach; ?>
							</fieldset>
							<p class="description"><?php echo esc_html__( 'A user still needs the standard capability to edit the specific post. Administrators are always allowed.', 'frontpen' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( 'Per-user access', 'frontpen' ); ?></th>
						<td>
							<p>
								<label>
									<?php echo esc_html__( 'Always allow these users:', 'frontpen' ); ?><br />
									<input type="text" class="regular-text"
										name="<?php echo esc_attr( self::OPTION ); ?>[allowed_users]"
										value="<?php echo esc_attr( implode( ', ', (array) $settings['allowed_users'] ) ); ?>"
										placeholder="<?php echo esc_attr__( 'username1, username2', 'frontpen' ); ?>" />
								</label>
							</p>
							<p style="margin-top:8px;">
								<label>
									<?php echo esc_html__( 'Never allow these users:', 'frontpen' ); ?><br />
									<input type="text" class="regular-text"
										name="<?php echo esc_attr( self::OPTION ); ?>[blocked_users]"
										value="<?php echo esc_attr( implode( ', ', (array) $settings['blocked_users'] ) ); ?>"
										placeholder="<?php echo esc_attr__( 'username3', 'frontpen' ); ?>" />
								</label>
							</p>
							<p class="description"><?php echo esc_html__( 'Comma-separated usernames. Blocked wins over allowed; allowed users may edit even if their role is not ticked above. Standard per-post permissions still apply, and administrators can never be blocked.', 'frontpen' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( 'Autosave', 'frontpen' ); ?></th>
						<td>
							<label>
								<input type="checkbox"
									name="<?php echo esc_attr( self::OPTION ); ?>[autosave]"
									value="1"
									<?php checked( ! empty( $settings['autosave'] ) ); ?> />
								<?php echo esc_html__( 'Save automatically a moment after the editor stops typing', 'frontpen' ); ?>
							</label>
							<p class="description"><?php echo esc_html__( 'When disabled, changes are saved only with Save changes, Ctrl/Cmd+S, or Done. Clicking away from text does not save it.', 'frontpen' ); ?></p>
							<p style="margin-top:8px;">
								<label>
									<?php echo esc_html__( 'Delay (ms):', 'frontpen' ); ?>
									<input type="number" min="500" max="10000" step="100"
										name="<?php echo esc_attr( self::OPTION ); ?>[autosave_delay]"
										value="<?php echo esc_attr( $settings['autosave_delay'] ); ?>" />
								</label>
							</p>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
