<?php
/**
 * Redis persistence layered over the native WordPress per-request cache.
 */

namespace TADL\ObjectCache;

defined( 'ABSPATH' ) || exit;

final class Cache extends \WP_Object_Cache {
	private const MAX_BYTES = 262144;
	private const DEFAULT_TTL = 86400;
	private const MAX_TTL = 604800;
	private const READ_BATCH = 32;
	private const WRITE_BATCH = 16;

	private $redis;
	private $state;
	private $snapshot;
	private $local_groups = array();
	private $local_items = array();
	private $stats = array();

	public function __construct( Redis_Backend $redis, State $state, array $snapshot ) {
		parent::__construct();
		$this->redis = $redis;
		$this->state = $state;
		$this->snapshot = $snapshot;
		add_action(
			'shutdown',
			function (): void {
				if ( $this->stats ) {
					$this->state->record_stats( $this->stats );
				}
			},
			PHP_INT_MAX
		);
	}

	public function connected(): bool {
		return null !== $this->redis;
	}

	public function add_non_persistent_groups( $groups ): void {
		foreach ( (array) $groups as $group ) {
			$this->local_groups[ $this->group( $group ) ] = true;
		}
	}

	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		$group = $this->group( $group );
		if ( ! $this->is_valid_key( $key ) ) {
			$found = false;
			return false;
		}
		if ( $this->persistent( $group, $key ) && ! isset( $this->local_items[ $group ][ $key ] ) && ( $force || ! $this->_exists( $key, $group ) ) ) {
			try {
				$payload = $this->redis->run( 'get', $this->key( $key, $group, $this->read_snapshot( $force ) ) );
				$this->load_value( $key, $group, $payload );
			} catch ( \Throwable $error ) {
				$this->fail();
			}
		}
		return parent::get( $key, $group, false, $found );
	}

	public function get_multiple( $keys, $group = 'default', $force = false ) {
		$group = $this->group( $group );
		$values = array();
		$snapshot = null;
		foreach ( array_chunk( $keys, self::READ_BATCH ) as $batch ) {
			$remote = array();
			$valid = array();
			foreach ( $batch as $key ) {
				if ( ! $this->is_valid_key( $key ) ) {
					continue;
				}
				$valid[] = $key;
				if ( $this->persistent( $group, $key ) && ! isset( $this->local_items[ $group ][ $key ] ) && ( $force || ! $this->_exists( $key, $group ) ) ) {
					$remote[] = $key;
				}
			}

			if ( $remote ) {
				try {
					$snapshot = $snapshot ?? $this->read_snapshot( $force );
					$keys_to_fetch = array();
					foreach ( $remote as $key ) {
						$keys_to_fetch[] = $this->key( $key, $group, $snapshot );
					}
					$payloads = $this->redis->run( 'mget', $keys_to_fetch );
					if ( ! is_array( $payloads ) || count( $payloads ) !== count( $remote ) ) {
						throw new \RuntimeException( 'Unexpected object cache response.' );
					}
					foreach ( $remote as $position => $key ) {
						$this->load_value( $key, $group, $payloads[ $position ] );
					}
				} catch ( \Throwable $error ) {
					$this->fail();
				}
			}

			foreach ( $valid as $key ) {
				$values[ $key ] = parent::get( $key, $group );
			}
		}
		return $values;
	}

	public function set( $key, $data, $group = 'default', $expire = 0 ) {
		return $this->store( $key, $data, $group, $expire, '' );
	}

	public function add( $key, $data, $group = 'default', $expire = 0 ) {
		return ! wp_suspend_cache_addition() && $this->store( $key, $data, $group, $expire, 'nx' );
	}

	public function replace( $key, $data, $group = 'default', $expire = 0 ) {
		return $this->store( $key, $data, $group, $expire, 'xx' );
	}

	public function set_multiple( array $data, $group = '', $expire = 0 ) {
		return $this->store_multiple( $data, $this->group( $group ), (int) $expire, '' );
	}

	public function add_multiple( array $data, $group = '', $expire = 0 ) {
		if ( wp_suspend_cache_addition() ) {
			return array_fill_keys( array_keys( $data ), false );
		}
		return $this->store_multiple( $data, $this->group( $group ), (int) $expire, 'nx' );
	}

	private function store_multiple( array $data, string $group, int $expire, string $condition ): array {
		$results = array_fill_keys( array_keys( $data ), false );
		foreach ( array_chunk( $data, self::WRITE_BATCH, true ) as $batch ) {
			// Serialization may execute application code. Keep it outside the state lock.
			$payloads = array();
			foreach ( $batch as $key => $value ) {
				if ( ! $this->persistent( $group, $key ) || isset( $this->local_items[ $group ][ $key ] ) ) {
					$results[ $key ] = $this->store( $key, $value, $group, $expire, $condition );
				} elseif ( $this->is_valid_key( $key ) ) {
					$payloads[ $key ] = $this->encode( $value );
				}
			}
			if ( ! $payloads ) {
				continue;
			}
			$stored = $this->mutate(
				function ( array $snapshot ) use ( $payloads, $group, $expire, $condition ) {
					$commands = array();
					foreach ( $payloads as $key => $payload ) {
						$commands[ $key ] = $this->store_command( $snapshot, $key, $group, $payload, $expire, $condition, false );
					}
					$replies = $this->redis->pipeline( $commands );
					foreach ( $commands as $key => $command ) {
						$replies[ $key ] = $this->store_result( $command[0], $replies[ $key ], $condition, false );
					}
					return $replies;
				}
			);
			foreach ( $payloads as $key => $unused ) {
				$results[ $key ] = $this->remember_store( $key, $batch[ $key ], $group, $condition, $stored[ $key ] ?? null );
			}
		}
		return $results;
	}

	public function delete_multiple( array $keys, $group = '' ) {
		$group = $this->group( $group );
		$results = array();
		foreach ( array_chunk( $keys, self::WRITE_BATCH ) as $batch ) {
			$remote = array();
			$removed = array();
			foreach ( $batch as $key ) {
				if ( ! $this->is_valid_key( $key ) ) {
					$results[ $key ] = false;
					continue;
				}
				unset( $this->local_items[ $group ][ $key ] );
				$results[ $key ] = parent::delete( $key, $group );
				if ( $this->persistent( $group, $key ) ) {
					$remote[] = $key;
					$removed[] = $results[ $key ];
				}
			}
			if ( $remote ) {
				$deleted = $this->mutate(
					function ( array $snapshot ) use ( $remote, $group ) {
						$commands = array();
						foreach ( $remote as $key ) {
							$commands[] = array( 'del', $this->generation_keys( $key, $group, $snapshot ) );
						}
						return $this->redis->pipeline( $commands );
					}
				);
				foreach ( $remote as $index => $key ) {
					$results[ $key ] = ! empty( $deleted[ $index ] ) || $removed[ $index ];
				}
			}
		}
		return $results;
	}

	public function delete( $key, $group = 'default', $deprecated = false ) {
		$group = $this->group( $group );
		if ( ! $this->is_valid_key( $key ) ) {
			return false;
		}
		unset( $this->local_items[ $group ][ $key ] );
		$removed = parent::delete( $key, $group );
		if ( $this->persistent( $group, $key ) ) {
			$deleted = $this->mutate(
				function ( array $snapshot ) use ( $key, $group ) {
					return $this->redis->run( 'del', $this->generation_keys( $key, $group, $snapshot ) );
				}
			);
			return $deleted > 0 || $removed;
		}
		return $removed;
	}

	public function incr( $key, $offset = 1, $group = 'default' ) {
		return $this->counter( $key, (int) $offset, $group, false );
	}

	public function decr( $key, $offset = 1, $group = 'default' ) {
		return $this->counter( $key, (int) $offset, $group, true );
	}

	public function flush() {
		$this->flush_runtime();
		if ( ! $this->redis ) {
			return true;
		}
		$snapshot = $this->state->rotate();
		if ( null === $snapshot ) {
			$this->fail();
			return false;
		}
		$this->snapshot = $snapshot;
		return true;
	}

	public function flush_runtime(): bool {
		$this->local_items = array();
		return parent::flush();
	}

	public function flush_group( $group ) {
		$group = $this->group( $group );
		unset( $this->local_items[ $group ] );
		parent::flush_group( $group );
		if ( $this->persistent( $group ) ) {
			$snapshot = $this->state->rotate( $group );
			if ( null === $snapshot ) {
				return false;
			}
			if ( $snapshot['generation'] !== $this->snapshot['generation'] ) {
				$this->flush_runtime();
				$this->snapshot = $snapshot;
			} else {
				$group_hash = hash( 'sha256', $group );
				$this->snapshot['groups'][ $group_hash ] = $snapshot['groups'][ $group_hash ];
			}
		}
		return true;
	}

	private function store( $key, $data, $group, $expire, string $condition ): bool {
		$group = $this->group( $group );
		if ( ! $this->is_valid_key( $key ) ) {
			return false;
		}

		$local = ! $this->persistent( $group, $key );
		$local_item = isset( $this->local_items[ $group ][ $key ] );
		if ( 'nx' === $condition && ( $local || $local_item ) && $this->_exists( $key, $group ) ) {
			return false;
		}
		if ( 'xx' === $condition && $local && ! $this->_exists( $key, $group ) ) {
			return false;
		}
		if ( $local ) {
			return parent::set( $key, $data, $group );
		}

		$payload = $this->encode( $data );
		$result = $this->mutate(
			function ( array $snapshot ) use ( $key, $group, $condition, $payload, $expire, $local_item ) {
				$command = $this->store_command( $snapshot, $key, $group, $payload, (int) $expire, $condition, $local_item );
				return $this->store_result( $command[0], $this->redis->run( ...$command ), $condition, $local_item );
			}
		);
		return $this->remember_store( $key, $data, $group, $condition, $result );
	}

	private function store_command( array $snapshot, $key, string $group, ?string $payload, int $ttl, string $condition, bool $local_item ): array {
		$keys = $this->generation_keys( $key, $group, $snapshot );
		// A value computed before a flush may be stale. Retain it only in
		// this request and invalidate any newer entry derived from old data.
		if ( null === $payload || count( $keys ) > 1 ) {
			return 'nx' === $condition ? array( 'exists', $keys[0] ) : array( 'del', $keys );
		}
		$options = array( 'ex' => $ttl > 0 ? min( $ttl, self::MAX_TTL ) : self::DEFAULT_TTL );
		if ( '' !== $condition ) {
			// Never overwrite a concurrent write when replacing a request-only value.
			$options[] = 'xx' === $condition && $local_item ? 'nx' : $condition;
		}
		return array( 'set', $keys[0], $payload, $options );
	}

	private function store_result( string $command, $reply, string $condition, bool $local_item ) {
		if ( 'set' === $command ) {
			return $reply ? 'stored' : false;
		}
		if ( ( 'exists' === $command && $reply ) || ( 'xx' === $condition && ! $reply && ! $local_item ) ) {
			return false;
		}
		return 'local';
	}

	private function remember_store( $key, $data, string $group, string $condition, $result ): bool {
		if ( false === $result || ( null === $result && 'xx' === $condition ) ) {
			return false;
		}
		if ( 'local' === $result ) {
			$this->local_items[ $group ][ $key ] = true;
		} else {
			unset( $this->local_items[ $group ][ $key ] );
		}
		if ( 'stored' === $result ) {
			$this->count_stat( $group, 'writes' );
		}
		return parent::set( $key, $data, $group );
	}

	private function counter( $key, int $offset, $group, bool $subtract ) {
		$group = $this->group( $group );
		if ( ! $this->is_valid_key( $key ) ) {
			return false;
		}
		if ( ! $this->persistent( $group, $key ) || isset( $this->local_items[ $group ][ $key ] ) ) {
			return $subtract ? parent::decr( $key, $offset, $group ) : parent::incr( $key, $offset, $group );
		}

		$result = $this->mutate(
			function ( array $snapshot ) use ( $key, $group, $offset, $subtract ) {
				$redis_key = $this->key( $key, $group, $snapshot );
				for ( $attempt = 0; $attempt < 4; $attempt++ ) {
					if ( ! $this->redis->run( 'watch', $redis_key ) ) {
						throw new \RuntimeException( 'Object cache could not watch the key.' );
					}
					$payload = $this->redis->run( 'get', $redis_key );
					if ( ! is_string( $payload ) ) {
						$this->redis->run( 'unwatch' );
						return false;
					}
					// Only numeric scalars are relevant. Do not hydrate objects
					// while inside the state gate or a Redis transaction.
					$old = $this->decode( $payload, false );
					$numeric = is_numeric( $old ) ? $old : 0;
					$next = max( 0, $subtract ? $numeric - $offset : $numeric + $offset );

					if ( ! $this->redis->run( 'multi' ) ) {
						throw new \RuntimeException( 'Object cache could not start a transaction.' );
					}
					$this->redis->run( 'set', $redis_key, serialize( $next ), array( 'keepttl', 'xx' ) );
					$response = $this->redis->run( 'exec' );
					if ( is_array( $response ) && ! empty( $response[0] ) ) {
						return $next;
					}
				}
				return false;
			}
		);

		if ( is_numeric( $result ) ) {
			$this->count_stat( $group, 'writes' );
			parent::set( $key, $result, $group );
			return $result;
		}
		parent::delete( $key, $group );
		return false;
	}

	private function mutate( callable $operation ) {
		try {
			$result = $this->state->current(
				static function ( ?array $snapshot ) use ( $operation ) {
					return $snapshot && ! $snapshot['paused'] ? $operation( $snapshot ) : null;
				}
			);
			if ( null !== $result ) {
				return $result;
			}
		} catch ( \Throwable $error ) {
			// Drop the connection and invalidate the installation below.
		}
		$this->fail();
		return null;
	}

	private function generation_keys( $key, string $group, array $snapshot ): array {
		$active_key = $this->key( $key, $group, $snapshot );
		$original_key = $this->key( $key, $group, $this->snapshot );
		return $active_key === $original_key ? array( $active_key ) : array( $active_key, $original_key );
	}

	private function encode( $value ): ?string {
		if ( is_resource( $value ) || ( is_string( $value ) && strlen( $value ) > self::MAX_BYTES ) ) {
			return null;
		}
		try {
			$payload = serialize( $value );
			return strlen( $payload ) <= self::MAX_BYTES ? $payload : null;
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	private function decode( string $payload, bool $allow_objects = true ) {
		try {
			return @unserialize( $payload, array( 'allowed_classes' => $allow_objects ) );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	private function load_value( $key, string $group, $payload ): void {
		if ( is_string( $payload ) && strlen( $payload ) <= self::MAX_BYTES ) {
			$value = $this->decode( $payload );
			if ( false !== $value || 'b:0;' === $payload ) {
				parent::set( $key, $value, $group );
				$this->count_stat( $group, 'hits' );
				return;
			}
		}
		parent::delete( $key, $group );
		$this->count_stat( $group, 'misses' );
	}

	private function count_stat( string $group, string $counter ): void {
		if ( ! isset( $this->stats[ $group ] ) ) {
			$named = count( $this->stats ) - (int) isset( $this->stats[''] );
			$group = $named < Stats::MAX_GROUPS ? Stats::group( $group ) : '';
			if ( ! isset( $this->stats[ $group ] ) ) {
				$this->stats[ $group ] = array( 'hits' => 0, 'misses' => 0, 'writes' => 0 );
			}
		}
		++$this->stats[ $group ][ $counter ];
	}

	private function group( $group ): string {
		return empty( $group ) ? 'default' : (string) $group;
	}

	private function persistent( string $group, $key = null ): bool {
		// Core updates these aggregate snapshots by reading and replacing the
		// whole array. Concurrent option edits must not persist an older array.
		$option_snapshot = 'options' === $group && in_array( $key, array( 'alloptions', 'notoptions' ), true );
		return null !== $this->redis && ! isset( $this->local_groups[ $group ] ) && ! $option_snapshot;
	}

	private function read_snapshot( bool $force ): array {
		$snapshot = $force ? $this->state->snapshot() : $this->snapshot;
		if ( ! $snapshot || $snapshot['paused'] ) {
			throw new \RuntimeException( 'Persistent object caching is bypassed.' );
		}
		return $snapshot;
	}

	private function key( $key, string $group, array $snapshot ): string {
		$group_hash = hash( 'sha256', $group );
		return Redis_Backend::key_prefix() . $snapshot['generation'] . ':' . $group_hash . ':'
			. ( $snapshot['groups'][ $group_hash ] ?? '0' ) . ':'
			. hash( 'sha256', (string) $key );
	}

	private function fail(): void {
		$this->redis = null;
		$this->flush_runtime();
		if ( ! $this->state->pause() ) {
			error_log( 'TADL Object Cache could not latch its runtime bypass. Set TADL_OBJECT_CACHE_ENABLED to false before further use.' );
		}
	}
}
