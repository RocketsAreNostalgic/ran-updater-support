<?php
/**
 * Unit tests for TemporaryArchive custody, verification, atomic copy, and cleanup invariants.
 *
 * @package RAN\UpdaterSupport\V1\Tests
 */

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests;

use Closure;
use ErrorException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\FailureText;
use RAN\UpdaterSupport\V1\RegularFileStat;
use RAN\UpdaterSupport\V1\TemporaryArchive;
use RAN\UpdaterSupport\V1\TemporaryArchiveException;
use RAN\UpdaterSupport\V1\Tests\Fixtures\TempFixtureHelper;
use RuntimeException;

require_once dirname( __DIR__ ) . '/fixtures/TempFixtureHelper.php';

/** Verifies TemporaryArchive allocation, hashing, custody checks, and cleanup guarantees. */
final class TemporaryArchiveTest extends TestCase {

	// Observations and overrides for isolated native I/O probes.
	/** @var list<resource> */
	public static array $handles = array();
	/** @var list<string> */
	public static array $modes           = array();
	public static bool $fail_open        = false;
	public static int $fail_open_on_call = 0;
	public static bool $fail_fstat       = false;
	public static bool $zero_inode       = false;
	public static bool $warn_on_unlink   = false;
	public static bool $fail_fflush      = false;
	public static bool $fail_fclose      = false;
	public static bool $fail_unlink      = false;
	/** @var array<string, int> */
	public static array $fstat_override = array();
	public static ?int $short_hash_read = null;
	/** @var Closure(string, string, int): void|null */
	public static ?Closure $before_open_callback = null;
	/** @var Closure(resource, resource, ?int): (int|false)|null */
	public static ?Closure $stream_copy_override = null;
	/** @var Closure(resource): void|null */
	public static ?Closure $after_fclose_callback = null;

	public function test_exception_vocabulary_is_closed_and_safe(): void {
		$previous = new RuntimeException( 'Underlying cause.' );
		foreach ( TemporaryArchiveException::REASONS as $reason ) {
			self::assertSame( $reason, FailureText::identifier( $reason ), $reason );
			$exception = new TemporaryArchiveException( $reason, $previous );
			self::assertInstanceOf( RuntimeException::class, $exception );
			self::assertSame( $reason, $exception->reason() );
			self::assertNotSame( '', $exception->getMessage() );
			self::assertSame( $previous, $exception->getPrevious() );
		}

		foreach ( array( '', 'unknown_reason', 'ALLOCATION_FAILED', 'secret /tmp/archive.zip' ) as $unknown ) {
			try {
				new TemporaryArchiveException( $unknown );
				self::fail( 'An unknown reason was accepted: ' . $unknown );
			} catch ( InvalidArgumentException $error ) {
				self::assertSame( 'The temporary archive failure reason is not recognised.', $error->getMessage() );
				self::assertStringNotContainsString( 'secret', $error->getMessage() );
			}
		}
	}

	public function test_verified_archive_is_available_only_during_use(): void {
		$path     = TempFixtureHelper::create_file( 'ran-archive-' );
		$hash     = hash( 'sha256', 'archive data' );
		$resolved = realpath( $path );
		self::assertIsString( $resolved );
		try {
			$value = TemporaryArchive::with_archive(
				static fn (): string => $path,
				static function ( string $destination, int $limit ) use ( $resolved ): void {
					self::assertSame( $resolved, $destination );
					self::assertSame( 20, $limit );
					TempFixtureHelper::write_file( $destination, 'archive data' );
				},
				static function ( string $archive, string $digest, int $size ) use ( $resolved, $hash ): int {
					self::assertSame( $resolved, $archive );
					self::assertFileExists( $archive );
					self::assertSame( $hash, $digest );
					return $size;
				},
				20,
				$hash,
				12
			);
			self::assertSame( 12, $value );
			self::assertFileDoesNotExist( $path );
		} finally {
			TempFixtureHelper::remove_path( $path );
		}
	}

	public function test_allocation_failures_throw_typed_reason(): void {
		$non_empty = TempFixtureHelper::create_file( 'ran-archive-' );
		$link      = $non_empty . '-link';
		try {
			TempFixtureHelper::write_file( $non_empty, 'preexisting' );
			self::assertTrue( symlink( $non_empty, $link ) );

			$allocators = array(
				'allocator returns false' => static fn (): false => false,
				'non-empty file'          => static fn (): string => $non_empty,
				'symlink path'            => static fn (): string => $link,
				'directory path'          => static fn (): string => dirname( $non_empty ),
				'missing path'            => static fn (): string => $non_empty . '-missing',
			);
			foreach ( $allocators as $label => $allocator ) {
				try {
					TemporaryArchive::with_archive(
						$allocator,
						static function (): void {
							self::fail( 'Acquire must not run when allocation fails.' );
						},
						static fn (): string => 'never',
						20
					);
					self::fail( 'Invalid allocation was accepted: ' . $label );
				} catch ( TemporaryArchiveException $failure ) {
					self::assertSame( 'allocation_failed', $failure->reason(), $label );
					self::assertNull( $failure->getPrevious(), $label );
				}
			}
		} finally {
			TempFixtureHelper::remove_path( $link, $non_empty );
		}
	}

	public function test_bad_size_or_digest_stops_handoff_and_removes_archive(): void {
		$cases = array(
			'size exceeded'   => array( 'archive data', 11, null, null, 'archive_size_exceeded' ),
			'size mismatch'   => array( 'archive data', 20, 11, null, 'archive_size_mismatch' ),
			'digest mismatch' => array( 'archive data', 20, 12, hash( 'sha256', 'other data' ), 'digest_mismatch' ),
			'empty write'     => array( '', 20, null, null, 'archive_empty' ),
		);
		foreach ( $cases as $label => [ $contents, $limit, $size, $digest, $reason ] ) {
			$path = TempFixtureHelper::create_file( 'ran-archive-' );
			try {
				TemporaryArchive::with_archive(
					static fn (): string => $path,
					static function ( string $destination ) use ( $contents ): void {
						TempFixtureHelper::write_file( $destination, $contents );
					},
					static fn (): string => 'handed off',
					$limit,
					$digest,
					$size
				);
				self::fail( 'An invalid archive was accepted: ' . $label );
			} catch ( TemporaryArchiveException $failure ) {
				self::assertSame( $reason, $failure->reason(), $label );
				self::assertFileDoesNotExist( $path, $label );
			} finally {
				TempFixtureHelper::remove_path( $path );
			}
		}
	}

