<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Verifies the exported source-manifest fixture, namespace-rewrite safety, and
 * effective Packagist dist-archive export rules for downstream consumers.
 */
final class DownstreamSyncContractTest extends TestCase {

	public function test_source_manifest_matches_src_files_and_single_namespace_rewrite_contract(): void {
		$root     = dirname( __DIR__, 2 );
		$manifest = require $root . '/tests/fixtures/source-manifest.php';

		self::assertIsArray( $manifest );
		self::assertSame( 'RAN\\UpdaterSupport\\V1', $manifest['namespace'] ?? null );
		self::assertIsArray( $manifest['files'] ?? null );

		$src_root   = $root . '/src';
		$disk_files = self::discover_php_files_under( $src_root );

		$manifest_files = array_keys( $manifest['files'] );
		self::assertSame(
			$disk_files,
			$manifest_files,
			'Update tests/fixtures/source-manifest.php whenever PHP files under src/ are added, removed, or renamed.'
		);

		$namespace = $manifest['namespace'];
		foreach ( $disk_files as $file ) {
			$path = $src_root . '/' . $file;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local package source bytes for deterministic sync-manifest verification.
			$bytes = file_get_contents( $path );
			self::assertIsString( $bytes, 'Could not read src/' . $file );

			$entry = $manifest['files'][ $file ];
			self::assertIsArray( $entry );
			self::assertSame(
				hash( 'sha256', $bytes ),
				$entry['sha256'] ?? null,
				'tests/fixtures/source-manifest.php sha256 is stale for src/' . $file
			);
			self::assertSame(
				strlen( $bytes ),
				$entry['bytes'] ?? null,
				'tests/fixtures/source-manifest.php byte count is stale for src/' . $file
			);
			self::assertStringNotContainsString( "\r", $bytes, 'src/' . $file . ' must use LF line endings.' );
			self::assertSame(
				1,
				substr_count( $bytes, $namespace ),
				'src/' . $file . ' must reference ' . $namespace . ' exactly once so downstream namespace rewriters stay deterministic.'
			);
			self::assertSame(
				1,
				substr_count( $bytes, 'namespace ' . $namespace . ';' ),
				'src/' . $file . ' must declare namespace ' . $namespace . '; exactly once.'
			);
		}
	}

	public function test_gitattributes_effectively_exports_runtime_only(): void {
		$root = dirname( __DIR__, 2 );
		self::assertTrue( file_exists( $root . '/.git' ), 'Expected a Git checkout to evaluate effective .gitattributes rules.' );

		$exported_paths = array(
			'src',
			'composer.json',
			'LICENSE',
			'NOTICE.md',
			'README.md',
			'SUPPORT.md',
		);

		foreach ( self::discover_php_files_under( $root . '/src' ) as $relative ) {
			$dir = dirname( 'src/' . $relative );
			while ( 'src' !== $dir && '.' !== $dir && ! in_array( $dir, $exported_paths, true ) ) {
				$exported_paths[] = $dir;
				$dir              = dirname( $dir );
			}
			$exported_paths[] = 'src/' . $relative;
		}

		$ignored_paths = array(
			'docs',
			'tests',
			'vendor',
			'.agents',
			'.github',
			'.phpcs.xml',
			'AGENTS.md',
			'CHANGELOG.md',
			'CONTRIBUTING.md',
			'RELEASING.md',
			'SECURITY.md',
			'composer.lock',
			'phpstan.neon',
			'phpstan-maintained.neon',
			'release-please-config.json',
			'.release-please-manifest.json',
		);

		$no_override_paths = array(
			'tests/Unit',
			'tests/fixtures',
			'tests/fixtures/source-manifest.php',
			'tests/fixtures/archive-safety.php',
			'tests/fixtures/failure-text-corpus.php',
			'tests/fixtures/path-reasons.php',
			'tests/fixtures/repository-relative-path.php',
			'tests/fixtures/non-exported-probe.php',
		);

		$effective = self::resolve_git_export_ignore_attributes(
			$root,
			array_merge( $exported_paths, $ignored_paths, $no_override_paths )
		);

		foreach ( $exported_paths as $path ) {
			self::assertArrayHasKey( $path, $effective );
			self::assertNotSame(
				'set',
				$effective[ $path ],
				'Expected ' . $path . ' to be exported in Packagist archives (export-ignore must not be set).'
			);
		}

		foreach ( $ignored_paths as $path ) {
			self::assertArrayHasKey( $path, $effective );
			self::assertSame(
				'set',
				$effective[ $path ],
				'Expected ' . $path . ' to be excluded from Packagist archives (export-ignore must be set).'
			);
		}

		foreach ( $no_override_paths as $path ) {
			self::assertArrayHasKey( $path, $effective );
			self::assertNotSame(
				'unset',
				$effective[ $path ],
				'Expected ' . $path . ' not to re-enable export under /tests (export-ignore must not be unset).'
			);
		}
	}

	/**
	 * Recursively discover all PHP files under a directory as sorted relative POSIX paths.
	 *
	 * @return list<string>
	 */
	private static function discover_php_files_under( string $directory ): array {
		$prefix_length = strlen( $directory ) + 1;
		$files         = array();
		$iterator      = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $entry ) {
			if ( ! $entry instanceof SplFileInfo || ! $entry->isFile() ) {
				continue;
			}
			if ( 0 !== strcasecmp( $entry->getExtension(), 'php' ) ) {
				continue;
			}
			$files[] = str_replace( '\\', '/', substr( $entry->getPathname(), $prefix_length ) );
		}

		sort( $files, SORT_STRING );
		return $files;
	}

	/**
	 * Evaluate effective `export-ignore` attributes via `git check-attr -z`.
	 *
	 * @param list<string> $paths Relative repository paths to inspect.
	 * @return array<string, string> Map of relative path to Git attribute state (`set`, `unset`, or `unspecified`).
	 */
	private static function resolve_git_export_ignore_attributes( string $root, array $paths ): array {
		$command     = array_merge( array( 'git', '-C', $root, 'check-attr', '-z', 'export-ignore', '--' ), $paths );
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Invoke git check-attr with fixed argv to verify effective .gitattributes resolution.
		$process = proc_open( $command, $descriptors, $pipes );
		self::assertIsResource( $process, 'Failed to invoke git check-attr.' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdin pipe.
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdout pipe.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stderr pipe.
		fclose( $pipes[2] );

		$exit_code = proc_close( $process );
		self::assertSame( 0, $exit_code, 'git check-attr failed: ' . ( is_string( $stderr ) ? $stderr : '' ) );
		self::assertIsString( $stdout );

		$tokens = explode( "\0", $stdout );
		$count  = count( $tokens );
		$result = array();
		for ( $i = 0; $i + 2 < $count; $i += 3 ) {
			$path  = $tokens[ $i ];
			$attr  = $tokens[ $i + 1 ];
			$state = $tokens[ $i + 2 ];
			if ( 'export-ignore' === $attr && '' !== $path ) {
				$result[ $path ] = $state;
			}
		}

		return $result;
	}
}
