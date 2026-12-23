<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests\Fixtures;

use Closure;

/** In-memory wpdb test double tracking option rows per table for WordPressUpdaterLock tests. */
class FakeLockWpdb {

	public string $last_error = '';

	/** @var array<string, array<string, string>> */
	public array $rows = array();

	/** @var array<string, array<string, string>> */
	public array $autoloads = array();

	/** @var list<string> */
	public array $queried_tables = array();

	public bool $fail_next = false;

	public bool $fail_next_delete = false;

	public bool $block_deletes = false;

	public ?string $reseed_after_delete = null;

	public int $insert_attempts = 0;

	/** @var ?Closure(self): void */
	public ?Closure $on_insert_cb = null;

	/** @var ?Closure(self): void */
	public ?Closure $on_delete_cb = null;

	/** @var array<string, array{sql: string, args: list<string>}> */
	private array $prepared = array();

	private int $seq = 0;

	public function __construct(
		public string $options = 'wp_options',
		public string $base_prefix = 'wp_'
	) {}

	public function prepare( string $sql, string ...$args ): string {
		$key                    = 'q-' . ( ++$this->seq );
		$this->prepared[ $key ] = array(
			'sql'  => $sql,
			'args' => array_values( $args ),
		);
		return $key;
	}

	public function get_row( string $query ): ?object {
		$entry = $this->prepared[ $query ] ?? null;
		if ( null === $entry ) {
			return null;
		}
		[ $table, $name ]       = $entry['args'];
		$this->queried_tables[] = $table;
		if ( $this->fail_next ) {
			$this->fail_next  = false;
			$this->last_error = 'Simulated read error';
			return null;
		}
		if ( ! isset( $this->rows[ $table ][ $name ] ) ) {
			return null;
		}
		return (object) array( 'option_value' => $this->rows[ $table ][ $name ] );
	}

	public function query( string $query ): int|false {
		$entry = $this->prepared[ $query ] ?? null;
		if ( null === $entry ) {
			return false;
		}
		$table                  = $entry['args'][0];
		$name                   = $entry['args'][1];
		$token                  = $entry['args'][2];
		$this->queried_tables[] = $table;
		if ( $this->fail_next ) {
			$this->fail_next  = false;
			$this->last_error = 'Simulated write error';
			return false;
		}
		if ( str_starts_with( $entry['sql'], 'INSERT IGNORE' ) ) {
			++$this->insert_attempts;
			if ( isset( $this->rows[ $table ][ $name ] ) ) {
				return 0;
			}
			$this->rows[ $table ][ $name ]      = $token;
			$this->autoloads[ $table ][ $name ] = $entry['args'][3] ?? 'off';
			if ( null !== $this->on_insert_cb ) {
				( $this->on_insert_cb )( $this );
			}
			return 1;
		}
		if ( str_starts_with( $entry['sql'], 'DELETE FROM' ) ) {
			if ( $this->fail_next_delete ) {
				$this->fail_next_delete = false;
				$this->last_error       = 'Simulated delete error';
				return false;
			}
			if ( $this->block_deletes || ( $this->rows[ $table ][ $name ] ?? null ) !== $token ) {
				return 0;
			}
			unset( $this->rows[ $table ][ $name ] );
			if ( null !== $this->reseed_after_delete ) {
				$this->rows[ $table ][ $name ] = $this->reseed_after_delete;
			}
			if ( null !== $this->on_delete_cb ) {
				( $this->on_delete_cb )( $this );
			}
			return 1;
		}
		return false;
	}
}
