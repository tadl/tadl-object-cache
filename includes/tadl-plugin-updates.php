<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Installed under both catalog client filenames.
/**
 * Shared plugin and theme updater. Call the returned registrar from the main
 * plugin file or theme functions.php. One loaded copy covers inactive packages.
 */

namespace TADL\WordPress;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( Catalog_Updates_V2::class, false ) ) {
	final class Catalog_Updates_V2 {
		const HOST = 'https://wordpress.tools.tadl.org';

		private static $records;
		private static $unavailable = false;

		public static function register() {
			static $registered = false;
			if ( $registered ) {
				return;
			}
			$registered = true;
			add_filter( 'update_plugins_wordpress.tools.tadl.org', array( self::class, 'plugin_update' ), 20, 3 );
			add_filter( 'update_themes_wordpress.tools.tadl.org', array( self::class, 'theme_update' ), 20, 3 );
			add_filter( 'plugins_api', array( self::class, 'details' ), 10, 3 );
			add_filter( 'upgrader_pre_download', array( self::class, 'download' ), 100, 4 );
			add_action( 'delete_site_transient_update_plugins', array( self::class, 'reset' ) );
			add_action( 'delete_site_transient_update_themes', array( self::class, 'reset' ) );
		}

		public static function reset() {
			self::$records     = null;
			self::$unavailable = false;
		}

		private static function request( $path, $limit ) {
			$result = wp_safe_remote_get(
				self::HOST . $path,
				array(
					'timeout'             => 5,
					'redirection'         => 0,
					'limit_response_size' => $limit,
				)
			);
			if ( is_wp_error( $result ) || wp_remote_retrieve_response_code( $result ) >= 500 ) {
				return null;
			}
			if ( 200 !== wp_remote_retrieve_response_code( $result ) ) {
				return false;
			}
			$data = json_decode( wp_remote_retrieve_body( $result ), true );
			return is_array( $data ) ? $data : false;
		}

