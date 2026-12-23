<?php

/**
 * Isolated WordPress multisite stub defining only is_multisite() without get_main_site_id().
 */

declare(strict_types=1);

if ( ! function_exists( 'is_multisite' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress multisite test double.
	function is_multisite(): bool {
		return true;
	}
}
