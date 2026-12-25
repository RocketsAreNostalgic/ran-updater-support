<?php

/**
 * Isolated wp_get_wp_version() double for separate-process RuntimeVersion tests.
 */

declare(strict_types=1);

if ( ! function_exists( 'wp_get_wp_version' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress 6.7+ version getter double.
	function wp_get_wp_version(): mixed {
		return $GLOBALS['ran_updater_support_test_wp_version_value'] ?? '';
	}
}
