<?php
/**
 * Writing many rows with few statements. The database is a network trip away,
 * and WooCommerce's own classes need over a hundred trips per product: that is
 * fine for one, but not for a whole shop. tests/demo-shop.php checks that the
 * rows are the ones those classes would have written.
 */

defined( 'ABSPATH' ) || exit;

/** Marks everything the demo shop has created, on posts, terms, users and orders. */
const FSS_DEMO_MARK = '_demo_shop';

/** A PHP value as SQL. */
function fss_demo_literal( $value ): string {
	global $wpdb;

	if ( null === $value ) {
		return 'NULL';
	}
	if ( is_bool( $value ) ) {
		return $value ? '1' : '0';
	}

	return is_int( $value ) || is_float( $value ) ? (string) $value : "'" . $wpdb->_real_escape( (string) $value ) . "'";
}

/** A list for IN (…). Never empty, so that the statement stays valid. */
function fss_demo_list( array $values ): string {
	return $values ? implode( ',', array_map( 'fss_demo_literal', $values ) ) : 'NULL';
}

function fss_demo_query( string $sql ): int {
	global $wpdb;

	$result = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
	if ( false === $result ) {
		throw new RuntimeException( 'The database refused a statement: ' . $wpdb->last_error );
	}

	return (int) $result;
}

/** Inserts rows that all have the same columns. */
function fss_demo_insert( string $table, array $rows ): void {
	foreach ( array_chunk( $rows, 250 ) as $chunk ) {
		$values = array();
		foreach ( $chunk as $row ) {
			$values[] = '(' . implode( ',', array_map( 'fss_demo_literal', $row ) ) . ')';
		}
		fss_demo_query( "INSERT INTO `$table` (`" . implode( '`,`', array_keys( $chunk[0] ) ) . '`) VALUES ' . implode( ',', $values ) );
	}
}

/** Rows as objects. An error is not the same as no rows. */
function fss_demo_rows( string $sql ): array {
	global $wpdb;

	$rows = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
	if ( $wpdb->last_error ) {
		throw new RuntimeException( 'The database refused a query: ' . $wpdb->last_error );
	}

	return $rows;
}

/** The first column. */
function fss_demo_column( string $sql ): array {
	return array_map( fn( $row ) => current( (array) $row ), fss_demo_rows( $sql ) );
}

/** The first two columns as key => value. */
function fss_demo_pairs( string $sql ): array {
	$pairs = array();
	foreach ( fss_demo_rows( $sql ) as $row ) {
		list( $key, $value ) = array_values( (array) $row );
		$pairs[ $key ]       = $value;
	}

	return $pairs;
}

/** Inserts meta rows from id => ( key => value ). */
function fss_demo_insert_meta( string $table, string $id_column, array $meta ): void {
	$rows = array();
	foreach ( $meta as $id => $values ) {
		foreach ( $values as $key => $value ) {
			$rows[] = array(
				$id_column   => $id,
				'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => is_array( $value ) ? serialize( $value ) : ( null === $value ? null : (string) $value ), // phpcs:ignore
			);
		}
	}
	fss_demo_insert( $table, $rows );
}

/**
 * Inserts posts of one type and returns their ids, by the slug asked for. A slug
 * that is taken gets a number, as in WordPress.
 */
function fss_demo_insert_posts( string $type, array $posts ): array {
	global $wpdb;

	if ( ! $posts ) {
		return array();
	}

	$slugs = array_map( 'strval', array_keys( $posts ) );
	$taken = array_flip(
		fss_demo_column(
			"SELECT post_name FROM $wpdb->posts WHERE post_type = " . fss_demo_literal( $type ) . ' AND post_name IN (' . fss_demo_list( $slugs ) . ')'
		)
	);

	$rows  = array();
	$names = array();
	foreach ( $posts as $slug => $post ) {
		$name = (string) $slug;
		for ( $n = 2; isset( $taken[ $name ] ); $n++ ) {
			$name = "$slug-$n";
		}
		$taken[ $name ] = true;
		$names[ $name ] = $slug;

		$gmt    = $post['date'];
		$local  = get_date_from_gmt( $gmt );
		$rows[] = array(
			'post_author'           => $post['author'] ?? get_current_user_id(),
			'post_date'             => $local,
			'post_date_gmt'         => $gmt,
			'post_content'          => $post['content'] ?? '',
			'post_title'            => $post['title'] ?? '',
			'post_excerpt'          => $post['excerpt'] ?? '',
			'post_status'           => $post['status'] ?? 'publish',
			'comment_status'        => $post['comments'] ?? 'closed',
			'ping_status'           => 'closed',
			'post_password'         => '',
			'post_name'             => $name,
			'to_ping'               => '',
			'pinged'                => '',
			'post_modified'         => $local,
			'post_modified_gmt'     => $gmt,
			'post_content_filtered' => '',
			'post_parent'           => $post['parent'] ?? 0,
			'guid'                  => $post['guid'] ?? home_url( "/?post_type=$type&name=$name" ),
			'menu_order'            => $post['order'] ?? 0,
			'post_type'             => $type,
			'post_mime_type'        => $post['mime'] ?? '',
			'comment_count'         => $post['comment_count'] ?? 0,
		);
	}
	fss_demo_insert( $wpdb->posts, $rows );

	$ids = array();
	foreach ( fss_demo_pairs( "SELECT post_name, ID FROM $wpdb->posts WHERE post_type = " . fss_demo_literal( $type ) . ' AND post_name IN (' . fss_demo_list( array_map( 'strval', array_keys( $names ) ) ) . ')' ) as $name => $id ) {
		$ids[ $names[ $name ] ] = (int) $id;
	}

	return $ids;
}

