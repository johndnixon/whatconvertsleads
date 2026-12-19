<?php
/**
 * A Store that keeps its rows in an array. For tests of code that uses the Store.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Tests\Unit\Submissions;

use WHATCLEADS\Submissions\Store;

/**
 * Behaves like Store for the calls Queue makes, without a database. The real
 * Store is tested on its own in StoreTest.
 */
final class InMemoryStore extends Store {

	/**
	 * Rows by ID. "updated" and "created" are Unix times.
	 *
	 * @var array<int, array{fields: array<string, mixed>, status: string, attempts: int, last_error: string, created: int, updated: int}>
	 */
	public array $rows = array();

	public bool $installed = false;

	/**
	 * When true, insert() fails.
	 */
	public bool $insert_fails = false;

	private int $next_id = 1;

	public function __construct() {
		// No database.
	}

	public function maybe_install(): void {
		$this->installed = true;
	}

	public function insert( array $fields, ?int $now = null ): int|false {
		if ( $this->insert_fails ) {
			return false;
		}

		$id = $this->next_id++;

		$this->rows[ $id ] = array(
			'fields'     => $fields,
			'status'     => self::STATUS_PENDING,
			'attempts'   => 0,
			'last_error' => '',
			'created'    => $now ?? time(),
			'updated'    => $now ?? time(),
		);

		return $id;
	}

	public function find( int $id ): ?array {
		if ( ! isset( $this->rows[ $id ] ) ) {
			return null;
		}

		$row = $this->rows[ $id ];

		return array(
			'id'         => $id,
			'fields'     => $row['fields'],
			'status'     => $row['status'],
			'attempts'   => $row['attempts'],
			'last_error' => $row['last_error'],
			'created_at' => gmdate( 'Y-m-d H:i:s', $row['created'] ),
			'updated_at' => gmdate( 'Y-m-d H:i:s', $row['updated'] ),
		);
	}

	public function record_attempt( int $id, int $attempts, string $status, string $last_error, ?int $now = null ): bool {
		if ( ! isset( $this->rows[ $id ] ) ) {
			return false;
		}

		$this->rows[ $id ]['attempts']   = $attempts;
		$this->rows[ $id ]['status']     = $status;
		$this->rows[ $id ]['last_error'] = $last_error;
		$this->rows[ $id ]['updated']    = $now ?? time();

		return true;
	}

	public function delete( int $id ): bool {
		unset( $this->rows[ $id ] );

		return true;
	}

	public function delete_all(): void {
		$this->rows = array();
	}

	public function delete_expired( ?int $now = null ): int {
		$cutoff  = ( $now ?? time() ) - self::RETENTION_DAYS * 86400;
		$removed = 0;

		foreach ( $this->rows as $id => $row ) {
			if ( $row['created'] < $cutoff ) {
				unset( $this->rows[ $id ] );
				++$removed;
			}
		}

		return $removed;
	}

	public function stale_pending( int $before, int $limit = 50 ): array {
		$stale = array();

		foreach ( $this->rows as $id => $row ) {
			if ( self::STATUS_PENDING === $row['status'] && $row['updated'] < $before ) {
				$stale[] = array(
					'id'       => $id,
					'attempts' => $row['attempts'],
				);
			}
		}

		return array_slice( $stale, 0, $limit );
	}

	public function with_last_error( string $code, int $limit = 200 ): array {
		$found = array();

		foreach ( $this->rows as $id => $row ) {
			if ( $code === $row['last_error'] ) {
				$found[] = array(
					'id'       => $id,
					'attempts' => $row['attempts'],
					'status'   => $row['status'],
				);
			}
		}

		return array_slice( $found, 0, $limit );
	}

	public function counts(): array {
		$counts = array(
			self::STATUS_PENDING => 0,
			self::STATUS_FAILED  => 0,
		);

		foreach ( $this->rows as $row ) {
			++$counts[ $row['status'] ];
		}

		return $counts;
	}
}