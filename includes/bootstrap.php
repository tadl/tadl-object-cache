<?php
/**
 * Select either our Redis drop-in or WordPress's unchanged request cache.
 */

namespace TADL\ObjectCache;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-state.php';
require_once __DIR__ . '/class-redis-backend.php';

$state = Redis_Backend::state();
$GLOBALS['tadl_object_cache_state'] = $state;
$snapshot = $state->begin();
// An older managed drop-in can survive removal of the host's Redis settings.
$configured = Redis_Backend::configured()
	&& ( ! Redis_Backend::uses_local_defaults() || ( $snapshot['local'] ?? false ) );
if ( ! $configured || ! $snapshot || $snapshot['paused'] ) {
	// Now that this request may write without Redis, do not reuse these keys.
	if ( ! $configured && $snapshot && ( ! $snapshot['paused'] || $snapshot['resume_requested'] ) ) {
		$state->pause();
	}
	return;
}

try {
	$redis = new Redis_Backend();
} catch ( \Throwable $error ) {
	if ( ! $state->pause() ) {
		error_log( 'TADL Object Cache could not latch its startup bypass. Set TADL_OBJECT_CACHE_ENABLED to false before further use.' );
	}
	return;
}

require_once ABSPATH . WPINC . '/class-wp-object-cache.php';
require_once __DIR__ . '/class-cache.php';

$GLOBALS['tadl_object_cache_connection'] = array( $redis, $state, $snapshot );
require_once __DIR__ . '/cache-functions.php';
