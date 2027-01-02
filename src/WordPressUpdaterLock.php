<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Exact-token CAS adapter for WordPress's auto_updater.lock with core_updater.lock guarding.
 *
 * Exact-token deletes protect callers from clobbering another owner's lock, while refusing
 * acquisition whenever an unexpired or malformed core_updater.lock row indicates a
 * concurrent WordPress Core upgrade.
 *
 * On multisite, every site shares the main network's main site options table and
 * object-cache scope for auto_updater.lock. On multi-network installs, acquisition
 * also inspects the current network's main site options table for active or malformed
 * core_updater.lock and auto_updater.lock rows. An acquired token retains its table
 * and cache scope until release succeeds, even if the current site or main network
 * changes mid-run.
 */
class WordPressUpdaterLock {

	public const OPTION_NAME       = 'auto_updater.lock';
	public const CORE_OPTION_NAME  = 'core_updater.lock';
	public const TIMEOUT           = 3600;
	public const CORE_TIMEOUT      = 900;
	private const ACQUIRE_ATTEMPTS = 3;

	private ?object $wpdb;
	private ?Closure $clock;

	/** @var array<int|string, array{table: string, site_id: ?int}> Table and cache scope by acquired token. */
	protected array $acquired_scopes = array();

	/**
	 * @param object|null            $wpdb  Optional wpdb-compatible database handle; defaults to $GLOBALS['wpdb'].
	 * @param (callable(): int)|null $clock Optional Unix timestamp provider; defaults to time().
	 */
	public function __construct( ?object $wpdb = null, ?callable $clock = null ) {
		$this->wpdb  = $wpdb;
		$this->clock = null === $clock ? null : Closure::fromCallable( $clock );
	}

	/** Parse a lock token's positive integer timestamp without float coercion or overflow. */
	public static function token_timestamp( mixed $token ): ?int {
		if ( ! is_string( $token ) || 1 !== \preg_match( '/\A([1-9][0-9]{0,18})(?:\.[0-9]{27})?\z/D', $token, $matches ) ) {
			return null;
		}
		$timestamp = filter_var( $matches[1], FILTER_VALIDATE_INT );
		return is_int( $timestamp ) ? $timestamp : null;
	}

	/**
	 * Return true when $token is a well-formed, unexpired lock token under $timeout seconds.
	 *
	 * @throws InvalidArgumentException When $timeout is not positive.
	 */
	public static function is_live_token( mixed $token, ?int $now = null, int $timeout = self::TIMEOUT ): bool {
		if ( $timeout <= 0 ) {
			throw new InvalidArgumentException( 'Lock timeout must be positive.' );
		}
		$timestamp = self::token_timestamp( $token );
		return null !== $timestamp && $timestamp > ( $now ?? time() ) - $timeout;
	}

	/**
	 * Return the active auto_updater.lock token when valid and unexpired, or null otherwise.
	 *
	 * @throws WordPressUpdaterLockException On storage or scope resolution failures (lock_storage).
	 */
	public function current_token(): ?string {
		$now    = $this->now();
		$stored = $this->read_lock_value();
		return self::is_live_token( $stored, $now ) ? $stored : null;
	}

	/**
	 * Verify that auto_updater.lock is still present, unexpired, and byte-equal to $token.
	 *
	 * @throws WordPressUpdaterLockException On storage or scope resolution failures (lock_storage).
	 */
	public function verify( string $token ): bool {
		if ( ! self::is_live_token( $token, $this->now() ) ) {
			return false;
		}
		$scope  = $this->acquired_scopes[ $token ] ?? $this->canonical_scope();
		$stored = $this->read_row( $scope, self::OPTION_NAME )[0] ?? null;
		return is_string( $stored ) && hash_equals( $token, $stored );
	}

