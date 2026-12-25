<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\RegularFileStat;
use RAN\UpdaterSupport\V1\WordPressHeaders;
use RuntimeException;

final class WordPressHeadersTest extends TestCase {

	// Observations and overrides for the isolated native I/O probes.
	/** @var list<resource> */
	public static array $handles = array();
	/** @var list<string> */
	public static array $modes = array();
	/** @var list<int> */
	public static array $lengths  = array();
	public static bool $fail_open = false;
	public static bool $fail_read = false;

	public function test_plugin_php_retains_every_occurrence(): void {
		$source = "<?PHP /** plugin name: Démo\r\n"
			. " * Version:0\r"
			. " * version: 0\n"
			. " * VERSION: 1.2.0 \t\r\n"
			. " * Requires PHP:   \n"
			. " * Update URI: https://example.org/plugin */ trailing text\n"
			. 'Theme Name: Unrequested';

		self::assertSame(
			array(
				'Name'        => array( 'Démo' ),
				'Version'     => array( '0', '0', '1.2.0' ),
				'RequiresPHP' => array( '' ),
				'UpdateURI'   => array( 'https://example.org/plugin' ),
			),
			WordPressHeaders::parse(
				$source,
				array(
					'Name'        => 'Plugin Name',
					'Version'     => 'Version',
					'RequiresPHP' => 'Requires PHP',
					'UpdateURI'   => 'Update URI',
					'Description' => 'Description',
				)
			)
		);
	}

	public function test_theme_css_and_caller_owned_value_validation(): void {
		self::assertSame(
			array(
				'Name'                => array( '0' ),
				'Template'            => array( 'parent' ),
				'Description'         => array( "\xff\0" ),
				'Custom label (R&D)?' => array( 'one', '' ),
			),
			WordPressHeaders::parse(
				"/* Theme Name:0\n * Template: parent */\n"
				. "# Description: \xff\0 ?> trailing text\n"
				. "// Custom label (R&D)?: one\n"
				. "@ Custom label (R&D)?:\n"
				. "Other Template: mismatched label\n"
				. "Template : mismatched separator\n"
				. 'continuation must not be included',
				array(
					'Name'                => 'Theme Name',
					'Template'            => 'Template',
					'Description'         => 'Description',
					'Custom label (R&D)?' => 'Custom label (R&D)?',
				)
			)
		);
	}

	public function test_compact_opening_tag_keeps_duplicate_header(): void {
		self::assertSame(
			array( 'Name' => array( 'Compact', 'Standard' ) ),
			WordPressHeaders::parse(
				"<?php/** Plugin Name: Compact */\nPlugin Name: Standard",
				array( 'Name' => 'Plugin Name' )
			)
		);
	}

	public function test_matches_short_open_tag_and_does_not_strip_line_one_bom(): void {
		$labels = array(
			'Name'    => 'Plugin Name',
			'Version' => 'Version',
		);

		// WordPress Core get_file_data() uses `(?:<\?(?:php)?)?`, so bare `<?` matches line-1 headers.
		self::assertSame(
			array(
				'Name'    => array( 'Short Tag' ),
				'Version' => array( '1.0.0' ),
			),
			WordPressHeaders::parse(
				"<? /** Plugin Name: Short Tag */\n * Version: 1.0.0\n",
				$labels
			)
		);

		// WordPress Core get_file_data() does not strip a leading UTF-8 BOM, so line-1 headers do not match.
		self::assertSame(
			array( 'Version' => array( '1.0.0' ) ),
			WordPressHeaders::parse(
				"\xef\xbb\xbf<?php /* Plugin Name: BOM First Line */\n * Version: 1.0.0\n",
				$labels
			)
		);
		self::assertSame(
			array( 'Version' => array( '1.0.0' ) ),
			WordPressHeaders::parse(
				"\xef\xbb\xbf/* Theme Name: BOM CSS */\n * Version: 1.0.0\n",
				array(
					'Name'    => 'Theme Name',
					'Version' => 'Version',
				)
			)
		);
	}

