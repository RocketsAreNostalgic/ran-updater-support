<?php
/**
 * Unit tests for ArchiveSafety policy, path, metadata, and collision contracts.
 *
 * @package RAN\UpdaterSupport\V1\Tests
 */

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\Tests\Fixtures\TempFixtureHelper;
use ZipArchive;

require_once dirname( __DIR__ ) . '/fixtures/TempFixtureHelper.php';

/** Verifies ArchiveSafety count, size, UTF-8, metadata, collision, and CHECKCONS rules. */
final class ArchivePolicyTest extends TestCase {

	public function test_count_and_dynamic_budget_boundaries(): void {
		self::assertSame( array( 'archive_empty', 'archive_entry_limit' ), ArchiveSafety::ENTRY_COUNT_FAILURES );
		self::assertSame( array( 'path_duplicate', 'file_parent_collision' ), ArchiveSafety::COLLISION_FAILURES );
		self::assertSame( 'archive_empty', ArchiveSafety::entry_count_failure( 0 ) );
		self::assertNull( ArchiveSafety::entry_count_failure( 1 ) );
		self::assertNull( ArchiveSafety::entry_count_failure( 10000 ) );
		self::assertSame( 'archive_entry_limit', ArchiveSafety::entry_count_failure( 10001 ) );
		self::assertSame( 209715200, ArchiveSafety::maximum_expanded_bytes( 52428800 ) );
		self::assertSame( PHP_INT_MAX - 3, ArchiveSafety::maximum_expanded_bytes( intdiv( PHP_INT_MAX, 4 ) ) );

		$this->expectException( InvalidArgumentException::class );
		ArchiveSafety::maximum_expanded_bytes( intdiv( PHP_INT_MAX, 4 ) + 1 );
	}

	public function test_negative_entry_count_is_rejected(): void {
		$this->expectException( InvalidArgumentException::class );
		ArchiveSafety::entry_count_failure( -1 );
	}

	public function test_invalid_budget_is_rejected(): void {
		$this->expectException( InvalidArgumentException::class );
		ArchiveSafety::maximum_expanded_bytes( 0 );
	}

