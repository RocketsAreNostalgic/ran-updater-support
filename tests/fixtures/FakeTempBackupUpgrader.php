<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests\Fixtures;

use RuntimeException;

require_once __DIR__ . '/FakePrivateBaseUpgrader.php';

/** Subclass fixture exercising parent-class private property reflection for WordPressUpgraderSupport tests. */
class FakeTempBackupUpgrader extends FakePrivateBaseUpgrader {

	public mixed $restore_value = true;

	public bool $throw_restore = false;

	public bool $throw_delete = false;

	/** @var list<array<int, mixed>> */
	public array $seen_restores = array();

	/** @var list<array<int, mixed>> */
	public array $seen_deletes = array();

	public function restore_temp_backup(): mixed {
		$this->seen_restores[] = $this->read_temp_restores();
		if ( $this->throw_restore ) {
			throw new RuntimeException( 'restore boom' );
		}
		return $this->restore_value;
	}

	public function delete_temp_backup(): bool {
		$this->seen_deletes[] = $this->read_temp_backups();
		if ( $this->throw_delete ) {
			throw new RuntimeException( 'delete boom' );
		}
		return true;
	}
}