	/**
	 * Atomically acquire an exact auto_updater.lock token, refusing active Core upgrades
	 * and reclaiming only valid expired auto_updater.lock rows.
	 *
	 * @throws WordPressUpdaterLockException When held, malformed, stale takeover fails, or storage fails.
	 */
	public function acquire(): string {
		$now           = $this->now();
		$scope         = $this->canonical_scope();
		$stale_failure = null;
		$this->assert_core_updater_idle( $scope, $now );
		$token = $this->new_token( $now );

		for ( $attempt = 0; $attempt < self::ACQUIRE_ATTEMPTS; ++$attempt ) {
			if ( $this->insert( $token, $scope ) ) {
				return $token;
			}
			$row = $this->read_row( $scope, self::OPTION_NAME );
			if ( null === $row ) {
				$stale_failure = null;
				continue;
			}
			$stored = self::assert_expired_token( $row[0], $now, self::TIMEOUT );
			if ( ! $this->delete_lock_row( $stored, $scope ) ) {
				$stale_failure = 'lock_stale_release_failed';
				continue;
			}
			$this->assert_core_updater_idle( $scope, $now );
			if ( $this->insert( $token, $scope ) ) {
				return $token;
			}
			$stale_failure = 'lock_stale_reinsert_failed';
		}

		if ( null !== $stale_failure ) {
			$row = $this->read_row( $scope, self::OPTION_NAME );
			if ( null !== $row ) {
				self::assert_expired_token( $row[0], $now, self::TIMEOUT );
				self::fail( $stale_failure );
			}
			if ( 'lock_stale_reinsert_failed' === $stale_failure ) {
				self::fail( $stale_failure );
			}
		}

		self::fail( 'lock_held' );
	}

	/**
	 * Release auto_updater.lock only when its exact stored token matches.
	 *
	 * @throws WordPressUpdaterLockException On storage or scope resolution failures (lock_storage).
	 */
	public function release( string $token ): bool {
		if ( null === self::token_timestamp( $token ) ) {
			return false;
		}
		return $this->delete_lock_row( $token, $this->acquired_scopes[ $token ] ?? $this->canonical_scope() );
	}

	/**
	 * Read the raw stored auto_updater.lock option_value directly from $wpdb, or null when absent.
	 *
	 * While this instance's latest token still owns its row, the read stays in that token's scope.
	 *
	 * @throws WordPressUpdaterLockException On storage or scope resolution failures (lock_storage).
	 */
	protected function read_lock_value(): ?string {
		$held  = array_key_last( $this->acquired_scopes );
		$scope = null !== $held ? ( $this->acquired_scopes[ $held ] ?? null ) : null;
		if ( null !== $scope ) {
			$stored = $this->read_row( $scope, self::OPTION_NAME )[0] ?? null;
			if ( is_string( $stored ) && hash_equals( (string) $held, $stored ) ) {
				return $stored;
			}
		}
		$stored = $this->read_row( $this->canonical_scope(), self::OPTION_NAME )[0] ?? null;
		return is_string( $stored ) ? $stored : null;
	}

	/** @param array{table: string, site_id: ?int} $scope */
	private function assert_core_updater_idle( array $scope, int $now ): void {
		$checks = array( array( $scope, self::CORE_OPTION_NAME, self::CORE_TIMEOUT, 'core_lock_held', 'core_lock_invalid' ) );
		$other  = $this->current_network_scope( $scope );
		if ( null !== $other ) {
			$checks[] = array( $other, self::CORE_OPTION_NAME, self::CORE_TIMEOUT, 'core_lock_held', 'core_lock_invalid' );
			$checks[] = array( $other, self::OPTION_NAME, self::TIMEOUT, 'lock_held', 'lock_token_invalid' );
		}
		foreach ( $checks as [ $target, $option, $timeout, $held, $invalid ] ) {
			$row = $this->read_row( $target, $option );
			if ( null !== $row ) {
				self::assert_expired_token( $row[0], $now, $timeout, $held, $invalid );
			}
		}
	}

	private static function assert_expired_token( mixed $stored, int $now, int $timeout, string $held = 'lock_held', string $invalid = 'lock_token_invalid' ): string {
		if ( ! is_string( $stored ) || null === self::token_timestamp( $stored ) ) {
			self::fail( $invalid );
		}
		return self::is_live_token( $stored, $now, $timeout ) ? self::fail( $held ) : $stored;
	}