	public function test_header_window_counts_raw_bytes_including_bom(): void {
		$header  = 'Version:1';
		$padding = "\xef\xbb\xbf" . str_repeat( 'x', WordPressHeaders::MAX_BYTES - strlen( $header ) - 5 ) . "\r\n";
		$labels  = array( 'Version' => 'Version' );
		self::assertSame( array( 'Version' => array( '1' ) ), WordPressHeaders::parse( $padding . $header . "\nVersion:2", $labels ) );
		self::assertSame( array(), WordPressHeaders::parse( $padding . "ignored\n" . $header, $labels ) );
	}

	public function test_reads_the_current_local_header_within_the_byte_window(): void {
		$path = tempnam( sys_get_temp_dir(), 'ran-header-' );
		self::assertIsString( $path );
		$link   = $path . '-symlink';
		$fifo   = $path . '-fifo';
		$labels = array(
			'Name'    => 'Theme Name',
			'Version' => 'Version',
		);
		try {
			self::assertSame( array(), WordPressHeaders::read( $path, $labels ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write a local installed-header fixture.
			file_put_contents( $path, "/* Theme Name: Café */\nVersion: 0\n" . str_repeat( ' ', 8192 ) . "\nVersion: 1" );
			self::assertSame(
				array(
					'Name'    => array( 'Café' ),
					'Version' => array( '0' ),
				),
				WordPressHeaders::read( $path, $labels )
			);
			self::assertNull( WordPressHeaders::read( '', $labels ) );
			self::assertNull( WordPressHeaders::read( dirname( $path ), $labels ) );
			self::assertNull( WordPressHeaders::read( 'file://' . $path, $labels ) );
			self::assertNull( WordPressHeaders::read( $path . "\0", $labels ) );
			self::assertTrue( symlink( $path, $link ) );
			self::assertNull( WordPressHeaders::read( $link, $labels ) );
			if ( function_exists( 'posix_mkfifo' ) ) {
				self::assertTrue( posix_mkfifo( $fifo, 0600 ) );
				self::assertNull( WordPressHeaders::read( $fifo, $labels ) );
			}
		} finally {
			$this->remove_fixtures( $path, $link, $fifo );
		}
		self::assertNull( WordPressHeaders::read( $path, $labels ) );
	}

	/** @return array<string, array{bool, bool, int, list<int>, bool}> */
	public static function handle_cases(): array {
		return array(
			'readable regular file' => array( false, false, 1, array( WordPressHeaders::MAX_BYTES ), true ),
			'open fails'            => array( true, false, 0, array(), false ),
			'read fails'            => array( false, true, 1, array( WordPressHeaders::MAX_BYTES ), false ),
		);
	}

	/** @param list<int> $lengths Expected read requests. */
	#[DataProvider( 'handle_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_read_opens_bounded_handle_and_closes_on_every_exit( bool $fail_open, bool $fail_read, int $opened_handles, array $lengths, bool $returns_headers ): void {
		require_once dirname( __DIR__ ) . '/fixtures/header-read.php';

		$path = tempnam( sys_get_temp_dir(), 'ran-header-' );
		self::assertIsString( $path );
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed the native header fixture.
			self::assertSame( 10, file_put_contents( $path, 'Version: 1' ) );
			self::$fail_open = $fail_open;
			self::$fail_read = $fail_read;

			self::assertSame(
				$returns_headers ? array( 'Version' => array( '1' ) ) : null,
				WordPressHeaders::read( $path, array( 'Version' => 'Version' ) )
			);
			self::assertSame( array( 'rb' ), self::$modes );
			self::assertCount( $opened_handles, self::$handles );
			foreach ( self::$handles as $handle ) {
				self::assertFalse( is_resource( $handle ) );
			}
			self::assertSame( $lengths, self::$lengths );
		} finally {
			$this->remove_fixtures( $path );
		}
	}

