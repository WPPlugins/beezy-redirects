<?php
/**
 * Removes the plugin's data when the setting asks for it.
 *
 * @package BeezyRedirects
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_clear_scheduled_hook( 'beezy_redirects_cleanup' );
delete_transient( 'beezy_redirects_slugs' );

$beezy_redirects_settings = get_option( 'beezy_redirects_settings', array() );
if ( empty( $beezy_redirects_settings['delete'] ) ) {
	return; // Keep the rules: removing a redirect plugin should not break old links by accident.
}

global $wpdb;
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'beezy_redirects' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'beezy_redirects_404' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
foreach ( array( 'beezy_redirects_settings', 'beezy_redirects_index', 'beezy_redirects_db' ) as $beezy_redirects_option ) {
	delete_option( $beezy_redirects_option );
}
