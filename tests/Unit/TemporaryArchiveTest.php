<?php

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
use RAN\UpdaterSupport\V1\TemporaryArchive;
use RAN\UpdaterSupport\V1\TemporaryArchiveException;
use RuntimeException;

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
	/** @var array<string, int> */
	public static array $fstat_override = array();
	public static ?int $short_hash_read = null;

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
		$path     = self::allocate();
		$hash     = hash( 'sha256', 'archive data' );
		$resolved = realpath( $path );
		self::assertIsString( $resolved );
		try {
			$value = TemporaryArchive::with_archive(
				static fn (): string => $path,
				static function ( string $destination, int $limit ) use ( $resolved ): void {
					self::assertSame( $resolved, $destination );
					self::assertSame( 20, $limit );
					self::write( $destination, 'archive data' );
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
			self::remove( $path );
		}
	}

	public function test_allocation_failures_throw_typed_reason(): void {
		$non_empty = self::allocate();
		$link      = $non_empty . '-link';
		try {
			self::write( $non_empty, 'preexisting' );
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
			if ( is_link( $link ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the symlink fixture created by this test.
				unlink( $link );
			}
			self::remove( $non_empty );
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
			$path = self::allocate();
			try {
				TemporaryArchive::with_archive(
					static fn (): string => $path,
					static function ( string $destination ) use ( $contents ): void {
						self::write( $destination, $contents );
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
				self::remove( $path );
			}
		}
	}

	public function test_identity_change_during_acquisition_throws_typed_reason(): void {
		$path = self::allocate();
		try {
			TemporaryArchive::with_archive(
				static fn (): string => $path,
				static function ( string $destination ): void {
					self::remove( $destination );
				},
				static fn (): string => 'handed off',
				20
			);
			self::fail( 'Missing file after acquire was accepted.' );
		} catch ( TemporaryArchiveException $failure ) {
			self::assertSame( 'archive_identity_changed', $failure->reason() );
		} finally {
			self::remove( $path );
		}

		$path        = self::allocate();
		$replacement = self::allocate();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Keep the original inode live so Linux ext4/tmpfs cannot reuse it on rename().
		$held = fopen( $path, 'rb' );
		self::assertIsResource( $held );
		try {
			self::write( $replacement, 'swapped data' );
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
			self::remove( $replacement );
			self::remove( $path );
		}
	}

	public function test_acquisition_and_consumer_exceptions_preserve_cleanup(): void {
		$expected = new RuntimeException( 'Test callback failed.' );
		foreach ( array( true, false ) as $fail_acquire ) {
			$path = self::allocate();
			try {
				TemporaryArchive::with_archive(
					static fn (): string => $path,
					static function ( string $destination ) use ( $fail_acquire, $expected ): void {
						self::write( $destination, 'archive data' );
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
				self::remove( $path );
			}
		}
	}

	public function test_consumer_can_remove_the_archive(): void {
		$path = self::allocate();
		try {
			TemporaryArchive::with_archive(
				static fn (): string => $path,
				static function ( string $destination ): void {
					self::write( $destination, 'archive data' );
				},
				self::remove( ... ),
				20
			);
			self::assertFileDoesNotExist( $path );
		} finally {
			self::remove( $path );
		}
	}

	public function test_relative_allocation_is_cleaned_up_after_a_working_directory_change(): void {
		$directory = getcwd();
		self::assertIsString( $directory );
		$path     = self::allocate();
		$resolved = realpath( $path );
		self::assertIsString( $resolved );

		try {
			self::assertTrue( chdir( dirname( $path ) ) );
			TemporaryArchive::with_archive(
				static fn (): string => basename( $path ),
				static function ( string $destination ) use ( $directory, $resolved ): void {
					self::assertSame( $resolved, $destination );
					self::assertTrue( chdir( $directory ) );
					self::write( $destination, 'archive data' );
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
			self::remove( $path );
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
				self::remove( $archive );
				self::write( $archive, $contents );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match the replaced file's metadata, or differ only by the given bits.
				self::assertTrue( chmod( $archive, ( $mode & 07777 ) ^ $mode_bits ) );
			};
		};
		$write   = static function ( string $destination ): void {
			self::write( $destination, 'archive data' );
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
			$path = self::allocate();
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
				self::remove( $path );
			}
		}
	}

	/** @return array<string, array{bool, bool, array<string, int>, ?int, ?string}> */
	public static function digest_io_cases(): array {
		return array(
			'non-blocking regular handle' => array( false, false, array(), null, null ),
			'fopen fails'                 => array( true, false, array(), null, 'read_failed' ),
			'fstat fails'                 => array( false, true, array(), null, 'read_failed' ),
			'fstat reports fifo mode'     => array( false, false, array( 'mode' => 0010600 ), null, 'archive_identity_changed' ),
			'fstat reports swapped inode' => array( false, false, array( 'ino' => -1 ), null, 'archive_identity_changed' ),
			'fstat reports swapped dev'   => array( false, false, array( 'dev' => -1 ), null, 'archive_identity_changed' ),
			'fstat reports changed size'  => array( false, false, array( 'size' => 11 ), null, 'archive_identity_changed' ),
			'short hash stream read'      => array( false, false, array(), 5, 'read_failed' ),
		);
	}

	/** @param array<string, int> $fstat_override Field overrides for fstat(). */
	#[DataProvider( 'digest_io_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_digest_uses_nonblocking_open_and_verifies_fstat(
		bool $fail_open,
		bool $fail_fstat,
		array $fstat_override,
		?int $short_hash_read,
		?string $expected_reason
	): void {
		require_once dirname( __DIR__ ) . '/fixtures/archive-digest-io.php';
		self::$fail_open       = $fail_open;
		self::$fail_fstat      = $fail_fstat;
		self::$fstat_override  = $fstat_override;
		self::$short_hash_read = $short_hash_read;

		$path = self::allocate();
		try {
			$result = TemporaryArchive::with_archive(
				static fn (): string => $path,
				static function ( string $destination ): void {
					self::write( $destination, 'archive data' );
				},
				static fn ( string $archive, string $digest, int $size ): int => $size,
				20
			);
			self::assertNull( $expected_reason );
			self::assertSame( 12, $result );
		} catch ( TemporaryArchiveException $failure ) {
			self::assertSame( $expected_reason, $failure->reason() );
		} finally {
			self::assertSame( array( 'rbn' ), self::$modes );
			foreach ( self::$handles as $handle ) {
				self::assertFalse( is_resource( $handle ) );
			}
			self::remove( $path );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_zero_inode_cleanup_preserves_digest_failure_as_previous(): void {
		require_once dirname( __DIR__ ) . '/fixtures/archive-digest-io.php';
		self::$zero_inode        = true;
		self::$fail_open_on_call = 2;

		$path = self::allocate();
		try {
			TemporaryArchive::with_archive(
				static fn (): string => $path,
				static function ( string $destination ): void {
					self::write( $destination, 'archive data' );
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
			self::remove( $path );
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

		$primary_path = self::allocate();
		$cleanup_path = self::allocate();
		try {
			$expected = new RuntimeException( 'Primary callback failure.' );
			try {
				TemporaryArchive::with_archive(
					static fn (): string => $primary_path,
					static function ( string $destination ): void {
						self::write( $destination, 'archive data' );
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
						self::write( $destination, 'archive data' );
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
			self::remove( $primary_path );
			self::remove( $cleanup_path );
		}
	}

	private static function allocate(): string {
		$path = tempnam( sys_get_temp_dir(), 'ran-archive-' );
		self::assertIsString( $path );
		return $path;
	}

	private static function write( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write the acquisition bytes to the allocated test file.
		self::assertSame( strlen( $contents ), file_put_contents( $path, $contents ) );
	}

	private static function remove( string $path ): void {
		if ( is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the allocated test file.
			unlink( $path );
		}
	}
}
