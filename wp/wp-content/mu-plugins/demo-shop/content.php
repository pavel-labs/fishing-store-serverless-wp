<?php
/** Articles, promotions, banners, pages and coupons. */

defined( 'ABSPATH' ) || exit;

/** Who writes in the blog: customers' accounts, so that nobody can publish with them. */
const FSS_DEMO_AUTHORS = array(
	'marta.zielinska' => array( 'Marta', 'Zielinska' ),
	'tomasz.wrona'    => array( 'Tomasz', 'Wrona' ),
	'ewa.lis'         => array( 'Ewa', 'Lis' ),
);

/**
 * Creates customers' accounts and returns their ids by login. Nobody can sign in
 * to them: what is stored as the password is not the hash of any.
 *
 * @param array $people login => ( first name, last name, days since sign-up, further meta )
 */
function fss_demo_insert_users( array $people ): array {
	global $wpdb;

	$ids = fn() => array_map( 'intval', fss_demo_pairs( "SELECT user_login, ID FROM $wpdb->users WHERE user_login IN (" . fss_demo_list( array_keys( $people ) ) . ')' ) );
	$new = array_diff_key( $people, $ids() );
	$rows = array();
	foreach ( $new as $login => $person ) {
		$rows[] = array(
			'user_login'          => $login,
			'user_pass'           => '!demo',
			'user_nicename'       => sanitize_title( str_replace( '.', '-', $login ) ),
			'user_email'          => "$login@example.com",
			'user_url'            => '',
			'user_registered'     => fss_demo_date( $person[2] ?? 200, $login ),
			'user_activation_key' => '',
			'user_status'         => 0,
			'display_name'        => "$person[0] $person[1]",
		);
	}
	fss_demo_insert( $wpdb->users, $rows );

	$all  = $ids();
	$meta = array();
	foreach ( $new as $login => $person ) {
		$meta[ $all[ $login ] ] = array(
			'nickname'                          => $login,
			'first_name'                        => $person[0],
			'last_name'                         => $person[1],
			'description'                       => '',
			'rich_editing'                      => 'true',
			'syntax_highlighting'               => 'true',
			'comment_shortcuts'                 => 'false',
			'admin_color'                       => 'fresh',
			'use_ssl'                           => '0',
			'show_admin_bar_front'              => 'true',
			'locale'                            => '',
			$wpdb->get_blog_prefix() . 'capabilities' => array( 'customer' => true ),
			$wpdb->get_blog_prefix() . 'user_level' => '0',
			FSS_DEMO_MARK                       => '1',
		) + ( $person[3] ?? array() );
	}
	fss_demo_insert_meta( $wpdb->usermeta, 'user_id', $meta );

	return $all;
}

/** Turns {cat:…}, {product:…} and {post:…} into addresses of the storefront. */
function fss_demo_links( string $html, array $posts = array() ): string {
	global $wpdb;
	static $products = null;

	$products ??= fss_demo_pairs( "SELECT p.post_name, p.ID FROM $wpdb->posts p JOIN $wpdb->postmeta m ON m.post_id = p.ID WHERE p.post_type = 'product' AND m.meta_key = '" . FSS_DEMO_MARK . "'" );
	$categories = fss_demo_category_ids();

	return preg_replace_callback(
		'/\{(cat|product|post):([a-z0-9-]+)\}/',
		function ( $match ) use ( $products, $categories, $posts ) {
			switch ( $match[1] ) {
				case 'cat':
					return '/catalog/?categoryId=' . $categories[ $match[2] ]['id'];
				case 'product':
					return '/catalog/product/' . $products[ $match[2] ] . '/';
				default:
					// The storefront addresses articles by their WPGraphQL id.
					return '/blog/post/' . base64_encode( 'post:' . $posts[ $match[2] ] ) . '/'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			}
		},
		$html
	);
}

function fss_demo_fill_articles(): ?array {
	global $wpdb;

	$shop       = fss_demo_data( 'shop' );
	$pictures   = fss_demo_picture_ids();
	$authors    = array_values( fss_demo_insert_users( FSS_DEMO_AUTHORS ) );
	$categories = fss_demo_terms( 'category', array_map( fn( $slug ) => array( 'slug' => $slug ), $shop['postCategories'] ) );
	$tags       = fss_demo_terms( 'post_tag', array_fill_keys( array_merge( ...array_column( $shop['posts'], 'tags' ) ), array() ) );

	$posts = array();
	foreach ( $shop['posts'] as $post ) {
		$posts[ $post['slug'] ] = array(
			'title'   => $post['title'],
			'excerpt' => $post['excerpt'],
			'content' => $post['html'],
			'date'    => fss_demo_date( $post['days'], $post['slug'] ),
			'author'  => fss_demo_pick( 'author ' . $post['slug'], $authors ),
		);
	}
	$ids = fss_demo_insert_posts( 'post', $posts );

	$meta      = array();
	$relations = array();
	foreach ( $shop['posts'] as $post ) {
		$id          = $ids[ $post['slug'] ];
		$meta[ $id ] = array( '_thumbnail_id' => $pictures[ $post['image'] ], FSS_DEMO_MARK => '1' );
		foreach ( $post['cats'] as $name ) {
			$relations[] = array( 'object_id' => $id, 'term_taxonomy_id' => $categories[ $name ]['tt'], 'term_order' => 0 );
		}
		foreach ( $post['tags'] as $name ) {
			$relations[] = array( 'object_id' => $id, 'term_taxonomy_id' => $tags[ $name ]['tt'], 'term_order' => 0 );
		}
		// Articles link to each other, so this has to wait until all have an id.
		$html = fss_demo_links( $post['html'], $ids );
		if ( $html !== $post['html'] ) {
			$wpdb->update( $wpdb->posts, array( 'post_content' => $html ), array( 'ID' => $id ) );
		}
	}
	fss_demo_insert_meta( $wpdb->postmeta, 'post_id', $meta );
	fss_demo_insert( $wpdb->term_relationships, $relations );

	return null;
}

