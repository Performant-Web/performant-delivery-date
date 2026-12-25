<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\DeliveryDate
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfdd_like  = '%' . $wpdb->esc_like( 'perfdd' ) . '%';
$perfdd_found = array();
$perfdd_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfdd_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfdd_found[] = $where . ':' . $name;
	}
};

$perfdd_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfdd_sites as $perfdd_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfdd_site );
	}
	$perfdd_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfdd_like ) );
	$perfdd_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfdd_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfdd_hooks ) {
		foreach ( array_keys( (array) $perfdd_hooks ) as $perfdd_hook ) {
			if ( false !== strpos( (string) $perfdd_hook, 'perfdd' ) ) {
				$perfdd_found[] = 'cron:' . $perfdd_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfdd_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfdd' ) . '%' ) );
	$perfdd_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfdd_groups ) ) ) ) {
		$perfdd_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfdd_groups} WHERE slug LIKE %s", $perfdd_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfdd_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfdd_like ) );
}
$perfdd_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfdd_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfdd*' ) as $perfdd_path ) {
	$perfdd_found[] = 'uploads:' . basename( (string) $perfdd_path );
}

$perfdd_found = array_values( array_unique( $perfdd_found ) );
sort( $perfdd_found );
echo wp_json_encode( $perfdd_found );
