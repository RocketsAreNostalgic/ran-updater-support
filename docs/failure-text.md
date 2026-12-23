# Failure text

**Updater support technical documentation** · Rockets Are Nostalgic

---

This page is for developers deciding whether an error message, provider diagnostic, or log field is safe to show to an operator or write to a log. It explains how to pick a `FailureText` mode, what gets dropped (including harmless text), what passes through, and how the cross-package test corpus works.

`FailureText` is shared by Core and both updaters so a string cannot pass in one package and fail in another. It has no state, performs no I/O, and does not depend on WordPress.

## Common usage

```php
use RAN\UpdaterSupport\V1\FailureText;

$detail   = FailureText::strict( 'Header check failed (3 of 5)', 64 );
// 'Header check failed (3 of 5)'

$dropped  = FailureText::strict( 'Token expired', 64 );
// null (dropped by strict prose rules)

$sentence = FailureText::display( 'Check the token permissions and organization approval.', 512 );
// 'Check the token permissions and organization approval.'

$id       = FailureText::identifier( 'gh.credential.valid' );
// 'gh.credential.valid'

$commit   = FailureText::commit_id( 'da39a3ee5e6b4b0d3255bfef95601890afd80709' );
// 'da39a3ee5e6b4b0d3255bfef95601890afd80709'

// Validating sink: reject text that would be trimmed or truncated rather than silently cutting it.
$text     = 'Plugin Name';
$is_exact = FailureText::strict( $text, 255 ) === $text; // true
```

## Which mode should I choose?

Pick the mode by where the text comes from. All modes share secret-shape screening; they differ in what ordinary text they admit.

| Method | Input source | What it admits | Length bound | Typical uses |
| --- | --- | --- | --- | --- |
| `FailureText::strict( ?string $text, int $max_length ): ?string` | Untrusted free-text detail from a foreign package or remote source | Printable ASCII that passes every shape rule **and** the prose credential-word rules | Caller supplies `1` to `MAX_INPUT_LENGTH` (updaters use `64`–`120`) | Updater failure details; any log value that is not a closed ID or commit ID |
| `FailureText::display( ?string $text, int $max_length ): ?string` | Curated sentences authored by Core or a provider | Printable UTF-8 that passes shape screening, with space-delimited `/` separators allowed | Caller supplies `1` to `MAX_INPUT_LENGTH` (Core uses `255`–`512`) | Provider diagnostics, webhook remediation, activity messages |
| `FailureText::identifier( ?string $text ): ?string` | Closed diagnostic ID or reason code | Exact `[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*` that passes shape screening; never truncated | Fixed `MAX_IDENTIFIER_LENGTH` (`96` bytes) | Reason codes and diagnostic IDs such as `token_expired`, `gh.credential.valid`, `github-fine-grained-pat-v1` |
| `FailureText::commit_id( ?string $text ): ?string` | Resolved Git commit ID | Exactly 40 or 64 lowercase hex digits; no surrounding text or whitespace | Fixed (`40` or `64` bytes) | Resolved commit IDs recorded in Core's log |

| Constant | Value | Meaning |
| --- | --- | --- |
| `FailureText::MAX_INPUT_LENGTH` | `4096` | Maximum input length and maximum `$max_length` bound in bytes. |
| `FailureText::MAX_IDENTIFIER_LENGTH` | `96` | Maximum byte length accepted by `identifier()`. |

**Never pass foreign or remote text to `display()`.** `display()` omits the prose credential-word rules only because you vouch that the sentence is curated fixed text. An HTTP response body, exception message, `WP_Error` message, header value, or publisher string must go through `strict()`—or be replaced with a closed reason code.

**Never pass untrusted text to `identifier()`.** Its grammar admits any all-lowercase word up to 96 bytes (while still blocking token prefixes, digests, hex runs, mixed tokens, and 25+ character runs).

**Some real codes don't pass `identifier()`.** A code that contains a digest name, a token prefix, or a WordPress path word is dropped, such as `artifact_sha256`, `npm_x`, or `wp-content`. Compare codes like those with your own fixed list instead.

## Core screening rules and guarantees

