<?php
/**
 * Bounded recent Redis activity for this WordPress installation.
 */

namespace TADL\ObjectCache;

defined( 'ABSPATH' ) || exit;

final class Stats {
	public const MAX_GROUPS = 32;
	private const MAX_SUMMARY_GROUPS = 128;
	private const MAX_BYTES = 1048576;
	private const MAX_LINE_BYTES = 8192;
	private const WINDOW = 86400;
	private const FILE = '/.tadl-object-cache-stats.php';
	private const PREFIX = '<?php exit; ?>';
	private const COUNTS = array( 'hits' => 0, 'misses' => 0, 'writes' => 0 );

	public static function group( string $group ): string {
		return preg_match( '/\A[A-Za-z][A-Za-z0-9_.-]{0,63}\z/', $group ) ? $group : '';
	}

	/** Write one sample without waiting behind another writer or the settings page. */
	public static function record( string $directory, array $groups ): void {
		if ( ! $groups || ! self::usable_directory( $directory ) ) {
			return;
		}
		$groups = self::rows( $groups );
		if ( ! $groups ) {
			return;
		}
		// A leading newline keeps a partially written sample from consuming the next one.
		$record = "\n" . json_encode( array( time(), $groups ) );
		if ( strlen( $record ) > self::MAX_LINE_BYTES ) {
			return;
		}
		$path = $directory . self::FILE;
		$file = self::open( $path, 'c+b', LOCK_EX );
		if ( ! is_resource( $file ) ) {
			return;
		}
		try {
			self::append( $file, $path, $record );
		} finally {
			fclose( $file );
		}
	}

	/** Read a bounded snapshot, releasing the lock before decoding it. */
	public static function summary( string $directory ): ?array {
		if ( ! self::usable_directory( $directory ) ) {
			return null;
		}
		$path = $directory . self::FILE;
		$summary = self::COUNTS + array( 'first' => 0, 'last' => 0, 'requests' => 0, 'groups' => array() );
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return is_writable( $directory ) ? $summary : null;
		}
		$file = self::open( $path, 'rb', LOCK_SH );
		if ( ! is_resource( $file ) ) {
			return null;
		}
		try {
			$data = @stream_get_contents( $file, self::MAX_BYTES + 1 );
		} finally {
			fclose( $file );
		}
		$prefix = self::PREFIX . "\n";
		if ( ! is_string( $data ) || strlen( $data ) > self::MAX_BYTES || 0 !== strpos( $data, $prefix ) ) {
			return null;
		}

		$now = time();
		foreach ( explode( "\n", substr( $data, strlen( $prefix ) ) ) as $line ) {
			$record = '' !== $line && strlen( $line ) < self::MAX_LINE_BYTES ? json_decode( $line, true, 8 ) : null;
			$time = $record[0] ?? null;
			if ( ! is_int( $time ) || $time < $now - self::WINDOW || $time > $now || ! is_array( $record[1] ?? null ) ) {
				continue;
			}
			$groups = self::rows( $record[1] );
			if ( ! $groups ) {
				continue;
			}
			++$summary['requests'];
			$summary['first'] = $summary['first'] ? min( $summary['first'], $time ) : $time;
			$summary['last'] = max( $summary['last'], $time );
			foreach ( $groups as $name => $row ) {
				$name = isset( $summary['groups'][ $name ] ) || count( $summary['groups'] ) < self::MAX_SUMMARY_GROUPS ? $name : '';
				$summary['groups'][ $name ] = self::add( $summary['groups'][ $name ] ?? self::COUNTS, $row );
				$summary = self::add( $summary, $row );
			}
		}
		$summary['groups'] = self::ordered_groups( $summary['groups'] );
		return $summary;
	}

	private static function usable_directory( string $directory ): bool {
		return '' !== $directory && is_dir( $directory ) && ! is_link( $directory );
	}

	private static function open( string $path, string $mode, int $lock ) {
		if ( is_link( $path ) || ( file_exists( $path ) && ! is_file( $path ) ) ) {
			return null;
		}
		$file = @fopen( $path, $mode );
		if ( ! is_resource( $file ) ) {
			return null;
		}
		if ( ! @flock( $file, $lock | LOCK_NB ) ) {
			fclose( $file );
			return null;
		}
		return $file;
	}

	private static function append( $file, string $path, string $record ): void {
		if ( 0 !== @fseek( $file, 0, SEEK_END ) ) {
			return;
		}
		$size = @ftell( $file );
		if ( false === $size ) {
			return;
		}
		if ( $size <= strlen( self::PREFIX ) ) {
			if ( ! @ftruncate( $file, 0 ) || 0 !== @fseek( $file, 0 ) ) {
				return;
			}
			@chmod( $path, 0600 );
			$record = self::PREFIX . $record;
		} elseif ( $size + strlen( $record ) > self::MAX_BYTES ) {
			$record = self::rotate( $file, $size, $record );
		}
		if ( '' !== $record ) {
			@fwrite( $file, $record );
		}
	}

	/** Keep the recent half of the log when it reaches its size limit. */
	private static function rotate( $file, int $size, string $record ): string {
		if ( $size > self::MAX_BYTES || 0 !== @fseek( $file, intdiv( $size, 2 ) ) ) {
			return '';
		}
		$recent = @stream_get_contents( $file, self::MAX_BYTES );
		$newline = is_string( $recent ) ? strpos( $recent, "\n" ) : false;
		$start = strlen( self::PREFIX );
		if ( ! @ftruncate( $file, $start ) || 0 !== @fseek( $file, $start ) ) {
			return '';
		}
		return ( false !== $newline ? substr( $recent, $newline ) : '' ) . $record;
	}

	private static function rows( array $groups ): array {
		$rows = array();
		foreach ( array_slice( $groups, 0, self::MAX_GROUPS + 1, true ) as $name => $row ) {
			if ( ! is_string( $name ) || $name !== self::group( $name ) || ! is_array( $row ) ) {
				continue;
			}
			$counts = self::COUNTS;
			foreach ( $counts as $field => $unused ) {
				$count = $row[ $field ] ?? null;
				if ( ! is_int( $count ) || $count < 0 ) {
					continue 2;
				}
				$counts[ $field ] = $count;
			}
			if ( $counts !== self::COUNTS ) {
				$rows[ $name ] = $counts;
			}
		}
		return $rows;
	}

	private static function add( array $counts, array $row ): array {
		foreach ( $row as $name => $count ) {
			$counts[ $name ] += min( $count, PHP_INT_MAX - $counts[ $name ] );
		}
		return $counts;
	}

	private static function ordered_groups( array $groups ): array {
		$other = $groups[''] ?? self::COUNTS;
		unset( $groups[''] );
		uasort(
			$groups,
			static function ( array $first, array $second ): int {
				return array_sum( $second ) <=> array_sum( $first );
			}
		);
		foreach ( array_slice( $groups, self::MAX_GROUPS, null, true ) as $name => $row ) {
			$other = self::add( $other, $row );
			unset( $groups[ $name ] );
		}
		if ( $other !== self::COUNTS ) {
			$groups[''] = $other;
		}
		return $groups;
	}
}
