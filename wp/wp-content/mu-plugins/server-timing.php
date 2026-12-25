<?php
/**
 * Plugin Name: Server timing
 * Description: Tells in the Server-Timing header of API answers how long WordPress and the database took, so that a slow answer can be explained. The function adds its own part, see util/timing.js.
 * Version: 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads only: after a sign-in or a password reset, the number of queries would
 * tell a stranger whether the account exists.
 */
function fss_server_timing() {
	global $wpdb;

	if ( 'GET' !== $_SERVER['REQUEST_METHOD'] || ! $wpdb instanceof FSS_DB ) {
		return null;
	}

	return sprintf(
		'wordpress;dur=%.1f, database;dur=%.1f;desc="%d queries", connect;dur=%.1f',
		( microtime( true ) - $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000,
		$wpdb->query_seconds * 1000,
		$wpdb->num_queries,
		$wpdb->connect_seconds * 1000
	);
}

add_filter(
	'rest_pre_serve_request',
	function ( $served ) {
		$timing = fss_server_timing();

		if ( $timing && ! headers_sent() ) {
			header( 'Server-Timing: ' . $timing );
		}

		return $served;
	}
);

add_filter(
	'graphql_response_headers_to_send',
	function ( $headers ) {
		$timing = fss_server_timing();

		return $timing ? array( 'Server-Timing' => $timing ) + $headers : $headers;
	}
);
