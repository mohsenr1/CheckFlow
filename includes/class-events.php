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
	 * @param array  $args  funnel_id, step_id, variant_id, session_id, value, currency, order_id, ref, source, internal.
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
		$has_variant = array_key_exists( 'variant_id', $args );
		$variant_id  = $has_variant ? (int) $args['variant_id'] : 0;
		if ( ! $has_variant && function_exists( 'WC' ) && WC()->session ) {
			$variant_id = (int) WC()->session->get( 'checkflow_variant_id', 0 );
		}
		// Internal traffic is also flagged at write time so reports and
		// auto-stop can exclude it even when an event has to be stored.
		$internal = array_key_exists( 'internal', $args ) ? (int) $args['internal'] : ( function_exists( 'checkflow_is_internal_traffic' ) && checkflow_is_internal_traffic() ? 1 : 0 );

		$wpdb->insert(
			Checkflow_Schema::table( 'events' ),
			array(
				'funnel_id'  => $funnel_id,
				'step_id'    => $step_id,
				'variant_id' => $variant_id,
				'session_id' => isset( $args['session_id'] ) && $args['session_id'] ? sanitize_text_field( $args['session_id'] ) : checkflow_sid(),
				'event'      => sanitize_key( $event ),
				'value'      => isset( $args['value'] ) ? (float) $args['value'] : 0,
				'currency'   => self::clean_currency( isset( $args['currency'] ) ? $args['currency'] : '' ),
				'order_id'   => isset( $args['order_id'] ) ? (int) $args['order_id'] : 0,
				'ref'        => isset( $args['ref'] ) ? substr( sanitize_text_field( $args['ref'] ), 0, 190 ) : '',
				'source'     => Checkflow_Attribution::clean( isset( $args['source'] ) ? $args['source'] : Checkflow_Attribution::source() ),
				'internal'   => $internal ? 1 : 0,
				// Stored in UTC: every reporting window and the retention sweep
				// compare against gmdate(), so mixing in site-local time silently
				// shifted the numbers by the store's timezone offset.
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%d', '%s', '%s', '%f', '%s', '%d', '%s', '%s', '%d', '%s' )
		);

	}

	/**
	 * Session ids whose visitor row belongs to a store manager.
	 *
	 * Admin and preview traffic recorded before the internal flag existed can
	 * still be recognised through the visitor table.
	 *
	 * @return string[]
	 */
	public static function manager_session_ids() {
		global $wpdb;
		$visitors = Checkflow_Schema::table( 'visitors' );
		$user_ids = $wpdb->get_col( "SELECT DISTINCT user_id FROM {$visitors} WHERE user_id > 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$managers = array();
		foreach ( (array) $user_ids as $user_id ) {
			$user_id = (int) $user_id;
			if ( $user_id && ( user_can( $user_id, 'manage_woocommerce' ) || user_can( $user_id, 'manage_options' ) ) ) {
				$managers[] = $user_id;
			}
		}
		if ( ! $managers ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $managers ), '%d' ) );
		$sessions     = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT session_id FROM {$visitors} WHERE user_id IN ({$placeholders})", $managers ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sessions     = array_values( array_filter( array_map( 'strval', (array) $sessions ), 'strlen' ) );

		/**
		 * Filter session ids treated as internal/test traffic in every report.
		 *
		 * A store can add sessions it knows are test traffic, such as old bot
		 * sessions that have no stored user agent.
		 *
		 * @param string[] $sessions Internal session ids.
		 */
		$sessions = apply_filters( 'checkflow_internal_session_ids', $sessions );
		return is_array( $sessions ) ? array_values( array_filter( array_map( 'strval', $sessions ), 'strlen' ) ) : array();
	}

	/**
	 * Mark old admin, preview and test-order events as internal.
	 *
	 * @param int $funnel_id Funnel id, 0 for every funnel.
	 * @return int Rows marked.
	 */
	public static function ignore_legacy_test_events( $funnel_id = 0 ) {
		global $wpdb;
		$table    = Checkflow_Schema::table( 'events' );
		$marked   = 0;
		$sessions = self::manager_session_ids();
		if ( $sessions ) {
			$placeholders = implode( ',', array_fill( 0, count( $sessions ), '%s' ) );
			$sql          = "UPDATE {$table} SET internal = 1 WHERE internal = 0 AND session_id IN ({$placeholders})";
			$params       = $sessions;
			if ( $funnel_id ) {
				$sql     .= ' AND funnel_id = %d';
				$params[] = (int) $funnel_id;
			}
			$marked += (int) $wpdb->query( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$order_sql = "SELECT DISTINCT order_id FROM {$table} WHERE event IN ('order_created','variant_order') AND order_id > 0 AND internal = 0"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$params    = array();
		if ( $funnel_id ) {
			$order_sql .= ' AND funnel_id = %d';
			$params[]   = (int) $funnel_id;
		}
		$order_ids = $wpdb->get_col( $params ? $wpdb->prepare( $order_sql, $params ) : $order_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( (array) $order_ids as $order_id ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
			if ( ! $order ) {
				continue;
			}
			$customer_id = (int) $order->get_customer_id();
			if ( $customer_id && ( user_can( $customer_id, 'manage_woocommerce' ) || user_can( $customer_id, 'manage_options' ) ) ) {
				$marked += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET internal = 1 WHERE internal = 0 AND order_id = %d", (int) $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
		return $marked;
	}

	/**
	 * Delete events already marked as internal test rows.
	 *
	 * @param int $funnel_id Funnel id, 0 for every funnel.
	 * @return int Rows deleted.
	 */
	public static function delete_internal_events( $funnel_id = 0 ) {
		global $wpdb;
		$table = Checkflow_Schema::table( 'events' );
		if ( $funnel_id ) {
			return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE internal = 1 AND funnel_id = %d", (int) $funnel_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return (int) $wpdb->query( "DELETE FROM {$table} WHERE internal = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Count events older than a UTC cutoff.
	 *
	 * @param string   $before    UTC date or datetime start.
	 * @param int|null $funnel_id Funnel id, or null for every funnel. Funnel id 0 matches nothing.
	 * @return int Rows matched.
	 */
	public static function count_events_before( $before, $funnel_id = null ) {
		global $wpdb;
		$before = checkflow_utc_cutoff( $before );
		if ( '' === $before ) {
			return 0;
		}
		$table = Checkflow_Schema::table( 'events' );
		if ( null === $funnel_id ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at < %s", $before ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at < %s AND funnel_id = %d", $before, (int) $funnel_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Delete events older than a UTC cutoff.
	 *
	 * @param string   $before    UTC date or datetime start.
	 * @param int|null $funnel_id Funnel id, or null for every funnel. Funnel id 0 matches nothing.
	 * @return int Rows deleted.
	 */
	public static function delete_events_before( $before, $funnel_id = null ) {
		global $wpdb;
		$before = checkflow_utc_cutoff( $before );
		if ( '' === $before ) {
			return 0;
		}
		$table = Checkflow_Schema::table( 'events' );
		if ( null === $funnel_id ) {
			return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $before ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s AND funnel_id = %d", $before, (int) $funnel_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Normalise a currency code stored on an event.
	 *
	 * @param string $currency Currency code.
	 * @return string
	 */
	protected static function clean_currency( $currency ) {
		$currency = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $currency ) );
		return substr( (string) $currency, 0, 10 );
	}

	/**
	 * Keep the revenue of an existing order_created event in sync after the
	 * order total changes (for example a post-purchase offer is accepted).
	 *
	 * @param int    $order_id Order id.
	 * @param float  $total    New order total.
	 * @param string $currency Order currency code.
	 * @return void
	 */
	public static function update_order_revenue( $order_id, $total, $currency = '' ) {
		global $wpdb;
		$data    = array( 'value' => (float) $total );
		$formats = array( '%f' );
		$code    = self::clean_currency( $currency );
		if ( '' !== $code ) {
			$data['currency'] = $code;
			$formats[]        = '%s';
		}
		foreach ( array( 'order_created', 'variant_order' ) as $event ) {
			$wpdb->update(
				Checkflow_Schema::table( 'events' ),
				$data,
				array(
					'order_id' => (int) $order_id,
					'event'    => $event,
				),
				$formats,
				array( '%d', '%s' )
			);
		}
	}

	/**
	 * Fill the currency on old order events from their WooCommerce order.
	 *
	 * Events written before the currency column existed have an empty code.
	 * One batch walks order ids above `$after`; a missing order cannot give a
	 * currency, so the cursor simply moves past it.
	 *
	 * @param int $limit Batch size.
	 * @param int $after Only order ids greater than this.
	 * @return array{orders:int,rows:int,missing:int,scanned:int,last:int,has_more:bool}
	 */
	public static function backfill_order_currency( $limit = 200, $after = 0 ) {
		global $wpdb;
		$table = Checkflow_Schema::table( 'events' );
		$limit = max( 1, (int) $limit );
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT order_id FROM {$table} WHERE event IN ('order_created','variant_order') AND order_id > %d AND currency = '' ORDER BY order_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $after,
				$limit
			)
		);
		$ids    = is_array( $ids ) ? $ids : array();
		$result = array(
			'orders'   => 0,
			'rows'     => 0,
			'missing'  => 0,
			'scanned'  => count( $ids ),
			'last'     => (int) $after,
			'has_more' => count( $ids ) === $limit,
		);
		foreach ( $ids as $order_id ) {
			$order_id         = (int) $order_id;
			$result['last']   = $order_id;
			$order            = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
			if ( ! $order ) {
				$result['missing']++;
				continue;
			}
			$code = self::clean_currency( $order->get_currency() );
			if ( '' === $code ) {
				continue;
			}
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET currency = %s WHERE order_id = %d AND event IN ('order_created','variant_order') AND currency = ''", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$code,
					$order_id
				)
			);
			if ( $updated ) {
				$result['orders']++;
				$result['rows'] += (int) $updated;
			}
		}
		return $result;
	}

	/**
	 * Backfill every old order event in batches.
	 *
	 * @return array{orders:int,rows:int,missing:int}
	 */
	public static function backfill_order_currency_all() {
		$totals = array(
			'orders'  => 0,
			'rows'    => 0,
			'missing' => 0,
		);
		$after  = 0;
		do {
			$batch = self::backfill_order_currency( 200, $after );
			$totals['orders']  += (int) $batch['orders'];
			$totals['rows']    += (int) $batch['rows'];
			$totals['missing'] += (int) $batch['missing'];
			$after              = (int) $batch['last'];
		} while ( ! empty( $batch['has_more'] ) && $batch['scanned'] > 0 );
		return $totals;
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
