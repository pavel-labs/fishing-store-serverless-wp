<?php
/** Takes out everything that carries the mark of the demo shop, and nothing else. */

defined( 'ABSPATH' ) || exit;

/** Deletes the rows of some tables that belong to the ids. */
function fss_demo_delete( array $tables, array $ids ): void {
	if ( ! $ids ) {
		return;
	}
	foreach ( $tables as $table => $column ) {
		fss_demo_query( "DELETE FROM `$table` WHERE `$column` IN (" . fss_demo_list( $ids ) . ')' );
	}
}

/** How far a step is that always takes the next few of what is left. */
function fss_demo_left( int $position, int $done, string $count ): ?array {
	global $wpdb;

	$left = (int) $wpdb->get_var( $count ); // phpcs:ignore WordPress.DB.PreparedSQL
	if ( ! $left ) {
		return null;
	}

	return array( 'position' => $position + $done, 'total' => $position + $done + $left );
}

/** Comments with their meta. */
function fss_demo_delete_comments( array $post_ids ): void {
	global $wpdb;

	$comments = fss_demo_column( "SELECT comment_ID FROM $wpdb->comments WHERE comment_post_ID IN (" . fss_demo_list( $post_ids ) . ')' );
	fss_demo_delete( array( $wpdb->commentmeta => 'comment_id', $wpdb->comments => 'comment_ID' ), $comments );
}

function fss_demo_remove_orders( int $position ): ?array {
	global $wpdb;

	$prefix = $wpdb->prefix;
	$from   = "FROM {$prefix}wc_orders_meta WHERE meta_key = '" . FSS_DEMO_MARK . "'";
	$orders = fss_demo_column( "SELECT order_id $from ORDER BY order_id LIMIT 200" );
	$ids    = array_merge( $orders, fss_demo_column( "SELECT id FROM {$prefix}wc_orders WHERE parent_order_id IN (" . fss_demo_list( $orders ) . ')' ) );

	$items = fss_demo_column( "SELECT order_item_id FROM {$prefix}woocommerce_order_items WHERE order_id IN (" . fss_demo_list( $ids ) . ')' );
	fss_demo_delete( array( "{$prefix}woocommerce_order_itemmeta" => 'order_item_id' ), $items );
	fss_demo_delete_comments( $ids );
	fss_demo_delete(
		array(
			"{$prefix}woocommerce_order_items"   => 'order_id',
			"{$prefix}wc_order_product_lookup"   => 'order_id',
			"{$prefix}wc_order_coupon_lookup"    => 'order_id',
			"{$prefix}wc_order_stats"            => 'order_id',
			"{$prefix}wc_order_addresses"        => 'order_id',
			"{$prefix}wc_order_operational_data" => 'order_id',
			"{$prefix}wc_orders"                 => 'id',
			$wpdb->posts                         => 'ID',
			// Last, because this is how the orders are found.
			"{$prefix}wc_orders_meta"            => 'order_id',
		),
		$ids
	);

	return fss_demo_left( $position, count( $orders ), "SELECT COUNT(*) $from" );
}

function fss_demo_remove_customers( int $position ): ?array {
	global $wpdb;

	$from = "FROM $wpdb->usermeta WHERE meta_key = '" . FSS_DEMO_MARK . "'";
	$ids  = fss_demo_column( "SELECT user_id $from ORDER BY user_id LIMIT 250" );
	if ( $ids ) {
		// Somebody may have tried the shop out with one of these accounts.
		fss_demo_query( "UPDATE {$wpdb->prefix}wc_orders SET customer_id = 0 WHERE customer_id IN (" . fss_demo_list( $ids ) . ')' );
	}
	fss_demo_delete( array( "{$wpdb->prefix}wc_customer_lookup" => 'user_id', $wpdb->users => 'ID', $wpdb->usermeta => 'user_id' ), $ids );

	return fss_demo_left( $position, count( $ids ), "SELECT COUNT(*) $from" );
}

