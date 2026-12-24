<?php
/**
 * Plugin Name: Category order
 * Description: Gives the storefront the categories in the order they are dragged into under Products → Categories.
 * Version: 1.0.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 *
 * The Store API sorts categories by name unless it is asked for something else,
 * and it cannot be asked for the order that WooCommerce uses everywhere else.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'rest_request_before_callbacks',
	function ( $response, $handler, WP_REST_Request $request ) {
		if ( preg_match( '#^/wc/store(/v1)?/products/categories$#', $request->get_route() ) && ! isset( $request->get_query_params()['orderby'] ) ) {
			// Before WooCommerce turns "menu_order" into a query.
			add_action(
				'pre_get_terms',
				function ( WP_Term_Query $query ) {
					if ( array( 'product_cat' ) === (array) $query->query_vars['taxonomy'] && 'name' === $query->query_vars['orderby'] ) {
						$query->query_vars['orderby'] = 'menu_order';
					}
				},
				1
			);
		}

		return $response;
	},
	10,
	3
);
