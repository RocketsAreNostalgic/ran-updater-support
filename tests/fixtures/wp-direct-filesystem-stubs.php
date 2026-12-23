<?php

/**
 * Isolated WordPress direct-filesystem doubles for separate-process tests.
 */

declare(strict_types=1);

if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- Isolated WordPress core class test double.
	class WP_Filesystem_Direct {
		public string $method = 'direct';

		public function __construct( string $method = 'direct' ) {
			$this->method = $method;
		}
	}
}

if ( ! function_exists( 'get_filesystem_method' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- Isolated WordPress filesystem function test double.
	function get_filesystem_method(): string {
		$calls                                        = is_int( $GLOBALS['ran_updater_support_test_fs_calls'] ?? null ) ? $GLOBALS['ran_updater_support_test_fs_calls'] : 0;
		$GLOBALS['ran_updater_support_test_fs_calls'] = $calls + 1;
		$method                                       = $GLOBALS['ran_updater_support_test_fs_method'] ?? 'direct';
		return is_string( $method ) ? $method : 'direct';
	}
}
