<?php
/**
 * Plugin bootstrap: instantiate components and load translations.
 *
 * @package Frontpen
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Simple singleton that owns the component instances.
 */
class Frontpen_Plugin {

	/**
	 * Single instance.
	 *
	 * @var Frontpen_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get (and build) the instance.
	 *
	 * @return Frontpen_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Boot every component.
	 */
	private function __construct() {
		// Translations load automatically for WordPress.org-hosted plugins.
		add_filter( 'plugin_action_links_' . plugin_basename( FRONTPEN_FILE ), array( $this, 'action_links' ) );
		( new Frontpen_Settings() )->init();
		( new Frontpen_Locks() )->init();
		( new Frontpen_Frontend() )->init();
		( new Frontpen_REST() )->init();
	}

	/**
	 * Add a direct settings shortcut on the Plugins screen.
	 *
	 * @param array $links Existing plugin action links.
	 * @return array
	 */
	public function action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'options-general.php?page=frontpen' ) ),
			esc_html__( 'Settings', 'frontpen' )
		);

		array_unshift( $links, $settings_link );
		return $links;
	}
}
