<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\LocalFonts
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perffonts_like  = '%' . $wpdb->esc_like( 'perffonts' ) . '%';
$perffonts_found = array();
$perffonts_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perffonts_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perffonts_found[] = $where . ':' . $name;
	}
};

$perffonts_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perffonts_sites as $perffonts_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perffonts_site );
	}
	$perffonts_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perffonts_like ) );
	$perffonts_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perffonts_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perffonts_hooks ) {
		foreach ( array_keys( (array) $perffonts_hooks ) as $perffonts_hook ) {
			if ( false !== strpos( (string) $perffonts_hook, 'perffonts' ) ) {
				$perffonts_found[] = 'cron:' . $perffonts_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perffonts_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perffonts' ) . '%' ) );
	$perffonts_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perffonts_groups ) ) ) ) {
		$perffonts_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perffonts_groups} WHERE slug LIKE %s", $perffonts_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perffonts_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perffonts_like ) );
}
$perffonts_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perffonts_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perffonts*' ) as $perffonts_path ) {
	$perffonts_found[] = 'uploads:' . basename( (string) $perffonts_path );
}

$perffonts_found = array_values( array_unique( $perffonts_found ) );
sort( $perffonts_found );
echo wp_json_encode( $perffonts_found );
