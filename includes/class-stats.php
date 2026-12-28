<?php
/**
 * Funnel statistics.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Checkflow stores its data in custom tables created by Checkflow_Schema.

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
	 * SQL condition that leaves internal/test events out of a report.
	 *
	 * Flags events recorded as internal, legacy events whose visitor row
	 * belongs to a store manager (admin or preview traffic) before the flag is
	 * applied by the maintenance action, and events before the old-row cutoff.
	 *
	 * @param array  $params Query parameters, appended for the placeholders.
	 * @param string $alias  Optional table alias prefix.
	 * @return string
	 */
	protected static function visible_sql( &$params, $alias = '' ) {
		$prefix   = $alias ? $alias . '.' : '';
		$sql      = $prefix . 'internal = 0';
		$sessions = Checkflow_Events::manager_session_ids();
		if ( $sessions ) {
			$sql .= ' AND ' . $prefix . 'session_id NOT IN (' . implode( ',', array_fill( 0, count( $sessions ), '%s' ) ) . ')';
			foreach ( $sessions as $session_id ) {
				$params[] = $session_id;
			}
		}
		$before = checkflow_exclude_before();
		if ( '' !== $before ) {
			$sql     .= ' AND ' . $prefix . 'created_at >= %s';
			$params[] = $before;
		}
		return $sql;
	}

	/**
	 * SQL condition selecting excluded internal, test and old-cutoff events.
	 *
	 * @param array $params Query parameters, appended for the placeholders.
	 * @return string
	 */
	protected static function excluded_sql( &$params ) {
		$parts    = array( 'internal = 1' );
		$sessions = Checkflow_Events::manager_session_ids();
		if ( $sessions ) {
			$placeholders = implode( ',', array_fill( 0, count( $sessions ), '%s' ) );
			foreach ( $sessions as $session_id ) {
				$params[] = $session_id;
			}
			$parts[] = 'session_id IN (' . $placeholders . ')';
		}
		$before = checkflow_exclude_before();
		if ( '' !== $before ) {
			$parts[]  = 'created_at < %s';
			$params[] = $before;
		}
		return 1 === count( $parts ) ? $parts[0] : '(' . implode( ' OR ', $parts ) . ')';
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

		$params  = array( (int) $funnel_id, $since );
		$visible = self::visible_sql( $params );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT event, currency, COUNT(*) AS hits, SUM(value) AS revenue
				 FROM {$table} WHERE funnel_id = %d AND created_at >= %s AND {$visible} GROUP BY event, currency", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);
		$params  = array( (int) $funnel_id, $since );
		$visible = self::visible_sql( $params );
		$counts  = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT CASE WHEN event IN ('visited','view') THEN session_id END) AS visitors,
					COUNT(DISTINCT CASE WHEN event = 'order_created' THEN session_id END) AS buyers
				 FROM {$table} WHERE funnel_id = %d AND created_at >= %s AND {$visible}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);
		$params   = array( (int) $funnel_id, $since );
		$excluded = self::excluded_sql( $params );
		$excluded = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE funnel_id = %d AND created_at >= %s AND {$excluded}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);

		$totals = array(
			'visitors'            => $counts ? (int) $counts->visitors : 0,
			'orders'              => 0,
			'buyers'              => $counts ? (int) $counts->buyers : 0,
			'revenue'             => 0.0,
			'revenue_by_currency' => array(),
			'revenue_unconverted' => array(),
			'offers'              => 0,
			'excluded'            => $excluded,
		);
		$by_currency       = array();
		$orders_by_currency = array();
		foreach ( (array) $rows as $row ) {
			if ( 'order_created' === $row->event ) {
				$totals['orders'] += (int) $row->hits;
				$code              = self::currency_code( $row->currency );
				self::add_currency_amount( $by_currency, $row->revenue, $code );
				$orders_by_currency[ $code ] = ( isset( $orders_by_currency[ $code ] ) ? (int) $orders_by_currency[ $code ] : 0 ) + (int) $row->hits;
			}
			if ( 'offer_accepted' === $row->event ) {
				$totals['offers'] += (int) $row->hits;
			}
		}
		$revenue                       = self::revenue_result( $by_currency, $orders_by_currency );
		$totals['revenue']             = $revenue['revenue'];
		$totals['revenue_by_currency'] = $revenue['revenue_by_currency'];
		$totals['revenue_unconverted'] = $revenue['revenue_unconverted'];
		// Conversion is the share of visitors who bought, so count buying
		// sessions, not orders: one session with two orders must not push it
		// past 100%.
		$totals['conversion'] = $totals['visitors'] > 0 ? min( 100, ( $totals['buyers'] / $totals['visitors'] ) * 100 ) : 0;
		$totals['aov']        = $revenue['converted_orders'] > 0 ? $totals['revenue'] / $revenue['converted_orders'] : 0;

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

		$params  = array( (int) $funnel_id, $since );
		$visible = self::visible_sql( $params );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT step_id, variant_id, event, currency, COUNT(DISTINCT session_id) AS visitors, COUNT(*) AS hits, SUM(value) AS revenue
				 FROM {$table} WHERE funnel_id = %d AND created_at >= %s AND {$visible} GROUP BY step_id, variant_id, event, currency", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);

		$funnel = Checkflow_Repository::get( $funnel_id );
		$report = array();
		if ( $funnel ) {
			foreach ( $funnel->steps as $step ) {
				$report[ $step->id ] = array(
					'step'                => $step,
					'views'               => 0,
					'orders'              => 0,
					'buyers'              => 0,
					'conversion'          => 0.0,
					'dropoff'             => 0,
					'dropoff_rate'        => 0.0,
					'next_steps'          => array(),
					'revenue'             => 0.0,
					'revenue_by_currency' => array(),
					'revenue_unconverted' => array(),
					'offers'              => 0,
					'variants'            => array(),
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
					'views'               => 0,
					'orders'              => 0,
					'buyers'              => 0,
					'dropoff'             => 0,
					'dropoff_rate'        => 0.0,
					'revenue'             => 0.0,
					'revenue_by_currency' => array(),
					'revenue_unconverted' => array(),
				);
			}
			if ( 'view' === $row->event ) {
				$report[ $step_id ]['views'] += (int) $row->visitors;
				$report[ $step_id ]['variants'][ $variant_id ]['views'] += (int) $row->visitors;
			}
			if ( 'order_created' === $row->event || 'variant_order' === $row->event ) {
				$code = self::currency_code( $row->currency );
				$report[ $step_id ]['orders'] += (int) $row->hits;
				$report[ $step_id ]['buyers'] += (int) $row->visitors;
				self::add_currency_amount( $report[ $step_id ]['revenue_by_currency'], $row->revenue, $code );
				$report[ $step_id ]['variants'][ $variant_id ]['orders'] += (int) $row->hits;
				$report[ $step_id ]['variants'][ $variant_id ]['buyers'] += (int) $row->visitors;
				self::add_currency_amount( $report[ $step_id ]['variants'][ $variant_id ]['revenue_by_currency'], $row->revenue, $code );
			}
			if ( 'offer_accepted' === $row->event ) {
				$report[ $step_id ]['offers'] += (int) $row->hits;
			}
		}

		foreach ( $report as $step_id => &$row ) {
			$revenue                       = self::revenue_result( $row['revenue_by_currency'] );
			$row['revenue']                = $revenue['revenue'];
			$row['revenue_by_currency']    = $revenue['revenue_by_currency'];
			$row['revenue_unconverted']    = $revenue['revenue_unconverted'];
			$row['conversion']             = $row['views'] > 0 ? min( 100, ( $row['buyers'] / $row['views'] ) * 100 ) : 0.0;
			$next_steps                    = array();
			if ( $funnel && $row['step'] ) {
				foreach ( $funnel->route_next_steps( $row['step'] ) as $next_step ) {
					$next_steps[] = (int) $next_step->id;
				}
			}
			$row['next_steps']   = $next_steps;
			$row['dropoff']      = 0;
			$row['dropoff_rate'] = 0.0;
			foreach ( $row['variants'] as &$variant_row ) {
				$variant_revenue                    = self::revenue_result( $variant_row['revenue_by_currency'] );
				$variant_row['revenue']             = $variant_revenue['revenue'];
				$variant_row['revenue_by_currency'] = $variant_revenue['revenue_by_currency'];
				$variant_row['revenue_unconverted'] = $variant_revenue['revenue_unconverted'];
				$variant_row['dropoff']             = 0;
				$variant_row['dropoff_rate']        = 0.0;
			}
			unset( $variant_row );
		}
		unset( $row );

		// Drop-off follows the real route: sessions that viewed a step and then
		// did not view any step reachable next through its route or branches.
		foreach ( $report as $step_id => &$row ) {
			if ( empty( $row['next_steps'] ) || (int) $row['views'] < 1 ) {
				continue;
			}
			$lost               = self::step_dropoff( $funnel_id, $step_id, $days, $row['next_steps'] );
			$row['dropoff']      = (int) $lost['total'];
			$row['dropoff_rate'] = min( 100, ( (int) $lost['total'] / (int) $row['views'] ) * 100 );
			foreach ( $lost['variants'] as $variant_id => $variant_lost ) {
				$variant_id = (int) $variant_id;
				if ( ! isset( $row['variants'][ $variant_id ] ) ) {
					continue;
				}
				$variant_views = (int) $row['variants'][ $variant_id ]['views'];
				$row['variants'][ $variant_id ]['dropoff']      = (int) $variant_lost;
				$row['variants'][ $variant_id ]['dropoff_rate'] = $variant_views > 0 ? min( 100, ( (int) $variant_lost / $variant_views ) * 100 ) : 0.0;
			}
		}
		unset( $row );

		return $report;
	}

	/**
	 * Sessions that viewed a step and did not view any next step on its route.
	 *
	 * @param int   $funnel_id Funnel id.
	 * @param int   $step_id   Step id.
	 * @param int   $days      Window in days.
	 * @param int[] $next_ids  Step ids reachable next from this step.
	 * @return array{total:int,variants:array<int,int>}
	 */
	protected static function step_dropoff( $funnel_id, $step_id, $days, $next_ids ) {
		global $wpdb;
		$table    = Checkflow_Schema::table( 'events' );
		$since    = self::since( $days );
		$next_ids = array_values( array_filter( array_map( 'intval', (array) $next_ids ) ) );
		if ( ! $next_ids ) {
			return array(
				'total'    => 0,
				'variants' => array(),
			);
		}
		$next_placeholders = implode( ',', array_fill( 0, count( $next_ids ), '%d' ) );
		$params            = array( (int) $funnel_id, (int) $step_id, $since );
		$visible_e         = self::visible_sql( $params, 'e' );
		$params[]          = (int) $funnel_id;
		$params[]          = $since;
		$visible_n         = self::visible_sql( $params, 'n' );
		foreach ( $next_ids as $next_id ) {
			$params[] = (int) $next_id;
		}
		$from = "FROM {$table} e WHERE e.funnel_id = %d AND e.step_id = %d AND e.event = 'view' AND e.created_at >= %s AND {$visible_e}"
			. " AND NOT EXISTS ( SELECT 1 FROM {$table} n WHERE n.funnel_id = %d AND n.session_id = e.session_id AND n.event = 'view' AND n.created_at >= %s AND {$visible_n} AND n.step_id IN ({$next_placeholders}) )";
		$total      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT e.session_id) AS lost {$from}", $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$variant_rows = $wpdb->get_results( $wpdb->prepare( "SELECT e.variant_id, COUNT(DISTINCT e.session_id) AS lost {$from} GROUP BY e.variant_id", $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$variants     = array();
		foreach ( (array) $variant_rows as $variant_row ) {
			$variants[ (int) $variant_row->variant_id ] = (int) $variant_row->lost;
		}
		return array(
			'total'    => $total,
			'variants' => $variants,
		);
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

		$params  = array( (int) $funnel_id, $since );
		$visible = self::visible_sql( $params );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT source,
					COUNT(DISTINCT CASE WHEN event IN ('view','visited') THEN session_id END) AS visitors,
					COUNT(DISTINCT CASE WHEN event = 'order_created' THEN session_id END) AS buyers,
					SUM(CASE WHEN event = 'order_created' THEN 1 ELSE 0 END) AS orders
				 FROM {$table} WHERE funnel_id = %d AND created_at >= %s AND {$visible} GROUP BY source", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);
		$params        = array( (int) $funnel_id, $since );
		$visible       = self::visible_sql( $params );
		$revenue_rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT source, currency, SUM(value) AS revenue
				 FROM {$table} WHERE funnel_id = %d AND created_at >= %s AND {$visible} AND event = 'order_created' GROUP BY source, currency", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);

		$buckets = array();
		$report  = array();
		foreach ( (array) $rows as $row ) {
			$source           = (string) $row->source;
			$visitors         = (int) $row->visitors;
			$buyers           = (int) $row->buyers;
			$report[ $source ] = array(
				'source'              => $source,
				'visitors'            => $visitors,
				'orders'              => (int) $row->orders,
				'revenue'             => 0.0,
				'revenue_by_currency' => array(),
				'revenue_unconverted' => array(),
				'cvr'                 => $visitors > 0 ? min( 100, ( $buyers / $visitors ) * 100 ) : 0,
			);
			$buckets[ $source ] = array();
		}
		foreach ( (array) $revenue_rows as $row ) {
			$source = (string) $row->source;
			if ( ! isset( $buckets[ $source ] ) ) {
				continue;
			}
			self::add_currency_amount( $buckets[ $source ], $row->revenue, self::currency_code( $row->currency ) );
		}
		foreach ( $report as $source => &$row ) {
			$revenue                       = self::revenue_result( isset( $buckets[ $source ] ) ? $buckets[ $source ] : array() );
			$row['revenue']                = $revenue['revenue'];
			$row['revenue_by_currency']    = $revenue['revenue_by_currency'];
			$row['revenue_unconverted']    = $revenue['revenue_unconverted'];
		}
		unset( $row );

		$report = array_values( $report );
		usort(
			$report,
			function ( $a, $b ) {
				if ( $a['revenue'] === $b['revenue'] ) {
					return $b['visitors'] <=> $a['visitors'];
				}
				return $b['revenue'] <=> $a['revenue'];
			}
		);

		return $report;
	}

	/**
	 * Normalise an event currency and treat legacy empty values as the base
	 * currency, which was the only currency the old reports assumed.
	 *
	 * @param string $currency Currency code.
	 * @return string
	 */
	protected static function currency_code( $currency ) {
		$currency = strtoupper( trim( (string) $currency ) );
		return '' !== $currency ? $currency : checkflow_base_currency();
	}

	/**
	 * Add an amount to a currency bucket.
	 *
	 * @param array  $buckets  Currency code => amount.
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return void
	 */
	protected static function add_currency_amount( &$buckets, $amount, $currency ) {
		$code = self::currency_code( $currency );
		if ( ! isset( $buckets[ $code ] ) ) {
			$buckets[ $code ] = 0.0;
		}
		$buckets[ $code ] += (float) $amount;
	}

	/**
	 * Convert currency buckets into a base-currency total and grouped fallback.
	 *
	 * @param array $by_currency       Currency code => original amount.
	 * @param array $orders_by_currency Currency code => order count.
	 * @return array{revenue:float,revenue_by_currency:array,revenue_unconverted:array,converted_orders:int}
	 */
	protected static function revenue_result( $by_currency, $orders_by_currency = array() ) {
		$base             = checkflow_base_currency();
		$total            = 0.0;
		$unconverted      = array();
		$converted_orders = 0;
		foreach ( (array) $by_currency as $currency => $amount ) {
			$code = self::currency_code( $currency );
			if ( $code === $base ) {
				$converted = (float) $amount;
			} else {
				$converted = function_exists( 'checkflow_convert_currency' ) ? checkflow_convert_currency( (float) $amount, $code, $base, 'report' ) : null;
			}
			if ( null === $converted ) {
				$unconverted[ $code ] = ( isset( $unconverted[ $code ] ) ? $unconverted[ $code ] : 0.0 ) + (float) $amount;
				continue;
			}
			$total += (float) $converted;
			if ( isset( $orders_by_currency[ $code ] ) ) {
				$converted_orders += (int) $orders_by_currency[ $code ];
			}
		}
		return array(
			'revenue'             => (float) $total,
			'revenue_by_currency' => array_map( 'floatval', (array) $by_currency ),
			'revenue_unconverted' => array_map( 'floatval', $unconverted ),
			'converted_orders'    => $converted_orders,
		);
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
		// Abramowitz–Stegun 7.1.26: erf(x) ≈ 1 − (a1t + a2t² + a3t³ + a4t⁴ +
		// a5t⁵)e^{−x²}, nested highest power first. Every coefficient is
		// needed: without a1 the CDF at z = 0 was 0.627 instead of 0.5.
		$y     = 1 - ( ( ( ( ( 1.061405429 * $t - 1.453152027 ) * $t ) + 1.421413741 ) * $t - 0.284496736 ) * $t + 0.254829592 ) * $t * exp( -$az * $az );
		return 0.5 * ( 1 + $sign * $y );
	}

	/** @var int Views per variant before an experiment may stop itself. */
	const AUTOSTOP_VIEWS = 100;

	/** @var float Chance to be best required to stop an experiment. */
	const AUTOSTOP_CONFIDENCE = 0.95;

	/** @var int Minimum calendar days an experiment must run before auto-stop. */
	const AUTOSTOP_MIN_DAYS = 7;

	/** @var float Chance to be best required once repeated looks are accounted for. */
	const AUTOSTOP_DECISION_CONFIDENCE = 0.99;

	/**
	 * Approximate chance that variant B converts better than variant A.
	 *
	 * Each arm is a Beta(1 + orders, 1 + views − orders) posterior, so an arm
	 * with no data starts at 50% instead of being declared a winner. The
	 * difference of two Beta posteriors is close to normal at these sample
	 * sizes, which makes the normal CDF of that difference's mean over its
	 * standard deviation a cheap, deterministic answer; it is an
	 * approximation, not an exact integral.
	 *
	 * @param int $orders_a Orders in A.
	 * @param int $views_a   Views in A.
	 * @param int $orders_b Orders in B.
	 * @param int $views_b   Views in B.
	 * @return float 0–1.
	 */
	public static function probability_to_be_best( $orders_a, $views_a, $orders_b, $views_b ) {
		$views_a  = max( 0, (int) $views_a );
		$views_b  = max( 0, (int) $views_b );
		$orders_a = max( 0, min( $views_a, (int) $orders_a ) );
		$orders_b = max( 0, min( $views_b, (int) $orders_b ) );
		if ( $views_a < 1 || $views_b < 1 ) {
			return 0.5;
		}

		$alpha_a = 1 + $orders_a;
		$beta_a  = 1 + $views_a - $orders_a;
		$alpha_b = 1 + $orders_b;
		$beta_b  = 1 + $views_b - $orders_b;

		$mean_a = $alpha_a / ( $alpha_a + $beta_a );
		$mean_b = $alpha_b / ( $alpha_b + $beta_b );
		$var_a  = ( $alpha_a * $beta_a ) / ( pow( $alpha_a + $beta_a, 2 ) * ( $alpha_a + $beta_a + 1 ) );
		$var_b  = ( $alpha_b * $beta_b ) / ( pow( $alpha_b + $beta_b, 2 ) * ( $alpha_b + $beta_b + 1 ) );

		$sd = sqrt( $var_a + $var_b );
		if ( $sd <= 0 ) {
			return 0.5;
		}
		return max( 0.0, min( 1.0, self::normal_cdf( ( $mean_b - $mean_a ) / $sd ) ) );
	}

	/**
	 * Per-variant report for one step.
	 *
	 * Views are distinct sessions; orders are `order_created` hits on the
	 * checkout step and `variant_order` hits on every other tested step.
	 *
	 * @param Checkflow_Step $step Step.
	 * @param int            $days Window in days.
	 * @return array[] variant, views, orders, chance, enough, leader.
	 */
	public static function variants( $step, $days = 30 ) {
		global $wpdb;

		$counts = array();
		foreach ( (array) $step->variants() as $variant ) {
			$counts[ $variant->id ] = array( 'views' => 0, 'orders' => 0, 'buyers' => 0 );
		}

		if ( $step->id && ! empty( $counts ) ) {
			$table   = Checkflow_Schema::table( 'events' );
			$params  = array( (int) $step->funnel_id, (int) $step->id, self::since( $days ) );
			$visible = self::visible_sql( $params );
			$rows    = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT variant_id,
						COUNT(DISTINCT CASE WHEN event = 'view' THEN session_id END) AS views,
						COUNT(DISTINCT CASE WHEN event IN ('order_created', 'variant_order') THEN session_id END) AS buyers,
						SUM(CASE WHEN event IN ('order_created', 'variant_order') THEN 1 ELSE 0 END) AS orders
					 FROM {$table} WHERE funnel_id = %d AND step_id = %d AND created_at >= %s AND {$visible} GROUP BY variant_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$params
				)
			);
			foreach ( (array) $rows as $row ) {
				$id = (int) $row->variant_id;
				if ( isset( $counts[ $id ] ) ) {
					$counts[ $id ]['views']  = (int) $row->views;
					$counts[ $id ]['orders'] = (int) $row->orders;
					$counts[ $id ]['buyers'] = (int) $row->buyers;
				}
			}
		}

		return self::variant_report( $counts, $step->variants() );
	}

	/**
	 * Chance-to-be-best report from counts that are already loaded.
	 *
	 * The Statistics screen has the views and orders per variant from its own
	 * report, so it builds the same report the runtime serves from without a
	 * second query, and what it shows cannot drift from what shoppers get.
	 * `chance` is the probability that the variant converts better than the
	 * others, taken as the product of its pairwise chances (an approximation
	 * that assumes those comparisons are independent).
	 *
	 * @param array               $counts   Variant id => views, orders.
	 * @param Checkflow_Variant[] $variants Variants.
	 * @return array[] variant, views, orders, chance, enough, leader.
	 */
	public static function variant_report( $counts, $variants ) {
		$report = array();
		foreach ( (array) $variants as $variant ) {
			$counts_row = isset( $counts[ $variant->id ] ) ? (array) $counts[ $variant->id ] : array();
			$views      = isset( $counts_row['views'] ) ? max( 0, (int) $counts_row['views'] ) : 0;
			$orders     = isset( $counts_row['orders'] ) ? max( 0, (int) $counts_row['orders'] ) : 0;
			// Conversions are buying sessions; callers without them fall back to orders.
			$buyers     = isset( $counts_row['buyers'] ) ? max( 0, (int) $counts_row['buyers'] ) : $orders;
			$report[ $variant->id ] = array(
				'variant' => $variant,
				'views'   => $views,
				'orders'  => $orders,
				'buyers'  => $buyers,
				'chance'  => 0.0,
				'enough'  => $views >= self::AUTOSTOP_VIEWS,
				'leader'  => false,
			);
		}

		$count = count( $report );
		if ( $count < 2 ) {
			foreach ( $report as $id => $row ) {
				$report[ $id ]['chance'] = 1.0;
				$report[ $id ]['leader'] = true;
			}
			return array_values( $report );
		}

		foreach ( $report as $id => $row ) {
			$chance = 1.0;
			foreach ( $report as $other_id => $other ) {
				if ( $other_id === $id ) {
					continue;
				}
				$chance *= self::probability_to_be_best( $other['buyers'], $other['views'], $row['buyers'], $row['views'] );
			}
			$report[ $id ]['chance'] = $chance;
		}

		// A strict leader only: with no data (or a tie) every variant has
		// the same chance, and badging the first row would mark a variant
		// that is not ahead of anything.
		$leader = null;
		$tied   = false;
		foreach ( $report as $id => $row ) {
			if ( null === $leader || $row['chance'] > $report[ $leader ]['chance'] ) {
				$leader = $id;
				$tied   = false;
			} elseif ( $row['chance'] === $report[ $leader ]['chance'] ) {
				$tied = true;
			}
		}
		if ( null !== $leader && ! $tied ) {
			$report[ $leader ]['leader'] = true;
		}

		return array_values( $report );
	}

	/**
	 * Variant an experiment can serve to the rest of the traffic.
	 *
	 * Requires every variant of the step to have enough views and the leader
	 * (the variant the report badges as ahead) to reach the configured
	 * confidence; otherwise it returns null and the weighted assignment
	 * keeps running. Using that flag is what keeps the badge a manager sees
	 * and the variant served here the same one.
	 *
	 * @param Checkflow_Step $step   Step.
	 * @param int            $days   Window in days.
	 * @param array|null     $report Report from variant_report(), to skip the query.
	 * @return Checkflow_Variant|null
	 */
	public static function auto_stop( $step, $days = 30, $report = null ) {
		if ( ! $step || ! $step->id || count( $step->variants() ) < 2 ) {
			return null;
		}

		// A winner is declared once. After that the stored record is served
		// instead of recomputing the leader, so a later traffic swing cannot
		// replace the variant the manager and the runtime already agreed on.
		// The switch is checked by callers, but a stored winner is only served
		// while auto-stop is still enabled.
		if ( ! empty( $step->settings['variant_autostop'] ) ) {
			$stored = self::auto_stop_winner_record( $step );
			if ( is_array( $stored ) && ! empty( $stored['variant_id'] ) && isset( $stored['chance'] ) && (float) $stored['chance'] >= self::AUTOSTOP_DECISION_CONFIDENCE ) {
				foreach ( $step->variants() as $variant ) {
					if ( (int) $variant->id === (int) $stored['variant_id'] && Checkflow_Variants::is_scheduled_in( $variant ) ) {
						return $variant;
					}
				}
			}
		}

		if ( self::runtime_days( $step, $days ) < self::AUTOSTOP_MIN_DAYS ) {
			return null;
		}

		$report = is_array( $report ) ? $report : self::variants( $step, $days );
		if ( count( $report ) < 2 ) {
			return null;
		}
		$leader = null;
		foreach ( $report as $row ) {
			if ( empty( $row['enough'] ) || empty( $row['variant']->id ) ) {
				return null;
			}
			if ( ! empty( $row['leader'] ) ) {
				$leader = $row;
			}
		}
		if ( ! $leader || $leader['chance'] < self::AUTOSTOP_DECISION_CONFIDENCE ) {
			return null;
		}

		// Record the first qualifying leader. The report's views, orders and
		// chance are the numbers that justified the decision.
		$record = array(
			'variant_id'   => (int) $leader['variant']->id,
			'declared_at' => current_time( 'mysql' ),
			'time'        => time(),
			'declared_at_gmt' => gmdate( 'Y-m-d H:i:s' ),
			'views'       => (int) $leader['views'],
			'orders'      => (int) $leader['orders'],
			'chance'      => (float) $leader['chance'],
		);
		$step->settings['variant_autostop_winner'] = $record;
		Checkflow_Repository::update_step_settings( $step->id, $step->settings );

		self::notify_autostop_winner( $step, $leader['variant'], $record );

		return $leader['variant'];
	}

	/**
	 * Notify the merchant that an experiment declared a winner.
	 *
	 * Records a stored `autostop_winner` event and, when configured, sends an
	 * email and/or posts a webhook. A filter (`checkflow_autostop_notify`)
	 * can disable or alter the notification; returning false skips it.
	 *
	 * @param Checkflow_Step    $step    Step.
	 * @param Checkflow_Variant $variant Winning variant.
	 * @param array             $record  Stored winner record.
	 * @return void
	 */
	public static function notify_autostop_winner( $step, $variant, $record ) {
		if ( ! $step || ! $variant ) {
			return;
		}
		$record = is_array( $record ) ? $record : array();

		Checkflow_Events::record(
			'autostop_winner',
			array(
				'funnel_id'  => (int) $step->funnel_id,
				'step_id'    => (int) $step->id,
				'variant_id' => (int) $variant->id,
				'value'      => isset( $record['chance'] ) ? (float) $record['chance'] : 0.0,
				'ref'        => 'variant:' . (int) $variant->id,
			)
		);

		if ( ! apply_filters( 'checkflow_autostop_notify', true, $step, $variant, $record ) ) {
			return;
		}

		$settings = is_array( $step->settings ) ? $step->settings : array();
		$global   = function_exists( 'checkflow_settings' ) ? (array) checkflow_settings() : array();

		$to = '';
		if ( ! empty( $settings['autostop_notify_email'] ) ) {
			$to = sanitize_email( (string) $settings['autostop_notify_email'] );
		} elseif ( ! empty( $global['autostop_notify_email'] ) ) {
			$to = sanitize_email( (string) $global['autostop_notify_email'] );
		} elseif ( function_exists( 'get_option' ) ) {
			$to = sanitize_email( (string) get_option( 'admin_email' ) );
		}

		$url = '';
		if ( ! empty( $settings['autostop_webhook_url'] ) ) {
			$url = esc_url_raw( trim( (string) $settings['autostop_webhook_url'] ) );
		} elseif ( ! empty( $global['autostop_webhook_url'] ) ) {
			$url = esc_url_raw( trim( (string) $global['autostop_webhook_url'] ) );
		}
		$method = 'POST';
		if ( ! empty( $settings['autostop_webhook_method'] ) ) {
			$method = strtoupper( (string) $settings['autostop_webhook_method'] );
		} elseif ( ! empty( $global['autostop_webhook_method'] ) ) {
			$method = strtoupper( (string) $global['autostop_webhook_method'] );
		}
		if ( 'GET' !== $method ) {
			$method = 'POST';
		}

		$funnel_name  = $step->funnel && '' !== trim( (string) $step->funnel->name ) ? trim( (string) $step->funnel->name ) : __( 'Checkflow funnel', 'checkflow' );
		$variant_name = '' !== trim( (string) $variant->label ) ? trim( (string) $variant->label ) : (string) $variant->id;
		$subject      = ! empty( $settings['autostop_notify_subject'] ) ? trim( (string) $settings['autostop_notify_subject'] ) : sprintf(
			/* translators: %s variant name */
			__( 'Auto-stop declared a winner: %s', 'checkflow' ),
			$variant_name
		);

		$message = sprintf(
			/* translators: 1: funnel, 2: step, 3: variant, 4: views, 5: orders, 6: chance */
			__( "Funnel: %1\$s\nStep: %2\$s\nWinner: %3\$s\nViews: %4\$d\nOrders: %5\$d\nChance to be best: %6\$.4f\n", 'checkflow' ),
			$funnel_name,
			'' !== (string) $step->title ? (string) $step->title : (string) $step->key,
			$variant_name,
			isset( $record['views'] ) ? (int) $record['views'] : 0,
			isset( $record['orders'] ) ? (int) $record['orders'] : 0,
			isset( $record['chance'] ) ? (float) $record['chance'] : 0.0
		);

		if ( '' !== $to ) {
			wp_mail(
				$to,
				$subject,
				$message,
				array( 'Content-Type: text/plain; charset=UTF-8' )
			);
		}

		if ( '' !== $url ) {
			$payload = apply_filters(
				'checkflow_autostop_webhook_payload',
				array(
					'event'         => 'checkflow.autostop_winner',
					'funnel'        => $step->funnel ? $step->funnel->slug : '',
					'funnel_id'     => (int) $step->funnel_id,
					'step'          => $step->key,
					'step_id'       => (int) $step->id,
					'variant'       => $variant_name,
					'variant_id'    => (int) $variant->id,
					'views'         => isset( $record['views'] ) ? (int) $record['views'] : 0,
					'orders'        => isset( $record['orders'] ) ? (int) $record['orders'] : 0,
					'chance'        => isset( $record['chance'] ) ? (float) $record['chance'] : 0.0,
					'declared_at'   => isset( $record['declared_at_gmt'] ) ? (string) $record['declared_at_gmt'] : gmdate( 'Y-m-d H:i:s' ),
				),
				$step,
				$variant,
				$record
			);

			$body = wp_json_encode( $payload );
			$args = array(
				'timeout'  => 5,
				'blocking' => false,
				'headers'  => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'     => $body,
			);

			$dev = function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type();
			if ( $dev ) {
				add_filter( 'http_request_host_is_external', '__return_true' );
			}

			if ( 'GET' === $method ) {
				$response = wp_safe_remote_get(
					add_query_arg( array( 'checkflow_payload' => rawurlencode( (string) $body ) ), $url ),
					$args
				);
			} else {
				$response = wp_safe_remote_post( $url, $args );
			}

			if ( $dev ) {
				remove_filter( 'http_request_host_is_external', '__return_true' );
			}

			do_action( 'checkflow_autostop_webhook', $step, $variant, $record, $response );
		}

		do_action( 'checkflow_autostop_winner', $step, $variant, $record );
		do_action( 'checkflow_autostop_winner_declared', $step, $variant, $record );
	}

	/**
	 * Aliases for the notification method.
	 */
	public static function notify_winner( $step, $variant, $record = array() ) {
		self::notify_autostop_winner( $step, $variant, $record );
	}
	public static function send_autostop_notification( $step, $variant, $record = array() ) {
		self::notify_autostop_winner( $step, $variant, $record );
	}

	/**
	 * Stored auto-stop winner record for a step, if one has been declared.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array|null
	 */
	public static function auto_stop_winner_record( $step ) {
		if ( ! $step || empty( $step->settings['variant_autostop_winner'] ) || ! is_array( $step->settings['variant_autostop_winner'] ) ) {
			return null;
		}
		return $step->settings['variant_autostop_winner'];
	}

	/**
	 * Alias for the stored auto-stop winner record.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array|null
	 */
	public static function declared_winner( $step ) {
		return self::auto_stop_winner_record( $step );
	}

	/**
	 * Alias for the stored auto-stop winner record.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array|null
	 */
	public static function stored_winner( $step ) {
		return self::auto_stop_winner_record( $step );
	}

	/**
	 * Alias for the stored auto-stop winner record.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array|null
	 */
	public static function winner_record( $step ) {
		return self::auto_stop_winner_record( $step );
	}

	/**
	 * Days since the first event recorded for a step in the reporting window.
	 *
	 * @param Checkflow_Step $step Step.
	 * @param int            $days Reporting window.
	 * @return float
	 */
	protected static function runtime_days( $step, $days = 30 ) {
		$first = self::first_event_at( $step, $days );
		if ( '' === $first ) {
			return 0.0;
		}
		$timestamp = strtotime( $first . ' UTC' );
		if ( ! $timestamp ) {
			return 0.0;
		}
		return max( 0.0, ( time() - $timestamp ) / DAY_IN_SECONDS );
	}

	/**
	 * Earliest event timestamp for a step in the reporting window.
	 *
	 * @param Checkflow_Step $step Step.
	 * @param int            $days Reporting window.
	 * @return string
	 */
	protected static function first_event_at( $step, $days = 30 ) {
		global $wpdb;
		if ( ! $step || ! $step->id ) {
			return '';
		}
		$table   = Checkflow_Schema::table( 'events' );
		$params  = array( (int) $step->funnel_id, (int) $step->id, self::since( $days ) );
		$visible = self::visible_sql( $params );
		$value   = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN(created_at) FROM {$table} WHERE funnel_id = %d AND step_id = %d AND created_at >= %s AND {$visible}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Estimated whole days before an experiment can be auto-stopped.
	 *
	 * Accounts for the minimum runtime and for reaching 100 views on every
	 * variant at the traffic rate seen so far. Returns 0 when the experiment
	 * already satisfies both, or null when there is no traffic to estimate
	 * from.
	 *
	 * @param Checkflow_Step $step Step.
	 * @param int            $days Reporting window.
	 * @return int|null
	 */
	public static function days_until_winner( $step, $days = 30 ) {
		if ( ! $step || count( $step->variants() ) < 2 ) {
			return null;
		}
		$views = array();
		foreach ( $step->variants() as $variant ) {
			$views[] = 0;
		}
		$report = self::variants( $step, $days );
		$min_views = PHP_INT_MAX;
		$total_views = 0;
		foreach ( $report as $row ) {
			$min_views = min( $min_views, (int) $row['views'] );
			$total_views += (int) $row['views'];
		}
		if ( PHP_INT_MAX === $min_views ) {
			$min_views = 0;
		}
		$views_needed = max( 0, self::AUTOSTOP_VIEWS - $min_views );
		$runtime_remaining = max( 0, self::AUTOSTOP_MIN_DAYS - (int) floor( self::runtime_days( $step, $days ) ) );
		if ( $views_needed <= 0 && $runtime_remaining <= 0 ) {
			return 0;
		}
		$runtime = self::runtime_days( $step, $days );
		$rate = $runtime > 0 ? ( $total_views / $runtime ) : ( $total_views > 0 ? $total_views : 0.0 );
		if ( $rate <= 0 ) {
			return null;
		}
		$view_days = $views_needed > 0 ? (int) ceil( $views_needed / $rate ) : 0;
		return max( $runtime_remaining, $view_days );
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
