# Reporting failures

**Updater support technical documentation** · Rockets Are Nostalgic

---

This page is for maintainers changing how this package reports a problem. Booster and both
updaters rely on two promises:

- **An error never repeats what it was given.** Archive names, file paths, and checksums
  come from outside, and could hide a secret or misleading text. We return a short fixed
  code instead.
- **Text from outside is checked before anyone sees it.** `FailureText` decides whether a
  message is safe to show or log, and drops the whole message if it isn't.

## Which codes are there?

For example, `ArchiveSafety::path_failure( '../evil.php' )` returns `path_dot_segment`. It
tells you what's wrong without repeating the name.

| When this fails | You get | The full list |
| --- | --- | --- |
| A file name in an archive | `path_failure()`, or `inspect_path()` for the cleaned-up name and the reason together | `ArchiveSafety::PATH_FAILURES` |
| An archive entry that isn't a normal file or folder | `entry_type_reason()` | `ArchiveSafety::ENTRY_TYPE_REASONS` |
| Two entries that would overwrite each other | `collision_failure()` | `ArchiveSafety::COLLISION_FAILURES` (or `ArchiveSafety::COLLISION_KEY_FAILURES` if a non-ASCII path cannot be folded safely) |
| A non-ASCII path that cannot be collision-folded safely | `collision_key()` (`&$reason`) or `collision_failure()` | `ArchiveSafety::COLLISION_KEY_FAILURES` |
| An empty archive, or too many entries | `entry_count_failure()` | `ArchiveSafety::ENTRY_COUNT_FAILURES` |
| An entry's size or compression | `entry_size_failure()` | `ArchiveSafety::ENTRY_SIZE_FAILURES` |
| Encryption, unreadable details, or the total size | `entry_policy_failure()`, which also checks size | `ArchiveSafety::ENTRY_POLICY_FAILURES` |
| Opening a local ZIP with `CHECKCONS \| RDONLY` | `ZipArchiveInspector::open_checked()` (`&$failure`) or `verify_readable()` | `ZipArchiveInspector::OPEN_FAILURES` |
| Scanning a local ZIP inventory | `ZipArchiveInspector::scan_inventory()` (`code` and `detail`) | `ZipArchiveInspector::SCAN_FAILURES`, `ZipArchiveInspector::ROOT_DETAILS` |
| Streaming a local ZIP entry | `ZipArchiveInspector::stream_entry()` (`reason`) | `ZipArchiveInspector::STREAM_FAILURES` |
| A path inside a repository | `InvalidRepositoryPathException`, with `reason()` | `InvalidRepositoryPathException::REASONS` |
| A package's folder setting | `InvalidArgumentException`. If the path was wrong, the exception above is inside it. | As above |
| A target folder that's a symlink, a working copy, or inside one | `TargetWorkingCopy::target_refusal()` | `TargetWorkingCopy::TARGET_REFUSALS` |
| A temporary archive file | `TemporaryArchiveException`, with `reason()` | `TemporaryArchiveException::REASONS` |
| WordPress's update lock | `WordPressUpdaterLockException`, with `reason()` | `WordPressUpdaterLockException::REASONS` |

`collision_failure()` doesn't say which file caused the problem. If your code needs to
show the name, take it from the list you passed in, then shorten and escape it.

`RegularFileStat::read()` and `WordPressHeaders::read()` return `null` when they can't read
a file, without saying why. `WordPressHeaders` also throws `RuntimeException` if the search
for headers itself fails.

A negative entry count or an invalid limit is a mistake in the calling code, not a bad
archive. Those throw `InvalidArgumentException`.

## How do I add a code?

Use a fixed lowercase `snake_case` word, and add it to the right list. Never build a code
from outside text.

Don't add values to `collision_failure()` or `entry_type_reason()` without checking downstream
updaters. Other code compares their results against the exact closed vocabularies (`COLLISION_FAILURES`,
`COLLISION_KEY_FAILURES`, and `ENTRY_TYPE_REASONS`), and `tests/contract.php` locks those sets.

Adding a value to any other list can still affect an updater that turns each code into its
own message. Check both updaters, and say so in the pull request.

## How do I change what text is allowed?

[Failure text](failure-text.md) lists every rule, and the two main ways to check
text: strict for text from outside, and display for sentences we wrote. The examples in
`tests/fixtures/failure-text-corpus.php` decide whether a rule is right. The other packages
run the same examples in their own tests.

1. **Add an example first.** If unsafe text got through, put it in `hostile`. If safe text
   was dropped and has to pass, put it in `benign`. If only the strict check should drop it,
   use `strict_only`. [Failure text](failure-text.md#cross-package-corpus-contract) explains all six groups. Invent the example, and never
   paste a real token.
2. **Widen a rule before you add one.** Add the new part to
   `tests/fixtures/failure-text-mutants.php`, and update that rule's other rows to match its
   new text. The second test below checks only the parts listed there, and stops if a row no
   longer matches. A new rule needs an example that no other rule catches.
3. **Run both tests:**

   ```sh
   composer test:failure-text
   composer test:failure-text-mutation
   ```

   The second removes each rule in turn, and each part listed in that file. It fails if no
   example notices, which shows you a rule that isn't doing anything.

**It's better to drop a harmless message than to show a secret.** If harmless text is
dropped, don't loosen the rule just for that. Note it in [Failure text](failure-text.md#what-harmless-text-is-dropped-too), and let the other
package use its fixed code instead.

Some things have to stay as they are:

- `FailureText` drops text. It never hides part of it.
- It stays one class that needs no WordPress, network, or extra PHP extension.
- The namespace appears in the file exactly once. The release updater copies the file and
  changes that one line, and refuses it otherwise.
- The file of examples stays plain ASCII, so write other characters as escapes. Keep the same six groups. If you change the groups, tell the
  other packages how to update.
