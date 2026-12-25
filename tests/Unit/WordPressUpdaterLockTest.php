<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\Tests\Fixtures\FakeLockPrefixWpdb;
use RAN\UpdaterSupport\V1\Tests\Fixtures\FakeLockWpdb;
use RAN\UpdaterSupport\V1\WordPressUpdaterLock;
use RAN\UpdaterSupport\V1\WordPressUpdaterLockException;
use ReflectionProperty;
use RuntimeException;
use stdClass;

require_once dirname( __DIR__ ) . '/fixtures/FakeLockWpdb.php';
require_once dirname( __DIR__ ) . '/fixtures/FakeLockPrefixWpdb.php';

/** Verifies exact-token CAS locking, core_updater.lock guarding, and multisite scope invariants. */
final class WordPressUpdaterLockTest extends TestCase {

	public function test_token_timestamp_and_is_live_token_match_shared_fixture(): void {
		$fixture = require dirname( __DIR__ ) . '/fixtures/updater-lock-tokens.php';
		self::assertIsArray( $fixture );

		foreach ( $fixture['valid'] as $label => $case ) {
			[ $input, $expected ] = $case;
			self::assertSame( $expected, WordPressUpdaterLock::token_timestamp( $input ), $label );
		}
		foreach ( $fixture['invalid'] as $label => $input ) {
			self::assertNull( WordPressUpdaterLock::token_timestamp( $input ), $label );
			self::assertFalse( WordPressUpdaterLock::is_live_token( $input, 1_700_000_000 ), $label );
		}

		$now = 1_700_000_000;
		self::assertTrue( WordPressUpdaterLock::is_live_token( (string) $now, $now ) );
		self::assertTrue( WordPressUpdaterLock::is_live_token( (string) ( $now - 3599 ), $now ) );
		self::assertFalse( WordPressUpdaterLock::is_live_token( (string) ( $now - 3600 ), $now ) );
		self::assertTrue( WordPressUpdaterLock::is_live_token( (string) PHP_INT_MAX, $now ) );

		// core_updater.lock uses a 15-minute (900s) timeout matching WordPress Core.
		self::assertTrue( WordPressUpdaterLock::is_live_token( (string) ( $now - 899 ), $now, WordPressUpdaterLock::CORE_TIMEOUT ) );
		self::assertFalse( WordPressUpdaterLock::is_live_token( (string) ( $now - 900 ), $now, WordPressUpdaterLock::CORE_TIMEOUT ) );

		$this->expectException( InvalidArgumentException::class );
		WordPressUpdaterLock::is_live_token( (string) $now, $now, 0 );
	}

	public function test_exception_rejects_unknown_reason_and_marks_only_lock_storage_ambiguous(): void {
		foreach ( WordPressUpdaterLockException::REASONS as $reason ) {
			$exception = new WordPressUpdaterLockException( $reason );
			self::assertSame( $reason, $exception->reason() );
			self::assertSame( 'lock_storage' === $reason, $exception->is_ambiguous() );
		}
		self::assertSame(
			'WordPress updater lock value is invalid.',
			( new WordPressUpdaterLockException( 'lock_token_invalid' ) )->getMessage()
		);
		self::assertSame(
			'WordPress Core update is already running.',
			( new WordPressUpdaterLockException( 'core_lock_held' ) )->getMessage()
		);
		self::assertSame(
			'WordPress Core update lock value is invalid.',
			( new WordPressUpdaterLockException( 'core_lock_invalid' ) )->getMessage()
		);
		self::assertNotSame(
			( new WordPressUpdaterLockException( 'lock_held' ) )->getMessage(),
			( new WordPressUpdaterLockException( 'lock_token_invalid' ) )->getMessage()
		);
		self::assertNotSame(
			( new WordPressUpdaterLockException( 'lock_held' ) )->getMessage(),
			( new WordPressUpdaterLockException( 'core_lock_held' ) )->getMessage()
		);
		self::assertNotSame(
			( new WordPressUpdaterLockException( 'lock_token_invalid' ) )->getMessage(),
			( new WordPressUpdaterLockException( 'core_lock_invalid' ) )->getMessage()
		);

		$this->expectException( InvalidArgumentException::class );
		new WordPressUpdaterLockException( 'unknown_reason' );
	}

	public function test_single_site_preserves_custom_wpdb_options_table_and_exact_token_cas(): void {
		$now               = 1_700_000_000;
		$db                = new FakeLockWpdb( 'custom_options', 'wp_' );
		$lock              = new WordPressUpdaterLock( $db, static fn (): int => $now );
		$token             = $lock->acquire();
		$expected_autoload = 'off';

		self::assertMatchesRegularExpression( '/\A1700000000\.[0-9]{27}\z/D', $token );
		self::assertSame( $token, $db->rows['custom_options'][ WordPressUpdaterLock::OPTION_NAME ] ?? null );
		self::assertSame( $expected_autoload, $db->autoloads['custom_options'][ WordPressUpdaterLock::OPTION_NAME ] ?? null );
		self::assertSame( array( 'custom_options' ), array_values( array_unique( $db->queried_tables ) ) );
		self::assertSame( $token, $lock->current_token() );
		self::assertTrue( $lock->verify( $token ) );

		// Competing acquire fails closed with lock_held.
		$other = new WordPressUpdaterLock( $db, static fn (): int => $now );
		self::assertSame( 'lock_held', $this->capture_reason( static fn (): string => $other->acquire() ) );

		// Mismatched or malformed release token leaves the row untouched.
		self::assertFalse( $lock->release( $now . '.' . str_repeat( '9', 27 ) ) );
		self::assertFalse( $lock->release( 'corrupt-token' ) );
		self::assertTrue( $lock->verify( $token ) );

		// Exact-token release deletes the row.
		self::assertTrue( $lock->release( $token ) );
		self::assertSame( array(), $db->rows['custom_options'] ?? array() );
		self::assertNull( $lock->current_token() );
		self::assertFalse( $lock->verify( $token ) );
	}

