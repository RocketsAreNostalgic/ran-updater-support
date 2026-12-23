<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\WordPressDirectFilesystem;
use stdClass;

/** Verifies fail-closed WordPress direct-filesystem availability probing and memoization. */
final class WordPressDirectFilesystemTest extends TestCase {

	public function test_without_wordpress_probe_modes(): void {
		WordPressDirectFilesystem::reset_cache();
		unset( $GLOBALS['wp_filesystem'] );

		self::assertFalse( WordPressDirectFilesystem::is_available( require_wordpress: true ) );
		self::assertTrue( WordPressDirectFilesystem::is_available( require_wordpress: false ) );
		self::assertFalse(
			WordPressDirectFilesystem::is_available(
				require_wordpress: true,
				memoize_method: true,
				allow_fallback_without_probe: true
			)
		);

		// A non-direct $wp_filesystem global fails closed even when require_wordpress is false.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated WordPress filesystem global test double.
		$GLOBALS['wp_filesystem'] = new stdClass();
		self::assertFalse( WordPressDirectFilesystem::is_available( require_wordpress: false ) );
		self::assertFalse( WordPressDirectFilesystem::is_direct_instance( $GLOBALS['wp_filesystem'] ) );
		unset( $GLOBALS['wp_filesystem'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_probe_memoization_and_direct_instance_validation(): void {
		require_once dirname( __DIR__ ) . '/fixtures/wp-direct-filesystem-stubs.php';
		WordPressDirectFilesystem::reset_cache();

		$GLOBALS['ran_updater_support_test_fs_calls']  = 0;
		$GLOBALS['ran_updater_support_test_fs_method'] = 'direct';

		self::assertTrue( WordPressDirectFilesystem::is_direct_instance( new \WP_Filesystem_Direct( 'direct' ) ) );
		self::assertTrue( WordPressDirectFilesystem::is_direct_instance( new \WP_Filesystem_Direct( '' ) ) );
		self::assertFalse( WordPressDirectFilesystem::is_direct_instance( new \WP_Filesystem_Direct( 'ssh2' ) ) );

		// Memoized calls invoke get_filesystem_method() once until reset_cache().
		self::assertTrue( WordPressDirectFilesystem::is_available( require_wordpress: true, memoize_method: true ) );
		self::assertTrue( WordPressDirectFilesystem::is_available( require_wordpress: true, memoize_method: true ) );
		self::assertSame( 1, $GLOBALS['ran_updater_support_test_fs_calls'] );

		// Non-memoized calls observe runtime changes immediately.
		$GLOBALS['ran_updater_support_test_fs_method'] = 'ssh2';
		self::assertFalse( WordPressDirectFilesystem::is_available( require_wordpress: true, memoize_method: false ) );
		self::assertSame( 2, $GLOBALS['ran_updater_support_test_fs_calls'] );

		WordPressDirectFilesystem::reset_cache();
		self::assertFalse( WordPressDirectFilesystem::is_available( require_wordpress: true, memoize_method: true ) );
		self::assertSame( 3, $GLOBALS['ran_updater_support_test_fs_calls'] );

		// Non-direct $wp_filesystem global fails closed even when get_filesystem_method() returns direct.
		$GLOBALS['ran_updater_support_test_fs_method'] = 'direct';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated WordPress filesystem global test double.
		$GLOBALS['wp_filesystem'] = new \WP_Filesystem_Direct( 'ftpext' );
		self::assertFalse( WordPressDirectFilesystem::is_available( require_wordpress: true, memoize_method: false ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_non_direct_fs_method_constant_fails_closed(): void {
		require_once dirname( __DIR__ ) . '/fixtures/wp-direct-filesystem-stubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Models WordPress core FS_METHOD constant.
		define( 'FS_METHOD', 'ftpext' );
		$GLOBALS['ran_updater_support_test_fs_method'] = 'direct';

		self::assertFalse( WordPressDirectFilesystem::is_available( require_wordpress: true, memoize_method: false ) );
		self::assertFalse( WordPressDirectFilesystem::is_available( require_wordpress: false, memoize_method: false ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_fallback_without_probe_accepts_direct_constant_when_enabled(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Models WordPress core FS_METHOD constant.
		define( 'FS_METHOD', 'direct' );

		self::assertFalse(
			WordPressDirectFilesystem::is_available(
				require_wordpress: true,
				memoize_method: true,
				allow_fallback_without_probe: false
			)
		);
		self::assertTrue(
			WordPressDirectFilesystem::is_available(
				require_wordpress: true,
				memoize_method: true,
				allow_fallback_without_probe: true
			)
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_loads_wp_admin_file_php_from_abspath_when_probe_missing(): void {
		$root      = sys_get_temp_dir() . '/ran-updater-support-fs-' . bin2hex( random_bytes( 8 ) );
		$admin_dir = $root . '/wp-admin/includes';
		$file      = $admin_dir . '/file.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp WordPress admin path for require_once proof.
		self::assertTrue( mkdir( $admin_dir, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated get_filesystem_method() test double.
		self::assertNotFalse( file_put_contents( $file, "<?php\nfunction get_filesystem_method(): string { return 'direct'; }\n" ) );

		try {
			self::assertFalse( function_exists( 'get_filesystem_method' ) );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Models WordPress core ABSPATH constant.
			define( 'ABSPATH', $root . '/' );
			self::assertTrue( WordPressDirectFilesystem::is_available( require_wordpress: true, memoize_method: false ) );
			self::assertTrue( function_exists( 'get_filesystem_method' ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Clean up isolated temp fixture file.
			@unlink( $file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Clean up isolated temp directories.
			@rmdir( $admin_dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Clean up isolated temp directories.
			@rmdir( $root . '/wp-admin' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Clean up isolated temp directories.
			@rmdir( $root );
		}
	}
}
