<?php
/**
 * Funnel statistics.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Aggregates funnel events into reports.
 */
class Checkflow_Stats {

	const CACHE_TTL = 60;

	/**
	 * Cached totals for a funnel/window.
	 *
	 * The events table is scanned with GROUP BY on every statistics page load,
	 * which gets expensive exactly on the stores that are succeeding. A short
	 * cache absorbs bursts of admin reloads without hiding new orders for long.
	 *
	 * @param int  $funnel_id Funnel id.
	 * @param int  $days      Window.
	 * @param bool $fresh     Bypass the cache.
	 * @return array
	 */
	public static function cached_totals( $funnel_id, $days = 30, $fresh = false ) {
		$key = 'checkflow_stats_totals_' . (int) $funnel_id . '_' . (int) $days . '_' . self::epoch();
		if ( ! $fresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$totals = self::totals( $funnel_id, $days );
		set_transient( $key, $totals, self::CACHE_TTL );
		return $totals;
	}

	/**
	 * Cached per-step report.
	 *
	 * @param int  $funnel_id Funnel id.
	 * @param int  $days      Window.
	 * @param bool $fresh     Bypass the cache.
	 * @return array
	 */
	public static function cached_steps( $funnel_id, $days = 30, $fresh = false ) {
		$key = 'checkflow_stats_steps_' . (int) $funnel_id . '_' . (int) $days . '_' . self::epoch();
		if ( ! $fresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$steps = self::steps( $funnel_id, $days );
		set_transient( $key, $steps, self::CACHE_TTL );
		return $steps;
	}

	/**
	 * Drop every cached report.
	 *
	 * The epoch is part of each key, so bumping it orphans old entries and they
	 * expire on their own; no option scan is needed.
	 *
	 * @return void
	 */
	public static function flush() {
		update_option( 'checkflow_stats_epoch', (string) time(), false );
	}

	/**
	 * Current cache epoch.
	 *
	 * @return string
	 */
	protected static function epoch() {
		return (string) get_option( 'checkflow_stats_epoch', '0' );
	}

	/**
	 * Totals for a funnel.
	 *
	 * @param int $funnel_id Funnel id.
	 * @param int $days      Window in days.
	 * @return array
	 */
	public static function totals( $funnel_id, $days = 30 ) {
		global $wpdb;
		$table = Checkflow_Schema::table( 'events' );
		$since = self::since( $days );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT event, COUNT(DISTINCT session_id) AS visitors, COUNT(*) AS hits, SUM(value) AS revenue
				 FROM {$table} WHERE funnel_id = %d AND created_at >= %s GROUP BY event", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $funnel_id,
				$since
			)
		);

		$totals = array(
			'visitors' => 0,
			'orders'   => 0,
			'revenue'  => 0.0,
			'offers'   => 0,
		);
		foreach ( (array) $rows as $row ) {
			if ( 'visited' === $row->event || 'view' === $row->event ) {
				$totals['visitors'] = max( $totals['visitors'], (int) $row->visitors );
			}
			if ( 'order_created' === $row->event ) {
				$totals['orders']  = (int) $row->hits;
				$totals['revenue'] = (float) $row->revenue;
			}
			if ( 'offer_accepted' === $row->event ) {
				$totals['offers'] = (int) $row->hits;
			}
		}
		$totals['conversion'] = $totals['visitors'] > 0 ? ( $totals['orders'] / $totals['visitors'] ) * 100 : 0;
		$totals['aov']        = $totals['orders'] > 0 ? $totals['revenue'] / $totals['orders'] : 0;

		return $totals;
	}

