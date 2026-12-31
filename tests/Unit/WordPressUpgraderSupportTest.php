<?php
/**
 * Unit tests for WordPressUpgraderSupport maintenance, backup, hook, and output-buffer helpers.
 *
 * @package RAN\UpdaterSupport\V1\Tests\Unit
 */

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\RegularFileStat;
use RAN\UpdaterSupport\V1\Tests\Fixtures\FakeTempBackupUpgrader;
use RAN\UpdaterSupport\V1\Tests\Fixtures\TempFixtureHelper;
use RAN\UpdaterSupport\V1\WordPressUpgraderSupport;
use RuntimeException;
use stdClass;

require_once dirname( __DIR__ ) . '/fixtures/TempFixtureHelper.php';

/** Verifies shared WordPress WP_Upgrader lifecycle helpers without WordPress runtime stubs. */
final class WordPressUpgraderSupportTest extends TestCase {

	private string $temp_root = '';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->temp_root = TempFixtureHelper::create_dir( 'ran-updater-support-upgrader-' );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		TempFixtureHelper::remove_path( $this->temp_root );
	}

	public function test_is_maintenance_active_honors_expiry_and_fails_closed_on_invalid_markers(): void {
		$now  = 1700001000;
		$path = $this->temp_root . '/.maintenance';

		// Missing file is inactive; blank/stream-wrapper/NUL paths fail closed.
		self::assertFalse( WordPressUpgraderSupport::is_maintenance_active( $path, $now ) );
		foreach ( array( '', '   ', "bad\0path", 'php://memory', 'data:text/plain,x', null ) as $invalid_path ) {
			self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( $invalid_path, $now ) );
		}

		// Active at 599s, expired at 600s, active for future timestamps, and supports optional closing tag.
		TempFixtureHelper::write_file( $path, '<?php $upgrading = ' . ( $now - 599 ) . '; ?>' );
		self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( $path, $now ) );

		TempFixtureHelper::write_file( $path, '<?php $upgrading = ' . ( $now - 600 ) . ";\n" );
		self::assertFalse( WordPressUpgraderSupport::is_maintenance_active( $path, $now ) );

		TempFixtureHelper::write_file( $path, '<?php $upgrading = ' . ( $now + 30 ) . '; ?>' );
		self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( $path, $now ) );

		// Malformed, zero, negative, overflowing, and oversized (>512 bytes) markers fail closed.
		foreach ( array(
			'',
			'<?php $upgrading = 0; ?>',
			'<?php $upgrading = -10; ?>',
			'<?php $upgrading = 9999999999999999999; ?>',
			'<?php $upgrading = ' . ( $now - 700 ) . '; echo "extra"; ?>',
			'<?php $upgrading = ' . ( $now - 700 ) . ';' . str_repeat( ' ', 500 ),
		) as $bad_marker ) {
			TempFixtureHelper::write_file( $path, $bad_marker );
			self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( $path, $now ) );
		}

		// Directory, live symlink, and dangling symlink fail closed.
		$dir_marker = $this->temp_root . '/dir-maintenance';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create directory marker fixture.
		self::assertTrue( mkdir( $dir_marker, 0700 ) );
		self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( $dir_marker, $now ) );

		$expired_target = $this->temp_root . '/expired-target';
		TempFixtureHelper::write_file( $expired_target, '<?php $upgrading = ' . ( $now - 700 ) . '; ?>' );
		$live_link = $this->temp_root . '/live-link';
		self::assertTrue( symlink( $expired_target, $live_link ) );
		self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( $live_link, $now ) );

		$dangling_link = $this->temp_root . '/dangling-link';
		self::assertTrue( symlink( $this->temp_root . '/missing-target', $dangling_link ) );
		self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( $dangling_link, $now ) );

		// Unreadable regular .maintenance file and unsearchable parent directory fail closed as active (when not running as root).
		if ( ! function_exists( 'posix_geteuid' ) || 0 !== posix_geteuid() ) {
			$unreadable = $this->temp_root . '/unreadable-maintenance';
			TempFixtureHelper::write_file( $unreadable, '<?php $upgrading = ' . ( $now - 700 ) . '; ?>' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Model an unreadable .maintenance file.
			self::assertTrue( chmod( $unreadable, 0000 ) );
			self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( $unreadable, $now ) );

			$locked_dir = $this->temp_root . '/locked-parent';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create parent directory for unsearchable-parent fail-closed test.
			self::assertTrue( mkdir( $locked_dir, 0700 ) );
			TempFixtureHelper::write_file( $locked_dir . '/.maintenance', '<?php $upgrading = ' . ( $now - 10 ) . '; ?>' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make parent directory unsearchable so absence cannot be verified.
			self::assertTrue( chmod( $locked_dir, 0000 ) );
			self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( $locked_dir . '/.maintenance', $now ) );
			self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( $locked_dir . '/absent', $now ) );
		}

		// Missing parent directory fails closed because absence cannot be confirmed.
		self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( $this->temp_root . '/no-such-dir/.maintenance', $now ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_is_maintenance_active_fails_closed_under_blank_abspath(): void {
		$now = 1700001000;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Models whitespace-only ABSPATH constant.
		define( 'ABSPATH', '   ' );
		self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( null, $now ) );
	}

	public function test_is_maintenance_active_fails_closed_under_open_basedir_without_warnings(): void {
		$now     = 1700001000;
		$allowed = $this->temp_root . '/allowed';
		$blocked = $this->temp_root . '/blocked';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated open_basedir test directories.
		self::assertTrue( mkdir( $allowed, 0700 ) && mkdir( $blocked, 0700 ) );
		TempFixtureHelper::write_file( $blocked . '/.maintenance', '<?php $upgrading = ' . ( $now - 700 ) . '; ?>' );

		$allowed_real = realpath( $allowed );
		$basedir      = ( is_string( $allowed_real ) ? $allowed_real : $allowed ) . PATH_SEPARATOR . dirname( __DIR__, 2 );
		$probe        = TempFixtureHelper::run_process(
			array( PHP_BINARY, '-d', 'display_errors=1', '-d', 'open_basedir=' . $basedir, dirname( __DIR__ ) . '/fixtures/open-basedir-probe.php', '--maintenance', $blocked . '/.maintenance', $blocked . '/missing', $allowed . '/absent' )
		);
		self::assertSame( 0, $probe['exit'], $probe['stderr'] );
		self::assertSame( '', $probe['stderr'] );
		$decoded = json_decode( $probe['stdout'], true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		self::assertTrue( $decoded[ $blocked . '/.maintenance' ]['maintenance_active'] ?? null );
		self::assertTrue( $decoded[ $blocked . '/missing' ]['maintenance_active'] ?? null );
		self::assertFalse( $decoded[ $allowed . '/absent' ]['maintenance_active'] ?? null );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_is_maintenance_active_uses_abspath_when_path_is_null(): void {
		$now = 1700001000;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Models WordPress core ABSPATH constant.
		define( 'ABSPATH', $this->temp_root . '/' );
		self::assertFalse( WordPressUpgraderSupport::is_maintenance_active( null, $now ) );

		TempFixtureHelper::write_file( $this->temp_root . '/.maintenance', '<?php $upgrading = ' . ( $now - 10 ) . '; ?>' );
		self::assertTrue( WordPressUpgraderSupport::is_maintenance_active( null, $now ) );

		TempFixtureHelper::write_file( $this->temp_root . '/.maintenance', '<?php $upgrading = ' . ( $now - 600 ) . '; ?>' );
		self::assertFalse( WordPressUpgraderSupport::is_maintenance_active( null, $now ) );
	}

	public function test_restored_directory_exists_accepts_real_dirs_and_refuses_symlinks_and_non_dirs(): void {
		$real_dir = $this->temp_root . '/plugin';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directory fixture.
		self::assertTrue( mkdir( $real_dir, 0700 ) );
		$file = $this->temp_root . '/regular.php';
		TempFixtureHelper::write_file( $file, '<?php' );
		$link = $this->temp_root . '/plugin-link';
		self::assertTrue( symlink( $real_dir, $link ) );

		foreach ( array( $real_dir, $real_dir . '/', $real_dir . '/.' ) as $valid_dir ) {
			self::assertTrue( WordPressUpgraderSupport::restored_directory_exists( $valid_dir ) );
		}
		foreach ( array( $link, $link . '/', $link . '/.', $file, $this->temp_root . '/missing', '', '/', $real_dir . "\0", 'php://temp' ) as $invalid_dir ) {
			self::assertFalse( WordPressUpgraderSupport::restored_directory_exists( $invalid_dir ) );
		}
	}

	public function test_restore_unscheduled_temp_backups_scopes_to_target_and_restores_prior_queue(): void {
		$installed_dir = $this->temp_root . '/installed-plugin';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create restored target directory fixture.
		self::assertTrue( mkdir( $installed_dir, 0700 ) );

		$target_backup  = self::backup_entry( 'demo' );
		$sibling_backup = self::backup_entry( 'other' );
		$prior_restore  = self::backup_entry( 'already-queued' );

		$upgrader = self::make_temp_backup_stub( array( $target_backup, $sibling_backup, $prior_restore ), array( $prior_restore ) );

		// Scoped restore runs only $target_backup and restores prior $temp_restores afterward.
		self::assertTrue( WordPressUpgraderSupport::restore_unscheduled_temp_backups( $upgrader, $target_backup, $installed_dir ) );
		self::assertSame( array( array( $target_backup ) ), $upgrader->seen_restores );
		self::assertSame( array( $prior_restore ), $upgrader->read_temp_restores() );

		// Already-scheduled backup returns null without calling restore_temp_backup().
		self::assertNull( WordPressUpgraderSupport::restore_unscheduled_temp_backups( $upgrader, $prior_restore, $installed_dir ) );
		self::assertCount( 1, $upgrader->seen_restores );

		// Unscoped restore (null $only_backup) restores all unscheduled unique backups.
		$unscoped = self::make_temp_backup_stub( array( $target_backup, $target_backup, $sibling_backup, $prior_restore ), array( $prior_restore ) );
		self::assertTrue( WordPressUpgraderSupport::restore_unscheduled_temp_backups( $unscoped, null, $installed_dir ) );
		self::assertSame( array( array( $target_backup, $sibling_backup ) ), $unscoped->seen_restores );
		self::assertSame( array( $prior_restore ), $unscoped->read_temp_restores() );

		// Symlinked or missing target directory returns false even when restore_temp_backup() returns true.
		$symlink_dir = $this->temp_root . '/installed-link';
		self::assertTrue( symlink( $installed_dir, $symlink_dir ) );
		self::assertFalse( WordPressUpgraderSupport::restore_unscheduled_temp_backups( $upgrader, $target_backup, $symlink_dir ) );
		self::assertFalse( WordPressUpgraderSupport::restore_unscheduled_temp_backups( $upgrader, $target_backup, $this->temp_root . '/missing' ) );

		// False return, truthy object (WP_Error), throwing restore, missing properties, and non-array properties fail closed (false).
		$failing                = self::make_temp_backup_stub( array( $target_backup ), array() );
		$failing->restore_value = false;
		self::assertFalse( WordPressUpgraderSupport::restore_unscheduled_temp_backups( $failing, $target_backup, $installed_dir ) );

		$wp_error_like                = self::make_temp_backup_stub( array( $target_backup ), array() );
		$wp_error_like->restore_value = new stdClass();
		self::assertFalse( WordPressUpgraderSupport::restore_unscheduled_temp_backups( $wp_error_like, $target_backup, $installed_dir ) );

		$throwing                = self::make_temp_backup_stub( array( $target_backup ), array( $prior_restore ) );
		$throwing->throw_restore = true;
		self::assertFalse( WordPressUpgraderSupport::restore_unscheduled_temp_backups( $throwing, $target_backup, $installed_dir ) );
		self::assertSame( array( $prior_restore ), $throwing->read_temp_restores() );

		$missing_props = new class() {
			public function restore_temp_backup(): bool {
				return true;
			}
		};
		self::assertFalse( WordPressUpgraderSupport::restore_unscheduled_temp_backups( $missing_props, $target_backup, $installed_dir ) );

		$corrupt_props = new class() {
			protected string $temp_backups = 'not-an-array';
			/** @var list<mixed> */
			protected array $temp_restores = array();
			public function restore_temp_backup(): bool {
				return true;
			}
		};
		self::assertFalse( WordPressUpgraderSupport::restore_unscheduled_temp_backups( $corrupt_props, $target_backup, $installed_dir ) );

		// Object without restore_temp_backup() returns null.
		self::assertNull( WordPressUpgraderSupport::restore_unscheduled_temp_backups( new stdClass(), $target_backup, $installed_dir ) );
	}

	public function test_detach_temp_backup_entry_preserves_siblings_and_handles_delete_errors(): void {
		$target_backup  = self::backup_entry( 'demo' );
		$sibling_backup = self::backup_entry( 'other' );

		// Scoped detach with delete=true deletes only $target_backup and leaves $sibling_backup intact.
		$upgrader = self::make_temp_backup_stub( array( $target_backup, $sibling_backup ), array() );
		WordPressUpgraderSupport::detach_temp_backup_entry( $upgrader, $target_backup, true );
		self::assertSame( array( array( $target_backup ) ), $upgrader->seen_deletes );
		self::assertSame( array( $sibling_backup ), $upgrader->read_temp_backups() );

		// Detaching an absent entry is a no-op and does not invoke delete_temp_backup().
		WordPressUpgraderSupport::detach_temp_backup_entry( $upgrader, $target_backup, true );
		self::assertCount( 1, $upgrader->seen_deletes );
		self::assertSame( array( $sibling_backup ), $upgrader->read_temp_backups() );

		// Scoped detach with delete=false removes entry without calling delete_temp_backup().
		$no_delete = self::make_temp_backup_stub( array( $target_backup, $sibling_backup ), array() );
		WordPressUpgraderSupport::detach_temp_backup_entry( $no_delete, $target_backup, false );
		self::assertSame( array(), $no_delete->seen_deletes );
		self::assertSame( array( $sibling_backup ), $no_delete->read_temp_backups() );

		// Throwing delete_temp_backup() is swallowed and still detaches the handled entry while preserving siblings.
		$throwing               = self::make_temp_backup_stub( array( $target_backup, $sibling_backup ), array() );
		$throwing->throw_delete = true;
		WordPressUpgraderSupport::detach_temp_backup_entry( $throwing, $target_backup, true );
		self::assertSame( array( $sibling_backup ), $throwing->read_temp_backups() );

		// Unscoped detach (null $only_backup) deletes and clears all entries.
		$unscoped = self::make_temp_backup_stub( array( $target_backup, $sibling_backup ), array() );
		WordPressUpgraderSupport::detach_temp_backup_entry( $unscoped, null, true );
		self::assertSame( array( array( $target_backup, $sibling_backup ) ), $unscoped->seen_deletes );
		self::assertSame( array(), $unscoped->read_temp_backups() );

		// Object without delete_temp_backup() still detaches handled entry when $delete is true.
		$no_delete_method = new class( array( $target_backup, $sibling_backup ) ) {
			/** @param list<array<string, string>> $temp_backups */
			public function __construct( private array $temp_backups ) {}
			/** @return list<array<string, string>> */
			public function read_temp_backups(): array {
				return $this->temp_backups;
			}
		};
		WordPressUpgraderSupport::detach_temp_backup_entry( $no_delete_method, $target_backup, true );
		self::assertSame( array( $sibling_backup ), $no_delete_method->read_temp_backups() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_theme_cache_action_arguments_and_cleanup_upgrader_hooks(): void {
		require_once dirname( __DIR__ ) . '/fixtures/wp-upgrader-support-stubs.php';

		unset( $GLOBALS['wp_filter'] );
		self::assertNull( WordPressUpgraderSupport::theme_cache_action_arguments() );

		// Non-WP_Hook global returns null.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated WordPress $wp_filter global test double.
		$GLOBALS['wp_filter'] = array( 'upgrader_process_complete' => new stdClass() );
		self::assertNull( WordPressUpgraderSupport::theme_cache_action_arguments() );

		// WP_Hook at priority 9 exposes accepted_args; other priorities or non-int counts return null.
		$hook                = new \WP_Hook();
		$hook->callbacks[10] = array( 'wp_clean_themes_cache' => array( 'accepted_args' => 2 ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated WordPress $wp_filter global test double.
		$GLOBALS['wp_filter'] = array( 'upgrader_process_complete' => $hook );
		self::assertNull( WordPressUpgraderSupport::theme_cache_action_arguments() );

		$hook->callbacks[9] = array( 'wp_clean_themes_cache' => array( 'accepted_args' => '2' ) );
		self::assertNull( WordPressUpgraderSupport::theme_cache_action_arguments() );

		$hook->callbacks[9] = array( 'wp_clean_themes_cache' => array( 'accepted_args' => 2 ) );
		self::assertSame( 2, WordPressUpgraderSupport::theme_cache_action_arguments() );

		// Plugin_Upgrader detaches upgrade and install filters.
		$GLOBALS['ran_updater_support_test_hook_log'] = array();
		$plugin_upgrader                              = new \Plugin_Upgrader();
		WordPressUpgraderSupport::cleanup_upgrader_hooks( $plugin_upgrader );
		self::assertSame(
			array(
				array( 'remove_filter', 'upgrader_pre_install', array( $plugin_upgrader, 'deactivate_plugin_before_upgrade' ), 10 ),
				array( 'remove_filter', 'upgrader_pre_install', array( $plugin_upgrader, 'active_before' ), 10 ),
				array( 'remove_filter', 'upgrader_clear_destination', array( $plugin_upgrader, 'delete_old_plugin' ), 10 ),
				array( 'remove_filter', 'upgrader_post_install', array( $plugin_upgrader, 'active_after' ), 10 ),
				array( 'remove_filter', 'upgrader_source_selection', array( $plugin_upgrader, 'check_package' ), 10 ),
			),
			$GLOBALS['ran_updater_support_test_hook_log']
		);

		// Theme_Upgrader with null theme_cache_args removes wp_clean_themes_cache at priority 9.
		$GLOBALS['ran_updater_support_test_hook_log'] = array();
		$theme_upgrader                               = new \Theme_Upgrader();
		WordPressUpgraderSupport::cleanup_upgrader_hooks( $theme_upgrader, null );
		self::assertSame(
			array(
				array( 'remove_filter', 'upgrader_pre_install', array( $theme_upgrader, 'current_before' ), 10 ),
				array( 'remove_filter', 'upgrader_post_install', array( $theme_upgrader, 'current_after' ), 10 ),
				array( 'remove_filter', 'upgrader_clear_destination', array( $theme_upgrader, 'delete_old_theme' ), 10 ),
				array( 'remove_filter', 'upgrader_source_selection', array( $theme_upgrader, 'check_package' ), 10 ),
				array( 'remove_filter', 'upgrader_post_install', array( $theme_upgrader, 'check_parent_theme_filter' ), 10 ),
				array( 'remove_action', 'upgrader_process_complete', 'wp_clean_themes_cache', 9 ),
			),
			$GLOBALS['ran_updater_support_test_hook_log']
		);

		// Theme_Upgrader with pre-existing theme_cache_args restores wp_clean_themes_cache at priority 9.
		$GLOBALS['ran_updater_support_test_hook_log'] = array();
		WordPressUpgraderSupport::cleanup_upgrader_hooks( $theme_upgrader, 2 );
		self::assertSame(
			array( 'add_action', 'upgrader_process_complete', 'wp_clean_themes_cache', 9, 2 ),
			$GLOBALS['ran_updater_support_test_hook_log'][5] ?? null
		);

		// Unrelated object is a no-op.
		$GLOBALS['ran_updater_support_test_hook_log'] = array();
		WordPressUpgraderSupport::cleanup_upgrader_hooks( new stdClass(), 2 );
		self::assertSame( array(), $GLOBALS['ran_updater_support_test_hook_log'] );
	}

	public function test_cleanup_upgrader_hooks_is_safe_without_wordpress_functions(): void {
		self::assertFalse( function_exists( 'remove_filter' ) );
		WordPressUpgraderSupport::cleanup_upgrader_hooks( new stdClass(), 2 );
		self::assertNull( WordPressUpgraderSupport::theme_cache_action_arguments() );
	}

	public function test_clean_output_buffers_unwinds_nested_removable_buffers(): void {
		$base_level = ob_get_level();
		ob_start();
		echo 'outer';
		ob_start();
		echo 'inner';
		self::assertSame( $base_level + 2, ob_get_level() );

		WordPressUpgraderSupport::clean_output_buffers( $base_level );
		self::assertSame( $base_level, ob_get_level() );

		// Negative target_level clamps to 0 without error.
		ob_start();
		WordPressUpgraderSupport::clean_output_buffers( -5 );
		self::assertSame( 0, ob_get_level() );
		while ( ob_get_level() < $base_level ) {
			ob_start();
		}
	}

	public function test_clean_output_buffers_stops_cleanly_before_non_removable_buffer(): void {
		$report = $this->temp_root . '/ob-probe.txt';
		$probe  = TempFixtureHelper::run_process( array( PHP_BINARY, dirname( __DIR__ ) . '/fixtures/non-removable-ob-probe.php', $report ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local probe summary written by child process.
		$summary = is_file( $report ) ? trim( (string) file_get_contents( $report ) ) : '';

		self::assertSame( 0, $probe['exit'] );
		self::assertSame( '1,1,0', $summary );
	}

	public function test_maintenance_ownership_window_guards_post_run_cleanup(): void {
		$path          = $this->temp_root . '/.maintenance';
		$window_start  = 1700001000;
		$window_end    = 1700001010;
		$make_upgrader = static function ( string $target, bool $unlink = true, bool $should_throw = false ): object {
			return new class( $target, $unlink, $should_throw ) {
				public int $calls = 0;

				public function __construct(
					private readonly string $target,
					private readonly bool $unlink,
					private readonly bool $should_throw
				) {}

				public function maintenance_mode( bool $enable = false ): void {
					++$this->calls;
					if ( $this->should_throw ) {
						throw new RuntimeException( 'maintenance cleanup failed' );
					}
					if ( ! $enable && $this->unlink && is_file( $this->target ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove test .maintenance fixture.
						unlink( $this->target );
					}
				}
			};
		};

		// Absent marker is not owned and never invokes maintenance_mode( false ).
		$upgrader = $make_upgrader( $path );
		self::assertFalse( WordPressUpgraderSupport::is_maintenance_owned( $window_start, $window_end, $path ) );
		self::assertFalse( WordPressUpgraderSupport::clear_owned_maintenance( $upgrader, $window_start, $window_end, $path ) );
		self::assertSame( 0, $upgrader->calls );

		// Pre-existing marker written before window_start is preserved untouched.
		TempFixtureHelper::write_file( $path, '<?php $upgrading = ' . ( $window_start - 1 ) . '; ?>' );
		self::assertFalse( WordPressUpgraderSupport::is_maintenance_owned( $window_start, $window_end, $path ) );
		self::assertFalse( WordPressUpgraderSupport::clear_owned_maintenance( $upgrader, $window_start, $window_end, $path ) );
		self::assertSame( 0, $upgrader->calls );
		self::assertFileExists( $path );

		// Concurrent manual admin update written after window_end is preserved untouched.
		TempFixtureHelper::write_file( $path, '<?php $upgrading = ' . ( $window_end + 1 ) . '; ?>' );
		self::assertFalse( WordPressUpgraderSupport::is_maintenance_owned( $window_start, $window_end, $path ) );
		self::assertFalse( WordPressUpgraderSupport::clear_owned_maintenance( $upgrader, $window_start, $window_end, $path ) );
		self::assertSame( 0, $upgrader->calls );
		self::assertFileExists( $path );

		// Symlink and malformed markers fail closed as unowned.
		$target_file = $this->temp_root . '/foreign-maintenance';
		TempFixtureHelper::write_file( $target_file, '<?php $upgrading = ' . ( $window_start + 2 ) . '; ?>' );
		$link_path = $this->temp_root . '/link-maintenance';
		self::assertTrue( symlink( $target_file, $link_path ) );
		self::assertFalse( WordPressUpgraderSupport::is_maintenance_owned( $window_start, $window_end, $link_path ) );

		TempFixtureHelper::write_file( $path, '<?php $upgrading = 0; ?>' );
		self::assertFalse( WordPressUpgraderSupport::is_maintenance_owned( $window_start, $window_end, $path ) );

		// In-window marker matching expected_stat is owned, but a replaced file with mismatched stat is refused.
		TempFixtureHelper::write_file( $path, '<?php $upgrading = ' . ( $window_start + 3 ) . '; ?>' );
		$captured_stat = RegularFileStat::read( $path );
		self::assertIsArray( $captured_stat );
		self::assertTrue( WordPressUpgraderSupport::is_maintenance_owned( $window_start, $window_end, $path, $captured_stat ) );
		$mismatched_stat         = $captured_stat;
		$mismatched_stat['size'] = $captured_stat['size'] + 1;
		self::assertFalse( WordPressUpgraderSupport::is_maintenance_owned( $window_start, $window_end, $path, $mismatched_stat ) );
		self::assertFalse( WordPressUpgraderSupport::clear_owned_maintenance( $upgrader, $window_start, $window_end, $path, $mismatched_stat ) );
		self::assertSame( 0, $upgrader->calls );

		// Throwing, no-op, and non-callable upgraders fail closed (return false) while owned marker remains.
		$throwing = $make_upgrader( $path, true, true );
		self::assertFalse( WordPressUpgraderSupport::clear_owned_maintenance( $throwing, $window_start, $window_end, $path, $captured_stat ) );
		self::assertSame( 1, $throwing->calls );
		self::assertFileExists( $path );

		$noop = $make_upgrader( $path, false );
		self::assertFalse( WordPressUpgraderSupport::clear_owned_maintenance( $noop, $window_start, $window_end, $path, $captured_stat ) );
		self::assertSame( 1, $noop->calls );
		self::assertFileExists( $path );

		self::assertFalse( WordPressUpgraderSupport::clear_owned_maintenance( new stdClass(), $window_start, $window_end, $path, $captured_stat ) );
		self::assertFileExists( $path );

		// Successful owned cleanup removes the marker and confirms positive absence.
		self::assertTrue( WordPressUpgraderSupport::clear_owned_maintenance( $upgrader, $window_start, $window_end, $path, $captured_stat ) );
		self::assertSame( 1, $upgrader->calls );
		self::assertFileDoesNotExist( $path );

		// Invalid caller bounds throw InvalidArgumentException.
		foreach ( array(
			static fn () => WordPressUpgraderSupport::is_maintenance_owned( 0, $window_end, $path ),
			static fn () => WordPressUpgraderSupport::is_maintenance_owned( $window_end, $window_start, $path ),
			static fn () => WordPressUpgraderSupport::clear_owned_maintenance( $upgrader, 0, $window_end, $path ),
		) as $invalid_window ) {
			try {
				$invalid_window();
				self::fail( 'Expected InvalidArgumentException.' );
			} catch ( InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	/** @return array<string, string> */
	private static function backup_entry( string $slug ): array {
		return array(
			'slug' => $slug,
			'src'  => '/plugins',
			'dir'  => 'plugins',
		);
	}

	/**
	 * @param list<array<string, string>> $temp_backups
	 * @param list<array<string, string>> $temp_restores
	 */
	private static function make_temp_backup_stub( array $temp_backups, array $temp_restores ): FakeTempBackupUpgrader {
		require_once dirname( __DIR__ ) . '/fixtures/FakeTempBackupUpgrader.php';
		return new FakeTempBackupUpgrader( $temp_backups, $temp_restores );
	}
}
