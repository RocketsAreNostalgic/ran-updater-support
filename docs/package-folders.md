# Package folders

**Updater support technical documentation** · Rockets Are Nostalgic

---

This page is for developers validating WordPress plugin or theme folder names, comparing installed folders against source-derived names, or normalizing repository-relative subdirectories. It covers `PackageDirectory`, `RepositoryRelativePath`, and `InvalidRepositoryPathException`.

All three classes are pure PHP with no filesystem or WordPress dependency. Core, the branch updater, and the release updater all use them.

## Common usage

```php
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\RepositoryRelativePath;

$subdir = PackageDirectory::normalize( ' packages/MyPlugin/ ' );         // 'packages/MyPlugin'
$new    = PackageDirectory::deployment_slug( '', $subdir );              // 'myplugin'
$live   = PackageDirectory::installed_slug( 'plugin', 'MyPlugin/Main.php' ); // 'MyPlugin'
$single = PackageDirectory::installed_slug( 'plugin', 'Single.php' );        // 'Single'
$theme  = PackageDirectory::installed_slug( 'theme', 'MixedCaseTheme' );     // 'MixedCaseTheme'
$valid  = PackageDirectory::is_valid_name( $live );                          // true

$repo_path = RepositoryRelativePath::normalize( ' plugins/MyPlugin/ ' );     // 'plugins/MyPlugin'
```

## Validating a folder name

`PackageDirectory::is_valid_name( string $value ): bool` checks whether a folder name is admitted as a package directory:

- Length is 1 to 191 ASCII bytes.
- First byte is an ASCII letter or digit (`A`–`Z`, `a`–`z`, `0`–`9`).
- Remaining bytes are ASCII letters, digits, dots (`.`), underscores (`_`), or hyphens (`-`).
- Does not end with a dot (`.`).
- Is not a Windows reserved device name (`con`, `prn`, `aux`, `nul`, `com0`–`com9`, `lpt0`–`lpt9`, with or without a dot extension, ASCII case-insensitive).

Admitted names keep their case without trimming or folding: `MyPlugin` and `myplugin` are distinct names. This check is an admission rule; it does not guarantee filesystem portability or replace `ArchiveSafety` checks.

The release updater uses `is_valid_name()` for its archive root folder; header-file syntax and extension checks stay its responsibility. This helper does not add support for subdirectories in release archives.

## Deriving names from WordPress or a repository

| Method | Behavior |
| --- | --- |
| `PackageDirectory::installed_slug( string $package_type, string $identifier ): string` | For `'plugin'`, trims leading and trailing `/` and returns the top-level folder, or the filename without its extension for a single-file plugin. For `'theme'`, returns `$identifier` unchanged. Keeps case. Throws `InvalidArgumentException` (`'The package type is invalid.'`) for any other `$package_type`. |
| `PackageDirectory::normalize( mixed $value ): ?string` | Normalizes an optional repository subdirectory. `null`, empty strings, and ASCII space-only strings return `null`. Other strings are passed to `RepositoryRelativePath::normalize()`. Non-strings and strings with ASCII control characters (including tabs or newlines) throw `InvalidArgumentException`. |
| `PackageDirectory::slug( mixed $value ): string` | Returns the last `/`-separated segment of a required normalized repository subdirectory, keeping case. Throws `InvalidArgumentException` if the input is `null`, empty, or invalid. |
| `PackageDirectory::normalize_slug( mixed $value ): string` | Normalizes one required single-segment provider name: trims surrounding spaces, rejects trailing `/` and any interior `/`, and keeps case. |
| `PackageDirectory::installation_slug( mixed $provider_slug, mixed $subdirectory ): string` | Returns the subdirectory's last segment when `$subdirectory` normalizes to a path, otherwise `normalize_slug( $provider_slug )`. Keeps case. This derives a name from the source; it does not inspect installed packages. |
| `PackageDirectory::deployment_slug( mixed $provider_slug, mixed $subdirectory ): string` | Lowercases `installation_slug( $provider_slug, $subdirectory )` for a **new installation only**. |

