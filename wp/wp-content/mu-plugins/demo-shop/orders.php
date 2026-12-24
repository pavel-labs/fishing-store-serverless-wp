<?php
/** Customers, a year of their orders, and the statistics WooCommerce derives from those. */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Internal\Admin\Schedulers\OrdersScheduler;
use Automattic\WooCommerce\Utilities\OrderUtil;

const FSS_DEMO_CUSTOMERS = 500;
const FSS_DEMO_ORDERS    = 2400;

/** The account to show the shop with. Its password is set in wp-admin when it is needed. */
const FSS_DEMO_CUSTOMER = 'anna.demo';

/**
 * Who orders when, oldest first: customer number, time, status and whether it is
 * the customer's first order. Number 0 is the account to show the shop with.
 */
function fss_demo_order_plan( array $state ): array {
	static $plan = null;

	if ( null !== $plan ) {
		return $plan;
	}

	$plan = array();
	for ( $n = 0; $n < FSS_DEMO_ORDERS; $n++ ) {
		// More and more orders towards today, and none in the middle of the night.
		$time = $state['now'] - (int) ( 365 * DAY_IN_SECONDS * ( 1 - ( $n + .5 ) / FSS_DEMO_ORDERS ) ** 1.3 );
		if ( gmdate( 'G', $time ) < 5 ) {
			$time = min( $time + 9 * HOUR_IN_SECONDS, $state['now'] - 300 );
		}
		$age  = ( $state['now'] - $time ) / DAY_IN_SECONDS;
		$luck = fss_demo_number( "status $n", 1000 );
		if ( $age < 1.5 ) {
			$status = $luck < 760 ? 'processing' : ( $luck < 880 ? 'on-hold' : ( $luck < 940 ? 'pending' : 'completed' ) );
		} elseif ( $age < 5 ) {
			$status = $luck < 560 ? 'completed' : ( $luck < 950 ? 'processing' : 'cancelled' );
		} else {
			$status = $luck < 940 ? 'completed' : ( $luck < 980 ? 'cancelled' : 'failed' );
		}

		// A few customers order often, most of them once or twice.
		$customer = 1 + (int) floor( ( FSS_DEMO_CUSTOMERS - 1 ) * ( fss_demo_number( "customer $n", 10000 ) / 10000 ) ** 1.7 );
		if ( 60 === $n % 160 || FSS_DEMO_ORDERS - 4 === $n ) {
			$customer = 0;
			$status   = $age < 5 ? 'processing' : 'completed';
		}
		$plan[] = array( 'n' => $n, 'customer' => $customer, 'time' => $time, 'status' => $status );
	}

	usort( $plan, fn( $a, $b ) => array( $a['time'], $a['n'] ) <=> array( $b['time'], $b['n'] ) );

	// WooCommerce does not count an order that came to nothing as a customer's first one.
	$first = array();
	foreach ( $plan as $order ) {
		if ( ! in_array( $order['status'], array( 'pending', 'cancelled', 'failed' ), true ) ) {
			$first[ $order['customer'] ] ??= $order['n'];
		}
	}
	foreach ( $plan as &$order ) {
		$order['first'] = ( $first[ $order['customer'] ] ?? $order['n'] ) === $order['n'];
	}

	return $plan;
}

