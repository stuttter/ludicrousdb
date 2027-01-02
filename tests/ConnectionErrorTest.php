<?php
/**
 * Connection diagnostics and failed query accounting.
 *
 * @package LudicrousDB
 */

use PHPUnit\Framework\TestCase;

/**
 * Keep connection diagnostics separate from failures visible to wpdb callers.
 *
 * @backupGlobals enabled
 */
final class ConnectionErrorTest extends TestCase {
	/**
	 * Supply the request fields used in connection diagnostics.
	 */
	protected function setUp(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- PHPUnit restores the prior list after each test.
		$GLOBALS['EZSQL_ERROR'] = array();
		$_SERVER['HTTP_HOST']   = 'example.test';
		$_SERVER['REQUEST_URI'] = '/';
	}

	/**
	 * Configure a server that fails the requested number of times.
	 *
	 * @param int $failures Number of attempts to fail.
	 * @return LudicrousDBConnectionStub
	 */
	private function database( $failures ) {
		$database           = new LudicrousDBConnectionStub();
		$database->failures = $failures;
		$database->add_database(
			array(
				'host'     => DB_HOST,
				'user'     => DB_USER,
				'password' => DB_PASSWORD,
				'name'     => DB_NAME,
			)
		);

		return $database;
	}

	/**
	 * An eventual success retains the diagnostic and any earlier query errors.
	 */
	public function test_retry_preserves_previous_errors() {
		global $EZSQL_ERROR;

		$database = $this->database( 1 );
		$database->print_error( 'Earlier failure' );
		$previous = $EZSQL_ERROR;

		$this->assertInstanceOf( mysqli::class, $database->db_connect( 'SELECT * FROM wp_posts' ) ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Assert the inert handle created by the test double.
		$this->assertSame( 2, $database->attempts );
		$this->assertCount( 2, $database->diagnostics );
		$this->assertSame( $previous, $EZSQL_ERROR );
	}

	/**
	 * A logger can issue a query of its own while handling the diagnostic.
	 */
	public function test_retry_preserves_nested_errors_and_existing_keys() {
		global $EZSQL_ERROR;

		$database = $this->database( 1 );
		$database->print_error( 'Discarded' );
		$database->print_error( 'Previous' );
		unset( $EZSQL_ERROR[0] );

		$database->nested_error = 'Nested';
		$this->assertNotFalse( $database->db_connect( 'SELECT * FROM wp_posts' ) );
		$this->assertSame( 'Previous', $EZSQL_ERROR[1]['error_str'] );
		$this->assertSame( array( 'Previous', 'Nested' ), array_column( $EZSQL_ERROR, 'error_str' ) );
	}

	/**
	 * Connection probes have no query to blame, even after a previous query.
	 */
	public function test_failed_probe_does_not_record_an_unrelated_query() {
		global $EZSQL_ERROR;

		$database             = $this->database( 3 );
		$database->last_query = 'SELECT unrelated';

		$this->assertFalse( $database->db_connect( false ) );
		$this->assertCount( 3, $database->diagnostics );
		$this->assertSame( array(), $database->bail_calls );
		$this->assertSame( array(), $database->errors_at_callback );
		$this->assertEmpty( $EZSQL_ERROR );
	}

	/**
	 * Failed writes still bail and count as one failed query across retries.
	 */
	public function test_exhausted_query_records_one_error() {
		global $EZSQL_ERROR;

		$database = $this->database( 3 );
		$query    = 'DELETE FROM wp_posts WHERE ID = 42';

		$this->assertFalse( $database->query( $query ) );
		$this->assertSame( 3, $database->attempts );
		$this->assertCount( 1, $database->bail_calls );
		$this->assertSame( $EZSQL_ERROR, $database->errors_at_callback );
		$this->assertCount( 1, $EZSQL_ERROR );
		$this->assertSame( $query, $EZSQL_ERROR[0]['query'] );
		$this->assertSame( 'No usable database connection for this query.', $EZSQL_ERROR[0]['error_str'] );
	}

	/**
	 * WordPress may terminate before db_connect() can return to query().
	 */
	public function test_query_error_precedes_a_terminating_bail() {
		global $EZSQL_ERROR;

		$database                    = $this->database( 3 );
		$database->terminate_on_bail = true;
		$query                       = 'SELECT ID FROM wp_posts';

		try {
			$database->query( $query );
			$this->fail( 'Expected the final connection failure to bail.' );
		} catch ( RuntimeException $exception ) {
			$this->assertStringContainsString( 'Unable to connect', $exception->getMessage() );
		}

		$this->assertCount( 1, $EZSQL_ERROR );
		$this->assertSame( $query, $EZSQL_ERROR[0]['query'] );
	}

	/**
	 * A reconnect may pass the original query through several nonfatal attempts.
	 */
	public function test_reconnect_with_query_text_is_still_a_probe() {
		global $EZSQL_ERROR;

		$database                    = $this->database( 2 );
		$database->reconnect_retries = 2;
		$database->reconnect_sleep   = 0;
		$database->last_query        = 'SELECT ID FROM wp_posts';

		$this->assertTrue( $database->check_connection( false, false, $database->last_query ) );
		$this->assertSame( 3, $database->attempts );
		$this->assertCount( 2, $database->diagnostics );
		$this->assertEmpty( $EZSQL_ERROR );
	}

	/**
	 * Force the connection loop to check the live replica lag.
	 *
	 * @return false
	 */
	public function unknown_lag() {
		return false;
	}

	/**
	 * Report the first replica as lagged and the second as current.
	 *
	 * @param LudicrousDBConnectionStub $database Database under test.
	 * @return int
	 */
	public function replica_lag( $database ) {
		return 1 === $database->attempts ? 10 : 0;
	}

	/**
	 * Skipping a lagged replica preserves the diagnostic without counting a failed query.
	 */
	public function test_lagged_replica_can_recover() {
		global $EZSQL_ERROR;

		$database = new LudicrousDBConnectionStub();
		$database->add_callback( array( $this, 'unknown_lag' ), 'get_lag_cache' );
		$database->add_callback( array( $this, 'replica_lag' ), 'get_lag' );
		foreach ( array( 1, 2 ) as $priority ) {
			$database->add_database(
				array(
					'host'          => "replica{$priority}.example.test",
					'user'          => DB_USER,
					'password'      => DB_PASSWORD,
					'name'          => DB_NAME,
					'read'          => $priority,
					'write'         => 0,
					'lag_threshold' => 1,
				)
			);
		}

		$this->assertInstanceOf( mysqli::class, $database->db_connect( 'SELECT * FROM wp_posts' ) ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Assert the inert handle created by the test double.
		$this->assertSame( 2, $database->attempts );
		$this->assertCount( 1, $database->diagnostics );
		$this->assertStringContainsString( 'Replication lag', $database->diagnostics[0] );
		$this->assertEmpty( $EZSQL_ERROR );
	}
}