**Validate derived destination names with `is_valid_name()`.** The five repository-path and slug methods (`normalize()`, `slug()`, `normalize_slug()`, `installation_slug()`, and `deployment_slug()`) keep broader path rules—including punctuation, non-ASCII characters, and names longer than 191 bytes—and do **not** run folder-name admission. Skipping `is_valid_name()` lets unsafe or overlong folder names reach destination checks. Call it at your destination admission boundary.

`installed_slug()` assumes you have already validated the WordPress identifier. It does not consult repository subdirectories, fold lookup keys, or authorize renaming an installed folder; keep exact mismatch refusals on installed identifiers.

### Exceptions from PackageDirectory

When `normalize()`, `slug()`, `normalize_slug()`, `installation_slug()`, or `deployment_slug()` rejects an input, it throws `InvalidArgumentException` with the fixed message:

```text
The package subdirectory must be a normalized relative path.
```

The rejected value never appears in the message. Whenever repository-path validation fails (including control characters inside an otherwise blank string), the underlying `InvalidRepositoryPathException` is attached as `$e->getPrevious()`, so callers can inspect `$previous->reason()` without changing the outward message.

## How should I compare package folder names?

An installed package keeps the case of the folder it already lives in, while a new installation uses the lowercase form of its source-derived name. Because identity checks and lock/collision checks have different rules, always use the matching method below rather than writing comparisons by hand.

```php
use RAN\UpdaterSupport\V1\PackageDirectory;

PackageDirectory::installed_folder_matches( 'myplugin', 'MyPlugin' ); // true (new-install form)
PackageDirectory::installed_folder_matches( 'MyPlugin', 'myplugin' ); // false (installed case is kept)
PackageDirectory::names_collide( 'MyPlugin', 'myplugin' );            // true
PackageDirectory::names_collide( 'my-plugin', 'my_plugin' );          // false
PackageDirectory::collision_key( 'My.Plugin_V2' );                    // 'my.plugin_v2'
```

| What the comparison protects | Use | Rule |
| --- | --- | --- |
| Identity of one package: does this installed folder match what this source installs as? | `installed_folder_matches( $installed_folder, $source_name )` | Exact match, or `$installed_folder` equals the lowercase new-install form of `$source_name`. The installed folder is never folded. |
| A lock, scope, or collision check: could these two names be the same folder on a case-insensitive filesystem? | `names_collide( $first, $second )` | ASCII case-insensitive (`collision_key()` equality). |
| A map key or SQL parameter for the collision rule | `collision_key( $name )` | ASCII `A`–`Z` folded to `a`–`z`; every other byte unchanged. Equal keys collide. |
| Exact spelling identity (such as a configured archive root or WordPress-reported identifier) | `===` or `hash_equals()` | Exact byte-for-byte match. |

A lock or scope check must be at least as wide as identity: whenever `installed_folder_matches()` returns `true`, `names_collide()` also returns `true`. Folding covers ASCII letters only and does not depend on the PHP locale; all non-ASCII bytes compare exactly. None of these three methods validates its input or throws—admit names with `is_valid_name()` first.

## Applying the collision rule in SQL

This library builds no SQL. To apply the collision rule in a query, bind `collision_key()` as the parameter and wrap the column once with `LOWER(column)`. For a prefix match, append `'/'` and escape it with the database driver's LIKE escaper. A column that already stores `collision_key()` values can be compared directly.

```php
$key   = PackageDirectory::collision_key( $folder );
$query = $wpdb->prepare(
	'SELECT * FROM %i WHERE LOWER(package) = %s OR LOWER(package) LIKE %s',
	$table,
	$key,
	$wpdb->esc_like( $key . '/' ) . '%'
);
```

**Watch out for column collations.** `LOWER(column)` matches `collision_key()` only when the column's collation maps ASCII `I` to `i`. Turkish and Azeri collations map `I` to dotless `ı`, which can miss a colliding row and let a lock or scope check pass unsafely. If you cannot rule out those collations—or if a missed row would break safety—select rows by other columns and decide each row in PHP with `names_collide()`.

A bare `column = %s` inherits its case behavior from the column's collation and is neither exact identity nor this collision rule. Write exact identity queries as `BINARY column = BINARY %s`.

## Comparisons that do not call these methods

Three cases are handled differently:

