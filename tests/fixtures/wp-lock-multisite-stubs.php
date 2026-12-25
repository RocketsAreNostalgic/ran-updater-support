<?php

/**
 * Isolated WordPress multisite and object-cache function doubles for separate-process lock tests.
 */

declare(strict_types=1);

if ( ! function_exists( 'is_multisite' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress multisite function test double.
	function is_multisite(): bool {
		$state = is_array( $GLOBALS['ran_updater_support_test_lock_state'] ?? null ) ? $GLOBALS['ran_updater_support_test_lock_state'] : array();
		return true === ( $state['multisite'] ?? false );
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress multisite function test double.
	function get_current_blog_id(): int {
		$state = is_array( $GLOBALS['ran_updater_support_test_lock_state'] ?? null ) ? $GLOBALS['ran_updater_support_test_lock_state'] : array();
		return is_int( $state['blog_id'] ?? null ) ? $state['blog_id'] : 1;
	}
}

if ( ! function_exists( 'get_main_network_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress multisite function test double.
	function get_main_network_id(): int {
		$state = is_array( $GLOBALS['ran_updater_support_test_lock_state'] ?? null ) ? $GLOBALS['ran_updater_support_test_lock_state'] : array();
		if ( ( $state['network_failure'] ?? null ) instanceof Throwable ) {
			throw $state['network_failure'];
		}
		return is_int( $state['main_network'] ?? null ) ? $state['main_network'] : 1;
	}
}

if ( ! function_exists( 'get_current_network_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress multisite function test double.
	function get_current_network_id(): int {
		$state = is_array( $GLOBALS['ran_updater_support_test_lock_state'] ?? null ) ? $GLOBALS['ran_updater_support_test_lock_state'] : array();
		if ( ( $state['current_network_failure'] ?? null ) instanceof Throwable ) {
			throw $state['current_network_failure'];
		}
		if ( is_int( $state['current_network'] ?? null ) ) {
			return $state['current_network'];
		}
		return is_int( $state['main_network'] ?? null ) ? $state['main_network'] : 1;
	}
}

if ( ! function_exists( 'get_main_site_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress multisite function test double.
	function get_main_site_id( ?int $network_id = null ): int {
		$state = is_array( $GLOBALS['ran_updater_support_test_lock_state'] ?? null ) ? $GLOBALS['ran_updater_support_test_lock_state'] : array();
		$sites = is_array( $state['main_sites'] ?? null ) ? $state['main_sites'] : array( 1 => 1 );
		$key   = $network_id ?? 1;
		return is_int( $sites[ $key ] ?? null ) ? $sites[ $key ] : 0;
	}
}

if ( ! function_exists( 'switch_to_blog' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress multisite function test double.
	function switch_to_blog( int $blog_id ): bool {
		$state                     = is_array( $GLOBALS['ran_updater_support_test_lock_state'] ?? null ) ? $GLOBALS['ran_updater_support_test_lock_state'] : array();
		$state['previous_blog_id'] = is_int( $state['blog_id'] ?? null ) ? $state['blog_id'] : 1;
		$state['blog_id']          = $blog_id;
		$state['cache_blog_id']    = $blog_id;
		$state['events'][]         = 'switch_to_blog:' . $blog_id;
		$GLOBALS['ran_updater_support_test_lock_state'] = $state;
		return true;
	}
}

if ( ! function_exists( 'restore_current_blog' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress multisite function test double.
	function restore_current_blog(): bool {
		$state                  = is_array( $GLOBALS['ran_updater_support_test_lock_state'] ?? null ) ? $GLOBALS['ran_updater_support_test_lock_state'] : array();
		$previous               = is_int( $state['previous_blog_id'] ?? null ) ? $state['previous_blog_id'] : 1;
		$state['blog_id']       = $previous;
		$state['cache_blog_id'] = $previous;
		$state['events'][]      = 'restore_current_blog:' . $previous;
		$GLOBALS['ran_updater_support_test_lock_state'] = $state;
		return true;
	}
}

if ( ! function_exists( 'wp_cache_switch_to_blog' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress cache function test double.
	function wp_cache_switch_to_blog( int $blog_id ): void {
		$wp_object_cache = $GLOBALS['wp_object_cache'] ?? null;
		if ( is_object( $wp_object_cache ) && method_exists( $wp_object_cache, 'switch_to_blog' ) ) {
			$wp_object_cache->switch_to_blog( $blog_id );
			return;
		}
		// Models WordPress 7.0 cache-compat.php when the cache drop-in lacks switch_to_blog().
		$state                  = is_array( $GLOBALS['ran_updater_support_test_lock_state'] ?? null ) ? $GLOBALS['ran_updater_support_test_lock_state'] : array();
		$state['cache_blog_id'] = is_int( $state['blog_id'] ?? null ) ? $state['blog_id'] : 1;
		$GLOBALS['ran_updater_support_test_lock_state'] = $state;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress cache function test double.
	function wp_cache_delete( string $key, string $group = '' ): bool {
		$state = is_array( $GLOBALS['ran_updater_support_test_lock_state'] ?? null ) ? $GLOBALS['ran_updater_support_test_lock_state'] : array();
		if ( ( $state['cache_failure'] ?? null ) instanceof Throwable ) {
			$failure                                        = $state['cache_failure'];
			$state['cache_failure']                         = null;
			$GLOBALS['ran_updater_support_test_lock_state'] = $state;
			throw $failure;
		}
		$blog               = is_int( $state['cache_blog_id'] ?? null ) ? $state['cache_blog_id'] : 1;
		$state['deleted'][] = $blog . ':' . $group . ':' . $key;
		$GLOBALS['ran_updater_support_test_lock_state'] = $state;
		return true;
	}
}