	/**
	 * Per-step and per-variant report.
	 *
	 * @param int $funnel_id Funnel id.
	 * @param int $days      Window.
	 * @return array
	 */
	public static function steps( $funnel_id, $days = 30 ) {
		global $wpdb;
		$table = Checkflow_Schema::table( 'events' );
		$since = self::since( $days );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT step_id, variant_id, event, COUNT(DISTINCT session_id) AS visitors, COUNT(*) AS hits, SUM(value) AS revenue
				 FROM {$table} WHERE funnel_id = %d AND created_at >= %s GROUP BY step_id, variant_id, event", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $funnel_id,
				$since
			)
		);

		$funnel = Checkflow_Repository::get( $funnel_id );
		$report = array();
		if ( $funnel ) {
			foreach ( $funnel->steps as $step ) {
				$report[ $step->id ] = array(
					'step'     => $step,
					'views'    => 0,
					'orders'   => 0,
					'revenue'  => 0.0,
					'offers'   => 0,
					'variants' => array(),
				);
			}
		}

		foreach ( (array) $rows as $row ) {
			$step_id = (int) $row->step_id;
			if ( ! isset( $report[ $step_id ] ) ) {
				continue;
			}
			$variant_id = (int) $row->variant_id;
			if ( ! isset( $report[ $step_id ]['variants'][ $variant_id ] ) ) {
				$report[ $step_id ]['variants'][ $variant_id ] = array(
					'views'   => 0,
					'orders'  => 0,
					'revenue' => 0.0,
				);
			}
			if ( 'view' === $row->event ) {
				$report[ $step_id ]['views'] += (int) $row->visitors;
				$report[ $step_id ]['variants'][ $variant_id ]['views'] += (int) $row->visitors;
			}
			if ( 'order_created' === $row->event ) {
				$report[ $step_id ]['orders'] += (int) $row->hits;
				$report[ $step_id ]['revenue'] += (float) $row->revenue;
				$report[ $step_id ]['variants'][ $variant_id ]['orders'] += (int) $row->hits;
				$report[ $step_id ]['variants'][ $variant_id ]['revenue'] += (float) $row->revenue;
			}
			if ( 'offer_accepted' === $row->event ) {
				$report[ $step_id ]['offers'] += (int) $row->hits;
			}
		}

		return $report;
	}

	/**
	 * Orders and revenue grouped by first-touch traffic source.
	 *
	 * Events recorded before 0.6.0 carry no source and are reported under an
	 * empty label rather than being folded into "direct".
	 *
	 * @param int $funnel_id Funnel id.
	 * @param int $days      Window.
	 * @return array[] Each row: source, visitors, orders, revenue, cvr.
	 */
	public static function sources( $funnel_id, $days = 30 ) {
		global $wpdb;
		$table = Checkflow_Schema::table( 'events' );
		$since = self::since( $days );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT source,
					COUNT(DISTINCT CASE WHEN event IN ('view','visited') THEN session_id END) AS visitors,
					SUM(CASE WHEN event = 'order_created' THEN 1 ELSE 0 END) AS orders,
					SUM(CASE WHEN event = 'order_created' THEN value ELSE 0 END) AS revenue
				 FROM {$table} WHERE funnel_id = %d AND created_at >= %s GROUP BY source ORDER BY revenue DESC, visitors DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $funnel_id,
				$since
			)
		);

		$report = array();
		foreach ( (array) $rows as $row ) {
			$visitors = (int) $row->visitors;
			$orders   = (int) $row->orders;
			$report[] = array(
				'source'   => (string) $row->source,
				'visitors' => $visitors,
				'orders'   => $orders,
				'revenue'  => (float) $row->revenue,
				'cvr'      => $visitors > 0 ? ( $orders / $visitors ) * 100 : 0,
			);
		}

		return $report;
	}

	/**
	 * Two-proportion z-test p-value for variant vs control.
	 *
	 * @param int $orders_a Orders in control.
	 * @param int $views_a  Views in control.
	 * @param int $orders_b Orders in variant.
	 * @param int $views_b  Views in variant.
	 * @return float p-value (1.0 when not enough data).
	 */
	public static function p_value( $orders_a, $views_a, $orders_b, $views_b ) {
		$views_a = (int) $views_a;
		$views_b = (int) $views_b;
		if ( $views_a < 10 || $views_b < 10 ) {
			return 1.0;
		}
		$p1 = $orders_a / $views_a;
		$p2 = $orders_b / $views_b;
		$p  = ( $orders_a + $orders_b ) / ( $views_a + $views_b );
		if ( $p <= 0 || $p >= 1 ) {
			return 1.0;
		}
		$se = sqrt( $p * ( 1 - $p ) * ( ( 1 / $views_a ) + ( 1 / $views_b ) ) );
		if ( $se <= 0 ) {
			return 1.0;
		}
		$z = abs( $p2 - $p1 ) / $se;
		return max( 0.0, min( 1.0, 2 * ( 1 - self::normal_cdf( $z ) ) ) );
	}

	/**
	 * Standard normal CDF (Abramowitz–Stegun approximation).
	 *
	 * @param float $z Z score.
	 * @return float
	 */
	protected static function normal_cdf( $z ) {
		$z     = (float) $z;
		$sign  = $z < 0 ? -1 : 1;
		$az    = abs( $z ) / sqrt( 2 );
		$t     = 1 / ( 1 + 0.3275911 * $az );
		$y     = 1 - ( ( ( ( 1.061405429 * $t - 1.453152027 ) * $t ) + 1.421413741 ) * $t - 0.284496736 ) * $t * exp( -$az * $az );
		return 0.5 * ( 1 + $sign * $y );
	}

	/**
	 * SQL datetime for the window.
	 *
	 * @param int $days Days.
	 * @return string
	 */
	protected static function since( $days ) {
		$days = max( 1, (int) $days );
		return gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
	}
}
