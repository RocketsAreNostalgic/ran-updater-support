<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1;

use RAN\UpdaterSupport\V1\Tests\TemporaryArchiveTest;

/**
 * Optionally emit a native warning or failure during unlink() in isolated TemporaryArchive tests.
 */
function unlink( string $path ): bool {
	if ( TemporaryArchiveTest::$warn_on_unlink ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error, WordPress.Security.EscapeOutput.OutputNotEscaped -- Simulate a native unlink() warning carrying a filesystem path for cleanup-boundary tests.
		trigger_error( 'unlink(' . $path . '): Permission denied', E_USER_WARNING );
		return false;
	}
	if ( TemporaryArchiveTest::$fail_unlink ) {
		return false;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delegate to native unlink() in this isolated test probe.
	return \unlink( $path );
}
