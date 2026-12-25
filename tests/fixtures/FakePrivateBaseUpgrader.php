<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests\Fixtures;

/** Base fixture with private temp-backup properties mirroring WordPress Core's WP_Upgrader. */
class FakePrivateBaseUpgrader {

	/**
	 * @param list<array<string, string>> $temp_backups
	 * @param list<array<string, string>> $temp_restores
	 */
	public function __construct(
		private array $temp_backups,
		private array $temp_restores
	) {}

	/** @return list<array<string, string>> */
	public function read_temp_backups(): array {
		return $this->temp_backups;
	}

	/** @return list<array<string, string>> */
	public function read_temp_restores(): array {
		return $this->temp_restores;
	}
}
