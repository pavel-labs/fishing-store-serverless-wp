<?php
/**
 * Plugin Name: Product search
 * Description: Finds products by every word of a search, in any order, also by category, tag, brand and other attributes.
 * Version: 1.0.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 *
 * On its own the Store API looks for the search as one piece of the name: "rod
 * kestrel" does not find the "Kestrel Spinning Rod", and "perch" finds nothing,
 * although many lures are made for perch.
 */

defined( 'ABSPATH' ) || exit;

/** More words do not make a search better, only slower. */
const FSS_SEARCH_WORDS = 6;

/** The words of a search. A plural also finds the singular: "rods" → "rod". */
function fss_search_words( string $search ): array {
	$words = preg_split( '/[\s,;]+/u', $search, -1, PREG_SPLIT_NO_EMPTY );
	$words = preg_replace( '/(?<=\pL{3})s$/iu', '', $words ? $words : array() );

	return array_slice( array_unique( $words ), 0, FSS_SEARCH_WORDS );
}

/** SQL: the word is somewhere in the text, also as a part of another one. */
function fss_search_part( string $column, string $word ): string {
	global $wpdb;

	return "$column LIKE " . $wpdb->prepare( '%s', '%' . $wpdb->esc_like( $word ) . '%' );
}

/** SQL: the text has the word itself, or its plural. */
function fss_search_whole( string $column, string $word ): string {
	return '( ' . fss_search_part( "CONCAT( ' ', $column, ' ' )", " $word " )
		. ' OR ' . fss_search_part( "CONCAT( ' ', $column, ' ' )", " {$word}s " ) . ' )';
}

/**
 * SQL: the product has a category, tag, brand or other attribute with the word,
 * or a category below one with it. `$match` is one of the two functions above.
 */
function fss_search_terms( callable $match, string $word ): string {
	global $wpdb;

	return "$wpdb->posts.ID IN (
		SELECT r.object_id FROM $wpdb->term_relationships r
		JOIN $wpdb->term_taxonomy x ON x.term_taxonomy_id = r.term_taxonomy_id
		JOIN $wpdb->terms t ON t.term_id = x.term_id
		LEFT JOIN $wpdb->terms above ON above.term_id = x.parent
		WHERE ( x.taxonomy IN ( 'product_cat', 'product_tag', 'product_brand' ) OR SUBSTR( x.taxonomy, 1, 3 ) = 'pa_' )
			AND ( {$match( 't.name', $word )} OR {$match( 'above.name', $word )} )
	)";
}

// "search" is what the Store API calls it; WordPress itself uses "s".
add_action(
	'pre_get_posts',
	function ( WP_Query $query ) {
		$search = $query->get( 'search' );
		if ( $search && is_string( $search ) && 'product' === $query->get( 'post_type' ) ) {
			$query->set( 'search', '' );
			$query->set( 'fss_search', fss_search_words( $search ) );
		}
	}
);

// After WooCommerce has added its own parts, the order among them.
add_filter(
	'posts_clauses',
	function ( array $clauses, WP_Query $query ) {
		global $wpdb;

		$words = $query->get( 'fss_search' );
		if ( ! $words ) {
			return $clauses;
		}

		$name    = "$wpdb->posts.post_title";
		$in_name = array();
		$whole   = array();
		foreach ( $words as $word ) {
			$in_name[] = fss_search_part( $name, $word );
			$whole[]   = '( ' . fss_search_whole( $name, $word ) . ' OR ' . fss_search_terms( 'fss_search_whole', $word ) . ' )';

			$clauses['where'] .= ' AND ( ' . fss_search_part( $name, $word )
				. ' OR ' . fss_search_part( "$wpdb->posts.post_excerpt", $word )
				. " OR $wpdb->posts.ID IN ( SELECT product_id FROM {$wpdb->prefix}wc_product_meta_lookup WHERE " . fss_search_part( 'sku', $word ) . ' )'
				. ' OR ' . fss_search_terms( 'fss_search_part', $word ) . ' )';
		}

		// "Pike" itself before "Pikewood", then what has the words in its name,
		// unless the shopper has chosen an order: by price, by date and so on.
		if ( 'popularity' === $query->get( 'orderby' ) ) {
			$clauses['orderby'] = '( ' . implode( ' + ', $whole ) . ' ) DESC, ( ' . implode( ' AND ', $in_name ) . " ) DESC, {$clauses['orderby']}";
		}

		return $clauses;
	},
	20,
	2
);
