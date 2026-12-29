<?php
/**
 * Unit and contract tests for PackageDirectory folder names, slugs, and collision keys.
 *
 * @package RAN\UpdaterSupport\V1\Tests
 */

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\InvalidRepositoryPathException;
use RAN\UpdaterSupport\V1\PackageDirectory;
use stdClass;

/** Verifies PackageDirectory admission, slug derivation, folder matching, and collision invariants. */
final class PackageDirectoryTest extends TestCase {

	public function test_is_valid_name_rejects_windows_reserved_names_trailing_dots_and_unsafe_inputs(): void {
		$reserved_bases = array( 'con', 'prn', 'aux', 'nul' );
		for ( $index = 0; $index <= 9; ++$index ) {
			$reserved_bases[] = 'com' . $index;
			$reserved_bases[] = 'lpt' . $index;
		}

		foreach ( $reserved_bases as $base ) {
			foreach ( array( $base, strtoupper( $base ), ucfirst( $base ), $base . '.php', strtoupper( $base ) . '.tar.gz', $base . '.' ) as $candidate ) {
				self::assertFalse( PackageDirectory::is_valid_name( $candidate ), $candidate );
				self::assertNotNull( ArchiveSafety::path_failure( $candidate ), $candidate );
			}
		}

		foreach ( array( 'a.', 'plugin.', 'My.Plugin.', 'my.plugin..', '0.', str_repeat( 'a', 190 ) . '.' ) as $trailing_dot ) {
			self::assertFalse( PackageDirectory::is_valid_name( $trailing_dot ), $trailing_dot );
			self::assertSame( 'component_trailing_dot_or_space', ArchiveSafety::path_failure( $trailing_dot ), $trailing_dot );
		}

		foreach ( array( '', '.', '..', '.hidden', '_plugin', '-plugin', ' plugin', 'plugin ', 'two words', 'a/b', 'a\\b', 'a:b', '%41', "a\n", "\0a", "a\x7f", "caf\xc3\xa9", str_repeat( 'a', 192 ) ) as $rejected ) {
			self::assertFalse( PackageDirectory::is_valid_name( $rejected ), bin2hex( $rejected ) );
		}
	}

	public function test_is_valid_name_agrees_with_archive_safety_for_admitted_names(): void {
		$admitted = array(
			'a',
			'A',
			'0',
			'a.b',
			'plugin',
			'MixedCaseTheme',
			'My.Plugin_2-',
			'com10',
			'lpt10',
			'console',
			'null',
			'auxiliary',
			'con-plugin',
			'con_plugin',
			'aux1',
			'my.con',
			'plugin.nul',
			str_repeat( 'a', 100 ),
			str_repeat( 'A', 101 ),
			str_repeat( 'a', 191 ),
			str_repeat( 'A', 191 ),
		);

		foreach ( $admitted as $name ) {
			self::assertTrue( PackageDirectory::is_valid_name( $name ), $name );
			self::assertNull( ArchiveSafety::path_failure( $name ), $name );
			self::assertNull( ArchiveSafety::path_failure( $name . '/' ), $name );
		}
	}

	public function test_normalize_and_slug_helpers_preserve_case_precedence_and_optional_nullability(): void {
		self::assertNull( PackageDirectory::normalize( null ) );
		self::assertNull( PackageDirectory::normalize( '' ) );
		self::assertNull( PackageDirectory::normalize( '   ' ) );
		self::assertSame( 'packages/MyPlugin', PackageDirectory::normalize( ' packages/MyPlugin/ ' ) );
		self::assertSame( 'MyPlugin', PackageDirectory::slug( ' packages/MyPlugin/ ' ) );
		self::assertSame( 'MyPlugin', PackageDirectory::normalize_slug( ' MyPlugin ' ) );
		self::assertSame( 'MyPlugin', PackageDirectory::installation_slug( ' MyPlugin ', null ) );
		self::assertSame( 'MyPlugin', PackageDirectory::installation_slug( ' MyPlugin ', '   ' ) );
		self::assertSame( 'MyPlugin', PackageDirectory::installation_slug( false, 'packages/MyPlugin' ) );
		self::assertSame( 'myplugin', PackageDirectory::deployment_slug( 'MyPlugin', null ) );
		self::assertSame( 'myplugin', PackageDirectory::deployment_slug( false, 'packages/MyPlugin' ) );

		$paths = require dirname( __DIR__ ) . '/fixtures/repository-relative-path.php';
		foreach ( $paths['valid'] as $label => [ $input, $expected ] ) {
			self::assertSame( $expected, PackageDirectory::normalize( $input ), $label );
			$segments = explode( '/', $expected );
			self::assertSame( (string) end( $segments ), PackageDirectory::slug( $input ), $label );
		}

		$assert_invalid = static function ( callable $operation, string $label ): void {
			try {
				$operation();
				self::fail( 'Expected rejection for: ' . $label );
			} catch ( InvalidArgumentException $error ) {
				self::assertSame( 'The package subdirectory must be a normalized relative path.', $error->getMessage(), $label );
			}
		};
		foreach ( array( false, true, 0, 1, 1.5, array(), new stdClass(), '../private-input', "\t", "\n", "\0" ) as $index => $invalid ) {
			$assert_invalid( static fn (): ?string => PackageDirectory::normalize( $invalid ), 'normalize #' . $index );
		}
		foreach ( array( null, '', '   ' ) as $index => $blank ) {
			$assert_invalid( static fn (): string => PackageDirectory::slug( $blank ), 'slug #' . $index );
		}
		foreach ( array( null, '', '   ', false, 'packages/MyPlugin', 'MyPlugin/', ' MyPlugin/ ' ) as $index => $bad_slug ) {
			$assert_invalid( static fn (): string => PackageDirectory::normalize_slug( $bad_slug ), 'normalize_slug #' . $index );
		}
	}

