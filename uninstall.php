<?php
/**
 * Uninstall cleanup: remove the plugin's option and per-post lock meta.
 *
 * @package Frontpen
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'frontpen_settings' );
delete_post_meta_by_key( '_frontpen_locked' );
