# Archives

**Updater support technical documentation** · Rockets Are Nostalgic

---

This page is for developers validating ZIP archives before extraction or managing temporary archive files during a synchronous operation. It explains how to use `ArchiveSafety`, `ZipArchiveInspector`, and `TemporaryArchive`, what each policy rejects, and what every reason code means.

`ArchiveSafety` evaluates entry metadata without `ext-zip` or filesystem access. `ZipArchiveInspector` builds on `ArchiveSafety` to open local ZIP files with `ZipArchive::CHECKCONS | ZipArchive::RDONLY`, scan the full inventory before decompressing, and stream entries by index with bounded reads and CRC-32 checks. `TemporaryArchive` manages local temporary archives: scoping one file to a synchronous callback, staging and holding an exclusively created file, verifying or fingerprinting a held file, copying exclusively to a new path, and removing only an owned snapshot.

## How do I check a ZIP archive?

If you already have the ZIP file on disk and `ext-zip` is installed, prefer [`ZipArchiveInspector`](#inspecting-a-local-zip-file-with-ziparchiveinspector). To evaluate entry metadata yourself without `ext-zip`, start by checking the entry count and computing the expanded byte budget from your artifact size limit. Then check each entry's path, type metadata, and size policy, subtract its declared size from the remaining budget, and finish with a collision check over all admitted entries.

```php
use RAN\UpdaterSupport\V1\ArchiveSafety;

$maximum_artifact_bytes = 5 * 1024 * 1024; // 5 MiB

// 1. Check the total entry count.
$count_failure = ArchiveSafety::entry_count_failure( 2 ); // null

// 2. Compute the expanded-size budget (4x the artifact limit).
$remaining = ArchiveSafety::maximum_expanded_bytes( $maximum_artifact_bytes ); // 20971520

// 3. Inspect each entry.
$entries = array();
$raw_entries = array(
	array(
		'name'       => 'example/',
		'origin_os'  => 3,
		'attributes' => 0040755 << 16,
		'stat'       => array( 'size' => 0, 'comp_size' => 0, 'encryption_method' => 0 ),
	),
	array(
		'name'       => 'example/assets/icon.svg',
		'origin_os'  => 3,
		'attributes' => 0100644 << 16,
		'stat'       => array( 'size' => 1024, 'comp_size' => 512, 'encryption_method' => 0 ),
	),
);

foreach ( $raw_entries as $raw ) {
	$inspected = ArchiveSafety::inspect_path( $raw['name'] );
	if ( null !== $inspected['failure'] ) {
		throw new RuntimeException( $inspected['failure'] );
	}

	$entry = $inspected['entry'];

	$type_failure = ArchiveSafety::entry_type_reason(
		origin_os: $raw['origin_os'],
		attributes: $raw['attributes'],
		directory: $entry['directory'],
	);
	if ( null !== $type_failure ) {
		throw new RuntimeException( $type_failure );
	}

	$policy_failure = ArchiveSafety::entry_policy_failure(
		$raw['stat'],
		$entry['directory'],
		$remaining,
	);
	if ( null !== $policy_failure ) {
		throw new RuntimeException( $policy_failure );
	}

	$remaining -= $raw['stat']['size'];
	$entries[]  = $entry;
}

// 4. Check for duplicate paths or a file used as a parent folder.
$collision = ArchiveSafety::collision_failure( $entries ); // null
```

**Verify archive consistency and the real stream too.** Always open ZIP archives with `ZipArchive::CHECKCONS | ZipArchive::RDONLY` so archives with mismatched local and central-directory headers fail closed before inspection or extraction. ZIP central-directory headers can also lie about entry sizes: `ArchiveSafety` rejects bad declared metadata before you inflate anything, but your extractor still must enforce byte limits on the actual decompressed stream.

## Checking entry paths

Three methods validate archive entry names. Choose based on what you need back:

| Method | Returns on admission | Returns on rejection | When to use |
| --- | --- | --- | --- |
| `ArchiveSafety::inspect_path( string $name, bool $allow_utf8 = false )` | `['entry' => ['path' => string, 'directory' => bool], 'failure' => null]` | `['entry' => null, 'failure' => string]` | Prefer this when you need both the normalized entry and the reason code in one pass. |
| `ArchiveSafety::path_failure( string $name, bool $allow_utf8 = false )` | `null` | One value from `ArchiveSafety::PATH_FAILURES` | Use when you only need to know whether a name is safe and why it failed. |
| `ArchiveSafety::normalize_path( string $name, bool $allow_utf8 = false )` | `['path' => string, 'directory' => bool]` | `null` | Use when you only need the normalized entry and do not need a reason code. |

All three accept relative paths with at most one optional trailing `/` (which sets `directory` to `true` and is stripped from `path`). There is no separate directory-depth limit; depth is bounded only by the whole-path byte cap.

### ASCII vs. UTF-8 paths

All three methods allow ASCII paths only by default. Pass `allow_utf8: true` only when your extractor also enforces destination-filesystem collision rules (for example, via `collision_failure()` or `collision_key()`). When `allow_utf8: true` is set, valid UTF-8 spellings are preserved unchanged in the normalized entry while collision checks fold case and canonical normalization.

### Path limits and failure codes

Whole-name checks run first, followed by per-component checks from left to right, and finally the root VCS marker check. When more than one rule fails, the first failing rule is returned.

| Constant | Value | Meaning |
| --- | --- | --- |
| `ArchiveSafety::MAX_PATH_BYTES` | `4096` | Maximum raw entry name length in bytes, including any trailing `/`. |
| `ArchiveSafety::MAX_COMPONENT_BYTES` | `255` | Maximum length of any single `/`-separated component in bytes. |

`ArchiveSafety::PATH_FAILURES` lists every code `path_failure()` and `inspect_path()` can return, in check order:

| Reason code | When it is returned |
| --- | --- |
| `path_empty` | The entry name is an empty string. |
| `path_too_long` | The raw entry name exceeds `MAX_PATH_BYTES` (4,096 bytes). |
| `path_absolute` | The entry name starts with `/`. |
| `path_control_character` | The name contains an ASCII control byte (`0x00`–`0x1F`, `0x7F`), or a Unicode control, format, line separator, or paragraph separator (`\p{Cc}`, `\p{Cf}`, `\p{Zl}`, `\p{Zp}`). ASCII control bytes are reported before malformed UTF-8. |
| `path_unsafe_character` | The name contains malformed UTF-8, a non-ASCII byte while `$allow_utf8` is `false`, or any of `\ : < > " \| ? *`. |
| `path_empty_component` | The name contains `//`. |
| `path_dot_segment` | Any component is `.` or `..`. |
| `component_too_long` | Any component exceeds `MAX_COMPONENT_BYTES` (255 bytes). |
| `component_trailing_dot_or_space` | Any component ends with `.` or an ASCII space (`' '`). |
| `component_reserved_name` | Any component matches a Windows reserved device name (`con`, `prn`, `aux`, `nul`, `conin$`, `conout$`, `com0`–`com9`, `lpt0`–`lpt9`, or `com`/`lpt` with Unicode superscript digits `⁰`–`⁹`), with optional spaces before a dot extension (such as `nul .txt`), case-insensitive. |
| `path_root_vcs_marker` | The archive root itself or a direct child of the package root is a VCS marker (`ArchiveSafety::VCS_MARKERS`: `.git`, `.svn`, `.hg`, or `.bzr`, ASCII case-insensitive), such as `plugin/.git` or `plugin/.git/HEAD`. Non-VCS dotfiles (such as `.gitignore` or `.github/`) and nested subdirectory markers remain admitted. Use `ArchiveSafety::is_vcs_marker()` to check a single segment directly. |

The reserved-name and punctuation rules start from [Microsoft's Windows filename rules](https://learn.microsoft.com/en-us/windows/win32/fileio/naming-a-file) and are stricter: they also refuse `com0`, `lpt0`, `conin$`, `conout$`, the other Unicode superscript digits, and spaces before a dot extension. These are archive admission budgets; the installer must still check its actual destination and filesystem limits.

## Checking entry types

ZIP external attributes encode file types differently depending on the writer's origin operating system, as defined in [PKWARE's ZIP APPNOTE](https://pkware.cachefly.net/webdocs/casestudies/APPNOTE.TXT) (sections 4.4.2 and 4.4.15). The origin code identifies how the archive writer encoded the entry's attributes, not the operating system running PHP.

| Origin OS code | Platform | Accepted attributes | Rejected attributes |
| --- | --- | --- | --- |
| `0` | DOS / FAT / Win32 | Unspecified flags (`0x00`), or directory bit (`0x10`) matching `$directory`, with no special device or reparse-point bits set. | Volume label bit (`0x08`), device (`0x0040`) or reparse-point (`0x0400`) flags, or directory bit contradicting `$directory`. |
| `3` | UNIX | Upper 16-bit mode type is unspecified (`0`), regular file (`0100000`), or directory (`0040000`), matching `$directory` when specified. | Symlinks, devices, FIFOs, sockets, or any other non-regular mode; or mode contradicting `$directory`. |
| `10` | Windows NTFS | Same as DOS / FAT / Win32. | Volume label bit (`0x08`), device (`0x0040`) or reparse-point (`0x0400`) flags, or directory bit contradicting `$directory`. |
| `19` | macOS / OS X | Same as UNIX. | Same as UNIX. |

Upper attribute bits on DOS and NTFS entries are never interpreted as Unix mode bits. Missing metadata, unknown origin codes, and contradictory file/directory metadata all fail closed.

Use `ArchiveSafety::entry_type_reason( ?int $origin_os, ?int $attributes, bool $directory ): ?string` to classify entry type metadata against `ArchiveSafety::ENTRY_TYPE_REASONS`:

| `entry_type_reason()` (`ENTRY_TYPE_REASONS`) | Meaning |
| --- | --- |
| `entry_metadata_unavailable` | `$origin_os` or `$attributes` is `null`. |
| `entry_type_mismatch` | The file/directory bit contradicts `$directory`. |
| `entry_type_special` | UNIX/macOS symlink, device, or other non-regular mode; or DOS/Win32 (`0`) or NTFS (`10`) reparse-point (`0x0400`) or device (`0x0040`) flag. |
| `entry_origin_unsupported` | Origin OS code is not `0`, `3`, `10`, or `19`. |
| `entry_volume_label` | DOS or NTFS volume label flag (`0x08`) is set. |

## Shared ZIP size, count, and encryption policy

### Constants and limits

| Constant | Value | Meaning |
| --- | --- | --- |
| `ArchiveSafety::MAX_ENTRIES` | `10000` | Maximum number of entries admitted in one archive. |
| `ArchiveSafety::DEFAULT_MAX_COMPRESSION_RATIO` | `100` | Default maximum uncompressed-to-compressed ratio (`100:1`). |
| `ArchiveSafety::DEFAULT_COMPRESSION_RATIO_MIN_BYTES` | `131072` | Default minimum uncompressed size (128 KiB) before the ratio check applies. |
| `ArchiveSafety::DEFAULT_MAX_ENTRY_BYTES` | `67108864` | Default maximum uncompressed size (64 MiB) for a single non-directory entry. |

### Policy methods

- **`ArchiveSafety::entry_count_failure( int $entries ): ?string`** admits `1` to `10,000` entries. Returns `null` within bounds, or one of `ArchiveSafety::ENTRY_COUNT_FAILURES`: `'archive_empty'` for `0` and `'archive_entry_limit'` above `MAX_ENTRIES`. Throws `InvalidArgumentException` if `$entries < 0`.
- **`ArchiveSafety::maximum_expanded_bytes( int $maximum_artifact_bytes ): int`** returns four times `$maximum_artifact_bytes`. Throws `InvalidArgumentException` if `$maximum_artifact_bytes < 1` or multiplying by 4 would overflow `PHP_INT_MAX`.
- **`ArchiveSafety::entry_policy_failure( array $stat, bool $directory, int $remaining_expanded_bytes, int $max_entry_bytes = self::DEFAULT_MAX_ENTRY_BYTES ): ?string`** validates one entry's `ZipArchive::statIndex()` array against encryption, size, compression ratio, per-entry uncompressed size ceiling (64 MiB by default), and remaining expanded budget. It requires integer `size`, integer `comp_size`, and a non-negative integer `encryption_method`, accepting only `0` (equal to `ZipArchive::EM_NONE`, without requiring `ext-zip`). It throws `InvalidArgumentException` if `$remaining_expanded_bytes < 0` or `$max_entry_bytes < 1`. Subtract `$stat['size']` from `$remaining_expanded_bytes` after each admitted entry.
- **`ArchiveSafety::entry_size_failure( int $uncompressed_size, int $compressed_size, bool $directory, int $max_compression_ratio = self::DEFAULT_MAX_COMPRESSION_RATIO, int $min_ratio_bytes = self::DEFAULT_COMPRESSION_RATIO_MIN_BYTES ): ?string`** checks size and compression ratio alone, with configurable ratio bounds. Throws `InvalidArgumentException` if `$max_compression_ratio < 1` or `$min_ratio_bytes < 0`.

Caller mistakes (negative counts, negative remaining budgets, non-positive artifact limits, or invalid ratio bounds) throw `InvalidArgumentException` instead of returning an archive rejection code.

| Method | Constant | Reason code | When it is returned |
| --- | --- | --- | --- |
| `entry_count_failure()` | `ENTRY_COUNT_FAILURES` | `archive_empty` | Entry count is `0`. |
| `entry_count_failure()` | `ENTRY_COUNT_FAILURES` | `archive_entry_limit` | Entry count exceeds `MAX_ENTRIES` (`10000`). |
| `entry_policy_failure()` | `ENTRY_POLICY_FAILURES` | `entry_policy_metadata_invalid` | `size`, `comp_size`, or `encryption_method` is missing, not an `int`, or `encryption_method < 0`. |
| `entry_policy_failure()` | `ENTRY_POLICY_FAILURES` | `entry_encrypted` | `encryption_method` is not `0` (`ZipArchive::EM_NONE`). |
| `entry_size_failure()`, `entry_policy_failure()` | `ENTRY_SIZE_FAILURES`, `ENTRY_POLICY_FAILURES` | `entry_size_invalid` | Uncompressed or compressed size is negative. |
| `entry_size_failure()`, `entry_policy_failure()` | `ENTRY_SIZE_FAILURES`, `ENTRY_POLICY_FAILURES` | `entry_directory_payload` | `$directory` is `true` and uncompressed size is non-zero. |
| `entry_size_failure()`, `entry_policy_failure()` | `ENTRY_SIZE_FAILURES`, `ENTRY_POLICY_FAILURES` | `entry_compression_ratio` | Entry is at or above `$min_ratio_bytes` (and `> 0`) and either compressed size is `0` or uncompressed size exceeds `$max_compression_ratio * $compressed_size`. |
| `entry_policy_failure()` | `ENTRY_POLICY_FAILURES` | `entry_size_limit` | Non-directory entry's declared `size` exceeds `$max_entry_bytes` (`DEFAULT_MAX_ENTRY_BYTES`, 64 MiB by default). |
| `entry_policy_failure()` | `ENTRY_POLICY_FAILURES` | `archive_expanded_limit` | Entry's declared `size` exceeds `$remaining_expanded_bytes`. |

## Detecting path collisions

Pass only normalized entries (the `entry` arrays from `inspect_path()` or `normalize_path()`) to `ArchiveSafety::collision_failure( array $entries ): ?string`.

```php
use RAN\UpdaterSupport\V1\ArchiveSafety;

$collision = ArchiveSafety::collision_failure(
	array(
		array( 'path' => 'example', 'directory' => true ),
		array( 'path' => 'example/readme.txt', 'directory' => false ),
		array( 'path' => 'EXAMPLE/README.TXT', 'directory' => false ),
	)
); // 'path_duplicate'
```

`collision_failure()` folds each entry path via `collision_key()` so ASCII case, Unicode case pairs (such as `Über.php` vs. `über.php`), and canonical NFC/NFD equivalents (such as composed vs. decomposed `café.php`) collide consistently. Explicit and implicit directories are allowed; duplicate paths and files used as parent directories are rejected. When a non-ASCII entry path cannot be folded safely, `collision_failure()` fails closed with the corresponding code from `COLLISION_KEY_FAILURES`.

| Constant | Reason code | When it is returned |
| --- | --- | --- |
| `COLLISION_FAILURES` | `path_duplicate` | Two entries fold to the same collision key (regardless of file vs. directory). |
| `COLLISION_FAILURES` | `file_parent_collision` | A non-directory entry sits at a folded path that another entry uses as a parent directory (for example, file `a/b` and entry `a/b/c`). |
| `COLLISION_KEY_FAILURES` | `utf8_normalization_failed`, `utf8_intl_unavailable`, `utf8_mbstring_unavailable` | A non-ASCII entry path cannot be folded safely by `collision_key()`. |

`collision_failure()` does not report which path collided. If you display a conflicting path in your own diagnostics, take it from your input list and escape and bound it as untrusted publisher text.

### Unicode collision keys

`ArchiveSafety::collision_key( string $path, ?string &$reason = null ): ?string` (called internally by `collision_failure()` and `ZipArchiveInspector::scan_inventory()`) folds paths to a case- and canonical-normalization-insensitive key. ASCII paths take a fast `strtolower()` path; non-ASCII paths normalize with `\Normalizer` (`FORM_D` → `MB_CASE_FOLD` → `FORM_C`) and fail closed with a fixed code from `ArchiveSafety::COLLISION_KEY_FAILURES` (`utf8_normalization_failed`, `utf8_intl_unavailable`, `utf8_mbstring_unavailable`) when safe folding is unavailable—including when `ext-intl` is absent and a path contains or folds into combining marks or codepoints unassigned in the host's PCRE Unicode table.

## Inspecting a local ZIP file with `ZipArchiveInspector`

When `ext-zip` is installed and you have a local ZIP file on disk, `ZipArchiveInspector` combines checked opening, metadata-first scanning, and bounded entry streaming so every consumer enforces the same rules:

```php
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\WordPressHeaders;
use RAN\UpdaterSupport\V1\ZipArchiveInspector;

$open_error = null;
$zip        = ZipArchiveInspector::open_checked( $archive_path, $open_error );
if ( null === $zip ) {
	throw new RuntimeException( $open_error ?? 'archive_open_failed' );
}

try {
	$expanded_limit = ArchiveSafety::maximum_expanded_bytes( 5 * 1024 * 1024 );
	$scan           = ZipArchiveInspector::scan_inventory( $zip, $expanded_limit, expected_root: 'example' );
	if ( ! $scan['ok'] ) {
		throw new RuntimeException( $scan['code'] . ':' . $scan['detail'] );
	}

	$remaining = $expanded_limit;
	foreach ( $scan['entries'] as $entry ) {
		$capture = ( ! $entry['directory'] && 'example/example.php' === $entry['path'] ) ? WordPressHeaders::MAX_BYTES : 0;
		$stream  = ZipArchiveInspector::stream_entry( $zip, $entry['index'], $entry['size'], $entry['crc'], $remaining, $capture );
		if ( ! $stream['ok'] ) {
			throw new RuntimeException( $stream['reason'] );
		}
		$remaining -= $stream['size'];
	}
} finally {
	$zip->close();
}
```

- **`ZipArchiveInspector::open_checked( string $path, ?string &$failure = null ): ?ZipArchive`** checks that `ZipArchive` is available, rejects empty or NUL-byte paths, and opens `$path` with `ZipArchive::CHECKCONS | ZipArchive::RDONLY`. On error it sets `$failure` to a closed code from `ZipArchiveInspector::OPEN_FAILURES` (`zip_unavailable`, `zip_not_archive`, `zip_inconsistent`, `zip_crc_error`, `zip_file_missing`, `zip_open_error`, `zip_read_error`, `zip_seek_error`, `zip_memory_error`, `zip_exists_error`, or `archive_open_failed`).
- **`ZipArchiveInspector::verify_readable( string $path ): ?string`** runs `open_checked()` and closes the handle immediately, returning `null` when readable or a code from `OPEN_FAILURES`. Use this right before extraction (for example in WordPress's `pre_unzip_file` filter).
- **`ZipArchiveInspector::scan_inventory( ZipArchive $zip, int $maximum_expanded_bytes, ?string $expected_root = null, bool $allow_utf8 = false, bool $allow_loose_root_file = false, int $maximum_entry_bytes = ArchiveSafety::DEFAULT_MAX_ENTRY_BYTES ): array`** inspects every entry via `ZipArchive::FL_UNCHANGED` before decompressing anything: entry count, path safety (`allow_utf8: false` by default), external attributes, encryption, size/compression-ratio policy, per-entry uncompressed size ceiling (64 MiB by default), cumulative expanded budget, collision keys, single top-level root folder (rejecting loose top-level files unless `allow_loose_root_file: true`), and file/parent collisions. On success it returns `['ok' => true, 'root' => string, 'expanded' => int, 'entries' => list]` where each entry has `index`, `name`, `path`, `directory`, `size`, `compressed_size`, and `crc` (`name` is the raw, untrusted entry name from the ZIP; never log or display it directly). On rejection it returns `['ok' => false, 'code' => string, 'detail' => string]` using `SCAN_FAILURES`, `ROOT_DETAILS`, and `ArchiveSafety`'s closed detail codes.
- **`ZipArchiveInspector::stream_entry( ZipArchive $zip, int $index, int $expected_size, ?int $expected_crc = null, int $maximum_bytes = PHP_INT_MAX, int $capture_bytes = 0 ): array`** reads one entry via `getStreamIndex( $index, ZipArchive::FL_UNCHANGED )` in bounded 64 KiB chunks (rejecting once the loop reads past `$expected_size` by 1 byte if a lying header inflates past its declared size), verifies exact byte count and optional `crc32b`, and optionally returns up to `$capture_bytes` of the prefix (such as `WordPressHeaders::MAX_BYTES`). Returns `['ok' => true, 'size' => int, 'prefix' => string]` or `['ok' => false, 'reason' => 'archive_corrupt'|'archive_expanded_limit']` (`STREAM_FAILURES`).

Caller mistakes (`$maximum_expanded_bytes < 1`, empty `$expected_root`, or negative index/byte bounds) throw `InvalidArgumentException`.

### `ZipArchiveInspector` scan and stream failure codes

| Method | Code / Reason (`SCAN_FAILURES`, `STREAM_FAILURES`) | `detail` values (`ROOT_DETAILS` / `ArchiveSafety`) and meaning |
| --- | --- | --- |
| `scan_inventory()` | `archive_empty` | `archive_empty`: the archive has zero entries. |
| `scan_inventory()` | `archive_entry_limit` | `archive_entry_limit`: entry count exceeds `ArchiveSafety::MAX_ENTRIES`. |
| `scan_inventory()` | `path_unsafe` | A code from `ArchiveSafety::PATH_FAILURES` or `ArchiveSafety::COLLISION_KEY_FAILURES`. |
| `scan_inventory()` | `path_collision` | `path_duplicate` or `file_parent_collision` (`ArchiveSafety::COLLISION_FAILURES`). |
| `scan_inventory()` | `entry_type` | A code from `ArchiveSafety::ENTRY_TYPE_REASONS` (including `entry_metadata_unavailable` when external attributes are missing). |
| `scan_inventory()` | `entry_encrypted` | `entry_encrypted`: the entry uses ZIP encryption. |
| `scan_inventory()` | `entry_size` | `entry_directory_payload`: a directory entry declares non-zero payload bytes. |
| `scan_inventory()` | `expanded_limit` | `archive_expanded_limit`, `entry_compression_ratio`, or `entry_size_limit`. |
| `scan_inventory()` | `entry_invalid` | `entry_metadata_unavailable` (when `statIndex()` fails), `entry_policy_metadata_invalid`, or `entry_size_invalid`. |
| `scan_inventory()` | `archive_root` | `ROOT_DETAILS`: `archive_root_unexpected` (root does not match `$expected_root`), `archive_root_multiple` (more than one top-level root), or `archive_root_loose_file` (top-level file when `$allow_loose_root_file` is `false`). |
| `stream_entry()` | `archive_corrupt` | The entry stream could not be opened or read, or its actual byte count or `crc32b` did not match `$expected_size` / `$expected_crc`. |
| `stream_entry()` | `archive_expanded_limit` | `$expected_size` or actual streamed bytes exceed `$maximum_bytes`. |

Note that `entry_metadata_unavailable` can appear as `detail` under both `entry_type` (missing external attributes) and `entry_invalid` (missing `statIndex()` metadata).

## Managing temporary archive files

`TemporaryArchive` provides synchronous callback custody (`with_archive()`), hold-until-cleanup staging (`stage_exclusive()`), held-file checks (`verify_stat()`, `fingerprint()`), exclusive verified copies (`copy_to()`), ownership-checked removal (`delete_owned()`), and warning-safe probes (`read_stat()`, `is_absent()`). Because PHP lacks descriptor-bound `fchmod()`/`unlinkat()` syscalls, callers must use a host-controlled directory.

### Scoped custody with `with_archive()`

`TemporaryArchive::with_archive( callable $allocate, callable $acquire, callable $consume, int $maximum_artifact_bytes, ?string $expected_sha256 = null, ?int $expected_bytes = null ): mixed` allocates an empty local file, writes the archive in place, verifies identity, bounds, and SHA-256, runs `$consume`, and removes the file afterward:

```php
use RAN\UpdaterSupport\V1\TemporaryArchive;

$payload = 'example archive bytes';
$result  = TemporaryArchive::with_archive(
	allocate: static fn (): string|false => tempnam( sys_get_temp_dir(), 'ran-' ),
	acquire: static fn ( string $path, int $limit ) => file_put_contents( $path, $payload ),
	consume: static fn ( string $path, string $sha256, int $bytes ): array => array( 'sha256' => $sha256, 'bytes' => $bytes ),
	maximum_artifact_bytes: 1024 * 1024,
	expected_sha256: hash( 'sha256', $payload ),
	expected_bytes: strlen( $payload ),
);
```

- **Callbacks:** `$allocate(): string|false` creates an empty regular file in a host-controlled directory; `$acquire( string $path, int $maximum_artifact_bytes ): void` writes in place within the limit and closes the file (unlinking and recreating `$path` triggers `archive_identity_changed`); `$consume( string $path, string $sha256, int $bytes ): mixed` returns the final result and must not retain `$path`.
- **Verification:** Rejects `$maximum_artifact_bytes < 1`, `$expected_bytes` outside `1..$maximum_artifact_bytes`, or non-64-char lowercase hex `$expected_sha256` with `InvalidArgumentException`. Confirms `RegularFileStat::read()`, `realpath()`, and `size === 0` (`allocation_failed`), verifies post-write `(dev, ino)` and size bounds, hashes via `'rbn'` with `fstat()` and post-hash `read_stat()` checks, and compares `$expected_sha256` with `hash_equals()`.
- **Cleanup:** Always unlinks only an owned file (matching `(dev, ino)` on non-zero inodes, or full metadata plus SHA-256 / untouched empty allocation on `ino === 0`), leaving foreign replacements intact. Throws `cleanup_failed` only when acquisition, verification, and consumption all succeeded; primary exceptions are never masked, even under warning-to-exception error handlers.

### Staging, verifying, and fingerprinting held archives

- **`TemporaryArchive::stage_exclusive( string $directory, string $prefix, callable $acquire, int $maximum_artifact_bytes, ?string $expected_sha256 = null, ?int $expected_bytes = null ): array`** exclusively creates (`x+b`, best-effort `0600`) `$prefix . <32 hex>` inside `$directory`, acquires in place, verifies bounds and SHA-256, and returns `['path' => string, 'stat' => array, 'sha256' => string]` while holding the file on disk (the caller owns cleanup via `delete_owned()`).
  - Throws `InvalidArgumentException` for non-local `$directory`, invalid `$prefix` (must match `/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/D` without `..`), or invalid bounds/digest.
  - Verifies `$directory` is not a symlink, resolves via `realpath()`, and is a writable directory (`allocation_failed`; callers needing private `0700` owner checks prepare `$directory` first).
  - Keeps the created handle open across `$acquire` so unlink-and-replace races fail closed (`archive_identity_changed`), including on `ino === 0`, checks `nlink === 1` and handle-to-path identity, closes the handle (`allocation_failed` on close error), and runs size/digest/post-hash stat verification. On error, best-effort cleanup via `delete_owned()` removes only the owned file without masking the primary exception.
- **`TemporaryArchive::verify_stat( string $path, array $expected, ?int $expected_size = null ): ?array`** performs a non-throwing O(1) stat check for a held archive. Throws `InvalidArgumentException` only when `$expected_size < 1`. Returns the 9-field snapshot when `read_stat( $path )` matches `$expected` with `nlink === 1` (and `$expected_size` if supplied), or `null` otherwise.
- **`TemporaryArchive::fingerprint( string $path, int $maximum_artifact_bytes, ?string $expected_sha256 = null, ?int $expected_bytes = null, ?array $expected_stat = null ): array`** verifies an existing held archive and returns `['stat' => array, 'sha256' => string]`. Validates local `$path`, bounds, and optional digest (`InvalidArgumentException`), reads `read_stat( $path )` (`read_failed`), optionally enforces `nlink === 1` and exact `$expected_stat` (`archive_identity_changed`), and checks bounds, non-blocking `fstat()`-checked SHA-256, post-hash stat stability, and optional `$expected_sha256`.

### Copying, removing, and probing temporary archives

- **`TemporaryArchive::copy_to( string $source, string $destination, int $expected_bytes, string $expected_sha256, ?int $maximum_artifact_bytes = null, ?array $expected_source_stat = null ): array`** streams an already-verified archive exclusively (`x+b`, best-effort `0600`) to `$destination` without buffering in memory, verifies post-close stat and SHA-256, returns the destination `RegularFileStat` snapshot, and leaves `$source` in place (caller owns cleanup of both files; failed calls best-effort roll back only the created copy without masking the error). Rejects non-local paths, stream wrappers (`scheme://`, `data:`), invalid bounds, and non-64-char lowercase hex digests (`InvalidArgumentException`; `$maximum_artifact_bytes` defaults to `$expected_bytes`). Rejects unreadable/symlink `$source` (`read_failed`), existing/symlink `$destination` (`copy_failed`), source or post-close drift (`archive_identity_changed` — on non-zero inodes, `$expected_source_stat` checks `dev`, `ino`, and `size`, so a same-size in-place edit fails as `digest_mismatch`), size violations, and digest mismatches.
- **`TemporaryArchive::delete_owned( string $path, array $expected, ?string $expected_sha256 = null ): bool`** unlinks a local file only while all nine `RegularFileStat` fields match `$expected` (and `$expected_sha256` when supplied; required for non-empty `ino === 0` files). Renaming or `chmod()` invalidates `$expected` until re-read. Throws `InvalidArgumentException` only for a malformed `$expected_sha256`; never throws on filesystem errors; returns `true` only when removed or confirmed absent, and `false` for replaced, mutated, symlinked, foreign, non-local, or unconfirmed entries.
- **`TemporaryArchive::read_stat( string $path ): ?array`** and **`TemporaryArchive::is_absent( string $path ): bool`** run under a scoped warning handler (`open_basedir`-safe even under warning-to-exception handlers). `read_stat()` returns the 9-field `RegularFileStat` snapshot or `null`. `is_absent()` returns `true` only when the path does not exist and its parent is searchable on POSIX (or has no case-insensitive match on Windows), failing closed (`false`) on non-local paths, trailing separators, existing files/dirs/symlinks (including dangling), missing/unsearchable parents, `open_basedir`, or warnings.

### TemporaryArchiveException

`TemporaryArchiveException` extends `RuntimeException`, accepts `( string $reason, ?Throwable $previous = null )`, throws `InvalidArgumentException` for reasons outside `TemporaryArchiveException::REASONS`, and exposes `$e->reason()`. Every reason carries a fixed message free of paths, digests, and archive text:

| Reason (`TemporaryArchiveException::REASONS`) | Fixed message | When it is thrown |
| --- | --- | --- |
| `allocation_failed` | `A fresh temporary archive file could not be allocated.` | `$allocate()` failed or returned a missing, non-regular, unresolvable, or non-empty file; or `stage_exclusive()` directory validation, exclusive creation, or handle close failed. |
| `archive_identity_changed` | `The temporary archive changed or became unavailable.` | `(dev, ino)`, `fstat()`, open staged handle, `$expected_source_stat`, `$expected_stat` / `nlink`, or post-close/post-hash stat drifted. |
| `archive_empty` | `The acquired archive file is empty.` | Acquired, staged, fingerprinted, source, or copied archive size is `0`. |
| `archive_size_exceeded` | `The acquired archive exceeds the maximum size.` | Archive size exceeds `$maximum_artifact_bytes`. |
| `archive_size_mismatch` | `The acquired archive size does not match the expected size.` | Archive size does not equal `$expected_bytes`. |
| `read_failed` | `The temporary archive could not be read.` | Path is missing, symlinked, or non-regular, or opening, `fstat()`, or streaming the expected byte count failed. |
| `copy_failed` | `The temporary archive could not be copied to the destination.` | Exclusive copy creation, destination handle check, stream copy, flush, close, or post-close read failed (including existing/symlink destination). |
| `digest_mismatch` | `The acquired archive digest does not match the expected digest.` | Computed SHA-256 does not match `$expected_sha256`. |
| `cleanup_failed` | `The temporary archive could not be removed.` | After a successful `with_archive()` run, the path still exists or could not be verified as owned and unlinked. |

## What guarantees do reason codes provide?

- Every reason code belongs to a closed public constant (`PATH_FAILURES`, `ENTRY_TYPE_REASONS`, `ENTRY_COUNT_FAILURES`, `ENTRY_SIZE_FAILURES`, `ENTRY_POLICY_FAILURES`, `COLLISION_FAILURES`, `COLLISION_KEY_FAILURES`, `ZipArchiveInspector::OPEN_FAILURES`, `ZipArchiveInspector::SCAN_FAILURES`, `ZipArchiveInspector::ROOT_DETAILS`, `ZipArchiveInspector::STREAM_FAILURES`, or `TemporaryArchiveException::REASONS`).
- Every code is a fixed lowercase `snake_case` string written in this package. None ever echoes archive entry names, filesystem paths, URLs, credentials, or digests. If you add a rejected name or path to your own messages, treat it as untrusted: limit its length, screen it, and escape it.
- Future versions may add new codes to these lists. Treat any unrecognized code as a generic rejection.
- `ZipArchiveInspector` covers checked opening, single-root layout enforcement, and pre-extraction bounded stream verification; callers still own package identity, artifact size limits, destination path checks, and bounding any separate extractor during extraction (checking a stream beforehand does not limit what another extractor writes if the archive changes or behaves differently under that extractor).
- Shared examples for path, entry type, size, and collision rules are in `tests/fixtures/archive-safety.php` (left out of normal Composer dist installs; see [Copying helpers into your own namespace](helpers.md#copying-helpers-into-your-own-namespace) to fetch `tests/` from source).

## Where next

- [Package folders](package-folders.md): validate plugin and theme folder names and repository subdirectories.
- [Failure text](failure-text.md): screen untrusted text before displaying or logging it.
- [Reporting failures](failure-reporting.md): rules for maintainers adding or changing reason codes.
- [Helpers](helpers.md): `RegularFileStat` and other standalone file and version helpers.