/** Products, variants, articles, pages, coupons and pictures. */
function fss_demo_remove_posts( int $position ): ?array {
	global $wpdb;

	$from  = "FROM $wpdb->postmeta WHERE meta_key = '" . FSS_DEMO_MARK . "'";
	$posts = fss_demo_column( "SELECT post_id $from ORDER BY post_id LIMIT 300" );
	// Variants and earlier versions that were added by hand go with their product or article.
	$ids = array_unique( array_merge( $posts, fss_demo_column( "SELECT ID FROM $wpdb->posts WHERE post_type IN ('product_variation','revision') AND post_parent IN (" . fss_demo_list( $posts ) . ')' ) ) );

	fss_demo_delete_comments( $ids );
	if ( $ids ) {
		// Whatever else has come to use one of the pictures.
		$pictures = array_map( 'strval', $ids );
		fss_demo_query( "DELETE FROM $wpdb->termmeta WHERE meta_key = 'thumbnail_id' AND meta_value IN (" . fss_demo_list( $pictures ) . ')' );
		fss_demo_query( "DELETE FROM $wpdb->postmeta WHERE meta_key = '_thumbnail_id' AND meta_value IN (" . fss_demo_list( $pictures ) . ')' );
	}
	fss_demo_delete(
		array(
			"{$wpdb->prefix}wc_product_meta_lookup"       => 'product_id',
			"{$wpdb->prefix}wc_product_attributes_lookup" => 'product_id',
			$wpdb->term_relationships                      => 'object_id',
			$wpdb->posts                                   => 'ID',
			$wpdb->postmeta                                => 'post_id',
		) + ( defined( 'PQ_TABLE' ) ? array( PQ_TABLE => 'product_id' ) : array() ),
		$ids
	);

	return fss_demo_left( $position, count( $posts ), "SELECT COUNT(*) $from" );
}

/** Terms that nothing else has come to use in the meantime. */
function fss_demo_remove_terms(): ?array {
	global $wpdb;

	$terms = fss_demo_rows(
		"SELECT tt.term_id, tt.term_taxonomy_id FROM $wpdb->term_taxonomy tt
		JOIN $wpdb->termmeta m ON m.term_id = tt.term_id AND m.meta_key = '" . FSS_DEMO_MARK . "'
		LEFT JOIN $wpdb->term_relationships used ON used.term_taxonomy_id = tt.term_taxonomy_id
		LEFT JOIN ( SELECT DISTINCT child.parent FROM $wpdb->term_taxonomy child JOIN $wpdb->term_relationships r ON r.term_taxonomy_id = child.term_taxonomy_id ) parents ON parents.parent = tt.term_id
		WHERE used.object_id IS NULL AND parents.parent IS NULL"
	);
	foreach ( array_chunk( $terms, 300 ) as $chunk ) {
		$ids = array_column( $chunk, 'term_id' );
		fss_demo_delete( array( $wpdb->term_taxonomy => 'term_taxonomy_id' ), array_column( $chunk, 'term_taxonomy_id' ) );
		fss_demo_delete( array( $wpdb->terms => 'term_id', $wpdb->termmeta => 'term_id' ), $ids );
	}
	Automattic\WooCommerce\Internal\Admin\CategoryLookup::instance()->regenerate();

	$created = (array) get_option( FSS_DEMO_CREATED, array() );
	if ( defined( 'CFC_TABLE_FILTERS' ) ) {
		fss_demo_delete( array( CFC_TABLE_FILTERS => 'category_id' ), $created['filters'] ?? array() );
	}
	foreach ( $created['attributes'] ?? array() as $id ) {
		$taxonomy = wc_attribute_taxonomy_name_by_id( $id );
		if ( $taxonomy && ! $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM $wpdb->term_taxonomy WHERE taxonomy = %s LIMIT 1", $taxonomy ) ) ) {
			wc_delete_attribute( $id );
		}
	}
	foreach ( $created['delivery'] ?? array() as $id ) {
		$zone = WC_Shipping_Zones::get_zone_by( 'instance_id', $id );
		if ( $zone ) {
			$zone->delete_shipping_method( $id );
		}
	}
	delete_option( FSS_DEMO_CREATED );

	return null;
}

function fss_demo_remove_finish(): ?array {
	global $wpdb;

	// What was hidden for the demo shop comes back, unless somebody has already seen to it.
	$hidden = fss_demo_column( "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_demo_shop_hidden'" );
	if ( $hidden ) {
		fss_demo_query( "UPDATE $wpdb->posts SET post_status = 'publish' WHERE post_status = 'draft' AND ID IN (" . fss_demo_list( $hidden ) . ')' );
		fss_demo_query( "DELETE FROM $wpdb->postmeta WHERE meta_key = '_demo_shop_hidden'" );
	}
	fss_demo_recount();

	return null;
}
