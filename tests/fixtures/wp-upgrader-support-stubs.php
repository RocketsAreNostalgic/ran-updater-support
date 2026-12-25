<?php

/**
 * Isolated WordPress upgrader and hook doubles for separate-process tests.
 */

declare(strict_types=1);

if ( ! class_exists( 'WP_Hook', false ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- Isolated WordPress core class test double.
	class WP_Hook {
		/** @var array<int, array<string, array<string, mixed>>> */
		public array $callbacks = array();
	}
}

if ( ! class_exists( 'Plugin_Upgrader', false ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- Isolated WordPress core class test double.
	class Plugin_Upgrader {
		public function deactivate_plugin_before_upgrade(): void {}
		public function active_before(): void {}
		public function delete_old_plugin(): void {}
		public function active_after(): void {}
		public function check_package(): void {}
	}
}

if ( ! class_exists( 'Theme_Upgrader', false ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- Isolated WordPress core class test double.
	class Theme_Upgrader {
		public function current_before(): void {}
		public function current_after(): void {}
		public function delete_old_theme(): void {}
		public function check_package(): void {}
		public function check_parent_theme_filter(): void {}
	}
}

if ( ! function_exists( 'wp_clean_themes_cache' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- Isolated WordPress theme cache callback test double.
	function wp_clean_themes_cache(): void {}
}

if ( ! function_exists( 'remove_filter' ) ) {
	/** @param callable|string|array<int, mixed> $callback */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- Isolated WordPress hook test double.
	function remove_filter( string $hook_name, callable|string|array $callback, int $priority = 10 ): bool {
		$log   = is_array( $GLOBALS['ran_updater_support_test_hook_log'] ?? null ) ? $GLOBALS['ran_updater_support_test_hook_log'] : array();
		$log[] = array( 'remove_filter', $hook_name, $callback, $priority );
		$GLOBALS['ran_updater_support_test_hook_log'] = $log;
		return true;
	}
}

if ( ! function_exists( 'remove_action' ) ) {
	/** @param callable|string|array<int, mixed> $callback */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- Isolated WordPress hook test double.
	function remove_action( string $hook_name, callable|string|array $callback, int $priority = 10 ): bool {
		$log   = is_array( $GLOBALS['ran_updater_support_test_hook_log'] ?? null ) ? $GLOBALS['ran_updater_support_test_hook_log'] : array();
		$log[] = array( 'remove_action', $hook_name, $callback, $priority );
		$GLOBALS['ran_updater_support_test_hook_log'] = $log;
		return true;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	/** @param callable|string|array<int, mixed> $callback */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- Isolated WordPress hook test double.
	function add_action( string $hook_name, callable|string|array $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$log   = is_array( $GLOBALS['ran_updater_support_test_hook_log'] ?? null ) ? $GLOBALS['ran_updater_support_test_hook_log'] : array();
		$log[] = array( 'add_action', $hook_name, $callback, $priority, $accepted_args );
		$GLOBALS['ran_updater_support_test_hook_log'] = $log;
		return true;
	}
}
