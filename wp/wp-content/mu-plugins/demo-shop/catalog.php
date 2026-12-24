<?php
/** Pictures, attributes, departments, filters and products with everything that belongs to them. */

defined( 'ABSPATH' ) || exit;

/** A first look at the shop: without these plugins a part of the demo content has nowhere to go. */
function fss_demo_fill_start( int $position, array $state ): ?array {
	global $wpdb;

	if ( ! defined( 'PQ_TABLE' ) ) {
		fss_demo_note( 'The plugin "Product Questions" is not active, so products have no questions.' );
	}
	if ( ! defined( 'CFC_TABLE_FILTERS' ) ) {
		fss_demo_note( 'The plugin "Catalog Filter Config" is not active, so departments have no filters of their own.' );
	}

	if ( ! empty( $state['hide'] ) ) {
		$shown = fss_demo_column( "SELECT ID FROM $wpdb->posts WHERE post_type IN ('product','post') AND post_status = 'publish'" );
		if ( $shown ) {
			fss_demo_insert_meta( $wpdb->postmeta, 'post_id', array_fill_keys( $shown, array( '_demo_shop_hidden' => '1' ) ) );
			fss_demo_query( "UPDATE $wpdb->posts SET post_status = 'draft' WHERE ID IN (" . fss_demo_list( $shown ) . ')' );
			fss_demo_note( sprintf( '%d products and articles that were here before are drafts now.', count( $shown ) ) );
		}
	}

	return null;
}

// ─── Pictures ───────────────────────────────────────────────────────────────

/** The files are part of the repository (wp-content/uploads/demo); this makes them known to WordPress. */
function fss_demo_fill_pictures( int $position ): ?array {
	global $wpdb;

	$pictures = fss_demo_data( 'pictures' );
	$portion  = array_slice( $pictures, $position, 200, true );
	$date     = fss_demo_date( 300, 'pictures' );
	$uploads  = wp_get_upload_dir()['baseurl'];
	$posts    = array();
	foreach ( $portion as $name => list( , , , $alt ) ) {
		$posts[ "demo-$name" ] = array(
			'title'  => $alt,
			'date'   => $date,
			'status' => 'inherit',
			'mime'   => 'image/webp',
			'guid'   => "$uploads/demo/$name.webp",
		);
	}

	$meta = array();
	foreach ( fss_demo_insert_posts( 'attachment', $posts ) as $slug => $id ) {
		$name = substr( $slug, 5 );
		list( $width, $height, $bytes, $alt ) = $pictures[ $name ];
		$meta[ $id ] = array(
			'_wp_attached_file'        => "demo/$name.webp",
			'_wp_attachment_metadata'  => array(
				'width'      => $width,
				'height'     => $height,
				'file'       => "demo/$name.webp",
				'filesize'   => $bytes,
				'sizes'      => array(),
				'image_meta' => array(),
			),
			'_wp_attachment_image_alt' => $alt,
			FSS_DEMO_MARK              => '1',
		);
	}
	fss_demo_insert_meta( $wpdb->postmeta, 'post_id', $meta );

	$position += count( $portion );

	return $position < count( $pictures ) ? array( 'position' => $position, 'total' => count( $pictures ) ) : null;
}

/** Name of a picture => id of its attachment. */
function fss_demo_picture_ids(): array {
	global $wpdb;
	static $ids = null;

	if ( null === $ids ) {
		$ids = array();
		foreach ( fss_demo_pairs( "SELECT meta_value, post_id FROM $wpdb->postmeta WHERE meta_key = '_wp_attached_file' AND meta_value LIKE 'demo/%'" ) as $file => $id ) {
			$ids[ basename( $file, '.webp' ) ] = (int) $id;
		}
	}

	return $ids;
}

// ─── Attributes ─────────────────────────────────────────────────────────────

/** "Reel size" => "pa_reel-size", for attributes that customers filter by or choose from. */
function fss_demo_taxonomies(): array {
	static $taxonomies = null;

	if ( null === $taxonomies ) {
		$taxonomies = array();
		foreach ( array_keys( fss_demo_data( 'shop' )['attributes'] ) as $label ) {
			$taxonomies[ $label ] = wc_attribute_taxonomy_name( sanitize_title( $label ) );
		}
	}

	return $taxonomies;
}

