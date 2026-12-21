# Helpers

**Updater support technical documentation** · Rockets Are Nostalgic

---

This page is for developers using the library's standalone helpers for WordPress plugin and theme headers, PHP and WordPress runtime versions, plugin file identifiers, local file metadata, version-control working copies, Git reference syntax, webhook authority matching, and HTTP transfer policy.

Every class here is stateless, lives under `RAN\UpdaterSupport\V1`, and runs without WordPress or network access.

| If you need to | Use |
| --- | --- |
| Read plugin or theme headers from bytes or a local file | [WordPressHeaders](#wordpressheaders) |
| Normalize observed PHP or WordPress versions for comparison | [RuntimeVersion](#runtimeversion) |
| Check a relative WordPress plugin file identifier | [PluginFileIdentifier](#pluginfileidentifier) |
| Read fresh native `lstat()` metadata for a local regular file | [RegularFileStat](#regularfilestat) |
| Check whether a target folder is a version-control working copy | [TargetWorkingCopy](#targetworkingcopy) |
| Validate a named Git branch or tag reference | [GitReferenceSyntax](#gitreferencesyntax) |
| Match a verified webhook delivery against authorized profiles | [WebhookAuthorityMatcher](#webhookauthoritymatcher) |
| Validate HTTPS origins, strip auth headers, resolve redirects, and parse retry delays | [HttpTransferPolicy](#httptransferpolicy) |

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

### Rules and limits

- Pass `$labels` as `[result_key => on_disk_label]` (matched case-insensitively).
- Scans only the first `MAX_BYTES` (8,192 bytes). Handles `CR` and `CRLF` line endings, WordPress comment prefixes and closing `*/` or `?>` tags, and compact `<?php/**` or `<?/**` openings. Matches WordPress Core's `get_file_data()` by not stripping a leading UTF-8 BOM.
- Absent labels are omitted from the returned array. Empty header values yield `['']`, `'0'` is kept, and duplicate occurrences stay in file order.
- Both methods throw `RuntimeException` if the underlying PCRE scan fails, rather than returning partial or empty results.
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
| `is_valid()` | `PluginFileIdentifier::is_valid( string $value ): bool` | Non-empty, ends in `.php` (case-insensitive), every `/`-separated segment starts with an ASCII letter or digit and contains only `[A-Za-z0-9._-]`, no trailing dot, and no Windows reserved device name (`con`, `prn`, `aux`, `nul`, `com1`–`com9`, `lpt1`–`lpt9`, with or without a dot extension, ASCII case-insensitive). |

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

Checks whether a local target folder directly contains a version-control working-copy marker.

```php
use RAN\UpdaterSupport\V1\TargetWorkingCopy;

$is_vcs = TargetWorkingCopy::is_working_copy( '/path/to/installed/plugin' ); // bool
```

`TargetWorkingCopy::is_working_copy( string $folder ): bool` checks directly inside `$folder` for `.git`, `.svn`, `.hg`, or `.bzr` (files, directories, or symlinks, including dangling links). It returns `false` before calling the filesystem for empty paths, paths with NUL bytes, or stream-wrapper URIs (`scheme://` or case-insensitive `data:`). It does not walk ancestor directories.

## GitReferenceSyntax

Validates a named Git branch or tag reference against Git's [ref-format rules](https://git-scm.com/docs/git-check-ref-format) plus product bounds.

```php
use RAN\UpdaterSupport\V1\GitReferenceSyntax;

GitReferenceSyntax::is_valid_named_reference( 'release/v1.2.3' ); // true
GitReferenceSyntax::is_valid_named_reference( 'main.lock' );      // false
GitReferenceSyntax::is_valid_named_reference( '-main' );          // false
```

`GitReferenceSyntax::is_valid_named_reference( string $reference ): bool` enforces:

- non-empty, no leading or trailing whitespace, and at most `GitReferenceSyntax::MAX_REFERENCE_BYTES` (`255` bytes),
- not `@`,
- no leading `-` or `/`, no trailing `/` or `.`,
- no `..`, `@{`, or `//`,
- no ASCII control bytes (`0x00`–`0x1F`, `0x7F`), space (`0x20`), or `~ ^ : ? * [ \ %`,
- no `/`-separated segment that is empty, starts with `.`, or ends with `.lock` (ASCII case-insensitive),
- valid UTF-8 with no Unicode control, format, or line/paragraph separator characters (`\p{Cc}`, `\p{Cf}`, `\p{Zl}`, `\p{Zp}`), matching `ArchiveSafety::path_failure()`.

Valid non-ASCII UTF-8 branch names (for example `feature/café` or `release/日本語-1.0`) are accepted within the 255-byte limit. Sequences that include invisible format characters (such as bidi overrides or ZWJ-joined emoji like `feat/👩‍💻`) are rejected by `\p{Cf}`.

## WebhookAuthorityMatcher

Matches a verified webhook delivery's repository authority ID and repository locator against non-secret authorized profile rows, or compares two repository locators.

**Verify provider identity and webhook signatures before calling this class.** `WebhookAuthorityMatcher` checks authorization scope only—it does not verify HMAC signatures, secrets, or provider identity. Pass only non-secret canonical profile metadata (`scope`, `target`, `authority_id`).

```php
use RAN\UpdaterSupport\V1\WebhookAuthorityMatcher;

$profiles = array(
	array(
		'scope'        => 'owner',
		'target'       => 'acme',
		'authority_id' => '',
	),
	array(
		'scope'        => 'repository',
		'target'       => 'acme/plugin',
		'authority_id' => 'repo-authority-123',
	),
);

$authorized   = WebhookAuthorityMatcher::matches_authorized_profiles( $profiles, 'repo-authority-123', 'acme/plugin' ); // true
$same_locator = WebhookAuthorityMatcher::repository_target_matches( '/Acme/Plugin/', 'acme/plugin' );                   // true
```

| Method | Signature | Rules |
| --- | --- | --- |
| `matches_authorized_profiles()` | `WebhookAuthorityMatcher::matches_authorized_profiles( array $profiles, string $repository_authority_id, string $repository ): bool` | Fails closed (`false`) if `$repository_authority_id` is empty, even for `owner`-scoped profiles. Skips malformed rows or rows missing string `scope`, `target`, or `authority_id` keys. For `scope` `'owner'` (trimmed, case-insensitive), trims whitespace and `/` from `target`, lowercases ASCII, and compares non-empty `target` to the lowercased owner segment of `$repository` (after trimming `/` from `$repository`). For `scope` `'repository'`, compares non-empty `authority_id` against `$repository_authority_id` with `hash_equals()` (ignoring `target`, so renames still match). Unknown scopes are ignored. |
| `repository_target_matches()` | `WebhookAuthorityMatcher::repository_target_matches( string $target, string $repository_locator ): bool` | Trims leading and trailing `/` (not whitespace) from both strings and compares ASCII case-insensitively with `strcasecmp()`. |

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
| `strip_auth_headers()` | `HttpTransferPolicy::strip_auth_headers( array $headers, array $extra_names = array() ): array` | Case-insensitively strips `Authorization`, `Private-Token`, `Job-Token`, `Deploy-Token`, `Proxy-Authorization`, `Cookie`, and any additional vendor-specific header names passed via `$extra_names` (such as `X-Api-Key`). Drops any header whose name is not a valid RFC 7230 token or whose value is not a control-byte-free string or non-empty list of control-byte-free strings. |
| `is_redirect_status()` | `HttpTransferPolicy::is_redirect_status( int $status ): bool` | Matches `301`, `302`, `303`, `307`, and `308`. |
| `resolve_redirect()` | `HttpTransferPolicy::resolve_redirect( string $current_url, string $location, array $allowed_redirect_origins, array $credential_origins = array(), bool $credentials_already_stripped = false, bool $allow_ip_hosts = false ): ?array` | Resolves absolute, protocol-relative, origin-relative, query-only, and relative `Location` values per RFC 3986 (including dot-segment normalization on all forms) against the non-empty redirect allowlist, while strictly rejecting empty `Location` values, `#` fragments, and URLs over `MAX_URL_BYTES` (`4,096` bytes). Returns `['url', 'origin', 'strip_auth']` or `null`. Auth stripping is monotonic: `strip_auth` is `true` once stripped, when `$credential_origins` is empty or contains any invalid entry (even on same-origin hops), or when either the current or target origin is outside `$credential_origins`. |
| `parse_retry_after()` | `HttpTransferPolicy::parse_retry_after( ?string $value, ?int $now = null, int $max_seconds = 86400 ): ?int` | Parses non-negative integer delta-seconds or exact RFC 7231 IMF-fixdate HTTP-dates, clamped to `[0, $max_seconds]`. |
| `parse_rate_limit_reset()` | `HttpTransferPolicy::parse_rate_limit_reset( ?string $value, ?int $now = null, int $max_seconds = 86400 ): ?int` | Parses non-negative Unix epoch timestamps into a delay clamped to `[0, $max_seconds]`. |

All URL, redirect location, and header parameters are annotated with `#[\SensitiveParameter]`. Callers remain responsible for transport execution, DNS/SSRF network enforcement, redirect hop-count limits, and response-size caps.

## Consumer matrix and pre-1.0 boundary

Verified across current `main` of `ran-booster`, `ran-wp-release-updater` (inlined via `src/Dependency/`), `ran-wp-branch-updater`, `ran-booster-github`, and `ran-booster-bitbucket`:

| Class | Active consumers (`main`) | Pre-1.0 boundary status |
| --- | --- | --- |
| `ArchiveSafety` | `ran-booster`, `ran-wp-release-updater`, `ran-wp-branch-updater` | Core shared kernel |
| `FailureText` | `ran-booster`, `ran-wp-release-updater`, `ran-wp-branch-updater` | Core shared kernel |
| `PackageDirectory` | `ran-booster`, `ran-wp-release-updater`, `ran-wp-branch-updater` | Core shared kernel |
| `PluginFileIdentifier` | `ran-booster`, `ran-wp-release-updater`, `ran-wp-branch-updater` | Core shared kernel |
| `TargetWorkingCopy` | `ran-booster`, `ran-wp-release-updater`, `ran-wp-branch-updater` | Core shared kernel |
| `WordPressHeaders` | `ran-booster`, `ran-wp-release-updater`, `ran-wp-branch-updater` | Core shared kernel |
| `RegularFileStat` | `ran-wp-release-updater`, `ran-wp-branch-updater` | Core shared kernel |
| `RuntimeVersion` | `ran-wp-release-updater`, `ran-wp-branch-updater` | Core shared kernel |
| `RepositoryRelativePath` | `ran-wp-release-updater`, `ran-wp-branch-updater`, `ran-booster-github` | Core shared kernel |
| `InvalidRepositoryPathException` | `ran-wp-release-updater` (direct); also thrown by `RepositoryRelativePath` and wrapped by `PackageDirectory` in `ran-booster`, `ran-wp-branch-updater`, and `ran-booster-github` | Core shared kernel |
| `TemporaryArchive` | `ran-booster` (`ExtensionInstaller`) | Active Booster consumer; retained |
| `TemporaryArchiveException` | `ran-booster` (`ExtensionInstaller`, `BranchArchiveTransfer`) | Active Booster consumer; retained |
| `HttpTransferPolicy` | Slated for `ran-wp-release-updater` and `ran-wp-branch-updater` after `1.0.0-beta.19` | Shared HTTP policy primitive |
| `GitReferenceSyntax` | 0 callers on `main` (`ran-booster` and providers still import `RAN\RepositoryProvider\GitReferenceSyntax`) | Pre-1.0 disposition pending: wire Booster Core/providers or retire before `1.0.0` |
| `WebhookAuthorityMatcher` | 0 callers on `main` | Pre-1.0 disposition pending: wire providers or retire before `1.0.0` |

## Downstream source-sync manifest

The exported fixture `tests/fixtures/source-manifest.php` records the canonical namespace (`RAN\UpdaterSupport\V1`) and the sorted SHA-256 digest and byte size of every canonical `src/*.php` file, and CI enforces that every `src/*.php` file uses LF line endings and declares the canonical namespace string exactly once so namespace rewriting stays deterministic.

Because rewriting the namespace changes a file's SHA-256 digest and byte count, consumers that inline copies under a private namespace (such as `ran-wp-release-updater`'s `src/Dependency/` tree) verify parity with their installed/pinned tag by hashing the canonical `vendor/.../src/*.php` source against `tests/fixtures/source-manifest.php` before rewriting (or reversing the single-namespace declaration before hashing) and comparing the rewritten output byte-for-byte. This proves exact parity with the installed package tag; it does not check whether a newer upstream tag has been released.

## Where next

- [Archives](archives.md): `ArchiveSafety` and `TemporaryArchive` for ZIP validation and custody.
- [Package folders](package-folders.md): `PackageDirectory` and `RepositoryRelativePath`.
- [Failure text](failure-text.md): screen failure messages before displaying or logging them.