/** The made-up customers: login => ( first name, last name, days since sign-up, meta ). */
function fss_demo_people( array $state ): array {
	static $people = null;

	if ( null !== $people ) {
		return $people;
	}

	$names = fss_demo_data( 'people' );
	$first = array();
	foreach ( fss_demo_order_plan( $state ) as $order ) {
		$first[ $order['customer'] ] ??= ( $state['now'] - $order['time'] ) / DAY_IN_SECONDS;
	}

	$people = array();
	for ( $n = 0; $n < FSS_DEMO_CUSTOMERS; $n++ ) {
		$name  = fss_demo_pick( "first $n", $names['first'] );
		$last  = fss_demo_pick( "last $n", $names['last'] );
		$login = sanitize_title( $name ) . '.' . sanitize_title( $last );
		if ( isset( $people[ $login ] ) ) {
			$login .= $n;
		}
		if ( 0 === $n ) {
			list( $name, $last, $login ) = array( 'Anna', 'Nowak', FSS_DEMO_CUSTOMER );
		}
		list( $city, $postcode ) = fss_demo_pick( "city $n", $names['cities'] );

		$address = array(
			'first_name' => $name,
			'last_name'  => $last,
			'address_1'  => fss_demo_pick( "street $n", $names['streets'] ) . ' ' . ( 1 + fss_demo_number( "house $n", 98 ) ),
			'city'       => $city,
			'postcode'   => sprintf( $postcode, 1 + fss_demo_number( "postcode $n", 98 ) ),
			'country'    => 'PL',
			// No Polish number starts with a zero.
			'phone'      => sprintf( '+48 000 %03d %03d', fss_demo_number( "phone $n", 1000 ), $n ),
		);
		$meta    = array( 'billing_email' => "$login@example.com" );
		foreach ( $address as $key => $value ) {
			$meta[ "billing_$key" ]  = $value;
			$meta[ "shipping_$key" ] = $value;
		}

		$people[ $login ] = array( $name, $last, ( $first[ $n ] ?? fss_demo_number( "idle $n", 300 ) ) + 1, $meta, $address );
	}

	return $people;
}

function fss_demo_fill_customers( int $position, array $state ): ?array {
	global $wpdb;

	$portion = array_slice( fss_demo_people( $state ), $position, 100, true );
	$ids     = fss_demo_insert_users( $portion );

	$known = fss_demo_pairs( "SELECT user_id, customer_id FROM {$wpdb->prefix}wc_customer_lookup WHERE user_id IN (" . fss_demo_list( $ids ) . ')' );
	$rows  = array();
	foreach ( $portion as $login => list( $first, $last, $days, , $address ) ) {
		if ( ! isset( $known[ $ids[ $login ] ] ) ) {
			$signed_up = fss_demo_date( $days, $login );
			$rows[]    = array(
				'user_id'          => $ids[ $login ],
				'username'         => $login,
				'first_name'       => $first,
				'last_name'        => $last,
				'email'            => "$login@example.com",
				'date_last_active' => $signed_up,
				'date_registered'  => $signed_up,
				'country'          => $address['country'],
				'postcode'         => $address['postcode'],
				'city'             => $address['city'],
				'state'            => '',
			);
		}
	}
	fss_demo_insert( $wpdb->prefix . 'wc_customer_lookup', $rows );

	if ( isset( $ids[ FSS_DEMO_CUSTOMER ] ) ) {
		$favourites = fss_demo_column( "SELECT p.ID FROM $wpdb->posts p JOIN {$wpdb->prefix}wc_product_meta_lookup l ON l.product_id = p.ID JOIN $wpdb->postmeta m ON m.post_id = p.ID AND m.meta_key = '" . FSS_DEMO_MARK . "' WHERE p.post_type = 'product' AND l.rating_count > 12 ORDER BY l.average_rating DESC, p.ID LIMIT 9" );
		update_user_meta( $ids[ FSS_DEMO_CUSTOMER ], 'wishlist_product_ids', wp_json_encode( array_map( 'intval', $favourites ) ) );
	}

	$position += 100;

	return $position < FSS_DEMO_CUSTOMERS ? array( 'position' => $position, 'total' => FSS_DEMO_CUSTOMERS ) : null;
}

// ─── Orders ─────────────────────────────────────────────────────────────────

