<?php
/**
 * Plugin Name: TADL Object Cache Drop-In
 * Description: Loads the managed TADL Object Cache implementation.
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wp_cache_init' ) ) {
	$tadl_object_cache_plugins = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins';
	$tadl_object_cache_bootstrap = $tadl_object_cache_plugins . '/tadl-object-cache/includes/bootstrap.php';
	if ( is_readable( $tadl_object_cache_bootstrap ) ) {
		require_once $tadl_object_cache_bootstrap;
	}
	unset( $tadl_object_cache_plugins, $tadl_object_cache_bootstrap );
}
