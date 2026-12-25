<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests\Fixtures;

use RuntimeException;

/** Minimal WP_Upgrader temp-backup test double for WordPressUpgraderSupport tests. */
class FakeTempBackupUpgrader {

	public bool $restore_value = true;

	public bool $throw_restore = false;

	public bool $throw_delete = false;

	/** @var list<array<int, mixed>> */
	public array $seen_restores = array();

	/** @var list<array<int, mixed>> */
	public array $seen_deletes = array();

	/**
	 * @param list<array<string, string>> $temp_backups
	 * @param list<array<string, string>> $temp_restores
	 */
	public function __construct(
		protected array $temp_backups,
		protected array $temp_restores
	) {}

	public function restore_temp_backup(): bool {
		$this->seen_restores[] = $this->temp_restores;
		if ( $this->throw_restore ) {
			throw new RuntimeException( 'restore boom' );
		}
		return $this->restore_value;
	}

	public function delete_temp_backup(): bool {
		$this->seen_deletes[] = $this->temp_backups;
		if ( $this->throw_delete ) {
			throw new RuntimeException( 'delete boom' );
		}
		return true;
	}

	/** @return list<array<string, string>> */
	public function read_temp_backups(): array {
		return $this->temp_backups;
	}

	/** @return list<array<string, string>> */
	public function read_temp_restores(): array {
		return $this->temp_restores;
	}
}