/** What can be ordered: product => ( sold, offers ), an offer being ( id, name, price, chosen values ). */
function fss_demo_goods(): array {
	global $wpdb;
	static $goods = null;

	if ( null !== $goods ) {
		return $goods;
	}

	$chosen = array();
	foreach ( fss_demo_rows( "SELECT m.post_id, m.meta_key, m.meta_value FROM $wpdb->postmeta m JOIN $wpdb->postmeta d ON d.post_id = m.post_id AND d.meta_key = '" . FSS_DEMO_MARK . "' WHERE m.meta_key LIKE 'attribute\_pa\_%'" ) as $row ) {
		$chosen[ $row->post_id ][ substr( $row->meta_key, 10 ) ] = $row->meta_value;
	}

	$goods = array();
	$rows  = fss_demo_rows( "SELECT p.ID, p.post_parent, p.post_type, p.post_title, l.min_price, l.stock_quantity, l.total_sales FROM $wpdb->posts p JOIN $wpdb->postmeta d ON d.post_id = p.ID AND d.meta_key = '" . FSS_DEMO_MARK . "' JOIN {$wpdb->prefix}wc_product_meta_lookup l ON l.product_id = p.ID WHERE p.post_type IN ('product','product_variation') ORDER BY p.post_type, p.ID" );
	foreach ( $rows as $row ) {
		$product = (int) ( $row->post_parent ? $row->post_parent : $row->ID );
		if ( 'product' === $row->post_type ) {
			$goods[ $product ] = array( 'sold' => (int) $row->total_sales, 'offers' => array() );
		}
		if ( null !== $row->stock_quantity ) {
			$goods[ $product ]['offers'][] = array( (int) $row->ID, $row->post_title, (float) $row->min_price, $chosen[ $row->ID ] ?? array() );
		}
	}

	return $goods;
}

/** A product, the more likely the better it sells. */
function fss_demo_popular( string $key ): int {
	static $ids  = array();
	static $sums = array();

	if ( ! $ids ) {
		$sum = 0;
		foreach ( fss_demo_goods() as $id => $product ) {
			$sum   += $product['sold'] + 3;
			$ids[]  = $id;
			$sums[] = $sum;
		}
	}

	$wanted = fss_demo_number( $key, end( $sums ) );
	$low    = 0;
	$high   = count( $sums ) - 1;
	while ( $low < $high ) {
		$middle = intdiv( $low + $high, 2 );
		if ( $sums[ $middle ] > $wanted ) {
			$high = $middle;
		} else {
			$low = $middle + 1;
		}
	}

	return $ids[ $low ];
}

/** The lines of an order: product, offer, number, value before and after the coupon. */
function fss_demo_order_lines( int $n ): array {
	$count = array( 1, 1, 1, 1, 2, 2, 2, 3, 3, 4 )[ fss_demo_number( "lines $n", 10 ) ];
	$lines = array();
	for ( $i = 0; $i < $count; $i++ ) {
		$product = fss_demo_popular( "product $n $i" );
		$offer   = fss_demo_pick( "offer $n $i", fss_demo_goods()[ $product ]['offers'] );
		$most    = $offer[2] < 30 ? 5 : ( $offer[2] < 100 ? 2 : 1 );
		$number  = 1 + fss_demo_number( "number $n $i", $most );
		// Two variants of a product would be hard to tell apart when the lines are read back.
		$lines[ $product ] = array( $product, $offer, $number, round( $offer[2] * $number, 2 ), round( $offer[2] * $number, 2 ) );
	}

	return array_values( $lines );
}

/** Takes the coupon of an order off its lines and returns it as ( code, discount ), or null. */
function fss_demo_order_coupon( array $order, array &$lines ): ?array {
	$sum = array_sum( array_column( $lines, 3 ) );
	if ( 0 === $order['customer'] ) {
		return null;
	}
	if ( $order['first'] && $sum >= 100 && fss_demo_number( "welcome {$order['n']}", 100 ) < 38 ) {
		foreach ( $lines as &$line ) {
			$line[4] = round( $line[3] * .9, 2 );
		}
		unset( $line );
		$code = 'welcome10';
	} elseif ( $sum >= 300 && fss_demo_number( "tight {$order['n']}", 100 ) < 9 ) {
		$left = 30.0;
		foreach ( $lines as $i => &$line ) {
			$share   = $i === count( $lines ) - 1 ? $left : round( 30 * $line[3] / $sum, 2 );
			$left    = round( $left - $share, 2 );
			$line[4] = round( $line[3] - $share, 2 );
		}
		unset( $line );
		$code = 'tightlines';
	} else {
		return null;
	}

	return array( $code, round( $sum - array_sum( array_column( $lines, 4 ) ), 2 ) );
}

