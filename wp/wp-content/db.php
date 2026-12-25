<?php
/**
 * WordPress takes its database object from this file when there is one. This is
 * its own object, which also adds up how long the database takes; the
 * must-use plugin server-timing.php tells it.
 */

defined( 'ABSPATH' ) || exit;

class FSS_DB extends wpdb {
	/** Seconds spent on connecting. */
	public $connect_seconds = 0.0;

	/** Seconds spent on queries. */
	public $query_seconds = 0.0;

	public function db_connect( $allow_bail = true ) {
		$from      = microtime( true );
		$connected = parent::db_connect( $allow_bail );

		$this->connect_seconds += microtime( true ) - $from;

		return $connected;
	}

	public function query( $query ) {
		$from   = microtime( true );
		$result = parent::query( $query );

		$this->query_seconds += microtime( true ) - $from;

		return $result;
	}
}

$wpdb = new FSS_DB(
	defined( 'DB_USER' ) ? DB_USER : '',
	defined( 'DB_PASSWORD' ) ? DB_PASSWORD : '',
	defined( 'DB_NAME' ) ? DB_NAME : '',
	defined( 'DB_HOST' ) ? DB_HOST : ''
);
