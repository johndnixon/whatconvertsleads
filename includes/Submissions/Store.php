<?php
/**
 * Database table for submissions that could not be sent yet.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Submissions;

defined( 'ABSPATH' ) || exit;

/**
 * Holds a submission until WhatConverts accepts it. Queue decides when to try
 * again; this class only keeps the rows. It is not final so that tests can
 * replace it with an in-memory version.
 *
 * Why a table of our own: a visitor's name and email must not sit in shared
 * tables, and everything the plugin stores must be removable. See DECISIONS.md.
 *
 * A row exists only while a submission is waiting or has failed for good:
 *
 * - pending: still to be sent, or being retried.
 * - failed:  gave up (the API refused it, or every retry was used). Kept for
 *            RETENTION_DAYS so an admin can see something went wrong, then
 *            deleted, as is anything else that old.
 *
 * A row is deleted as soon as the lead is sent. Disconnect removes every row,
 * and so does uninstall, which also drops the table.
 *
 * Times are UTC. The payload is the JSON of the fields for POST /leads.
 */
class Store {

	public const TABLE_SUFFIX = 'whatcleads_submissions';

	/**
	 * Bump when the table definition changes, so maybe_install() runs again.
	 */
	public const DB_VERSION        = '1';
	public const DB_VERSION_OPTION = 'whatcleads_db_version';

	public const STATUS_PENDING = 'pending';
	public const STATUS_FAILED  = 'failed';

	/**
	 * Days a row is kept, whatever its status.
	 */
	public const RETENTION_DAYS = 30;

	private const DATETIME_FORMAT = 'Y-m-d H:i:s';
	private const SECONDS_PER_DAY = 86400;

	/**
	 * The WordPress database object.
	 *
	 * @var \wpdb
	 */
	private object $db;

	/**
	 * Creates the store.
	 *
	 * @param object|null $db A wpdb. Defaults to the global one.
	 */
	public function __construct( ?object $db = null ) {
		$this->db = $db ?? $GLOBALS['wpdb'];
	}

	/**
	 * Name of the table, with the site's prefix.
	 */
	public function table_name(): string {
		return $this->db->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Creates or updates the table when the stored version is not current.
	 *
	 * Runs on every load, which costs one (autoloaded) option read, because
	 * activation hooks do not run when a plugin is updated or copied into place.
	 */
	public function maybe_install(): void {
		if ( self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) ) {
			return;
		}

		$this->install();
	}

	/**
	 * Creates the table, or brings it up to date.
	 */
	public function install(): void {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta( $this->schema() );

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * The CREATE TABLE statement, written the way dbDelta() needs it: one
	 * column per line and two spaces after PRIMARY KEY.
	 */
	public function schema(): string {
		$table   = $this->table_name();
		$charset = $this->db->get_charset_collate();

		return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  payload longtext NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  last_error varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status_created (status,created_at)
) {$charset};";
	}