function fss_demo_fill_orders( int $position, array $state ): ?array {
	if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
		fss_demo_note( 'WooCommerce still keeps orders among the posts here, so there are no demo orders. High-performance order storage is switched on under WooCommerce → Settings → Advanced → Features.' );
		return null;
	}

	fss_demo_insert_orders( array_slice( fss_demo_order_plan( $state ), $position, 100 ), $state );
	$position += 100;

	return $position < FSS_DEMO_ORDERS ? array( 'position' => $position, 'total' => FSS_DEMO_ORDERS ) : null;
}

function fss_demo_insert_orders( array $plan, array $state ): void {
	global $wpdb;

	$people    = fss_demo_people( $state );
	$logins    = array_keys( $people );
	$users     = array_map( 'intval', fss_demo_pairs( "SELECT user_login, ID FROM $wpdb->users WHERE user_login IN (" . fss_demo_list( array_unique( array_map( fn( $order ) => $logins[ $order['customer'] ], $plan ) ) ) . ')' ) );
	$customers = array_map( 'intval', fss_demo_pairs( "SELECT user_id, customer_id FROM {$wpdb->prefix}wc_customer_lookup WHERE user_id IN (" . fss_demo_list( $users ) . ')' ) );
	$coupons   = array(
		'welcome10'  => wc_get_coupon_id_by_code( 'welcome10' ),
		'tightlines' => wc_get_coupon_id_by_code( 'tightlines' ),
	);
	$currency  = get_woocommerce_currency();
	$prefix    = $wpdb->prefix;
	$gmt       = fn( ?int $time ) => $time ? gmdate( 'Y-m-d H:i:s', $time ) : null;
	$local     = fn( ?int $time ) => $time ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $time ) ) : null;

	// WooCommerce reserves the number of an order in the table of posts.
	$posts = array();
	foreach ( $plan as $order ) {
		$posts[ 'demo-order-' . $order['n'] ] = array( 'status' => 'draft', 'date' => $gmt( $order['time'] ), 'author' => 0, 'comment_count' => 1 );
	}
	$ids = fss_demo_insert_posts( 'shop_order_placehold', $posts );

	$tables  = array_fill_keys( array( 'orders', 'addresses', 'operational', 'items', 'notes', 'stats', 'coupon_stats' ), array() );
	$meta    = array();
	$details = array();
	$active  = array();

	foreach ( $plan as $order ) {
		$n         = $order['n'];
		$id        = $ids[ "demo-order-$n" ];
		$login     = $logins[ $order['customer'] ];
		$address   = $people[ $login ][4];
		$email     = "$login@example.com";
		$customer  = $customers[ $users[ $login ] ];
		$lines     = fss_demo_order_lines( $n );
		$coupon    = fss_demo_order_coupon( $order, $lines );
		$goods     = round( array_sum( array_column( $lines, 4 ) ), 2 );
		$pieces    = array_sum( array_column( $lines, 2 ) );
		$free      = $goods >= 100;
		$locker    = fss_demo_number( "locker $n", 100 ) < 45;
		$shipping  = $free ? 0 : ( $locker ? 11.9 : 14.9 );
		$total     = round( $goods + $shipping, 2 );
		$active[ $customer ] = max( $active[ $customer ] ?? 0, $order['time'] );

		$luck   = fss_demo_number( "payment $n", 100 );
		$method = 'on-hold' === $order['status'] ? 'bacs' : ( $luck < 62 || in_array( $order['status'], array( 'pending', 'failed' ), true ) ? 'stripe' : ( $luck < 84 ? 'cod' : 'bacs' ) );
		$titles = array( 'stripe' => 'Credit / Debit Card', 'cod' => 'Cash on delivery', 'bacs' => 'Direct bank transfer' );
		$done   = 'completed' === $order['status'] ? min( $order['time'] + DAY_IN_SECONDS + fss_demo_number( "done $n", 2 * DAY_IN_SECONDS ), $state['now'] ) : null;
		$bought = in_array( $order['status'], array( 'processing', 'completed' ), true );
		$paid   = ! $bought ? null : ( 'cod' === $method ? $done : min( $order['time'] + ( 'bacs' === $method ? 20 * HOUR_IN_SECONDS : 90 ), $state['now'] ) );
		$status = 'wc-' . $order['status'];

		$tables['orders'][] = array(
			'id'                   => $id,
			'status'               => $status,
			'currency'             => $currency,
			'type'                 => 'shop_order',
			'tax_amount'           => 0,
			'total_amount'         => $total,
			'customer_id'          => $users[ $login ],
			'billing_email'        => $email,
			'date_created_gmt'     => $gmt( $order['time'] ),
			'date_updated_gmt'     => $gmt( $done ?? $order['time'] ),
			'parent_order_id'      => 0,
			'payment_method'       => $method,
			'payment_method_title' => $titles[ $method ],
			'transaction_id'       => '',
			'ip_address'           => '',
			'user_agent'           => '',
			'customer_note'        => fss_demo_number( "note $n", 100 ) < 6 ? fss_demo_pick( "note text $n", array( 'Please call before delivery.', 'It is a present, no invoice in the parcel, please.', 'Please pack the rod well.', 'You can leave it with the neighbours.' ) ) : '',
		);
		foreach ( array( 'billing', 'shipping' ) as $kind ) {
			$tables['addresses'][] = array( 'order_id' => $id, 'address_type' => $kind ) + $address + array( 'email' => 'billing' === $kind ? $email : null );
		}
		$tables['operational'][] = array(
			'order_id'                    => $id,
			'created_via'                 => 'store-api',
			'woocommerce_version'         => WC_VERSION,
			'prices_include_tax'          => 0,
			'coupon_usages_are_counted'   => 1,
			'download_permission_granted' => $bought ? 1 : 0,
			'cart_hash'                   => '',
			'new_order_email_sent'        => 1,
			'order_key'                   => 'wc_order_' . wp_generate_password( 13, false ),
			'order_stock_reduced'         => $bought ? 1 : 0,
			'date_paid_gmt'               => $gmt( $paid ),
			'date_completed_gmt'          => $gmt( $done ),
			'shipping_tax_amount'         => 0,
			'shipping_total_amount'       => $shipping,
			'discount_tax_amount'         => 0,
			'discount_total_amount'       => $coupon[1] ?? 0,
			'recorded_sales'              => $bought ? 1 : 0,
		);

		$index       = implode( ' ', array( $address['first_name'], $address['last_name'], '', $address['address_1'], '', $address['city'], '', $address['postcode'], $address['country'] ) );
		$origin      = fss_demo_pick( "origin $n", array( array( 'typein', '(direct)' ), array( 'typein', '(direct)' ), array( 'organic', 'google' ), array( 'organic', 'google' ), array( 'organic', 'google' ), array( 'organic', 'bing' ), array( 'referral', 'facebook.com' ), array( 'referral', 'youtube.com' ), array( 'utm', 'newsletter' ) ) );
		$meta[ $id ] = array(
			'_billing_address_index'             => "$index $email {$address['phone']}",
			'_shipping_address_index'            => "$index {$address['phone']}",
			'_wc_order_attribution_source_type'  => $origin[0],
			'_wc_order_attribution_utm_source'   => $origin[1],
			'_wc_order_attribution_device_type'  => fss_demo_number( "device $n", 100 ) < 64 ? 'Mobile' : 'Desktop',
			FSS_DEMO_MARK                        => '1',
		);

		foreach ( $lines as list( $product, $offer, $number, $before, $after ) ) {
			$tables['items'][]                     = array( 'order_item_name' => $offer[1], 'order_item_type' => 'line_item', 'order_id' => $id );
			$details[ "$id line_item $offer[1]" ] = array(
				'meta'  => array(
					'_product_id'        => $product,
					'_variation_id'      => $offer[0] === $product ? 0 : $offer[0],
					'_qty'               => $number,
					'_tax_class'         => '',
					'_line_subtotal'     => fss_demo_price( $before ),
					'_line_subtotal_tax' => '0',
					'_line_total'        => fss_demo_price( $after ),
					'_line_tax'          => '0',
					'_line_tax_data'     => array( 'total' => array(), 'subtotal' => array() ),
				) + $offer[3],
				// The product's part in the statistics.
				'stats' => array(
					'order_id'              => $id,
					'product_id'            => $product,
					'variation_id'          => $offer[0] === $product ? 0 : $offer[0],
					'customer_id'           => $customer,
					'date_created'          => $local( $order['time'] ),
					'product_qty'           => $number,
					'product_net_revenue'   => $after,
					'product_gross_revenue' => round( $after + $shipping / $pieces * $number, 6 ),
					'coupon_amount'         => round( $before - $after, 2 ),
					'tax_amount'            => 0,
					'shipping_amount'       => round( $shipping / $pieces * $number, 6 ),
					'shipping_tax_amount'   => 0,
				),
			);
		}
		$courier                             = $free ? 'Free delivery' : ( $locker ? 'Parcel locker' : 'Courier' );
		$tables['items'][]                   = array( 'order_item_name' => $courier, 'order_item_type' => 'shipping', 'order_id' => $id );
		$details[ "$id shipping $courier" ] = array(
			'meta' => array( 'method_id' => $free ? 'free_shipping' : 'flat_rate', 'instance_id' => '0', 'cost' => fss_demo_price( $shipping ), 'total_tax' => '0', 'taxes' => array( 'total' => array() ) ),
		);
		if ( $coupon ) {
			list( $code, $discount ) = $coupon;
			$tables['items'][]              = array( 'order_item_name' => $code, 'order_item_type' => 'coupon', 'order_id' => $id );
			$details[ "$id coupon $code" ] = array(
				'meta' => array( 'discount_amount' => fss_demo_price( $discount ), 'discount_amount_tax' => '0', 'coupon_info' => wp_json_encode( 'welcome10' === $code ? array( $coupons[ $code ], $code, 'percent', 10 ) : array( $coupons[ $code ], $code, 'fixed_cart', 30 ) ) ),
			);
			if ( $coupons[ $code ] ) {
				$tables['coupon_stats'][] = array( 'order_id' => $id, 'coupon_id' => $coupons[ $code ], 'date_created' => $local( $order['time'] ), 'discount_amount' => $discount );
				add_post_meta( $coupons[ $code ], '_used_by', $users[ $login ] );
			}
		}

		$tables['notes'][] = array(
			'comment_post_ID'      => $id,
			'comment_author'       => 'WooCommerce',
			'comment_author_email' => 'woocommerce@noreply.com',
			'comment_author_url'   => '',
			'comment_author_IP'    => '',
			'comment_date'         => $local( $order['time'] ),
			'comment_date_gmt'     => $gmt( $order['time'] ),
			'comment_content'      => 'Demo order: made up to show the shop with.',
			'comment_karma'        => 0,
			'comment_approved'     => '1',
			'comment_agent'        => 'WooCommerce',
			'comment_type'         => 'order_note',
			'comment_parent'       => 0,
			'user_id'              => 0,
		);
		$tables['stats'][] = array(
			'order_id'           => $id,
			'parent_id'          => 0,
			'date_created'       => $local( $order['time'] ),
			'date_created_gmt'   => $gmt( $order['time'] ),
			'date_paid'          => $local( $paid ),
			'date_completed'     => $local( $done ),
			'num_items_sold'     => $pieces,
			'total_sales'        => $total,
			'tax_total'          => 0,
			'shipping_total'     => $shipping,
			'net_total'          => $goods,
			'returning_customer' => $order['first'] ? 0 : 1,
			'status'             => $status,
			'customer_id'        => $customer,
		);
	}

	fss_demo_insert( "{$prefix}wc_orders", $tables['orders'] );
	fss_demo_insert( "{$prefix}wc_order_addresses", $tables['addresses'] );
	fss_demo_insert( "{$prefix}wc_order_operational_data", $tables['operational'] );
	fss_demo_insert_meta( "{$prefix}wc_orders_meta", 'order_id', $meta );
	fss_demo_insert( $wpdb->comments, $tables['notes'] );
	fss_demo_insert( "{$prefix}wc_order_stats", $tables['stats'] );
	fss_demo_insert( "{$prefix}wc_order_coupon_lookup", $tables['coupon_stats'] );

	fss_demo_insert( "{$prefix}woocommerce_order_items", $tables['items'] );
	$item_meta = array();
	$stats     = array();
	foreach ( fss_demo_rows( "SELECT order_item_id, order_id, order_item_type, order_item_name FROM {$prefix}woocommerce_order_items WHERE order_id IN (" . fss_demo_list( array_values( $ids ) ) . ')' ) as $row ) {
		$detail                            = $details[ "$row->order_id $row->order_item_type $row->order_item_name" ];
		$item_meta[ $row->order_item_id ] = $detail['meta'];
		if ( isset( $detail['stats'] ) ) {
			$stats[] = array( 'order_item_id' => (int) $row->order_item_id ) + $detail['stats'];
		}
	}
	fss_demo_insert_meta( "{$prefix}woocommerce_order_itemmeta", 'order_item_id', $item_meta );
	fss_demo_insert( "{$prefix}wc_order_product_lookup", $stats );

	$cases = '';
	foreach ( $active as $customer => $time ) {
		$cases .= " WHEN $customer THEN '" . $gmt( $time ) . "'";
	}
	fss_demo_query( "UPDATE {$prefix}wc_customer_lookup SET date_last_active = CASE customer_id$cases END WHERE customer_id IN (" . fss_demo_list( array_keys( $active ) ) . ')' );
}

