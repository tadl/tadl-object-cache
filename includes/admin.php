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

function has_drop_in(): bool {
	return file_exists( drop_in_path() ) || is_link( drop_in_path() );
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
	if ( has_drop_in()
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
	if ( has_drop_in() && ! owns_drop_in() ) {
		return __( 'A different object cache drop-in is installed.', 'tadl-object-cache' );
	}
	if ( is_multisite() ) {
		return __( 'Persistent caching is available on single-site WordPress installations.', 'tadl-object-cache' );
	}
	if ( ! Redis_Backend::enabled() ) {
		return __( 'Disabled in wp-config.php.', 'tadl-object-cache' );
	}
	if ( ! class_exists( '\Redis', false ) ) {
		return __( 'Enable the PhpRedis extension before setting up the object cache.', 'tadl-object-cache' );
	}
	if ( ! Redis_Backend::configured() ) {
		return __( 'Check the Redis settings in wp-config.php.', 'tadl-object-cache' );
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
	return __( 'Object caching is off.', 'tadl-object-cache' );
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
	if ( Redis_Backend::uses_local_defaults() ) {
		$messages['error'] = __( 'The requested operation could not be completed. Check local Redis access, the cache state directory, and object-cache.php. If Redis requires authentication, configure credentials in wp-config.php.', 'tadl-object-cache' );
	}
	$owned = owns_drop_in();
	$configured = Redis_Backend::configured();
	$active = connected();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'TADL Object Cache', 'tadl-object-cache' ); ?></h1>
		<?php if ( isset( $messages[ $result ] ) ) : ?>
			<div class="<?php echo 'error' === $result ? 'notice notice-error' : 'notice notice-info'; ?>"><p><?php echo esc_html( $messages[ $result ] ); ?></p></div>
		<?php endif; ?>
		<p><?php echo esc_html( status() ); ?></p>
		<p><a href="https://wordpress.tools.tadl.org/plugins/tadl-object-cache/usage"><?php esc_html_e( 'Setup and recovery guide', 'tadl-object-cache' ); ?></a></p>
		<?php if ( $owned || ( $configured && ! has_drop_in() ) ) : ?>
			<?php if ( defined( 'TADL_OBJECT_CACHE_PASSWORD' ) && defined( 'TADL_OBJECT_CACHE_USERNAME' ) && 'default' !== TADL_OBJECT_CACHE_USERNAME ) : ?>
				<p><?php esc_html_e( 'Redis access uses a configured account. On shared hosts, confirm the administrator restricts this account to this site’s keys and required commands.', 'tadl-object-cache' ); ?></p>
			<?php elseif ( defined( 'TADL_OBJECT_CACHE_PASSWORD' ) ) : ?>
				<p><?php esc_html_e( 'Redis access uses the default account with a password. Configure a restricted account for each site on shared hosts.', 'tadl-object-cache' ); ?></p>
			<?php else : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'Redis access uses no credentials. Use this mode only when every process with access to Redis is trusted. A cache prefix alone cannot prevent another process from reading or changing cached objects. On shared hosts, configure a restricted Redis account for each site.', 'tadl-object-cache' ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( SCREEN ); ?>
				<input type="hidden" name="action" value="tadl_object_cache">
				<?php if ( $owned ) : ?>
					<?php if ( $active ) : ?>
						<button class="button button-primary" name="operation" value="flush"><?php esc_html_e( 'Clear object cache', 'tadl-object-cache' ); ?></button>
					<?php elseif ( $configured ) : ?>
						<button class="button button-primary" name="operation" value="resume"><?php esc_html_e( 'Resume caching', 'tadl-object-cache' ); ?></button>
					<?php endif; ?>
					<button class="button" name="operation" value="disable"><?php esc_html_e( 'Disable caching', 'tadl-object-cache' ); ?></button>
				<?php else : ?>
					<button class="button button-primary" name="operation" value="enable"><?php esc_html_e( 'Enable caching', 'tadl-object-cache' ); ?></button>
				<?php endif; ?>
			</form>
		<?php endif; ?>
		<?php if ( ! is_multisite() ) : ?>
			<?php render_cache_stats( Redis_Backend::state()->stats_summary() ); ?>
		<?php endif; ?>
	</div>
	<?php
}

function render_cache_stats( ?array $stats ): void {
	?>
	<section aria-labelledby="tadl-object-cache-stats">
		<h2 id="tadl-object-cache-stats"><?php esc_html_e( 'Redis cache activity', 'tadl-object-cache' ); ?></h2>
		<?php if ( null === $stats ) : ?>
			<p><?php esc_html_e( 'Recent Redis activity is unavailable.', 'tadl-object-cache' ); ?></p>
		<?php elseif ( 0 === $stats['requests'] ) : ?>
			<p><?php esc_html_e( 'Activity appears here after WordPress completes requests that use Redis.', 'tadl-object-cache' ); ?></p>
		<?php else : ?>
			<?php
			$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
			$reads = $stats['hits'] + $stats['misses'];
			$hit_rate = $reads > 0
				/* translators: %s: The localized hit rate as a percentage, without the percent sign. */
				? sprintf( __( '%s%%', 'tadl-object-cache' ), number_format_i18n( 100 * $stats['hits'] / $reads, 1 ) )
				: __( 'No Redis reads recorded', 'tadl-object-cache' );
			?>
			<p>
				<?php
				printf(
					/* translators: 1: Number of recorded WordPress requests, 2: First request date and time, 3: Last request date and time. */
					esc_html( _n( '%1$s request recorded from %2$s to %3$s.', '%1$s requests recorded from %2$s to %3$s.', $stats['requests'], 'tadl-object-cache' ) ),
					esc_html( number_format_i18n( $stats['requests'] ) ),
					esc_html( wp_date( $date_format, $stats['first'] ) ),
					esc_html( wp_date( $date_format, $stats['last'] ) )
				);
				?>
			</p>
			<p><?php esc_html_e( 'Counts cover object lookups sent to Redis and successful Redis writes during the recorded requests.', 'tadl-object-cache' ); ?></p>
			<dl>
				<dt><strong><?php esc_html_e( 'Redis read hit rate', 'tadl-object-cache' ); ?></strong></dt>
				<dd><?php echo esc_html( $hit_rate ); ?></dd>
			</dl>
			<table class="widefat striped">
				<caption class="screen-reader-text"><?php esc_html_e( 'Redis cache activity by group', 'tadl-object-cache' ); ?></caption>
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Cache group', 'tadl-object-cache' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Read hits', 'tadl-object-cache' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Read misses', 'tadl-object-cache' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Writes', 'tadl-object-cache' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<th scope="row"><strong><?php esc_html_e( 'All groups', 'tadl-object-cache' ); ?></strong></th>
						<td><strong><?php echo esc_html( number_format_i18n( $stats['hits'] ) ); ?></strong></td>
						<td><strong><?php echo esc_html( number_format_i18n( $stats['misses'] ) ); ?></strong></td>
						<td><strong><?php echo esc_html( number_format_i18n( $stats['writes'] ) ); ?></strong></td>
					</tr>
					<?php foreach ( $stats['groups'] as $group => $counts ) : ?>
						<tr>
							<th scope="row" style="overflow-wrap: anywhere;">
								<?php if ( '' === $group ) : ?>
									<?php esc_html_e( 'Other groups', 'tadl-object-cache' ); ?>
								<?php else : ?>
									<code><?php echo esc_html( (string) $group ); ?></code>
								<?php endif; ?>
							</th>
							<td><?php echo esc_html( number_format_i18n( $counts['hits'] ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $counts['misses'] ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $counts['writes'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</section>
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
	} elseif ( in_array( $operation, array( 'enable', 'resume' ), true ) ) {
		$result = prepare_cache( $operation );
	}

	wp_safe_redirect( add_query_arg( array( 'page' => SCREEN, 'tadl_cache_status' => $result ), admin_url( 'options-general.php' ) ) );
	exit;
}

function prepare_cache( string $operation ): string {
	$state = $GLOBALS['tadl_object_cache_state'] ?? Redis_Backend::state();
	if ( ! Redis_Backend::configured() || ( 'resume' === $operation && ! owns_drop_in() )
		|| ( has_drop_in() && ! owns_drop_in() ) || ! $state->prepare()
	) {
		return 'error';
	}
	try {
		$redis = new Redis_Backend();
		if ( ! $redis->probe() ) {
			return 'error';
		}
	} catch ( \Throwable $error ) {
		return 'error';
	}

	if ( 'enable' === $operation && ! install_drop_in() ) {
		return 'error';
	}
	// A later bootstrap resumes caching only after existing requests finish.
	if ( ! $state->request_resume( Redis_Backend::uses_local_defaults() ) ) {
		return 'error';
	}
	$GLOBALS['tadl_object_cache_state'] = $state;
	return 'enable' === $operation ? 'enabled' : 'resuming';
}

function enable_on_activation(): void {
	// A site using the loopback defaults opts in through the settings form.
	if ( ! Redis_Backend::uses_local_defaults() && Redis_Backend::configured()
		&& ! has_drop_in() && ! Redis_Backend::state()->snapshot()
	) {
		prepare_cache( 'enable' );
	}
}

function register_admin( string $plugin_file ): void {
	add_action(
		'admin_menu',
		static function (): void {
			add_options_page( __( 'TADL Object Cache', 'tadl-object-cache' ), __( 'TADL Object Cache', 'tadl-object-cache' ), 'manage_options', SCREEN, __NAMESPACE__ . '\\settings' );
		}
	);
	add_action( 'admin_post_tadl_object_cache', __NAMESPACE__ . '\\save_settings' );
	add_filter(
		'plugin_action_links_' . plugin_basename( $plugin_file ),
		static function ( array $links ): array {
			if ( ! is_multisite() && current_user_can( 'manage_options' ) ) {
				$url = admin_url( 'options-general.php?page=' . SCREEN );
				array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'tadl-object-cache' ) . '</a>' );
			}
			return $links;
		}
	);
}
