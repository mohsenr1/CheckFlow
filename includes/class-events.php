<?php
/**
 * Funnel analytics events.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Checkflow stores its data in custom tables created by Checkflow_Schema.

/**
 * Records funnel events for reporting.
 */
class Checkflow_Events {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'checkflow_daily_maintenance', array( __CLASS__, 'cleanup' ) );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
	}

	/**
	 * Keep the daily maintenance event scheduled.
	 *
	 * Activation schedules it, but an install upgraded in place — or a site
	 * whose cron events were cleared — would otherwise never run the event
	 * retention sweep or the recovery purge.
	 *
	 * @return void
	 */
	public static function ensure_schedule() {
		if ( ! wp_next_scheduled( 'checkflow_daily_maintenance' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'checkflow_daily_maintenance' );
		}
	}

	/**
	 * Fifteen minute schedule used by abandoned checkout recovery.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function schedules( $schedules ) {
		if ( ! isset( $schedules['checkflow_fifteen_minutes'] ) ) {
			$schedules['checkflow_fifteen_minutes'] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 15 minutes (Checkflow)', 'checkflow' ),
			);
		}
		return $schedules;
	}

	/**
	 * Record an event.
	 *
	 * @param string $event Event name.
	 * @param array  $args  funnel_id, step_id, variant_id, session_id, value, order_id, ref, source.
	 * @return void
	 */
	public static function record( $event, $args = array() ) {
		global $wpdb;

		$funnel = Checkflow_Resolver::funnel();
		$step   = Checkflow_Resolver::step();

		$funnel_id = isset( $args['funnel_id'] ) ? (int) $args['funnel_id'] : ( $funnel ? $funnel->id : 0 );
		if ( ! $funnel_id && function_exists( 'WC' ) && WC()->session ) {
			$funnel_id = (int) WC()->session->get( 'checkflow_funnel_id', 0 );
		}
		$step_id = isset( $args['step_id'] ) ? (int) $args['step_id'] : ( $step ? $step->id : 0 );
		if ( ! $step_id && function_exists( 'WC' ) && WC()->session ) {
			$step_id = (int) WC()->session->get( 'checkflow_step_id', 0 );
		}
		$variant_id = isset( $args['variant_id'] ) ? (int) $args['variant_id'] : 0;
		if ( ! $variant_id && function_exists( 'WC' ) && WC()->session ) {
			$variant_id = (int) WC()->session->get( 'checkflow_variant_id', 0 );
		}

		$wpdb->insert(
			Checkflow_Schema::table( 'events' ),
			array(
				'funnel_id'  => $funnel_id,
				'step_id'    => $step_id,
				'variant_id' => $variant_id,
				'session_id' => isset( $args['session_id'] ) && $args['session_id'] ? sanitize_text_field( $args['session_id'] ) : checkflow_sid(),
				'event'      => sanitize_key( $event ),
				'value'      => isset( $args['value'] ) ? (float) $args['value'] : 0,
				'order_id'   => isset( $args['order_id'] ) ? (int) $args['order_id'] : 0,
				'ref'        => isset( $args['ref'] ) ? substr( sanitize_text_field( $args['ref'] ), 0, 190 ) : '',
				'source'     => Checkflow_Attribution::clean( isset( $args['source'] ) ? $args['source'] : Checkflow_Attribution::source() ),
				// Stored in UTC: every reporting window and the retention sweep
				// compare against gmdate(), so mixing in site-local time silently
				// shifted the numbers by the store's timezone offset.
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%d', '%s', '%s', '%f', '%d', '%s', '%s', '%s' )
		);

	}

	/**
	 * Keep the revenue of an existing order_created event in sync after the
	 * order total changes (for example a post-purchase offer is accepted).
	 *
	 * @param int   $order_id Order id.
	 * @param float $total    New order total.
	 * @return void
	 */
	public static function update_order_revenue( $order_id, $total ) {
		global $wpdb;
		$wpdb->update(
			Checkflow_Schema::table( 'events' ),
			array( 'value' => (float) $total ),
			array(
				'order_id' => (int) $order_id,
				'event'    => 'order_created',
			),
			array( '%f' ),
			array( '%d', '%s' )
		);
	}

	/**
	 * Delete events older than the retention window.
	 *
	 * @return void
	 */
	public static function cleanup() {
		global $wpdb;
		$days = max( 7, (int) checkflow_setting( 'event_retention_days', 180 ) );
		$table = Checkflow_Schema::table( 'events' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
