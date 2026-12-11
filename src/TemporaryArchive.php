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
}
