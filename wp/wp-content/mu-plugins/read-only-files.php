<?php
/**
 * Plugin Name: Read-only files
 * Description: Nothing can be written into a deployed WordPress. Uploads, logs and exports go to the temporary folder of the function, and are gone when the function stops.
 */

defined( 'ABSPATH' ) || exit;

// Early, because plugins add folders of their own to this one.
add_filter(
	'upload_dir',
	function ( $uploads ) {
		$uploads['basedir'] = get_temp_dir() . 'uploads';
		$uploads['path']    = $uploads['basedir'] . $uploads['subdir'];
		return $uploads;
	},
	1
);

// Two pages of wp-admin would ask for files that WordPress can write to:
// Site Health for its updates, which are switched off, and Permalinks for the
// rules of an Apache server, which there is none of.
add_filter(
	'site_status_tests',
	function ( $tests ) {
		unset( $tests['direct']['update_temp_backup_writable'] );
		return $tests;
	}
);
add_filter( 'mod_rewrite_rules', '__return_empty_string' );