/** Some orders come back. There are few of them, so WooCommerce does this itself. */
function fss_demo_fill_refunds( int $position, array $state ): ?array {
	global $wpdb;

	if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
		return null;
	}

	$orders = fss_demo_column(
		"SELECT o.id FROM {$wpdb->prefix}wc_orders o
		JOIN {$wpdb->prefix}wc_orders_meta m ON m.order_id = o.id AND m.meta_key = '" . FSS_DEMO_MARK . "'
		JOIN $wpdb->posts p ON p.ID = o.id AND p.post_name LIKE 'demo-order-%77'
		LEFT JOIN {$wpdb->prefix}wc_orders refund ON refund.parent_order_id = o.id
		WHERE o.status = 'wc-completed' AND refund.id IS NULL AND o.date_created_gmt < '" . gmdate( 'Y-m-d H:i:s', $state['now'] - 14 * DAY_IN_SECONDS ) . "' ORDER BY o.id"
	);
	foreach ( array_slice( $orders, 0, 4 ) as $id ) {
		$order = wc_get_order( $id );
		$items = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$items[ $item_id ] = array( 'qty' => $item->get_quantity(), 'refund_total' => $item->get_total() );
			if ( 0 === $id % 3 ) {
				// Only one of the things was sent back.
				break;
			}
		}
		$refund = wc_create_refund(
			array(
				'order_id'     => $id,
				'amount'       => round( array_sum( array_column( $items, 'refund_total' ) ), 2 ),
				'reason'       => fss_demo_pick( "reason $id", array( 'Wrong size', 'Damaged on the way', 'Changed their mind', 'Arrived too late' ) ),
				'line_items'   => $items,
				'date_created' => $order->get_date_created()->getTimestamp() + 9 * DAY_IN_SECONDS,
			)
		);
		if ( is_wp_error( $refund ) ) {
			throw new RuntimeException( $refund->get_error_message() );
		}
		OrdersScheduler::import( $id );
	}

	$position += 4;

	return count( $orders ) > 4 ? array( 'position' => $position, 'total' => $position + count( $orders ) - 4 ) : null;
}

