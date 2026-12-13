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
			'buyers'   => 0,
			'revenue'  => 0.0,
			'offers'   => 0,
		);
		foreach ( (array) $rows as $row ) {
			if ( 'visited' === $row->event || 'view' === $row->event ) {
				$totals['visitors'] = max( $totals['visitors'], (int) $row->visitors );
			}
			if ( 'order_created' === $row->event ) {
				$totals['orders']  = (int) $row->hits;
				$totals['buyers']  = (int) $row->visitors;
				$totals['revenue'] = (float) $row->revenue;
			}
			if ( 'offer_accepted' === $row->event ) {
				$totals['offers'] = (int) $row->hits;
			}
		}
		// Conversion is the share of visitors who bought, so count buying
		// sessions, not orders: one session with two orders must not push it
		// past 100%.
		$totals['conversion'] = $totals['visitors'] > 0 ? min( 100, ( $totals['buyers'] / $totals['visitors'] ) * 100 ) : 0;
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
					'buyers'   => 0,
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
					'buyers'  => 0,
					'revenue' => 0.0,
				);
			}
			if ( 'view' === $row->event ) {
				$report[ $step_id ]['views'] += (int) $row->visitors;
				$report[ $step_id ]['variants'][ $variant_id ]['views'] += (int) $row->visitors;
			}
			if ( 'order_created' === $row->event ) {
				$report[ $step_id ]['orders'] += (int) $row->hits;
				$report[ $step_id ]['buyers'] += (int) $row->visitors;
				$report[ $step_id ]['revenue'] += (float) $row->revenue;
				$report[ $step_id ]['variants'][ $variant_id ]['orders'] += (int) $row->hits;
				$report[ $step_id ]['variants'][ $variant_id ]['buyers'] += (int) $row->visitors;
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
					COUNT(DISTINCT CASE WHEN event = 'order_created' THEN session_id END) AS buyers,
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
			$buyers   = (int) $row->buyers;
			$report[] = array(
				'source'   => (string) $row->source,
				'visitors' => $visitors,
				'orders'   => $orders,
				'revenue'  => (float) $row->revenue,
				'cvr'      => $visitors > 0 ? min( 100, ( $buyers / $visitors ) * 100 ) : 0,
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
	 * Views are distinct sessions; orders are `order_created` hits.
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
			$table = Checkflow_Schema::table( 'events' );
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT variant_id,
						COUNT(DISTINCT CASE WHEN event = 'view' THEN session_id END) AS views,
						COUNT(DISTINCT CASE WHEN event = 'order_created' THEN session_id END) AS buyers,
						SUM(CASE WHEN event = 'order_created' THEN 1 ELSE 0 END) AS orders
					 FROM {$table} WHERE funnel_id = %d AND step_id = %d AND created_at >= %s GROUP BY variant_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(int) $step->funnel_id,
					(int) $step->id,
					self::since( $days )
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
				$declared = 0;
				if ( ! empty( $stored['declared_at_gmt'] ) ) {
					$declared = strtotime( (string) $stored['declared_at_gmt'] . ' UTC' );
				} elseif ( ! empty( $stored['declared_at'] ) ) {
					$declared = strtotime( (string) $stored['declared_at'] . ' UTC' );
				}
				if ( ! $declared || ( time() - $declared ) >= ( self::AUTOSTOP_MIN_DAYS * DAY_IN_SECONDS ) ) {
					foreach ( $step->variants() as $variant ) {
						if ( (int) $variant->id === (int) $stored['variant_id'] && Checkflow_Variants::is_scheduled_in( $variant ) ) {
							return $variant;
						}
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
		$table = Checkflow_Schema::table( 'events' );
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN(created_at) FROM {$table} WHERE funnel_id = %d AND step_id = %d AND created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $step->funnel_id,
				(int) $step->id,
				self::since( $days )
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
