<?php
/**
 * Isolated connection attempts.
 *
 * @package LudicrousDB
 */

/**
 * Exercise the connection loop without contacting a server.
 */
class LudicrousDBConnectionStub extends LudicrousDB {
	/**
	 * Attempts to fail before connecting.
	 *
	 * @var int
	 */
	public $failures = 0;

	/**
	 * Number of connections attempted.
	 *
	 * @var int
	 */
	public $attempts = 0;

	/**
	 * Diagnostics passed to wpdb.
	 *
	 * @var string[]
	 */
	public $diagnostics = array();

	/**
	 * Optional separate error raised while logging a diagnostic.
	 *
	 * @var string
	 */
	public $nested_error = '';

	/**
	 * Failed queries visible at the connection failure callback.
	 *
	 * @var array
	 */
	public $errors_at_callback = array();

	/**
	 * Capture errors before a callback can stop the request.
	 *
	 * @param string $group Callback group.
	 * @param mixed  $args  Arguments passed to the callback.
	 * @return mixed
	 */
	public function run_callbacks( $group = '', $args = null ) {
		if ( 'db_connection_error' === $group ) {
			$this->errors_at_callback = $GLOBALS['EZSQL_ERROR'] ?? array();
		}

		return parent::run_callbacks( $group, $args );
	}

	/**
	 * Whether bail() should stop execution as wp_die() would.
	 *
	 * @var bool
	 */
	public $terminate_on_bail = false;

	/**
	 * Simulate a terminating wpdb error without ending the test process.
	 *
	 * @param string $message Error message.
	 * @param string $error_code Error code.
	 * @return false
	 * @throws RuntimeException When the connection failure terminates the request.
	 */
	public function bail( $message, $error_code = '500' ) {
		if ( $this->terminate_on_bail ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The test inspects the original bail message.
			throw new RuntimeException( $message );
		}

		return parent::bail( $message, $error_code );
	}

	/**
	 * Record diagnostics independently of the query error list.
	 *
	 * @param string $str Error message.
	 */
	public function print_error( $str = '' ) {
		$this->diagnostics[] = $str;
		parent::print_error( $str );
		if ( '' !== $this->nested_error ) {
			parent::print_error( $this->nested_error );
		}
	}

	/**
	 * Fail the configured attempts before returning an inert handle.
	 *
	 * @param string $dbhname Database handle name.
	 * @param string $host Database host.
	 * @param string $user Database user.
	 * @param string $password Database password.
	 * @return mysqli|false
	 */
	protected function single_db_connect( $dbhname, $host, $user, $password ) {
		unset( $host, $user, $password );
		++$this->attempts;
		$this->dbhs[ $dbhname ] = $this->attempts <= $this->failures ? false : mysqli_init(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- Inert handle for a successful retry.

		return $this->dbhs[ $dbhname ];
	}

	/**
	 * Keep the test independent of a live database.
	 *
	 * @param string $host Host name.
	 * @param int    $port Port number.
	 * @param float  $float_timeout Timeout in seconds.
	 * @param string $socket Optional socket path.
	 * @return bool
	 */
	public function check_tcp_responsiveness( $host, $port, $float_timeout, $socket = '' ) {
		unset( $host, $port, $float_timeout, $socket );

		return true;
	}

	/**
	 * Supply wpdb's timer hook for the isolated bootstrap.
	 */
	public function timer_start() {}

	/**
	 * Supply wpdb's elapsed-time hook for the isolated bootstrap.
	 *
	 * @return float
	 */
	public function timer_stop() {
		return 0.0;
	}

	/**
	 * Treat the configured database as selected.
	 *
	 * @param string $db Database name.
	 * @param mixed  $dbh Optional database handle.
	 * @param mixed  $dbh_or_table Historical database handle alias.
	 * @return bool
	 */
	public function select( $db, $dbh = null, $dbh_or_table = null ) {
		unset( $db, $dbh, $dbh_or_table );

		return true;
	}

	/**
	 * Skip SQL mode setup for the inert handle.
	 *
	 * @param array $modes Optional SQL modes.
	 * @param mixed $dbh_or_table Optional database handle.
	 */
	public function set_sql_mode( $modes = array(), $dbh_or_table = false ) {
		unset( $modes, $dbh_or_table );
	}

	/**
	 * Skip charset setup for the inert handle.
	 *
	 * @param mysqli $dbh Database handle.
	 * @param string $charset Optional charset.
	 * @param string $collate Optional collation.
	 */
	public function set_charset( $dbh, $charset = null, $collate = null ) {
		unset( $dbh, $charset, $collate );
	}
}
