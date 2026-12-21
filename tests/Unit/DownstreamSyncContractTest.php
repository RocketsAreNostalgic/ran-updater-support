<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Verifies the exported source-manifest fixture, namespace-rewrite safety, and
 * Packagist dist-archive export rules for downstream consumers.
 */
final class DownstreamSyncContractTest extends TestCase {

	public function test_source_manifest_matches_src_files_and_single_namespace_rewrite_contract(): void {
		$root     = dirname( __DIR__, 2 );
		$manifest = require $root . '/tests/fixtures/source-manifest.php';

		self::assertIsArray( $manifest );
		self::assertSame( 'RAN\\UpdaterSupport\\V1', $manifest['namespace'] ?? null );
		self::assertIsArray( $manifest['files'] ?? null );

		$disk_paths = glob( $root . '/src/*.php' );
		self::assertIsArray( $disk_paths );
		$disk_files = array_map( 'basename', $disk_paths );
		sort( $disk_files, SORT_STRING );

		$manifest_files = array_keys( $manifest['files'] );
		self::assertSame( $disk_files, $manifest_files, 'Update tests/fixtures/source-manifest.php whenever src/*.php files are added, removed, or renamed.' );

		$namespace = $manifest['namespace'];
		foreach ( $disk_files as $file ) {
			$path = $root . '/src/' . $file;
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

	public function test_gitattributes_exports_runtime_and_shared_fixtures_while_ignoring_dev_files(): void {
		$root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local .gitattributes to assert Packagist archive export boundaries.
		$attributes = file_get_contents( $root . '/.gitattributes' );
		self::assertIsString( $attributes );

		$lines = array_values(
			array_filter(
				array_map( 'trim', explode( "\n", str_replace( "\r\n", "\n", $attributes ) ) ),
				static fn ( string $line ): bool => '' !== $line && ! str_starts_with( $line, '#' )
			)
		);

		self::assertNotContains( '/src export-ignore', $lines );
		self::assertContains( '/docs export-ignore', $lines );
		self::assertContains( '/tests/fixtures/source-manifest.php -export-ignore', $lines );
		self::assertContains( '/tests/fixtures/archive-safety.php -export-ignore', $lines );
		self::assertContains( '/tests/fixtures/failure-text-corpus.php -export-ignore', $lines );
		self::assertContains( '/tests/fixtures/path-reasons.php -export-ignore', $lines );
		self::assertContains( '/tests/fixtures/repository-relative-path.php -export-ignore', $lines );

		foreach ( array(
			'/tests/* export-ignore',
			'/vendor export-ignore',
			'/.agents export-ignore',
			'/.github export-ignore',
			'/.phpcs.xml export-ignore',
			'/AGENTS.md export-ignore',
			'/CONTRIBUTING.md export-ignore',
			'/RELEASING.md export-ignore',
			'/composer.lock export-ignore',
			'/phpstan.neon export-ignore',
			'/phpstan-maintained.neon export-ignore',
			'/release-please-config.json export-ignore',
			'/.release-please-manifest.json export-ignore',
		) as $required_ignore ) {
			self::assertContains( $required_ignore, $lines );
		}
	}
}