function fss_demo_fill_attributes( int $position ): ?array {
	$attributes = fss_demo_data( 'shop' )['attributes'];
	$labels     = array_keys( $attributes );

	foreach ( array_slice( $labels, $position, 6 ) as $label ) {
		$taxonomy = fss_demo_taxonomies()[ $label ];
		if ( ! wc_attribute_taxonomy_id_by_name( $taxonomy ) ) {
			$id = wc_create_attribute( array( 'name' => $label, 'slug' => $taxonomy, 'order_by' => 'menu_order' ) );
			if ( is_wp_error( $id ) ) {
				throw new RuntimeException( "$label: " . $id->get_error_message() );
			}
			fss_demo_remember( 'attributes', $id );
		}
		fss_demo_terms( $taxonomy, array_fill_keys( array_map( 'strval', $attributes[ $label ] ), array() ) );
	}

	$position += 6;

	return $position < count( $labels ) ? array( 'position' => $position, 'total' => count( $labels ) ) : null;
}

/** Terms of all attributes: taxonomy => ( name in lower case => ( id, tt, slug ) ). */
function fss_demo_attribute_terms(): array {
	global $wpdb;
	static $terms = null;

	if ( null === $terms ) {
		$terms = array();
		foreach ( fss_demo_rows( "SELECT tt.taxonomy, t.term_id, tt.term_taxonomy_id, t.slug, t.name FROM $wpdb->terms t JOIN $wpdb->term_taxonomy tt ON tt.term_id = t.term_id WHERE tt.taxonomy IN (" . fss_demo_list( array_values( fss_demo_taxonomies() ) ) . ')' ) as $row ) {
			$terms[ $row->taxonomy ][ mb_strtolower( wp_specialchars_decode( $row->name ) ) ] = array(
				'id'   => (int) $row->term_id,
				'tt'   => (int) $row->term_taxonomy_id,
				'slug' => $row->slug,
			);
		}
	}

	return $terms;
}

// ─── Departments ────────────────────────────────────────────────────────────

function fss_demo_fill_categories(): ?array {
	$pictures = fss_demo_picture_ids();
	$shop     = fss_demo_data( 'shop' );

	$term  = fn( array $category, int $order, int $parent = 0 ) => array(
		'slug'   => $category['slug'],
		'order'  => $order,
		'parent' => $parent,
		'about'  => $category['about'] ?? '',
		'meta'   => array(
			'display_type' => '',
			'thumbnail_id' => $pictures[ $category['image'] ],
		),
	);
	$roots = array();
	foreach ( $shop['categories'] as $order => $category ) {
		$roots[ $category['name'] ] = $term( $category, $order );
	}
	$ids = fss_demo_terms( 'product_cat', $roots );

	$children = array();
	foreach ( $shop['categories'] as $category ) {
		foreach ( $category['children'] as $order => $child ) {
			$children[ $child['name'] ] = $term( $child, $order, $ids[ $category['name'] ]['id'] );
		}
	}
	$ids += fss_demo_terms( 'product_cat', $children );
	// A department that was here before gets a picture only if it has none.
	foreach ( $roots + $children as $name => $category ) {
		add_term_meta( $ids[ $name ]['id'], 'thumbnail_id', $category['meta']['thumbnail_id'], true );
	}
	Automattic\WooCommerce\Internal\Admin\CategoryLookup::instance()->regenerate();

	$tags = array();
	foreach ( fss_demo_data( 'products' ) as $product ) {
		$tags += array_fill_keys( $product['tags'], array() );
	}
	fss_demo_terms( 'product_tag', $tags );

	if ( defined( 'CFC_TABLE_FILTERS' ) ) {
		foreach ( $shop['categories'] as $category ) {
			fss_demo_fill_filters( $ids[ $category['name'] ]['id'], $category['filters'] );
		}
	}

	return null;
}

