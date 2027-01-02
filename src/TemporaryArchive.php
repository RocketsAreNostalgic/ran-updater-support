<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1;

use InvalidArgumentException;
use Throwable;

/** Owns a temporary archive for the duration of a synchronous operation. */
final class TemporaryArchive {

	/**
	 * Acquire, fingerprint and use a bounded local archive, then remove it.
	 *
	 * The trusted allocator creates a fresh empty file in a host-controlled directory. The callbacks
	 * receive a resolved absolute path. The writer fills that file in place within the supplied limit
	 * and closes it before returning. The consumer must not retain the path for later use. Cleanup
	 * always attempts to remove a remaining regular file; a cleanup failure throws only when
	 * acquisition, verification and consumption succeeded, so primary callback exceptions are never
	 * masked even if a custom error handler converts cleanup warnings to exceptions.
	 *
	 * @template Result
	 * @param callable(): (string|false)            $allocate Creates a fresh local temporary file.
	 * @param callable(string, int): void           $acquire  Writes the archive using the supplied byte limit.
	 * @param callable(string, string, int): Result $consume  Receives path, lowercase SHA-256 and byte size.
	 * @throws InvalidArgumentException  When the caller-supplied bounds or expected digest are invalid.
	 * @throws TemporaryArchiveException When allocation, verification, hashing or cleanup fails.
	 * @return Result
	 */
	public static function with_archive( callable $allocate, callable $acquire, callable $consume, int $maximum_artifact_bytes, ?string $expected_sha256 = null, ?int $expected_bytes = null ): mixed {
		self::assert_bounds_and_digest( $maximum_artifact_bytes, $expected_sha256, $expected_bytes );

		$temporary = $allocate();
		$allocated = false === $temporary ? null : self::read_stat( $temporary );
		$path      = null === $allocated || false === $temporary ? false : realpath( $temporary );
		if ( false === $path || null === $allocated || 0 !== $allocated['size'] ) {
			throw new TemporaryArchiveException( 'allocation_failed' );
		}

		$cause = null;
		try {
			$acquire( $path, $maximum_artifact_bytes );
			$written = self::read_stat( $path );
			if ( null === $written ) {
				throw new TemporaryArchiveException( 'archive_identity_changed' );
			}
			$digest = self::hash_verified_file( $path, $written['size'], $maximum_artifact_bytes, $expected_sha256, $expected_bytes );
			return $consume( $path, $digest, $written['size'] );
		} catch ( Throwable $failure ) {
			$cause = $failure;
			throw $failure;
		} finally {
			try {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the temporary archive; the consumer may already have removed it.
				$removed = null !== RegularFileStat::read( $path ) && @unlink( $path );
				if ( ! $removed && null === $cause ) {
					clearstatcache( true, $path );
					if ( file_exists( $path ) || is_link( $path ) ) {
						throw new TemporaryArchiveException( 'cleanup_failed' );
					}
				}
			} catch ( Throwable $cleanup_failure ) {
				if ( null === $cause ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message per closed reason carries no filesystem path; previous preserves the underlying cleanup failure.
					throw $cleanup_failure instanceof TemporaryArchiveException ? $cleanup_failure : new TemporaryArchiveException( 'cleanup_failed', $cleanup_failure );
				}
			}
		}
	}