	public function test_core_updater_lock_blocks_live_or_corrupt_and_ignores_expired_without_deleting(): void {
		$now = 1_700_000_000;

		// Live core_updater.lock (< 900s) blocks acquisition BEFORE any INSERT attempt with core_lock_held and never writes auto_updater.lock.
		$live_db = new FakeLockWpdb( 'wp_options', 'wp_' );
		$live_db->rows['wp_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] = (string) ( $now - 899 );
		$live_lock = new WordPressUpdaterLock( $live_db, static fn (): int => $now );
		self::assertSame( 'core_lock_held', $this->capture_reason( static fn (): string => $live_lock->acquire() ) );
		self::assertSame( 0, $live_db->insert_attempts );
		self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $live_db->rows['wp_options'] );

		// Corrupt core_updater.lock fails closed with core_lock_invalid (distinct message) and is never deleted.
		$corrupt_db = new FakeLockWpdb( 'wp_options', 'wp_' );
		$corrupt_db->rows['wp_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] = 'corrupt';
		$corrupt_lock = new WordPressUpdaterLock( $corrupt_db, static fn (): int => $now );
		self::assertSame( 'core_lock_invalid', $this->capture_reason( static fn (): string => $corrupt_lock->acquire() ) );
		self::assertSame( 0, $corrupt_db->insert_attempts );
		self::assertSame( 'corrupt', $corrupt_db->rows['wp_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] );

		// Expired core_updater.lock (>= 900s) allows acquisition and is NOT deleted by WordPressUpdaterLock.
		$expired_db    = new FakeLockWpdb( 'wp_options', 'wp_' );
		$expired_token = (string) ( $now - WordPressUpdaterLock::CORE_TIMEOUT );
		$expired_db->rows['wp_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] = $expired_token;
		$expired_lock = new WordPressUpdaterLock( $expired_db, static fn (): int => $now );
		$token        = $expired_lock->acquire();
		self::assertSame( $token, $expired_db->rows['wp_options'][ WordPressUpdaterLock::OPTION_NAME ] );
		self::assertSame( $expired_token, $expired_db->rows['wp_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] );
		self::assertTrue( $expired_lock->release( $token ) );

		// Core lock appearing right after reclaiming a stale auto_updater.lock aborts BEFORE re-insert with core_lock_held.
		$reclaim_core_db = new FakeLockWpdb( 'wp_options', 'wp_' );
		$reclaim_core_db->rows['wp_options'][ WordPressUpdaterLock::OPTION_NAME ] = (string) ( $now - WordPressUpdaterLock::TIMEOUT );
		$reclaim_core_db->on_delete_cb = static function ( FakeLockWpdb $database ) use ( $now ): void {
			$database->rows['wp_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] = (string) $now;
		};
		$reclaim_core_lock             = new WordPressUpdaterLock( $reclaim_core_db, static fn (): int => $now );
		self::assertSame( 'core_lock_held', $this->capture_reason( static fn (): string => $reclaim_core_lock->acquire() ) );
		self::assertSame( 1, $reclaim_core_db->insert_attempts );
		self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $reclaim_core_db->rows['wp_options'] );

		// Concurrent core_updater.lock appearing right after INSERT rolls back auto_updater.lock immediately and reports core_lock_held.
		$race_db               = new FakeLockWpdb( 'wp_options', 'wp_' );
		$race_db->on_insert_cb = static function ( FakeLockWpdb $database ) use ( $now ): void {
			$database->rows['wp_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] = (string) $now;
		};
		$race_lock             = new WordPressUpdaterLock( $race_db, static fn (): int => $now );
		self::assertSame( 'core_lock_held', $this->capture_reason( static fn (): string => $race_lock->acquire() ) );
		self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $race_db->rows['wp_options'] );
		self::assertSame( (string) $now, $race_db->rows['wp_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] );

		// Corrupt core_updater.lock appearing right after INSERT rolls back auto_updater.lock and reports core_lock_invalid.
		$corrupt_race_db               = new FakeLockWpdb( 'wp_options', 'wp_' );
		$corrupt_race_db->on_insert_cb = static function ( FakeLockWpdb $database ): void {
			$database->rows['wp_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] = 'bad-core-token';
		};
		$corrupt_race_lock             = new WordPressUpdaterLock( $corrupt_race_db, static fn (): int => $now );
		self::assertSame( 'core_lock_invalid', $this->capture_reason( static fn (): string => $corrupt_race_lock->acquire() ) );
		self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $corrupt_race_db->rows['wp_options'] );
		self::assertSame( 'bad-core-token', $corrupt_race_db->rows['wp_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] );

		// If the post-insert rollback returns false (lock row already vanished or changed), report ambiguous lock_storage.
		$rollback_false_db                = new FakeLockWpdb( 'wp_options', 'wp_' );
		$rollback_false_db->block_deletes = true;
		$rollback_false_db->on_insert_cb  = static function ( FakeLockWpdb $database ) use ( $now ): void {
			$database->rows['wp_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] = (string) $now;
		};
		$rollback_false_lock              = new WordPressUpdaterLock( $rollback_false_db, static fn (): int => $now );
		self::assertSame( 'lock_storage', $this->capture_reason( static fn (): string => $rollback_false_lock->acquire(), true ) );

		// If the post-insert rollback throws a storage error, report ambiguous lock_storage rather than lock_held.
		$rollback_throw_db                   = new FakeLockWpdb( 'wp_options', 'wp_' );
		$rollback_throw_db->fail_next_delete = true;
		$rollback_throw_db->on_insert_cb     = static function ( FakeLockWpdb $database ) use ( $now ): void {
			$database->rows['wp_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] = (string) $now;
		};
		$rollback_throw_lock                 = new WordPressUpdaterLock( $rollback_throw_db, static fn (): int => $now );
		self::assertSame( 'lock_storage', $this->capture_reason( static fn (): string => $rollback_throw_lock->acquire(), true ) );
	}

	public function test_stale_reclaim_and_distinct_failure_reasons(): void {
		$now   = 1_700_010_000;
		$stale = (string) ( $now - WordPressUpdaterLock::TIMEOUT );

		// Valid expired auto_updater.lock is reclaimed atomically.
		$db = new FakeLockWpdb( 'wp_options', 'wp_' );
		$db->rows['wp_options'][ WordPressUpdaterLock::OPTION_NAME ] = $stale;
		$lock = new WordPressUpdaterLock( $db, static fn (): int => $now );
		self::assertNull( $lock->current_token() );
		$fresh = $lock->acquire();
		self::assertNotSame( $stale, $fresh );
		self::assertTrue( $lock->release( $fresh ) );

		// Zero timestamp '0' is rejected as lock_token_invalid (never reclaimed).
		$zero_db = new FakeLockWpdb( 'wp_options', 'wp_' );
		$zero_db->rows['wp_options'][ WordPressUpdaterLock::OPTION_NAME ] = '0';
		$zero_lock = new WordPressUpdaterLock( $zero_db, static fn (): int => $now );
		self::assertSame( 'lock_token_invalid', $this->capture_reason( static fn (): string => $zero_lock->acquire() ) );
		self::assertSame( '0', $zero_db->rows['wp_options'][ WordPressUpdaterLock::OPTION_NAME ] );

		// Failed stale release reports lock_stale_release_failed.
		$fail_del_db = new FakeLockWpdb( 'wp_options', 'wp_' );
		$fail_del_db->rows['wp_options'][ WordPressUpdaterLock::OPTION_NAME ] = $stale;
		$fail_del_db->block_deletes = true;
		$fail_del_lock              = new WordPressUpdaterLock( $fail_del_db, static fn (): int => $now );
		self::assertSame( 'lock_stale_release_failed', $this->capture_reason( static fn (): string => $fail_del_lock->acquire() ) );

		// Failed re-insert after stale delete reports lock_stale_reinsert_failed.
		$fail_reinsert_db = new FakeLockWpdb( 'wp_options', 'wp_' );
		$fail_reinsert_db->rows['wp_options'][ WordPressUpdaterLock::OPTION_NAME ] = $stale;
		$fail_reinsert_db->reseed_after_delete                                     = $stale;
		$fail_reinsert_lock = new WordPressUpdaterLock( $fail_reinsert_db, static fn (): int => $now );
		self::assertSame( 'lock_stale_reinsert_failed', $this->capture_reason( static fn (): string => $fail_reinsert_lock->acquire() ) );

		// When a live competing owner wins right after stale delete, contention reports lock_held.
		$live_race_db = new FakeLockWpdb( 'wp_options', 'wp_' );
		$live_race_db->rows['wp_options'][ WordPressUpdaterLock::OPTION_NAME ] = $stale;
		$live_race_db->reseed_after_delete                                     = (string) $now;
		$live_race_lock = new WordPressUpdaterLock( $live_race_db, static fn (): int => $now );
		self::assertSame( 'lock_held', $this->capture_reason( static fn (): string => $live_race_lock->acquire() ) );
	}

	public function test_invalid_wpdb_bad_table_name_and_db_errors_fail_closed_with_lock_storage(): void {
		$now = 1_700_000_000;

		$missing = new WordPressUpdaterLock( new stdClass(), static fn (): int => $now );
		self::assertSame( 'lock_storage', $this->capture_reason( static fn (): string => $missing->acquire(), true ) );

		$bad_table = new FakeLockWpdb( 'wp_options; DROP TABLE wp_options', 'wp_' );
		$bad_lock  = new WordPressUpdaterLock( $bad_table, static fn (): int => $now );
		self::assertSame( 'lock_storage', $this->capture_reason( static fn (): string => $bad_lock->acquire(), true ) );
		self::assertSame( array(), $bad_table->queried_tables );

		$err_db            = new FakeLockWpdb( 'wp_options', 'wp_' );
		$err_db->fail_next = true;
		$err_lock          = new WordPressUpdaterLock( $err_db, static fn (): int => $now );
		self::assertSame( 'lock_storage', $this->capture_reason( static fn (): string => $err_lock->acquire(), true ) );

		// Non-positive clock fails closed as lock_storage.
		$bad_clock = new WordPressUpdaterLock( new FakeLockWpdb( 'wp_options', 'wp_' ), static fn (): int => 0 );
		self::assertSame( 'lock_storage', $this->capture_reason( static fn (): string => $bad_clock->acquire(), true ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_multisite_canonical_scope_cache_switch_fallback_and_pinned_release(): void {
		require_once dirname( __DIR__ ) . '/fixtures/wp-lock-multisite-stubs.php';

		$now = 1_700_000_000;

		// 1. Multisite without $wp_object_cache->switch_to_blog() falls back to switch_to_blog() / restore_current_blog().
		$GLOBALS['ran_updater_support_test_lock_state'] = array(
			'multisite'     => true,
			'blog_id'       => 2,
			'cache_blog_id' => 2,
			'main_network'  => 1,
			'main_sites'    => array( 1 => 5 ),
			'deleted'       => array(),
			'events'        => array(),
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated WordPress object-cache global test double.
		$GLOBALS['wp_object_cache'] = new stdClass();
		$db                         = new FakeLockPrefixWpdb( 'wp_2_options', 'wp_' );
		$lock                       = new WordPressUpdaterLock( $db, static fn (): int => $now );

		$token = $lock->acquire();
		self::assertSame( $token, $db->rows['wp_5_options'][ WordPressUpdaterLock::OPTION_NAME ] ?? null );
		self::assertSame(
			array( '5:options:auto_updater.lock', '5:options:notoptions' ),
			$GLOBALS['ran_updater_support_test_lock_state']['deleted']
		);
		self::assertSame(
			array( 'switch_to_blog:5', 'restore_current_blog:2' ),
			$GLOBALS['ran_updater_support_test_lock_state']['events']
		);
		self::assertSame( 2, $GLOBALS['ran_updater_support_test_lock_state']['blog_id'] );

		// Even if main_network and current site both change mid-run, verify/current_token/release stay pinned to wp_5_options (site 5).
		$GLOBALS['ran_updater_support_test_lock_state']['main_network']  = 2;
		$GLOBALS['ran_updater_support_test_lock_state']['main_sites'][2] = 7;
		$GLOBALS['ran_updater_support_test_lock_state']['blog_id']       = 3;
		$GLOBALS['ran_updater_support_test_lock_state']['cache_blog_id'] = 3;
		$GLOBALS['ran_updater_support_test_lock_state']['deleted']       = array();
		$GLOBALS['ran_updater_support_test_lock_state']['events']        = array();
		$db->rows['wp_7_options'][ WordPressUpdaterLock::OPTION_NAME ]   = (string) $now;

		self::assertSame( $token, $lock->current_token() );
		self::assertTrue( $lock->verify( $token ) );
		self::assertTrue( $lock->release( $token ) );
		self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $db->rows['wp_5_options'] );
		self::assertSame( (string) $now, $db->rows['wp_7_options'][ WordPressUpdaterLock::OPTION_NAME ] );
		self::assertSame(
			array( '5:options:auto_updater.lock', '5:options:notoptions' ),
			$GLOBALS['ran_updater_support_test_lock_state']['deleted']
		);
		self::assertSame( 3, $GLOBALS['ran_updater_support_test_lock_state']['blog_id'] );

		// 2. With $wp_object_cache->switch_to_blog(), cache-only switching is used without switch_to_blog().
		$cache_switches = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated WordPress object-cache global test double.
		$GLOBALS['wp_object_cache']                     = new class( $cache_switches ) {
			/** @var list<int> */
			public array $switches;

			/** @param list<int> $switches */
			public function __construct( array &$switches ) {
				$this->switches = &$switches;
			}

			public function switch_to_blog( int $blog_id ): void {
				$this->switches[] = $blog_id;
				$GLOBALS['ran_updater_support_test_lock_state']['cache_blog_id'] = $blog_id;
			}
		};
		$GLOBALS['ran_updater_support_test_lock_state'] = array(
			'multisite'     => true,
			'blog_id'       => 3,
			'cache_blog_id' => 3,
			'main_network'  => 1,
			'main_sites'    => array( 1 => 5 ),
			'deleted'       => array(),
			'events'        => array(),
		);
		$token2 = $lock->acquire();
		self::assertSame( array( 5, 3 ), $cache_switches );
		self::assertSame( array(), $GLOBALS['ran_updater_support_test_lock_state']['events'] );
		self::assertTrue( $lock->release( $token2 ) );

		// 3. Unresolved main network (0), unresolved main site (0), and unsafe prefix fail closed as lock_storage.
		foreach ( array(
			'network 0'  => array( 0, array( 0 => 3 ), 'wp_' ),
			'site 0'     => array( 1, array( 1 => 0 ), 'wp_' ),
			'bad prefix' => array( 1, array( 1 => 1 ), 'wp_; DROP' ),
		) as $label => $case ) {
			[ $net, $sites, $prefix ]                       = $case;
			$GLOBALS['ran_updater_support_test_lock_state'] = array(
				'multisite'     => true,
				'blog_id'       => 2,
				'cache_blog_id' => 2,
				'main_network'  => $net,
				'main_sites'    => $sites,
			);
			$bad_ms_db                                      = new FakeLockPrefixWpdb( 'wp_2_options', $prefix );
			$bad_ms_lock                                    = new WordPressUpdaterLock( $bad_ms_db, static fn (): int => $now );
			self::assertSame( 'lock_storage', $this->capture_reason( static fn (): string => $bad_ms_lock->acquire(), true ), $label );
			self::assertSame( array(), $bad_ms_db->queried_tables, $label );
		}

		// 4. Throwing get_main_network_id() fails closed as lock_storage without touching any table.
		$GLOBALS['ran_updater_support_test_lock_state'] = array(
			'multisite'       => true,
			'blog_id'         => 2,
			'cache_blog_id'   => 2,
			'network_failure' => new RuntimeException( 'Network lookup failed.' ),
		);
		$net_err_db                                     = new FakeLockPrefixWpdb( 'wp_2_options', 'wp_' );
		$net_err_lock                                   = new WordPressUpdaterLock( $net_err_db, static fn (): int => $now );
		self::assertSame( 'lock_storage', $this->capture_reason( static fn (): string => $net_err_lock->acquire(), true ) );
		self::assertSame( array(), $net_err_db->queried_tables );

		// 5. Cache failure during acquire() rolls back the inserted row and restores cache scope so the lock is not stranded.
		$GLOBALS['ran_updater_support_test_lock_state'] = array(
			'multisite'     => true,
			'blog_id'       => 3,
			'cache_blog_id' => 3,
			'main_network'  => 1,
			'main_sites'    => array( 1 => 5 ),
			'deleted'       => array(),
			'events'        => array(),
			'cache_failure' => new RuntimeException( 'Object cache down.' ),
		);
		$cache_db                                       = new FakeLockPrefixWpdb( 'wp_3_options', 'wp_' );
		$cache_lock                                     = new WordPressUpdaterLock( $cache_db, static fn (): int => $now );
		$scopes_prop                                    = new ReflectionProperty( WordPressUpdaterLock::class, 'acquired_scopes' );
		self::assertSame( 'lock_storage', $this->capture_reason( static fn (): string => $cache_lock->acquire(), true ) );
		self::assertSame( 3, $GLOBALS['ran_updater_support_test_lock_state']['cache_blog_id'] );
		self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $cache_db->rows['wp_5_options'] ?? array() );
		self::assertSame( array(), $scopes_prop->getValue( $cache_lock ) );
		$recovered = $cache_lock->acquire();
		self::assertSame( $recovered, $cache_db->rows['wp_5_options'][ WordPressUpdaterLock::OPTION_NAME ] ?? null );
		self::assertTrue( $cache_lock->release( $recovered ) );

		// 6. Failed release() preserves the pinned scope so a subsequent retry still clears the acquired table after a network switch.
		$GLOBALS['ran_updater_support_test_lock_state'] = array(
			'multisite'     => true,
			'blog_id'       => 2,
			'cache_blog_id' => 2,
			'main_network'  => 1,
			'main_sites'    => array(
				1 => 5,
				2 => 7,
			),
			'deleted'       => array(),
			'events'        => array(),
		);
		$retry_db                                       = new FakeLockPrefixWpdb( 'wp_2_options', 'wp_' );
		$retry_db->rows['wp_7_options'][ WordPressUpdaterLock::OPTION_NAME ] = (string) $now;
		$retry_lock   = new WordPressUpdaterLock( $retry_db, static fn (): int => $now );
		$pinned_token = $retry_lock->acquire();
		$GLOBALS['ran_updater_support_test_lock_state']['main_network']  = 2;
		$GLOBALS['ran_updater_support_test_lock_state']['blog_id']       = 3;
		$GLOBALS['ran_updater_support_test_lock_state']['cache_blog_id'] = 3;
		$retry_db->fail_next_delete                                      = true;
		self::assertSame( 'lock_storage', $this->capture_reason( static fn (): bool => $retry_lock->release( $pinned_token ), true ) );
		self::assertSame( $pinned_token, $retry_db->rows['wp_5_options'][ WordPressUpdaterLock::OPTION_NAME ] );
		self::assertTrue( $retry_lock->release( $pinned_token ) );
		self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $retry_db->rows['wp_5_options'] );
		self::assertSame( (string) $now, $retry_db->rows['wp_7_options'][ WordPressUpdaterLock::OPTION_NAME ] );

		// 7. Stale takeover stays bound to the read table even if an overridden release() switches networks, and reclaims own expired scope cleanly.
		$stale = (string) ( $now - WordPressUpdaterLock::TIMEOUT );
		$GLOBALS['ran_updater_support_test_lock_state'] = array(
			'multisite'     => true,
			'blog_id'       => 2,
			'cache_blog_id' => 2,
			'main_network'  => 1,
			'main_sites'    => array(
				1 => 5,
				2 => 7,
			),
			'deleted'       => array(),
			'events'        => array(),
		);
		$stale_db                                       = new FakeLockPrefixWpdb( 'wp_2_options', 'wp_' );
		$stale_db->rows['wp_5_options'][ WordPressUpdaterLock::OPTION_NAME ] = $stale;
		$stale_db->rows['wp_7_options'][ WordPressUpdaterLock::OPTION_NAME ] = $stale;
		$override_lock = new class( $stale_db, static fn (): int => $now ) extends WordPressUpdaterLock {
			public function release( string $token ): bool {
				$GLOBALS['ran_updater_support_test_lock_state']['main_network'] = 2;
				return parent::release( $token );
			}
		};
		$scopes_prop->setValue(
			$override_lock,
			array(
				$stale => array(
					'table'   => 'wp_5_options',
					'site_id' => 5,
				),
			)
		);
		$fresh_token = $override_lock->acquire();
		self::assertSame( $fresh_token, $stale_db->rows['wp_5_options'][ WordPressUpdaterLock::OPTION_NAME ] );
		self::assertSame( $stale, $stale_db->rows['wp_7_options'][ WordPressUpdaterLock::OPTION_NAME ] );
		$remaining_scopes = $scopes_prop->getValue( $override_lock );
		self::assertIsArray( $remaining_scopes );
		self::assertSame( array( $fresh_token ), array_keys( $remaining_scopes ) );
		self::assertTrue( $override_lock->release( $fresh_token ) );

		// 8. Stale takeover binds to the read table even when acquired_scopes maps the same token to another table, and preserves that other-table entry.
		$GLOBALS['ran_updater_support_test_lock_state'] = array(
			'multisite'     => true,
			'blog_id'       => 2,
			'cache_blog_id' => 2,
			'main_network'  => 1,
			'main_sites'    => array(
				1 => 5,
				2 => 7,
			),
			'deleted'       => array(),
			'events'        => array(),
		);
		$distinct_db                                    = new FakeLockPrefixWpdb( 'wp_2_options', 'wp_' );
		$distinct_db->rows['wp_5_options'][ WordPressUpdaterLock::OPTION_NAME ] = $stale;
		$distinct_db->rows['wp_7_options'][ WordPressUpdaterLock::OPTION_NAME ] = $stale;
		$distinct_lock  = new class( $distinct_db, static fn (): int => $now ) extends WordPressUpdaterLock {
			public function release( string $token ): bool {
				$GLOBALS['ran_updater_support_test_lock_state']['main_network'] = 2;
				return parent::release( $token );
			}
		};
		$distinct_scope = array(
			'table'   => 'wp_7_options',
			'site_id' => 7,
		);
		$scopes_prop->setValue(
			$distinct_lock,
			array(
				$stale => $distinct_scope,
			)
		);
		$distinct_fresh = $distinct_lock->acquire();
		self::assertSame( $distinct_fresh, $distinct_db->rows['wp_5_options'][ WordPressUpdaterLock::OPTION_NAME ] );
		self::assertSame( $stale, $distinct_db->rows['wp_7_options'][ WordPressUpdaterLock::OPTION_NAME ] );
		$distinct_remaining = $scopes_prop->getValue( $distinct_lock );
		self::assertIsArray( $distinct_remaining );
		self::assertSame( array( (int) $stale, $distinct_fresh ), array_keys( $distinct_remaining ) );
		self::assertSame( $distinct_scope, $distinct_remaining[ (int) $stale ] );
		self::assertTrue( $distinct_lock->release( $distinct_fresh ) );

		// 9. When release() deletes the row (1 row) and cache invalidation throws, retrying release() (0 rows) still invalidates cache in the original site scope.
		$GLOBALS['ran_updater_support_test_lock_state'] = array(
			'multisite'     => true,
			'blog_id'       => 2,
			'cache_blog_id' => 2,
			'main_network'  => 1,
			'main_sites'    => array(
				1 => 5,
				2 => 7,
			),
			'deleted'       => array(),
			'events'        => array(),
		);

		$cache_retry_db    = new FakeLockPrefixWpdb( 'wp_2_options', 'wp_' );
		$cache_retry_lock  = new WordPressUpdaterLock( $cache_retry_db, static fn (): int => $now );
		$cache_retry_token = $cache_retry_lock->acquire();

		$GLOBALS['ran_updater_support_test_lock_state']['deleted']       = array();
		$GLOBALS['ran_updater_support_test_lock_state']['main_network']  = 2;
		$GLOBALS['ran_updater_support_test_lock_state']['blog_id']       = 3;
		$GLOBALS['ran_updater_support_test_lock_state']['cache_blog_id'] = 3;
		$GLOBALS['ran_updater_support_test_lock_state']['cache_failure'] = new RuntimeException( 'Transient cache outage.' );
		self::assertSame( 'lock_storage', $this->capture_reason( static fn (): bool => $cache_retry_lock->release( $cache_retry_token ), true ) );
		self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $cache_retry_db->rows['wp_5_options'] ?? array() );
		self::assertSame( array(), $GLOBALS['ran_updater_support_test_lock_state']['deleted'] );
		self::assertSame( 3, $GLOBALS['ran_updater_support_test_lock_state']['cache_blog_id'] );

		// Unrelated 0-row release() calls must not trigger cache invalidation or clear another token's pending retry.
		unset( $GLOBALS['ran_updater_support_test_lock_state']['cache_failure'] );
		self::assertFalse( $cache_retry_lock->release( ( $now - 5 ) . '.' . str_repeat( '8', 27 ) ) );
		self::assertSame( array(), $GLOBALS['ran_updater_support_test_lock_state']['deleted'] );

		// Retry after cache recovers: DELETE affects 0 rows, yet cache invalidation still clears site 5's cache and removes pending state.
		self::assertFalse( $cache_retry_lock->release( $cache_retry_token ) );
		self::assertSame(
			array( '5:options:auto_updater.lock', '5:options:notoptions' ),
			$GLOBALS['ran_updater_support_test_lock_state']['deleted']
		);
		self::assertSame( 3, $GLOBALS['ran_updater_support_test_lock_state']['cache_blog_id'] );
		// A third call no longer triggers redundant cache deletes.
		$GLOBALS['ran_updater_support_test_lock_state']['deleted'] = array();
		self::assertFalse( $cache_retry_lock->release( $cache_retry_token ) );
		self::assertSame( array(), $GLOBALS['ran_updater_support_test_lock_state']['deleted'] );

		// 10. Externally acquired token (not in $acquired_scopes) retains its deleted scope in $pending_cache_clears across a network switch.
		$external_token = $now . '.' . str_repeat( '7', 27 );

		$cache_retry_db->rows['wp_5_options'][ WordPressUpdaterLock::OPTION_NAME ] = $external_token;

		$GLOBALS['ran_updater_support_test_lock_state']['main_network']  = 1;
		$GLOBALS['ran_updater_support_test_lock_state']['blog_id']       = 2;
		$GLOBALS['ran_updater_support_test_lock_state']['cache_blog_id'] = 2;
		$GLOBALS['ran_updater_support_test_lock_state']['deleted']       = array();
		$GLOBALS['ran_updater_support_test_lock_state']['cache_failure'] = new RuntimeException( 'Transient cache outage.' );

		$external_releaser = new WordPressUpdaterLock( $cache_retry_db, static fn (): int => $now );
		self::assertSame( 'lock_storage', $this->capture_reason( static fn (): bool => $external_releaser->release( $external_token ), true ) );
		self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $cache_retry_db->rows['wp_5_options'] ?? array() );

		unset( $GLOBALS['ran_updater_support_test_lock_state']['cache_failure'] );
		$GLOBALS['ran_updater_support_test_lock_state']['main_network']  = 2;
		$GLOBALS['ran_updater_support_test_lock_state']['blog_id']       = 3;
		$GLOBALS['ran_updater_support_test_lock_state']['cache_blog_id'] = 3;
		self::assertFalse( $external_releaser->release( $external_token ) );
		self::assertSame(
			array( '5:options:auto_updater.lock', '5:options:notoptions' ),
			$GLOBALS['ran_updater_support_test_lock_state']['deleted']
		);
		self::assertSame( 3, $GLOBALS['ran_updater_support_test_lock_state']['cache_blog_id'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_multisite_multi_network_checks_secondary_network_locks_and_skips_on_single_network(): void {
		require_once dirname( __DIR__ ) . '/fixtures/wp-lock-multisite-stubs.php';

		$now = 1_700_000_000;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated WordPress object-cache global test double.
		$GLOBALS['wp_object_cache'] = new stdClass();

		// 1. Single-network multisite (current_network === main_network) does not query any secondary table.
		$GLOBALS['ran_updater_support_test_lock_state'] = array(
			'multisite'       => true,
			'blog_id'         => 2,
			'cache_blog_id'   => 2,
			'main_network'    => 1,
			'current_network' => 1,
			'main_sites'      => array(
				1 => 5,
				2 => 7,
			),
			'deleted'         => array(),
			'events'          => array(),
		);
		$single_net_db                                  = new FakeLockPrefixWpdb( 'wp_2_options', 'wp_' );
		$single_net_db->rows['wp_7_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] = (string) $now;
		$single_net_lock = new WordPressUpdaterLock( $single_net_db, static fn (): int => $now );
		$single_token    = $single_net_lock->acquire();
		self::assertSame( array( 'wp_5_options' ), array_values( array_unique( $single_net_db->queried_tables ) ) );
		self::assertTrue( $single_net_lock->release( $single_token ) );

		// 2. Multi-network (current_network = 2, main_network = 1): active or malformed core_updater.lock / auto_updater.lock on Network 2 refuses acquisition.
		$GLOBALS['ran_updater_support_test_lock_state']['current_network'] = 2;
		foreach ( array(
			'secondary core held'               => array( WordPressUpdaterLock::CORE_OPTION_NAME, (string) ( $now - 60 ), 'core_lock_held' ),
			'secondary core invalid'            => array( WordPressUpdaterLock::CORE_OPTION_NAME, 'not-a-timestamp', 'core_lock_invalid' ),
			'secondary auto held'               => array( WordPressUpdaterLock::OPTION_NAME, (string) ( $now - 60 ), 'lock_held' ),
			'secondary auto held past core ttl' => array( WordPressUpdaterLock::OPTION_NAME, (string) ( $now - 1200 ), 'lock_held' ),
			'secondary auto invalid'            => array( WordPressUpdaterLock::OPTION_NAME, 'corrupt', 'lock_token_invalid' ),
		) as $label => $case ) {
			[ $option_name, $value, $expected ]           = $case;
			$sec_db                                       = new FakeLockPrefixWpdb( 'wp_7_options', 'wp_' );
			$sec_db->rows['wp_7_options'][ $option_name ] = $value;
			$sec_lock                                     = new WordPressUpdaterLock( $sec_db, static fn (): int => $now );
			self::assertSame( $expected, $this->capture_reason( static fn (): string => $sec_lock->acquire() ), $label );
			self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $sec_db->rows['wp_5_options'] ?? array(), $label );
			self::assertSame( $value, $sec_db->rows['wp_7_options'][ $option_name ], $label );
		}

		// 3. Expired core_updater.lock and expired auto_updater.lock on Network 2 are ignored without being deleted; our lock still writes to wp_5_options.
		$expired_core = (string) ( $now - WordPressUpdaterLock::CORE_TIMEOUT );
		$expired_auto = (string) ( $now - WordPressUpdaterLock::TIMEOUT );
		$exp_db       = new FakeLockPrefixWpdb( 'wp_7_options', 'wp_' );
		$exp_db->rows['wp_7_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] = $expired_core;
		$exp_db->rows['wp_7_options'][ WordPressUpdaterLock::OPTION_NAME ]      = $expired_auto;
		$exp_lock  = new WordPressUpdaterLock( $exp_db, static fn (): int => $now );
		$exp_token = $exp_lock->acquire();
		self::assertSame( $exp_token, $exp_db->rows['wp_5_options'][ WordPressUpdaterLock::OPTION_NAME ] ?? null );
		self::assertSame( $expired_core, $exp_db->rows['wp_7_options'][ WordPressUpdaterLock::CORE_OPTION_NAME ] );
		self::assertSame( $expired_auto, $exp_db->rows['wp_7_options'][ WordPressUpdaterLock::OPTION_NAME ] );
		self::assertTrue( $exp_lock->release( $exp_token ) );

		// 4. Post-insert race: a Core upgrade or Core auto-update appearing on Network 2 right after canonical insert rolls back wp_5_options.
		foreach ( array(
			'post-insert secondary core' => array( WordPressUpdaterLock::CORE_OPTION_NAME, 'core_lock_held' ),
			'post-insert secondary auto' => array( WordPressUpdaterLock::OPTION_NAME, 'lock_held' ),
		) as $label => $case ) {
			[ $option_name, $expected ] = $case;
			$race_db                    = new FakeLockPrefixWpdb( 'wp_7_options', 'wp_' );
			$race_db->on_insert_cb      = static function ( FakeLockWpdb $wpdb ) use ( $option_name, $now ): void {
				$wpdb->rows['wp_7_options'][ $option_name ] = (string) $now;
			};
			$race_lock                  = new WordPressUpdaterLock( $race_db, static fn (): int => $now );
			self::assertSame( $expected, $this->capture_reason( static fn (): string => $race_lock->acquire() ), $label );
			self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $race_db->rows['wp_5_options'] ?? array(), $label );
		}

		// 5. Invalid current network ID (0), throwing get_current_network_id(), or unresolved secondary main site (0) fail closed as lock_storage.
		$default_sites = array(
			1 => 5,
			2 => 7,
		);
		$missing_site  = array(
			1 => 5,
			2 => 0,
		);
		foreach ( array(
			'current network 0'      => array( 0, $default_sites, null ),
			'secondary main site 0'  => array( 2, $missing_site, null ),
			'current network throws' => array( 2, $default_sites, new RuntimeException( 'Current network lookup failed.' ) ),
		) as $label => $case ) {
			[ $cur_net, $sites, $err ]                      = $case;
			$GLOBALS['ran_updater_support_test_lock_state'] = array(
				'multisite'               => true,
				'blog_id'                 => 7,
				'cache_blog_id'           => 7,
				'main_network'            => 1,
				'current_network'         => $cur_net,
				'main_sites'              => $sites,
				'current_network_failure' => $err,
			);

			$bad_db   = new FakeLockPrefixWpdb( 'wp_7_options', 'wp_' );
			$bad_lock = new WordPressUpdaterLock( $bad_db, static fn (): int => $now );
			self::assertSame( 'lock_storage', $this->capture_reason( static fn (): string => $bad_lock->acquire(), true ), $label );
			self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $bad_db->rows['wp_5_options'] ?? array(), $label );
		}
		// 6. Degenerate multi-network mapping where both networks resolve to the same options table must not self-block on post-insert confirmation.
		$GLOBALS['ran_updater_support_test_lock_state'] = array(
			'multisite'       => true,
			'blog_id'         => 5,
			'cache_blog_id'   => 5,
			'main_network'    => 1,
			'current_network' => 2,
			'main_sites'      => array(
				1 => 5,
				2 => 5,
			),
			'deleted'         => array(),
			'events'          => array(),
		);

		$same_table_db    = new FakeLockPrefixWpdb( 'wp_5_options', 'wp_' );
		$same_table_lock  = new WordPressUpdaterLock( $same_table_db, static fn (): int => $now );
		$same_table_token = $same_table_lock->acquire();
		self::assertSame( $same_table_token, $same_table_db->rows['wp_5_options'][ WordPressUpdaterLock::OPTION_NAME ] ?? null );
		self::assertTrue( $same_table_lock->release( $same_table_token ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_multisite_without_get_main_site_id_fails_closed(): void {
		require_once dirname( __DIR__ ) . '/fixtures/wp-lock-multisite-only-stub.php';

		$db   = new FakeLockWpdb( 'wp_2_options', 'wp_' );
		$lock = new WordPressUpdaterLock( $db, static fn (): int => 1_700_000_000 );
		self::assertSame( 'lock_storage', $this->capture_reason( static fn (): string => $lock->acquire(), true ) );
		self::assertSame( array(), $db->queried_tables );
	}

	/**
	 * @param callable(): mixed $operation
	 */
	private function capture_reason( callable $operation, bool $expect_ambiguous = false ): string {
		try {
			$operation();
			self::fail( 'Expected WordPressUpdaterLockException was not thrown.' );
		} catch ( WordPressUpdaterLockException $exception ) {
			self::assertSame( $expect_ambiguous, $exception->is_ambiguous() );
			return $exception->reason();
		}
	}
}
