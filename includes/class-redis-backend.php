<?php
/**
 * One bounded connection to a trusted local Redis service.
 */

namespace TADL\ObjectCache;

defined( 'ABSPATH' ) || exit;

final class Redis_Backend {
	private const TIMEOUT = 0.15;
	private $connection;

	public static function uses_local_defaults(): bool {
		return ! defined( 'TADL_OBJECT_CACHE_HOST' ) && ! defined( 'TADL_OBJECT_CACHE_PORT' )
			&& ! defined( 'TADL_OBJECT_CACHE_PREFIX' ) && ! defined( 'TADL_OBJECT_CACHE_DATABASE' )
			&& ! defined( 'TADL_OBJECT_CACHE_USERNAME' ) && ! defined( 'TADL_OBJECT_CACHE_PASSWORD' );
	}

	public static function enabled(): bool {
		return defined( 'TADL_OBJECT_CACHE_ENABLED' )
			? true === TADL_OBJECT_CACHE_ENABLED
			: self::uses_local_defaults();
	}

	public static function key_prefix(): string {
		$prefix = defined( 'TADL_OBJECT_CACHE_PREFIX' ) ? TADL_OBJECT_CACHE_PREFIX : 'local';
		return 'tadl:' . $prefix . ':' . substr( hash( 'sha256', WP_CONTENT_DIR ), 0, 16 ) . ':';
	}

	public static function state(): State {
		$path = defined( 'TADL_OBJECT_CACHE_STATE_DIR' ) ? TADL_OBJECT_CACHE_STATE_DIR : WP_CONTENT_DIR . '/tadl-object-cache-state';
		if ( ! is_string( $path ) || ! preg_match( '#\A/[^\x00-\x1f\x7f]+\z#', $path ) ) {
			$path = '';
		}
		return new State( rtrim( $path, '/' ) );
	}

	public static function configured(): bool {
		return self::enabled() && ! is_multisite()
			&& class_exists( '\Redis', false )
			&& ( self::uses_local_defaults() || (
				defined( 'TADL_OBJECT_CACHE_PREFIX' ) && is_string( TADL_OBJECT_CACHE_PREFIX )
				&& preg_match( '/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}\z/', TADL_OBJECT_CACHE_PREFIX )
				&& defined( 'TADL_OBJECT_CACHE_DATABASE' ) && is_int( TADL_OBJECT_CACHE_DATABASE )
				&& TADL_OBJECT_CACHE_DATABASE >= 0 && TADL_OBJECT_CACHE_DATABASE <= 255
			) );
	}

	public function __construct() {
		if ( ! self::configured() ) {
			throw new \RuntimeException( 'Object cache configuration is unavailable.' );
		}
		$host = defined( 'TADL_OBJECT_CACHE_HOST' ) ? TADL_OBJECT_CACHE_HOST : '127.0.0.1';
		$port = defined( 'TADL_OBJECT_CACHE_PORT' ) ? TADL_OBJECT_CACHE_PORT : 6379;
		if ( ! in_array( $host, array( '127.0.0.1', '::1' ), true ) || ! is_int( $port ) || $port < 1 || $port > 65535 ) {
			throw new \RuntimeException( 'Object cache requires a loopback Redis endpoint.' );
		}
		$this->connection = new \Redis();
		if ( ! @$this->connection->connect( $host, $port, self::TIMEOUT, null, 0, self::TIMEOUT ) ) {
			throw new \RuntimeException( 'Object cache could not connect.' );
		}

		if ( defined( 'TADL_OBJECT_CACHE_PASSWORD' ) ) {
			$password = TADL_OBJECT_CACHE_PASSWORD;
			$username = defined( 'TADL_OBJECT_CACHE_USERNAME' ) ? TADL_OBJECT_CACHE_USERNAME : 'default';
			if ( ! is_string( $password ) || '' === $password || ! is_string( $username ) || '' === $username || ! $this->run( 'auth', array( $username, $password ) ) ) {
				throw new \RuntimeException( 'Object cache authentication failed.' );
			}
		} elseif ( defined( 'TADL_OBJECT_CACHE_USERNAME' ) ) {
			throw new \RuntimeException( 'Object cache credentials are incomplete.' );
		}
		$database = defined( 'TADL_OBJECT_CACHE_DATABASE' ) ? TADL_OBJECT_CACHE_DATABASE : 0;
		if ( ! $this->run( 'select', $database ) || ! $this->run( 'ping' ) ) {
			throw new \RuntimeException( 'Object cache database is unavailable.' );
		}
	}

	/** Check access to our keys before publishing the drop-in. */
	public function probe(): bool {
		$key = self::key_prefix() . 'setup:' . bin2hex( random_bytes( 16 ) );
		if ( ! $this->run( 'set', $key, 'ready', array( 'ex' => 30 ) ) ) {
			return false;
		}
		try {
			$readable = 'ready' === $this->run( 'get', $key );
		} finally {
			$deleted = 1 === $this->run( 'del', $key );
		}
		return $readable && $deleted;
	}

	/** Execute a bounded set of independent writes in one round trip. */
	public function pipeline( array $commands ): array {
		$pipeline = $this->run( 'multi', \Redis::PIPELINE );
		foreach ( $commands as $command ) {
			$method = array_shift( $command );
			if ( false === $pipeline->$method( ...$command ) ) {
				throw new \RuntimeException( 'Could not queue an object cache command.' );
			}
		}
		$results = $this->run( 'exec' );
		if ( ! is_array( $results ) || count( $results ) !== count( $commands ) ) {
			throw new \RuntimeException( 'Unexpected object cache response.' );
		}
		return array_combine( array_keys( $commands ), $results );
	}

	public function run( string $command, ...$args ) {
		$this->connection->clearLastError();
		$result = @$this->connection->$command( ...$args );
		if ( $this->connection->getLastError() ) {
			// The Redis error could contain configuration or key details.
			throw new \RuntimeException( 'Object cache command failed.' );
		}
		return $result;
	}
}