	public function test_read_needs_no_write_access_and_keeps_file_times(): void {
		$path = tempnam( sys_get_temp_dir(), 'ran-header-' );
		self::assertIsString( $path );
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed the native header fixture.
			self::assertSame( 10, file_put_contents( $path, 'Version: 1' ) );
			foreach ( array( 0644, 0444 ) as $mode ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set the local fixture permissions under test.
				self::assertTrue( chmod( $path, $mode ) );
				$before = RegularFileStat::read( $path );
				self::assertIsArray( $before );
				self::assertSame( $mode, $before['mode'] & 07777 );
				self::assertSame( array( 'Version' => array( '1' ) ), WordPressHeaders::read( $path, array( 'Version' => 'Version' ) ) );
				self::assertSame( $before, RegularFileStat::read( $path ) );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore owner write access before removing the local fixture.
			chmod( $path, 0600 );
			$this->remove_fixtures( $path );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_parse_fails_closed_when_pcre_backtrack_limit_is_exhausted(): void {
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Starve PCRE in this isolated process to verify fail-closed behavior.
		ini_set( 'pcre.backtrack_limit', '1' );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The WordPress header scan failed.' );
		WordPressHeaders::parse( "/** Version: 1.0 */\n", array( 'Version' => 'Version' ) );
	}

	public function test_first_duplicate_scans_full_8kib_window_across_comment_blocks(): void {
		$labels = array(
			'Name'      => 'Plugin Name',
			'UpdateURI' => 'Update URI',
			'Version'   => 'Version',
		);

		// Unique headers across separate comment blocks return null.
		$clean = "<?php\n/*\n * Plugin Name: Example\n * Version: 1.0.0\n */\nconst RAN_CODE = 1;\n/*\n * Update URI: https://example.org/plugin\n */\n";
		self::assertNull( WordPressHeaders::first_duplicate( $clean, $labels ) );
		self::assertNull( WordPressHeaders::first_duplicate( $clean, array() ) );

		// Duplicate header after executable code within the first 8 KiB is detected (matching WordPress Core get_file_data() scope).
		$split_dup = "<?php\n/*\n * Plugin Name: Example\n * Version: 1.0.0\n */\ndefine( 'RAN_LOADED', true );\n/*\n * VERSION: 2.0.0\n */\n";
		self::assertSame( 'Version', WordPressHeaders::first_duplicate( $split_dup, $labels ) );

		// Identical values and empty duplicates are still reported in caller's $labels key order.
		$multi_dup = "<?php\n/*\n * Plugin Name: Example\n * Version: 1.0.0\n * Update URI:\n */\n/*\n * Update URI:\n * Version: 1.0.0\n */\n";
		self::assertSame( 'UpdateURI', WordPressHeaders::first_duplicate( $multi_dup, $labels ) );

		// A second occurrence starting strictly past the 8 KiB raw window is ignored.
		$first_line = "<?php\n/*\n * Plugin Name: Example\n * Version: 1.0.0\n */\n";
		$inside     = $first_line . str_repeat( 'a', WordPressHeaders::MAX_BYTES - strlen( $first_line ) - strlen( "\nVersion: 2" ) ) . "\nVersion: 2";
		$outside    = $first_line . str_repeat( 'a', WordPressHeaders::MAX_BYTES - strlen( $first_line ) ) . "\nVersion: 2";
		self::assertSame( WordPressHeaders::MAX_BYTES, strlen( $inside ) );
		self::assertSame( 'Version', WordPressHeaders::first_duplicate( $inside, $labels ) );
		self::assertNull( WordPressHeaders::first_duplicate( $outside, $labels ) );
	}

	public function test_parse_preserves_open_line_form_feeds_and_strips_before_delimiters(): void {
		$labels = array(
			'Version' => 'Version',
			'Name'    => 'Plugin Name',
		);
		$source = "<?php\n"
			. "/*\n"
			. " * Plugin Name: \t\v\fDemo Plugin\f \t\v\n"
			. " * Version: 1.2.0\x0c\n"
			. " */\n"
			. "/* Version: 2.0.0\x0c */\n"
			. "/* Version: 2.1.0 \x0c ?>\n"
			. "/* Version: 2.2.0\x0c\v */\n"
			. "/* Version: \x0c2.3.0\x0c */\n";

		self::assertSame(
			array(
				'Version' => array( "1.2.0\x0c", '2.0.0', '2.1.0', "2.2.0\x0c", "\x0c2.3.0" ),
				'Name'    => array( "\fDemo Plugin\f" ),
			),
			WordPressHeaders::parse( $source, $labels )
		);
	}

	private function remove_fixtures( string ...$fixtures ): void {
		foreach ( $fixtures as $fixture ) {
			if ( is_link( $fixture ) || file_exists( $fixture ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the local test fixtures.
				unlink( $fixture );
			}
		}
	}
}