/** Counts and caches that are normally kept up to date with every single change. */
function fss_demo_fill_finish( int $position, array $state ): ?array {
	global $wpdb;

	foreach ( array( 'welcome10', 'tightlines' ) as $code ) {
		$coupon = wc_get_coupon_id_by_code( $code );
		if ( $coupon ) {
			update_post_meta( $coupon, 'usage_count', count( get_post_meta( $coupon, '_used_by' ) ) );
		}
	}
	fss_demo_recount();

	$counts = array(
		'products' => "SELECT COUNT(*) FROM $wpdb->posts p JOIN $wpdb->postmeta m ON m.post_id = p.ID AND m.meta_key = '" . FSS_DEMO_MARK . "' WHERE p.post_type = 'product'",
		'variants' => "SELECT COUNT(*) FROM $wpdb->posts p JOIN $wpdb->postmeta m ON m.post_id = p.ID AND m.meta_key = '" . FSS_DEMO_MARK . "' WHERE p.post_type = 'product_variation'",
		'reviews'  => "SELECT COUNT(*) FROM $wpdb->comments WHERE comment_agent = 'demo-shop'",
		'articles' => "SELECT COUNT(*) FROM $wpdb->posts p JOIN $wpdb->postmeta m ON m.post_id = p.ID AND m.meta_key = '" . FSS_DEMO_MARK . "' WHERE p.post_type IN ('post','page')",
		'customers' => "SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = '" . FSS_DEMO_MARK . "'",
		'orders'   => "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key = '" . FSS_DEMO_MARK . "'",
	);
	$state           = fss_demo_state();
	$state['counts'] = array_map( fn( $sql ) => (int) $wpdb->get_var( $sql ), $counts ); // phpcs:ignore WordPress.DB.PreparedSQL
	fss_demo_save_state( $state );

	return null;
}

