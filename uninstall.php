<?php
/**
 * Uninstall Checkflow.
 *
 * Only removes data when the store opted in (Settings → Data).
 *
 * @package Checkflow
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uninstall removes Checkflow's own tables and options.

$checkflow_settings = get_option( 'checkflow_settings', array() );
if ( empty( $checkflow_settings['delete_data'] ) ) {
	return;
}

global $wpdb;

foreach ( array( 'events', 'visitors', 'variants', 'steps', 'funnels', 'recoveries' ) as $checkflow_table ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'checkflow_' . $checkflow_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
}

delete_option( 'checkflow_settings' );
delete_option( 'checkflow_db_version' );
delete_option( 'checkflow_events_utc' );
delete_option( 'checkflow_stats_epoch' );
delete_option( 'checkflow_rewrites_version' );
delete_option( 'checkflow_segments_migrated' );
delete_option( 'checkflow_failed_branch_emails' );
delete_option( 'checkflow_failed_branch_email_drops' );
delete_option( 'checkflow_capability_cleanup' );
wp_clear_scheduled_hook( 'checkflow_daily_maintenance' );
wp_clear_scheduled_hook( 'checkflow_recovery_scan' );
wp_clear_scheduled_hook( 'checkflow_reconcile_offer_charges' );

$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'checkflow_offer_lock_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
// Page assignments belong to the funnel editor, so they go with the plugin.
// Order meta (_checkflow_offer_charge, _checkflow_offer_charges) is kept on
// purpose: past orders must stay readable after the plugin is removed.
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_checkflow_step'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// Phone sign-in data lives on the customer account.
foreach ( array( 'checkflow_phone', 'checkflow_phone_verified', 'checkflow_otp' ) as $checkflow_meta ) {
	delete_metadata( 'user', 0, $checkflow_meta, '', true );
}

// Cached catalogue, one-time codes, throttles and reconcile locks.
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_checkflow_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_checkflow_' ) . '%',
		$wpdb->esc_like( '_site_transient_checkflow_' ) . '%',
		$wpdb->esc_like( '_site_transient_timeout_checkflow_' ) . '%'
	)
);
