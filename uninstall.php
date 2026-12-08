<?php
/**
 * Remove plugin data when the plugin is deleted.
 *
 * @package PreloadImages
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'preload_images_option_name' );
delete_option( 'preload_images_version' );
delete_post_meta_by_key( 'preload_image_urls' );