/** The filters of a department; its subcategories inherit them. Filters somebody has set up stay. */
function fss_demo_fill_filters( int $category_id, array $attributes ): void {
	global $wpdb;

	if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . CFC_TABLE_FILTERS . ' WHERE category_id = %d', $category_id ) ) ) {
		return;
	}

	$filters = array(
		array( 'Price', 'price', 'range' ),
		array( 'In stock', 'instock', 'toggle' ),
		array( 'On sale', 'on_sale', 'toggle' ),
	);
	foreach ( array_merge( array( 'Brand' ), $attributes ) as $label ) {
		$filters[] = array( $label, fss_demo_taxonomies()[ $label ], 'checkbox' );
	}

	$rows = array();
	foreach ( $filters as $order => list( $label, $slug, $type ) ) {
		$rows[] = array(
			'display_name' => $label,
			'attr_slug'    => $slug,
			'type'         => $type,
			'range_min'    => 0,
			'range_max'    => 0,
			'order'        => $order + 1,
			'enabled'      => true,
			'min_products' => 0,
		);
	}
	fss_demo_insert( CFC_TABLE_FILTERS, array( array( 'category_id' => $category_id, 'filters' => wp_json_encode( $rows ), 'updated_at' => current_time( 'mysql' ) ) ) );
	fss_demo_remember( 'filters', $category_id );
}

/** Slug => ( id, tt ) for product departments. */
function fss_demo_category_ids(): array {
	global $wpdb;
	static $ids = null;

	if ( null === $ids ) {
		$ids = array();
		foreach ( fss_demo_rows( "SELECT t.slug, t.term_id, tt.term_taxonomy_id FROM $wpdb->terms t JOIN $wpdb->term_taxonomy tt ON tt.term_id = t.term_id WHERE tt.taxonomy = 'product_cat'" ) as $row ) {
			$ids[ $row->slug ] = array( 'id' => (int) $row->term_id, 'tt' => (int) $row->term_taxonomy_id );
		}
	}

	return $ids;
}

/** Term taxonomy ids of a taxonomy, by the name (or slug) of the term. */
function fss_demo_term_tts( string $taxonomy, string $column = 'name' ): array {
	global $wpdb;
	static $tts = array();

	return $tts[ $taxonomy ] ??= array_map(
		'intval',
		fss_demo_pairs( $wpdb->prepare( "SELECT t.$column, tt.term_taxonomy_id FROM $wpdb->terms t JOIN $wpdb->term_taxonomy tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s", $taxonomy ) ) // phpcs:ignore WordPress.DB.PreparedSQL
	);
}

// ─── Products ───────────────────────────────────────────────────────────────

function fss_demo_fill_products( int $position ): ?array {
	$products = fss_demo_data( 'products' );
	fss_demo_insert_products( array_slice( $products, $position, 25 ) );
	$position += 25;

	return $position < count( $products ) ? array( 'position' => $position, 'total' => count( $products ) ) : null;
}

/** "13.9", as WooCommerce writes prices. */
function fss_demo_price( float $price ): string {
	return rtrim( rtrim( number_format( $price, 2, '.', '' ), '0' ), '.' );
}

/** What every product and variant has. */
function fss_demo_product_meta( array $values ): array {
	return $values + array(
		'total_sales'        => '0',
		'_tax_status'        => 'taxable',
		'_tax_class'         => '',
		'_manage_stock'      => 'no',
		'_backorders'        => 'no',
		'_sold_individually' => 'no',
		'_virtual'           => 'no',
		'_downloadable'      => 'no',
		'_download_limit'    => '-1',
		'_download_expiry'   => '-1',
		'_stock'             => null,
		'_stock_status'      => 'instock',
		'_wc_average_rating' => '0',
		'_wc_review_count'   => '0',
		'_product_version'   => WC_VERSION,
		FSS_DEMO_MARK        => '1',
	);
}

/** Price and stock of a variant, or of a product without variants. */
function fss_demo_offer_meta( float $price, float $sale, int $stock ): array {
	return array( '_regular_price' => fss_demo_price( $price ) )
		+ ( $sale ? array( '_sale_price' => fss_demo_price( $sale ) ) : array() )
		+ array(
			'_price'        => fss_demo_price( $sale ? $sale : $price ),
			'_manage_stock' => 'yes',
			'_stock'        => (string) $stock,
			'_stock_status' => $stock > 0 ? 'instock' : 'outofstock',
		);
}

