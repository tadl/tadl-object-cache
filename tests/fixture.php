<?php
/**
 * One WordPress process per test operation. Run through acceptance.sh.
 */

function check( $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "$message\n" );
		exit( 1 );
	}
}

function wait_for_release( string $marker ): void {
	check( false !== file_put_contents( $marker . '.ready', 'ready' ), 'Could not signal a test worker.' );
	for ( $attempt = 0; $attempt < 1000; $attempt++ ) {
		if ( file_exists( $marker . '.release' ) ) {
			return;
		}
		usleep( 10000 );
	}
	check( false, 'Timed out waiting for a test worker.' );
}

function cache_is_active(): bool {
	return wp_using_ext_object_cache()
		&& $GLOBALS['wp_object_cache'] instanceof TADL\ObjectCache\Cache
		&& $GLOBALS['wp_object_cache']->connected();
}

$root = $argv[1];
$fixture_action = $argv[2];
$_SERVER['HTTP_HOST'] = 'wordpress.example.test';
$_SERVER['REQUEST_URI'] = '/';
if ( 'install' === $fixture_action ) {
	define( 'WP_INSTALLING', true );
}
require $root . '/wp-load.php';
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static function () { return new WP_Error( 'fixture_offline', 'External HTTP disabled in test fixture.' ); } );

