<?php

/**
 * Isolated CLI probe verifying WordPressUpgraderSupport::clean_output_buffers() stops cleanly before a non-removable buffer.
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/src/WordPressUpgraderSupport.php';

use RAN\UpdaterSupport\V1\WordPressUpgraderSupport;

( static function (): void {
	$args        = is_array( $GLOBALS['argv'] ?? null ) ? $GLOBALS['argv'] : array();
	$report_path = is_string( $args[1] ?? null ) ? $args[1] : '';
	if ( '' === $report_path ) {
		exit( 2 );
	}

	$base_level = ob_get_level();
	$notices    = 0;
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Count any E_NOTICE emitted during non-removable output-buffer cleanup.
	set_error_handler(
		static function () use ( &$notices ): bool {
			++$notices;
			return true;
		}
	);
	set_time_limit( 3 );
	ob_start( null, 0, PHP_OUTPUT_HANDLER_FLUSHABLE );
	ob_start();
	$peak = ob_get_level();
	WordPressUpgraderSupport::clean_output_buffers( $base_level );
	$after = ob_get_level();
	restore_error_handler();

	$summary = sprintf( '%d,%d,%d', $peak - $after, $after - $base_level, $notices );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Persist probe summary before non-removable buffer prevents stdout flush.
	file_put_contents( $report_path, $summary );
} )();