	public function test_identity_change_during_acquisition_throws_typed_reason(): void {
		$path = TempFixtureHelper::create_file( 'ran-archive-' );
		try {
			TemporaryArchive::with_archive(
				static fn (): string => $path,
				static function ( string $destination ): void {
					TempFixtureHelper::remove_path( $destination );
				},
				static fn (): string => 'handed off',
				20
			);
			self::fail( 'Missing file after acquire was accepted.' );
		} catch ( TemporaryArchiveException $failure ) {
			self::assertSame( 'archive_identity_changed', $failure->reason() );
		} finally {
			TempFixtureHelper::remove_path( $path );
		}

		$path        = TempFixtureHelper::create_file( 'ran-archive-' );
		$replacement = TempFixtureHelper::create_file( 'ran-archive-' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Keep the original inode live so Linux ext4/tmpfs cannot reuse it on rename().
		$held = fopen( $path, 'rb' );
		self::assertIsResource( $held );
		try {
			TempFixtureHelper::write_file( $replacement, 'swapped data' );
			TemporaryArchive::with_archive(
				static fn (): string => $path,
				static function ( string $destination ) use ( $replacement ): void {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomically replace the allocated path with a distinct live inode.
					self::assertTrue( rename( $replacement, $destination ) );
				},
				static fn (): string => 'handed off',
				20
			);
			self::fail( 'Swapped file after acquire was accepted.' );
		} catch ( TemporaryArchiveException $failure ) {
			self::assertSame( 'archive_identity_changed', $failure->reason() );
			// The swapped file does not belong to the original allocation and must not be unlinked.
			self::assertStringEqualsFile( $path, 'swapped data' );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the held inode fixture handle.
			fclose( $held );
			TempFixtureHelper::remove_path( $replacement, $path );
		}
	}

	public function test_acquisition_and_consumer_exceptions_preserve_cleanup(): void {
		$expected = new RuntimeException( 'Test callback failed.' );
		foreach ( array( true, false ) as $fail_acquire ) {
			$path = TempFixtureHelper::create_file( 'ran-archive-' );
			try {
				TemporaryArchive::with_archive(
					static fn (): string => $path,
					static function ( string $destination ) use ( $fail_acquire, $expected ): void {
						TempFixtureHelper::write_file( $destination, 'archive data' );
						if ( $fail_acquire ) {
							throw $expected;
						}
					},
					static function ( string $archive, string $digest, int $size ) use ( $fail_acquire, $expected ): void {
						self::assertFalse( $fail_acquire );
						self::assertFileExists( $archive );
						self::assertSame( hash( 'sha256', 'archive data' ), $digest );
						if ( 12 === $size ) {
							throw $expected;
						}
					},
					20
				);
				self::fail( 'The callback exception was lost.' );
			} catch ( RuntimeException $failure ) {
				self::assertSame( $expected, $failure );
				self::assertFileDoesNotExist( $path );
			} finally {
				TempFixtureHelper::remove_path( $path );
			}
		}
	}

	public function test_consumer_can_remove_the_archive(): void {
		$path = TempFixtureHelper::create_file( 'ran-archive-' );
		try {
			TemporaryArchive::with_archive(
				static fn (): string => $path,
				static function ( string $destination ): void {
					TempFixtureHelper::write_file( $destination, 'archive data' );
				},
				static function ( string $archive ): void {
					TempFixtureHelper::remove_path( $archive );
				},
				20
			);
			self::assertFileDoesNotExist( $path );
		} finally {
			TempFixtureHelper::remove_path( $path );
		}
	}

	public function test_relative_allocation_is_cleaned_up_after_a_working_directory_change(): void {
		$directory = getcwd();
		self::assertIsString( $directory );
		$path     = TempFixtureHelper::create_file( 'ran-archive-' );
		$resolved = realpath( $path );
		self::assertIsString( $resolved );

		try {
			self::assertTrue( chdir( dirname( $path ) ) );
			TemporaryArchive::with_archive(
				static fn (): string => basename( $path ),
				static function ( string $destination ) use ( $directory, $resolved ): void {
					self::assertSame( $resolved, $destination );
					self::assertTrue( chdir( $directory ) );
					TempFixtureHelper::write_file( $destination, 'archive data' );
				},
				static function ( string $archive ) use ( $resolved ): void {
					self::assertSame( $resolved, $archive );
					self::assertFileExists( $archive );
				},
				20
			);
			self::assertFileDoesNotExist( $path );
		} finally {
			chdir( $directory );
			TempFixtureHelper::remove_path( $path );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_cleanup_without_file_identity_removes_only_the_verified_archive_without_masking_callback_errors(): void {
		require_once dirname( __DIR__ ) . '/fixtures/coarse-file-identity.php';
		$failure = new RuntimeException( 'Test callback failed.' );
		$replace = static function ( string $contents, int $mode_bits = 0 ): Closure {
			return static function ( string $archive ) use ( $contents, $mode_bits ): void {
				$mode = fileperms( $archive );
				self::assertIsInt( $mode );
				TempFixtureHelper::remove_path( $archive );
				TempFixtureHelper::write_file( $archive, $contents );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match the replaced file's metadata, or differ only by the given bits.
				self::assertTrue( chmod( $archive, ( $mode & 07777 ) ^ $mode_bits ) );
			};
		};
		$write   = static function ( string $destination ): void {
			TempFixtureHelper::write_file( $destination, 'archive data' );
		};
		$fail    = static function () use ( $failure ): never {
			throw $failure;
		};

		// Acquire, consume, expected digest, expected reason (or null), expected exact callback exception (or null), file left behind.
		$cases = array(
			'verified archive is removed'                => array( $write, static fn (): string => 'used', null, null, null, null ),
			'same-size replacement is kept'              => array( $write, $replace( 'replacement!' ), null, 'cleanup_failed', null, 'replacement!' ),
			'other-size replacement is kept'             => array( $write, $replace( 'replacement' ), null, 'cleanup_failed', null, 'replacement' ),
			'other-mode replacement is kept'             => array( $write, $replace( 'archive data', 0040 ), null, 'cleanup_failed', null, 'archive data' ),
			'consumer failure still removes'             => array( $write, $fail, null, null, $failure, null ),
			'digest mismatch still removes'              => array( $write, $fail, hash( 'sha256', 'other data' ), 'digest_mismatch', null, null ),
			'unwritten allocation is removed'            => array( $fail, $fail, null, null, $failure, null ),
			'unverified write kept without hiding cause' => array(
				static function ( string $destination ) use ( $write, $fail ): void {
					$write( $destination );
					$fail();
				},
				$fail,
				null,
				null,
				$failure,
				'archive data',
			),
			'consumer replacement does not hide failure' => array(
				$write,
				static function ( string $archive ) use ( $replace, $fail ): void {
					$replace( 'replacement!' )( $archive );
					$fail();
				},
				null,
				null,
				$failure,
				'replacement!',
			),
		);
		foreach ( $cases as $label => [ $acquire, $consume, $digest, $reason, $expected_exception, $left ] ) {
			$path = TempFixtureHelper::create_file( 'ran-archive-' );
			try {
				$result = TemporaryArchive::with_archive( static fn (): string => $path, $acquire, $consume, 20, $digest );
				self::assertNull( $reason, $label );
				self::assertNull( $expected_exception, $label );
				self::assertSame( 'used', $result, $label );
			} catch ( RuntimeException $caught ) {
				if ( null !== $expected_exception ) {
					self::assertSame( $expected_exception, $caught, $label );
				} else {
					self::assertInstanceOf( TemporaryArchiveException::class, $caught, $label );
					self::assertSame( $reason, $caught->reason(), $label );
				}
			} finally {
				if ( null === $left ) {
					self::assertFileDoesNotExist( $path, $label );
				} else {
					self::assertStringEqualsFile( $path, $left, $label );
				}
				TempFixtureHelper::remove_path( $path );
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_digest_uses_nonblocking_open_and_verifies_fstat(): void {
		require_once dirname( __DIR__ ) . '/fixtures/archive-digest-io.php';

		$cases = array(
			'non-blocking regular handle' => array( false, false, array(), null, null ),
			'fopen fails'                 => array( true, false, array(), null, 'read_failed' ),
			'fstat fails'                 => array( false, true, array(), null, 'read_failed' ),
			'fstat reports fifo mode'     => array( false, false, array( 'mode' => 0010600 ), null, 'archive_identity_changed' ),
			'fstat reports swapped inode' => array( false, false, array( 'ino' => -1 ), null, 'archive_identity_changed' ),
			'fstat reports swapped dev'   => array( false, false, array( 'dev' => -1 ), null, 'archive_identity_changed' ),
			'fstat reports changed size'  => array( false, false, array( 'size' => 11 ), null, 'archive_identity_changed' ),
			'short hash stream read'      => array( false, false, array(), 5, 'read_failed' ),
		);

		foreach ( $cases as $label => [ $fail_open, $fail_fstat, $fstat_override, $short_hash_read, $expected_reason ] ) {
			self::$handles         = array();
			self::$modes           = array();
			self::$fail_open       = $fail_open;
			self::$fail_fstat      = $fail_fstat;
			self::$fstat_override  = $fstat_override;
			self::$short_hash_read = $short_hash_read;

			$path = TempFixtureHelper::create_file( 'ran-archive-' );
			try {
				$result = TemporaryArchive::with_archive(
					static fn (): string => $path,
					static function ( string $destination ): void {
						TempFixtureHelper::write_file( $destination, 'archive data' );
					},
					static fn ( string $archive, string $digest, int $size ): int => $size,
					20
				);
				self::assertNull( $expected_reason, $label );
				self::assertSame( 12, $result, $label );
			} catch ( TemporaryArchiveException $failure ) {
				self::assertSame( $expected_reason, $failure->reason(), $label );
			} finally {
				self::assertSame( array( 'rbn' ), self::$modes, $label );
				foreach ( self::$handles as $handle ) {
					self::assertFalse( is_resource( $handle ), $label );
				}
				self::$handles         = array();
				self::$modes           = array();
				self::$fail_open       = false;
				self::$fail_fstat      = false;
				self::$fstat_override  = array();
				self::$short_hash_read = null;
				TempFixtureHelper::remove_path( $path );
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_zero_inode_cleanup_preserves_digest_failure_as_previous(): void {
		require_once dirname( __DIR__ ) . '/fixtures/archive-digest-io.php';
		self::$zero_inode        = true;
		self::$fail_open_on_call = 2;

		$path = TempFixtureHelper::create_file( 'ran-archive-' );
		try {
			TemporaryArchive::with_archive(
				static fn (): string => $path,
				static function ( string $destination ): void {
					TempFixtureHelper::write_file( $destination, 'archive data' );
				},
				static fn (): string => 'used',
				20
			);
			self::fail( 'Expected cleanup_failed when zero-inode re-hash fails.' );
		} catch ( TemporaryArchiveException $failure ) {
			self::assertSame( 'cleanup_failed', $failure->reason() );
			self::assertInstanceOf( TemporaryArchiveException::class, $failure->getPrevious() );
			self::assertSame( 'read_failed', $failure->getPrevious()->reason() );
			self::assertSame( array( 'rbn', 'rbn' ), self::$modes );
			self::assertStringEqualsFile( $path, 'archive data' );
		} finally {
			TempFixtureHelper::remove_path( $path );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_cleanup_warning_to_exception_preserves_primary_error_and_wraps_otherwise(): void {
		require_once dirname( __DIR__ ) . '/fixtures/archive-digest-io.php';
		self::$warn_on_unlink = true;

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Model hosts/frameworks that convert even @-suppressed warnings into ErrorException.
		set_error_handler(
			static function ( int $severity, string $message, string $file, int $line ): never {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Reproduces PHP ErrorException from a simulated filesystem warning.
				throw new ErrorException( $message, 0, $severity, $file, $line );
			}
		);

		$primary_path = TempFixtureHelper::create_file( 'ran-archive-' );
		$cleanup_path = TempFixtureHelper::create_file( 'ran-archive-' );
		try {
			$expected = new RuntimeException( 'Primary callback failure.' );
			try {
				TemporaryArchive::with_archive(
					static fn (): string => $primary_path,
					static function ( string $destination ): void {
						TempFixtureHelper::write_file( $destination, 'archive data' );
					},
					static function ( string $archive, string $digest, int $size ) use ( $expected ): void {
						if ( 12 === $size ) {
							throw $expected;
						}
					},
					20
				);
				self::fail( 'Expected primary callback exception.' );
			} catch ( RuntimeException $caught ) {
				self::assertSame( $expected, $caught );
			}

			try {
				TemporaryArchive::with_archive(
					static fn (): string => $cleanup_path,
					static function ( string $destination ): void {
						TempFixtureHelper::write_file( $destination, 'archive data' );
					},
					static fn (): string => 'used',
					20
				);
				self::fail( 'Expected wrapped cleanup_failed exception.' );
			} catch ( TemporaryArchiveException $caught ) {
				self::assertSame( 'cleanup_failed', $caught->reason() );
				self::assertStringNotContainsString( $cleanup_path, $caught->getMessage() );
				self::assertInstanceOf( ErrorException::class, $caught->getPrevious() );
			}
		} finally {
			restore_error_handler();
			self::$warn_on_unlink = false;
			TempFixtureHelper::remove_path( $primary_path, $cleanup_path );
		}
	}

	public function test_copy_to_creates_private_verified_copy_and_returns_stat(): void {
		$source      = TempFixtureHelper::create_file( 'ran-archive-' );
		$destination = $source . '-copy.zip';
		$payload     = 'verified archive payload bytes';
		$digest      = hash( 'sha256', $payload );
		try {
			TempFixtureHelper::write_file( $source, $payload );
			$source_stat = RegularFileStat::read( $source );
			self::assertIsArray( $source_stat );

			$dest_stat = TemporaryArchive::copy_to(
				$source,
				$destination,
				strlen( $payload ),
				$digest,
				strlen( $payload ) + 100,
				$source_stat
			);

			self::assertFileExists( $destination );
			self::assertStringEqualsFile( $destination, $payload );
			self::assertSame( strlen( $payload ), $dest_stat['size'] );
			self::assertSame( RegularFileStat::read( $destination ), $dest_stat );
			if ( 'Windows' !== PHP_OS_FAMILY ) {
				self::assertSame( 0, $dest_stat['mode'] & 0077 );
			}

			// Source remains intact (copy_to does not discard source).
			self::assertFileExists( $source );

			// delete_owned removes the verified copy cleanly.
			self::assertTrue( TemporaryArchive::delete_owned( $destination, $dest_stat, $digest ) );
			self::assertFileDoesNotExist( $destination );
			// Calling delete_owned again on an absent path returns true.
			self::assertTrue( TemporaryArchive::delete_owned( $destination, $dest_stat, $digest ) );
		} finally {
			TempFixtureHelper::remove_path( $destination, $source );
		}
	}

	public function test_copy_to_rejects_invalid_arguments_and_stream_wrappers(): void {
		$source = TempFixtureHelper::create_file( 'ran-archive-' );
		$valid  = str_repeat( 'a', 64 );
		try {
			TempFixtureHelper::write_file( $source, 'payload' );
			$cases = array(
				'empty source'        => array( '', $source . '-out', 7, $valid, 10 ),
				'empty destination'   => array( $source, '   ', 7, $valid, 10 ),
				'nul source'          => array( $source . "\0x", $source . '-out', 7, $valid, 10 ),
				'nul destination'     => array( $source, $source . "\0out", 7, $valid, 10 ),
				'php stream source'   => array( 'php://temp', $source . '-out', 7, $valid, 10 ),
				'phar destination'    => array( $source, 'phar:///tmp/evil.phar/a.zip', 7, $valid, 10 ),
				'data destination'    => array( $source, 'DATA:text/plain,abc', 7, $valid, 10 ),
				'zero expected bytes' => array( $source, $source . '-out', 0, $valid, 10 ),
				'zero limit'          => array( $source, $source . '-out', 7, $valid, 0 ),
				'bytes over limit'    => array( $source, $source . '-out', 11, $valid, 10 ),
				'uppercase digest'    => array( $source, $source . '-out', 7, strtoupper( $valid ), 10 ),
				'short digest'        => array( $source, $source . '-out', 7, 'abc', 10 ),
			);
			foreach ( $cases as $label => [ $src, $dst, $bytes, $sha, $limit ] ) {
				try {
					TemporaryArchive::copy_to( $src, $dst, $bytes, $sha, $limit );
					self::fail( 'Invalid copy_to argument was accepted: ' . $label );
				} catch ( InvalidArgumentException ) {
					self::assertFileDoesNotExist( $source . '-out', $label );
				}
			}
		} finally {
			TempFixtureHelper::remove_path( $source . '-out', $source );
		}
	}

	public function test_copy_to_refuses_existing_destination_symlink_source_and_rolls_back_on_mismatch(): void {
		$source      = TempFixtureHelper::create_file( 'ran-archive-' );
		$existing    = TempFixtureHelper::create_file( 'ran-archive-' );
		$dst_link    = $source . '-dst-link';
		$broken_link = $source . '-broken-link';
		$src_link    = $source . '-src-link';
		$destination = $source . '-rollback.zip';
		$payload     = 'exact bytes';
		$digest      = hash( 'sha256', $payload );
		try {
			TempFixtureHelper::write_file( $source, $payload );
			TempFixtureHelper::write_file( $existing, 'keep me' );
			self::assertTrue( symlink( $existing, $dst_link ) );
			self::assertTrue( symlink( $source . '-dangling-target', $broken_link ) );
			self::assertTrue( symlink( $source, $src_link ) );

			// Existing files, live/broken symlinks, symlink source, drifted source stat, size bounds, digest mismatch, and empty source.
			$source_stat = RegularFileStat::read( $source );
			self::assertIsArray( $source_stat );
			$drifted_stat        = $source_stat;
			$drifted_stat['ino'] = $source_stat['ino'] + 999999;
			$empty               = TempFixtureHelper::create_file( 'ran-archive-' );
			try {
				$cases = array(
					'existing destination'   => array( $source, $existing, strlen( $payload ), $digest, null, null, 'copy_failed' ),
					'symlink destination'    => array( $source, $dst_link, strlen( $payload ), $digest, null, null, 'copy_failed' ),
					'broken symlink dest'    => array( $source, $broken_link, strlen( $payload ), $digest, null, null, 'copy_failed' ),
					'symlink source'         => array( $src_link, $destination, strlen( $payload ), $digest, null, null, 'read_failed' ),
					'drifted source stat'    => array( $source, $destination, strlen( $payload ), $digest, null, $drifted_stat, 'archive_identity_changed' ),
					'oversized source'       => array( $source, $destination, 5, $digest, 5, null, 'archive_size_exceeded' ),
					'mismatched source size' => array( $source, $destination, 5, $digest, 50, null, 'archive_size_mismatch' ),
					'digest mismatch'        => array( $source, $destination, strlen( $payload ), hash( 'sha256', 'wrong bytes' ), null, null, 'digest_mismatch' ),
					'empty source'           => array( $empty, $destination, 1, $digest, null, null, 'archive_empty' ),
				);
				foreach ( $cases as $label => [ $src, $dst, $bytes, $sha, $limit, $src_stat, $reason ] ) {
					try {
						TemporaryArchive::copy_to( $src, $dst, $bytes, $sha, $limit, $src_stat );
						self::fail( 'Expected failure for: ' . $label );
					} catch ( TemporaryArchiveException $e ) {
						self::assertSame( $reason, $e->reason(), $label );
					}
				}
				self::assertStringEqualsFile( $existing, 'keep me' );
				self::assertTrue( is_link( $dst_link ) );
				self::assertTrue( is_link( $broken_link ) );
				self::assertFileDoesNotExist( $source . '-dangling-target' );
				self::assertFileDoesNotExist( $destination );
			} finally {
				TempFixtureHelper::remove_path( $empty );
			}
		} finally {
			TempFixtureHelper::remove_path( $dst_link, $broken_link, $src_link, $destination, $existing, $source );
		}
	}

	public function test_delete_owned_leaves_foreign_file_and_symlink_untouched(): void {
		$owned       = TempFixtureHelper::create_file( 'ran-archive-' );
		$replacement = TempFixtureHelper::create_file( 'ran-archive-' );
		$symlink     = $owned . '-sym';
		try {
			TempFixtureHelper::write_file( $owned, 'original' );
			$stat = RegularFileStat::read( $owned );
			self::assertIsArray( $stat );

			// Replace with a distinct live inode while holding original stat.
			TempFixtureHelper::write_file( $replacement, 'foreign' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Hold original inode to prevent inode reuse on rename.
			$held = fopen( $owned, 'rb' );
			self::assertIsResource( $held );
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Replace path with a foreign regular file.
				self::assertTrue( rename( $replacement, $owned ) );
				self::assertFalse( TemporaryArchive::delete_owned( $owned, $stat, hash( 'sha256', 'original' ) ) );
				self::assertStringEqualsFile( $owned, 'foreign' );
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release held test inode.
				fclose( $held );
			}

			// Symlink (live and broken) at path is never followed or removed.
			self::assertTrue( symlink( $owned, $symlink ) );
			self::assertFalse( TemporaryArchive::delete_owned( $symlink, $stat ) );
			self::assertTrue( is_link( $symlink ) );
			$broken = $owned . '-broken-sym';
			self::assertTrue( symlink( $owned . '-missing-target', $broken ) );
			try {
				self::assertFalse( TemporaryArchive::delete_owned( $broken, $stat ) );
				self::assertTrue( is_link( $broken ) );
			} finally {
				TempFixtureHelper::remove_path( $broken );
			}

			// In-place rewrite with different length on the same inode must be refused by delete_owned.
			$in_place = TempFixtureHelper::create_file( 'ran-archive-' );
			try {
				TempFixtureHelper::write_file( $in_place, 'original' );
				$orig_stat = RegularFileStat::read( $in_place );
				self::assertIsArray( $orig_stat );
				TempFixtureHelper::write_file( $in_place, 'rewritten-longer' );
				self::assertFalse( TemporaryArchive::delete_owned( $in_place, $orig_stat, hash( 'sha256', 'original' ) ) );
				self::assertStringEqualsFile( $in_place, 'rewritten-longer' );

				// Same-length in-place rewrite on the same inode (even within the same second) must also be refused when digest is supplied.
				$same_len_stat = RegularFileStat::read( $in_place );
				self::assertIsArray( $same_len_stat );
				TempFixtureHelper::write_file( $in_place, 'REWRITTEN-LONGER' );
				self::assertFalse( TemporaryArchive::delete_owned( $in_place, $same_len_stat, hash( 'sha256', 'rewritten-longer' ) ) );
				self::assertStringEqualsFile( $in_place, 'REWRITTEN-LONGER' );

				// Read-only (0400) mode change alters full 9-field snapshot even on the same inode/size;
				// delete_owned() without a digest must reject the stale snapshot, then remove once refreshed.
				$before_chmod_stat = RegularFileStat::read( $in_place );
				self::assertIsArray( $before_chmod_stat );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set read-only mode to verify 9-field snapshot rejection and delete_owned cleanup.
				chmod( $in_place, 0400 );
				self::assertFalse( TemporaryArchive::delete_owned( $in_place, $before_chmod_stat ) );
				self::assertFileExists( $in_place );
				$ro_stat = RegularFileStat::read( $in_place );
				self::assertIsArray( $ro_stat );
				self::assertTrue( TemporaryArchive::delete_owned( $in_place, $ro_stat, hash( 'sha256', 'REWRITTEN-LONGER' ) ) );
				self::assertFileDoesNotExist( $in_place );
			} finally {
				TempFixtureHelper::remove_path( $in_place );
			}

			// Stream wrapper and empty/NUL paths return false; malformed expected digest throws InvalidArgumentException.
			self::assertFalse( TemporaryArchive::delete_owned( 'php://temp', $stat ) );
			self::assertFalse( TemporaryArchive::delete_owned( '', $stat ) );
			self::assertFalse( TemporaryArchive::delete_owned( $owned . "\0x", $stat ) );
			try {
				TemporaryArchive::delete_owned( $owned, $stat, 'not-a-sha256' );
				self::fail( 'Invalid digest format was accepted.' );
			} catch ( InvalidArgumentException ) {
				self::assertStringEqualsFile( $owned, 'foreign' );
			}
		} finally {
			TempFixtureHelper::remove_path( $symlink, $replacement, $owned );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_copy_to_and_delete_owned_honor_zero_inode_and_warning_to_exception_handlers(): void {
		require_once dirname( __DIR__ ) . '/fixtures/archive-digest-io.php';
		self::$zero_inode = true;

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Model hosts converting @-suppressed warnings into ErrorException.
		set_error_handler(
			static function ( int $severity, string $message, string $file, int $line ): never {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Reproduces host warning-to-exception handler.
				throw new ErrorException( $message, 0, $severity, $file, $line );
			}
		);

		$source      = TempFixtureHelper::create_file( 'ran-archive-' );
		$destination = $source . '-zero-ino.zip';
		$rollback    = $source . '-zero-ino-rb.zip';
		$payload     = 'zero inode bytes';
		$digest      = hash( 'sha256', $payload );
		try {
			TempFixtureHelper::write_file( $source, $payload );
			$source_stat = RegularFileStat::read( $source );
			self::assertIsArray( $source_stat );
			self::assertSame( 0, $source_stat['ino'] );

			// Zero-inode copy succeeds and returns zero-inode destination stat.
			$dest_stat = TemporaryArchive::copy_to( $source, $destination, strlen( $payload ), $digest, null, $source_stat );
			self::assertSame( 0, $dest_stat['ino'] );
			self::assertStringEqualsFile( $destination, $payload );

			// Zero-inode delete_owned refuses omitted digest on non-empty files and wrong digest, then removes with exact digest.
			self::assertFalse( TemporaryArchive::delete_owned( $destination, $dest_stat, null ) );
			self::assertFileExists( $destination );
			self::assertFalse( TemporaryArchive::delete_owned( $destination, $dest_stat, hash( 'sha256', 'wrong' ) ) );
			self::assertFileExists( $destination );
			self::assertTrue( TemporaryArchive::delete_owned( $destination, $dest_stat, $digest ) );
			self::assertFileDoesNotExist( $destination );

			// Zero-inode empty file (size === 0) may be unlinked with a null digest.
			$zero_empty      = TempFixtureHelper::create_file( 'ran-archive-' );
			$zero_empty_stat = RegularFileStat::read( $zero_empty );
			self::assertIsArray( $zero_empty_stat );
			self::assertSame( 0, $zero_empty_stat['size'] );
			self::assertTrue( TemporaryArchive::delete_owned( $zero_empty, $zero_empty_stat, null ) );
			self::assertFileDoesNotExist( $zero_empty );

			// Zero-inode foreign replacement during a short copy must leave the foreign file untouched on rollback.
			$zero_race = $source . '-zero-foreign.zip';
			try {
				self::$stream_copy_override = static function ( $from, $to, ?int $length ) use ( $zero_race ): int {
					unset( $from, $length );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write partial bytes to the owned open handle before foreign path replacement.
					fwrite( $to, 'PART' );
					$foreign = $zero_race . '.tmp';
					TempFixtureHelper::write_file( $foreign, 'FOREIGN_CONTENT' );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomically replace destination path with a foreign file on the same device.
					rename( $foreign, $zero_race );
					return 4;
				};
				try {
					TemporaryArchive::copy_to( $source, $zero_race, strlen( $payload ), $digest );
					self::fail( 'Short copy with foreign replacement was accepted.' );
				} catch ( TemporaryArchiveException $e ) {
					self::assertSame( 'archive_size_mismatch', $e->reason() );
					self::assertFileExists( $zero_race );
					self::assertStringEqualsFile( $zero_race, 'FOREIGN_CONTENT' );
				}
			} finally {
				self::$stream_copy_override = null;
				TempFixtureHelper::remove_path( $zero_race );
			}

			// Zero-inode partial write failure (no foreign replacement) must roll back the partial destination cleanly.
			$zero_partial = $source . '-zero-partial.zip';
			try {
				self::$stream_copy_override = static function ( $from, $to, ?int $length ): false {
					unset( $from, $length );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write partial bytes before simulating stream copy failure.
					fwrite( $to, 'PART' );
					return false;
				};
				try {
					TemporaryArchive::copy_to( $source, $zero_partial, strlen( $payload ), $digest );
					self::fail( 'Failed zero-inode partial write was accepted.' );
				} catch ( TemporaryArchiveException $e ) {
					self::assertSame( 'copy_failed', $e->reason() );
					self::assertFileDoesNotExist( $zero_partial );
				}
			} finally {
				self::$stream_copy_override = null;
				TempFixtureHelper::remove_path( $zero_partial );
			}

			// Zero-inode same-size replacement right after close must fail closed and preserve the tampered/foreign file,
			// both when open-handle hashing succeeded and when open-handle hashing failed before close.
			foreach ( array( null, 0 ) as $pre_close_short_read ) {
				$zero_post_close = $source . '-zero-post-close-' . ( null === $pre_close_short_read ? 'ok' : 'fail' ) . '.zip';
				try {
					$tampered                    = str_repeat( 'Z', strlen( $payload ) );
					$closed_once                 = false;
					self::$short_hash_read       = $pre_close_short_read;
					self::$after_fclose_callback = static function () use ( $zero_post_close, $tampered, &$closed_once ): void {
						if ( ! $closed_once && is_file( $zero_post_close ) ) {
							$closed_once           = true;
							self::$short_hash_read = null;
							TempFixtureHelper::write_file( $zero_post_close, $tampered );
						}
					};
					try {
						TemporaryArchive::copy_to( $source, $zero_post_close, strlen( $payload ), $digest );
						self::fail( 'Zero-inode post-close replacement was accepted.' );
					} catch ( TemporaryArchiveException $e ) {
						self::assertContains( $e->reason(), array( 'digest_mismatch', 'archive_identity_changed' ) );
						self::assertFileExists( $zero_post_close );
						self::assertStringEqualsFile( $zero_post_close, $tampered );
					}
				} finally {
					self::$short_hash_read       = null;
					self::$after_fclose_callback = null;
					TempFixtureHelper::remove_path( $zero_post_close );
				}
			}

			// Zero-inode digest mismatch rolls back the partial destination copy cleanly.
			try {
				TemporaryArchive::copy_to( $source, $rollback, strlen( $payload ), hash( 'sha256', 'mismatch' ) );
				self::fail( 'Zero-inode digest mismatch was accepted.' );
			} catch ( TemporaryArchiveException $e ) {
				self::assertSame( 'digest_mismatch', $e->reason() );
				self::assertFileDoesNotExist( $rollback );
			}

			// Missing source throws fixed read_failed even under warning-to-exception handler.
			try {
				TemporaryArchive::copy_to( $source . '-missing', $rollback, 1, $digest );
				self::fail( 'Missing source was accepted.' );
			} catch ( TemporaryArchiveException $e ) {
				self::assertSame( 'read_failed', $e->reason() );
				self::assertStringNotContainsString( $source, $e->getMessage() );
			}

			// Zero-inode expected_source_stat mtime drift must fail as archive_identity_changed.
			$drifted_zero          = $source_stat;
			$drifted_zero['mtime'] = $source_stat['mtime'] - 5;
			try {
				TemporaryArchive::copy_to( $source, $rollback, strlen( $payload ), $digest, null, $drifted_zero );
				self::fail( 'Zero-inode expected_source_stat mtime drift was accepted.' );
			} catch ( TemporaryArchiveException $e ) {
				self::assertSame( 'archive_identity_changed', $e->reason() );
				self::assertFileDoesNotExist( $rollback );
			}

			// fstat mismatch (size, mode, dev, ino) on opened source descriptor fails closed as archive_identity_changed.
			foreach ( array(
				array( 'size' => strlen( $payload ) + 5 ),
				array( 'mode' => 0010600 ),
				array( 'dev' => $source_stat['dev'] + 1 ),
				array( 'ino' => 999999 ),
			) as $override ) {
				self::$fstat_override = $override;
				try {
					TemporaryArchive::copy_to( $source, $rollback, strlen( $payload ), $digest );
					self::fail( 'fstat drift on source was accepted.' );
				} catch ( TemporaryArchiveException $e ) {
					self::assertSame( 'archive_identity_changed', $e->reason() );
					self::assertFileDoesNotExist( $rollback );
				} finally {
					self::$fstat_override = array();
				}
			}
		} finally {
			restore_error_handler();
			self::$zero_inode            = false;
			self::$fstat_override        = array();
			self::$stream_copy_override  = null;
			self::$after_fclose_callback = null;
			TempFixtureHelper::remove_path( $rollback, $destination, $source );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_copy_to_and_delete_owned_real_inode_race_and_io_fault_guards(): void {
		require_once dirname( __DIR__ ) . '/fixtures/archive-digest-io.php';

		$source  = TempFixtureHelper::create_file( 'ran-archive-' );
		$payload = 'real inode archive payload';
		$digest  = hash( 'sha256', $payload );
		$target  = $source . '-target.zip';
		try {
			TempFixtureHelper::write_file( $source, $payload );

			// 1. Destination appearing between lstat() and fopen('x+b') must fail closed without overwriting.
			self::$before_open_callback = static function ( string $path ) use ( $target ): void {
				if ( $path === $target ) {
					self::$before_open_callback = null;
					TempFixtureHelper::write_file( $target, 'raced-existing' );
				}
			};
			try {
				TemporaryArchive::copy_to( $source, $target, strlen( $payload ), $digest );
				self::fail( 'Raced existing destination was overwritten.' );
			} catch ( TemporaryArchiveException $e ) {
				self::assertSame( 'copy_failed', $e->reason() );
				self::assertStringEqualsFile( $target, 'raced-existing' );
			} finally {
				self::$before_open_callback = null;
				TempFixtureHelper::remove_path( $target );
			}

			// 2. Short write on real inode rolls back partial file cleanly.
			self::$stream_copy_override = static function ( $from, $to ): int {
				unset( $from );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Simulate truncated stream write.
				fwrite( $to, 'AB' );
				return 2;
			};
			try {
				TemporaryArchive::copy_to( $source, $target, strlen( $payload ), $digest );
				self::fail( 'Short copy was accepted.' );
			} catch ( TemporaryArchiveException $e ) {
				self::assertSame( 'archive_size_mismatch', $e->reason() );
				self::assertFileDoesNotExist( $target );
			} finally {
				self::$stream_copy_override = null;
				TempFixtureHelper::remove_path( $target );
			}

			// 2b. Short write with foreign inode swap on real inode leaves foreign file untouched during rollback.
			self::$stream_copy_override = static function ( $from, $to ) use ( $target ): int {
				unset( $from );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write partial bytes to owned handle before foreign inode replacement.
				fwrite( $to, 'AB' );
				$foreign = $target . '.swap';
				TempFixtureHelper::write_file( $foreign, 'FOREIGN_REAL_INODE' );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomically replace destination path with a distinct inode.
				rename( $foreign, $target );
				return 2;
			};
			try {
				TemporaryArchive::copy_to( $source, $target, strlen( $payload ), $digest );
				self::fail( 'Short copy with foreign real-inode swap was accepted.' );
			} catch ( TemporaryArchiveException $e ) {
				self::assertSame( 'archive_size_mismatch', $e->reason() );
				self::assertFileExists( $target );
				self::assertStringEqualsFile( $target, 'FOREIGN_REAL_INODE' );
			} finally {
				self::$stream_copy_override = null;
				TempFixtureHelper::remove_path( $target );
			}

			// 3. Oversized stream copy exceeds limit and rolls back cleanly.
			self::$stream_copy_override = static function ( $from, $to ) use ( $payload ): int {
				unset( $from );
				$extra = $payload . '!';
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Simulate extra byte beyond expected limit.
				fwrite( $to, $extra );
				return strlen( $extra );
			};
			try {
				TemporaryArchive::copy_to( $source, $target, strlen( $payload ), $digest, strlen( $payload ) );
				self::fail( 'Oversized stream copy was accepted.' );
			} catch ( TemporaryArchiveException $e ) {
				self::assertSame( 'archive_size_exceeded', $e->reason() );
				self::assertFileDoesNotExist( $target );
			} finally {
				self::$stream_copy_override = null;
				TempFixtureHelper::remove_path( $target );
			}

			// 4. fflush() failure throws copy_failed and rolls back cleanly.
			self::$fail_fflush = true;
			try {
				TemporaryArchive::copy_to( $source, $target, strlen( $payload ), $digest );
				self::fail( 'Failed fflush was accepted.' );
			} catch ( TemporaryArchiveException $e ) {
				self::assertSame( 'copy_failed', $e->reason() );
				self::assertFileDoesNotExist( $target );
			} finally {
				self::$fail_fflush = false;
				TempFixtureHelper::remove_path( $target );
			}

			// 5. fclose() failure throws copy_failed and rolls back cleanly.
			self::$fail_fclose = true;
			try {
				TemporaryArchive::copy_to( $source, $target, strlen( $payload ), $digest );
				self::fail( 'Failed fclose was accepted.' );
			} catch ( TemporaryArchiveException $e ) {
				self::assertSame( 'copy_failed', $e->reason() );
				self::assertFileDoesNotExist( $target );
			} finally {
				self::$fail_fclose = false;
				TempFixtureHelper::remove_path( $target );
			}

			// 6. Same-size in-place rewrite after close fails closed as digest_mismatch (or archive_identity_changed if crossing a second boundary).
			$tampered                    = str_repeat( 'X', strlen( $payload ) );
			$rewrote                     = false;
			self::$after_fclose_callback = static function () use ( $target, $tampered, &$rewrote ): void {
				if ( ! $rewrote && is_file( $target ) ) {
					$rewrote = true;
					TempFixtureHelper::write_file( $target, $tampered );
				}
			};
			try {
				TemporaryArchive::copy_to( $source, $target, strlen( $payload ), $digest );
				self::fail( 'Post-close in-place rewrite was accepted.' );
			} catch ( TemporaryArchiveException $e ) {
				self::assertContains( $e->reason(), array( 'digest_mismatch', 'archive_identity_changed' ) );
			} finally {
				self::$after_fclose_callback = null;
				TempFixtureHelper::remove_path( $target );
			}

			// 7. Post-close foreign replacement fails closed as archive_identity_changed and leaves foreign file intact.
			$swapped                     = false;
			self::$after_fclose_callback = static function () use ( $target, &$swapped ): void {
				if ( ! $swapped && is_file( $target ) ) {
					$swapped = true;
					$foreign = $target . '.foreign';
					TempFixtureHelper::write_file( $foreign, 'foreign-after-close' );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Replace destination with a distinct inode right after close.
					rename( $foreign, $target );
				}
			};
			try {
				TemporaryArchive::copy_to( $source, $target, strlen( $payload ), $digest );
				self::fail( 'Post-close foreign replacement was accepted.' );
			} catch ( TemporaryArchiveException $e ) {
				self::assertSame( 'archive_identity_changed', $e->reason() );
				self::assertFileExists( $target );
				self::assertStringEqualsFile( $target, 'foreign-after-close' );
			} finally {
				self::$after_fclose_callback = null;
				TempFixtureHelper::remove_path( $target );
			}

			// 8. delete_owned() returns false when unlink() fails and preserves 0400 POSIX custody metadata so a later retry still succeeds.
			$keep = TempFixtureHelper::create_file( 'ran-archive-' );
			try {
				TempFixtureHelper::write_file( $keep, 'keep-on-unlink-fail' );
				if ( 'Windows' !== PHP_OS_FAMILY ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Verify POSIX delete_owned() does not mutate 0400 mode before a failed unlink().
					chmod( $keep, 0400 );
				}
				$keep_stat   = RegularFileStat::read( $keep );
				$keep_digest = hash( 'sha256', 'keep-on-unlink-fail' );
				self::assertIsArray( $keep_stat );
				self::$fail_unlink = true;
				self::assertFalse( TemporaryArchive::delete_owned( $keep, $keep_stat, $keep_digest ) );
				self::assertFileExists( $keep );
				self::assertSame( $keep_stat, RegularFileStat::read( $keep ) );

				self::$fail_unlink = false;
				self::assertTrue( TemporaryArchive::delete_owned( $keep, $keep_stat, $keep_digest ) );
				self::assertFileDoesNotExist( $keep );
			} finally {
				self::$fail_unlink = false;
				TempFixtureHelper::remove_path( $keep );
			}
		} finally {
			self::$before_open_callback  = null;
			self::$stream_copy_override  = null;
			self::$after_fclose_callback = null;
			self::$fail_fflush           = false;
			self::$fail_fclose           = false;
			self::$fail_unlink           = false;
			TempFixtureHelper::remove_path( $target, $source );
		}
	}

	public function test_read_stat_and_is_absent_handle_local_paths_errors_and_parent_visibility(): void {
		$dir     = TempFixtureHelper::create_dir( 'ran-archive-probe-' );
		$file    = $dir . '/archive.zip';
		$missing = $dir . '/absent.zip';
		$symlink = $dir . '/link.zip';
		$dangled = $dir . '/dangling.zip';
		$locked  = $dir . '/unsearchable';
		$child   = $locked . '/missing.zip';
		try {
			TempFixtureHelper::write_file( $file, 'probe-payload' );
			$stat = TemporaryArchive::read_stat( $file );
			self::assertIsArray( $stat );
			self::assertSame( RegularFileStat::read( $file ), $stat );
			self::assertFalse( TemporaryArchive::is_absent( $file ) );
			self::assertFalse( TemporaryArchive::is_absent( $file . '/' ) );
			self::assertFalse( TemporaryArchive::is_absent( $file . '\\' ) );

			self::assertNull( TemporaryArchive::read_stat( $missing ) );
			self::assertTrue( TemporaryArchive::is_absent( $missing ) );
			self::assertFalse( TemporaryArchive::is_absent( $dir . '/no-such-parent/absent.zip' ) );
			self::assertNull( TemporaryArchive::read_stat( $dir ) );
			self::assertFalse( TemporaryArchive::is_absent( $dir ) );

			if ( function_exists( 'symlink' ) && @symlink( $file, $symlink ) && @symlink( $missing, $dangled ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Symlink creation can fail on unprivileged Windows hosts.
				self::assertNull( TemporaryArchive::read_stat( $symlink ) );
				self::assertFalse( TemporaryArchive::is_absent( $symlink ) );
				self::assertNull( TemporaryArchive::read_stat( $dangled ) );
				self::assertFalse( TemporaryArchive::is_absent( $dangled ) );
			}

			foreach ( array( '', '   ', $missing . "\0", 'file://' . $missing, 'https://example.org/a.zip', 'data:text/plain,abc' ) as $non_local ) {
				self::assertNull( TemporaryArchive::read_stat( $non_local ) );
				self::assertFalse( TemporaryArchive::is_absent( $non_local ) );
			}

			// Custom warning-to-exception error handler must never escape read_stat() or is_absent().
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Verify scoped warning suppression against a throwing host handler.
			set_error_handler(
				static function ( int $severity, string $message ): never {
					throw new RuntimeException( $message, $severity );
				}
			);
			try {
				self::assertNull( TemporaryArchive::read_stat( $missing ) );
				self::assertTrue( TemporaryArchive::is_absent( $missing ) );
			} finally {
				restore_error_handler();
			}

			if ( 'Windows' !== PHP_OS_FAMILY ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Verify unsearchable parent directory fails closed.
				if ( mkdir( $locked, 0700 ) && chmod( $locked, 0000 ) && ! is_executable( $locked ) ) {
					self::assertFalse( TemporaryArchive::is_absent( $child ) );
				}
				// An executable regular file as the parent must not satisfy the parent-directory check.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Mark fixture file executable to test is_dir($parent) guard.
				if ( chmod( $file, 0700 ) && is_executable( $file ) ) {
					self::assertFalse( TemporaryArchive::is_absent( $file . '/child.zip' ) );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore regular file permissions.
					chmod( $file, 0600 );
				}
			}

			// Under open_basedir, symlinks pointing outside the allowed tree must fail closed (not report absent), while truly missing files inside the allowed tree still report absent.
			$outside         = TempFixtureHelper::create_dir( 'ran-archive-outside-' );
			$outside_target  = $outside . '/secret.txt';
			$outside_missing = $outside . '/missing.txt';
			$live_out_link   = $dir . '/live-out-link';
			$dang_out_link   = $dir . '/dang-out-link';
			try {
				TempFixtureHelper::write_file( $outside_target, 'outside' );
				if ( function_exists( 'symlink' ) && @symlink( $outside_target, $live_out_link ) && @symlink( $outside_missing, $dang_out_link ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Symlink creation can fail on unprivileged Windows hosts.
					$allowed_basedir = ( realpath( $dir ) ?: $dir ) . PATH_SEPARATOR . dirname( __DIR__, 2 ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Fallback when realpath fails on virtual paths.
					$probe           = TempFixtureHelper::run_process(
						array(
							PHP_BINARY,
							'-d',
							'open_basedir=' . $allowed_basedir,
							dirname( __DIR__ ) . '/fixtures/open-basedir-probe.php',
							$live_out_link,
							$dang_out_link,
							$outside_missing,
							$missing,
						)
					);
					self::assertSame( 0, $probe['exit'], $probe['stderr'] );
					$decoded = json_decode( $probe['stdout'], true, 16, JSON_THROW_ON_ERROR );
					self::assertIsArray( $decoded );
					$expected_probe = array(
						$live_out_link   => array(
							'read_stat' => null,
							'is_absent' => false,
						),
						$dang_out_link   => array(
							'read_stat' => null,
							'is_absent' => false,
						),
						$outside_missing => array(
							'read_stat' => null,
							'is_absent' => false,
						),
						$missing         => array(
							'read_stat' => null,
							'is_absent' => true,
						),
					);
					self::assertSame( $expected_probe, $decoded );
				}
			} finally {
				TempFixtureHelper::remove_path( $live_out_link, $dang_out_link, $outside );
			}
		} finally {
			TempFixtureHelper::remove_path( $dir );
		}
	}

	/** @return array<string, array{0:string,1:string,2:int,3:?string,4:?int,5:bool}> */
	public static function provide_invalid_custody_arguments(): array {
		$sha = str_repeat( 'a', 64 );
		return array(
			'empty path'       => array( '', 'ran-', 10, null, null, true ),
			'whitespace path'  => array( '   ', 'ran-', 10, null, null, true ),
			'nul path'         => array( "/tmp/a\0b", 'ran-', 10, null, null, true ),
			'stream wrapper'   => array( 'php://temp', 'ran-', 10, null, null, true ),
			'data uri'         => array( 'data:text/plain,abc', 'ran-', 10, null, null, true ),
			'empty prefix'     => array( '/tmp', '', 10, null, null, false ),
			'dot prefix'       => array( '/tmp', '.ran-', 10, null, null, false ),
			'dash prefix'      => array( '/tmp', '-ran-', 10, null, null, false ),
			'slash prefix'     => array( '/tmp', 'a/b-', 10, null, null, false ),
			'backslash prefix' => array( '/tmp', 'a\\b-', 10, null, null, false ),
			'dotdot prefix'    => array( '/tmp', 'ran..a', 10, null, null, false ),
			'long prefix'      => array( '/tmp', str_repeat( 'a', 65 ), 10, null, null, false ),
			'zero limit'       => array( '/tmp', 'ran-', 0, null, null, true ),
			'zero expected'    => array( '/tmp', 'ran-', 10, null, 0, true ),
			'expected > limit' => array( '/tmp', 'ran-', 10, null, 11, true ),
			'uppercase sha256' => array( '/tmp', 'ran-', 10, strtoupper( $sha ), null, true ),
			'short sha256'     => array( '/tmp', 'ran-', 10, 'abc123', null, true ),
		);
	}

	#[DataProvider( 'provide_invalid_custody_arguments' )]
	public function test_stage_exclusive_and_fingerprint_reject_invalid_arguments( string $path, string $prefix, int $limit, ?string $sha256, ?int $expected_bytes, bool $check_fingerprint ): void {
		$acquire = static fn () => self::fail( 'Acquire must not run for invalid arguments.' );
		self::assert_throws( static fn () => TemporaryArchive::stage_exclusive( $path, $prefix, $acquire, $limit, $sha256, $expected_bytes ), InvalidArgumentException::class );
		if ( $check_fingerprint ) {
			self::assert_throws( static fn () => TemporaryArchive::fingerprint( $path, $limit, $sha256, $expected_bytes ), InvalidArgumentException::class );
		}
	}

	public function test_stage_exclusive_holds_verified_archive_and_guards_directory_and_failures(): void {
		$dir     = TempFixtureHelper::create_dir( 'ran-stage-' );
		$link    = $dir . '-sym';
		$file    = $dir . '/not-a-dir';
		$payload = 'staged archive payload';
		$digest  = hash( 'sha256', $payload );
		try {
			TempFixtureHelper::write_file( $file, 'x' );
			$write  = static fn ( string $dst, int $limit ) => TempFixtureHelper::write_file( $dst, 64 === $limit ? $payload : '' );
			$staged = TemporaryArchive::stage_exclusive( $dir . '/', 'ran-branch-', $write, 64, $digest, strlen( $payload ) );
			self::assertFileExists( $staged['path'] );
			self::assertStringStartsWith( 'ran-branch-', basename( $staged['path'] ) );
			self::assertSame( $digest, $staged['sha256'] );
			self::assertSame( RegularFileStat::read( $staged['path'] ), $staged['stat'] );
			if ( 'Windows' !== PHP_OS_FAMILY ) {
				self::assertSame( 0, $staged['stat']['mode'] & 0077 );
			}
			self::assertTrue( TemporaryArchive::delete_owned( $staged['path'], $staged['stat'], $digest ) );
			self::assertFileDoesNotExist( $staged['path'] );

			$bad_dirs = array( $dir . '/missing', $file );
			if ( function_exists( 'symlink' ) && @symlink( $dir, $link ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Symlink creation can fail on unprivileged Windows hosts.
				$bad_dirs[] = $link;
				$bad_dirs[] = $link . '/';
			}
			foreach ( $bad_dirs as $bad_dir ) {
				self::assert_throws( static fn () => TemporaryArchive::stage_exclusive( $bad_dir, 'ran-', static function (): void {}, 64 ), TemporaryArchiveException::class, 'allocation_failed', $bad_dir );
			}

			$cases = array(
				'empty'         => array( '', 64, null, null, 'archive_empty' ),
				'oversized'     => array( $payload, 10, null, null, 'archive_size_exceeded' ),
				'size mismatch' => array( $payload, 64, 10, null, 'archive_size_mismatch' ),
				'bad digest'    => array( $payload, 64, strlen( $payload ), hash( 'sha256', 'other' ), 'digest_mismatch' ),
			);
			foreach ( $cases as $label => [ $bytes, $limit, $exp_size, $exp_sha, $reason ] ) {
				$seen    = '';
				$acquire = static function ( string $dst ) use ( $bytes, &$seen ): void {
					$seen = $dst;
					TempFixtureHelper::write_file( $dst, $bytes );
				};
				self::assert_throws( static fn () => TemporaryArchive::stage_exclusive( $dir, 'ran-', $acquire, $limit, $exp_sha, $exp_size ), TemporaryArchiveException::class, $reason, $label );
				self::assertFileDoesNotExist( $seen, $label );
			}

			$cause      = new RuntimeException( 'Acquire failed.' );
			$seen       = '';
			$failing_cb = static function ( string $dst ) use ( $cause, &$seen ): void {
				$seen = $dst;
				TempFixtureHelper::write_file( $dst, 'partial' );
				throw $cause;
			};
			self::assertSame( $cause, self::assert_throws( static fn () => TemporaryArchive::stage_exclusive( $dir, 'ran-', $failing_cb, 64 ), RuntimeException::class ) );
			self::assertFileDoesNotExist( $seen );

			$swapped = '';
			$swap_cb = static function ( string $dst ) use ( $dir, &$swapped ): void {
				$swapped = $dst;
				TempFixtureHelper::write_file( $dir . '/foreign.tmp', 'foreign-data' );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Replace staged path with a distinct inode during acquire.
				self::assertTrue( rename( $dir . '/foreign.tmp', $dst ) );
			};
			self::assert_throws( static fn () => TemporaryArchive::stage_exclusive( $dir, 'ran-', $swap_cb, 64 ), TemporaryArchiveException::class, 'archive_identity_changed' );
			self::assertStringEqualsFile( $swapped, 'foreign-data' );
		} finally {
			TempFixtureHelper::remove_path( $link, $dir );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_stage_exclusive_zero_inode_cleanup_close_failure_and_post_close_swap(): void {
		require_once dirname( __DIR__ ) . '/fixtures/archive-digest-io.php';
		self::$zero_inode = true;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Model warning-to-exception host handler.
		set_error_handler( static fn ( int $s, string $m, string $f, int $l ) => throw new ErrorException( $m, 0, $s, $f, $l ) );
		$dir     = TempFixtureHelper::create_dir( 'ran-stage-zero-' );
		$payload = 'zero inode staged';
		$digest  = hash( 'sha256', $payload );
		try {
			$staged = TemporaryArchive::stage_exclusive( $dir, 'ran-', static fn ( string $dst ) => TempFixtureHelper::write_file( $dst, $payload ), 64, $digest, strlen( $payload ) );
			self::assertSame( 0, $staged['stat']['ino'] );
			self::assertTrue( TemporaryArchive::delete_owned( $staged['path'], $staged['stat'], $digest ) );

			$seen  = '';
			$write = static function ( string $dst ) use ( $payload, &$seen ): void {
				$seen = $dst;
				TempFixtureHelper::write_file( $dst, $payload );
			};
			$throw = static function ( string $dst ) use ( $write ): void {
				$write( $dst );
				throw new RuntimeException( 'boom' );
			};
			self::assertSame( 'boom', self::assert_throws( static fn () => TemporaryArchive::stage_exclusive( $dir, 'ran-', $throw, 64 ), RuntimeException::class )->getMessage() );
			self::assertFileDoesNotExist( $seen );

			self::assert_throws( static fn () => TemporaryArchive::stage_exclusive( $dir, 'ran-', $write, 64, hash( 'sha256', 'wrong' ) ), TemporaryArchiveException::class, 'digest_mismatch' );
			self::assertFileDoesNotExist( $seen );

			foreach ( array( null, 0 ) as $pre_close_short_read ) {
				$replaced                    = false;
				$tampered                    = str_repeat( 'Z', strlen( $payload ) );
				self::$short_hash_read       = $pre_close_short_read;
				self::$after_fclose_callback = static function () use ( &$seen, &$replaced, $tampered ): void {
					if ( ! $replaced && '' !== $seen && is_file( $seen ) ) {
						$replaced              = true;
						self::$short_hash_read = null;
						TempFixtureHelper::write_file( $seen, $tampered );
					}
				};
				self::assert_throws( static fn () => TemporaryArchive::stage_exclusive( $dir, 'ran-', $write, 64 ), TemporaryArchiveException::class, 'archive_identity_changed' );
				self::assertStringEqualsFile( $seen, $tampered );
				self::$short_hash_read       = null;
				self::$after_fclose_callback = null;
				TempFixtureHelper::remove_path( $seen );
			}

			self::$fail_fclose = true;
			self::assert_throws( static fn () => TemporaryArchive::stage_exclusive( $dir, 'ran-', $write, 64 ), TemporaryArchiveException::class, 'allocation_failed' );
			self::assertFileDoesNotExist( $seen );
		} finally {
			restore_error_handler();
			self::$zero_inode            = false;
			self::$fail_fclose           = false;
			self::$short_hash_read       = null;
			self::$after_fclose_callback = null;
			TempFixtureHelper::remove_path( $dir );
		}
	}

	public function test_verify_stat_and_fingerprint_enforce_custody_bounds_and_errors(): void {
		$dir     = TempFixtureHelper::create_dir( 'ran-custody-' );
		$file    = $dir . '/held.zip';
		$empty   = $dir . '/empty.zip';
		$link    = $dir . '/sym.zip';
		$hard    = $dir . '/hard.zip';
		$swap    = $dir . '/swap.zip';
		$payload = 'held archive bytes';
		$digest  = hash( 'sha256', $payload );
		try {
			TempFixtureHelper::write_file( $file, $payload );
			TempFixtureHelper::write_file( $empty, '' );
			$stat = TemporaryArchive::read_stat( $file );
			self::assertIsArray( $stat );

			self::assertSame( $stat, TemporaryArchive::verify_stat( $file, $stat ) );
			self::assertSame( $stat, TemporaryArchive::verify_stat( $file, $stat, strlen( $payload ) ) );
			self::assertNull( TemporaryArchive::verify_stat( $file, $stat, strlen( $payload ) + 1 ) );
			self::assertNull( TemporaryArchive::verify_stat( $dir . '/missing.zip', $stat ) );
			self::assertNull( TemporaryArchive::verify_stat( 'php://temp', $stat ) );
			foreach ( array( 0, -1 ) as $bad_size ) {
				self::assert_throws( static fn () => TemporaryArchive::verify_stat( $file, $stat, $bad_size ), InvalidArgumentException::class );
			}

			$fp = TemporaryArchive::fingerprint( $file, 64, $digest, strlen( $payload ), $stat );
			self::assertSame( $stat, $fp['stat'] );
			self::assertSame( $digest, $fp['sha256'] );
			self::assertSame( $digest, TemporaryArchive::fingerprint( $file, 64 )['sha256'] );
			$stale        = $stat;
			$stale['ino'] = $stat['ino'] + 1;
			$fp_cases     = array(
				'missing'       => array( $dir . '/missing.zip', 64, null, null, null, 'read_failed' ),
				'empty'         => array( $empty, 64, null, null, null, 'archive_empty' ),
				'oversized'     => array( $file, 5, null, null, null, 'archive_size_exceeded' ),
				'size mismatch' => array( $file, 64, null, 5, null, 'archive_size_mismatch' ),
				'bad digest'    => array( $file, 64, hash( 'sha256', 'other' ), null, null, 'digest_mismatch' ),
				'stale stat'    => array( $file, 64, $digest, strlen( $payload ), $stale, 'archive_identity_changed' ),
			);
			if ( function_exists( 'symlink' ) && @symlink( $file, $link ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Symlink creation can fail on unprivileged Windows hosts.
				self::assertNull( TemporaryArchive::verify_stat( $link, $stat ) );
				$fp_cases['symlink'] = array( $link, 64, null, null, null, 'read_failed' );
			}
			foreach ( $fp_cases as $label => [ $target, $limit, $sha, $bytes, $exp_stat, $reason ] ) {
				self::assert_throws( static fn () => TemporaryArchive::fingerprint( $target, $limit, $sha, $bytes, $exp_stat ), TemporaryArchiveException::class, $reason, $label );
			}

			if ( function_exists( 'link' ) && @link( $file, $hard ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hardlink creation can fail on restricted filesystems.
				$linked = TemporaryArchive::read_stat( $file );
				self::assertIsArray( $linked );
				self::assertNull( TemporaryArchive::verify_stat( $file, $stat ) );
				self::assertNull( TemporaryArchive::verify_stat( $file, $linked ) );
				self::assert_throws( static fn () => TemporaryArchive::fingerprint( $file, 64, $digest, strlen( $payload ), $linked ), TemporaryArchiveException::class, 'archive_identity_changed' );
				TempFixtureHelper::remove_path( $hard );
				$stat = TemporaryArchive::read_stat( $file );
				self::assertIsArray( $stat );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Shift mtime to test stat drift rejection.
			self::assertTrue( touch( $file, $stat['mtime'] - 10 ) );
			self::assertNull( TemporaryArchive::verify_stat( $file, $stat ) );
			$stat = TemporaryArchive::read_stat( $file );
			self::assertIsArray( $stat );
			TempFixtureHelper::write_file( $file, 'mutated bytes' );
			self::assertNull( TemporaryArchive::verify_stat( $file, $stat ) );

			$stat = TemporaryArchive::read_stat( $file );
			self::assertIsArray( $stat );
			TempFixtureHelper::write_file( $swap, 'mutated bytes' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Hold original inode to prevent reuse across rename.
			$held = fopen( $file, 'rb' );
			self::assertIsResource( $held );
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Replace held archive with distinct inode.
				self::assertTrue( rename( $swap, $file ) );
				self::assertNull( TemporaryArchive::verify_stat( $file, $stat ) );
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release held fixture handle.
				fclose( $held );
			}
		} finally {
			TempFixtureHelper::remove_path( $dir );
		}
	}

	/**
	 * @template E of \Throwable
	 * @param callable(): mixed $operation
	 * @param class-string<E>   $expected_class
	 * @return E
	 */
	private static function assert_throws( callable $operation, string $expected_class, ?string $reason = null, string $label = '' ): \Throwable {
		try {
			$operation();
			self::fail( 'Expected ' . $expected_class . ( '' !== $label ? ': ' . $label : '' ) );
		} catch ( \Throwable $caught ) {
			self::assertInstanceOf( $expected_class, $caught, $label );
			if ( null !== $reason ) {
				self::assertInstanceOf( TemporaryArchiveException::class, $caught, $label );
				self::assertSame( $reason, $caught->reason(), $label );
			}
			return $caught;
		}
	}
}