- **Screen first, then bound.** The entire input is screened before cutting to `$max_length` bytes. A secret past or straddling the cut drops the whole text.
- **Drop whole, never redact.** Any match returns `null`. Nothing is masked, rewritten, or partly kept. The only edits on accepted text are trimming leading/trailing ASCII spaces and cutting to `$max_length`.
- **Re-screen after cutting.** If cutting creates a hostile shape (for example, `a passenger rides` cut to 6 bytes becomes `a pass` in `strict()`, or a cut exposes a six-group application password shape in either mode), the cut is dropped and `null` is returned.
- **Closed failure behavior.** All four methods accept `?string` and return `null` for `null` (other types fail under `strict_types`). Empty or space-only text, inputs over 4,096 bytes, and `$max_length` outside `1..4096` all return `null`.
- **Byte bounds and UTF-8.** `strict()` and `identifier()` output printable ASCII only. `display()` cuts by bytes, strips any incomplete trailing UTF-8 code point, trims trailing ASCII spaces, and returns `null` if nothing fits.
- **Unicode in `display()`.** Translated prose and typographic punctuation pass. Malformed UTF-8, Unicode Other characters (`\p{C}`, including controls and format characters), and line or paragraph separators (`\p{Zl}`, `\p{Zp}`) are rejected. Shape matching treats Unicode space separators (`\p{Zs}`) as ASCII spaces while preserving them in returned text. A `/` is allowed only with space on both sides and non-empty text on both sides.
- **Engine failures fail closed.** Any PCRE failure (such as hitting a backtrack or JIT stack limit) drops the whole text and returns `null`.
- **Not a proof of safety.** Screening works by shape. Still prefer fixed reason codes, and escape returned text for its output context. A caller that needs a narrower charset (such as the branch updater) checks the whole text before calling `FailureText`. Checking the result isn't enough, because the end may already have been cut off.
- **Language stance.** Use `display()` for curated translations and keep closed reason codes so callers can provide translated fallbacks. The prose credential-word rules in `strict()` cover English terms and selected variants.

## What gets dropped?

A string is dropped when any rule below matches. Rule names match the identifiers checked by `tests/failure-text-mutation.php`.

### Shape rules (all modes)