/** How many published posts each term has, and everything WooCommerce remembers for a while. */
function fss_demo_recount(): void {
	global $wpdb;

	$taxonomies = array_merge( array( 'product_type', 'product_visibility', 'product_cat', 'product_tag', 'category', 'post_tag' ), wc_get_attribute_taxonomy_names() );
	$counts     = array();
	foreach ( fss_demo_rows( "SELECT tt.term_taxonomy_id AS id, tt.count AS old_count, COUNT(p.ID) AS new_count FROM $wpdb->term_taxonomy tt LEFT JOIN $wpdb->term_relationships r ON r.term_taxonomy_id = tt.term_taxonomy_id LEFT JOIN $wpdb->posts p ON p.ID = r.object_id AND p.post_status = 'publish' AND p.post_type IN ('product','product_variation','post') WHERE tt.taxonomy IN (" . fss_demo_list( $taxonomies ) . ') GROUP BY tt.term_taxonomy_id, tt.count' ) as $row ) {
		if ( (int) $row->old_count !== (int) $row->new_count ) {
			$counts[ (int) $row->new_count ][] = (int) $row->id;
		}
	}
	foreach ( $counts as $count => $ids ) {
		fss_demo_query( "UPDATE $wpdb->term_taxonomy SET count = $count WHERE term_taxonomy_id IN (" . fss_demo_list( $ids ) . ')' );
	}
	foreach ( $taxonomies as $taxonomy ) {
		delete_option( "{$taxonomy}_children" );
	}
	wp_cache_flush();
	wc_recount_all_terms( false );

	foreach ( array( 'wc_products_onsale', 'wc_featured_products', 'wc_count_comments', 'wc_term_counts', 'wc_attribute_taxonomies' ) as $transient ) {
		delete_transient( $transient );
	}
	fss_demo_query( "DELETE FROM $wpdb->options WHERE option_name LIKE '\_transient\_cfc\_rest\_%' OR option_name LIKE '\_transient\_timeout\_cfc\_rest\_%'" );
	foreach ( array( 'product', 'product_query', 'orders', 'shipping' ) as $group ) {
		WC_Cache_Helper::get_transient_version( $group, true );
	}
	( new Automattic\WooCommerce\Caches\OrderCountCache() )->flush();
	Automattic\WooCommerce\Admin\API\Reports\Cache::invalidate();
	wp_cache_flush();
}

/** Gives the account to show the shop with a new password. It is only ever shown now. */
function fss_demo_customer_password(): array {
	$user = get_user_by( 'login', FSS_DEMO_CUSTOMER );
	if ( ! $user || ! get_user_meta( $user->ID, FSS_DEMO_MARK, true ) ) {
		throw new RuntimeException( 'Fill the shop first.' );
	}

	$password = wp_generate_password( 16, false );
	wp_set_password( $password, $user->ID );

	return array( 'login' => $user->user_email, 'password' => $password );
}
