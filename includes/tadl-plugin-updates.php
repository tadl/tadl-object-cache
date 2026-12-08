<?php
/**
 * Copy into the plugin's includes directory during onboarding.
 * Register from its main file with ( require __DIR__ . '/includes/tadl-plugin-updates.php' )( __FILE__ );
 * Returning a closure lets several bundled copies coexist on the same WordPress site.
 */

defined( 'ABSPATH' ) || exit;

return static function ( $main_file ) {
	$plugin_file = plugin_basename( $main_file );
	$slug        = basename( $main_file, '.php' );
	$host        = 'https://wordpress.tools.tadl.org';
	$plugin_url  = $host . '/plugins/' . $slug;

	$fetch = static function () use ( $host, $slug, $plugin_url ) {
		static $cached = null;

		if ( null !== $cached ) {
			return $cached;
		}
		$cached = false;
		$result = wp_safe_remote_get(
			$host . '/updates/' . $slug . '.json',
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 32768,
			)
		);
		if ( is_wp_error( $result ) || 200 !== wp_remote_retrieve_response_code( $result ) ) {
			return false;
		}

		$data = json_decode( wp_remote_retrieve_body( $result ), true );
		if ( ! is_array( $data ) || ( $data['id'] ?? null ) !== $plugin_url || ( $data['slug'] ?? null ) !== $slug
			|| ! isset( $data['version'], $data['name'] ) || ! is_string( $data['version'] )
			|| ! preg_match( '/^[0-9]+(?:\.[0-9]+)*$/D', $data['version'] )
			|| ( $data['package'] ?? null ) !== $host . '/downloads/' . $slug . '/' . $data['version'] . '.zip' ) {
			return false;
		}

		$cached = $data;
		return $data;
	};

	add_filter(
		'update_plugins_wordpress.tools.tadl.org',
		static function ( $update, $headers, $file ) use ( $plugin_file, $plugin_url, $fetch ) {
			if ( $file !== $plugin_file || ( $headers['UpdateURI'] ?? null ) !== $plugin_url ) {
				return $update;
			}
			$data = $fetch();
			return false === $data ? $update : $data;
		},
		10,
		3
	);

	add_filter(
		'plugins_api',
		static function ( $result, $action, $args ) use ( $slug, $plugin_url, $fetch ) {
			if ( 'plugin_information' !== $action || ( $args->slug ?? null ) !== $slug ) {
				return $result;
			}
			$data = $fetch();
			if ( ! $data ) {
				return new WP_Error( 'tadl_unavailable', 'Plugin details are currently unavailable.' );
			}

			return (object) array(
				'name'          => $data['name'],
				'slug'          => $slug,
				'version'       => $data['version'],
				'requires'      => $data['requires'] ?? '',
				'requires_php'  => $data['requires_php'] ?? '',
				'tested'        => $data['tested'] ?? '',
				'homepage'      => $plugin_url,
				'download_link' => $data['package'],
				'sections'      => array(
				'description' => '<p>' . esc_html( $data['description'] ?? '' ) . '</p><p><a href="' . esc_url( $plugin_url . '/usage' ) . '">Read the usage guide</a></p>',
				),
			);
		},
		10,
		3
	);
};
