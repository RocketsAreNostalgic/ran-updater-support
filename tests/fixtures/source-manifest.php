<?php

/**
 * Deterministic source manifest for canonical src/*.php files.
 *
 * SHA-256 digests and byte counts cover the canonical `RAN\UpdaterSupport\V1`
 * files in `src/`. Consumers that inline copies under a private namespace (such
 * as `ran-wp-release-updater/src/Dependency/`) can verify parity with their
 * pinned package tag by hashing the canonical `vendor/.../src/*.php` source
 * before rewriting (or restoring the canonical namespace before hashing) and
 * comparing the rewritten output byte-for-byte.
 */

declare(strict_types=1);

return array(
	'namespace' => 'RAN\\UpdaterSupport\\V1',
	'files'     => array(
		'ArchiveSafety.php'                  => array(
			'sha256' => 'bea885d7ac66f5b1cc170ffff027c4b6f0e1add2ca3a687305fd64ea2062b9aa',
			'bytes'  => 16864,
		),
		'FailureText.php'                    => array(
			'sha256' => 'd4b2e1d0e1a65398aa3272e57eb0ccc74bb4c698976172f3cc8d4732a2c74547',
			'bytes'  => 17392,
		),
		'HttpTransferPolicy.php'             => array(
			'sha256' => '5b786e2999b2694b2a92bd6d2e8bc17af8cab8fd8a23f593e460d07a1b6ba935',
			'bytes'  => 13807,
		),
		'InvalidRepositoryPathException.php' => array(
			'sha256' => '6b241038b352910ee9420bc052b7e8ddc9a4f2b0062532ff3b89aeb657629d96',
			'bytes'  => 1385,
		),
		'PackageDirectory.php'               => array(
			'sha256' => 'fabddff0e600afe6b68172df288788d28dad4539be0ca5fcc0aa41178cada725',
			'bytes'  => 4667,
		),
		'PluginFileIdentifier.php'           => array(
			'sha256' => 'e8ab30f9a335633da0c2474009960f25b117e5c3d71cebe4af3f685ddcdb7729',
			'bytes'  => 1027,
		),
		'RegularFileStat.php'                => array(
			'sha256' => '5caa36a8ff8914f116e30fe90ad9edb325e9718f31f9016f44e3321aa42c9ac3',
			'bytes'  => 1446,
		),
		'RepositoryRelativePath.php'         => array(
			'sha256' => '15723b4974f9a9937976f35d977fef48da4d3e1ef50840cade4410e3e61b6476',
			'bytes'  => 3448,
		),
		'RuntimeVersion.php'                 => array(
			'sha256' => '3790e2976a14d8f2eb1387b50f02d087d9a7cc1ea3a492f16bca8436d4db0a61',
			'bytes'  => 3087,
		),
		'TargetWorkingCopy.php'              => array(
			'sha256' => '6a79589519310a730050615569a03aae4ab6a5c082c513d8c88de9472dc9837b',
			'bytes'  => 6757,
		),
		'TemporaryArchive.php'               => array(
			'sha256' => '618bebd5bea1f6bc7d8e64cd7c77364200aefe759c71a122b66256a45c152b7d',
			'bytes'  => 23355,
		),
		'TemporaryArchiveException.php'      => array(
			'sha256' => 'bd6376d65b9f91121542a0411ba193cafaa2537472aa2ae14a4775be077967b5',
			'bytes'  => 2418,
		),
		'WordPressDirectFilesystem.php'      => array(
			'sha256' => 'c1868e18d74d16cb2d836e622d122b87a1d57e3b890f5e23cfeacd5fd1dedc04',
			'bytes'  => 3356,
		),
		'WordPressHeaders.php'               => array(
			'sha256' => '43b7c9732a815426475df5f4f461eac3630d1308bb86a3cf0b61a9465f4cbdcf',
			'bytes'  => 3942,
		),
		'WordPressUpdaterLock.php'           => array(
			'sha256' => '8014bf5f77d0b9da6e4feed57f53a9a225fd3a69d3d4d242889c6da2d168b7ae',
			'bytes'  => 20515,
		),
		'WordPressUpdaterLockException.php'  => array(
			'sha256' => 'd24d0b2e5c95f08685cadbdb077dd1707fe34ba280443c7d293cf756f988b1a4',
			'bytes'  => 2324,
		),
		'WordPressUpgraderSupport.php'       => array(
			'sha256' => '3d0adf3dfea447c6289c8482be7af03219251569c51f284cbb1fdab7ab8d485d',
			'bytes'  => 10572,
		),
		'ZipArchiveInspector.php'            => array(
			'sha256' => '3d59f4f90315870edcb81ae9f3ee54f86ba37fbca6a6c7f7ece74db0a500981d',
			'bytes'  => 12054,
		),
	),
);
