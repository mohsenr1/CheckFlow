<?php
/**
 * Uninstall Checkflow.
 *
 * Only removes data when the store opted in (Settings → Data).
 *
 * @package Checkflow
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$checkflow_settings = get_option( 'checkflow_settings', array() );
if ( empty( $checkflow_settings['delete_data'] ) ) {
	return;
}

global $wpdb;

foreach ( array( 'events', 'visitors', 'variants', 'steps', 'funnels', 'recoveries' ) as $checkflow_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'checkflow_' . $checkflow_table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
}

delete_option( 'checkflow_settings' );
delete_option( 'checkflow_db_version' );
delete_option( 'checkflow_events_utc' );
delete_option( 'checkflow_stats_epoch' );
delete_option( 'checkflow_rewrites_version' );
delete_option( 'checkflow_segments_migrated' );
delete_option( 'checkflow_failed_branch_emails' );
delete_option( 'checkflow_failed_branch_email_drops' );
wp_clear_scheduled_hook( 'checkflow_daily_maintenance' );
wp_clear_scheduled_hook( 'checkflow_recovery_scan' );
wp_clear_scheduled_hook( 'checkflow_reconcile_offer_charges' );

$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'checkflow_offer_lock_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_checkflow_step'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