function fss_demo_fill_pages(): ?array {
	global $wpdb;

	$shop  = fss_demo_data( 'shop' );
	$posts = array();
	foreach ( $shop['posts'] as $post ) {
		$posts[] = $post['slug'];
	}
	$posts = array_map( 'intval', fss_demo_pairs( "SELECT post_name, ID FROM $wpdb->posts WHERE post_type = 'post' AND post_name IN (" . fss_demo_list( $posts ) . ')' ) );

	// The storefront finds pages by their slug, so an existing one stays in charge.
	$existing = fss_demo_column( "SELECT post_name FROM $wpdb->posts WHERE post_type = 'page' AND post_status = 'publish' AND post_name IN (" . fss_demo_list( array_column( $shop['pages'], 'slug' ) ) . ')' );
	$pages    = array();
	foreach ( $shop['pages'] as $page ) {
		if ( in_array( $page['slug'], $existing, true ) ) {
			fss_demo_note( sprintf( 'The page "%s" was here before and stays as it is.', $page['title'] ) );
			continue;
		}
		$pages[ $page['slug'] ] = array(
			'title'   => $page['title'],
			'content' => fss_demo_links( $page['html'], $posts ),
			'date'    => fss_demo_date( 320, 'page ' . $page['slug'] ),
		);
	}
	fss_demo_insert_meta( $wpdb->postmeta, 'post_id', array_fill_keys( fss_demo_insert_posts( 'page', $pages ), array( FSS_DEMO_MARK => '1' ) ) );

	$categories = fss_demo_category_ids();
	foreach ( $shop['coupons'] as $values ) {
		if ( wc_get_coupon_id_by_code( $values['code'] ) ) {
			fss_demo_note( sprintf( 'The coupon "%s" was here before and stays as it is.', strtoupper( $values['code'] ) ) );
			continue;
		}
		$coupon = new WC_Coupon();
		$coupon->set_code( $values['code'] );
		$coupon->set_description( $values['about'] );
		$coupon->set_discount_type( $values['type'] );
		$coupon->set_amount( $values['amount'] );
		$coupon->set_minimum_amount( $values['min'] ?? '' );
		$coupon->set_usage_limit_per_user( $values['limit'] ?? 0 );
		$coupon->set_product_categories( array_map( fn( $slug ) => $categories[ $slug ]['id'], $values['cats'] ?? array() ) );
		$coupon->add_meta_data( FSS_DEMO_MARK, '1' );
		$coupon->save();
	}

	return null;
}

/** Whether some delivery is free already, by a rule of the shop's owner or by ours. */
function fss_demo_delivery_is_free(): bool {
	global $wpdb;

	return (bool) fss_demo_column( "SELECT instance_id FROM {$wpdb->prefix}woocommerce_shipping_zone_methods WHERE method_id = 'free_shipping' LIMIT 1" );
}

/**
 * Delivery within the country of the shop is free from 100 zł, as the storefront
 * and the texts say. The shop's own ways of delivery and their prices stay.
 */
function fss_demo_fill_delivery(): ?array {
	global $wpdb;

	if ( fss_demo_delivery_is_free() ) {
		return null;
	}

	$home    = array( 'country' => WC()->countries->get_base_country(), 'state' => '', 'postcode' => '' );
	$zone    = WC_Shipping_Zones::get_zone_matching_package( array( 'destination' => $home ) );
	$methods = array(
		'free_shipping' => array( 'title' => 'Free delivery', 'requires' => 'min_amount', 'min_amount' => '100', 'ignore_discounts' => 'no' ),
	);
	if ( ! $zone->get_shipping_methods() ) {
		// Otherwise nobody could order for less.
		$methods['flat_rate'] = array( 'title' => 'Courier', 'tax_status' => 'none', 'cost' => '14.90' );
	}

	// A cart starts with the first way of delivery it can have.
	fss_demo_query( "UPDATE {$wpdb->prefix}woocommerce_shipping_zone_methods SET method_order = method_order + 1 WHERE zone_id = {$zone->get_id()}" );
	foreach ( $methods as $method => $settings ) {
		$id = $zone->add_shipping_method( $method );
		update_option( "woocommerce_{$method}_{$id}_settings", $settings );
		fss_demo_remember( 'delivery', $id );
		if ( 'free_shipping' === $method ) {
			fss_demo_query( "UPDATE {$wpdb->prefix}woocommerce_shipping_zone_methods SET method_order = 1 WHERE instance_id = $id" );
		}
	}

	return null;
}
