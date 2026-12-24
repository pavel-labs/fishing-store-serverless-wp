<?php
/**
 * Filling and removing happen in short steps: one call works for some seconds,
 * remembers how far it got and says what is left, and the page calls again.
 * Every portion is one transaction together with the progress it makes, so a
 * call that is cut off leaves nothing half done and nothing double.
 */

defined( 'ABSPATH' ) || exit;

const FSS_DEMO_STATE   = 'fss_demo_state';
const FSS_DEMO_LOCK    = 'fss_demo_lock';
const FSS_DEMO_CREATED = 'fss_demo_created';
const FSS_DEMO_SECONDS = 20;

/** What there is to do: function => label. Each gets the position reached and returns the next one, or null. */
const FSS_DEMO_FILL = array(
	'fss_demo_fill_start'      => 'Getting ready',
	'fss_demo_fill_pictures'   => 'Pictures',
	'fss_demo_fill_attributes' => 'Sizes, colours and brands',
	'fss_demo_fill_categories' => 'Departments and filters',
	'fss_demo_fill_products'   => 'Products, reviews and questions',
	'fss_demo_fill_articles'   => 'Articles and promotions',
	'fss_demo_fill_pages'      => 'Pages and coupons',
	'fss_demo_fill_delivery'   => 'Delivery',
	'fss_demo_fill_customers'  => 'Customers',
	'fss_demo_fill_orders'     => 'Orders',
	'fss_demo_fill_refunds'    => 'Refunds',
	'fss_demo_fill_finish'     => 'Counting',
);

const FSS_DEMO_REMOVE = array(
	'fss_demo_remove_orders'    => 'Orders',
	'fss_demo_remove_customers' => 'Customers',
	'fss_demo_remove_posts'     => 'Products, articles and pictures',
	'fss_demo_remove_terms'     => 'Departments, sizes, colours and delivery',
	'fss_demo_remove_finish'    => 'Counting',
);

/** A data file of the demo shop. */
function fss_demo_data( string $name ): array {
	static $data = array();

	if ( ! isset( $data[ $name ] ) ) {
		$data[ $name ] = json_decode( file_get_contents( FSS_DEMO_DIR . "/data/$name.json" ), true, 512, JSON_THROW_ON_ERROR );
	}

	return $data[ $name ];
}

/** `action` is "", "fill" or "remove"; `filled` tells whether the shop holds demo content. */
function fss_demo_state(): array {
	return (array) get_option( FSS_DEMO_STATE, array() ) + array(
		'action'   => '',
		'step'     => 0,
		'position' => 0,
		'filled'   => false,
		'notes'    => array(),
	);
}

function fss_demo_save_state( array $state ): void {
	update_option( FSS_DEMO_STATE, $state, false );
}

/** Remembers what was created but has no meta to carry the mark, until it is removed. */
function fss_demo_remember( string $kind, int $id ): void {
	$created            = (array) get_option( FSS_DEMO_CREATED, array() );
	$created[ $kind ][] = $id;
	update_option( FSS_DEMO_CREATED, $created, false );
}

/** A remark for the person who fills the shop, shown when it is done. */
function fss_demo_note( string $note ): void {
	$state            = fss_demo_state();
	$state['notes'][] = $note;
	fss_demo_save_state( $state );
}

/** What the page shows. */
function fss_demo_status(): array {
	$state = fss_demo_state();
	$steps = 'remove' === $state['action'] ? FSS_DEMO_REMOVE : FSS_DEMO_FILL;
	$busy  = '' !== $state['action'];
	$total = $busy ? max( 1, $state['total'] ?? 1 ) : 1;

	return array(
		'action'  => $state['action'],
		'filled'  => $state['filled'],
		'step'    => $busy ? array_values( $steps )[ $state['step'] ] : '',
		// Within a step the position says how far it is.
		'percent' => $busy ? (int) floor( 100 * ( $state['step'] + min( 1, $state['position'] / $total ) ) / count( $steps ) ) : 100,
		'notes'   => $state['notes'],
		'counts'  => $busy ? array() : ( $state['counts'] ?? array() ),
	);
}

function fss_demo_fill( WP_REST_Request $request ): array {
	$state = fss_demo_state();
	if ( ! function_exists( 'WC' ) ) {
		throw new RuntimeException( 'WooCommerce is not active.' );
	}
	if ( 'remove' === $state['action'] ) {
		throw new RuntimeException( 'The demo content is being removed. Finish that first.' );
	}
	if ( $state['filled'] && '' === $state['action'] ) {
		return fss_demo_status();
	}

	return fss_demo_work( 'fill', array( 'hide' => (bool) $request['hide'] ) );
}

function fss_demo_remove(): array {
	return fss_demo_work( 'remove', array() );
}

/** Works through the steps of an action until the time for one call is up. */
function fss_demo_work( string $action, array $options ): array {
	if ( ! fss_demo_lock() ) {
		// Another tab or a call that is still running does the work.
		return fss_demo_status() + array( 'waiting' => true );
	}

	try {
		fss_demo_quiet();
		$state = fss_demo_state();
		if ( $action !== $state['action'] ) {
			$state = array_merge( $state, array( 'action' => $action, 'step' => 0, 'position' => 0, 'total' => 1, 'notes' => array(), 'counts' => array(), 'now' => time() ), $options );
			fss_demo_save_state( $state );
		}

		$steps = array_keys( 'fill' === $action ? FSS_DEMO_FILL : FSS_DEMO_REMOVE );
		$until = microtime( true ) + FSS_DEMO_SECONDS;
		do {
			$running = fss_demo_portion( $steps );
		} while ( $running && microtime( true ) < $until );
	} finally {
		fss_demo_unlock();
	}

	return fss_demo_status();
}

/** One portion of one step. Returns whether something is left to do. */
function fss_demo_portion( array $steps ): bool {
	global $wpdb;

	$state = fss_demo_state();
	fss_demo_query( 'START TRANSACTION' );
	try {
		$next = $steps[ $state['step'] ]( $state['position'], $state );
		// A step may have left a note.
		$state = fss_demo_state();
		if ( null === $next ) {
			$state['step']++;
			$state['position'] = 0;
			$state['total']    = 1;
		} else {
			$state['position'] = $next['position'];
			$state['total']    = $next['total'];
		}

		$running = $state['step'] < count( $steps );
		if ( ! $running ) {
			$state['filled'] = 'fill' === $state['action'];
			$state['action'] = '';
			$state['step']   = 0;
		}
		fss_demo_save_state( $state );
		fss_demo_query( 'COMMIT' );
	} catch ( Throwable $error ) {
		$wpdb->query( 'ROLLBACK' );
		// The cache may hold what the database has just forgotten.
		wp_cache_flush();
		throw $error;
	}

	return $running;
}

/** One call at a time. A lock older than a call can live is left over from one that was cut off. */
function fss_demo_lock(): bool {
	global $wpdb;

	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name = %s AND option_value < %s", FSS_DEMO_LOCK, time() - 90 ) );

	return (bool) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off')", FSS_DEMO_LOCK, time() ) );
}

function fss_demo_unlock(): void {
	global $wpdb;

	$wpdb->delete( $wpdb->options, array( 'option_name' => FSS_DEMO_LOCK ) );
}

/** Made-up customers must not get mail, and no other service should hear about made-up orders. */
function fss_demo_quiet(): void {
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 55 );
	}
	add_filter( 'pre_wp_mail', '__return_true', 99 );
	add_filter( 'woocommerce_webhook_should_deliver', '__return_false', 99 );
	wp_defer_term_counting( true );
	wp_suspend_cache_invalidation( false );
}
