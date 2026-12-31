<?php
/**
 * Unit tests for ZipArchiveInspector checked opens, inventory scanning, and bounded entry streaming.
 *
 * @package RAN\UpdaterSupport\V1\Tests\Unit
 */

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\Tests\Fixtures\TempFixtureHelper;
use RAN\UpdaterSupport\V1\ZipArchiveInspector;
use ZipArchive;

require_once dirname( __DIR__ ) . '/fixtures/TempFixtureHelper.php';

/** Verifies ZipArchiveInspector CHECKCONS opens, inventory safety gates, and stream integrity checks. */
final class ZipArchiveInspectorTest extends TestCase {

	private string $dir = '';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->dir = TempFixtureHelper::create_dir( 'ran-zip-inspector-' );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		TempFixtureHelper::remove_path( $this->dir );
	}

	public function test_open_checked_and_verify_readable_enforce_checkcons_and_closed_failures(): void {
		$valid   = $this->create_zip(
			'valid.zip',
			array(
				'pkg/pkg.php' => "<?php\n/* Plugin Name: Pkg */\n",
			)
		);
		$failure = 'stale';
		$zip     = ZipArchiveInspector::open_checked( $valid, $failure );
		self::assertInstanceOf( ZipArchive::class, $zip );
		self::assertNull( $failure );
		// RDONLY must prevent mutation on the opened handle.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Libzip may warn when refusing writes on RDONLY handles.
		self::assertFalse( @$zip->addFromString( 'pkg/mutated.txt', 'no' ) );
		$zip->close();
		self::assertNull( ZipArchiveInspector::verify_readable( $valid ) );

		// Missing, empty, and NUL-byte paths fail closed as zip_file_missing.
		foreach ( array( '', $valid . "\0extra", $this->dir . '/missing.zip' ) as $bad_path ) {
			$err = null;
			self::assertNull( ZipArchiveInspector::open_checked( $bad_path, $err ) );
			self::assertSame( 'zip_file_missing', $err );
			self::assertSame( 'zip_file_missing', ZipArchiveInspector::verify_readable( $bad_path ) );
		}

		// Non-ZIP bytes fail closed as zip_not_archive.
		$not_zip = $this->dir . '/not-zip.bin';
		TempFixtureHelper::write_file( $not_zip, 'not a zip file' );
		self::assertSame( 'zip_not_archive', ZipArchiveInspector::verify_readable( $not_zip ) );

		// Central-vs-local header mismatch fails CHECKCONS as zip_inconsistent.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local ZIP bytes to build a CHECKCONS inconsistency fixture.
		$bytes   = (string) file_get_contents( $valid );
		$central = strrpos( $bytes, "PK\x01\x02" );
		self::assertIsInt( $central );
		$patched = substr_replace( $bytes, pack( 'V', 0xdeadbeef ), $central + 16, 4 );
		$incons  = $this->dir . '/inconsistent.zip';
		TempFixtureHelper::write_file( $incons, $patched );
		$incons_err = ZipArchiveInspector::verify_readable( $incons );
		self::assertSame( 'zip_inconsistent', $incons_err );
		self::assertContains( $incons_err, ZipArchiveInspector::OPEN_FAILURES );
	}

	public function test_scan_inventory_validates_entries_utf8_roots_types_policy_and_collisions(): void {
		$path = $this->create_zip(
			'ok.zip',
			array(
				'demo/'          => null,
				'demo/demo.php'  => "<?php\n/* Plugin Name: Demo */\n",
				'demo/readme.md' => 'hello',
			)
		);
		$zip  = ZipArchiveInspector::open_checked( $path );
		self::assertInstanceOf( ZipArchive::class, $zip );
		$scan = ZipArchiveInspector::scan_inventory( $zip, 1024 * 1024, 'demo' );
		self::assertTrue( $scan['ok'] );
		self::assertSame( 'demo', $scan['root'] );
		self::assertSame( strlen( "<?php\n/* Plugin Name: Demo */\n" ) + 5, $scan['expanded'] );
		self::assertCount( 3, $scan['entries'] );
		self::assertTrue( $scan['entries'][0]['directory'] );
		self::assertSame( 'demo', $scan['entries'][0]['path'] );
		self::assertSame( 'demo/demo.php', $scan['entries'][1]['path'] );

		// Expected root mismatch fails closed.
		$wrong_root = ZipArchiveInspector::scan_inventory( $zip, 1024 * 1024, 'other' );
		self::assertFalse( $wrong_root['ok'] );
		self::assertSame( 'archive_root', $wrong_root['code'] );
		self::assertSame( 'archive_root_unexpected', $wrong_root['detail'] );
		$zip->close();

		// Empty archive.
		$empty = $this->dir . '/empty.zip';
		TempFixtureHelper::write_file( $empty, "PK\x05\x06" . str_repeat( "\x00", 18 ) );
		$empty_res = $this->scan_file( $empty, 1024 );
		self::assertFalse( $empty_res['ok'] );
		self::assertSame( 'archive_empty', $empty_res['code'] );

		// ASCII default rejects UTF-8 while allow_utf8: true admits it.
		$utf8_zip  = $this->create_zip( 'utf8.zip', array( 'pkg/café.txt' => 'ok' ) );
		$ascii_res = $this->scan_file( $utf8_zip, 1024, null, false );
		self::assertFalse( $ascii_res['ok'] );
		self::assertSame( 'path_unsafe', $ascii_res['code'] );
		self::assertSame( 'path_unsafe_character', $ascii_res['detail'] );
		$utf8_res = $this->scan_file( $utf8_zip, 1024, null, true );
		self::assertTrue( $utf8_res['ok'] );

		// Dot segment rejected.
		$dot_res = $this->scan_file( $this->create_zip( 'dot.zip', array( 'pkg/../escape.php' => 'x' ) ), 1024 );
		self::assertFalse( $dot_res['ok'] );
		self::assertSame( 'path_unsafe', $dot_res['code'] );
		self::assertSame( 'path_dot_segment', $dot_res['detail'] );

		// Root VCS markers (.git, .svn, .hg, .bzr — file, directory, child, or uppercase) are rejected before decompression.
		foreach (
			array(
				'vcs-git-file.zip'  => array(
					'pkg/pkg.php' => '<?php',
					'pkg/.git'    => 'gitdir: ../real',
				),
				'vcs-git-head.zip'  => array(
					'pkg/pkg.php'   => '<?php',
					'pkg/.git/HEAD' => 'ref: refs/heads/main',
				),
				'vcs-git-upper.zip' => array(
					'pkg/pkg.php' => '<?php',
					'pkg/.GIT/'   => null,
				),
				'vcs-svn.zip'       => array(
					'pkg/pkg.php'      => '<?php',
					'pkg/.svn/entries' => '12',
				),
				'vcs-hg.zip'        => array(
					'pkg/pkg.php' => '<?php',
					'pkg/.hg/'    => null,
				),
				'vcs-bzr.zip'       => array(
					'pkg/pkg.php'     => '<?php',
					'pkg/.bzr/branch' => 'x',
				),
			) as $zip_name => $zip_entries
		) {
			$vcs_res = $this->scan_file( $this->create_zip( $zip_name, $zip_entries ), 1024 );
			self::assertFalse( $vcs_res['ok'], $zip_name );
			self::assertSame( 'path_unsafe', $vcs_res['code'], $zip_name );
			self::assertSame( 'path_root_vcs_marker', $vcs_res['detail'], $zip_name );
		}

		// Non-VCS dotfiles and nested subdirectory VCS entries remain admitted.
		$non_vcs_res = $this->scan_file(
			$this->create_zip(
				'non-vcs-dotfiles.zip',
				array(
					'pkg/pkg.php'                => '<?php',
					'pkg/.gitignore'             => "vendor/\n",
					'pkg/.gitattributes'         => "* text=auto\n",
					'pkg/.github/workflows/ci.y' => 'name: CI',
					'pkg/vendor/lib/.git/HEAD'   => 'ref: refs/heads/main',
				)
			),
			1024
		);
		self::assertTrue( $non_vcs_res['ok'] );

		// Case-insensitive duplicate rejected.
		$dup_res = $this->scan_file(
			$this->create_zip(
				'dup.zip',
				array(
					'pkg/ReadMe.txt' => 'a',
					'pkg/readme.txt' => 'b',
				)
			),
			1024
		);
		self::assertFalse( $dup_res['ok'] );
		self::assertSame( 'path_collision', $dup_res['code'] );
		self::assertSame( 'path_duplicate', $dup_res['detail'] );

		// File used as parent directory rejected (ASCII and UTF-8 case-folded).
		$parent_res = $this->scan_file(
			$this->create_zip(
				'parent.zip',
				array(
					'pkg/sub'          => 'file',
					'pkg/sub/file.php' => 'x',
				)
			),
			1024
		);
		self::assertFalse( $parent_res['ok'] );
		self::assertSame( 'path_collision', $parent_res['code'] );
		self::assertSame( 'file_parent_collision', $parent_res['detail'] );

		$utf8_parent_res = $this->scan_file(
			$this->create_zip(
				'utf8-parent.zip',
				array(
					'pkg/É'   => 'file',
					'pkg/é/f' => 'x',
				)
			),
			1024,
			null,
			true
		);
		self::assertFalse( $utf8_parent_res['ok'] );
		self::assertSame( 'path_collision', $utf8_parent_res['code'] );
		self::assertSame( 'file_parent_collision', $utf8_parent_res['detail'] );

		// Multiple roots rejected.
		$multi_res = $this->scan_file(
			$this->create_zip(
				'multi.zip',
				array(
					'a/one.php' => '1',
					'b/two.php' => '2',
				)
			),
			1024
		);
		self::assertFalse( $multi_res['ok'] );
		self::assertSame( 'archive_root', $multi_res['code'] );
		self::assertSame( 'archive_root_multiple', $multi_res['detail'] );

		// Loose top-level file rejected by default, admitted with allow_loose_root_file: true.
		$loose_zip = $this->create_zip( 'loose.zip', array( 'single.php' => '<?php' ) );
		$loose_no  = $this->scan_file( $loose_zip, 1024, null, false, false );
		self::assertFalse( $loose_no['ok'] );
		self::assertSame( 'archive_root', $loose_no['code'] );
		self::assertSame( 'archive_root_loose_file', $loose_no['detail'] );
		$loose_yes = $this->scan_file( $loose_zip, 1024, null, false, true );
		self::assertTrue( $loose_yes['ok'] );

		// Symlink entry rejected as entry_type_special.
		$sym_path = $this->dir . '/symlink.zip';
		$sym_zip  = new ZipArchive();
		self::assertTrue( true === $sym_zip->open( $sym_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$sym_zip->addFromString( 'pkg/link', '/etc/passwd' );
		$sym_zip->setExternalAttributesName( 'pkg/link', ZipArchive::OPSYS_UNIX, 0120777 << 16 );
		$sym_zip->close();
		$sym_res = $this->scan_file( $sym_path, 1024 );
		self::assertFalse( $sym_res['ok'] );
		self::assertSame( 'entry_type', $sym_res['code'] );
		self::assertSame( 'entry_type_special', $sym_res['detail'] );

		// Directory with non-zero payload rejected as entry_directory_payload.
		$dir_payload = $this->dir . '/dir-payload.zip';
		$dp_zip      = new ZipArchive();
		self::assertTrue( true === $dp_zip->open( $dir_payload, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$dp_zip->addFromString( 'pkg/sub/', 'unexpected' );
		$dp_zip->setExternalAttributesName( 'pkg/sub/', ZipArchive::OPSYS_UNIX, 0040755 << 16 );
		$dp_zip->close();
		$dp_res = $this->scan_file( $dir_payload, 1024 );
		self::assertFalse( $dp_res['ok'] );
		self::assertSame( 'entry_size', $dp_res['code'] );
		self::assertSame( 'entry_directory_payload', $dp_res['detail'] );

		// High compression ratio bomb rejected before decompression.
		$bomb_res = $this->scan_file( $this->create_zip( 'bomb.zip', array( 'pkg/dense.txt' => str_repeat( 'A', 131072 ) ) ), 1024 * 1024 );
		self::assertFalse( $bomb_res['ok'] );
		self::assertSame( 'expanded_limit', $bomb_res['code'] );
		self::assertSame( 'entry_compression_ratio', $bomb_res['detail'] );

		// DOS/Win32 (origin_os 0) reparse-point entry rejected as entry_type_special.
		$dos_rep_path = $this->dir . '/dos-reparse.zip';
		$dos_rep_zip  = new ZipArchive();
		self::assertTrue( true === $dos_rep_zip->open( $dos_rep_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$dos_rep_zip->addFromString( 'pkg/junction', 'target' );
		$dos_rep_zip->setExternalAttributesName( 'pkg/junction', ZipArchive::OPSYS_DOS, 0x0420 );
		$dos_rep_zip->close();
		$dos_rep_res = $this->scan_file( $dos_rep_path, 1024 );
		self::assertFalse( $dos_rep_res['ok'] );
		self::assertSame( 'entry_type', $dos_rep_res['code'] );
		self::assertSame( 'entry_type_special', $dos_rep_res['detail'] );

		// Single-entry uncompressed ceiling rejected before aggregate budget under expanded_limit / entry_size_limit.
		$entry_cap_path = $this->create_zip( 'entry-cap.zip', array( 'pkg/blob.bin' => str_repeat( 'b', 200 ) ) );
		$entry_cap_zip  = ZipArchiveInspector::open_checked( $entry_cap_path );
		self::assertInstanceOf( ZipArchive::class, $entry_cap_zip );
		try {
			$entry_cap_res = ZipArchiveInspector::scan_inventory( $entry_cap_zip, 4096, null, false, false, 100 );
			self::assertFalse( $entry_cap_res['ok'] );
			self::assertSame( 'expanded_limit', $entry_cap_res['code'] );
			self::assertSame( 'entry_size_limit', $entry_cap_res['detail'] );
			$entry_exact_res = ZipArchiveInspector::scan_inventory( $entry_cap_zip, 4096, null, false, false, 200 );
			self::assertTrue( $entry_exact_res['ok'] );
		} finally {
			$entry_cap_zip->close();
		}

		// Aggregate expanded-size cap rejected before decompression (both single-entry and cumulative across entries).
		$cap_res = $this->scan_file( $this->create_zip( 'cap.zip', array( 'pkg/a.txt' => str_repeat( 'x', 200 ) ) ), 100 );
		self::assertFalse( $cap_res['ok'] );
		self::assertSame( 'expanded_limit', $cap_res['code'] );
		self::assertSame( 'archive_expanded_limit', $cap_res['detail'] );

		$cum_res = $this->scan_file(
			$this->create_zip(
				'cumulative.zip',
				array(
					'pkg/a.txt' => str_repeat( 'a', 60 ),
					'pkg/b.txt' => str_repeat( 'b', 60 ),
				)
			),
			100
		);
		self::assertFalse( $cum_res['ok'] );
		self::assertSame( 'expanded_limit', $cum_res['code'] );
		self::assertSame( 'archive_expanded_limit', $cum_res['detail'] );

		// Entry count limit (> 10,000 entries) fails closed as archive_entry_limit.
		$many_path = $this->dir . '/many.zip';
		$many_zip  = new ZipArchive();
		self::assertTrue( true === $many_zip->open( $many_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		for ( $i = 0; $i < 10001; ++$i ) {
			$many_zip->addFromString( 'pkg/f' . $i, '' );
		}
		$many_zip->close();
		$many_res = $this->scan_file( $many_path, 1024 * 1024 );
		self::assertFalse( $many_res['ok'] );
		self::assertSame( 'archive_entry_limit', $many_res['code'] );
		self::assertSame( 'archive_entry_limit', $many_res['detail'] );

		// Encrypted entry fails closed under entry_encrypted.
		$enc_path = $this->dir . '/encrypted.zip';
		$enc_zip  = new ZipArchive();
		self::assertTrue( true === $enc_zip->open( $enc_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$enc_zip->addFromString( 'pkg/secret.txt', 'classified' );
		$enc_method = ZipArchive::isEncryptionMethodSupported( ZipArchive::EM_AES_256 ) ? ZipArchive::EM_AES_256 : ZipArchive::EM_TRAD_PKWARE;
		self::assertTrue( $enc_zip->setEncryptionName( 'pkg/secret.txt', $enc_method, 'passphrase' ) );
		$enc_zip->close();
		$enc_res = $this->scan_file( $enc_path, 1024 * 1024 );
		self::assertFalse( $enc_res['ok'] );
		self::assertSame( 'entry_encrypted', $enc_res['code'] );
		self::assertSame( 'entry_encrypted', $enc_res['detail'] );
	}

	public function test_stream_entry_verifies_exact_size_crc_prefix_capture_and_corruption(): void {
		$header = "<?php\n/*\nPlugin Name: Demo\nVersion: 2.0.0\n*/\n" . str_repeat( 'x', 500 );
		$path   = $this->create_zip(
			'stream.zip',
			array(
				'pkg/'        => null,
				'pkg/pkg.php' => $header,
			)
		);
		$zip    = ZipArchiveInspector::open_checked( $path );
		self::assertInstanceOf( ZipArchive::class, $zip );
		$scan = ZipArchiveInspector::scan_inventory( $zip, 1024 * 1024 );
		self::assertTrue( $scan['ok'] );

		// Empty directory passes CRC-32 check.
		$dir_stream = ZipArchiveInspector::stream_entry( $zip, $scan['entries'][0]['index'], 0, $scan['entries'][0]['crc'], 1024 );
		self::assertTrue( $dir_stream['ok'] );
		self::assertSame( 0, $dir_stream['size'] );
		self::assertSame( '', $dir_stream['prefix'] );

		// File entry captures bounded prefix and verifies exact size and CRC-32.
		$file_stream = ZipArchiveInspector::stream_entry( $zip, $scan['entries'][1]['index'], $scan['entries'][1]['size'], $scan['entries'][1]['crc'], 1024 * 1024, 32 );
		self::assertTrue( $file_stream['ok'] );
		self::assertSame( strlen( $header ), $file_stream['size'] );
		self::assertSame( substr( $header, 0, 32 ), $file_stream['prefix'] );

		// Wrong CRC fails closed as archive_corrupt.
		$bad_crc = ZipArchiveInspector::stream_entry( $zip, $scan['entries'][1]['index'], $scan['entries'][1]['size'], $scan['entries'][1]['crc'] ^ 1 );
		self::assertFalse( $bad_crc['ok'] );
		self::assertSame( 'archive_corrupt', $bad_crc['reason'] );

		// Expected size over maximum_bytes fails closed as archive_expanded_limit.
		$over_max = ZipArchiveInspector::stream_entry( $zip, $scan['entries'][1]['index'], $scan['entries'][1]['size'], $scan['entries'][1]['crc'], 10 );
		self::assertFalse( $over_max['ok'] );
		self::assertSame( 'archive_expanded_limit', $over_max['reason'] );

		// Lying declared size (smaller than actual bytes) stops immediately with archive_corrupt before hitting maximum_bytes.
		$short_claim = ZipArchiveInspector::stream_entry( $zip, $scan['entries'][1]['index'], 0, null, 100 );
		self::assertFalse( $short_claim['ok'] );
		self::assertSame( 'archive_corrupt', $short_claim['reason'] );

		// Short stream (actual bytes fewer than declared expected_size, without CRC) fails closed as archive_corrupt.
		$truncated_claim = ZipArchiveInspector::stream_entry( $zip, $scan['entries'][1]['index'], $scan['entries'][1]['size'] + 1, null, 1024 * 1024 );
		self::assertFalse( $truncated_claim['ok'] );
		self::assertSame( 'archive_corrupt', $truncated_claim['reason'] );

		// Corrupt entry stream (patched local + central CRC to pass CHECKCONS while failing actual inflate CRC).
		$zip->close();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Patch matching local/central CRC to test stream CRC failure.
		$raw     = (string) file_get_contents( $path );
		$central = strrpos( $raw, "PK\x01\x02" );
		self::assertIsInt( $central );
		$local = unpack( 'Voffset', substr( $raw, $central + 42, 4 ) );
		self::assertIsArray( $local );
		$orig_crc = unpack( 'Vcrc', substr( $raw, $central + 16, 4 ) );
		self::assertIsArray( $orig_crc );
		$flipped = pack( 'V', ( (int) $orig_crc['crc'] ) ^ 0x1 );
		$raw     = substr_replace( $raw, $flipped, $central + 16, 4 );
		$raw     = substr_replace( $raw, $flipped, ( (int) $local['offset'] ) + 14, 4 );
		$corrupt = $this->dir . '/corrupt-crc.zip';
		TempFixtureHelper::write_file( $corrupt, $raw );
		$corrupt_zip = ZipArchiveInspector::open_checked( $corrupt );
		self::assertInstanceOf( ZipArchive::class, $corrupt_zip );
		$corrupt_scan = ZipArchiveInspector::scan_inventory( $corrupt_zip, 1024 * 1024 );
		self::assertTrue( $corrupt_scan['ok'] );
		$corrupt_stream = ZipArchiveInspector::stream_entry( $corrupt_zip, $corrupt_scan['entries'][1]['index'], $corrupt_scan['entries'][1]['size'], $corrupt_scan['entries'][1]['crc'] );
		$corrupt_zip->close();
		self::assertFalse( $corrupt_stream['ok'] );
		self::assertSame( 'archive_corrupt', $corrupt_stream['reason'] );
	}

	public function test_invalid_caller_bounds_throw_invalid_argument_exception(): void {
		$path = $this->create_zip( 'bounds.zip', array( 'pkg/a.txt' => 'ok' ) );
		$zip  = ZipArchiveInspector::open_checked( $path );
		self::assertInstanceOf( ZipArchive::class, $zip );
		try {
			foreach ( array(
				static fn () => ZipArchiveInspector::scan_inventory( $zip, 0 ),
				static fn () => ZipArchiveInspector::scan_inventory( $zip, 100, '' ),
				static fn () => ZipArchiveInspector::scan_inventory( $zip, 100, null, false, false, 0 ),
				static fn () => ZipArchiveInspector::stream_entry( $zip, -1, 0 ),
				static fn () => ZipArchiveInspector::stream_entry( $zip, 0, -1 ),
				static fn () => ZipArchiveInspector::stream_entry( $zip, 0, 0, null, -1 ),
				static fn () => ZipArchiveInspector::stream_entry( $zip, 0, 0, null, 10, -1 ),
			) as $case ) {
				try {
					$case();
					self::fail( 'Expected InvalidArgumentException.' );
				} catch ( InvalidArgumentException ) {
					$this->addToAssertionCount( 1 );
				}
			}
		} finally {
			$zip->close();
		}
	}

	/** @return array{ok:true,root:string,expanded:int,entries:non-empty-list<array{index:int,name:string,path:string,directory:bool,size:int,compressed_size:int,crc:int}>}|array{ok:false,code:string,detail:string} */
	private function scan_file(
		string $path,
		int $max_bytes,
		?string $expected_root = null,
		bool $allow_utf8 = false,
		bool $allow_loose_root_file = false
	): array {
		$zip = ZipArchiveInspector::open_checked( $path );
		self::assertInstanceOf( ZipArchive::class, $zip );
		try {
			return ZipArchiveInspector::scan_inventory( $zip, $max_bytes, $expected_root, $allow_utf8, $allow_loose_root_file );
		} finally {
			$zip->close();
		}
	}

	/** @param array<string,?string> $entries */
	private function create_zip( string $filename, array $entries ): string {
		$path = $this->dir . '/' . $filename;
		$zip  = new ZipArchive();
		self::assertTrue( true === $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		foreach ( $entries as $name => $content ) {
			if ( null === $content ) {
				$zip->addEmptyDir( rtrim( $name, '/' ) );
			} else {
				$zip->addFromString( $name, $content );
			}
		}
		$zip->close();
		return $path;
	}
}
