# Changelog

## [1.0.0-beta.24](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.23...v1.0.0-beta.24) (2027-01-01)


### Features

* **archive:** add hold-until-cleanup custody primitives ([#150](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/150)) ([6b197ae](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/6b197ae0f4b045df0048998baec4459edd22fb0b))


### Bug Fixes

* **archive:** cap entry size, Win32 flags, and .maintenance ([#148](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/148)) ([794d63f](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/794d63f5ecd67b12c347a73dbf66d006991dce7c))

## [1.0.0-beta.23](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.22...v1.0.0-beta.23) (2026-12-27)


### ⚠ BREAKING CHANGES

* **http:** retire HttpTransferPolicy and align policy ([#143](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/143))

### Code Refactoring

* **http:** retire HttpTransferPolicy and align policy ([#143](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/143)) ([f4c9bd3](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/f4c9bd3ff8109ff49a6d87e5f46a09c2bd8cabc8))

## [1.0.0-beta.22](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.21...v1.0.0-beta.22) (2026-12-25)


### Features

* **upgrader:** add shared WordPressUpgraderSupport helpers ([#140](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/140)) ([0400ae9](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/0400ae9e0be8e49b06a2ff255e615ddaa0ebfc00))


### Bug Fixes

* **archive:** fold UTF-8 paths in collision_failure() ([#134](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/134)) ([613fbb2](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/613fbb226de16dd7eb8bb25779ad9438eb2cbce6))
* expose archive/WP helpers and multi-network lock checks ([#139](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/139)) ([2bb1e1c](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/2bb1e1cb8d9f74aa1f5ab4bfa88e9a73c96e69b2))

## [1.0.0-beta.21](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.20...v1.0.0-beta.21) (2026-12-24)


### Features

* **archive:** add TemporaryArchive copy_to and delete_owned ([#130](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/130)) ([aa9b735](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/aa9b735e0517a8d7ecc48806d9e4ef84ec3465fd))


### Bug Fixes

* **validators:** harden shared guards and core lock codes ([#132](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/132)) ([573ed75](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/573ed75853cb10a65ed04819b52d8acbca8b9f6d))

## [1.0.0-beta.20](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.19...v1.0.0-beta.20) (2026-12-23)


### Features

* add WordPressUpdaterLock and WordPressDirectFilesystem ([#126](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/126)) ([f599061](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/f599061f8a72405c666f42ed855a803ae739afa3))
* **archive:** add ZipArchiveInspector for checked ZIP inspection ([#127](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/127)) ([d24b13b](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/d24b13b42400f10c87c91add9a83f387a75e4c12))


### Bug Fixes

* **packaging:** exclude test fixtures from dist and add CHECKCONS fixture ([#123](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/123)) ([5ff12dd](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/5ff12dd8d03ab3e767e6a9da2d5ba50c70145aa7))

## [1.0.0-beta.19](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.18...v1.0.0-beta.19) (2026-12-21)


### ⚠ BREAKING CHANGES

* **helpers:** remove unused helpers and harden transfer policy ([#119](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/119))

### Features

* **http:** add pure-PHP HttpTransferPolicy ([#118](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/118)) ([e95eb1c](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/e95eb1c2723e0b4f5e6e9f0d2d8463d7ccf846a4))


### Bug Fixes

* **helpers:** remove unused helpers and harden transfer policy ([#119](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/119)) ([ba2bd10](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/ba2bd1093b9b9be9f89b263b867138906e3c3ad8))
* **safety:** harden header parsing, path checks, and dist export ([#114](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/114)) ([fb525f6](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/fb525f6f4762a01e539a2ed982aa92122f93697a))

## [1.0.0-beta.18](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.17...v1.0.0-beta.18) (2026-12-19)


### ⚠ BREAKING CHANGES

* **archive:** harden Git ref UTF-8, retire legacy check, fix sh ([#111](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/111))

### Bug Fixes

* **archive:** harden Git ref UTF-8, retire legacy check, fix sh ([#111](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/111)) ([30c1165](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/30c1165e75ad106c16332111757868d6d6e14701))

## [1.0.0-beta.17](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.16...v1.0.0-beta.17) (2026-12-19)


### ⚠ BREAKING CHANGES

* **package:** rename to rocketsarenostalgic/updater-support ([#105](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/105))

### Features

* **package:** rename to rocketsarenostalgic/updater-support ([#105](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/105)) ([1aec8e4](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/1aec8e43e65dedcd0aa2690f108fcc19de3aab6d))

## [1.0.0-beta.16](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.15...v1.0.0-beta.16) (2026-12-17)


### ⚠ BREAKING CHANGES

* align Support API names with WordPress conventions ([#37](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/37))

### Features

* add repository-relative path primitive ([#21](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/21)) ([0e78ef2](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/0e78ef24e52480380b09b9b92ef6285f5d4e2a05))
* add shared updater support with archive safety contracts ([fd3b971](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/fd3b9714494e08d15a905fb07fb26d40f5b116cf))
* **archive:** add shared ZIP entry size and ratio validation ([#78](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/78)) ([f6f71ed](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/f6f71edc6d5578ccd4baa38e76a5f10c9136d2ac))
* **paths:** add shared package folder name comparison ([#74](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/74)) ([01a4e70](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/01a4e70d24da2908eee79fa393296358a85ee56e))
* **paths:** detect target working copies ([#69](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/69)) ([f46bb24](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/f46bb24314f2bb1057116bce80f2fabb2a5684c5))
* **paths:** report path and entry-type failure reasons ([#55](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/55)) ([2d69bcf](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/2d69bcf178ff1dae605858a492b5d2b02712fbd2))
* **paths:** share package directory rules and derivation ([#72](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/72)) ([a5262e8](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/a5262e8a9ad5785cf48bf53a674a27dbef761252))
* **primitives:** add UTF-8 support, ZIP policy and helpers ([#85](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/85)) ([1cd9f81](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/1cd9f81ce8e11c66e76e4b3086f89cb437059ee5))
* **rules:** add GitReferenceSyntax and WebhookAuthorityMatcher ([#89](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/89)) ([a0e202f](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/a0e202f7174e195f99e3fd9a270ec4d4da7bef65))
* **text:** add shared failure-text screener ([#58](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/58)) ([91c5a77](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/91c5a776f88b61b24cb1cca7772a1252d962b91b))


### Bug Fixes

* **archive:** type archive errors and harden path checks ([#94](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/94)) ([c3415b3](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/c3415b3041ebc1956bfdd7689b8a51188e7bb664))
* **docs:** clarify unpublished prerelease recovery ([#15](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/15)) ([e8e85fa](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/e8e85fa7e4a27e8d774b4d831f5f4b819aee71d7))
* **failure-text:** add word boundary to sk- token pattern ([#97](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/97)) ([774ea0d](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/774ea0dda4956c1c9d54c9fafdc4414a3af18e21))
* **failure-text:** screen Private-Token header parity ([#102](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/102)) ([755ee8d](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/755ee8de7b95b5146bb5914212d5aa8b9d005bd2))
* **paths:** align PackageDirectory, path bounds and ZIP origins ([#86](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/86)) ([b150998](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/b15099887d4f83af0ace533301a010ed48c1f53a))
* **paths:** skip working-copy probes for an empty target ([#79](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/79)) ([58200cc](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/58200ccc7b66aec4da652029f52a9ae45954f922))
* recover unpublished beta.1 release ([#16](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/16)) ([3ab31c1](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/3ab31c1dc90b0e411549a33b1e818b1c1be5830e))
* recover unpublished beta.2 release ([#19](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/19)) ([e6cad27](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/e6cad27c1b0c8ad89c166dc4913ac7a9f408035c))
* **release:** accept SemVer prerelease transitions ([#32](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/32)) ([f235c41](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/f235c41f47c38b989fd8fe4b8f4f187bb4ce3456))
* **text:** allow clock times despite the attached-colon rule ([#66](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/66)) ([acba35f](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/acba35f3c008318bb26bbc17a0b2273993358024))
* **text:** drop credential header names in every mode ([#64](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/64)) ([91677c7](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/91677c790ceb4c147897eb6d3dddef6e89d4f617))
* **text:** drop credential words beside any word in strict() ([#61](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/61)) ([469936e](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/469936e689fe2f0ddf3cc06bfe9d583453b0a946))


### Code Refactoring

* align Support API names with WordPress conventions ([#37](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/37)) ([7b15fa0](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/7b15fa01d8d9c1bc73cec28b64af12d7c95b7cfc))

## [1.0.0-beta.15](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.14...v1.0.0-beta.15) (2026-12-17)


### Bug Fixes

* **failure-text:** screen Private-Token header parity ([#102](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/102)) ([755ee8d](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/755ee8de7b95b5146bb5914212d5aa8b9d005bd2))

## [1.0.0-beta.14](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.13...v1.0.0-beta.14) (2026-12-14)


### Bug Fixes

* **failure-text:** add word boundary to sk- token pattern ([#97](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/97)) ([774ea0d](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/774ea0dda4956c1c9d54c9fafdc4414a3af18e21))

## [1.0.0-beta.13](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.12...v1.0.0-beta.13) (2026-12-11)


### Bug Fixes

* **archive:** type archive errors and harden path checks ([#94](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/94)) ([c3415b3](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/c3415b3041ebc1956bfdd7689b8a51188e7bb664))

## [1.0.0-beta.12](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.11...v1.0.0-beta.12) (2026-11-25)


### Features

* **rules:** add GitReferenceSyntax and WebhookAuthorityMatcher ([#89](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/89)) ([a0e202f](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/a0e202f7174e195f99e3fd9a270ec4d4da7bef65))

## [1.0.0-beta.11](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.10...v1.0.0-beta.11) (2026-11-23)


### Features

* **archive:** add shared ZIP entry size and ratio validation ([#78](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/78)) ([f6f71ed](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/f6f71edc6d5578ccd4baa38e76a5f10c9136d2ac))
* **primitives:** add UTF-8 support, ZIP policy and helpers ([#85](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/85)) ([1cd9f81](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/1cd9f81ce8e11c66e76e4b3086f89cb437059ee5))


### Bug Fixes

* **paths:** align PackageDirectory, path bounds and ZIP origins ([#86](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/86)) ([b150998](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/b15099887d4f83af0ace533301a010ed48c1f53a))
* **paths:** skip working-copy probes for an empty target ([#79](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/79)) ([58200cc](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/58200ccc7b66aec4da652029f52a9ae45954f922))

## [1.0.0-beta.10](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.9...v1.0.0-beta.10) (2026-11-19)


### Features

* **paths:** add shared package folder name comparison ([#74](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/74)) ([01a4e70](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/01a4e70d24da2908eee79fa393296358a85ee56e))

## [1.0.0-beta.9](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.8...v1.0.0-beta.9) (2026-11-17)


### Features

* **paths:** share package directory rules and derivation ([#72](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/72)) ([a5262e8](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/a5262e8a9ad5785cf48bf53a674a27dbef761252))

## [1.0.0-beta.8](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.7...v1.0.0-beta.8) (2026-11-16)


### Features

* **paths:** detect target working copies ([#69](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/69)) ([f46bb24](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/f46bb24314f2bb1057116bce80f2fabb2a5684c5))

## [1.0.0-beta.7](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.6...v1.0.0-beta.7) (2026-11-13)


### Bug Fixes

* **text:** allow clock times despite the attached-colon rule ([#66](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/66)) ([acba35f](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/acba35f3c008318bb26bbc17a0b2273993358024))

## [1.0.0-beta.6](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.5...v1.0.0-beta.6) (2026-11-13)


### Bug Fixes

* **text:** drop credential header names in every mode ([#64](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/64)) ([91677c7](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/91677c790ceb4c147897eb6d3dddef6e89d4f617))
* **text:** drop credential words beside any word in strict() ([#61](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/61)) ([469936e](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/469936e689fe2f0ddf3cc06bfe9d583453b0a946))

## [1.0.0-beta.5](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v1.0.0-beta.4...v1.0.0-beta.5) (2026-11-13)


### Features

* **paths:** report path and entry-type failure reasons ([#55](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/55)) ([2d69bcf](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/2d69bcf178ff1dae605858a492b5d2b02712fbd2))
* **text:** add shared failure-text screener ([#58](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/58)) ([91c5a77](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/91c5a776f88b61b24cb1cca7772a1252d962b91b))

## [1.0.0-beta.4](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v0.1.0-beta.4...v1.0.0-beta.4) (2026-09-23)


### ⚠ BREAKING CHANGES

* align Support API names with WordPress conventions ([#37](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/37))

### Code Refactoring

* align Support API names with WordPress conventions ([#37](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/37)) ([7b15fa0](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/7b15fa01d8d9c1bc73cec28b64af12d7c95b7cfc))

## [0.1.0-beta.4](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v0.1.0-beta.3...v0.1.0-beta.4) (2026-09-22)


### Bug Fixes

* **release:** accept SemVer prerelease transitions ([#32](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/32)) ([f235c41](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/f235c41f47c38b989fd8fe4b8f4f187bb4ce3456))

## [0.1.0-beta.3](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v0.1.0-beta.2...v0.1.0-beta.3) (2026-09-15)


### Features

* add repository-relative path primitive ([#21](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/21)) ([0e78ef2](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/0e78ef24e52480380b09b9b92ef6285f5d4e2a05))


### Bug Fixes

* recover unpublished beta.2 release ([#19](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/19)) ([e6cad27](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/e6cad27c1b0c8ad89c166dc4913ac7a9f408035c))

## [0.1.0-beta.2](https://github.com/RocketsAreNostalgic/ran-updater-support/compare/v0.1.0-beta.1...v0.1.0-beta.2) (2026-09-14)


### Bug Fixes

* **docs:** clarify unpublished prerelease recovery ([#15](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/15)) ([e8e85fa](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/e8e85fa7e4a27e8d774b4d831f5f4b819aee71d7))
* recover unpublished beta.1 release ([#16](https://github.com/RocketsAreNostalgic/ran-updater-support/issues/16)) ([3ab31c1](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/3ab31c1dc90b0e411549a33b1e818b1c1be5830e))

## 0.1.0-beta.1 (2026-09-12)


### Features

* add shared updater support with archive safety contracts ([fd3b971](https://github.com/RocketsAreNostalgic/ran-updater-support/commit/fd3b9714494e08d15a905fb07fb26d40f5b116cf))

## [Unreleased]

All notable changes to this package are documented here.