	/**
	 * Stores a submission as pending.
	 *
	 * @param array<string, mixed> $fields The fields for POST /leads.
	 * @param int|null             $now    Current Unix time. Tests set it.
	 * @return int|false The new row's ID, or false when it could not be saved.
	 */
	public function insert( array $fields, ?int $now = null ): int|false {
		$payload = wp_json_encode( $fields );

		if ( ! is_string( $payload ) ) {
			return false;
		}

		$time   = gmdate( self::DATETIME_FORMAT, $now ?? time() );
		$result = $this->db->insert(
			$this->table_name(),
			array(
				'payload'    => $payload,
				'status'     => self::STATUS_PENDING,
				'attempts'   => 0,
				'last_error' => '',
				'created_at' => $time,
				'updated_at' => $time,
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		return ( false === $result || 0 === (int) $this->db->insert_id ) ? false : (int) $this->db->insert_id;
	}

	/**
	 * Reads one row.
	 *
	 * @param int $id Row ID.
	 * @return array{id: int, fields: array<string, mixed>, status: string, attempts: int, last_error: string, created_at: string, updated_at: string}|null
	 *         Null when there is no such row. "fields" is empty if the stored payload is unreadable.
	 */
	public function find( int $id ): ?array {
		$table = $this->table_name();
		$row   = $this->db->get_row(
			$this->db->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is built here, not from input.
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		$fields = json_decode( (string) ( $row['payload'] ?? '' ), true );

		return array(
			'id'         => (int) $row['id'],
			'fields'     => is_array( $fields ) ? $fields : array(),
			'status'     => (string) $row['status'],
			'attempts'   => (int) $row['attempts'],
			'last_error' => (string) $row['last_error'],
			'created_at' => (string) $row['created_at'],
			'updated_at' => (string) $row['updated_at'],
		);
	}

	/**
	 * Records the outcome of one try.
	 *
	 * @param int      $id         Row ID.
	 * @param int      $attempts   How many tries have been made so far.
	 * @param string   $status     STATUS_PENDING or STATUS_FAILED.
	 * @param string   $last_error Error code of the last try, or ''.
	 * @param int|null $now        Current Unix time. Tests set it.
	 * @return bool False when the update failed.
	 */
	public function record_attempt( int $id, int $attempts, string $status, string $last_error, ?int $now = null ): bool {
		$result = $this->db->update(
			$this->table_name(),
			array(
				'attempts'   => $attempts,
				'status'     => $status,
				'last_error' => substr( $last_error, 0, 100 ),
				'updated_at' => gmdate( self::DATETIME_FORMAT, $now ?? time() ),
			),
			array( 'id' => $id ),
			array( '%d', '%s', '%s', '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Deletes one row, once its lead has been sent.
	 *
	 * @param int $id Row ID.
	 */
	public function delete( int $id ): bool {
		return false !== $this->db->delete( $this->table_name(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Deletes every row.
	 */
	public function delete_all(): void {
		$table = $this->table_name();

		$this->db->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- No input is involved.
	}

	/**
	 * Deletes rows older than RETENTION_DAYS.
	 *
	 * @param int|null $now Current Unix time. Tests set it.
	 * @return int How many rows were deleted.
	 */
	public function delete_expired( ?int $now = null ): int {
		$table  = $this->table_name();
		$cutoff = gmdate( self::DATETIME_FORMAT, ( $now ?? time() ) - self::RETENTION_DAYS * self::SECONDS_PER_DAY );
		$result = $this->db->query(
			$this->db->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is built here, not from input.
		);

		return is_int( $result ) ? $result : 0;
	}

	/**
	 * Pending rows that have not been touched since $before. A pending row is
	 * touched whenever it is tried, so an old one with no scheduled retry has
	 * been stranded (see Queue::sweep()).
	 *
	 * @param int $before Unix time. Rows last updated earlier than this are returned.
	 * @param int $limit  Most rows to return.
	 * @return array<int, array{id: int, attempts: int}> Oldest first.
	 */
	public function stale_pending( int $before, int $limit = 50 ): array {
		$table = $this->table_name();
		$rows  = $this->db->get_results(
			$this->db->prepare(
				"SELECT id, attempts FROM {$table} WHERE status = %s AND updated_at < %s ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is built here, not from input.
				self::STATUS_PENDING,
				gmdate( self::DATETIME_FORMAT, $before ),
				$limit
			),
			ARRAY_A
		);

		$stale = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$stale[] = array(
				'id'       => (int) $row['id'],
				'attempts' => (int) $row['attempts'],
			);
		}

		return $stale;
	}

	/**
	 * Rows whose last try failed with the given error code, pending or failed.
	 *
	 * @param string $code  Error code, such as whatcleads_auth_failed.
	 * @param int    $limit Most rows to return.
	 * @return array<int, array{id: int, attempts: int, status: string}> Oldest first.
	 */
	public function with_last_error( string $code, int $limit = 200 ): array {
		$table = $this->table_name();
		$rows  = $this->db->get_results(
			$this->db->prepare(
				"SELECT id, attempts, status FROM {$table} WHERE last_error = %s ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is built here, not from input.
				$code,
				$limit
			),
			ARRAY_A
		);

		$found = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[] = array(
				'id'       => (int) $row['id'],
				'attempts' => (int) $row['attempts'],
				'status'   => (string) $row['status'],
			);
		}

		return $found;
	}

	/**
	 * How many submissions are waiting and how many gave up.
	 *
	 * @return array{pending: int, failed: int}
	 */
	public function counts(): array {
		$table  = $this->table_name();
		$rows   = $this->db->get_results( "SELECT status, COUNT(*) AS total FROM {$table} GROUP BY status", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- No input is involved.
		$counts = array(
			self::STATUS_PENDING => 0,
			self::STATUS_FAILED  => 0,
		);

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( isset( $counts[ $row['status'] ?? '' ] ) ) {
				$counts[ $row['status'] ] = (int) $row['total'];
			}
		}

		return $counts;
	}

	/**
	 * Removes the table and its version. For uninstall.
	 */
	public function drop(): void {
		$table = $this->table_name();

		$this->db->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing our own table.
		delete_option( self::DB_VERSION_OPTION );
	}
}