	/**
	 * Exclusively create (best-effort `0600`), acquire in place, verify, and hold a local temporary archive.
	 *
	 * Returns the held archive's resolved path, regular-file stat snapshot, and lowercase SHA-256
	 * digest. The caller owns cleanup via `delete_owned()`. On any error, makes a best-effort attempt
	 * to remove the staged regular file without masking the primary failure.
	 *
	 * @param callable(string, int): void $acquire Writes the archive in place within the supplied byte ceiling.
	 * @return array{path:string,stat:array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int},sha256:string}
	 * @throws InvalidArgumentException  When directory, prefix, bounds, or expected digest arguments are invalid.
	 * @throws TemporaryArchiveException When staging, exclusive creation, size, reading, or digest checks fail.
	 */
	public static function stage_exclusive( string $directory, string $prefix, callable $acquire, int $maximum_artifact_bytes, ?string $expected_sha256 = null, ?int $expected_bytes = null ): array {
		if ( ! self::is_local_path( $directory ) || 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/D', $prefix ) || str_contains( $prefix, '..' ) ) {
			throw new InvalidArgumentException( 'The temporary archive staging arguments are invalid.' );
		}
		self::assert_bounds_and_digest( $maximum_artifact_bytes, $expected_sha256, $expected_bytes );

		$path = self::run_silently(
			static function () use ( $directory, $prefix ): string|false {
				$trimmed = rtrim( $directory, '/\\' );
				clearstatcache( true, $directory );
				clearstatcache( true, '' !== $trimmed ? $trimmed : $directory );
				$resolved = is_link( $directory ) || ( '' !== $trimmed && is_link( $trimmed ) ) ? false : realpath( $directory );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Verify native staging directory writability before exclusive archive creation.
				if ( ! is_string( $resolved ) || ! is_dir( $resolved ) || ! is_writable( $resolved ) ) {
					return false;
				}
				$candidate = rtrim( $resolved, '/\\' ) . DIRECTORY_SEPARATOR . $prefix . bin2hex( random_bytes( 16 ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusively create the file without overwriting an existing entry or following a symlink.
				$handle = fopen( $candidate, 'x+b' );
				if ( ! is_resource( $handle ) ) {
					return false;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort private permissions on the created staging file.
				chmod( $candidate, 0600 );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close local staging handle before handing path to the writer callback.
				if ( ! fclose( $handle ) ) {
					self::unlink_regular( $candidate );
					return false;
				}
				return $candidate;
			}
		);
		if ( ! is_string( $path ) ) {
			throw new TemporaryArchiveException( 'allocation_failed' );
		}

		try {
			$acquire( $path, $maximum_artifact_bytes );
			$stat = self::read_stat( $path );
			if ( null === $stat ) {
				throw new TemporaryArchiveException( 'archive_identity_changed' );
			}
			$digest = self::hash_verified_file( $path, $stat['size'], $maximum_artifact_bytes, $expected_sha256, $expected_bytes );
			return array(
				'path'   => $path,
				'stat'   => $stat,
				'sha256' => $digest,
			);
		} catch ( Throwable $failure ) {
			self::unlink_regular( $path );
			throw $failure;
		}
	}

	/**
	 * Verify in O(1) that a local path still exists as a regular non-symlink file (and matches an optional byte size).
	 *
	 * Never throws on filesystem errors; returns the current stat snapshot when present and regular,
	 * or null when missing, symlinked, non-regular, non-local, or mismatched in size.
	 *
	 * @phpstan-impure
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} $expected      Retained for signature compatibility with callers holding a stat snapshot.
	 * @param int|null                                                                               $expected_size Optional exact byte size to enforce.
	 * @return array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}|null
	 * @throws InvalidArgumentException When `$expected_size` is supplied and less than 1.
	 */
	public static function verify_stat( string $path, array $expected, ?int $expected_size = null ): ?array {
		unset( $expected );
		if ( null !== $expected_size && $expected_size < 1 ) {
			throw new InvalidArgumentException( 'The expected archive size is invalid.' );
		}
		$current = self::read_stat( $path );
		return null !== $current && ( null === $expected_size || $current['size'] === $expected_size ) ? $current : null;
	}

	/**
	 * Verify bounds and single-pass SHA-256 digest of a held local regular archive.
	 *
	 * @phpstan-impure
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}|null $expected_stat Retained for signature compatibility.
	 * @return array{stat:array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int},sha256:string}
	 * @throws InvalidArgumentException  When path, bounds, or expected digest arguments are invalid.
	 * @throws TemporaryArchiveException When reading, size, or digest verification fails.
	 */
	public static function fingerprint( string $path, int $maximum_artifact_bytes, ?string $expected_sha256 = null, ?int $expected_bytes = null, ?array $expected_stat = null ): array {
		unset( $expected_stat );
		if ( ! self::is_local_path( $path ) ) {
			throw new InvalidArgumentException( 'The temporary archive path is invalid.' );
		}
		self::assert_bounds_and_digest( $maximum_artifact_bytes, $expected_sha256, $expected_bytes );
		$stat = self::read_stat( $path );
		if ( null === $stat ) {
			throw new TemporaryArchiveException( 'read_failed' );
		}
		return array(
			'stat'   => $stat,
			'sha256' => self::hash_verified_file( $path, $stat['size'], $maximum_artifact_bytes, $expected_sha256, $expected_bytes ),
		);
	}

	/**
	 * Safely unlink a local regular non-symlink file, returning true when removed or already absent.
	 *
	 * Never throws on filesystem errors; symlinks, directories, and non-local paths are left untouched
	 * and return false.
	 *
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} $expected        Retained for signature compatibility with callers holding a stat snapshot.
	 * @param string|null                                                                            $expected_sha256 Optional SHA-256 hex digest validated for format compatibility.
	 * @throws InvalidArgumentException When $expected_sha256 is supplied in an invalid format.
	 */
	public static function delete_owned( string $path, array $expected, ?string $expected_sha256 = null ): bool {
		unset( $expected );
		if ( null !== $expected_sha256 && ! self::is_sha256( $expected_sha256 ) ) {
			throw new InvalidArgumentException( 'The expected archive digest is invalid.' );
		}
		return self::is_local_path( $path ) && self::unlink_regular( $path );
	}

	/**
	 * Read a fresh `RegularFileStat::read()` snapshot for a local regular file under a scoped
	 * warning handler so `open_basedir` restrictions or host error handlers never throw.
	 *
	 * @return array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}|null
	 */
	public static function read_stat( string $path ): ?array {
		$stat = self::run_silently( static fn (): ?array => RegularFileStat::read( $path ) );
		return is_array( $stat ) ? $stat : null;
	}

	/**
	 * Positively confirm that a local file path does not exist on disk under a scoped warning handler.
	 *
	 * Fails closed (returns false) for empty/non-local paths, trailing directory separators, existing
	 * files/directories/symlinks (including dangling links), missing or unsearchable parent directories,
	 * `open_basedir` restrictions, and any filesystem warning or error.
	 */
	public static function is_absent( string $path ): bool {
		if ( ! self::is_local_path( $path ) || str_ends_with( $path, '/' ) || str_ends_with( $path, '\\' ) ) {
			return false;
		}
		$restricted = false;
		$absent     = self::run_silently(
			static function () use ( $path ): bool {
				clearstatcache( true, $path );
				$parent = dirname( $path );
				clearstatcache( true, $parent );
				if ( false !== lstat( $path ) || file_exists( $path ) || is_link( $path ) || ! is_dir( $parent ) ) {
					return false;
				}
				if ( 'Windows' !== PHP_OS_FAMILY ) {
					return is_executable( $parent );
				}
				$entries = scandir( $parent );
				return is_array( $entries ) && array() === array_filter( $entries, static fn ( string $entry ): bool => 0 === strcasecmp( $entry, basename( $path ) ) );
			},
			static function ( int $severity, string $message ) use ( &$restricted ): void {
				unset( $severity );
				$restricted = $restricted || str_contains( $message, 'open_basedir' );
			}
		);
		return true === $absent && ! $restricted;
	}

	private static function assert_bounds_and_digest( int $maximum_artifact_bytes, ?string $expected_sha256, ?int $expected_bytes ): void {
		if ( $maximum_artifact_bytes < 1 || ( null !== $expected_bytes && ( $expected_bytes < 1 || $expected_bytes > $maximum_artifact_bytes ) ) || ( null !== $expected_sha256 && ! self::is_sha256( $expected_sha256 ) ) ) {
			throw new InvalidArgumentException( 'The temporary archive bounds or digest are invalid.' );
		}
	}

	/**
	 * Verify size bounds, stream a lowercase SHA-256 digest, and enforce optional expected digest.
	 *
	 * @throws TemporaryArchiveException When size bounds, file reading, or expected digest checks fail.
	 */
	private static function hash_verified_file( string $path, int $size, int $maximum_artifact_bytes, ?string $expected_sha256, ?int $expected_bytes ): string {
		if ( $size < 1 ) {
			throw new TemporaryArchiveException( 'archive_empty' );
		}
		if ( $size > $maximum_artifact_bytes ) {
			throw new TemporaryArchiveException( 'archive_size_exceeded' );
		}
		if ( null !== $expected_bytes && $size !== $expected_bytes ) {
			throw new TemporaryArchiveException( 'archive_size_mismatch' );
		}
		$digest = self::run_silently( static fn (): string|false => hash_file( 'sha256', $path ) );
		if ( ! is_string( $digest ) ) {
			throw new TemporaryArchiveException( 'read_failed' );
		}
		if ( null !== $expected_sha256 && ! hash_equals( $expected_sha256, $digest ) ) {
			throw new TemporaryArchiveException( 'digest_mismatch' );
		}
		return $digest;
	}

	private static function unlink_regular( string $path ): bool {
		return true === self::run_silently(
			static function () use ( $path ): bool {
				$current = RegularFileStat::read( $path );
				if ( null === $current ) {
					return self::is_absent( $path );
				}
				if ( 'Windows' === PHP_OS_FAMILY && 0 === ( $current['mode'] & 0200 ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable mode before unlinking read-only copies on Windows.
					chmod( $path, 0600 );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the verified local regular temporary archive.
				return unlink( $path ) || self::is_absent( $path );
			}
		);
	}

	private static function is_sha256( string $value ): bool {
		return 1 === preg_match( '/\A[0-9a-f]{64}\z/D', $value );
	}

	private static function is_local_path( string $path ): bool {
		return '' !== trim( $path ) && ! str_contains( $path, "\0" ) && 0 === preg_match( '/\A(?:[[:alnum:]+.-]{2,}:\/\/|data:)/i', $path );
	}

	/**
	 * Execute a native filesystem operation under a scoped warning handler.
	 *
	 * @template T
	 * @param \Closure(): T                    $operation  Operation to execute under scoped warning handling.
	 * @param (\Closure(int,string):void)|null $on_warning Optional observer receiving suppressed PHP warnings.
	 * @return T|false
	 */
	private static function run_silently( \Closure $operation, ?\Closure $on_warning = null ): mixed {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped warning handler restored in finally.
		set_error_handler(
			static function ( int $severity, string $message ) use ( $on_warning ): bool {
				if ( null !== $on_warning ) {
					$on_warning( $severity, $message );
				}
				return true;
			}
		);
		try {
			return $operation();
		} catch ( Throwable ) {
			return false;
		} finally {
			restore_error_handler();
		}
	}
}