	/** @return array{table: string, site_id: ?int} A null site ID means single-site. */
	private function canonical_scope(): array {
		return $this->run_wpdb(
			static function ( object $wpdb ): array {
				if ( ! ( function_exists( 'is_multisite' ) && (bool) self::call_wp( 'is_multisite' ) ) ) {
					$table = property_exists( $wpdb, 'options' ) ? $wpdb->options : null;
					if ( ! is_string( $table ) || 1 !== \preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) {
						self::fail( 'lock_storage' );
					}
					return array(
						'table'   => $table,
						'site_id' => null,
					);
				}
				return self::network_main_scope( $wpdb, function_exists( 'get_main_network_id' ) ? (int) self::call_wp( 'get_main_network_id' ) : null );
			}
		);
	}

	/**
	 * @param array{table: string, site_id: ?int} $canonical
	 * @return array{table: string, site_id: int}|null
	 */
	private function current_network_scope( array $canonical ): ?array {
		if ( null === $canonical['site_id'] || ! function_exists( 'get_current_network_id' ) || ! function_exists( 'get_main_network_id' ) ) {
			return null;
		}
		return $this->run_wpdb(
			static function ( object $wpdb ) use ( $canonical ): ?array {
				$current = (int) self::call_wp( 'get_current_network_id' );
				$main    = (int) self::call_wp( 'get_main_network_id' );
				if ( $current < 1 || $main < 1 ) {
					self::fail( 'lock_storage' );
				}
				if ( $current === $main ) {
					return null;
				}
				$secondary = self::network_main_scope( $wpdb, $current );
				return $secondary['table'] === $canonical['table'] ? null : $secondary;
			}
		);
	}

	/** @return array{table: string, site_id: int} */
	private static function network_main_scope( object $wpdb, ?int $network_id ): array {
		if ( ! function_exists( 'get_main_site_id' ) ) {
			self::fail( 'lock_storage' );
		}
		$site_id = ( null !== $network_id && $network_id < 1 ) ? 0 : (int) self::call_wp( 'get_main_site_id', $network_id );
		$prefix  = method_exists( $wpdb, 'get_blog_prefix' )
			? $wpdb->get_blog_prefix( $site_id )
			: ( property_exists( $wpdb, 'base_prefix' ) && is_string( $wpdb->base_prefix ) ? $wpdb->base_prefix . ( 1 === $site_id ? '' : $site_id . '_' ) : null );
		if ( $site_id < 1 || ! is_string( $prefix ) || 1 !== \preg_match( '/\A[A-Za-z0-9_]*\z/D', $prefix ) ) {
			self::fail( 'lock_storage' );
		}
		return array(
			'table'   => $prefix . 'options',
			'site_id' => $site_id,
		);
	}

