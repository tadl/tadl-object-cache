<?php
/**
 * Opt-in, status, and drop-in lifecycle.
 */

namespace TADL\ObjectCache;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-state.php';
require_once __DIR__ . '/class-redis-backend.php';

const SCREEN = 'tadl-object-cache';

function drop_in_path(): string {
	return WP_CONTENT_DIR . '/object-cache.php';
}

function owns_drop_in(): bool {
	$path = drop_in_path();
	return ! is_link( $path ) && is_file( $path ) && @hash_file( 'sha256', $path ) === hash_file( 'sha256', __DIR__ . '/drop-in.php' );
}

/** Publish the complete loader atomically and refuse replacement. */
function install_drop_in(): bool {
	if ( owns_drop_in() ) {
		return true;
	}
	if ( file_exists( drop_in_path() ) || is_link( drop_in_path() )
		|| ! wp_is_file_mod_allowed( 'tadl_object_cache' )
		|| realpath( WP_PLUGIN_DIR . '/tadl-object-cache/includes/drop-in.php' ) !== realpath( __DIR__ . '/drop-in.php' )
	) {
		return false;
	}

	$temporary = @tempnam( WP_CONTENT_DIR, '.tadl-object-cache-' );
	if ( ! is_string( $temporary ) ) {
		return false;
	}
	try {
		$loader = file_get_contents( __DIR__ . '/drop-in.php' );
		return is_string( $loader )
			&& dirname( $temporary ) === realpath( WP_CONTENT_DIR )
			&& @file_put_contents( $temporary, $loader ) === strlen( $loader )
			&& @chmod( $temporary, 0644 )
			&& @link( $temporary, drop_in_path() );
	} finally {
		@unlink( $temporary );
	}
}

function remove_drop_in(): bool {
	if ( ! owns_drop_in() ) {
		return false;
	}
	// Latch first. If filesystem policy prevents removal, Redis stays bypassed.
	$state = Redis_Backend::state();
	$paused = $state->pause();
	$removed = wp_is_file_mod_allowed( 'tadl_object_cache' ) && @unlink( drop_in_path() );
	return $paused || $removed;
}

function connected(): bool {
	return $GLOBALS['wp_object_cache'] instanceof Cache && $GLOBALS['wp_object_cache']->connected();
}

function status(): string {
	if ( ! owns_drop_in() && ( file_exists( drop_in_path() ) || is_link( drop_in_path() ) ) ) {
		return __( 'A different object cache drop-in is installed.', 'tadl-object-cache' );
	}
	if ( is_multisite() ) {
		return __( 'Persistent caching is available on single-site WordPress installations.', 'tadl-object-cache' );
	}
	if ( ! Redis_Backend::enabled() ) {
		return __( 'Disabled in wp-config.php.', 'tadl-object-cache' );
	}
	if ( ! Redis_Backend::configured() ) {
		return __( 'Provide the Redis settings in wp-config.php and confirm that PhpRedis is available.', 'tadl-object-cache' );
	}
	if ( connected() ) {
		return __( 'Active. This installation is using Redis.', 'tadl-object-cache' );
	}
	if ( owns_drop_in() ) {
		$snapshot = Redis_Backend::state()->snapshot();
		if ( $snapshot && $snapshot['resume_requested'] ) {
			return __( 'Waiting for in-progress requests to finish before starting a fresh cache.', 'tadl-object-cache' );
		}
		return __( 'Bypassed. Verify Redis is available, then resume caching with a fresh cache.', 'tadl-object-cache' );
	}
	return __( 'Ready to enable once the configured Redis service is available.', 'tadl-object-cache' );
}