switch ( $fixture_action ) {
	case 'install':
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$result = wp_install( 'Cache test', 'cache-admin', 'admin@example.test', false, '', 'synthetic-fixture-password' );
		check( ! empty( $result['user_id'] ), 'WordPress installation failed.' );
		check( null === activate_plugin( 'tadl-site-versions/tadl-site-versions.php' ), 'Site Versions activation failed.' );
		check( null === activate_plugin( 'tadl-object-cache/tadl-object-cache.php' ), 'Object Cache activation failed.' );
		echo get_bloginfo( 'version' ), "\n";
		break;

	case 'enable':
		check( 'enabled' === TADL\ObjectCache\prepare_cache( 'enable' ), 'Could not install the drop-in.' );
		if ( isset( $argv[3] ) ) {
			wait_for_release( $argv[3] );
		}
		break;

	case 'conflict':
		check( 'error' === TADL\ObjectCache\prepare_cache( 'enable' ), 'An unknown drop-in should be refused.' );
		break;

	case 'resume':
		check( 'resuming' === TADL\ObjectCache\prepare_cache( 'resume' ), 'Could not request a fresh cache.' );
		break;

	case 'disable':
		check( TADL\ObjectCache\remove_drop_in(), 'Could not remove the managed drop-in.' );
		break;

	case 'inactive':
		check( ! cache_is_active(), 'The object cache should be bypassed.' );
		break;

	case 'active':
		check( cache_is_active(), 'The object cache should be active.' );
		break;

	case 'seed':
		check( cache_is_active(), 'The object cache should be active.' );
		check( wp_cache_set_multiple( array( 'false' => false, 'null' => null, 'object' => (object) array( 'nested' => array( 5 ) ) ), 'fixture' ) === array( 'false' => true, 'null' => true, 'object' => true ), 'Could not prime typed values.' );
		wp_cache_add_non_persistent_groups( 'fixture-local' );
		check( wp_cache_add( 'local', 'only this request', 'fixture-local' ), 'Request-local group should accept a value.' );
		check( ! wp_cache_add( 'local', 'duplicate', 'fixture-local' ), 'Request-local groups must reject duplicate adds.' );
		check( wp_cache_set( 'expired', 'short lived', 'fixture', 1 ), 'Could not seed expiring key.' );
		check( wp_cache_set( 'counter', 1, 'fixture', 30 ), 'Could not seed counter.' );
		check( wp_cache_add( 'conditional', 'first', 'other-test' ), 'Could not add an independent key.' );
		check( wp_cache_set( 'caps', 'small', 'fixture' ), 'Could not seed size-limit case.' );
		check( wp_cache_replace( 'caps', str_repeat( 'x', 263000 ), 'fixture' ), 'Could not retain oversized value in the request.' );
		check( strlen( wp_cache_get( 'caps', 'fixture' ) ) === 263000, 'Oversized value should remain usable in this request.' );
		$all_options = wp_load_alloptions();
		$all_options['fixture-not-persistent'] = 'local';
		check( wp_cache_set( 'alloptions', $all_options, 'options' ), 'Could not use the local autoload snapshot.' );
		check( wp_cache_set( 'notoptions', array( 'fixture-not-persistent' => true ), 'options' ), 'Could not use the local missing-options snapshot.' );
		update_option( 'fixture-individual-option', 'persistent', false );
		$post = wp_insert_post( array( 'post_title' => 'Before outage', 'post_content' => 'Before outage', 'post_status' => 'publish' ), true );
		check( is_int( $post ) && $post > 0, 'Could not publish the test post.' );
		file_put_contents( $argv[3], (string) $post );
		break;

	case 'api':
		check( cache_is_active(), 'The object cache should be active.' );
		$values = wp_cache_get_multiple( array( 'null', 'false', 'object', 'expired' ), 'fixture' );
		check( array_key_exists( 'null', $values ) && null === $values['null'], 'Batched cache reads must preserve null.' );
		check( false === $values['false'] && false === $values['expired'] && $values['object']->nested === array( 5 ), 'Batched reads or expiration failed.' );
		check( false === wp_cache_get( 'false', 'fixture', true, $found ) && $found, 'Cached false must be distinguishable from a miss.' );
		check( null === wp_cache_get( 'null', 'fixture', false, $found ) && $found, 'Cached null must be distinguishable from a miss.' );
		check( false === wp_cache_get( 'missing', 'fixture', false, $found ) && ! $found, 'A missing key should report a miss.' );
		$value = wp_cache_get( 'object', 'fixture' );
		$value->nested = array();
		check( wp_cache_get( 'object', 'fixture' )->nested === array( 5 ), 'The runtime cache must clone objects.' );
		check( ! wp_cache_get( 'local', 'fixture-local', false, $found ) && ! $found, 'A request-only group leaked across processes.' );
		check( ! wp_cache_get( 'caps', 'fixture', false, $found ) && ! $found, 'Oversized data or its obsolete value persisted.' );
		check( ! isset( wp_load_alloptions()['fixture-not-persistent'] ), 'The autoloaded-options snapshot leaked across processes.' );
		check( ! isset( wp_cache_get( 'notoptions', 'options' )['fixture-not-persistent'] ), 'The missing-options snapshot leaked across processes.' );
		check( 'persistent' === wp_cache_get( 'fixture-individual-option', 'options' ), 'An individual option should still persist.' );
		check( ! wp_cache_add( 'conditional', 'duplicate', 'other-test' ), 'Redis should reject duplicate adds.' );
		check( ! wp_cache_replace( 'missing', 'unexpected', 'other-test' ), 'Redis should reject replacing a missing key.' );
		check( wp_cache_replace( 'conditional', 'second', 'other-test' ), 'Could not replace an existing Redis key.' );
		check( 4 === wp_cache_incr( 'counter', 3, 'fixture' ), 'Atomic increment failed.' );
		check( 0 === wp_cache_decr( 'counter', 7, 'fixture' ), 'Atomic decrement must floor at zero.' );
		check( false === wp_cache_incr( 'missing', 1, 'fixture' ), 'Increment must not create a missing key.' );
		check( wp_cache_flush_runtime() && 'second' === wp_cache_get( 'conditional', 'other-test' ), 'Runtime flush must preserve Redis data.' );
		break;

	case 'stats-seed':
		check( cache_is_active(), 'The object cache should be active while collecting stats.' );
		$entries = array( 'fixture-stats-private-key' => 'fixture-stats-private-value', 'fixture-stats-false' => false, 'fixture-stats-null' => null );
		check( array_fill_keys( array_keys( $entries ), true ) === wp_cache_set_multiple( $entries, 'fixture-stats' ), 'Could not seed the stats group.' );
		check( ! wp_cache_add( 'fixture-stats-private-key', 'duplicate', 'fixture-stats' ), 'A duplicate write should be rejected.' );
		wp_cache_add_non_persistent_groups( 'fixture-stats-runtime' );
		check( wp_cache_set( 'fixture-stats-private-key', 'fixture-stats-private-value', 'fixture-stats-runtime' ), 'Could not seed a request-local stats fixture.' );
		check( 'fixture-stats-private-value' === wp_cache_get( 'fixture-stats-private-key', 'fixture-stats-runtime' ), 'Could not read the request-local stats fixture.' );
		check( wp_cache_set( 'key', 'value', 'fixture stats private group' ), 'Could not seed a Redis group with an ineligible stats label.' );
		break;

	case 'stats-read':
		$keys = array( 'fixture-stats-private-key', 'fixture-stats-false', 'fixture-stats-null', 'fixture-stats-missing' );
		$entries = wp_cache_get_multiple( $keys, 'fixture-stats' );
		check( array_combine( $keys, array( 'fixture-stats-private-value', false, null, false ) ) === $entries, 'Could not read the stats group from Redis.' );
		check( 'fixture-stats-private-value' === wp_cache_get( 'fixture-stats-private-key', 'fixture-stats' ), 'Could not read the in-request copy from the stats group.' );
		check( false === wp_cache_get( 'fixture-stats-false', 'fixture-stats', true, $found ) && $found, 'A forced Redis hit should be recorded for a stored false.' );
		check( false === wp_cache_get( 'fixture-stats-another-miss', 'fixture-stats', true, $found ) && ! $found, 'Could not record a single Redis miss.' );
		check( wp_cache_delete( 'fixture-stats-private-key', 'fixture-stats' ), 'Could not delete an entry from the stats group.' );
		break;

	case 'stats-screen':
		$stats = TADL\ObjectCache\Redis_Backend::state()->stats_summary();
		check( $stats && $stats['requests'] >= 2, 'Stats should accumulate across WordPress requests.' );
		check( $stats['first'] > 0 && $stats['last'] >= $stats['first'], 'Stats should have a valid collection window.' );
		check( array( 'hits' => 4, 'misses' => 2, 'writes' => 3 ) === ( $stats['groups']['fixture-stats'] ?? null ), 'Stats should count only Redis hits, misses, and successful stores.' );
		check( ! isset( $stats['groups']['fixture-stats-runtime'] ) && ! isset( $stats['groups']['fixture stats private group'] ), 'Request-local or ineligible groups should be hidden.' );
		check( ( $stats['groups']['']['writes'] ?? 0 ) >= 1, 'Ineligible labels should be counted in the other-groups row.' );
		ob_start();
		TADL\ObjectCache\settings();
		check( '' === ob_get_clean(), 'Settings and cache stats should be restricted to site administrators.' );
		wp_set_current_user( get_user_by( 'login', 'cache-admin' )->ID );
		ob_start();
		TADL\ObjectCache\settings();
		$screen = ob_get_clean();
		check( false !== strpos( $screen, 'Redis cache activity' ) && false !== strpos( $screen, 'fixture-stats' ), 'The settings screen should list observed cache groups.' );
		foreach ( array( 'fixture-stats-private-key', 'fixture-stats-private-value', 'fixture-stats-runtime', 'fixture stats private group' ) as $hidden ) {
			check( false === strpos( $screen, $hidden ), 'The settings screen exposed activity outside the group summary.' );
		}
		break;

	case 'stats-unavailable-set':
		check( cache_is_active() && wp_cache_set( 'fixture-stats-unavailable', 'still-active', 'fixture-stats' ), 'Could not write to Redis with stats unavailable.' );
		break;

	case 'stats-unavailable-read':
		check( cache_is_active() && 'still-active' === wp_cache_get( 'fixture-stats-unavailable', 'fixture-stats' ), 'Stats errors must not bypass Redis.' );
		break;

	case 'group-writer':
		check( cache_is_active(), 'The object cache should be active.' );
		check( wp_cache_set( 'flush-delete', 'old', 'fixture' ) && wp_cache_set( 'flush-set', 'old', 'fixture' ), 'Could not seed old generation.' );
		wait_for_release( $argv[3] );
		check( wp_cache_delete( 'flush-delete', 'fixture' ), 'An older worker could not invalidate a newer generation.' );
		check( wp_cache_set( 'flush-set', 'computed in old request', 'fixture' ), 'An older worker could not retain its request-local value.' );
		break;

	case 'group-flush':
		check( wp_cache_supports( 'flush_group' ) && wp_cache_flush_group( 'fixture' ), 'Group flush failed.' );
		check( false === wp_cache_get( 'flush-delete', 'fixture', false, $found ) && ! $found, 'Old group data survived a flush.' );
		check( 'second' === wp_cache_get( 'conditional', 'other-test' ), 'Group flush affected a different group.' );
		check( wp_cache_set( 'flush-delete', 'new generation', 'fixture' ) && wp_cache_set( 'flush-set', 'new generation', 'fixture' ), 'Could not seed the new generation.' );
		break;

	case 'group-check':
		check( false === wp_cache_get( 'flush-delete', 'fixture', false, $found ) && ! $found, 'Old worker left the newer cached entry behind.' );
		check( false === wp_cache_get( 'flush-set', 'fixture', false, $found ) && ! $found, 'Old worker repopulated the active generation.' );
		break;

	case 'flush':
		check( wp_cache_flush(), 'Installation cache flush failed.' );
		check( ! wp_cache_get( 'conditional', 'other-test', false, $found ) && ! $found, 'Installation flush kept old data.' );
		break;

	case 'outage-writer':
		check( cache_is_active(), 'The object cache should be active before the outage.' );
		$id = (int) file_get_contents( $argv[4] );
		check( 'Before outage' === get_post( $id )->post_title, 'Could not prime old post data.' );
		wait_for_release( $argv[3] );
		check( $id === wp_update_post( array( 'ID' => $id, 'post_title' => 'After outage' ), true ), 'Could not edit during Redis outage.' );
		check( ! cache_is_active(), 'A mid-request Redis failure did not switch to the request cache.' );
		break;

	case 'fresh':
		$id = (int) file_get_contents( $argv[3] );
		check( 'After outage' === get_post( $id )->post_title, 'A fresh request saw the old post after the outage.' );
		break;

	case 'lease':
		check( ! cache_is_active(), 'A paused request should use the native cache.' );
		wait_for_release( $argv[3] );
		break;

	default:
		check( false, 'Unknown fixture operation.' );
}
