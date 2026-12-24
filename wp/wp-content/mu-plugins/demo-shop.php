<?php
/**
 * Plugin Name: Demo shop
 * Description: Fills the shop with made-up products, reviews, articles, customers and orders to show it with, and takes them out again. See "Demo shop" in the menu.
 * Version: 1.0.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 *
 * This file only adds the page and the routes. Everything else is in the folder
 * of the same name and loads when it is asked for, so visitors never pay for it.
 */

defined( 'ABSPATH' ) || exit;

const FSS_DEMO_DIR = __DIR__ . '/demo-shop';

/** Loads what fills and empties the shop. */
function fss_demo_load(): void {
	foreach ( array( 'write', 'run', 'catalog', 'content', 'orders', 'remove' ) as $part ) {
		require_once FSS_DEMO_DIR . "/$part.php";
	}
}

add_action(
	'admin_menu',
	function () {
		add_menu_page(
			'Demo shop',
			'Demo shop',
			'manage_options',
			'demo-shop',
			function () {
				fss_demo_load();
				require FSS_DEMO_DIR . '/admin-page.php';
			},
			'dashicons-archive',
			57
		);
	}
);

/**
 * WooCommerce also accepts its REST keys here, because the name starts with
 * "wc-": the shop can be filled from a script as well as from the page.
 */
add_action(
	'rest_api_init',
	function () {
		$routes = array(
			'/status'   => array( 'GET', 'fss_demo_status' ),
			'/fill'     => array( 'POST', 'fss_demo_fill' ),
			'/remove'   => array( 'POST', 'fss_demo_remove' ),
			'/customer' => array( 'POST', 'fss_demo_customer_password' ),
		);
		foreach ( $routes as $route => list( $method, $callback ) ) {
			register_rest_route(
				'wc-demo/v1',
				$route,
				array(
					'methods'             => $method,
					'callback'            => function ( WP_REST_Request $request ) use ( $callback ) {
						fss_demo_load();
						try {
							return rest_ensure_response( $callback( $request ) );
						} catch ( Throwable $error ) {
							return new WP_Error( 'fss_demo_failed', $error->getMessage(), array( 'status' => 500 ) );
						}
					},
					'permission_callback' => function () {
						return current_user_can( 'manage_options' );
					},
				)
			);
		}
	}
);