	/**
	 * @param array{table: string, site_id: ?int} $scope
	 * @phpstan-impure
	 */
	private function insert( string $token, array $scope ): bool {
		$result = $this->run_wpdb(
			static fn ( object $wpdb ): mixed => method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' )
				? $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $scope['table'], self::OPTION_NAME, $token, 'off' ) )
				: self::fail( 'lock_storage' )
		);
		if ( ! is_int( $result ) || ( 0 !== $result && 1 !== $result ) ) {
			self::fail( 'lock_storage' );
		}
		if ( 0 === $result ) {
			return false;
		}
		$this->acquired_scopes[ $token ] = $scope;
		self::clear_option_cache( $scope['site_id'] );
		return true;
	}

	/** @param array{table: string, site_id: ?int} $scope */
	private function delete_lock_row( string $token, array $scope ): bool {
		$result = $this->run_wpdb(
			static fn ( object $wpdb ): mixed => method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' )
				? $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS BINARY) = %s', $scope['table'], self::OPTION_NAME, $token ) )
				: self::fail( 'lock_storage' )
		);
		if ( ! is_int( $result ) || ( 0 !== $result && 1 !== $result ) ) {
			self::fail( 'lock_storage' );
		}
		if ( ( $this->acquired_scopes[ $token ] ?? null ) === $scope ) {
			unset( $this->acquired_scopes[ $token ] );
		}
		if ( 1 === $result ) {
			self::clear_option_cache( $scope['site_id'] );
			return true;
		}
		return false;
	}

	/** Drop cached auto_updater.lock state in the site owning the row, then restore the current site's cache. */
	private static function clear_option_cache( ?int $site_id ): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}
		if ( null !== $site_id && ! function_exists( 'get_current_blog_id' ) ) {
			self::fail( 'lock_storage' );
		}
		$current    = null === $site_id ? 0 : (int) self::call_wp( 'get_current_blog_id' );
		$switched   = null !== $site_id && $current !== $site_id;
		$cache      = $GLOBALS['wp_object_cache'] ?? null;
		$cache_only = function_exists( 'wp_cache_switch_to_blog' ) && is_object( $cache ) && method_exists( $cache, 'switch_to_blog' );
		if ( $switched && ! $cache_only && ( ! function_exists( 'switch_to_blog' ) || ! function_exists( 'restore_current_blog' ) ) ) {
			self::fail( 'lock_storage' );
		}
		try {
			if ( $switched ) {
				$cache_only ? self::call_wp( 'wp_cache_switch_to_blog', $site_id ) : self::call_wp( 'switch_to_blog', $site_id );
			}
			self::call_wp( 'wp_cache_delete', self::OPTION_NAME, 'options' );
			self::call_wp( 'wp_cache_delete', 'notoptions', 'options' );
		} catch ( Throwable $failure ) {
			self::fail( 'lock_storage', $failure );
		} finally {
			if ( $switched ) {
				$cache_only ? self::call_wp( 'wp_cache_switch_to_blog', $current ) : self::call_wp( 'restore_current_blog' );
			}
		}
	}

	/**
	 * @param array{table: string, site_id: ?int} $scope
	 * @return array{0: mixed}|null
	 */
	private function read_row( array $scope, string $option_name ): ?array {
		$row = $this->run_wpdb(
			static fn ( object $wpdb ): mixed => method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_row' )
				? $wpdb->get_row( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $scope['table'], $option_name ) )
				: self::fail( 'lock_storage' )
		);
		if ( null === $row ) {
			return null;
		}
		if ( is_object( $row ) ) {
			return array( property_exists( $row, 'option_value' ) ? $row->option_value : null );
		}
		return is_array( $row ) ? array( array_key_exists( 'option_value', $row ) ? $row['option_value'] : null ) : self::fail( 'lock_storage' );
	}

	/**
	 * @template T
	 * @param callable(object): T $query
	 * @return T
	 */
	private function run_wpdb( callable $query ): mixed {
		$wpdb = $this->wpdb ?? ( $GLOBALS['wpdb'] ?? null );
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'get_row' ) ) {
			self::fail( 'lock_storage' );
		}
		if ( property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
		try {
			$result = $query( $wpdb );
		} catch ( WordPressUpdaterLockException $failure ) {
			throw $failure->is_ambiguous() ? $failure : new WordPressUpdaterLockException( 'lock_storage', $failure );
		} catch ( Throwable $failure ) {
			self::fail( 'lock_storage', $failure );
		}
		if ( property_exists( $wpdb, 'last_error' ) && is_string( $wpdb->last_error ) && '' !== trim( $wpdb->last_error ) ) {
			self::fail( 'lock_storage' );
		}
		return $result;
	}

	private function now(): int {
		try {
			$now = null === $this->clock ? time() : ( $this->clock )();
		} catch ( Throwable $failure ) {
			self::fail( 'lock_storage', $failure );
		}
		return is_int( $now ) && $now >= 1 ? $now : self::fail( 'lock_storage' );
	}

	private function new_token( int $now ): string {
		try {
			return sprintf( '%d.%09d%09d%09d', $now, random_int( 0, 999999999 ), random_int( 0, 999999999 ), random_int( 0, 999999999 ) );
		} catch ( Throwable $failure ) {
			self::fail( 'lock_storage', $failure );
		}
	}

	private static function call_wp( string $name, mixed ...$args ): mixed {
		return function_exists( $name ) ? $name( ...$args ) : null;
	}

	private static function fail( string $reason, ?Throwable $previous = null ): never {
		throw new WordPressUpdaterLockException( $reason, $previous );
	}
}