	#[DataProvider( 'installed_slug_cases' )]
	public function test_installed_slug_returns_top_level_folder( string $package_type, string $identifier, string $expected ): void {
		self::assertSame( $expected, PackageDirectory::installed_slug( $package_type, $identifier ) );
	}

	/** @return array<string, array{string, string, string}> */
	public static function installed_slug_cases(): array {
		return array(
			'installed plugin'                 => array( 'plugin', 'installed-plugin/plugin.php', 'installed-plugin' ),
			'single-file plugin'               => array( 'plugin', 'single-plugin.php', 'single-plugin' ),
			'dotted single-file plugin'        => array( 'plugin', 'Single.Plugin.php', 'Single.Plugin' ),
			'one-level plugin'                 => array( 'plugin', 'MixedCasePlugin/Main.php', 'MixedCasePlugin' ),
			'lowercase installed plugin'       => array( 'plugin', 'myplugin/Main.php', 'myplugin' ),
			'two-level nested plugin'          => array( 'plugin', 'a/b/main.php', 'a' ),
			'three-level nested plugin'        => array( 'plugin', 'Outer/Mid/Inner/Main.php', 'Outer' ),
			'trimmed slashes on nested plugin' => array( 'plugin', '/Outer/Inner/Main.php/', 'Outer' ),
			'lowercase theme'                  => array( 'theme', 'installed-theme', 'installed-theme' ),
			'theme identifier kept verbatim'   => array( 'theme', 'MixedCaseTheme', 'MixedCaseTheme' ),
		);
	}

