# RAN Updater Support

**Overview** · Rockets Are Nostalgic

---

RAN Updater Support is a small PHP library of shared safety checks. [Booster](https://github.com/RocketsAreNostalgic/ran-booster) and its two updaters all use it, so they make the same decision about the same ZIP file, folder name, or error message.

**It isn't a WordPress plugin.** It comes with Booster, so there's nothing for you to install or turn on. The rest of this page is for developers.

## What does it do?

| Job | Guide |
| --- | --- |
| Check that a ZIP is safe to unpack, and clean up the temporary copy | [Archives](docs/archives.md) |
| Check the names of plugin and theme folders, and tell whether two names could be the same folder | [Package folders](docs/package-folders.md) |
| Decide whether an error message is safe to show or log, or might contain a secret | [Failure text](docs/failure-text.md) |
| Read plugin and theme headers, compare PHP and WordPress versions, check Git branch names, and other small jobs | [Helpers](docs/helpers.md) |

When a check refuses something, it gives a short fixed reason or just says no. It never repeats the file name, path, or text it was given.

## What does it look like?

This checks one file name from a ZIP. The name tries to climb out of the plugin's folder, so it's refused:

```php
use RAN\UpdaterSupport\V1\ArchiveSafety;

$result = ArchiveSafety::inspect_path( 'my-plugin/../wp-config.php' );

$result['failure']; // 'path_dot_segment'
$result['entry'];   // null
```

A real ZIP needs a few more checks. [Archives](docs/archives.md#how-do-i-check-a-zip-archive) has the whole example.

## Add it to your project

You need PHP 8.2 or newer and Composer. You don't need WordPress.

Composer gets the package straight from GitHub, so name the repository in your `composer.json`:

```json
{
	"repositories": [
		{
			"type": "vcs",
			"url": "https://github.com/RocketsAreNostalgic/ran-updater-support.git"
		}
	],
	"require": {
		"rocketsarenostalgic/updater-support": "1.0.0-beta.17"
	}
}
```

Replace the version with the newest one in [Releases](https://github.com/RocketsAreNostalgic/ran-updater-support/releases). Name an exact version while the package is in beta, because an update can change how it behaves.

## What does it leave to you?

- **Unpacking the ZIP.** It checks the details you pass in. Your code still has to unpack the files, limit how much data comes out, and check where each file goes.
- **Checking that a webhook is real.** Check its signature first. The library only tells you whether a repository is on your list.
- **Escaping.** It drops text that looks like a secret, but it can't catch every one. Use a fixed message where you can, and always escape what you show.
- **Installing and locking.** It never changes WordPress or your site.

## Where next

| If you want to | Start here |
| --- | --- |
| See which packages consume each helper and the downstream sync manifest | [Helpers](docs/helpers.md#consumer-matrix-and-pre-10-boundary) |
| Change an error code, or what text is allowed | [Reporting failures](docs/failure-reporting.md) |
| Suggest a change | [Contributing](CONTRIBUTING.md) |
| Ask a question or report a bug | [Support](SUPPORT.md) |
| Report a security problem | [Security](SECURITY.md), in private |
| See how a version is released | [Releases](RELEASING.md) |

## License

Licensed under [GPL-2.0-or-later](LICENSE). That doesn't cover the Rockets Are Nostalgic™ and RAN Booster™ names and logos, which are our trademarks. See [Notices](NOTICE.md).