	public function test_invalid_entry_size_caller_bounds_throw(): void {
		foreach ( array( array( 0, 131072 ), array( -5, 131072 ), array( 100, -1 ) ) as [ $ratio, $floor ] ) {
			try {
				ArchiveSafety::entry_size_failure( 10, 10, false, $ratio, $floor );
				self::fail( 'Invalid caller ratio bounds were accepted.' );
			} catch ( InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_inspect_path_returns_entry_or_reason_in_one_pass(): void {
		self::assertSame(
			array(
				'entry'   => array(
					'path'      => 'plugin/main.php',
					'directory' => false,
				),
				'failure' => null,
			),
			ArchiveSafety::inspect_path( 'plugin/main.php' )
		);
		self::assertSame(
			array(
				'entry'   => array(
					'path'      => 'plugin/画像',
					'directory' => true,
				),
				'failure' => null,
			),
			ArchiveSafety::inspect_path( 'plugin/画像/', allow_utf8: true )
		);
		self::assertSame(
			array(
				'entry'   => null,
				'failure' => 'path_unsafe_character',
			),
			ArchiveSafety::inspect_path( 'plugin/画像/' )
		);
		self::assertSame(
			array(
				'entry'   => null,
				'failure' => 'path_dot_segment',
			),
			ArchiveSafety::inspect_path( 'plugin/../main.php' )
		);
	}

	public function test_unicode_paths_require_explicit_opt_in(): void {
		// A destination can equate case variants or a composed and decomposed spelling.
		foreach ( array( 'plugin/É.svg', "plugin/E\u{0301}.svg", 'plugin/é.svg/画像.svg' ) as $path ) {
			self::assertSame( 'path_unsafe_character', ArchiveSafety::path_failure( $path ) );
			self::assertNull( ArchiveSafety::path_failure( $path, allow_utf8: true ) );
			self::assertNull( ArchiveSafety::normalize_path( $path ) );
			self::assertSame(
				array(
					'path'      => $path,
					'directory' => false,
				),
				ArchiveSafety::normalize_path( $path, allow_utf8: true )
			);
		}
		self::assertSame(
			array(
				'path'      => 'plugin/ресурсы/ملفات',
				'directory' => true,
			),
			ArchiveSafety::normalize_path( 'plugin/ресурсы/ملفات/', allow_utf8: true )
		);
		self::assertNull( ArchiveSafety::path_failure( str_repeat( '界', 85 ), allow_utf8: true ) );
		self::assertSame( 'component_too_long', ArchiveSafety::path_failure( str_repeat( '界', 85 ) . 'x', allow_utf8: true ) );
		self::assertSame( 'path_unsafe_character', ArchiveSafety::path_failure( str_repeat( '界', 85 ) . 'x' ) );
		self::assertSame( 'path_control_character', ArchiveSafety::path_failure( "é\u{200e}" ) );
		self::assertSame( 'path_unsafe_character', ArchiveSafety::path_failure( "plugin/\xff", allow_utf8: true ) );
	}

	public function test_ascii_control_bytes_precede_malformed_utf8(): void {
		foreach ( array( "plugin/\x00\xff", "plugin/\xff\n.php", "\x7f\xc3\x28", "plugin/\xed\xa0\x80/\x1f.php", "\xc3\xa9\x80\t" ) as $path ) {
			foreach ( array( false, true ) as $allow_utf8 ) {
				self::assertSame( 'path_control_character', ArchiveSafety::path_failure( $path, $allow_utf8 ) );
				self::assertNull( ArchiveSafety::normalize_path( $path, $allow_utf8 ) );
			}
		}
	}

	public function test_policy_reasons_and_size_floor(): void {
		$stat = array(
			'size'              => 131072,
			'comp_size'         => 1311,
			'encryption_method' => 0,
		);

		self::assertNull( ArchiveSafety::entry_policy_failure( $stat, false, 131072 ) );
		self::assertNull(
			ArchiveSafety::entry_policy_failure(
				array(
					'size'      => 131071,
					'comp_size' => 1,
				) + $stat,
				false,
				131072
			)
		);
		self::assertNull(
			ArchiveSafety::entry_policy_failure(
				array(
					'size'      => 0,
					'comp_size' => 0,
				) + $stat,
				true,
				0
			)
		);

		$reasons = array(
			ArchiveSafety::entry_policy_failure( array_diff_key( $stat, array( 'encryption_method' => true ) ), false, 131072 ),
			ArchiveSafety::entry_policy_failure( array( 'encryption_method' => 1 ) + $stat, false, 131072 ),
			ArchiveSafety::entry_policy_failure( array( 'size' => -1 ) + $stat, false, 131072 ),
			ArchiveSafety::entry_policy_failure( $stat, true, 131072 ),
			ArchiveSafety::entry_policy_failure( array( 'comp_size' => 1310 ) + $stat, false, 131072 ),
			ArchiveSafety::entry_policy_failure(
				array(
					'size'      => ArchiveSafety::DEFAULT_MAX_ENTRY_BYTES + 1,
					'comp_size' => ArchiveSafety::DEFAULT_MAX_ENTRY_BYTES + 1,
				) + $stat,
				false,
				ArchiveSafety::DEFAULT_MAX_ENTRY_BYTES * 2
			),
			ArchiveSafety::entry_policy_failure( $stat, false, 131071 ),
		);
		self::assertSame( ArchiveSafety::ENTRY_POLICY_FAILURES, $reasons );
		self::assertNull(
			ArchiveSafety::entry_policy_failure(
				array(
					'size'      => ArchiveSafety::DEFAULT_MAX_ENTRY_BYTES,
					'comp_size' => ArchiveSafety::DEFAULT_MAX_ENTRY_BYTES,
				) + $stat,
				false,
				ArchiveSafety::DEFAULT_MAX_ENTRY_BYTES
			)
		);
		self::assertSame( 'entry_size_limit', ArchiveSafety::entry_policy_failure( $stat, false, 262144, 131071 ) );
		self::assertSame( 'entry_policy_metadata_invalid', ArchiveSafety::entry_policy_failure( array( 'encryption_method' => '0' ) + $stat, false, 131072 ) );

		foreach ( array(
			static fn () => ArchiveSafety::entry_policy_failure( $stat, false, -1 ),
			static fn () => ArchiveSafety::entry_policy_failure( $stat, false, 131072, 0 ),
			static fn () => ArchiveSafety::entry_policy_failure( $stat, false, 131072, -5 ),
		) as $invalid_call ) {
			try {
				$invalid_call();
				self::fail( 'Expected InvalidArgumentException.' );
			} catch ( InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_reads_native_zip_metadata_with_a_localized_path(): void {
		if ( ! class_exists( ZipArchive::class ) ) {
			self::markTestSkipped( 'The optional ZIP extension is unavailable.' );
		}
		$path = TempFixtureHelper::create_file( 'ran-policy-' );
		$zip  = new ZipArchive();
		try {
			self::assertTrue( $zip->open( $path, ZipArchive::OVERWRITE ) );
			self::assertTrue( $zip->addFromString( 'plugin/画像.svg', '<svg/>' ) );
			self::assertTrue( $zip->close() );
			self::assertTrue( $zip->open( $path, ZipArchive::RDONLY ) );

			try {
				$stat = $zip->statIndex( 0 );
				self::assertIsArray( $stat );
				self::assertSame( 'plugin/画像.svg', $stat['name'] );
				self::assertNull( ArchiveSafety::path_failure( $stat['name'], allow_utf8: true ) );
				self::assertSame( ZipArchive::EM_NONE, $stat['encryption_method'] );
				self::assertNull( ArchiveSafety::entry_policy_failure( $stat, false, ArchiveSafety::maximum_expanded_bytes( 2 ) ) );
			} finally {
				$zip->close();
			}
		} finally {
			TempFixtureHelper::remove_path( $path );
		}
	}

	public function test_accepts_macos_and_ntfs_zip_origins_and_rejects_special_entries(): void {
		if ( ! class_exists( ZipArchive::class ) ) {
			self::markTestSkipped( 'The optional ZIP extension is unavailable.' );
		}
		$path = TempFixtureHelper::create_file( 'ran-origin-' );
		$zip  = new ZipArchive();
		try {
			self::assertTrue( $zip->open( $path, ZipArchive::OVERWRITE ) );
			self::assertTrue( $zip->addEmptyDir( 'macos-dir' ) );
			self::assertTrue( $zip->setExternalAttributesIndex( 0, ZipArchive::OPSYS_OS_X, ( 0040755 << 16 ) | 0x10 ) );
			self::assertTrue( $zip->addFromString( 'macos-dir/main.php', '<?php' ) );
			self::assertTrue( $zip->setExternalAttributesIndex( 1, ZipArchive::OPSYS_OS_X, 0100644 << 16 ) );
			self::assertTrue( $zip->addFromString( 'macos-dir/link', 'target' ) );
			self::assertTrue( $zip->setExternalAttributesIndex( 2, ZipArchive::OPSYS_OS_X, 0120777 << 16 ) );
			self::assertTrue( $zip->addEmptyDir( 'ntfs-dir' ) );
			self::assertTrue( $zip->setExternalAttributesIndex( 3, ZipArchive::OPSYS_WINDOWS_NTFS, 0x2010 ) );
			self::assertTrue( $zip->addFromString( 'ntfs-dir/main.php', '<?php' ) );
			self::assertTrue( $zip->setExternalAttributesIndex( 4, ZipArchive::OPSYS_WINDOWS_NTFS, 0x2020 ) );
			self::assertTrue( $zip->addFromString( 'ntfs-dir/reparse', 'target' ) );
			self::assertTrue( $zip->setExternalAttributesIndex( 5, ZipArchive::OPSYS_WINDOWS_NTFS, 0x0420 ) );
			self::assertTrue( $zip->addFromString( 'dos-dir/reparse', 'target' ) );
			self::assertTrue( $zip->setExternalAttributesIndex( 6, ZipArchive::OPSYS_DOS, 0x0420 ) );
			self::assertTrue( $zip->addFromString( 'dos-dir/device', 'target' ) );
			self::assertTrue( $zip->setExternalAttributesIndex( 7, ZipArchive::OPSYS_DOS, 0x0040 ) );
			self::assertTrue( $zip->close() );

			self::assertTrue( $zip->open( $path, ZipArchive::RDONLY ) );
			try {
				$expected = array(
					0 => array( true, null ),
					1 => array( false, null ),
					2 => array( false, 'entry_type_special' ),
					3 => array( true, null ),
					4 => array( false, null ),
					5 => array( false, 'entry_type_special' ),
					6 => array( false, 'entry_type_special' ),
					7 => array( false, 'entry_type_special' ),
				);
				foreach ( $expected as $index => [$directory, $reason] ) {
					$origin     = null;
					$attributes = null;
					self::assertTrue( $zip->getExternalAttributesIndex( $index, $origin, $attributes ) );
					self::assertSame( $reason, ArchiveSafety::entry_type_reason( $origin, $attributes, $directory ) );
				}
			} finally {
				$zip->close();
			}
		} finally {
			TempFixtureHelper::remove_path( $path );
		}
	}

	public function test_component_failure_unifies_segment_safety_checks(): void {
		self::assertNull( ArchiveSafety::component_failure( 'plugin-name' ) );
		self::assertNull( ArchiveSafety::component_failure( 'console' ) );
		self::assertNull( ArchiveSafety::component_failure( 'conin' ) );
		self::assertNull( ArchiveSafety::component_failure( 'conout' ) );
		self::assertNull( ArchiveSafety::component_failure( 'com10' ) );
		self::assertNull( ArchiveSafety::component_failure( 'lpt10' ) );
		self::assertNull( ArchiveSafety::component_failure( 'con file.txt' ) );
		self::assertSame( 'path_empty_component', ArchiveSafety::component_failure( '' ) );
		self::assertSame( 'path_dot_segment', ArchiveSafety::component_failure( '.' ) );
		self::assertSame( 'path_dot_segment', ArchiveSafety::component_failure( '..' ) );
		self::assertSame( 'component_too_long', ArchiveSafety::component_failure( str_repeat( 'a', 256 ) ) );
		self::assertSame( 'component_trailing_dot_or_space', ArchiveSafety::component_failure( 'file.' ) );
		self::assertSame( 'component_trailing_dot_or_space', ArchiveSafety::component_failure( 'file ' ) );
		foreach ( array( 'con.txt', 'COM0', 'lpt0.log', 'CONIN$', 'conout$.txt', 'nul .txt', 'CON   .php', 'COM¹.png', 'com⁰.txt', 'lpt⁹.dat' ) as $reserved ) {
			self::assertSame( 'component_reserved_name', ArchiveSafety::component_failure( $reserved ), $reserved );
		}
	}

	public function test_root_vcs_markers_are_rejected_without_blocking_non_vcs_or_nested_paths(): void {
		self::assertSame( array( '.git', '.svn', '.hg', '.bzr' ), ArchiveSafety::VCS_MARKERS );
		foreach ( array( '.git', '.GIT', '.svn', '.Hg', '.BZR' ) as $marker ) {
			self::assertTrue( ArchiveSafety::is_vcs_marker( $marker ), $marker );
		}
		foreach ( array( '.gitignore', '.gitattributes', '.github', '.gitmodules', 'git', '.svnignore' ) as $safe ) {
			self::assertFalse( ArchiveSafety::is_vcs_marker( $safe ), $safe );
		}
		foreach ( array( 'pkg/.git', 'pkg/.git/', 'pkg/.git/HEAD', 'pkg/.GIT/config', 'pkg/.svn/entries', 'pkg/.hg', 'pkg/.bzr/branch', '.git/HEAD' ) as $blocked ) {
			self::assertSame( 'path_root_vcs_marker', ArchiveSafety::path_failure( $blocked ), $blocked );
			self::assertNull( ArchiveSafety::normalize_path( $blocked ), $blocked );
		}
		foreach ( array( 'pkg/.gitignore', 'pkg/.gitattributes', 'pkg/.github/workflows/ci.yml', 'pkg/vendor/lib/.git/HEAD' ) as $allowed ) {
			self::assertNull( ArchiveSafety::path_failure( $allowed ), $allowed );
		}
	}

	public function test_collision_key_handles_ascii_fast_path_and_unicode_normalization(): void {
		self::assertSame(
			array( 'utf8_normalization_failed', 'utf8_intl_unavailable', 'utf8_mbstring_unavailable' ),
			ArchiveSafety::COLLISION_KEY_FAILURES
		);

		$reason = 'preexisting';
		self::assertSame( 'plugin/main.php', ArchiveSafety::collision_key( 'Plugin/Main.PHP', $reason ) );
		self::assertNull( $reason );

		$nfc    = "plugin/Caf\xc3\xa9.svg";
		$nfd    = "plugin/Cafe\xcc\x81.svg";
		$upper  = "PLUGIN/CAF\xc3\x89.SVG";
		$key_c  = ArchiveSafety::collision_key( $nfc, $reason_c );
		$key_d  = ArchiveSafety::collision_key( $nfd, $reason_d );
		$key_up = ArchiveSafety::collision_key( $upper, $reason_up );

		if ( class_exists( \Normalizer::class ) && function_exists( 'mb_convert_case' ) ) {
			self::assertIsString( $key_c );
			self::assertNull( $reason_c );
			self::assertSame( $key_c, $key_d );
			self::assertNull( $reason_d );
			self::assertSame( $key_c, $key_up );
			self::assertNull( $reason_up );
		} elseif ( ! class_exists( \Normalizer::class ) ) {
			self::assertNull( $key_d );
			self::assertSame( 'utf8_intl_unavailable', $reason_d );
			if ( function_exists( 'mb_convert_case' ) ) {
				self::assertIsString( $key_c );
				self::assertNull( $reason_c );
				self::assertSame( $key_c, $key_up );
				self::assertNull( $reason_up );
			}
		}

		$bad_reason = null;
		self::assertNull( ArchiveSafety::collision_key( "plugin/\xff.svg", $bad_reason ) );
		self::assertSame( 'utf8_normalization_failed', $bad_reason );

		$dotted_reason = null;
		$dotted_key    = ArchiveSafety::collision_key( "plugin/\u{0130}.php", $dotted_reason );
		if ( class_exists( \Normalizer::class ) && function_exists( 'mb_convert_case' ) ) {
			self::assertIsString( $dotted_key );
			self::assertNull( $dotted_reason );
			$re_reason = null;
			self::assertSame( $dotted_key, ArchiveSafety::collision_key( $dotted_key, $re_reason ) );
			self::assertNull( $re_reason );
		} elseif ( ! class_exists( \Normalizer::class ) && function_exists( 'mb_convert_case' ) ) {
			self::assertNull( $dotted_key );
			self::assertSame( 'utf8_intl_unavailable', $dotted_reason );
		} elseif ( ! function_exists( 'mb_convert_case' ) ) {
			self::assertNull( $dotted_key );
			self::assertSame( 'utf8_mbstring_unavailable', $dotted_reason );
		}

		// Codepoints unassigned in the host's PCRE Unicode table fail closed without \Normalizer,
		// while ordinary assigned UTF-8 paths continue to fold normally.
		$unassigned_reason = null;
		$unassigned_key    = ArchiveSafety::collision_key( "plugin/\u{0378}.php", $unassigned_reason );
		if ( class_exists( \Normalizer::class ) && function_exists( 'mb_convert_case' ) ) {
			self::assertIsString( $unassigned_key );
			self::assertNull( $unassigned_reason );
			$re_unassigned_reason = null;
			self::assertSame( $unassigned_key, ArchiveSafety::collision_key( $unassigned_key, $re_unassigned_reason ) );
			self::assertNull( $re_unassigned_reason );
		} elseif ( ! class_exists( \Normalizer::class ) ) {
			self::assertNull( $unassigned_key );
			self::assertSame( 'utf8_intl_unavailable', $unassigned_reason );
			if ( function_exists( 'mb_convert_case' ) ) {
				$assigned_reason = null;
				self::assertSame( "plugin/\u{00FC}ber.php", ArchiveSafety::collision_key( "plugin/\u{00DC}ber.php", $assigned_reason ) );
				self::assertNull( $assigned_reason );
			}
		} else {
			self::assertNull( $unassigned_key );
			self::assertSame( 'utf8_mbstring_unavailable', $unassigned_reason );
		}
	}

	public function test_collision_failure_detects_utf8_case_and_file_parent_collisions(): void {
		$uber_upper = ArchiveSafety::normalize_path( 'plugin/Über.php', allow_utf8: true );
		$uber_lower = ArchiveSafety::normalize_path( 'plugin/über.php', allow_utf8: true );
		$other_utf8 = ArchiveSafety::normalize_path( 'plugin/Ärger.php', allow_utf8: true );
		$uber_file  = ArchiveSafety::normalize_path( 'plugin/Über', allow_utf8: true );
		$uber_child = ArchiveSafety::normalize_path( 'plugin/über/child.php', allow_utf8: true );

		self::assertIsArray( $uber_upper );
		self::assertIsArray( $uber_lower );
		self::assertIsArray( $other_utf8 );
		self::assertIsArray( $uber_file );
		self::assertIsArray( $uber_child );

		if ( function_exists( 'mb_convert_case' ) ) {
			self::assertSame( 'path_duplicate', ArchiveSafety::collision_failure( array( $uber_upper, $uber_lower ) ) );
			self::assertSame( 'file_parent_collision', ArchiveSafety::collision_failure( array( $uber_file, $uber_child ) ) );
			self::assertNull( ArchiveSafety::collision_failure( array( $uber_upper, $other_utf8 ) ) );
		} else {
			self::assertSame( 'utf8_mbstring_unavailable', ArchiveSafety::collision_failure( array( $uber_upper, $uber_lower ) ) );
		}
	}

	public function test_collision_failure_detects_utf8_normalization_collisions_and_fails_closed(): void {
		$cafe_nfc  = ArchiveSafety::normalize_path( "plugin/caf\u{00E9}.php", allow_utf8: true );
		$cafe_nfd  = ArchiveSafety::normalize_path( "plugin/cafe\u{0301}.php", allow_utf8: true );
		$nfc_file  = ArchiveSafety::normalize_path( "plugin/caf\u{00E9}", allow_utf8: true );
		$nfd_child = ArchiveSafety::normalize_path( "plugin/cafe\u{0301}/child.php", allow_utf8: true );

		self::assertIsArray( $cafe_nfc );
		self::assertIsArray( $cafe_nfd );
		self::assertIsArray( $nfc_file );
		self::assertIsArray( $nfd_child );

		if ( class_exists( \Normalizer::class ) && function_exists( 'mb_convert_case' ) ) {
			self::assertSame( 'path_duplicate', ArchiveSafety::collision_failure( array( $cafe_nfc, $cafe_nfd ) ) );
			self::assertSame( 'path_duplicate', ArchiveSafety::collision_failure( array( $cafe_nfd, $cafe_nfc ) ) );
			self::assertSame( 'file_parent_collision', ArchiveSafety::collision_failure( array( $nfc_file, $nfd_child ) ) );
			self::assertSame( 'file_parent_collision', ArchiveSafety::collision_failure( array( $nfd_child, $nfc_file ) ) );
		} elseif ( ! class_exists( \Normalizer::class ) ) {
			self::assertSame( 'utf8_intl_unavailable', ArchiveSafety::collision_failure( array( $cafe_nfd ) ) );
			self::assertSame( 'utf8_intl_unavailable', ArchiveSafety::collision_failure( array( $cafe_nfc, $cafe_nfd ) ) );
			self::assertSame(
				'utf8_intl_unavailable',
				ArchiveSafety::collision_failure(
					array(
						array(
							'path'      => "plugin/\u{0378}.php",
							'directory' => false,
						),
					)
				)
			);
		} else {
			self::assertSame( 'utf8_mbstring_unavailable', ArchiveSafety::collision_failure( array( $cafe_nfc, $cafe_nfd ) ) );
		}

		// Invalid UTF-8 cannot be safely folded and must fail closed.
		self::assertSame(
			'utf8_normalization_failed',
			ArchiveSafety::collision_failure(
				array(
					array(
						'path'      => "plugin/\xff.php",
						'directory' => false,
					),
				)
			)
		);
	}

	public function test_checkcons_rejects_mismatched_local_and_central_headers(): void {
		if ( ! class_exists( ZipArchive::class ) ) {
			self::markTestSkipped( 'The optional ZIP extension is unavailable.' );
		}
		$fixture = require dirname( __DIR__ ) . '/fixtures/archive-safety.php';
		$case    = $fixture['polyglot_zip'];
		$path    = TempFixtureHelper::create_file( 'ran-polyglot-' );

		try {
			TempFixtureHelper::write_file( $path, $case['bytes'] );

			$zip = new ZipArchive();
			self::assertTrue( $zip->open( $path, ZipArchive::RDONLY ) );
			try {
				$name = $zip->getNameIndex( 0, ZipArchive::FL_UNCHANGED );
				self::assertIsString( $name );
				self::assertSame( $case['central_name'], $name );
				self::assertNull( ArchiveSafety::path_failure( $name ) );
			} finally {
				$zip->close();
			}

			self::assertSame( 'component_reserved_name', ArchiveSafety::path_failure( $case['local_name'] ) );
			self::assertSame( ZipArchive::ER_INCONS, $zip->open( $path, ZipArchive::CHECKCONS | ZipArchive::RDONLY ) );
		} finally {
			TempFixtureHelper::remove_path( $path );
		}
	}
}
