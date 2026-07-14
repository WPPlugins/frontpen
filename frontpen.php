<?php
/**
 * Plugin Name:       Frontpen – Front-End Editor
 * Description:       Let your content team edit paragraphs, headings and lists directly on the live page. Click, type, save — block markup is preserved and every change is a native revision. No page builder, no build step.
 * Version:           1.1.2
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Gopal Bogati
 * Author URI:        https://profiles.wordpress.org/gopalbogati/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       frontpen
 * Domain Path:       /languages
 *
 * @package Frontpen
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FRONTPEN_VERSION', '1.1.2' );
define( 'FRONTPEN_FILE', __FILE__ );
define( 'FRONTPEN_PATH', plugin_dir_path( __FILE__ ) );
define( 'FRONTPEN_URL', plugin_dir_url( __FILE__ ) );

require_once FRONTPEN_PATH . 'includes/class-frontpen-helpers.php';
require_once FRONTPEN_PATH . 'includes/class-frontpen-settings.php';
require_once FRONTPEN_PATH . 'includes/class-frontpen-locks.php';
require_once FRONTPEN_PATH . 'includes/class-frontpen-frontend.php';
require_once FRONTPEN_PATH . 'includes/class-frontpen-rest.php';
require_once FRONTPEN_PATH . 'includes/class-frontpen-plugin.php';

/**
 * Boot the plugin once all plugins are loaded.
 */
function frontpen_bootstrap() {
	Frontpen_Plugin::instance();
}
add_action( 'plugins_loaded', 'frontpen_bootstrap' );

/**
 * Set sensible defaults on activation.
 */
function frontpen_activate() {
	Frontpen_Settings::install_defaults();
}
register_activation_hook( __FILE__, 'frontpen_activate' );
