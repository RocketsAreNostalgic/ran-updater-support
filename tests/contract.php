<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Test fixture variables model isolated CLI or WordPress state; declaration prefixes remain checked.

/**
 * Dependency-free CLI contract suite for archive safety, repository paths, and closed reason vocabularies.
 *
 * @package RAN\UpdaterSupport\V1\Tests
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/src/ArchiveSafety.php';
require_once dirname( __DIR__ ) . '/src/InvalidRepositoryPathException.php';
require_once dirname( __DIR__ ) . '/src/RepositoryRelativePath.php';
require_once dirname( __DIR__ ) . '/src/TargetWorkingCopy.php';
require_once dirname( __DIR__ ) . '/src/TemporaryArchiveException.php';
require_once dirname( __DIR__ ) . '/src/ZipArchiveInspector.php';

use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\InvalidRepositoryPathException;
use RAN\UpdaterSupport\V1\RepositoryRelativePath;
use RAN\UpdaterSupport\V1\TargetWorkingCopy;
use RAN\UpdaterSupport\V1\TemporaryArchiveException;
use RAN\UpdaterSupport\V1\ZipArchiveInspector;

$fail = static function ( string $message ): never {
	// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- dependency-free CLI contract failure only.
	throw new RuntimeException( $message );
};

$fixture = require __DIR__ . '/fixtures/archive-safety.php';
foreach ( $fixture['paths'] as $name => [ $input, $expected ] ) {
	if ( ArchiveSafety::normalize_path( $input ) !== $expected ) {
		$fail( "path fixture failed: {$name}" );
	}
}
foreach ( $fixture['metadata'] as $name => [ $origin, $attributes, $directory, $expected ] ) {
	if ( ArchiveSafety::entry_type_reason( origin_os: $origin, attributes: $attributes, directory: $directory ) !== $expected ) {
		$fail( "metadata fixture failed: {$name}" );
	}
}
foreach ( $fixture['collisions'] as $name => [ $entries, $expected ] ) {
	if ( ArchiveSafety::collision_failure( $entries ) !== $expected ) {
		$fail( "collision fixture failed: {$name}" );
	}
}
$seen_size_failures = array();
foreach ( $fixture['sizes'] as $name => [ $uncompressed, $compressed, $directory, $ratio, $floor, $expected ] ) {
	$actual = ArchiveSafety::entry_size_failure(
		uncompressed_size: $uncompressed,
		compressed_size: $compressed,
		directory: $directory,
		max_compression_ratio: $ratio,
		min_ratio_bytes: $floor
	);
	if ( $actual !== $expected ) {
		$fail( "size fixture failed: {$name}" );
	}
	if ( null !== $actual ) {
		$seen_size_failures[ $actual ] = true;
	}
}
foreach ( ArchiveSafety::ENTRY_SIZE_FAILURES as $size_failure ) {
	if ( ! isset( $seen_size_failures[ $size_failure ] ) ) {
		$fail( "size failure vocabulary case untested: {$size_failure}" );
	}
}
foreach ( array( array( 0, 131072 ), array( 100, -1 ) ) as [ $invalid_ratio, $invalid_floor ] ) {
	try {
		ArchiveSafety::entry_size_failure( 10, 10, false, $invalid_ratio, $invalid_floor );
	} catch ( InvalidArgumentException ) {
		continue;
	}

	$fail( 'invalid entry_size_failure caller bounds were accepted' );
}
if ( 'archive_empty' !== ArchiveSafety::entry_count_failure( 0 ) || 'archive_entry_limit' !== ArchiveSafety::entry_count_failure( ArchiveSafety::MAX_ENTRIES + 1 ) ) {
	$fail( 'entry_count_failure must distinguish empty and over-limit archives' );
}

$repository_paths = require __DIR__ . '/fixtures/repository-relative-path.php';
foreach ( $repository_paths['valid'] as $name => [ $input, $expected ] ) {
	if ( RepositoryRelativePath::normalize( $input ) !== $expected ) {
		$fail( "repository-relative path fixture failed: {$name}" );
	}
}
foreach ( $repository_paths['invalid'] as $name => $input ) {
	try {
		RepositoryRelativePath::normalize( $input );
	} catch ( InvalidArgumentException ) {
		continue;
	}

	$fail( "unsafe repository-relative path fixture was accepted: {$name}" );
}

$reasons = require __DIR__ . '/fixtures/path-reasons.php';

// Archive path reasons: each fixture yields exactly its reason and every reason is exercised.
foreach ( $reasons['archive_paths'] as $reason => $archive_names ) {
	foreach ( $archive_names as $name ) {
		if ( ArchiveSafety::path_failure( $name, allow_utf8: true ) !== $reason || null !== ArchiveSafety::normalize_path( $name, allow_utf8: true ) ) {
			$fail( "path reason fixture failed: {$reason}" );
		}
	}
}
if ( array_keys( $reasons['archive_paths'] ) !== ArchiveSafety::PATH_FAILURES ) {
	$fail( 'path reason vocabulary and fixtures differ' );
}

$archive_bytes = static function ( int $length ): string {
	$parts = array();
	while ( $length > 255 ) {
		$parts[] = str_repeat( 'a', 255 );
		$length -= 256;
	}
	$parts[] = str_repeat( 'a', max( $length, 0 ) );
	return implode( '/', $parts );
};

// Whole-name and per-component reason precedence for ArchiveSafety::path_failure().
$archive_precedence = array(
	array( '', 'path_empty' ),
	array( '/' . $archive_bytes( 4096 ) . "\x00", 'path_too_long' ),
	array( "/plugin/\x00/../con", 'path_absolute' ),
	array( "plugin/\x00\xff/../con", 'path_control_character' ),
	array( "plugin/\xff\n/../con", 'path_control_character' ),
	array( "plugin/\u{202E}/../con", 'path_control_character' ),
	array( "plugin/\xff/../con", 'path_unsafe_character' ),
	array( 'plugin\\../con', 'path_unsafe_character' ),
	array( 'plugin//../con', 'path_empty_component' ),
	array( 'plugin/../con', 'path_dot_segment' ),
	array( 'plugin/' . str_repeat( 'a', 255 ) . '.', 'component_too_long' ),
	array( 'plugin/con.', 'component_trailing_dot_or_space' ),
	array( '.git/con', 'component_reserved_name' ),
	array( 'plugin/.git/HEAD', 'path_root_vcs_marker' ),
);
foreach ( $archive_precedence as [ $candidate, $expected_reason ] ) {
	foreach ( array( false, true ) as $allow_utf8 ) {
		if ( ArchiveSafety::path_failure( $candidate, $allow_utf8 ) !== $expected_reason ) {
			$fail( "archive path precedence failed for reason: {$expected_reason}" );
		}
	}
}

// Compact property invariants across fixtures, byte-length boundaries, and pairwise adversarial tokens.
$tokens        = array( '', 'a', '/', '//', '.', '..', 'a.', 'a ', 'con', 'CON.txt', 'COM¹.png', 'lpt10', '.git', 'a\\b', 'a:b', "\x00", "\n", "\x7f", "\xc3\xa9", "\u{202E}", "\xff", str_repeat( 'a', 255 ), str_repeat( 'a', 256 ) );
$archive_names = array_merge( array_column( $fixture['paths'], 0 ), ...array_values( $reasons['archive_paths'] ) );
foreach ( $tokens as $one ) {
	$archive_names[] = $one;
	foreach ( $tokens as $two ) {
		$archive_names[] = $one . $two;
		$archive_names[] = $one . '/' . $two;
		$archive_names[] = $one . '/' . $two . '/';
	}
}
foreach ( array( 4095, 4096, 4097 ) as $length ) {
	$archive_names[] = $archive_bytes( $length );
	$archive_names[] = $archive_bytes( $length - 1 ) . '/';
	$archive_names[] = '/' . $archive_bytes( $length - 1 );
}

$seen_reasons = array();
foreach ( $archive_names as $name ) {
	$default      = ArchiveSafety::normalize_path( $name );
	$utf8         = ArchiveSafety::normalize_path( $name, allow_utf8: true );
	$reason       = ArchiveSafety::path_failure( $name );
	$utf8_reason  = ArchiveSafety::path_failure( $name, allow_utf8: true );
	$inspected    = ArchiveSafety::inspect_path( $name );
	$utf8_inspect = ArchiveSafety::inspect_path( $name, allow_utf8: true );

	if ( ( null === $reason ) !== ( null !== $default ) || ( null === $utf8_reason ) !== ( null !== $utf8 ) ) {
		$fail( 'path_failure disagrees with normalize_path' );
	}
	if ( $inspected['entry'] !== $default || $inspected['failure'] !== $reason || $utf8_inspect['entry'] !== $utf8 || $utf8_inspect['failure'] !== $utf8_reason ) {
		$fail( 'inspect_path disagrees with normalize_path or path_failure' );
	}
	$has_non_ascii = 1 === preg_match( '/[^\x00-\x7f]/', $name );
	if ( ! $has_non_ascii && ( $default !== $utf8 || $reason !== $utf8_reason ) ) {
		$fail( 'ASCII archive path behavior differs between default and allow_utf8 modes' );
	}
	if ( $has_non_ascii && null !== $default ) {
		$fail( 'default normalize_path admitted a non-ASCII archive path' );
	}
	foreach ( array( array( false, $default, $reason ), array( true, $utf8, $utf8_reason ) ) as [ $allow_utf8, $entry, $mode_reason ] ) {
		if ( null !== $mode_reason ) {
			if ( ! in_array( $mode_reason, ArchiveSafety::PATH_FAILURES, true ) ) {
				$fail( 'path_failure returned a value outside the closed vocabulary' );
			}
			$seen_reasons[ $mode_reason ] = true;
			continue;
		}
		$expected_dir  = str_ends_with( $name, '/' );
		$expected_path = $expected_dir ? substr( $name, 0, -1 ) : $name;
		if (
			null === $entry || $entry['directory'] !== $expected_dir || $entry['path'] !== $expected_path
			|| '' === $entry['path'] || strlen( $name ) > ArchiveSafety::MAX_PATH_BYTES
			|| str_starts_with( $name, '/' ) || str_contains( $entry['path'], '//' )
			|| 0 !== preg_match( '/[\x00-\x1f\x7f\\\\:<>"|?*]/', $name )
			|| 0 !== preg_match( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $name )
		) {
			$fail( 'admitted archive path violated whole-path invariants' );
		}
		$parts = explode( '/', $entry['path'] );
		foreach ( $parts as $segment ) {
			if ( null !== ArchiveSafety::component_failure( $segment ) ) {
				$fail( 'admitted archive path contained an invalid component' );
			}
		}
		if ( ArchiveSafety::is_vcs_marker( $parts[0] ) || ( isset( $parts[1] ) && ArchiveSafety::is_vcs_marker( $parts[1] ) ) ) {
			$fail( 'admitted archive path contained a root VCS marker' );
		}
		if ( ArchiveSafety::normalize_path( $entry['path'] . ( $entry['directory'] ? '/' : '' ), $allow_utf8 ) !== $entry ) {
			$fail( 'admitted archive path is not idempotent under normalize_path' );
		}
	}
}
if ( count( $seen_reasons ) !== count( ArchiveSafety::PATH_FAILURES ) ) {
	$fail( 'archive path property sweep missed a PATH_FAILURES reason' );
}

// Entry type reasons: fixtures and closed vocabulary.
foreach ( $reasons['entry_types'] as $reason => $cases ) {
	foreach ( $cases as [ $origin, $attributes, $directory ] ) {
		if ( ArchiveSafety::entry_type_reason( $origin, $attributes, $directory ) !== $reason ) {
			$fail( "entry type reason fixture failed: {$reason}" );
		}
	}
}
if ( array_keys( $reasons['entry_types'] ) !== ArchiveSafety::ENTRY_TYPE_REASONS ) {
	$fail( 'entry type reason vocabulary and fixtures differ' );
}

// Exhaustive entry_type_reason equivalence grid across UNIX, macOS, DOS, NTFS, and unknown origins.
$expected_entry_type_reason = static function ( ?int $origin_os, ?int $attributes, bool $directory ): ?string {
	if ( null === $origin_os || null === $attributes ) {
		return 'entry_metadata_unavailable';
	}
	if ( 3 === $origin_os || 19 === $origin_os ) {
		$type = ( $attributes >> 16 ) & 0170000;
		if ( ! in_array( $type, array( 0, 0040000, 0100000 ), true ) ) {
			return 'entry_type_special';
		}
		return 0 === $type || ( 0040000 === $type ) === $directory ? null : 'entry_type_mismatch';
	}
	if ( 0 !== $origin_os && 10 !== $origin_os ) {
		return 'entry_origin_unsupported';
	}
	$flags = $attributes & 0xff;
	if ( 0 !== ( $flags & 0x08 ) ) {
		return 'entry_volume_label';
	}
	if ( 10 === $origin_os && 0 !== ( $attributes & ( 0x0040 | 0x0400 ) ) ) {
		return 'entry_type_special';
	}
	return 0 === $flags || ( 0 !== ( $flags & 0x10 ) ) === $directory ? null : 'entry_type_mismatch';
};
$attribute_values           = array( null, 0, 1, 0x08, 0x10, 0x18, 0x20, 0x0040, 0x0080, 0xff, 0x100, 0x1ff, 0x0400, 0x0410, 0x0420, 0x2010, 0x2020, -1 );
foreach ( array( 0, 0010000, 0020000, 0040000, 0060000, 0100000, 0120000, 0140000, 0170000 ) as $mode_bits ) {
	foreach ( array( 0, 0x10, 0x08, 0xff ) as $low ) {
		$attribute_values[] = ( $mode_bits << 16 ) | $low;
	}
}
$seen_entry_reasons = array();
foreach ( array( null, -1, 0, 1, 2, 3, 4, 7, 10, 14, 19, 255, 256 ) as $origin ) {
	foreach ( $attribute_values as $attributes ) {
		foreach ( array( false, true ) as $directory ) {
			$expected_reason = $expected_entry_type_reason( $origin, $attributes, $directory );
			$reason          = ArchiveSafety::entry_type_reason( $origin, $attributes, $directory );
			if ( null !== $reason ) {
				if ( ! in_array( $reason, ArchiveSafety::ENTRY_TYPE_REASONS, true ) ) {
					$fail( 'entry_type_reason returned a value outside the closed vocabulary' );
				}
				$seen_entry_reasons[ $reason ] = true;
			}
			if ( 19 === $origin && ArchiveSafety::entry_type_reason( 3, $attributes, $directory ) !== $reason ) {
				$fail( 'macOS origin_os 19 must match UNIX entry type rules' );
			}
			if ( $reason !== $expected_reason ) {
				$fail( 'entry_type_reason differs from the expected rule' );
			}
		}
	}
}
if ( count( $seen_entry_reasons ) !== count( ArchiveSafety::ENTRY_TYPE_REASONS ) ) {
	$fail( 'entry type grid misses a reason' );
}

// Repository path reasons: fixtures and closed vocabulary.
foreach ( $reasons['repository_paths'] as $reason => $inputs ) {
	foreach ( $inputs as $input ) {
		try {
			RepositoryRelativePath::normalize( $input );
		} catch ( InvalidRepositoryPathException $error ) {
			if ( $error->reason() !== $reason ) {
				$fail( "repository path reason fixture failed: {$reason}" );
			}
			continue;
		}
		$fail( "repository path reason fixture was accepted: {$reason}" );
	}
}
if ( array_keys( $reasons['repository_paths'] ) !== InvalidRepositoryPathException::REASONS ) {
	$fail( 'repository path reason vocabulary and fixtures differ' );
}

// Reason precedence for RepositoryRelativePath::normalize().
$repository_precedence = array(
	array( $archive_bytes( 4097 ) . "\x00", 'path_too_long' ),
	array( "/packages/\x00\\C:", 'path_control_character' ),
	array( "packages/\u{202E}/..", 'path_control_character' ),
	array( "packages/\xff/..", 'path_unsafe_character' ),
	array( '   ', 'path_empty' ),
	array( '/packages\\C:', 'path_absolute' ),
	array( 'C:\\packages', 'path_backslash' ),
	array( 'C:/packages/..', 'path_drive_letter' ),
	array( 'packages//..', 'path_empty_component' ),
	array( 'packages/../con', 'path_dot_segment' ),
	array( 'packages/' . str_repeat( 'a', 255 ) . '.', 'component_too_long' ),
	array( 'packages/con.', 'component_trailing_dot_or_space' ),
	array( 'packages/con.txt:x', 'component_reserved_name' ),
	array( 'packages/%2f:x', 'path_encoded_traversal' ),
	array( 'C%3A/packages%00', 'path_encoded_drive_letter' ),
	array( 'packages/a%00:b', 'path_encoded_control_character' ),
	array( 'packages/%' . str_repeat( '25', 8 ) . '41:b', 'path_decode_limit' ),
	array( 'packages/a:b', 'path_unsafe_character' ),
);
foreach ( $repository_precedence as [ $candidate, $expected_reason ] ) {
	try {
		RepositoryRelativePath::normalize( $candidate );
		$fail( "repository path precedence accepted invalid input: {$expected_reason}" );
	} catch ( InvalidRepositoryPathException $error ) {
		if ( $error->reason() !== $expected_reason ) {
			$fail( "repository path precedence failed: expected {$expected_reason}, got {$error->reason()}" );
		}
	}
}

// Compact property invariants for RepositoryRelativePath::normalize() across fixtures, boundaries, and adversarial tokens.
$repository_tokens = array( '', ' ', 'a', '/', '.', '..', '%2e', '%252e', '%2f', '%5c', '%00', '%41', 'C:', 'c%3A', '\\', 'con.txt', 'a:b', "\u{202E}", "\0", "\xc3\xa9", "\xff", '%' . str_repeat( '25', 7 ) . '41', '%' . str_repeat( '25', 8 ) . '41' );
$repository_inputs = array_merge( array_column( $repository_paths['valid'], 0 ), array_values( $repository_paths['invalid'] ), ...array_values( $reasons['repository_paths'] ) );
foreach ( $repository_tokens as $one ) {
	$repository_inputs[] = $one;
	foreach ( $repository_tokens as $two ) {
		$repository_inputs[] = $one . $two;
		$repository_inputs[] = $one . '/' . $two;
	}
}
foreach ( array( 255, 256 ) as $length ) {
	$repository_inputs[] = str_repeat( 'a', $length );
	$repository_inputs[] = 'packages/' . str_repeat( 'a', $length );
	$repository_inputs[] = 'packages/' . str_repeat( 'a', $length ) . '/';
}
foreach ( array( 4095, 4096, 4097 ) as $length ) {
	$repository_inputs[] = $archive_bytes( $length );
	$repository_inputs[] = $archive_bytes( $length - 1 ) . '/';
	$repository_inputs[] = ' ' . $archive_bytes( $length - 2 ) . ' ';
}

$seen_repository_reasons = array();
foreach ( $repository_inputs as $input ) {
	$caught_reason = null;
	try {
		$current = RepositoryRelativePath::normalize( $input );
	} catch ( InvalidArgumentException $error ) {
		$current = null;
		if ( ! $error instanceof InvalidRepositoryPathException || 'The repository-relative path is invalid.' !== $error->getMessage() || ! in_array( $error->reason(), InvalidRepositoryPathException::REASONS, true ) ) {
			$fail( 'repository path rejection is not a fixed-message closed-reason exception' );
		}
		$caught_reason                             = $error->reason();
		$seen_repository_reasons[ $caught_reason ] = true;
	}
	if ( strlen( $input ) > RepositoryRelativePath::MAX_PATH_BYTES ) {
		if ( null !== $current || 'path_too_long' !== $caught_reason ) {
			$fail( 'RepositoryRelativePath failed to reject an oversized path with path_too_long' );
		}
		continue;
	}
	if ( null === $current ) {
		continue;
	}
	if (
		'' === $current || strlen( $current ) > RepositoryRelativePath::MAX_PATH_BYTES
		|| trim( $current ) !== $current || str_starts_with( $current, '/' ) || str_ends_with( $current, '/' )
		|| str_contains( $current, '\\' ) || str_contains( $current, '//' )
		|| 0 !== preg_match( '/^[A-Za-z]:/', $current )
		|| 0 !== preg_match( '/[\x00-\x1F\x7F:<>"|?*]/', $current )
		|| 0 !== preg_match( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $current )
	) {
		$fail( 'admitted repository path violated whole-path invariants' );
	}
	foreach ( explode( '/', $current ) as $index => $segment ) {
		if ( null !== ArchiveSafety::component_failure( $segment ) ) {
			$fail( 'admitted repository path contained an invalid component' );
		}
		$decoded = rawurldecode( $segment );
		if ( $decoded !== $segment && ( '.' === $decoded || '..' === $decoded || str_contains( $decoded, '/' ) || str_contains( $decoded, '\\' ) || ( 0 === $index && 0 !== preg_match( '/^[A-Za-z]:/', $decoded ) ) || 0 !== preg_match( '/[\x00-\x1F\x7F]/', $decoded ) || 0 !== preg_match( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $decoded ) ) ) {
			$fail( 'admitted repository path decoded to an unsafe segment' );
		}
	}
	if ( RepositoryRelativePath::normalize( $current ) !== $current ) {
		$fail( 'admitted repository path is not idempotent under normalize' );
	}
}
if ( count( $seen_repository_reasons ) !== count( InvalidRepositoryPathException::REASONS ) ) {
	$fail( 'repository path property sweep missed a reason: ' . implode( ',', array_diff( InvalidRepositoryPathException::REASONS, array_keys( $seen_repository_reasons ) ) ) );
}

foreach ( array( 'free text with /secret/path', '', 'PATH_EMPTY', "path_empty\n" ) as $unknown_reason ) {
	try {
		new InvalidRepositoryPathException( $unknown_reason );
		$fail( 'an unknown reason was accepted by the exception constructor' );
	} catch ( InvalidArgumentException $error ) {
		if ( $error instanceof InvalidRepositoryPathException || str_contains( $error->getMessage(), 'secret' ) ) {
			$fail( 'an unknown reason produced the wrong exception or echoed its text' );
		}
	}
}

// Screening: no input text, credential, URL, digest or local path reaches the message or reason.
$sensitive_inputs = array(
	'https://user:s3cr3tT0ken@example.com/../x',
	'/Users/someone/Local Sites/site/wp-config.php',
	'packages/ghp_0123456789abcdefghijklmnopqrstuvwxyz\\x',
	'C:\\Users\\someone\\.ssh\\id_rsa',
	'sha256:' . str_repeat( 'ab', 32 ),
	"packages/token=abc123\0",
);
foreach ( $sensitive_inputs as $input ) {
	try {
		RepositoryRelativePath::normalize( $input );
	} catch ( InvalidArgumentException $error ) {
		$text = $error->getMessage() . '|' . ( $error instanceof InvalidRepositoryPathException ? $error->reason() : '' ) . '|' . $error->getPrevious()?->getMessage();
		foreach ( array( 's3cr3tT0ken', 'ghp_', '/Users', 'someone', 'id_rsa', 'wp-config', 'token=', 'abab', '://' ) as $needle ) {
			if ( str_contains( $text, $needle ) ) {
				$fail( 'repository path exception exposes input text' );
			}
		}
	}
	$archive_reason = ArchiveSafety::path_failure( $input );
	if ( null !== $archive_reason && ! in_array( $archive_reason, ArchiveSafety::PATH_FAILURES, true ) ) {
		$fail( 'archive path reason is outside the closed vocabulary' );
	}
}
foreach (
	array_merge(
		ArchiveSafety::PATH_FAILURES,
		ArchiveSafety::ENTRY_TYPE_REASONS,
		ArchiveSafety::ENTRY_COUNT_FAILURES,
		ArchiveSafety::ENTRY_SIZE_FAILURES,
		ArchiveSafety::ENTRY_POLICY_FAILURES,
		ArchiveSafety::COLLISION_FAILURES,
		ArchiveSafety::COLLISION_KEY_FAILURES,
		InvalidRepositoryPathException::REASONS,
		TargetWorkingCopy::TARGET_REFUSALS,
		TemporaryArchiveException::REASONS,
		ZipArchiveInspector::OPEN_FAILURES,
		ZipArchiveInspector::SCAN_FAILURES,
		ZipArchiveInspector::ROOT_DETAILS,
		ZipArchiveInspector::STREAM_FAILURES
	) as $identifier
) {
	if ( 1 !== preg_match( '/\A[a-z][a-z0-9]*(?:_[a-z][a-z0-9]*)+\z/', $identifier ) ) {
		$fail( 'reason identifier is not a fixed lowercase snake_case word list' );
	}
}

// Subclass compatibility: an existing catch of InvalidArgumentException still works.
$caught = false;
try {
	RepositoryRelativePath::normalize( '../x' );
} catch ( InvalidArgumentException $error ) {
	$caught = 'The repository-relative path is invalid.' === $error->getMessage() && 0 === $error->getCode() && null === $error->getPrevious();
}
if ( ! $caught ) {
	$fail( 'a plain InvalidArgumentException catch no longer receives the fixed message' );
}
