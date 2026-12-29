<?php
/**
 * Pure one-way temporary filesystem and subprocess helper for tests.
 *
 * Values in, results out: no by-reference caller mutation, no global state.
 *
 * @package RAN\UpdaterSupport\V1\Tests\Fixtures
 */

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests\Fixtures;

use RuntimeException;

/** Pure one-way helper for isolated temporary fixtures and child subprocesses in tests. */
final class TempFixtureHelper {

	/** Create an isolated private temporary directory under the system temp root. */
	public static function create_dir( string $prefix ): string {
		$path = rtrim( sys_get_temp_dir(), '/\\' ) . '/' . $prefix . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated temporary test directory.
		if ( ! mkdir( $path, 0700, true ) ) {
			throw new RuntimeException( 'Failed to create temporary fixture directory.' );
		}
		return $path;
	}

	/** Allocate a unique empty temporary file under the system temp root. */
	public static function create_file( string $prefix ): string {
		$path = tempnam( sys_get_temp_dir(), $prefix );
		if ( ! is_string( $path ) ) {
			throw new RuntimeException( 'Failed to allocate temporary fixture file.' );
		}
		return $path;
	}

	/** Write exact bytes to a temporary fixture file and verify the full length was written. */
	public static function write_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated temporary test fixture bytes.
		$written = file_put_contents( $path, $contents );
		if ( strlen( $contents ) !== $written ) {
			throw new RuntimeException( 'Failed to write temporary fixture file.' );
		}
	}

	/** Recursively remove temporary fixture symlinks, files, and directories, restoring permissions as needed. */
	public static function remove_path( string ...$paths ): void {
		foreach ( $paths as $path ) {
			if ( '' === $path ) {
				continue;
			}
			if ( is_link( $path ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated temporary symlink fixture.
				@unlink( $path );
				continue;
			}
			if ( is_dir( $path ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Ensure unsearchable fixture directory can be traversed and removed.
				@chmod( $path, 0700 );
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Read temporary fixture directory entries during teardown.
				$entries = @scandir( $path );
				if ( is_array( $entries ) ) {
					foreach ( $entries as $entry ) {
						if ( '.' === $entry || '..' === $entry ) {
							continue;
						}
						self::remove_path( $path . DIRECTORY_SEPARATOR . $entry );
					}
				}
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated temporary fixture directory.
				@rmdir( $path );
				continue;
			}
			if ( file_exists( $path ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore write access on read-only fixture file before removal.
				@chmod( $path, 0600 );
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated temporary fixture file.
				@unlink( $path );
			}
		}
	}

	/**
	 * Execute a fixed-argv child subprocess and return its exit status, stdout, and stderr.
	 *
	 * @param non-empty-list<string> $command Exact executable and argument list.
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	public static function run_process( array $command ): array {
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Execute fixed-argv test probe or tool in an isolated subprocess.
		$process = proc_open( $command, $descriptors, $pipes );
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'Failed to start test subprocess.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdin pipe.
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdout pipe.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stderr pipe.
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );
		if ( ! is_string( $stdout ) || ! is_string( $stderr ) ) {
			throw new RuntimeException( 'Failed to read test subprocess output.' );
		}
		return array(
			'exit'   => $exit_code,
			'stdout' => $stdout,
			'stderr' => $stderr,
		);
	}
}