	public function test_installed_slug_keeps_source_case_distinct_and_rejects_unknown_package_type(): void {
		self::assertNotSame(
			PackageDirectory::installed_slug( 'theme', 'myplugin' ),
			PackageDirectory::installation_slug( '', 'packages/MyPlugin' )
		);

		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'The package type is invalid.' );
		PackageDirectory::installed_slug( 'mu-plugin', 'example/main.php' );
	}

	public function test_installed_folder_matches_names_collide_and_collision_key_properties(): void {
		$non_ascii       = "caf\xc3\xa9";
		$non_ascii_upper = "CAF\xc3\x89";

		// Identity: installed folder matches source name exactly or in its lower-case new-install form.
		foreach ( array(
			array( 'MyPlugin', 'MyPlugin', true ),
			array( 'myplugin', 'MyPlugin', true ),
			array( 'myplugin', 'myplugin', true ),
			array( 'tnyGmaps', 'tnyGmaps', true ),
			array( 'example', 'Example', true ),
			array( 'MyPlugin', 'myplugin', false ),
			array( 'MYPLUGIN', 'MyPlugin', false ),
			array( 'tnyGmaps', 'tnygmaps', false ),
			array( 'example', 'forms', false ),
			array( 'my-plugin', 'my_plugin', false ),
			array( $non_ascii, $non_ascii_upper, false ),
			array( strtolower( $non_ascii_upper ), $non_ascii_upper, true ),
		) as [ $installed, $source, $expected ] ) {
			self::assertSame( $expected, PackageDirectory::installed_folder_matches( $installed, $source ), bin2hex( $installed . '|' . $source ) );
		}

		// Collision: names that could map to one folder on a case-insensitive filesystem.
		foreach ( array(
			array( 'MyPlugin', 'myplugin', true ),
			array( 'MyPlugin', 'MYPLUGIN', true ),
			array( 'a', 'a', true ),
			array( 'my-plugin', 'my_plugin', false ),
			array( 'plugin', 'plugin ', false ),
			array( 'my', 'myplugin', false ),
			array( $non_ascii, $non_ascii_upper, false ),
			array( 'a/b', 'A/c', false ),
		) as [ $first, $second, $expected ] ) {
			$label = bin2hex( $first . '|' . $second );
			self::assertSame( $expected, PackageDirectory::names_collide( $first, $second ), $label );
			self::assertSame( $expected, PackageDirectory::names_collide( $second, $first ), 'symmetric: ' . $label );
		}

		// Collision key folds ASCII A-Z only, leaves non-ASCII bytes intact, and is idempotent.
		self::assertSame( 'my.plugin_v2-x', PackageDirectory::collision_key( 'My.Plugin_V2-X' ) );
		self::assertSame( "caf\xc3\x89", PackageDirectory::collision_key( $non_ascii_upper ) );
		self::assertSame( 'my.plugin_v2-x', PackageDirectory::collision_key( PackageDirectory::collision_key( 'My.Plugin_V2-X' ) ) );

		// Locale independence: across all 256 byte values, exactly ASCII A-Z (65..90) fold to a-z.
		for ( $byte = 0; $byte < 256; ++$byte ) {
			self::assertSame( chr( $byte >= 65 && $byte <= 90 ? $byte + 32 : $byte ), PackageDirectory::collision_key( chr( $byte ) ), 'byte ' . $byte );
		}

		// Corpus properties: names_collide() === strcasecmp() === collision_key() equality,
		// and installed_folder_matches() matches exact-or-deployment_slug() and implies names_collide().
		$corpus = array( 'plugin', 'Plugin', 'PLUGIN', 'MixedCaseTheme', 'mixedcasetheme', 'A', 'a', '0', 'My.Plugin_2-', 'my.plugin_2-', 'tnyGmaps', 'tnygmaps', 'TNYGMAPS', 'my-plugin', 'my_plugin', str_repeat( 'a', 191 ), str_repeat( 'A', 191 ), $non_ascii, $non_ascii_upper, '', ' plugin', 'a/b', 'A/B' );
		foreach ( $corpus as $first ) {
			foreach ( $corpus as $second ) {
				$label    = bin2hex( $first . '|' . $second );
				$collides = PackageDirectory::names_collide( $first, $second );
				self::assertSame( 0 === strcasecmp( $first, $second ), $collides, 'names_collide: ' . $label );
				self::assertSame( $collides, PackageDirectory::collision_key( $first ) === PackageDirectory::collision_key( $second ), 'collision_key: ' . $label );
				if ( PackageDirectory::is_valid_name( $first ) && PackageDirectory::is_valid_name( $second ) ) {
					$matches = PackageDirectory::installed_folder_matches( $first, $second );
					self::assertSame( in_array( $first, array( $second, PackageDirectory::deployment_slug( $second, null ) ), true ), $matches, 'installed_folder_matches: ' . $label );
					self::assertTrue( ! $matches || $collides, 'match implies collision: ' . $label );
				}
			}
		}
	}

	public function test_normalize_chains_repository_path_exception_reason(): void {
		$cases = array(
			'traversal'               => array( 'packages/../secret', 'path_dot_segment' ),
			'absolute path'           => array( '/packages/plugin', 'path_absolute' ),
			'backslash'               => array( 'packages\\plugin', 'path_backslash' ),
			'drive letter'            => array( 'C:/packages', 'path_drive_letter' ),
			'encoded traversal'       => array( 'packages/%2e%2e', 'path_encoded_traversal' ),
			'whitespace with control' => array( "\t ", 'path_control_character' ),
			'nul control byte'        => array( "\0", 'path_control_character' ),
			'oversized component'     => array( 'packages/' . str_repeat( 'a', 256 ), 'component_too_long' ),
			'oversized path'          => array( str_repeat( 'a/', 2048 ) . 'a', 'path_too_long' ),
		);
		foreach ( $cases as $label => [ $input, $expected_reason ] ) {
			try {
				PackageDirectory::normalize( $input );
				self::fail( 'Expected rejection for: ' . $label );
			} catch ( InvalidArgumentException $error ) {
				self::assertSame( 'The package subdirectory must be a normalized relative path.', $error->getMessage(), $label );
				self::assertInstanceOf( InvalidRepositoryPathException::class, $error->getPrevious(), $label );
				self::assertSame( $expected_reason, $error->getPrevious()->reason(), $label );
			}
		}

		try {
			PackageDirectory::normalize( 42 );
			self::fail( 'Expected rejection for non-string input.' );
		} catch ( InvalidArgumentException $error ) {
			self::assertSame( 'The package subdirectory must be a normalized relative path.', $error->getMessage() );
			self::assertNull( $error->getPrevious() );
		}
	}
}
