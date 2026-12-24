<?php
/**
 * Plugin Name: Demo shop, filled once
 * Description: Fills the live shop with the demo content after a deployment, without anybody at the button. Delete this file when that is done.
 * Version: 1.0.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 *
 * WordPress runs it as a scheduled job, in a request of its own, so visitors do
 * not wait. Every run works for some seconds and the next one goes on from there.
 */

defined( 'ABSPATH' ) || exit;

const FSS_DEMO_ONCE = 'fss_demo_once';

/** Never filled, or not finished yet. A shop that was emptied again stays empty. */
function fss_demo_once_to_do(): bool {
	$state = get_option( 'fss_demo_state' );

	return ! $state || 'fill' === $state['action'];
}

add_action(
	'init',
	function () {
		if ( fss_demo_once_to_do() && ! wp_next_scheduled( FSS_DEMO_ONCE ) ) {
			wp_schedule_single_event( time(), FSS_DEMO_ONCE );
		}
	}
);

add_action(
	FSS_DEMO_ONCE,
	function () {
		// A visit during the last run has scheduled one more, which may come much later.
		if ( ! fss_demo_once_to_do() ) {
			return;
		}

		fss_demo_load();
		$request = new WP_REST_Request( 'POST' );
		// The test products that were here before have no pictures. They become
		// drafts, and come back when the demo content is removed.
		$request->set_param( 'hide', true );
		fss_demo_fill( $request );
	}
);
