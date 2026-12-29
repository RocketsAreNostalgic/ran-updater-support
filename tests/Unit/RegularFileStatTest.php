<?php
/**
 * Unit tests for RegularFileStat native lstat snapshots and wrapper-path refusal.
 *
 * @package RAN\UpdaterSupport\V1\Tests
 */

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests;

use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\RegularFileStat;
use RAN\UpdaterSupport\V1\Tests\Fixtures\TempFixtureHelper;

require_once dirname( __DIR__ ) . '/fixtures/TempFixtureHelper.php';

/** Verifies RegularFileStat field fidelity, symlink refusal, and stream-wrapper guards. */
final class RegularFileStatTest extends TestCase {

	public function test_reads_native_facts_across_modes_and_link_counts(): void {
		$path = TempFixtureHelper::create_file( 'ran-stat-' );
		$link = $path . '-hardlink';
		try {
			$initial = RegularFileStat::read( $path );
			$native  = lstat( $path );
			self::assertIsArray( $initial );
			self::assertIsArray( $native );
			$keys = array( 'dev', 'ino', 'mode', 'nlink', 'uid', 'gid', 'size', 'mtime', 'ctime' );
			self::assertSame( $keys, array_keys( $initial ) );
			foreach ( $keys as $key ) {
				self::assertSame( $native[ $key ], $initial[ $key ] );
			}
			self::assertSame( 0600, $initial['mode'] & 0777 );
			self::assertSame( 0, $initial['size'] );
			self::assertSame( 1, $initial['nlink'] );

			TempFixtureHelper::write_file( $path, 'zip' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Change the actual mode observed by the native snapshot.
			self::assertTrue( chmod( $path, 0400 ) );
			self::assertTrue( link( $path, $link ) );
			$current = RegularFileStat::read( $path );
			self::assertIsArray( $current );
			self::assertSame( $initial['dev'], $current['dev'] );
			self::assertSame( $initial['ino'], $current['ino'] );
			self::assertSame( 0400, $current['mode'] & 0777 );
			self::assertSame( 3, $current['size'] );
			self::assertSame( 2, $current['nlink'] );
			self::assertSame( $current, RegularFileStat::read( $link ) );
		} finally {
			TempFixtureHelper::remove_path( $link, $path );
		}
	}

	public function test_unavailable_and_non_regular_entries_return_null(): void {
		$path     = TempFixtureHelper::create_file( 'ran-stat-' );
		$link     = $path . '-symlink';
		$dangling = $path . '-dangling';
		$missing  = $path . '-missing';
		try {
			self::assertTrue( symlink( $path, $link ) );
			self::assertTrue( symlink( $missing, $dangling ) );
			self::assertNull( RegularFileStat::read( $link ) );
			self::assertNull( RegularFileStat::read( $dangling ) );
			self::assertNull( RegularFileStat::read( dirname( $path ) ) );
			self::assertNull( RegularFileStat::read( $missing ) );
			self::assertNull( RegularFileStat::read( 'file://' . $path ) );
			self::assertNull( RegularFileStat::read( $path . "\0" ) );
			self::assertNull( RegularFileStat::read( '' ) );
		} finally {
			TempFixtureHelper::remove_path( $link, $dangling, $path );
		}
	}

	public function test_rejects_wrapper_paths_before_native_stat(): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Detect native stat warnings in this test even when PHP silences them.
		set_error_handler(
			static function ( int $severity, string $message ): never {
				self::fail( $message );
			},
			E_WARNING
		);
		try {
			foreach (
				array(
					'12fixture://sample',
					'+fixture://sample',
					'-fixture://sample',
					'.fixture://sample',
					'data:,sample',
					'DATA:,sample',
					'Data:,sample',
					'dAtA:text/plain;base64,YQ==',
					'FILE:///etc/hosts',
					'PHAR://sample',
				) as $path
			) {
				self::assertNull( RegularFileStat::read( $path ), $path );
			}
		} finally {
			restore_error_handler();
		}
	}
}