/** What an address may contain, also from names such as "№2, 5 g" and "Ø 0.12 mm". */
function fss_demo_slug( string $name ): string {
	return sanitize_title( strtr( $name, array( '№' => 'no', '–' => '-', '×' => 'x', '°' => '', '/' => '-', '+' => ' plus ' ) ) );
}

/**
 * Terms of one taxonomy by name. Missing ones are created, in the order given.
 *
 * @param array $terms name => array( slug, parent, about, meta ), all optional.
 * @return array name => array( 'id' => term id, 'tt' => term taxonomy id, 'slug' => slug )
 */
function fss_demo_terms( string $taxonomy, array $terms ): array {
	global $wpdb;

	$known = function () use ( $taxonomy, $wpdb ): array {
		$found = array();
		foreach ( fss_demo_rows( $wpdb->prepare( "SELECT t.term_id, tt.term_taxonomy_id, t.slug, t.name, tt.parent FROM $wpdb->terms t JOIN $wpdb->term_taxonomy tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s", $taxonomy ) ) as $row ) {
			$found[ $row->slug ] = array(
				'id'   => (int) $row->term_id,
				'tt'   => (int) $row->term_taxonomy_id,
				'slug' => $row->slug,
				'name' => wp_specialchars_decode( $row->name ),
			);
		}
		return $found;
	};

	$existing = $known();
	$by_name  = array();
	foreach ( $existing as $term ) {
		$by_name[ mb_strtolower( $term['name'] ) ] = $term['slug'];
	}

	$slugs = array();
	$new   = array();
	$order = 0;
	foreach ( $terms as $name => $term ) {
		$name = (string) $name;
		$slug = $term['slug'] ?? $by_name[ mb_strtolower( $name ) ] ?? null;
		if ( null === $slug ) {
			$base = fss_demo_slug( $name );
			$slug = $base;
			for ( $n = 2; isset( $existing[ $slug ] ) || isset( $new[ $slug ] ); $n++ ) {
				$slug = "$base-$n";
			}
		}
		$slugs[ $name ] = $slug;
		if ( ! isset( $existing[ $slug ] ) ) {
			$new[ $slug ] = $term + array( 'name' => $name, 'order' => $order );
		}
		$order++;
	}

	if ( $new ) {
		fss_demo_insert(
			$wpdb->terms,
			array_map(
				fn( $slug, $term ) => array( 'name' => _wp_specialchars( $term['name'] ), 'slug' => $slug, 'term_group' => 0 ),
				array_keys( $new ),
				$new
			)
		);
		// Another taxonomy may have a term with the same slug: ours have no taxonomy yet.
		$ids = fss_demo_pairs( "SELECT t.slug, t.term_id FROM $wpdb->terms t LEFT JOIN $wpdb->term_taxonomy tt ON tt.term_id = t.term_id WHERE tt.term_id IS NULL AND t.slug IN (" . fss_demo_list( array_map( 'strval', array_keys( $new ) ) ) . ')' );

		$rows = array();
		$meta = array();
		foreach ( $new as $slug => $term ) {
			$rows[] = array(
				'term_id'     => (int) $ids[ $slug ],
				'taxonomy'    => $taxonomy,
				'description' => $term['about'] ?? '',
				'parent'      => $term['parent'] ?? 0,
				'count'       => 0,
			);
			$meta[ $ids[ $slug ] ] = array( 'order' => $term['order'] ) + ( $term['meta'] ?? array() ) + array( FSS_DEMO_MARK => '1' );
		}
		fss_demo_insert( $wpdb->term_taxonomy, $rows );
		fss_demo_insert_meta( $wpdb->termmeta, 'term_id', $meta );
		clean_taxonomy_cache( $taxonomy );
		$existing = $known();
	}

	return array_map( fn( $slug ) => $existing[ $slug ], $slugs );
}

// ─── Made-up, but always the same ───────────────────────────────────────────

/** A number from 0 to $below - 1 that depends on nothing but the key. */
function fss_demo_number( string $key, int $below ): int {
	return $below > 0 ? hexdec( substr( md5( $key ), 0, 12 ) ) % $below : 0;
}

/** One of the values. */
function fss_demo_pick( string $key, array $values ) {
	return $values[ fss_demo_number( $key, count( $values ) ) ];
}

/** A moment some days ago, during the day, as WordPress stores it in GMT. */
function fss_demo_date( float $days, string $key ): string {
	$time = time() - (int) ( $days * DAY_IN_SECONDS );
	$day  = $time - $time % DAY_IN_SECONDS;
	// From seven in the morning until nine in the evening.
	$time = min( $day + 7 * HOUR_IN_SECONDS + fss_demo_number( "time $key", 14 * HOUR_IN_SECONDS ), time() - 60 );

	return gmdate( 'Y-m-d H:i:s', $time );
}
