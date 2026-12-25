# Helpers

**Updater support technical documentation** · Rockets Are Nostalgic

---

This page is for developers using the library's standalone helpers for WordPress plugin and theme headers, PHP and WordPress runtime versions, plugin file identifiers, local file metadata, version-control working copies, HTTP transfer policy, WordPress updater locking, direct filesystem checks, and `WP_Upgrader` lifecycle support.

Every class here lives under `RAN\UpdaterSupport\V1` and makes no network requests. Except for `WordPressUpdaterLock`, `WordPressDirectFilesystem`, and `WordPressUpgraderSupport`, which coordinate with WordPress's database, object cache, hooks, or filesystem globals when called, every helper is stateless and runs without WordPress.

| If you need to | Use |
| --- | --- |
| Read plugin or theme headers from bytes or a local file | [WordPressHeaders](#wordpressheaders) |
| Normalize observed PHP or WordPress versions for comparison | [RuntimeVersion](#runtimeversion) |
| Check a relative WordPress plugin file identifier | [PluginFileIdentifier](#pluginfileidentifier) |
| Read fresh native `lstat()` metadata for a local regular file | [RegularFileStat](#regularfilestat) |
| Check whether a target folder is a symlink, a version-control working copy, or inside one | [TargetWorkingCopy](#targetworkingcopy) |
| Validate HTTPS origins, strip auth headers, resolve redirects, and parse retry delays | [HttpTransferPolicy](#httptransferpolicy) |
| Take WordPress's update lock, and refuse while a WordPress Core upgrade is running | [WordPressUpdaterLock](#wordpressupdaterlock) |
| Confirm WordPress is configured for the direct filesystem method | [WordPressDirectFilesystem](#wordpressdirectfilesystem) |
| Inspect `.maintenance`, recover `WP_Upgrader` temp backups, clean upgrader hooks, and unwind removable output buffers | [WordPressUpgraderSupport](#wordpressupgradersupport) |

## WordPressHeaders

Reads WordPress-style header fields from the first 8 KiB (`WordPressHeaders::MAX_BYTES` = `8192`) of plugin PHP or theme CSS bytes.

```php
use RAN\UpdaterSupport\V1\WordPressHeaders;

$php     = "<?php/**\n * Plugin Name: Example Plugin\n * Version: 1.4.0\n */\n";
$headers = WordPressHeaders::parse(
	$php,
	array(
		'Name'    => 'Plugin Name',
		'Version' => 'Version',
		'RequiresPHP' => 'Requires PHP',
	)
);
// ['Name' => ['Example Plugin'], 'Version' => ['1.4.0']]
```

| Method | Signature | Returns |
| --- | --- | --- |
| `parse()` | `WordPressHeaders::parse( string $contents, array $labels ): array` | `array<string, non-empty-list<string>>` mapping each matched key to its values in file order. |
| `read()` | `WordPressHeaders::read( string $path, array $labels ): ?array` | Same map as `parse()`, `[]` for a readable file with no matching labels, or `null` if the path is unavailable, non-regular, or unreadable. |
| `first_duplicate()` | `WordPressHeaders::first_duplicate( string $contents, array $labels ): ?string` | The first key in `$labels` order that appears more than once anywhere in the first 8 KiB (`MAX_BYTES`), aligned with WordPress Core `get_file_data()`'s scan window rather than stopping at the first comment block; `null` when no requested header repeats. |

### Rules and limits

- Pass `$labels` as `[result_key => on_disk_label]` (matched case-insensitively).
- Scans only the first `MAX_BYTES` (8,192 bytes). Handles `CR` and `CRLF` line endings, WordPress comment prefixes and closing `*/` or `?>` tags, and compact `<?php/**` or `<?/**` openings. Matches WordPress Core's `get_file_data()` by not stripping a leading UTF-8 BOM. Strips ASCII spaces, tabs, and form feeds before same-line `*/` or `?>` delimiters, and trims only spaces, tabs, and vertical tabs (`" \t\v"`) around the value so leading or open-line form feeds (`\f` / `\x0C`) and NUL bytes stay visible to callers. WordPress Core also keeps those form feeds through PHP 8.5, but PHP 8.6 adds `\f` to default `trim()`. Core always trims NUL bytes (and `\f\v` immediately before a closing delimiter), so `parse()` is stricter there.
- Absent labels are omitted from the returned array. Empty header values yield `['']`, `'0'` is kept, and duplicate occurrences stay in file order.
- All three methods throw `RuntimeException` if the underlying PCRE scan fails, rather than returning partial or empty results.
- `read()` checks `RegularFileStat::read()` first (rejecting symlinks, directories, and stream wrappers) and reads up to 8 KiB from one local read-only handle.
- Callers decide which fields are required, how to handle duplicates, what values to admit, and how to verify path containment and package identity before calling `read()`.

## RuntimeVersion

Normalizes observed PHP and WordPress version strings into comparable three-part versions (`MAJOR.MINOR.PATCH` plus a normalized prerelease if present), or returns `null` when unrecognized.

```php
use RAN\UpdaterSupport\V1\RuntimeVersion;

$php_ubuntu = RuntimeVersion::php( '8.2.0-ubuntu1' );          // '8.2.0'
$php_debian = RuntimeVersion::php( '8.5.0~alpha4-1' );         // '8.5.0-alpha.4'
$php_deb_rv = RuntimeVersion::php( '8.2.31-1~deb12u1' );       // '8.2.31'
$wp_rc      = RuntimeVersion::wordpress( '6.8-RC1' );          // '6.8.0-rc.1'
$wp_beta    = RuntimeVersion::wordpress( '6.8-beta2-59789-src' ); // '6.8.0-beta.2'
$wp_src     = RuntimeVersion::wordpress( '6.8-src' );          // '6.8.0-src'
```

| Method | Signature | Normalization rules |
| --- | --- | --- |
| `php()` | `RuntimeVersion::php( string $value ): ?string` | Accepts 2- or 3-part core (no leading zeros), optional upstream stage (`dev`, `alpha`, `beta`, `rc`) with optional serial (defaults to `0`), and optional downstream build suffix (`-` or `+`, stripped). A `~` directly after the core requires a recognized upstream stage; a `~` inside a package revision (such as `-1~deb12u1`) is stripped with the revision. |
| `wordpress()` | `RuntimeVersion::wordpress( string $value ): ?string` | Accepts 2- or 3-part core, optional `-alpha`, `-beta`, or `-rc` with optional serial (defaults to `0`), optional numeric build revision (dropped), and optional `-src` suffix (dropped on prereleases). A standalone `-src` is retained as `MAJOR.MINOR.PATCH-src`. |
| `raw_wordpress()` | `RuntimeVersion::raw_wordpress(): string` | Reads the current WordPress version, preferring `wp_get_wp_version()` when available (WordPress 6.7+) before falling back to `$GLOBALS['wp_version']`; returns `''` when unavailable or non-string. |
| `current_wordpress()` | `RuntimeVersion::current_wordpress(): ?string` | Passes `raw_wordpress()` through `wordpress()`, returning the normalized three-part version or `null` when unavailable or unrecognized. |

Inputs or formatted outputs longer than 100 bytes return `null`.

**Compare three-part cores on both sides with `version_compare()`.** PHP's `version_compare( '6.8.0-rc.1', '6.8' )` returns `1` (treating `6.8.0-rc.1` as *newer* than `6.8`), whereas `version_compare( '6.8.0-rc.1', '6.8.0' )` correctly returns `-1`. Normalize two-part minimums like `6.8` to `6.8.0` before comparing. Callers still validate requirement headers and choose their own comparison policy.

## PluginFileIdentifier

Checks whether a relative WordPress plugin file path uses safe canonical spelling.

```php
use RAN\UpdaterSupport\V1\PluginFileIdentifier;

PluginFileIdentifier::is_valid( 'main.php' );              // true
PluginFileIdentifier::is_valid( 'package/src/main.PHP' );  // true
PluginFileIdentifier::is_valid( '../evil.php' );           // false
PluginFileIdentifier::is_valid( 'con.php' );               // false
```

| Constant / Method | Value / Signature | Contract |
| --- | --- | --- |
| `MAX_PATH_BYTES` | `4096` | Maximum identifier length in bytes. |
| `MAX_COMPONENT_BYTES` | `255` | Maximum length of each `/`-separated segment in bytes. |
| `is_valid()` | `PluginFileIdentifier::is_valid( string $value ): bool` | Non-empty, ends in `.php` (case-insensitive), every `/`-separated segment starts with an ASCII letter or digit and contains only `[A-Za-z0-9._-]`, no trailing dot, and no Windows reserved device name (`con`, `prn`, `aux`, `nul`, `com0`–`com9`, `lpt0`–`lpt9`, with or without a dot extension, ASCII case-insensitive). |

Filename case and directory depth are preserved. Callers still enforce depth limits, containment inside the plugins directory, and exact filename equality.

## RegularFileStat

Reads a fresh native `lstat()` metadata snapshot for a local regular file without following a final-component symlink.

```php
use RAN\UpdaterSupport\V1\RegularFileStat;

$stat = RegularFileStat::read( '/path/to/local/file.zip' );
// null if missing, non-regular, symlink, or stream-wrapper URI;
// otherwise ['dev', 'ino', 'mode', 'nlink', 'uid', 'gid', 'size', 'mtime', 'ctime']
```

`RegularFileStat::read( string $path ): ?array` clears PHP's stat cache for `$path` before calling `lstat()`. It returns `null` for:

- empty strings or paths containing a NUL byte (`"\0"`),
- stream-wrapper URIs (`scheme://` with 2+ scheme characters, or case-insensitive `data:`),
- missing entries, directories, FIFOs, sockets, devices, or final-component symlinks.

When `$path` is a local regular file, it returns an array of integers with the keys `dev`, `ino`, `mode` (raw mode including file type and special bits), `nlink`, `uid`, `gid`, `size`, `mtime`, and `ctime`. Callers own ancestor symlink/containment checks, permissions, link counts, digest checks, repeat observations, and cleanup.

## TargetWorkingCopy

Checks whether a local target folder is symlinked, directly contains a version-control working-copy marker, or sits inside a version-control checkout (including resolved symlink ancestors and optional extra roots such as `ABSPATH`).

```php
use RAN\UpdaterSupport\V1\TargetWorkingCopy;

$is_vcs  = TargetWorkingCopy::is_working_copy( '/path/to/installed/plugin' ); // bool
$refusal = TargetWorkingCopy::target_refusal(
	'/path/to/installed/plugin',
	allow_parent_vcs_checkout: false,
	extra_ancestor_roots: array( ABSPATH )
); // null | 'target_symlink' | 'target_working_copy' | 'parent_vcs_checkout'
```

| Constant / Method | Signature / Value | Contract |
| --- | --- | --- |
| `MARKERS` | `['.git', '.svn', '.hg', '.bzr']` | Direct VCS markers checked on local directories (files, directories, or symlinks, including dangling links). |
| `TARGET_REFUSALS` | `['target_symlink', 'target_working_copy', 'parent_vcs_checkout']` | Closed vocabulary returned by `target_refusal()`. |
| `is_working_copy()` | `TargetWorkingCopy::is_working_copy( string $folder ): bool` | Checks directly inside `$folder` for any marker in `MARKERS`. Does not walk ancestor directories. |
| `is_symlinked_target()` | `TargetWorkingCopy::is_symlinked_target( string $folder ): bool` | Strips trailing separators and trailing `/.` segments (preserving filesystem roots) and returns `true` when `$folder` itself is a symlink (live or dangling). |
| `has_ancestor_working_copy()` | `TargetWorkingCopy::has_ancestor_working_copy( string $folder, array $extra_roots = array() ): bool` | Walks logical ancestors above `$folder`, resolved ancestors of `realpath($folder)` and each symlinked ancestor, and any valid local paths in `$extra_roots` plus their ancestors. Never checks direct markers inside `$folder` or `realpath($folder)` itself. Suppresses expected `open_basedir` warnings above webroot. |
| `target_refusal()` | `TargetWorkingCopy::target_refusal( string $folder, bool $allow_parent_vcs_checkout = false, array $extra_ancestor_roots = array() ): ?string` | Evaluates symlink, direct working-copy, and ancestor checks in order. Returns `'target_symlink'` or `'target_working_copy'` even when `$allow_parent_vcs_checkout` is `true`, returns `'parent_vcs_checkout'` only when `$allow_parent_vcs_checkout` is `false`, and returns `null` when none of these guards refuse the path. |

All four methods return `false` (or `null` for `target_refusal()`) before touching the filesystem for empty paths, paths with NUL bytes, or stream-wrapper URIs (`scheme://` or case-insensitive `data:`).

## HttpTransferPolicy

Pure-PHP policy helpers for HTTPS origin allowlisting, credential-header stripping, fail-closed redirect resolution, and bounded retry/rate-limit delay parsing.

```php
use RAN\UpdaterSupport\V1\HttpTransferPolicy;

$origin   = HttpTransferPolicy::normalize_origin( 'https://API.GitHub.COM:443' ); // 'https://api.github.com'
$headers  = HttpTransferPolicy::strip_auth_headers( array( 'Authorization' => 'Bearer ...', 'Accept' => 'application/json' ) );
$redirect = HttpTransferPolicy::resolve_redirect(
	'https://api.github.com/repos/acme/plugin/zipball/v1',
	'https://codeload.github.com/acme/plugin/legacy.zip/refs/tags/v1',
	array( 'https://api.github.com', 'https://codeload.github.com' ),
	array( 'https://api.github.com' )
);
// ['url' => 'https://codeload.github.com/acme/plugin/legacy.zip/refs/tags/v1', 'origin' => 'https://codeload.github.com', 'strip_auth' => true]
$wait = HttpTransferPolicy::parse_retry_after( '120', 1700000000, 300 ); // 120
```

| Method | Signature | Contract |
| --- | --- | --- |
| `normalize_origin()` | `HttpTransferPolicy::normalize_origin( string $value, bool $allow_path = false, bool $allow_ip_hosts = false ): ?string` | Normalizes an HTTPS origin (`https://host[:port]`, omitting `:443`). Rejects non-HTTPS, userinfo (including bare `@`), fragments (`#`), backslashes, control/non-ASCII bytes, URLs over `4,096` bytes (`MAX_URL_BYTES`), invalid/empty ports, and (when `$allow_path` is `false`) any path (including a trailing slash) or query string. IP literals are rejected unless `$allow_ip_hosts` is `true`. Single-label hosts such as `localhost` are always rejected. |
| `normalize_allowed_origins()` | `HttpTransferPolicy::normalize_allowed_origins( array $origins, bool $allow_ip_hosts = false ): ?array` | Normalizes a non-empty list of strict HTTPS origins (no paths or trailing slashes), failing closed (`null`) if empty or if any single entry is invalid. |
| `origin_allowed()` | `HttpTransferPolicy::origin_allowed( string $url, array $allowed_origins, bool $allow_ip_hosts = false ): bool` | Returns `true` only when `$url` is at most `MAX_URL_BYTES` (`4,096` bytes) and has a valid HTTPS origin present in the non-empty allowlist. |
| `strip_auth_headers()` | `HttpTransferPolicy::strip_auth_headers( array $headers, array $extra_names = array() ): array` | Case-insensitively strips `Authorization`, `Private-Token`, `Job-Token`, `Deploy-Token`, `Proxy-Authorization`, `Cookie`, `X-Api-Key`, `X-Auth-Token`, `X-GitLab-Token` (`SENSITIVE_HEADERS`), and any additional custom or vendor-specific credential header names passed via `$extra_names` (such as `X-Custom-Token`). Drops any header whose name is not a valid RFC 7230 token or whose value is not a control-byte-free string or non-empty list of control-byte-free strings. |
| `is_redirect_status()` | `HttpTransferPolicy::is_redirect_status( int $status ): bool` | Matches `301`, `302`, `303`, `307`, and `308`. |
| `resolve_redirect()` | `HttpTransferPolicy::resolve_redirect( string $current_url, string $location, array $allowed_redirect_origins, array $credential_origins = array(), bool $credentials_already_stripped = false, bool $allow_ip_hosts = false ): ?array` | Resolves absolute, protocol-relative, origin-relative, query-only, and relative `Location` values per RFC 3986 (including dot-segment normalization on all forms) against the non-empty redirect allowlist, while strictly rejecting empty `Location` values, `#` fragments, and URLs over `MAX_URL_BYTES` (`4,096` bytes). Returns `['url', 'origin', 'strip_auth']` or `null`. Auth stripping is monotonic: `strip_auth` is `true` once stripped, when `$credential_origins` is empty or contains any invalid entry (even on same-origin hops), or when either the current or target origin is outside `$credential_origins`. |
| `parse_retry_after()` | `HttpTransferPolicy::parse_retry_after( ?string $value, ?int $now = null, int $max_seconds = 86400 ): ?int` | Parses non-negative integer delta-seconds or exact RFC 7231 IMF-fixdate HTTP-dates, clamped to `[0, $max_seconds]`. |
| `parse_rate_limit_reset()` | `HttpTransferPolicy::parse_rate_limit_reset( ?string $value, ?int $now = null, int $max_seconds = 86400 ): ?int` | Parses non-negative Unix epoch timestamps into a delay clamped to `[0, $max_seconds]`. |

All URL, redirect location, and header parameters are annotated with `#[\SensitiveParameter]`. Callers remain responsible for transport execution, DNS/SSRF network enforcement, redirect hop-count limits, and response-size caps.

## WordPressUpdaterLock

Takes WordPress's update lock (`auto_updater.lock`) and refuses while a WordPress Core upgrade (`core_updater.lock`) is running.

```php
use RAN\UpdaterSupport\V1\WordPressUpdaterLock;

$lock  = new WordPressUpdaterLock();
$token = $lock->acquire();
try {
	// Run the update mutation while holding $token.
} finally {
	$lock->release( $token );
}
```

**What the lock doesn't stop.** It keeps out WordPress's automatic updates and other code that uses `auto_updater.lock`. It doesn't stop someone updating a plugin or theme by hand, or a WordPress Core upgrade that starts after you have the lock. On multisite, it checks `core_updater.lock` in the main network's main site options table, and when running on a secondary network (`get_current_network_id() !== get_main_network_id()`), it also checks `core_updater.lock` (plus `auto_updater.lock` defensively against other updaters writing there) in that current network's main site options table. It doesn't see a Core upgrade started from any other network, or from a subsite that isn't its network's main site, because WordPress writes the lock to that site's options table instead. The lock expires after an hour, so call `verify()` before you change files in a long job.

Construct with `new WordPressUpdaterLock( ?object $wpdb = null, ?callable $clock = null )` to inject a custom `wpdb`-compatible handle or Unix timestamp clock; both default to `$GLOBALS['wpdb']` and `time()`. On single-site installs, the class preserves `$wpdb->options`; on multisite, it uses the main network's main site options table and refuses if it can't find it.

| Constant / Method | Signature / Value | Contract |
| --- | --- | --- |
| `OPTION_NAME` / `CORE_OPTION_NAME` | `'auto_updater.lock'` / `'core_updater.lock'` | Option names read or written in the canonical options table. |
| `TIMEOUT` / `CORE_TIMEOUT` | `3600` / `900` | Lock lifetimes in seconds (1 hour for `auto_updater.lock`, 15 minutes for `core_updater.lock`, matching WordPress Core). |
| `token_timestamp()` | `WordPressUpdaterLock::token_timestamp( mixed $token ): ?int` | Parses a positive WordPress integer timestamp or 27-digit fractional RAN token without float coercion or overflow; rejects `'0'`, leading zeros, negative values, and non-strings. |
| `is_live_token()` | `WordPressUpdaterLock::is_live_token( mixed $token, ?int $now = null, int $timeout = 3600 ): bool` | Returns `true` when `$token` is valid and newer than `$now - $timeout`. Throws `InvalidArgumentException` when `$timeout` isn't positive. |
| `acquire()` | `$lock->acquire(): string` | Refuses acquisition when an unexpired or malformed `core_updater.lock` row is present in the canonical options table (or when a multi-network secondary network's main site holds an unexpired or malformed `core_updater.lock` or `auto_updater.lock` row), inserts a unique fractional `auto_updater.lock` row (`autoload = 'off'`) in the canonical table, reclaims only valid expired canonical `auto_updater.lock` rows via exact-token delete, and re-checks the Core/secondary locks after insert (rolling back on conflict). Never deletes `core_updater.lock` or secondary-network rows. |
| `release()` | `$lock->release( string $token ): bool` | Deletes `auto_updater.lock` only when `CAST(option_value AS BINARY)` matches `$token` in the token's recorded scope, then clears `auto_updater.lock` and `notoptions` from that site's object cache. Returns `true` if it removed your lock, and `false` if the stored lock was no longer yours. If row deletion succeeds but cache invalidation throws `lock_storage`, retrying `release()` on the same `WordPressUpdaterLock` object with the same token still clears the cached lock in the original site scope before returning `false`. |
| `verify()` | `$lock->verify( string $token ): bool` | Confirms `$token` is unexpired and byte-equal to the stored row in its scope. |
| `current_token()` | `$lock->current_token(): ?string` | Returns the active unexpired `auto_updater.lock` token, or `null` when absent, expired, or invalid. |

Errors throw `WordPressUpdaterLockException` with a fixed message and a closed `reason()` from `WordPressUpdaterLockException::REASONS`:

| Reason | Meaning and what to do |
| --- | --- |
| `lock_held` | `auto_updater.lock` is in use. Try again later. |
| `lock_token_invalid` | `auto_updater.lock` holds a value this class can't read. It's never removed automatically, so waiting won't help. After checking that no update is running, delete the bad option. On a multi-network install, check the options tables of both the main network's main site and the current network's main site. |
| `core_lock_held` | `core_updater.lock` is in use (less than 15 minutes old), indicating a WordPress Core upgrade is running. Try again later; this class never deletes `core_updater.lock`. |
| `core_lock_invalid` | `core_updater.lock` holds a value this class can't read. This class never deletes `core_updater.lock`; after checking that no WordPress Core upgrade is running, delete the bad option. On a multi-network install, check the options tables of both the main network's main site and the current network's main site. |
| `lock_stale_release_failed` / `lock_stale_reinsert_failed` | An expired lock couldn't be replaced. Try again. |
| `lock_storage` | The database or cache failed, so the lock may or may not have been written or removed (`is_ambiguous()` is `true`). Don't start the update. If a row was left behind, it expires after an hour. |

## WordPressDirectFilesystem

Confirms that WordPress is configured for the `direct` filesystem method without triggering interactive credential prompts.

```php
use RAN\UpdaterSupport\V1\WordPressDirectFilesystem;

$ready = WordPressDirectFilesystem::is_available( require_wordpress: true, memoize_method: true );
```

`true` means WordPress would use direct access for `wp-content`. It doesn't prove that a particular plugin or theme folder is writable.

| Method | Signature | Contract |
| --- | --- | --- |
| `is_direct_instance()` | `WordPressDirectFilesystem::is_direct_instance( mixed $filesystem ): bool` | Returns `true` only for a `WP_Filesystem_Direct` object whose `$method` is `''` or `'direct'`. |
| `is_available()` | `WordPressDirectFilesystem::is_available( bool $require_wordpress = true, bool $memoize_method = false, bool $allow_fallback_without_probe = false ): bool` | Fails closed if `FS_METHOD` is defined to a non-direct value, if `$GLOBALS['wp_filesystem']` is set to a non-direct instance, or if `get_filesystem_method()` returns anything other than `'direct'`. Loads `ABSPATH/wp-admin/includes/file.php` when needed and optionally memoizes `get_filesystem_method()` per request. When `get_filesystem_method()` is absent, `require_wordpress: false` returns `true` (if no non-direct `FS_METHOD` or `$wp_filesystem` is set), while `allow_fallback_without_probe: true` accepts explicit `FS_METHOD === 'direct'` or an initialized direct `$wp_filesystem` global. |
| `reset_cache()` | `WordPressDirectFilesystem::reset_cache(): void` | Clears the per-request `get_filesystem_method()` memoization cache (intended for isolated tests). |

## WordPressUpgraderSupport

Shared `WP_Upgrader` lifecycle helpers with `object`-typed `$upgrader` parameters so callers share `.maintenance` expiry checks, temp-backup recovery, upgrader hook cleanup, and output-buffer unwinding without adding WordPress stubs to this package.

```php
use RAN\UpdaterSupport\V1\WordPressUpgraderSupport;

$in_maintenance = WordPressUpgraderSupport::is_maintenance_active();
$theme_args     = WordPressUpgraderSupport::theme_cache_action_arguments();
$ob_level       = ob_get_level();
ob_start();
try {
	// ... run upgrader ...
} finally {
	WordPressUpgraderSupport::cleanup_upgrader_hooks( $upgrader, $theme_args );
	WordPressUpgraderSupport::clean_output_buffers( $ob_level );
}
```

| Constant / Method | Signature / Value | Contract |
| --- | --- | --- |
| `MAINTENANCE_TIMEOUT` | `600` | WordPress Core maintenance-mode expiry window in seconds (10 minutes). |
| `is_maintenance_active()` | `WordPressUpgraderSupport::is_maintenance_active( ?string $maintenance_path = null, ?int $now = null ): bool` | Checks `$maintenance_path` (or `ABSPATH . '.maintenance'` when `null`) without executing PHP. Returns `false` only when the file is positively absent in a searchable directory or `$upgrading` is at least `600` seconds old (`($now ?? time()) - $upgrading >= 600`); fails closed (`true`) when `ABSPATH` is undefined/blank, the parent directory is missing or unsearchable, `open_basedir` blocks access, the path is blank, contains a NUL byte, or uses a stream wrapper, or the marker is a symlink, non-regular file, unreadable, over 512 bytes, or malformed. |
| `restore_unscheduled_temp_backups()` | `WordPressUpgraderSupport::restore_unscheduled_temp_backups( object $upgrader, ?array $only_backup, string $installed_directory ): ?bool` | Reflects `WP_Upgrader::$temp_backups` and `$temp_restores` (walking parent classes for private Core properties) to restore moved backups not already queued in `$temp_restores`, scoped to `$only_backup` when provided so sibling bulk items are untouched. Temporarily scopes `$temp_restores` around `restore_temp_backup()` and restores the prior queue in `finally`. Returns `null` when `restore_temp_backup()` is unavailable or no matching unscheduled backup exists, `true` when restoration returned literal `true` and `restored_directory_exists( $installed_directory )` is `true`, and `false` on failure, non-`true` returns (such as `WP_Error`), or reflection/type errors. `true` doesn't prove the old files are back: WordPress also reports success when the backup folder is missing. |
| `detach_temp_backup_entry()` | `WordPressUpgraderSupport::detach_temp_backup_entry( object $upgrader, ?array $only_backup, bool $delete ): void` | Removes `$only_backup` (or all entries when `null`) from `WP_Upgrader::$temp_backups` while preserving sibling entries. When `$delete` is `true` and the matching entry was present, runs `delete_temp_backup()` scoped to the detached entry before writing back only the remaining entries. Swallows best-effort cleanup errors. |
| `restored_directory_exists()` | `WordPressUpgraderSupport::restored_directory_exists( string $installed_directory ): bool` | Trims trailing separators and `/.` segments, clears stat cache, and returns `true` only when the local path exists as a non-symlink directory (`is_dir() && ! is_link()`). Rejects empty/root paths, NUL bytes, and stream-wrapper URIs. |
| `theme_cache_action_arguments()` | `WordPressUpgraderSupport::theme_cache_action_arguments(): ?int` | Reads the `accepted_args` integer of `wp_clean_themes_cache` at priority `9` on `$GLOBALS['wp_filter']['upgrader_process_complete']` when it is a `WP_Hook`, or returns `null`. |
| `cleanup_upgrader_hooks()` | `WordPressUpgraderSupport::cleanup_upgrader_hooks( object $upgrader, ?int $theme_cache_args = null ): void` | Detaches `Plugin_Upgrader` (`deactivate_plugin_before_upgrade`, `active_before`, `delete_old_plugin`, `active_after`, `check_package`) or `Theme_Upgrader` (`current_before`, `current_after`, `delete_old_theme`, `check_package`, `check_parent_theme_filter`) filters when callable on `$upgrader`, and either removes or re-registers priority-9 `wp_clean_themes_cache` using `$theme_cache_args`. Does not remove `wp_clean_plugins_cache`. For `Theme_Upgrader`, call `theme_cache_action_arguments()` before the run and pass its result, or an existing priority-9 hook is removed. No-op for other objects or when WordPress hook functions are absent. |
| `clean_output_buffers()` | `WordPressUpgraderSupport::clean_output_buffers( int $target_level ): void` | Unwinds nested removable output buffers (`PHP_OUTPUT_HANDLER_REMOVABLE`) down to `max( 0, $target_level )`, stopping cleanly without notices if a non-removable buffer is reached or `ob_end_clean()` returns `false`. |

## Copying helpers into your own namespace

If you copy these files into your own package under another namespace, you can check your copies against the version you installed. `tests/fixtures/source-manifest.php` lists the SHA-256 and the size in bytes of every PHP file in `src/`. Composer's normal install leaves out `tests/`. To get this file, install from source (`composer reinstall rocketsarenostalgic/updater-support --prefer-source`) or clone the repository at the same tag.

1. Check each file in the installed package's `src/` against the manifest.
2. In each file, replace `RAN\UpdaterSupport\V1` with your own namespace. It appears exactly once.
3. Compare the result with your copy, byte for byte.

This shows that your copy matches the version you installed. It doesn't tell you whether there's a newer one.

## Where next

- [Archives](archives.md): `ArchiveSafety`, `ZipArchiveInspector`, and `TemporaryArchive` for ZIP validation, checked inspection, and custody.
- [Package folders](package-folders.md): `PackageDirectory` and `RepositoryRelativePath`.
- [Failure text](failure-text.md): screen failure messages before displaying or logging them.
