# RAN Updater Support

**Overview** · Rockets Are Nostalgic

---

RAN Updater Support is a small PHP library of shared safety checks. [Booster](https://github.com/RocketsAreNostalgic/ran-booster) and its two updaters all use it, so they make the same decision about the same ZIP file, folder name, or error message.

**It isn't a WordPress plugin.** It comes with Booster, so there's nothing for you to install or turn on. The rest of this page is for developers.

## What does it do?

| Job | Guide |
| --- | --- |
| Check that a ZIP is safe to unpack, and clean up the temporary copy | [Archives](https://github.com/RocketsAreNostalgic/ran-updater-support/blob/main/docs/archives.md) |
| Check the names of plugin and theme folders, and tell whether two names could be the same folder | [Package folders](https://github.com/RocketsAreNostalgic/ran-updater-support/blob/main/docs/package-folders.md) |
| Decide whether an error message is safe to show or log, or might contain a secret | [Failure text](https://github.com/RocketsAreNostalgic/ran-updater-support/blob/main/docs/failure-text.md) |
| Read plugin and theme headers, compare PHP and WordPress versions, check HTTPS origins and redirects, coordinate WordPress updater locks, check direct filesystem access, clean up after a WordPress plugin or theme upgrade, and other small jobs | [Helpers](https://github.com/RocketsAreNostalgic/ran-updater-support/blob/main/docs/helpers.md) |

When a check refuses something, it gives a short fixed reason or just says no. It never repeats the file name, path, or text it was given.

## What does it look like?

This checks one file name from a ZIP. The name tries to climb out of the plugin's folder, so it's refused:

```php
use RAN\UpdaterSupport\V1\ArchiveSafety;

$result = ArchiveSafety::inspect_path( 'my-plugin/../wp-config.php' );

$result['failure']; // 'path_dot_segment'
$result['entry'];   // null
```

A real ZIP needs a few more checks. [Archives](https://github.com/RocketsAreNostalgic/ran-updater-support/blob/main/docs/archives.md#how-do-i-check-a-zip-archive) has the whole example.

## Add it to your project

You need PHP 8.2 or newer (with `ext-filter` and `ext-hash`) and Composer. You don't need WordPress.

The package isn't on Packagist yet, so add its GitHub repository to your `composer.json`:

```json
{
	"repositories": [
		{
			"type": "vcs",
			"url": "https://github.com/RocketsAreNostalgic/ran-updater-support.git"
		}
	],
	"require": {
		"rocketsarenostalgic/updater-support": "1.0.0-beta.19"
	}
}
```

Replace the version with the newest release in [Releases](https://github.com/RocketsAreNostalgic/ran-updater-support/releases). Pin an exact version while the package is in beta, because beta releases can change behavior.

ZIP paths must be ASCII by default. If you allow UTF-8 paths, install `ext-mbstring` and `ext-intl` too: `collision_key()` returns `null` and `collision_failure()` returns a failure code for paths they can't compare safely without them. `ZipArchiveInspector` requires `ext-zip`.

## What does it leave to you?

- **Unpacking the ZIP.** `ArchiveSafety` checks the details you pass in. `ZipArchiveInspector` opens the ZIP and can check each file's real size as it reads it. Neither one unpacks files. Your code still has to do that, check where each file goes, and limit how much data comes out.
- **Escaping.** It drops text that looks like a secret, but it can't catch every one. Use a fixed message where you can, and always escape what you show.
- **Installing and updating.** It never installs or changes plugins, themes, or WordPress itself. The lock helper only adds and removes WordPress's `auto_updater.lock` option and clears its cached copy.

## Where next

| If you want to | Start here |
| --- | --- |
| Change an error code, or what text is allowed | [Reporting failures](https://github.com/RocketsAreNostalgic/ran-updater-support/blob/main/docs/failure-reporting.md) |
| Suggest a change | [Contributing](https://github.com/RocketsAreNostalgic/ran-updater-support/blob/main/CONTRIBUTING.md) |
| Ask a question or report a bug | [Support](SUPPORT.md) |
| Report a security problem | [Security](https://github.com/RocketsAreNostalgic/ran-updater-support/blob/main/SECURITY.md), in private |
| See how a version is released | [Releases](https://github.com/RocketsAreNostalgic/ran-updater-support/blob/main/RELEASING.md) |

## License

Licensed under [GPL-2.0-or-later](LICENSE). That doesn't cover the Rockets Are Nostalgic™ and RAN Booster™ names and logos, which are our trademarks. See [Notices](NOTICE.md).
