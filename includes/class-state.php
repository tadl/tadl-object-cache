<?php
/**
 * Shared cache generations and outage latch for local PHP workers.
 */

namespace TADL\ObjectCache;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-stats.php';

final class State {
	private const PREFIX = "<?php exit; ?>\n";
	private const MAX_RECORD = 32768;
	private const MAX_GROUPS = 256;

	private $directory;
	private $lease;

	public function __construct( string $directory ) {
		$this->directory = $directory;
	}

	public function record_stats( array $groups ): void {
		try {
			Stats::record( $this->directory, $groups );
		} catch ( \Throwable $error ) {
			// Statistics are best effort, even with a custom PHP error handler.
		}
	}

	public function stats_summary(): ?array {
		try {
			return Stats::summary( $this->directory );
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	public function prepare(): bool {
		if ( '' === $this->directory ) {
			return false;
		}
		if ( ! is_dir( $this->directory ) && ! @mkdir( $this->directory, 0700, true ) && ! is_dir( $this->directory ) ) {
			return false;
		}
		return ! is_link( $this->directory ) && is_writable( $this->directory );
	}

	/**
	 * Take a shared lease until shutdown. Recovery must wait for requests that
	 * could write to WordPress while the object cache was unavailable.
	 */
	public function begin(): ?array {
		return $this->locked(
			LOCK_EX,
			function (): ?array {
				$snapshot = $this->read();
				if ( ! is_resource( $this->lease ) ) {
					if ( $snapshot && $snapshot['resume_requested'] ) {
						$exclusive = $this->open_lock( 'requests', LOCK_EX | LOCK_NB );
						if ( is_resource( $exclusive ) ) {
							try {
								$snapshot = $this->save( $this->fresh( false, $snapshot['local'] ?? false ) );
							} finally {
								fclose( $exclusive );
							}
						}
					}
					$this->lease = $this->open_lock( 'requests', LOCK_SH | LOCK_NB );
				}
				return is_resource( $this->lease ) ? $snapshot : null;
			}
		);
	}

	public function pause(): bool {
		return true === $this->locked(
			LOCK_EX,
			function (): bool {
				$current = $this->read();
				return ( $current && $current['paused'] && ! $current['resume_requested'] )
					|| null !== $this->save( $this->fresh( true, $current['local'] ?? false ) );
			}
		);
	}

	/** Rotate only this installation's active generation or one of its groups. */
	public function rotate( ?string $group = null ): ?array {
		return $this->locked(
			LOCK_EX,
			function () use ( $group ): ?array {
				$current = $this->read();
				if ( ! $current || $current['paused'] ) {
					return null;
				}
				if ( null === $group ) {
					return $this->save( $this->fresh( false, $current['local'] ?? false ) );
				}
				$group = hash( 'sha256', $group );
				if ( ! isset( $current['groups'][ $group ] ) && count( $current['groups'] ) >= self::MAX_GROUPS ) {
					// Keep the state bounded without expanding a group flush to a site flush.
					return null;
				}
				$current['groups'][ $group ] = bin2hex( random_bytes( 16 ) );
				return $this->save( $current );
			}
		);
	}

	/** Keep the generation stable while an object is being persisted or invalidated. */
	public function current( callable $operation ) {
		return $this->locked(
			LOCK_SH,
			function () use ( $operation ) {
				return $operation( $this->read() );
			}
		);
	}

	public function snapshot(): ?array {
		return $this->current(
			static function ( ?array $snapshot ): ?array {
				return $snapshot;
			}
		);
	}

	/** Allow bootstrapping requests to reopen caching after all leases drain. */
	public function request_resume( bool $local ): bool {
		return true === $this->locked(
			LOCK_EX,
			function () use ( $local ): bool {
				// On first install, this request booted before the loader existed.
				if ( ! is_resource( $this->lease ) ) {
					$this->lease = $this->open_lock( 'requests', LOCK_SH | LOCK_NB );
				}
				if ( ! is_resource( $this->lease ) ) {
					return false;
				}
				$snapshot = $this->fresh( true, $local );
				$snapshot['resume_requested'] = true;
				return null !== $this->save( $snapshot );
			}
		);
	}

	/** Take the short-lived state lock. The request lease has its own lock. */
	private function locked( int $mode, callable $operation ) {
		if ( ! is_dir( $this->directory ) || is_link( $this->directory ) ) {
			return null;
		}
		$gate = $this->open_lock( 'state-lock', $mode );
		if ( ! is_resource( $gate ) ) {
			return null;
		}
		try {
			return $operation();
		} catch ( \Exception $error ) {
			return null;
		} finally {
			fclose( $gate );
		}
	}

	private function path( string $name ): string {
		return $this->directory . '/.tadl-object-cache-' . $name . '.php';
	}

	private function open_lock( string $name, int $mode ) {
		$path = $this->path( $name );
		if ( is_link( $path ) ) {
			return null;
		}
		$file = @fopen( $path, 'c+b' );
		if ( ! is_resource( $file ) ) {
			return null;
		}
		if ( ! @flock( $file, $mode ) ) {
			fclose( $file );
			return null;
		}
		return $file;
	}

	private function read(): ?array {
		$path = $this->path( 'state' );
		if ( is_link( $path ) ) {
			return null;
		}
		$record = @file_get_contents( $path, false, null, 0, self::MAX_RECORD + 1 );
		if ( ! is_string( $record ) || strlen( $record ) > self::MAX_RECORD || 0 !== strpos( $record, self::PREFIX ) ) {
			return null;
		}
		$state = json_decode( substr( $record, strlen( self::PREFIX ) ), true );
		if ( ! is_array( $state ) || ! is_bool( $state['paused'] ?? null ) || ! is_bool( $state['resume_requested'] ?? null )
			|| ! is_bool( $state['local'] ?? false )
			|| ! self::token( $state['generation'] ?? null )
			|| ! is_array( $state['groups'] ?? null ) || count( $state['groups'] ) > self::MAX_GROUPS
		) {
			return null;
		}
		foreach ( $state['groups'] as $group => $generation ) {
			if ( ! is_string( $group ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $group ) || ! self::token( $generation ) ) {
				return null;
			}
		}
		return $state;
	}

	public static function token( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A[a-f0-9]{32}\z/', $value );
	}

	private function fresh( bool $paused, bool $local ): array {
		return array(
			'paused' => $paused,
			'resume_requested' => false,
			'local' => $local,
			'generation' => bin2hex( random_bytes( 16 ) ),
			'groups' => array(),
		);
	}

	private function save( array $state ): ?array {
		$path = $this->path( 'state' );
		if ( is_link( $path ) ) {
			return null;
		}
		$file = @fopen( $path, 'c+b' );
		if ( ! is_resource( $file ) ) {
			return null;
		}
		@chmod( $path, 0600 );
		$record = self::PREFIX . json_encode( $state );
		$success = @fwrite( $file, $record ) === strlen( $record ) && @fflush( $file ) && @ftruncate( $file, strlen( $record ) );
		fclose( $file );
		return $success ? $state : null;
	}
}
