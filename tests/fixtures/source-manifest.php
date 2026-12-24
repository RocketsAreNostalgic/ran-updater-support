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
			'sha256' => '3645555872780e367dd796ef96f1990018a7ad18f638b0a43f8d8d3781f724a0',
			'bytes'  => 15006,
		),
		'FailureText.php'                    => array(
			'sha256' => 'd4b2e1d0e1a65398aa3272e57eb0ccc74bb4c698976172f3cc8d4732a2c74547',
			'bytes'  => 17392,
		),
		'HttpTransferPolicy.php'             => array(
			'sha256' => 'f618f85e61f8acf766d267d4027b51f21b0aee1e31f9cfcfc1b06c860d00c0fe',
			'bytes'  => 13591,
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
			'sha256' => 'bcbea5e86bb7ad229f57c139b60e69b3e139c570b08c85f6ca5d2ba782a8090b',
			'bytes'  => 2276,
		),
		'TargetWorkingCopy.php'              => array(
			'sha256' => 'c8fc0932cb408daf25097feb9426135c01512003e235c903f53612dd0bdf1e3f',
			'bytes'  => 878,
		),
		'TemporaryArchive.php'               => array(
			'sha256' => '64139f986cfc3749665a5eddb8f38c5bbf1442d9869d71fb6ca5ec948511ae74',
			'bytes'  => 21873,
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
			'sha256' => 'c302a02230179e2dd60a06a9230702c9c6926fffad1ff9552037fce8139c88a7',
			'bytes'  => 3125,
		),
		'WordPressUpdaterLock.php'           => array(
			'sha256' => 'e61d388c44e63e19865d51d9cc7733c4955dd1eeccce6b6fed4e441512a2b200',
			'bytes'  => 17449,
		),
		'WordPressUpdaterLockException.php'  => array(
			'sha256' => '1cd54167725caa96c8fa2558029aca27157783c1cf45ee55a26c1266f79a92c4',
			'bytes'  => 2120,
		),
		'ZipArchiveInspector.php'            => array(
			'sha256' => '3d59f4f90315870edcb81ae9f3ee54f86ba37fbca6a6c7f7ece74db0a500981d',
			'bytes'  => 12054,
		),
	),
);
