<?php
/**
 * Tests for the table that holds unsent submissions.
 *
 * The database is a Mockery double, so these tests check what the Store asks
 * the database to do, not what MySQL does with it.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Tests\Unit\Submissions;

use Brain\Monkey\Functions;
use Mockery\MockInterface;
use WHATCLEADS\Submissions\Store;
use WHATCLEADS\Tests\Unit\TestCase;

defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );

/**
 * @covers \WHATCLEADS\Submissions\Store
 */
final class StoreTest extends TestCase {

	private const NOW = 1797000000; // 2026-12-11 14:40:00 UTC.

	/**
	 * @var MockInterface&object
	 */
	private $db;

	protected function setUp(): void {
		parent::setUp();

		$this->db         = \Mockery::mock();
		$this->db->prefix = 'wp_7_';
		// prepare() is replaced by a tiny version of the real thing, so the SQL can be read in assertions.
		$this->db->shouldReceive( 'prepare' )->andReturnUsing(
			static fn( string $sql, ...$args ): string => vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $sql ), $args )
		)->byDefault();
	}

	private function store(): Store {
		return new Store( $this->db );
	}

	// ---- table and schema ------------------------------------------------------

	public function test_the_table_name_uses_the_sites_prefix(): void {
		$this->assertSame( 'wp_7_whatcleads_submissions', $this->store()->table_name() );
	}

	public function test_the_schema_is_laid_out_the_way_dbdelta_needs(): void {
		$this->db->shouldReceive( 'get_charset_collate' )->andReturn( 'DEFAULT CHARACTER SET utf8mb4' );

		$sql = $this->store()->schema();

		$this->assertStringStartsWith( 'CREATE TABLE wp_7_whatcleads_submissions (', $sql );
		$this->assertStringContainsString( 'PRIMARY KEY  (id)', $sql, 'dbDelta needs two spaces after PRIMARY KEY.' );
		$this->assertStringContainsString( "\n  payload longtext NOT NULL,", $sql );
		$this->assertStringContainsString( 'KEY status_created (status,created_at)', $sql );
		$this->assertStringEndsWith( ') DEFAULT CHARACTER SET utf8mb4;', $sql );
		// One column per line.
		foreach ( array( 'id', 'payload', 'status', 'attempts', 'last_error', 'created_at', 'updated_at' ) as $column ) {
			$this->assertSame( 1, preg_match_all( '/^  ' . $column . ' /m', $sql ), "Column $column should be on its own line." );
		}
	}

	public function test_install_runs_dbdelta_and_stores_the_version(): void {
		$this->db->shouldReceive( 'get_charset_collate' )->andReturn( 'DEFAULT CHARACTER SET utf8mb4' );
		$received = null;
		Functions\when( 'dbDelta' )->alias(
			function ( $sql ) use ( &$received ) {
				$received = $sql;
			}
		);

		$this->store()->install();

		$this->assertStringContainsString( 'CREATE TABLE wp_7_whatcleads_submissions', (string) $received );
		$this->assertSame( Store::DB_VERSION, $this->options[ Store::DB_VERSION_OPTION ] );
	}

	public function test_maybe_install_does_nothing_when_the_version_is_current(): void {
		$this->options[ Store::DB_VERSION_OPTION ] = Store::DB_VERSION;
		Functions\expect( 'dbDelta' )->never();

		$this->store()->maybe_install();
	}

	/**
	 * @dataProvider provide_stale_versions
	 *
	 * @param mixed $stored What the option holds.
	 */
	public function test_maybe_install_creates_the_table_on_a_first_run_or_after_an_update( $stored ): void {
		if ( false !== $stored ) {
			$this->options[ Store::DB_VERSION_OPTION ] = $stored;
		}
		$this->db->shouldReceive( 'get_charset_collate' )->andReturn( '' );
		Functions\expect( 'dbDelta' )->once();

		$this->store()->maybe_install();

		$this->assertSame( Store::DB_VERSION, $this->options[ Store::DB_VERSION_OPTION ] );
	}

	/**
	 * @return array<string, array<int, mixed>>
	 */
	public function provide_stale_versions(): array {
		return array(
			'never installed' => array( false ),
			'older version'   => array( '0' ),
			'empty'           => array( '' ),
		);
	}

	// ---- insert ----------------------------------------------------------------

	public function test_insert_saves_a_pending_row_and_returns_its_id(): void {
		$fields = array( 'email_address' => 'ada@example.com', 'additional_fields' => array( 'Name' => 'Zoë "Z" Ünal' ) );
		$this->db->insert_id = 42;
		$this->db->shouldReceive( 'insert' )->once()->andReturnUsing(
			function ( string $table, array $data, array $formats ) use ( $fields ) {
				$this->assertSame( 'wp_7_whatcleads_submissions', $table );
				$this->assertSame( $fields, json_decode( $data['payload'], true ), 'The payload must be the fields as JSON, unchanged.' );
				$this->assertSame( 'pending', $data['status'] );
				$this->assertSame( 0, $data['attempts'] );
				$this->assertSame( '', $data['last_error'] );
				$this->assertSame( '2026-12-11 14:40:00', $data['created_at'] );
				$this->assertSame( '2026-12-11 14:40:00', $data['updated_at'] );
				$this->assertCount( count( $data ), $formats );

				return 1;
			}
		);

		$this->assertSame( 42, $this->store()->insert( $fields, self::NOW ) );
	}

	public function test_insert_returns_false_when_the_database_refuses(): void {
		$this->db->insert_id = 0;
		$this->db->shouldReceive( 'insert' )->once()->andReturn( false );

		$this->assertFalse( $this->store()->insert( array( 'a' => 'b' ), self::NOW ) );
	}

	public function test_insert_returns_false_when_no_id_comes_back(): void {
		$this->db->insert_id = 0;
		$this->db->shouldReceive( 'insert' )->once()->andReturn( 1 );

		$this->assertFalse( $this->store()->insert( array( 'a' => 'b' ), self::NOW ) );
	}

	public function test_insert_returns_false_when_the_fields_cannot_be_encoded(): void {
		$this->db->shouldReceive( 'insert' )->never();

		// A bare invalid UTF-8 byte cannot be turned into JSON.
		$this->assertFalse( $this->store()->insert( array( 'name' => "\xB1\x31" ), self::NOW ) );
	}

	// ---- find ------------------------------------------------------------------

	private function row( array $over = array() ): array {
		return array_merge(
			array(
				'id'         => '42',
				'payload'    => '{"email_address":"ada@example.com"}',
				'status'     => 'pending',
				'attempts'   => '2',
				'last_error' => 'whatcleads_timeout',
				'created_at' => '2026-12-11 14:40:00',
				'updated_at' => '2026-12-11 15:00:00',
			),
			$over
		);
	}

	public function test_find_returns_the_row_with_types_and_decoded_fields(): void {
		$this->db->shouldReceive( 'get_row' )->once()->with( "SELECT * FROM wp_7_whatcleads_submissions WHERE id = 42", ARRAY_A )->andReturn( $this->row() );

		$this->assertSame(
			array(
				'id'         => 42,
				'fields'     => array( 'email_address' => 'ada@example.com' ),
				'status'     => 'pending',
				'attempts'   => 2,
				'last_error' => 'whatcleads_timeout',
				'created_at' => '2026-12-11 14:40:00',
				'updated_at' => '2026-12-11 15:00:00',
			),
			$this->store()->find( 42 )
		);
	}

	public function test_find_returns_null_for_a_missing_row(): void {
		$this->db->shouldReceive( 'get_row' )->once()->andReturn( null );

		$this->assertNull( $this->store()->find( 9 ) );
	}

	/**
	 * @dataProvider provide_unreadable_payloads
	 */
	public function test_find_gives_empty_fields_when_the_payload_is_unreadable( string $payload ): void {
		$this->db->shouldReceive( 'get_row' )->once()->andReturn( $this->row( array( 'payload' => $payload ) ) );

		$this->assertSame( array(), $this->store()->find( 42 )['fields'] );
	}

	/**
	 * @return array<string, array<int, string>>
	 */
	public function provide_unreadable_payloads(): array {
		return array(
			'broken json' => array( '{"a":' ),
			'a string'    => array( '"hello"' ),
			'a number'    => array( '12' ),
			'empty'       => array( '' ),
		);
	}

	// ---- record_attempt, delete -------------------------------------------------

	public function test_record_attempt_updates_only_that_row(): void {
		$this->db->shouldReceive( 'update' )->once()->with(
			'wp_7_whatcleads_submissions',
			array(
				'attempts'   => 3,
				'status'     => 'failed',
				'last_error' => 'whatcleads_server_error',
				'updated_at' => '2026-12-11 14:40:00',
			),
			array( 'id' => 42 ),
			\Mockery::type( 'array' ),
			array( '%d' )
		)->andReturn( 1 );

		$this->assertTrue( $this->store()->record_attempt( 42, 3, Store::STATUS_FAILED, 'whatcleads_server_error', self::NOW ) );
	}

	public function test_record_attempt_cuts_an_overlong_error_code(): void {
		$this->db->shouldReceive( 'update' )->once()->andReturnUsing(
			function ( $table, array $data ) {
				$this->assertSame( 100, strlen( $data['last_error'] ) );

				return 1;
			}
		);

		$this->store()->record_attempt( 1, 1, Store::STATUS_PENDING, str_repeat( 'x', 300 ), self::NOW );
	}

	public function test_record_attempt_reports_a_failed_update(): void {
		$this->db->shouldReceive( 'update' )->once()->andReturn( false );

		$this->assertFalse( $this->store()->record_attempt( 1, 1, Store::STATUS_PENDING, '', self::NOW ) );
	}

	public function test_record_attempt_counts_zero_changed_rows_as_success(): void {
		// MySQL reports 0 when the values were already the same. That is not a failure.
		$this->db->shouldReceive( 'update' )->once()->andReturn( 0 );

		$this->assertTrue( $this->store()->record_attempt( 1, 1, Store::STATUS_PENDING, '', self::NOW ) );
	}

	public function test_delete_removes_one_row_by_id(): void {
		$this->db->shouldReceive( 'delete' )->once()->with( 'wp_7_whatcleads_submissions', array( 'id' => 42 ), array( '%d' ) )->andReturn( 1 );

		$this->assertTrue( $this->store()->delete( 42 ) );
	}

	public function test_delete_reports_failure(): void {
		$this->db->shouldReceive( 'delete' )->once()->andReturn( false );

		$this->assertFalse( $this->store()->delete( 42 ) );
	}

	public function test_delete_all_empties_the_table(): void {
		$this->db->shouldReceive( 'query' )->once()->with( 'DELETE FROM wp_7_whatcleads_submissions' );

		$this->store()->delete_all();
	}

	// ---- retention ---------------------------------------------------------------

	public function test_delete_expired_removes_rows_older_than_the_retention_period(): void {
		// 30 days before 2026-12-11 14:40:00 is 2026-11-11 14:40:00.
		$this->db->shouldReceive( 'query' )->once()->with( "DELETE FROM wp_7_whatcleads_submissions WHERE created_at < '2026-11-11 14:40:00'" )->andReturn( 3 );

		$this->assertSame( 3, $this->store()->delete_expired( self::NOW ) );
	}

	public function test_delete_expired_counts_a_failed_query_as_zero(): void {
		$this->db->shouldReceive( 'query' )->once()->andReturn( false );

		$this->assertSame( 0, $this->store()->delete_expired( self::NOW ) );
	}

	// ---- stale_pending ------------------------------------------------------------

	public function test_stale_pending_asks_for_old_pending_rows_oldest_first(): void {
		// An hour before 2026-12-11 14:40:00 is 13:40:00.
		$this->db->shouldReceive( 'get_results' )->once()->with(
			"SELECT id, attempts FROM wp_7_whatcleads_submissions WHERE status = 'pending' AND updated_at < '2026-12-11 13:40:00' ORDER BY id ASC LIMIT 25",
			ARRAY_A
		)->andReturn(
			array(
				array( 'id' => '4', 'attempts' => '2' ),
				array( 'id' => '9', 'attempts' => '0' ),
			)
		);

		$this->assertSame(
			array(
				array( 'id' => 4, 'attempts' => 2 ),
				array( 'id' => 9, 'attempts' => 0 ),
			),
			$this->store()->stale_pending( self::NOW - 3600, 25 )
		);
	}

	public function test_stale_pending_defaults_to_fifty_rows(): void {
		$this->db->shouldReceive( 'get_results' )->once()->with( \Mockery::pattern( '/LIMIT 50$/' ), ARRAY_A )->andReturn( array() );

		$this->assertSame( array(), $this->store()->stale_pending( self::NOW ) );
	}

	public function test_stale_pending_survives_a_failed_query(): void {
		$this->db->shouldReceive( 'get_results' )->once()->andReturn( null );

		$this->assertSame( array(), $this->store()->stale_pending( self::NOW ) );
	}

	// ---- with_last_error -----------------------------------------------------------

	public function test_with_last_error_asks_for_rows_with_that_error_oldest_first(): void {
		$this->db->shouldReceive( 'get_results' )->once()->with(
			"SELECT id, attempts, status FROM wp_7_whatcleads_submissions WHERE last_error = 'whatcleads_auth_failed' ORDER BY id ASC LIMIT 10",
			ARRAY_A
		)->andReturn(
			array(
				array( 'id' => '3', 'attempts' => '1', 'status' => 'pending' ),
				array( 'id' => '8', 'attempts' => '6', 'status' => 'failed' ),
			)
		);

		$this->assertSame(
			array(
				array( 'id' => 3, 'attempts' => 1, 'status' => 'pending' ),
				array( 'id' => 8, 'attempts' => 6, 'status' => 'failed' ),
			),
			$this->store()->with_last_error( 'whatcleads_auth_failed', 10 )
		);
	}

	public function test_with_last_error_defaults_to_two_hundred_rows(): void {
		$this->db->shouldReceive( 'get_results' )->once()->with( \Mockery::pattern( '/LIMIT 200$/' ), ARRAY_A )->andReturn( array() );

		$this->assertSame( array(), $this->store()->with_last_error( 'x' ) );
	}

	public function test_with_last_error_survives_a_failed_query(): void {
		$this->db->shouldReceive( 'get_results' )->once()->andReturn( null );

		$this->assertSame( array(), $this->store()->with_last_error( 'x' ) );
	}

	// ---- counts ------------------------------------------------------------------

	public function test_counts_covers_both_statuses_even_when_there_are_no_rows(): void {
		$this->db->shouldReceive( 'get_results' )->once()->andReturn( array() );

		$this->assertSame( array( 'pending' => 0, 'failed' => 0 ), $this->store()->counts() );
	}

	public function test_counts_reads_the_totals_per_status(): void {
		$this->db->shouldReceive( 'get_results' )->once()->with( 'SELECT status, COUNT(*) AS total FROM wp_7_whatcleads_submissions GROUP BY status', ARRAY_A )->andReturn(
			array(
				array( 'status' => 'failed', 'total' => '2' ),
				array( 'status' => 'pending', 'total' => '5' ),
				array( 'status' => 'surprise', 'total' => '9' ),
			)
		);

		$this->assertSame( array( 'pending' => 5, 'failed' => 2 ), $this->store()->counts() );
	}

	public function test_counts_survives_a_failed_query(): void {
		$this->db->shouldReceive( 'get_results' )->once()->andReturn( null );

		$this->assertSame( array( 'pending' => 0, 'failed' => 0 ), $this->store()->counts() );
	}

	// ---- drop ----------------------------------------------------------------------

	public function test_drop_removes_the_table_and_the_version(): void {
		$this->options[ Store::DB_VERSION_OPTION ] = Store::DB_VERSION;
		$this->db->shouldReceive( 'query' )->once()->with( 'DROP TABLE IF EXISTS wp_7_whatcleads_submissions' );

		$this->store()->drop();

		$this->assertArrayNotHasKey( Store::DB_VERSION_OPTION, $this->options );
	}

	public function test_drop_only_touches_our_own_table(): void {
		$this->db->shouldReceive( 'query' )->once()->andReturnUsing(
			function ( string $sql ) {
				$this->assertStringNotContainsString( 'actionscheduler', $sql );
				$this->assertSame( 'DROP TABLE IF EXISTS wp_7_whatcleads_submissions', $sql );
			}
		);

		$this->store()->drop();
	}
}