| Group | What is dropped | Rule names |
| --- | --- | --- |
| Characters | Anything outside printable ASCII (`0x20`–`0x7E`) in `strict()` and `identifier()`; anything outside printable UTF-8 (or any `\p{C}`, `\p{Zl}`, `\p{Zp}`) in `display()`. | `printable_ascii_only`, `printable_utf8_only` |
| Markup | `<`, `>`, `&`, `{`, `}`, `[`, `]`, `` ` ``, `\|`, and `;` directly followed by non-whitespace (`a;b`; a `;` before space or at end of string passes as prose punctuation). | `angle_bracket`, `ampersand`, `bracket_or_brace`, `backtick`, `pipe`, `semicolon` |
| Assignments | Any `=` (query strings, `name=value`, `sha256=`, DSNs). | `equals` |
| Userinfo | Any `@` (email, `git@host:`, URL userinfo) and any `%XX` hex escape (`%40`, `%2e`). | `at_sign`, `percent_escape` |
| URLs | `:` or `?` attached to the next non-whitespace character (except clock times below); or a scheme word (`http`, `https`, `ftp`, `ftps`, `sftp`, `ssh`, `ws`, `wss`, `ldap`, `ldaps`, `smb`, `javascript`, `vbscript`, `mailto`, case-insensitive) followed by optional spaces and `:`. | `colon_attached`, `question_attached`, `url_scheme_word` |
| Paths and cookies | Any `/` in `strict()` (or `/` without space and text on both sides in `display()`); any `\` or `~`; `wp-content`, `wp-admin`, `wp-includes`, `.htaccess`, `.htpasswd`, `public_html`; session cookies `wordpress_logged_in`, `wordpress_sec`, `wordpress_test_cookie`, `wp-settings-`, `phpsessid`; private key markers `private key` (with optional space, `_`, `.`, or `-`), `-----begin`, `ssh-rsa`, `ssh-dss`, `ssh-ed25519`. | `slash`, `display_slash_policy`, `backslash`, `tilde`, `wordpress_path_word`, `session_cookie_name`, `private_key_material` |
| Credential header names | Known credential headers directly followed by optional spaces and `:` (case-insensitive): `Authorization`/`Authorisation`, `Proxy-Authorization`/`Proxy-Authorisation`, `WWW-Authenticate`, `api-key`, `Private-Token`, `Cookie`, `Set-Cookie`, `X-WP-Nonce`; and any `x-` header whose name contains `key`, `token`, `secret`, `auth`, `password`, or `signature` followed by optional spaces and `:`. | `credential_header_name`, `credential_header_generic` |
| Bearer or Basic tokens | `Bearer` or `Basic` (case-insensitive) followed by whitespace and at least 4 characters from `[A-Za-z0-9+/=._~-]` containing at least one digit, uppercase letter, `+`, `/`, or `=` (for example `Bearer abc1`, `Basic dXNlcjpwYXNz`). `Basic information` and 3-character `Bearer ab1` pass `display()`. | `bearer_basic_token` |
| WordPress Application Passwords | Six space-separated groups of four ASCII letters or digits (`abcd efgh ijkl mnop qrst uvwx`). | `wordpress_app_password` |
| Token prefixes | Anywhere in the text (even embedded, except `sk-` which requires a non-alphanumeric boundary before it): case-insensitive `gh[pousr][_-]`, `github_pat_`, `glpat-`, `gldt-`, `glrt-`, `glcbt-`, `glptt-`, `glsoat-`, `xox[abprs]-`, `xapp-`, `npm_`, `(sk\|pk\|rk)_(live\|test)_`, `sk-`, `shpat_`, `shpca_`, `shppa_`, `shpss_`, `dop_v1_`; case-sensitive `AKIA`, `ASIA`, `AROA`, `AIDA`, `ABIA`, `ACCA`, `AGPA`, `ANPA`, `ANVA`, `APKA`, `eyJ`, `ATBB`, `ATCTT3`, `ATATT3`, `AIza`, `ya29.`. | `prefix_github`, `prefix_gitlab`, `prefix_slack`, `prefix_npm`, `prefix_payment`, `prefix_aws`, `prefix_jwt`, `prefix_bitbucket`, `prefix_google`, `prefix_other_vendor` |
| Digests | Prefixes `sha` + optional space/`_`/`-` + digit, `md5`, `blake2` (not preceded by a letter/digit); 32+ hex digits once all non-alphanumerics are removed (also catches UUIDs); 16+ hex digits inside one word once punctuation is removed. | `digest_prefix`, `hex_run`, `hex_word` |
| Long or dense tokens | A 32+ character word (punctuation removed) containing a digit or uppercase letter; any run of 25+ ASCII letters and digits; after removing punctuation and splitting on spaces, a single 16–23 character word containing a digit, uppercase letter, **and** lowercase letter; or consecutive `< 32`-character chunks that each mix letters and digits (or lowercase then uppercase) totaling 20+ characters across 2+ chunks or 24+ in one chunk. | `long_mixed_run`, `long_word`, `dense_chunks` |

Lowercase `snake_case` codes such as `plugin_update_fatal_error_rollback_successful` pass because their underscores split them into short parts and they contain no digit or uppercase letter.

### Clock-time exemption from `colon_attached`

`HH:MM` and `HH:MM:SS` (1- or 2-digit hour `0`–`23`, 2-digit minutes and seconds `00`–`59`), optionally followed by `Z` or a UTC offset (`+00:00`, `+0000`, `-05:30`), are exempt from `colon_attached`, including directly after the `T` of an ISO date (`2026-08-13T12:00:00Z`).

The time must not follow a letter, digit, colon, slash, dot, plus, or hyphen (except `YYYY-MM-DDT`), and must not be followed by a letter, digit, colon, or slash. Look-alikes such as `12:30pm`, `12:00:00:00:00`, `2026-08-13 12:00:00:abc`, `x:12:34`, `password:12:34`, `1:2:3:4`, `aa:bb:cc:dd`, MAC addresses, and IPv6 addresses are still dropped.

### Prose credential rules (`strict()` only)

| Rule type | What is dropped in `strict()` | Rule names |
| --- | --- | --- |
| Credential words beside other text | `password`/`passw0rd`, `passwd`, `pwd`, `passphrase`, `passcode`, `secret`, `token`, `api key` (with space, `_`, `.`, `-`, or joined), `authorization`/`authorisation`, `signature`, `nonce`, `cookie`, `credential`, `passwort`, `jwt`, `pass`, `pw`, `auth`, `access key` (with space, `_`, `-`, or joined) — plus plurals where applicable — whenever any other text appears before or after them. Matches inside longer words (`usertoken`, `client_secret`) but not before another letter (`tokenizer`). The lone word on its own (`token`, `api keys`, `Passwords`) passes. | `credential_password`, `credential_secret`, `credential_token`, `credential_api_key`, `credential_authorization`, `credential_signature`, `credential_nonce`, `credential_cookie`, `credential_generic`, `credential_other` |
| Credential phrases and schemes | `Bearer` or `Basic` followed by whitespace and any non-whitespace character; or `key is` / `pin is` (dropped even on their own, with no other text). | `bearer_or_basic`, `credential_phrase_is` |

## What harmless text is dropped too?

`FailureText` chooses false positives over false negatives. A leaked credential or server path is a security failure; a dropped benign sentence only falls back to the caller's fixed reason code. Do not rely on these benign shapes surviving:

- **Attached punctuation and slashes:** `TCP/IP`, `and/or`, `owner/repository`, `R&D`, `a=b`, `[error]`, `a;b`, `Error:x`, `what?now`, `ratio 3:1`, `12:30pm`, `12:00: done`.
- **Header-shaped prose:** sentences that place a credential header name directly before a colon, such as `Cookie: theme is dark` or `Set a cookie: it expires soon` (`Key: choose one.` passes).
- **Credential-word phrases in `strict()`:** `Webhook signature missing`, `Token expired`, `Missing token`, `Invalid password.`, `token_expired`, `signature_invalid`, `Basic information`, `A Basic plan`. Use `display()` for curated sentences and `identifier()` for reason codes.
- **Words ending in a credential stem in `strict()`:** `bypass`, `compass`, `overpass`, `underpass`, `trespass`, `encompass`, `surpass`, `OAuth`, and `1password` drop in `strict()` even alone because `pass`, `auth`, and `password` match at the end of the word. Words where a letter follows the stem (`passenger`, `tokenizer`, `secretary`) still pass.
- **Token-prefix collisions and long runs:** any 25+ character run of ASCII letters and digits; any text containing `AKIA`, `ASIA`, `eyJ`, or `npm_` (such as `ASIAN`); words ending in `ghs-` or `ghr-` (such as `doughs-`); 16+ digit numbers; consecutive CamelCase or alphanumeric chunks totaling 20+ characters (`WordPress WooCommerce JetPack`); and six consecutive four-letter words (`this that with from they have`).
- **Curated text with hostile shapes:** translated messages in `display()` still drop if they contain attached slashes, markup, or quoted token prefixes.
- **Non-ASCII text** in `strict()` or `identifier()`.

Kept on purpose: `;` before a space or at the end of text, bare filenames such as `wp-config.php`, short 7–15 character hex commit IDs, plain prose, lowercase `snake_case` codes, and ordinary version numbers. SQL keywords are not a rule: SQL data payloads already trip `=` or attached `;`, and blocking words like `update` or `select` would break normal messages without preventing credential leaks.

## What is not caught?

- **Bare hostnames, IP addresses, and filenames** without `/`, `:`, or `@` (such as `db.internal`, `192.168.0.1`, `wp-config.php`). Shape rules detect paths and URLs by their separators, not by name.
- **Short or low-contrast random tokens:**
  - Under 16 characters: no length or chunk rule triggers (only an accidental token prefix or credential-word match catches it).
  - 16 to 23 characters, mixed case and digits: caught when the token contains a digit, an uppercase letter, **and** a lowercase letter (or is all hex). Random `[0-9A-Za-z]` tokens that omit one of those three character classes still pass. In a 2,000-sample random check per length under `strict()`, roughly 94% were caught at 16 characters and 98% at 23 characters, reaching 100% by 24 characters; treat those figures as empirical estimates, not guarantees.
  - 16 to 23 characters, lowercase letters and digits with no uppercase: passes unless all hex (`[0-9a-f]{16}`) or matching a prefix/word.
  - Lowercase letters only: passes below 25 characters, and at any length when split by separators into parts under 25 characters.
- **Unlisted vendor tokens and custom encodings** that do not match any named prefix or token shape.

## Allowing commit IDs

`strict()` and `display()` always drop 40- and 64-character hex strings because they look like digests. `FailureText::commit_id( ?string $text ): ?string` is a separate opt-in for fields known to hold a resolved Git commit ID.

It returns `$text` only when it is **exactly** 40 or 64 lowercase hex characters (`[0-9a-f]`) with no prefix, trailing newline, or whitespace. Everything else returns `null`. It never relaxes `strict()` or `display()`. Shorter identifiers such as 32-digit correlation IDs remain local checks in Core.

## Cross-package corpus contract

`tests/fixtures/failure-text-corpus.php` is the shared development fixture that keeps Core and both updaters aligned. It is never loaded in production. It returns six maps of unique label to string:

| Map | Contract |
| --- | --- |
| `hostile` | Dropped (`null`) by both `strict()` and `display()` at every bound from `1` to `4096`. |
| `strict_only` | Dropped by `strict()`, returned unchanged by `display()`. |
| `display_only` | Returned unchanged by `display()`, dropped by `strict()`. |
| `benign` | Returned unchanged by both modes at bound `4096`; at smaller bounds returns the exact trimmed prefix if that prefix still screens clean, or `null` if the cut forms a hostile shape. |
| `identifiers` | Returned unchanged by `identifier()`. |
| `not_identifiers` | Dropped by `identifier()`. |

Consumers load this fixture in their own test suites and assert all six maps against their copy of `FailureText`. Composer's normal install leaves out `tests/`; install from source (`composer reinstall rocketsarenostalgic/updater-support --prefer-source`) or clone the repository at the same tag to read this file and `tests/fixtures/archive-safety.php`. Run `composer test:failure-text` for the corpus and deterministic property tests, and `composer test:failure-text-mutation` to confirm every rule and guard is still covered by the corpus.

## Where next

- [Reporting failures](failure-reporting.md): step-by-step maintainer guide for adding rules or corpus entries.
- [Archives](archives.md): closed reason codes for ZIP validation and temporary archives.
- [Contributing](../CONTRIBUTING.md): running the failure-text and mutation test suites locally.
