<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1;

use HashContext;
use RAN\UpdaterSupport\V1\Tests\TemporaryArchiveTest;

/**
 * Record native handles and modes in isolated TemporaryArchive digest tests.
 *
 * @return resource|false
 */
function fopen( string $path, string $mode ) {
	TemporaryArchiveTest::$modes[] = $mode;
	$call                          = count( TemporaryArchiveTest::$modes );
	if ( TemporaryArchiveTest::$fail_open || TemporaryArchiveTest::$fail_open_on_call === $call ) {
		return false;
	}
	if ( null !== TemporaryArchiveTest::$before_open_callback ) {
		( TemporaryArchiveTest::$before_open_callback )( $path, $mode, $call );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open the native test fixture and record the handle for close assertions.
	$handle = \fopen( $path, $mode );
	if ( false !== $handle ) {
		TemporaryArchiveTest::$handles[] = $handle;
	}
	return $handle;
}

/**
 * Optionally override fstat() on the opened handle in isolated TemporaryArchive tests.
 *
 * @param resource $stream Open fixture handle.
 * @return array<int|string, int>|false
 */
function fstat( $stream ): array|false {
	if ( TemporaryArchiveTest::$fail_fstat ) {
		return false;
	}
	$stat = \fstat( $stream );
	if ( false === $stat ) {
		return false;
	}
	if ( TemporaryArchiveTest::$zero_inode ) {
		$stat = array(
			'ino'   => 0,
			'mtime' => 0,
			'ctime' => 0,
		) + $stat;
	}
	return TemporaryArchiveTest::$fstat_override + $stat;
}

/**
 * Optionally override lstat() to simulate a zero-inode host alongside I/O probes.
 *
 * @return array<int|string, int>|false
 */
function lstat( string $path ): array|false {
	$stat = \lstat( $path );
	if ( false === $stat ) {
		return false;
	}
	if ( TemporaryArchiveTest::$zero_inode ) {
		return array(
			'ino'   => 0,
			'mtime' => 0,
			'ctime' => 0,
		) + $stat;
	}
	return $stat;
}

/**
 * Optionally simulate a short stream hash read in isolated TemporaryArchive tests.
 *
 * @param resource $stream Open fixture handle.
 */
function hash_update_stream( HashContext $context, $stream, int $length = -1 ): int {
	if ( null !== TemporaryArchiveTest::$short_hash_read ) {
		return TemporaryArchiveTest::$short_hash_read;
	}
	return \hash_update_stream( $context, $stream, $length );
}

/**
 * Optionally intercept stream_copy_to_stream() in isolated TemporaryArchive copy tests.
 *
 * @param resource $from   Source handle.
 * @param resource $to     Destination handle.
 */
function stream_copy_to_stream( $from, $to, ?int $length = null ): int|false {
	if ( null !== TemporaryArchiveTest::$stream_copy_override ) {
		return ( TemporaryArchiveTest::$stream_copy_override )( $from, $to, $length );
	}
	return null === $length ? \stream_copy_to_stream( $from, $to ) : \stream_copy_to_stream( $from, $to, $length );
}

/**
 * Optionally fail fflush() in isolated TemporaryArchive copy tests.
 *
 * @param resource $stream Open fixture handle.
 */
function fflush( $stream ): bool {
	if ( TemporaryArchiveTest::$fail_fflush ) {
		return false;
	}
	return \fflush( $stream );
}

/**
 * Optionally intercept fclose() in isolated TemporaryArchive copy tests.
 *
 * @param resource $stream Open fixture handle.
 */
function fclose( $stream ): bool {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Delegate to native fclose() in this isolated test probe.
	$closed = \fclose( $stream );
	if ( null !== TemporaryArchiveTest::$after_fclose_callback ) {
		( TemporaryArchiveTest::$after_fclose_callback )( $stream );
	}
	if ( TemporaryArchiveTest::$fail_fclose ) {
		return false;
	}
	return $closed;
}

/**
 * Optionally emit a native warning during unlink() in isolated TemporaryArchive tests.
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
