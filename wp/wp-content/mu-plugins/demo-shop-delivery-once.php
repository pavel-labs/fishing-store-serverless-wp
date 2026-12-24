<?php
/**
 * Plugin Name: Free delivery for a demo shop that is full already
 * Description: The live shop was filled before the demo content had "Free delivery". Adds it once after a deployment. Delete this file when that is done.
 * Version: 1.0.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 */

defined( 'ABSPATH' ) || exit;

const FSS_DEMO_DELIVERY_ONCE = 'fss_demo_delivery_once';

/** Only in a shop that holds the demo content. */
function fss_demo_delivery_to_do(): bool {
	$state = get_option( 'fss_demo_state' );
	if ( empty( $state['filled'] ) || '' !== $state['action'] ) {
		return false;
	}
	fss_demo_load();

	return ! fss_demo_delivery_is_free();
}

add_action(
	'init',
	function () {
		if ( ! wp_next_scheduled( FSS_DEMO_DELIVERY_ONCE ) && fss_demo_delivery_to_do() ) {
			wp_schedule_single_event( time(), FSS_DEMO_DELIVERY_ONCE );
		}
	}
);

add_action(
	FSS_DEMO_DELIVERY_ONCE,
	function () {
		// Another visit may have been faster.
		if ( fss_demo_delivery_to_do() ) {
			fss_demo_fill_delivery();
		}
	}
);