- **Full WordPress identifiers (`folder/main.php`)** used as registry or reservation keys keep their local separator and leading-slash handling, then fold the full identifier with `PackageDirectory::collision_key()`.
- **Full filesystem paths** (realpath equality, destination existence, root containment) belong to the filesystem and operating system, not a folder-name rule.
- **Archive entry paths** use `ArchiveSafety::collision_failure()`.

## Normalizing repository-relative paths

`RepositoryRelativePath::normalize( string $value ): string` enforces the shared safety rule for one required repository-relative path. It trims surrounding ASCII spaces, strips one optional trailing `/`, validates every segment (including up to 8 `rawurldecode()` passes to catch encoded traversal), and returns the normalized `/`-joined path.

| Constant | Value | Meaning |
| --- | --- | --- |
| `RepositoryRelativePath::MAX_PATH_BYTES` | `4096` | Maximum raw input length in bytes (checked before trimming). |
| `RepositoryRelativePath::MAX_COMPONENT_BYTES` | `255` | Maximum length of any `/`-separated segment in bytes. |

### InvalidRepositoryPathException

When validation fails, `RepositoryRelativePath::normalize()` throws `InvalidRepositoryPathException` (a subclass of `InvalidArgumentException`). Its message is always the fixed constant `InvalidRepositoryPathException::MESSAGE`:

```text
The repository-relative path is invalid.
```

The message never contains the input path. Construct it with `new InvalidRepositoryPathException( string $reason )` (throws `\InvalidArgumentException` if `$reason` is not in `REASONS`) and read the closed code from `$e->reason()`.

`InvalidRepositoryPathException::REASONS` lists every code, in check order:

| Reason code | When it is thrown |
| --- | --- |
| `path_too_long` | Raw input exceeds `MAX_PATH_BYTES` (4,096 bytes), before trimming. |
| `path_control_character` | Raw input contains an ASCII control byte (`0x00`–`0x1F`, `0x7F`) or a Unicode control, format, line separator, or paragraph separator (`\p{Cc}`, `\p{Cf}`, `\p{Zl}`, `\p{Zp}`), before trimming. |
| `path_unsafe_character` | Input contains malformed UTF-8 (raw or percent-decoded), or any segment contains `: < > " \| ? *` (checked per segment after encoded-traversal and encoded-drive checks). |
| `path_empty` | Input is empty after trimming spaces. |
| `path_absolute` | Trimmed path starts with `/`. |
| `path_backslash` | Path contains `\`. |
| `path_drive_letter` | Path starts with an ASCII drive letter and colon (such as `C:`). |
| `path_empty_component` | Path contains `//`, or has more than one trailing `/` (such as `a//`). |
| `path_dot_segment` | Any segment is `.` or `..`. |
| `component_too_long` | Any segment exceeds `MAX_COMPONENT_BYTES` (255 bytes). |
| `component_trailing_dot_or_space` | Any segment ends with `.` or an ASCII space (`' '`). |
| `component_reserved_name` | Any segment matches a Windows reserved device name (`con`, `prn`, `aux`, `nul`, `conin$`, `conout$`, `com0`–`com9`, `lpt0`–`lpt9`, or `com`/`lpt` with Unicode superscript digits `⁰`–`⁹`), with optional spaces before a dot extension (such as `nul .txt`). |
| `path_encoded_traversal` | After one or more `rawurldecode()` passes, a segment equals `.` or `..`, or contains `/` or `\`. |
| `path_encoded_drive_letter` | After one or more `rawurldecode()` passes, the **first** segment starts with an ASCII drive letter and colon. |
| `path_encoded_control_character` | After one or more `rawurldecode()` passes, a segment contains an ASCII control byte (`0x00`–`0x1F`, `0x7F`) or Unicode control/format/separator character. |
| `path_decode_limit` | A segment still changes under `rawurldecode()` after 8 decode passes. |

Treat any unrecognized future reason code as a generic rejection.

## Where next

- [Archives](archives.md): validate ZIP entry paths, types, sizes, and collisions.
- [Helpers](helpers.md): `PluginFileIdentifier` and `TargetWorkingCopy` for installed packages.
- [Reporting failures](failure-reporting.md): rules for maintainers changing reason codes.