		private static function valid_slug( $slug ) {
			return is_string( $slug ) && strlen( $slug ) <= 100 && preg_match( '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug );
		}

		private static function validate( $data, $type, $slug ) {
			$url     = self::HOST . '/' . $type . 's/' . $slug;
			$prefix  = 'theme' === $type ? '/downloads/themes/' : '/downloads/';
			$version = $data['version'] ?? null;
			$digest  = $data['sha256'] ?? null;
			if ( ! is_string( $version ) || strlen( $version ) > 64 || ! preg_match( '/\A[0-9]+(?:\.[0-9]+)*\z/', $version )
				|| ! is_string( $digest ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $digest )
				|| ( $data['slug'] ?? null ) !== $slug || ( $data['id'] ?? null ) !== $url || ( $data['url'] ?? null ) !== $url
				|| ( $data['package'] ?? null ) !== self::HOST . $prefix . $slug . '/' . $version . '.zip'
				|| ! is_string( $data['name'] ?? null ) || ! is_string( $data['description'] ?? '' )
				|| ( 'theme' === $type && ( $data['theme'] ?? null ) !== $slug ) ) {
				return false;
			}
			$keys   = array( 'id', 'url', 'name', 'description', 'slug', 'version', 'package', 'sha256', 'requires', 'requires_php', 'tested' );
			$keys[] = 'theme' === $type ? 'theme' : 'icons';
			return array_intersect_key( $data, array_flip( $keys ) );
		}

		private static function direct( $type, $slug ) {
			$prefix = 'theme' === $type ? '/updates/themes/' : '/updates/';
			$data   = self::request( $prefix . $slug . '.json', 32768 );
			return null === $data ? null : self::validate( $data, $type, $slug );
		}

		private static function lookup( $type, $slug ) {
			if ( null === self::$records ) {
				self::$records = array();
				$batch         = self::request( '/api/v1/plugins?include=themes', 1048576 );
				foreach ( array( 'plugin', 'theme' ) as $kind ) {
					$rows = $batch[ $kind . 's' ] ?? null;
					if ( ! is_array( $rows ) ) {
						continue;
					}
					foreach ( $rows as $row ) {
						$name   = $row['slug'] ?? null;
						$record = self::valid_slug( $name ) ? self::validate( $row, $kind, $name ) : false;
						if ( $record ) {
							self::$records[ $kind . '/' . $name ] = $record;
						}
					}
				}
			}

			// Hidden releases, old identities and earlier catalogs need the direct feed.
			$key = $type . '/' . $slug;
			if ( ! array_key_exists( $key, self::$records ) && ! self::$unavailable ) {
				self::$records[ $key ] = self::direct( $type, $slug );
				// Avoid serial timeouts when the catalog itself is offline.
				self::$unavailable = null === self::$records[ $key ];
			}
			return self::$records[ $key ] ?? false;
		}

		private static function plugin_slug( $file ) {
			$slug = is_string( $file ) ? dirname( $file ) : '';
			return self::valid_slug( $slug ) && "$slug/$slug.php" === $file ? $slug : false;
		}

		public static function plugin_update( $update, $headers, $file ) {
			$slug = self::plugin_slug( $file );
			if ( ! $slug || ( $headers['UpdateURI'] ?? null ) !== self::HOST . '/plugins/' . $slug ) {
				return $update;
			}
			return self::lookup( 'plugin', $slug );
		}

		public static function theme_update( $update, $headers, $slug ) {
			if ( ! self::valid_slug( $slug ) || ( $headers['UpdateURI'] ?? null ) !== self::HOST . '/themes/' . $slug ) {
				return $update;
			}
			return self::lookup( 'theme', $slug );
		}

		private static function managed_plugin( $slug ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			return ( get_plugins()[ "$slug/$slug.php" ]['UpdateURI'] ?? null ) === self::HOST . '/plugins/' . $slug;
		}

		public static function details( $result, $action, $args ) {
			$slug = $args->slug ?? null;
			if ( 'plugin_information' !== $action || ! self::valid_slug( $slug ) || ! self::managed_plugin( $slug ) ) {
				return $result;
			}
			$data = self::lookup( 'plugin', $slug );
			if ( ! $data ) {
				return new \WP_Error( 'tadl_unavailable', 'Plugin details are currently unavailable.' );
			}
			return (object) array(
				'name'          => $data['name'],
				'slug'          => $slug,
				'version'       => $data['version'],
				'requires'      => $data['requires'] ?? '',
				'requires_php'  => $data['requires_php'] ?? '',
				'tested'        => $data['tested'] ?? '',
				'homepage'      => $data['url'],
				'download_link' => $data['package'],
				'sections'      => array(
					'description' => '<p>' . esc_html( $data['description'] ?? '' ) . '</p><p><a href="' . esc_url( $data['url'] . '/usage' ) . '">Read the usage guide</a></p>',
				),
			);
		}

		public static function download( $reply, $package, $upgrader, $extra ) {
			// Bulk runs supply the target but omit the action and type keys.
			if ( is_wp_error( $reply ) || ( $extra['action'] ?? 'update' ) !== 'update' ) {
				return $reply;
			}
			if ( isset( $extra['plugin'] ) ) {
				$type = 'plugin';
				$slug = self::plugin_slug( $extra['plugin'] );
				if ( ! $slug || ! self::managed_plugin( $slug ) ) {
					return $reply;
				}
			} else {
				$type = 'theme';
				$slug = $extra['theme'] ?? null;
				if ( ! self::valid_slug( $slug ) || wp_get_theme( $slug )->get( 'UpdateURI' ) !== self::HOST . '/themes/' . $slug ) {
					return $reply;
				}
			}

			// Recheck at download time. An offer in a transient may have been withdrawn.
			$data = self::direct( $type, $slug );
			if ( ! $data || $package !== $data['package'] ) {
				return new \WP_Error( 'tadl_stale_update', 'Cannot confirm the current TADL release. Check for updates again.' );
			}
			$file = false === $reply ? wp_tempnam( $slug . '.zip' ) : $reply;
			if ( ! is_string( $file ) || ! is_file( $file ) ) {
				return new \WP_Error( 'tadl_update_file', 'Cannot open the temporary TADL update file.' );
			}
			if ( false === $reply ) {
				$result = wp_safe_remote_get(
					$package,
					array(
						'timeout'             => 60,
						'redirection'         => 0,
						'limit_response_size' => 66 * MB_IN_BYTES,
						'stream'              => true,
						'filename'            => $file,
					)
				);
				if ( is_wp_error( $result ) || 200 !== wp_remote_retrieve_response_code( $result ) ) {
					wp_delete_file( $file );
					return new \WP_Error( 'tadl_update_download', 'Could not download the TADL update.' );
				}
			}
			$digest = hash_file( 'sha256', $file );
			if ( ! is_string( $digest ) || ! hash_equals( $data['sha256'], $digest ) ) {
				if ( false === $reply ) {
					wp_delete_file( $file );
				}
				return new \WP_Error( 'tadl_update_checksum', 'The TADL update did not match its published checksum.' );
			}
			return $file;
		}
	}
}

return array( Catalog_Updates_V2::class, 'register' );
