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
	 * The trusted allocator creates a fresh empty file in a host-controlled
	 * directory. The callbacks receive a resolved absolute path. The writer
	 * fills that file in place, enforces the supplied limit while writing, and
	 * closes it before returning; `(dev, ino)` custody assumes the trusted
	 * writer honors this in-place write contract rather than unlinking and
	 * recreating the path. The consumer may inspect or consume the file during
	 * the callback. It must not retain the path for later use. A supplied size
	 * or digest is compared before handoff. Cleanup always attempts to remove
	 * the owned file; a cleanup failure throws only when acquisition,
	 * verification and consumption succeeded, so primary callback exceptions are
	 * never masked even if a custom error handler converts cleanup warnings to
	 * exceptions. Where the host reports no inode number, cleanup removes the
	 * path only if it still matches the last verified metadata and digest (or
	 * the untouched empty allocation). Otherwise it is left in place.
	 *
	 * @template Result
	 * @param callable(): (string|false)            $allocate Creates a fresh local temporary file.
	 * @param callable(string, int): void           $acquire  Writes the archive using the supplied byte limit.
	 * @param callable(string, string, int): Result $consume  Receives path, lowercase SHA-256 and byte size.
	 * @throws InvalidArgumentException  When the caller-supplied bounds or expected digest are invalid.
	 * @throws TemporaryArchiveException When allocation, verification, hashing or cleanup fails.
	 * @return Result
	 */
	public static function with_archive(
		callable $allocate,
		callable $acquire,
		callable $consume,
		int $maximum_artifact_bytes,
		?string $expected_sha256 = null,
		?int $expected_bytes = null
	): mixed {
		if (
			$maximum_artifact_bytes < 1
			|| ( null !== $expected_bytes && ( $expected_bytes < 1 || $expected_bytes > $maximum_artifact_bytes ) )
			|| ( null !== $expected_sha256 && 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $expected_sha256 ) )
		) {
			throw new InvalidArgumentException( 'The temporary archive bounds or digest are invalid.' );
		}

		$temporary = $allocate();
		$allocated = false === $temporary ? null : RegularFileStat::read( $temporary );
		$path      = null === $allocated || false === $temporary ? false : realpath( $temporary );
		if ( false === $path || null === $allocated || 0 !== $allocated['size'] ) {
			throw new TemporaryArchiveException( 'allocation_failed' );
		}

		$cause        = null;
		$owned        = $allocated;
		$owned_sha256 = null;
		try {
			$acquire( $path, $maximum_artifact_bytes );
			$written = RegularFileStat::read( $path );
			if ( null === $written || $written['dev'] !== $allocated['dev'] || $written['ino'] !== $allocated['ino'] ) {
				throw new TemporaryArchiveException( 'archive_identity_changed' );
			}
			if ( $written['size'] < 1 ) {
				throw new TemporaryArchiveException( 'archive_empty' );
			}
			if ( $written['size'] > $maximum_artifact_bytes ) {
				throw new TemporaryArchiveException( 'archive_size_exceeded' );
			}
			if ( null !== $expected_bytes && $written['size'] !== $expected_bytes ) {
				throw new TemporaryArchiveException( 'archive_size_mismatch' );
			}

			$digest   = self::digest( $path, $written );
			$verified = RegularFileStat::read( $path );
			if ( $verified !== $written ) {
				throw new TemporaryArchiveException( 'archive_identity_changed' );
			}
			$owned        = $written;
			$owned_sha256 = $digest;
			if ( null !== $expected_sha256 && ! hash_equals( $expected_sha256, $digest ) ) {
				throw new TemporaryArchiveException( 'digest_mismatch' );
			}

			return $consume( $path, $digest, $written['size'] );
		} catch ( Throwable $failure ) {
			$cause = $failure;
			throw $failure;
		} finally {
			try {
				self::remove( $path, $owned, $owned_sha256, $cause );
			} catch ( Throwable $cleanup_failure ) {
				if ( null === $cause ) {
					if ( $cleanup_failure instanceof TemporaryArchiveException ) {
						throw $cleanup_failure;
					}
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message per closed reason carries no filesystem path; previous preserves the underlying cleanup failure.
					throw new TemporaryArchiveException( 'cleanup_failed', $cleanup_failure );
				}
			}
		}
	}

	/**
	 * Hash a verified local regular file through a non-blocking handle checked with fstat().
	 *
	 * @param string                                                                                 $path     Resolved local path.
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} $expected Expected regular-file snapshot.
	 * @throws TemporaryArchiveException When the handle cannot be opened, changes identity or cannot be read in full.
	 */
	private static function digest( string $path, array $expected ): string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open the admitted local file non-blocking for a bounded hash pass.
		$input = @fopen( $path, 'rbn' );
		if ( false === $input ) {
			throw new TemporaryArchiveException( 'read_failed' );
		}
		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Verify the opened descriptor identity and regular-file mode before streaming.
			$handle_stat = @fstat( $input );
			if ( false === $handle_stat ) {
				throw new TemporaryArchiveException( 'read_failed' );
			}
			if (
				0100000 !== ( $handle_stat['mode'] & 0170000 )
				|| $handle_stat['dev'] !== $expected['dev']
				|| $handle_stat['ino'] !== $expected['ino']
				|| $handle_stat['size'] !== $expected['size']
			) {
				throw new TemporaryArchiveException( 'archive_identity_changed' );
			}

			$hash = hash_init( 'sha256' );
			$read = hash_update_stream( $hash, $input, $expected['size'] );
			if ( $read !== $expected['size'] ) {
				throw new TemporaryArchiveException( 'read_failed' );
			}
			return hash_final( $hash );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the native read handle before handoff or cleanup.
			fclose( $input );
		}
	}

	/**
	 * Remove the path only while it still holds the owned file.
	 *
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} $owned  Last verified snapshot.
	 * @param string|null                                                                            $sha256 Verified digest, or null for the empty allocation.
	 */
	private static function remove( string $path, array $owned, ?string $sha256, ?Throwable $cause ): void {
		$current         = RegularFileStat::read( $path );
		$cleanup_problem = null;
		if ( null !== $current ) {
			try {
				if ( self::owns( $path, $current, $owned, $sha256 ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the allocated entry. The consumer may already have consumed it.
					if ( @unlink( $path ) ) {
						return;
					}
				}
			} catch ( TemporaryArchiveException $failure ) {
				$cleanup_problem = $failure;
			}
		}

		clearstatcache( true, $path );
		if ( null === $cause && ( file_exists( $path ) || is_link( $path ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message per closed reason; previous preserves any digest or identity error from ownership verification.
			throw new TemporaryArchiveException( 'cleanup_failed', $cleanup_problem );
		}
	}

	/**
	 * Without an inode number, a matching device does not identify the file.
	 * Require the last verified metadata and content instead.
	 *
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} $current Current snapshot.
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} $owned   Last verified snapshot.
	 * @throws TemporaryArchiveException When re-hashing the candidate file fails or detects an identity change.
	 */
	private static function owns( string $path, array $current, array $owned, ?string $sha256 ): bool {
		if ( $current['dev'] !== $owned['dev'] || $current['ino'] !== $owned['ino'] ) {
			return false;
		}
		if ( 0 !== $owned['ino'] ) {
			return true;
		}
		if ( $current !== $owned ) {
			return false;
		}
		if ( null === $sha256 ) {
			// The untouched allocation is empty, so its metadata describes all of it.
			return true;
		}

		return hash_equals( $sha256, self::digest( $path, $current ) ) && RegularFileStat::read( $path ) === $current;
	}

	/**
	 * Copy a verified local regular archive exclusively (`0600`) to a new local path and re-verify SHA-256.
	 *
	 * Performs bounded streaming without buffering the archive in memory, verifies the opened source
	 * descriptor and destination handle with `fstat()`, hashes the written destination stream, and
	 * removes only the file created by this call if verification or finalization fails.
	 *
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}|null $expected_source_stat Optional verified source stat snapshot to enforce on the opened descriptor.
	 * @return array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} Verified regular-file stat snapshot of the created destination copy.
	 * @throws InvalidArgumentException  When paths, bounds, or expected SHA-256 format are invalid.
	 * @throws TemporaryArchiveException When source validation, exclusive creation, bounded copy, or digest verification fails.
	 */
	public static function copy_to(
		string $source,
		string $destination,
		int $expected_bytes,
		string $expected_sha256,
		?int $maximum_artifact_bytes = null,
		?array $expected_source_stat = null
	): array {
		$limit = $maximum_artifact_bytes ?? $expected_bytes;
		if (
			! self::is_local_path( $source )
			|| ! self::is_local_path( $destination )
			|| $limit < 1
			|| $expected_bytes < 1
			|| $expected_bytes > $limit
			|| 1 !== preg_match( '/\A[0-9a-f]{64}\z/D', $expected_sha256 )
		) {
			throw new InvalidArgumentException( 'The temporary archive copy arguments are invalid.' );
		}

		clearstatcache( true, $destination );
		if ( false !== self::run_silently( static fn (): array|false => lstat( $destination ) ) ) {
			throw new TemporaryArchiveException( 'copy_failed' );
		}

		$source_stat = self::run_silently( static fn (): ?array => RegularFileStat::read( $source ) );
		if ( ! is_array( $source_stat ) ) {
			throw new TemporaryArchiveException( 'read_failed' );
		}
		if (
			null !== $expected_source_stat
			&& (
				$source_stat['dev'] !== $expected_source_stat['dev']
				|| $source_stat['ino'] !== $expected_source_stat['ino']
				|| $source_stat['size'] !== $expected_source_stat['size']
				|| ( 0 === $expected_source_stat['ino'] && $source_stat !== $expected_source_stat )
			)
		) {
			throw new TemporaryArchiveException( 'archive_identity_changed' );
		}
		if ( $source_stat['size'] < 1 ) {
			throw new TemporaryArchiveException( 'archive_empty' );
		}
		if ( $source_stat['size'] > $limit ) {
			throw new TemporaryArchiveException( 'archive_size_exceeded' );
		}
		if ( $source_stat['size'] !== $expected_bytes ) {
			throw new TemporaryArchiveException( 'archive_size_mismatch' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open verified local regular file non-blocking for bounded copy.
		$input = self::run_silently( static fn () => fopen( $source, 'rbn' ) );
		if ( ! is_resource( $input ) ) {
			throw new TemporaryArchiveException( 'read_failed' );
		}

		$output         = false;
		$created        = null;
		$written_sha256 = null;
		try {
			$input_stat = self::run_silently( static fn (): array|false => fstat( $input ) );
			if ( ! is_array( $input_stat ) ) {
				throw new TemporaryArchiveException( 'read_failed' );
			}
			if (
				0100000 !== ( $input_stat['mode'] & 0170000 )
				|| $input_stat['dev'] !== $source_stat['dev']
				|| $input_stat['ino'] !== $source_stat['ino']
				|| $input_stat['size'] !== $source_stat['size']
			) {
				throw new TemporaryArchiveException( 'archive_identity_changed' );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive create prevents overwriting an existing path or following a pre-planted symlink.
			$output = self::run_silently( static fn () => fopen( $destination, 'x+b' ) );
			if ( ! is_resource( $output ) ) {
				throw new TemporaryArchiveException( 'copy_failed' );
			}

			$handle_stat = self::run_silently( static fn (): array|false => fstat( $output ) );
			$path_stat   = self::run_silently( static fn (): ?array => RegularFileStat::read( $destination ) );
			if (
				! is_array( $handle_stat )
				|| ! is_array( $path_stat )
				|| 0100000 !== ( $handle_stat['mode'] & 0170000 )
				|| $handle_stat['dev'] !== $path_stat['dev']
				|| $handle_stat['ino'] !== $path_stat['ino']
			) {
				throw new TemporaryArchiveException( 'copy_failed' );
			}
			$created = $path_stat;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort private permissions on created destination copy.
			self::run_silently( static fn (): bool => chmod( $destination, 0600 ) );
			$post_chmod = self::run_silently( static fn (): ?array => RegularFileStat::read( $destination ) );
			if ( is_array( $post_chmod ) && $post_chmod['dev'] === $created['dev'] && $post_chmod['ino'] === $created['ino'] ) {
				$created = $post_chmod;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_stream_copy_to_stream -- Bounded copy without loading the archive into memory.
			$copied = self::run_silently( static fn (): int|false => stream_copy_to_stream( $input, $output, $expected_bytes + 1 ) );
			if ( ! is_int( $copied ) ) {
				throw new TemporaryArchiveException( 'copy_failed' );
			}
			if ( true !== self::run_silently( static fn (): bool => fflush( $output ) ) ) {
				throw new TemporaryArchiveException( 'copy_failed' );
			}
			$after_write = self::run_silently( static fn (): ?array => RegularFileStat::read( $destination ) );
			if ( is_array( $after_write ) && $after_write['dev'] === $created['dev'] && $after_write['ino'] === $created['ino'] ) {
				$created = $after_write;
			}
			if ( $copied > $limit ) {
				throw new TemporaryArchiveException( 'archive_size_exceeded' );
			}
			if ( $copied !== $expected_bytes ) {
				throw new TemporaryArchiveException( 'archive_size_mismatch' );
			}
			if ( true !== self::run_silently( static fn (): bool => rewind( $output ) ) ) {
				throw new TemporaryArchiveException( 'copy_failed' );
			}

			$hash   = hash_init( 'sha256' );
			$hashed = self::run_silently( static fn (): int => hash_update_stream( $hash, $output, $expected_bytes + 1 ) );
			$digest = hash_final( $hash );
			if ( $expected_bytes !== $hashed ) {
				throw new TemporaryArchiveException( 'copy_failed' );
			}
			$written_sha256 = $digest;
			if ( ! hash_equals( $expected_sha256, $digest ) ) {
				throw new TemporaryArchiveException( 'digest_mismatch' );
			}

			$closed = self::run_silently(
				static function () use ( &$output ): bool {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Explicitly finalize and check destination close status.
					$ok     = is_resource( $output ) ? fclose( $output ) : false;
					$output = false;
					return $ok;
				}
			);
			if ( true !== $closed ) {
				throw new TemporaryArchiveException( 'copy_failed' );
			}

			$final_stat = self::run_silently( static fn (): ?array => RegularFileStat::read( $destination ) );
			if (
				! is_array( $final_stat )
				|| $final_stat['dev'] !== $created['dev']
				|| $final_stat['ino'] !== $created['ino']
				|| $final_stat['size'] !== $expected_bytes
			) {
				throw new TemporaryArchiveException( 'archive_identity_changed' );
			}

			return $final_stat;
		} catch ( Throwable $failure ) {
			if ( is_resource( $output ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close destination handle before rollback removal.
				self::run_silently( static fn (): bool => fclose( $output ) );
				$output = false;
			}
			if ( null !== $created ) {
				self::delete_owned( $destination, $created, $written_sha256 );
			}
			throw $failure;
		} finally {
			if ( is_resource( $output ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Ensure destination handle is always closed.
				self::run_silently( static fn (): bool => fclose( $output ) );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release native source handle.
			self::run_silently( static fn (): bool => fclose( $input ) );
		}
	}

	/**
	 * Safely unlink a local regular file only while it still matches the caller's verified snapshot.
	 *
	 * Never throws on filesystem errors; foreign or replaced entries are left untouched and return false.
	 *
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} $expected        Verified snapshot captured when the caller owned the file.
	 * @param string|null                                                                            $expected_sha256 Optional SHA-256 hex digest required on zero-inode filesystems when non-empty.
	 * @throws InvalidArgumentException When $expected_sha256 is supplied in an invalid format.
	 */
	public static function delete_owned( string $path, array $expected, ?string $expected_sha256 = null ): bool {
		if ( null !== $expected_sha256 && 1 !== preg_match( '/\A[0-9a-f]{64}\z/D', $expected_sha256 ) ) {
			throw new InvalidArgumentException( 'The expected archive digest is invalid.' );
		}
		if ( ! self::is_local_path( $path ) ) {
			return false;
		}
		$current = self::run_silently( static fn (): ?array => RegularFileStat::read( $path ) );
		if ( ! is_array( $current ) ) {
			return self::is_absent( $path );
		}
		$owned = self::run_silently( static fn (): bool => self::owns( $path, $current, $expected, $expected_sha256 ) );
		if ( true !== $owned ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable mode before unlinking read-only copies on Windows.
		self::run_silently( static fn (): bool => chmod( $path, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the verified owned temporary archive.
		$unlinked = self::run_silently( static fn (): bool => unlink( $path ) );
		return true === $unlinked || self::is_absent( $path );
	}

	private static function is_local_path( string $path ): bool {
		return '' !== trim( $path )
			&& ! str_contains( $path, "\0" )
			&& 0 === preg_match( '/\A(?:[[:alnum:]+.-]{2,}:\/\/|data:)/i', $path );
	}

	private static function is_absent( string $path ): bool {
		return true === self::run_silently(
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
				if ( ! is_array( $entries ) ) {
					return false;
				}
				foreach ( $entries as $entry ) {
					if ( 0 === strcasecmp( $entry, basename( $path ) ) ) {
						return false;
					}
				}
				return true;
			}
		);
	}

	/**
	 * Execute a native filesystem operation under a scoped warning handler so host error handlers
	 * cannot convert suppressed warnings into uncaught exceptions.
	 *
	 * @template T
	 * @param \Closure(): T $operation
	 * @return T|false
	 */
	private static function run_silently( \Closure $operation ): mixed {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped warning handler restored in finally.
		set_error_handler( static fn (): bool => true );
		try {
			return $operation();
		} catch ( Throwable ) {
			return false;
		} finally {
			restore_error_handler();
		}
	}
}
