# Agent guidance

This is the independent `rocketsarenostalgic/updater-support` Composer library. Keep committed
files suitable for public distribution. Shared utilities need concrete consumers
with equivalent behavior; keep updater orchestration in its owning package.

## Critical: nothing from a local machine goes public

Treat everything on GitHub as public: PR and issue titles and bodies, comments, reviews, commit
messages, branch names, release notes, source, and docs. Editing a post doesn't remove the old text.

- **Never include** a real path from your machine (`/Users/...`, `/home/<name>/...`, `C:\...`,
  `file://...`, a worktree, or a temporary folder), a computer or login name (GitHub usernames are
  fine), a local site's name or URL (plain `localhost` is fine), or a link that only opens on one
  machine (`t3-thread://...`). This includes pasted commands, test output, and screenshots.
- **Write instead** a path inside the repository, or `/path/to/ran-updater-support` if it has to be
  absolute. To link to a file, use its full `https://github.com/...` address at a commit.
- **Check before you commit or post.** Search the exact text for your home folder, login name, and
  local site names, then run this on it:

  ```sh
  grep -nE '/Users/|/home/|file://|t3-thread:|Local( |%20)Sites|/private/tmp|/var/folders|[A-Za-z]:\\|\.local([^[:alnum:]_-]|$)'
  ```

  Don't go ahead until every match is gone or is a made-up example. Reviewers check the PR's title,
  body, comments, and commit messages as well as the diff.
- **If something is already public,** edit the post, or fix the file in a new commit. Never rewrite
  pushed history. Then tell the owner. Pass this rule on to every agent you brief.

## RAN quality profile and workflow

This repository uses the RAN `php-library` quality profile. PHP coding and compatibility ancestry
comes from `rocketsarenostalgic/coding-standards` through `RANWordPressLibrary` (`^2.0`, locked to
`v2.0.0`). `RANOwnedMethods` applies across all first-party PHP, including tests: owned methods use
ASCII `snake_case` even in derived/implementing classes, and required external signatures use
justified method-local suppressions (`composer test:standards` enforces this).

Keep package identity and applicability local: the `RAN\UpdaterSupport\V1` namespace, PHP `^8.2`
support range, source paths, tests, and any narrow exceptions belong in this repository. Do not copy
shared rules back into local configuration and do not add a WordPress-version floor unless this
package actually claims one.

- **Worktree & checkout hygiene:** Do not create unrequested clones, extra worktrees, or
  stacked/accumulator branches; report unexpected local worktrees or branches without reusing,
  switching to, or deleting them. A PR reviewer may use one temporary `git worktree add --detach`
  outside this repository and any WordPress site tree (no commits or branches) and must remove it
  when done.
- **Local gates:** Run `composer check` before committing and retain consumer contract fixtures.
  `composer check` covers strict manifest validation, PHP syntax lint (`composer lint:syntax`),
  shared PHPCS/PHPCompatibility (`composer standards` / `composer standards:fix`), level-8
  production and maintained-PHP analysis (`composer analyze`), and the package's contract and
  release workflow tests (`composer test`).
- **Maintained PHP analysis & standards guards:** `phpstan.neon` isolates production inference while
  `phpstan-maintained.neon` discovers all maintained PHP from the repository root (excluding only
  root dependencies, Git metadata, and disposable `.workspaces`); executed PHP from shell/Node tests
  belongs in directly analyzed helpers rather than literal inline-code/STDIN invocations. The
  coverage guard verifies both populations, level 8, stubs, and suppression inventory (retaining
  only the three exact locked-PHPStan internal-API annotations in the guard). `test:standards`
  rejects file ignores, ancestor/legacy/inline-config directives, conditional PHPCS/PHPCBF
  attributes, rule-local path selectors, and CLI sniff-selector overrides; persistent disables are
  limited to the three line-2 process-variable prefix disables. Any new exception requires
  independent review — green checks alone do not authorize exemptions.
- **Package & secret hygiene:** Preserve the `RAN\UpdaterSupport\V1` public namespace and
  independent beta line. Keep credentials, local logs, vendor files, and internal planning out of
  commits.
- **Merging and releases (Profile A):** Every PR requires independent review against its exact
  base/head SHAs, and **agents never merge without explicit owner authorization** of the exact PR
  and merge method. Prefer **Squash and merge** for ordinary PRs; use a merge commit only when
  internal commits are worth preserving; never rebase-merge. `release-please.yml` is a thin caller
  of the pinned shared organisation Profile A workflow — Release Please owns
  version/changelog/release-PR/tag/release lifecycle, and Release Please version PRs follow the
  repository's approved merge policy in `RELEASING.md`.

## Splits and shared code

- A new helper takes values in and returns a result. It never changes its caller's state (by
  reference, callback, or shared mutable object), never takes a flag that selects one caller's
  behavior, and never only forwards a call. Otherwise keep the code together.
- Shared primitives need two shipped packages using them now. Wrap one at most once, and only to add
  behavior it lacks.
- Call a change a reduction only if the total shipped in Booster falls, counting every copy. Work
  that aligns failure behavior may add lines; name the defect or difference it fixes.
- Counting method: `PU-021` in Booster's
  [decision register](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/package-update-orchestration-decision-register.md).

## Pre-implementation LoC budget gate

Before coding any PR projected to exceed **`+100` net production NCLOC** (or **`+400` net test
NCLOC**), **any `perf` change exceeding `+50` net production NCLOC**, or **any work that would
exceed an already-approved feature budget**, stop and obtain explicit maintainer sign-off with
receipts: exact projected prod/test NCLOC delta, why simplifying existing code cannot solve it,
and — for `perf` — a measured before/after benchmark on a representative production setup (e.g.
warm OPcache, not cold-only micro-cases) proving the gain justifies the complexity. Lightweight
spikes and prototypes used to size the change or gather these receipts are allowed before
sign-off; do not open the implementation PR from them until it is given. Once a feature's
projected budget is approved, proceed without re-gating unless implementation exceeds it. Adding
`0` new concrete types never exempts net growth poured into existing files.

## Blacksmith AI prohibition

Blacksmith is approved only as GitHub Actions runner infrastructure where a
repository workflow explicitly selects a Blacksmith runner.

- Never invoke, delegate work to, tag, enable, or otherwise use Blacksmith
  [code]smith, `@codesmith-bot`, Blacksmith Autofix, Blacksmith CI Tuning,
  Blacksmith Testbox agents, or any other Blacksmith AI/agent feature.
- Do not trigger "Enable autofix", ask [code]smith to investigate or repair CI,
  or call Blacksmith agent/MCP/CLI/API features that perform AI inference.
- If CI fails, inspect GitHub Actions logs directly and diagnose or fix the
  failure without delegating it to Blacksmith AI.
- This is a cost-control requirement. Do not override it for convenience, CI
  failures, review comments, or suggestions presented by GitHub or Blacksmith
  UI.
- AI tools are tools, not authors: never add Co-Authored-By, Generated with, or any AI/model/agent
  attribution to commits, PRs, issues, reviews, release notes, or docs.