function settings(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$result = isset( $_GET['tadl_cache_status'] ) ? sanitize_key( wp_unslash( $_GET['tadl_cache_status'] ) ) : '';
	$messages = array(
		'enabled'   => __( 'The drop-in is installed. Check the status below.', 'tadl-object-cache' ),
		'resuming'  => __( 'A fresh cache was requested. Check the status below.', 'tadl-object-cache' ),
		'flushed'   => __( 'This installation’s object cache was cleared.', 'tadl-object-cache' ),
		'disabled'  => __( 'Persistent object caching is disabled.', 'tadl-object-cache' ),
		'error'     => __( 'The requested operation could not be completed. Check Redis, the cache state directory, and object-cache.php.', 'tadl-object-cache' ),
	);
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'TADL Object Cache', 'tadl-object-cache' ); ?></h1>
		<?php if ( isset( $messages[ $result ] ) ) : ?>
			<div class="<?php echo 'error' === $result ? 'notice notice-error' : 'notice notice-info'; ?>"><p><?php echo esc_html( $messages[ $result ] ); ?></p></div>
		<?php endif; ?>
		<p><?php echo esc_html( status() ); ?></p>
		<p><a href="https://wordpress.tools.tadl.org/plugins/tadl-object-cache/usage"><?php esc_html_e( 'Setup and recovery guide', 'tadl-object-cache' ); ?></a></p>
		<?php if ( owns_drop_in() || Redis_Backend::configured() ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( SCREEN ); ?>
				<input type="hidden" name="action" value="tadl_object_cache">
				<?php if ( owns_drop_in() ) : ?>
					<?php if ( connected() ) : ?>
						<button class="button button-primary" name="operation" value="flush"><?php esc_html_e( 'Clear object cache', 'tadl-object-cache' ); ?></button>
					<?php elseif ( Redis_Backend::configured() ) : ?>
						<button class="button button-primary" name="operation" value="resume"><?php esc_html_e( 'Resume caching', 'tadl-object-cache' ); ?></button>
					<?php endif; ?>
					<button class="button" name="operation" value="disable"><?php esc_html_e( 'Disable caching', 'tadl-object-cache' ); ?></button>
				<?php elseif ( ! file_exists( drop_in_path() ) && ! is_link( drop_in_path() ) ) : ?>
					<button class="button button-primary" name="operation" value="enable"><?php esc_html_e( 'Enable caching', 'tadl-object-cache' ); ?></button>
				<?php endif; ?>
			</form>
		<?php endif; ?>
	</div>
	<?php
}

function save_settings(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to manage the object cache.', 'tadl-object-cache' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( SCREEN );

	$operation = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
	$result = 'error';

	if ( 'flush' === $operation && connected() ) {
		$result = wp_cache_flush() ? 'flushed' : 'error';
	} elseif ( 'disable' === $operation && owns_drop_in() ) {
		$result = remove_drop_in() ? 'disabled' : 'error';
	} elseif ( in_array( $operation, array( 'enable', 'resume' ), true ) && Redis_Backend::configured() ) {
		$result = prepare_cache( $operation );
	}

	wp_safe_redirect( add_query_arg( array( 'page' => SCREEN, 'tadl_cache_status' => $result ), admin_url( 'options-general.php' ) ) );
	exit;
}

function prepare_cache( string $operation ): string {
	$state = $GLOBALS['tadl_object_cache_state'] ?? Redis_Backend::state();
	if ( ( 'resume' === $operation && ! owns_drop_in() ) || ! $state->prepare() ) {
		return 'error';
	}
	try {
		new Redis_Backend();
	} catch ( \Throwable $error ) {
		return 'error';
	}

	if ( 'enable' === $operation && ! install_drop_in() ) {
		return 'error';
	}
	// A later bootstrap resumes caching only after existing requests finish.
	if ( ! $state->request_resume() ) {
		return 'error';
	}
	$GLOBALS['tadl_object_cache_state'] = $state;
	return 'enable' === $operation ? 'enabled' : 'resuming';
}

function register_admin(): void {
	add_action(
		'admin_menu',
		static function (): void {
			add_options_page( __( 'TADL Object Cache', 'tadl-object-cache' ), __( 'TADL Object Cache', 'tadl-object-cache' ), 'manage_options', SCREEN, __NAMESPACE__ . '\\settings' );
		}
	);
	add_action( 'admin_post_tadl_object_cache', __NAMESPACE__ . '\\save_settings' );
}
