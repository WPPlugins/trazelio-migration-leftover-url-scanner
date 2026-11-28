<?php
/**
 * Removes everything Trazelio stored. Fixes that were applied stay in place.
 *
 * @package Trazelio
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Deletes the data of the current site.
 */
function trazelio_uninstall_site() {
	global $wpdb;

	foreach ( array( 'trazelio_scan', 'trazelio_runs', 'trazelio_settings', 'trazelio_db_version' ) as $trazelio_option ) {
		delete_option( $trazelio_option );
	}

	$trazelio_table = $wpdb->prefix . 'trazelio_backups';
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $trazelio_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own table on uninstall.
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $trazelio_site_id ) {
		switch_to_blog( $trazelio_site_id );
		trazelio_uninstall_site();
		restore_current_blog();
	}
} else {
	trazelio_uninstall_site();
}