/** The row WooCommerce sorts and filters by. */
function fss_demo_lookup_row( int $id, array $meta, array $prices ): array {
	return array(
		'product_id'     => $id,
		'sku'            => $meta['_sku'],
		'min_price'      => min( $prices ),
		'max_price'      => max( $prices ),
		'onsale'         => isset( $meta['_sale_price'] ) ? 1 : 0,
		'stock_quantity' => 'yes' === $meta['_manage_stock'] ? (int) $meta['_stock'] : null,
		'stock_status'   => $meta['_stock_status'],
		'rating_count'   => (int) $meta['_wc_review_count'],
		'average_rating' => (float) $meta['_wc_average_rating'],
		'total_sales'    => (int) $meta['total_sales'],
		'tax_status'     => $meta['_tax_status'],
		'tax_class'      => $meta['_tax_class'],
	);
}

function fss_demo_insert_products( array $products ): void {
	global $wpdb;

	$pictures   = fss_demo_picture_ids();
	$categories = fss_demo_category_ids();
	$taxonomies = fss_demo_taxonomies();
	$terms      = fss_demo_attribute_terms();
	$tags       = fss_demo_term_tts( 'product_tag' );
	$types      = fss_demo_term_tts( 'product_type', 'slug' );
	$visibility = fss_demo_term_tts( 'product_visibility', 'slug' );

	$posts = array();
	foreach ( $products as $product ) {
		$posts[ $product['slug'] ] = array(
			'title'         => $product['name'],
			'content'       => $product['html'],
			'excerpt'       => $product['short'],
			'date'          => fss_demo_date( $product['days'], $product['slug'] ),
			'comments'      => 'open',
			'comment_count' => count( $product['reviews'] ),
		);
	}
	$ids = fss_demo_insert_posts( 'product', $posts );

	$variants  = array();
	$meta      = array();
	$prices_of = array();
	$relations = array();
	$lookup    = array();
	$choices   = array();
	$reviews   = array();
	$questions = array();

	foreach ( $products as $product ) {
		$id      = $ids[ $product['slug'] ];
		$options = array_keys( $product['options'] );
		$offers  = array_map( fn( $variant ) => fss_demo_offer_meta( $variant[1], $variant[2], $variant[3] ), $product['variants'] );
		$prices  = array_map( fn( $offer ) => (float) $offer['_price'], $offers );
		$stocked = in_array( 'instock', array_column( $offers, '_stock_status' ), true );

		// Specifications: what can be filtered by is a term, the rest is text.
		$attributes = array();
		$product_tt = array( $types[ $options ? 'variable' : 'simple' ], $categories[ $product['cat'] ]['tt'] );
		foreach ( array( 'Brand' => $product['brand'] ) + $product['options'] + $product['spec'] as $label => $value ) {
			$taxonomy = $taxonomies[ $label ] ?? null;
			if ( $taxonomy ) {
				foreach ( (array) $value as $name ) {
					$term         = $terms[ $taxonomy ][ mb_strtolower( $name ) ];
					$product_tt[] = $term['tt'];
					if ( ! in_array( $label, $options, true ) ) {
						$choices[] = array( $id, $id, $taxonomy, $term['id'], 0, $stocked ? 1 : 0 );
					}
				}
			}
			$attributes[ $taxonomy ?? sanitize_title( $label ) ] = array(
				'name'         => $taxonomy ?? $label,
				'value'        => $taxonomy ? '' : implode( ' | ', (array) $value ),
				'position'     => count( $attributes ),
				'is_visible'   => 1,
				'is_variation' => in_array( $label, $options, true ) ? 1 : 0,
				'is_taxonomy'  => $taxonomy ? 1 : 0,
			);
		}
		foreach ( $product['tags'] as $tag ) {
			$product_tt[] = $tags[ $tag ];
		}

		$stars = array_count_values( array_column( $product['reviews'], 0 ) );
		ksort( $stars );
		$average = $stars ? array_sum( array_column( $product['reviews'], 0 ) ) / count( $product['reviews'] ) : 0;
		if ( $average ) {
			$product_tt[] = $visibility[ 'rated-' . min( 5, (int) round( $average ) ) ];
		}
		if ( $product['featured'] ) {
			$product_tt[] = $visibility['featured'];
		}
		if ( ! $stocked ) {
			$product_tt[] = $visibility['outofstock'];
		}
		foreach ( array_unique( $product_tt ) as $tt ) {
			$relations[] = array( 'object_id' => $id, 'term_taxonomy_id' => $tt, 'term_order' => 0 );
		}

		$images      = array_map( fn( $name ) => $pictures[ $name ], $product['images'] );
		$meta[ $id ] = fss_demo_product_meta(
			array_filter(
				array(
					'_sku'                   => $product['sku'],
					'total_sales'            => (string) $product['sold'],
					'_product_attributes'    => $attributes,
					'_thumbnail_id'          => (string) $images[0],
					'_product_image_gallery' => implode( ',', array_slice( $images, 1 ) ),
					'_weight'                => isset( $product['size'][0] ) ? (string) $product['size'][0] : '',
					'_length'                => (string) ( $product['size'][1] ?? '' ),
					'_width'                 => (string) ( $product['size'][2] ?? '' ),
					'_height'                => (string) ( $product['size'][3] ?? '' ),
				),
				fn( $value ) => '' !== $value
			)
			+ ( $stars ? array(
				'_wc_average_rating' => number_format( $average, 2, '.', '' ),
				'_wc_review_count'   => (string) count( $product['reviews'] ),
				'_wc_rating_count'   => $stars,
			) : array() )
			+ ( $options ? array( '_stock_status' => $stocked ? 'instock' : 'outofstock' ) : $offers[0] )
		);
		$lookup[]    = fss_demo_lookup_row( $id, $meta[ $id ], $prices );

		if ( $options ) {
			// WooCommerce keeps every price of the variants on the product.
			$unique = array_unique( $prices );
			sort( $unique );
			foreach ( $unique as $price ) {
				$prices_of[] = array( 'post_id' => $id, 'meta_key' => '_price', 'meta_value' => fss_demo_price( $price ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			}

			// It names a variant after its values unless that gets long.
			$short = count( $options ) < 3 && ( 1 === count( $options ) || ! array_filter( $options, fn( $label ) => str_contains( $taxonomies[ $label ], '-' ) ) );
			foreach ( $product['variants'] as $n => $variant ) {
				// With an "&" in them, just as the terms themselves.
				$values  = array_map( '_wp_specialchars', $variant[0] );
				$summary = array_map( fn( $label, $value ) => "$label: $value", $options, $values );
				$variants[ $product['slug'] . '-' . ( $n + 1 ) ] = array(
					'product' => $product,
					'variant' => $variant,
					'offer'   => $offers[ $n ],
					'n'       => $n + 1,
					'post'    => array(
						'title'   => $product['name'] . ( $short ? ' - ' . implode( ', ', $values ) : '' ),
						'excerpt' => implode( ', ', $summary ),
						'parent'  => $id,
						'order'   => $n + 1,
						'date'    => $posts[ $product['slug'] ]['date'],
					),
				);
			}
		}

		foreach ( $product['reviews'] as $n => list( $rating, $author, $text, $days, $verified ) ) {
			$reviews[] = array( $id, $author, $text, fss_demo_date( $days, "review $n $id" ), $rating, $verified );
		}
		foreach ( $product['questions'] as $n => list( $author, $question, $answer, $days, $hours ) ) {
			$asked       = fss_demo_date( $days, "question $n $id" );
			$questions[] = array(
				'product_id'  => $id,
				'user_id'     => 0,
				'user_name'   => $author,
				'question'    => $question,
				'answer'      => $answer ? $answer : null,
				'status'      => $answer ? 'answered' : 'pending',
				'created_at'  => get_date_from_gmt( $asked ),
				'answered_at' => $answer ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', min( time(), strtotime( "$asked UTC" ) + $hours * HOUR_IN_SECONDS ) ) ) : null,
			);
		}
	}

	foreach ( fss_demo_insert_posts( 'product_variation', array_map( fn( $variant ) => $variant['post'], $variants ) ) as $slug => $id ) {
		$variant = $variants[ $slug ];
		$parent  = $variant['post']['parent'];
		$picture = $variant['variant'][4] ?? null;
		$chosen  = array();
		foreach ( array_keys( $variant['product']['options'] ) as $o => $label ) {
			$taxonomy                         = $taxonomies[ $label ];
			$term                             = $terms[ $taxonomy ][ mb_strtolower( $variant['variant'][0][ $o ] ) ];
			$chosen[ "attribute_$taxonomy" ] = $term['slug'];
			$choices[]                        = array( $id, $parent, $taxonomy, $term['id'], 1, 'instock' === $variant['offer']['_stock_status'] ? 1 : 0 );
		}
		$meta[ $id ] = fss_demo_product_meta(
			array(
				'_variation_description' => '',
				'_sku'                   => $variant['product']['sku'] . '-' . $variant['n'],
				'_tax_class'             => 'parent',
			)
			+ $variant['offer'] + $chosen + ( $picture ? array( '_thumbnail_id' => (string) $pictures[ $picture ] ) : array() )
		);
		$lookup[]    = fss_demo_lookup_row( $id, $meta[ $id ], array( (float) $variant['offer']['_price'] ) );
		if ( 'outofstock' === $variant['offer']['_stock_status'] ) {
			$relations[] = array( 'object_id' => $id, 'term_taxonomy_id' => $visibility['outofstock'], 'term_order' => 0 );
		}
	}

	fss_demo_insert_meta( $wpdb->postmeta, 'post_id', $meta );
	fss_demo_insert( $wpdb->postmeta, $prices_of );
	fss_demo_insert( $wpdb->term_relationships, $relations );
	fss_demo_insert( $wpdb->prefix . 'wc_product_meta_lookup', $lookup );
	fss_demo_insert(
		$wpdb->prefix . 'wc_product_attributes_lookup',
		array_map( fn( $row ) => array_combine( array( 'product_id', 'product_or_parent_id', 'taxonomy', 'term_id', 'is_variation_attribute', 'in_stock' ), $row ), $choices )
	);
	fss_demo_insert_reviews( $reviews );
	if ( defined( 'PQ_TABLE' ) ) {
		fss_demo_insert( PQ_TABLE, $questions );
	}
}

/** Reviews: product id, author, text, date, stars, bought here. */
function fss_demo_insert_reviews( array $reviews ): void {
	global $wpdb;

	$rows  = array();
	$found = array();
	foreach ( $reviews as list( $product_id, $author, $text, $date, $rating, $verified ) ) {
		// The moment tells the reviews of a product apart.
		while ( isset( $found[ "$product_id $date" ] ) ) {
			$date = gmdate( 'Y-m-d H:i:s', strtotime( "$date UTC" ) - 61 );
		}
		$found[ "$product_id $date" ] = array( 'rating' => $rating, 'verified' => $verified );
		$rows[]                       = array(
			'comment_post_ID'      => $product_id,
			'comment_author'       => $author,
			'comment_author_email' => sanitize_title( $author ) . '@example.com',
			'comment_author_url'   => '',
			'comment_author_IP'    => '',
			'comment_date'         => get_date_from_gmt( $date ),
			'comment_date_gmt'     => $date,
			'comment_content'      => $text,
			'comment_karma'        => 0,
			'comment_approved'     => '1',
			'comment_agent'        => 'demo-shop',
			'comment_type'         => 'review',
			'comment_parent'       => 0,
			'user_id'              => 0,
		);
	}
	if ( ! $rows ) {
		return;
	}
	fss_demo_insert( $wpdb->comments, $rows );

	$meta = array();
	foreach ( fss_demo_rows( "SELECT comment_ID, comment_post_ID, comment_date_gmt FROM $wpdb->comments WHERE comment_agent = 'demo-shop' AND comment_post_ID IN (" . fss_demo_list( array_unique( array_column( $rows, 'comment_post_ID' ) ) ) . ')' ) as $row ) {
		$meta[ $row->comment_ID ] = $found[ "$row->comment_post_ID $row->comment_date_gmt" ];
	}
	fss_demo_insert_meta( $wpdb->commentmeta, 'comment_id', $meta );
}
