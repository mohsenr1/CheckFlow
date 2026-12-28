<?php
/**
 * WooCommerce integration: order stamping, redirects, email policy.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Checkflow stores its data in custom tables created by Checkflow_Schema.

/**
 * Bridges funnels with the WooCommerce order lifecycle.
 */
class Checkflow_Commerce {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'stamp_order' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'stamp_order' ), 10, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'record_order' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'record_order' ), 20, 1 );
		add_filter( 'woocommerce_get_checkout_order_received_url', array( __CLASS__, 'order_received_url' ), 20, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'apply_offer_prices' ), 98 );
		add_action( 'template_redirect', array( __CLASS__, 'persist_context' ), 2 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'sync_order_revenue' ), 20, 4 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'sync_order_revenue' ), 20, 2 );
	}

	/**
	 * Keep the active funnel/step in the WooCommerce session for AJAX requests.
	 *
	 * @return void
	 */
	public static function persist_context() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$funnel = Checkflow_Resolver::funnel();
		$step   = Checkflow_Resolver::step();
		if ( $funnel ) {
			WC()->session->set( 'checkflow_funnel_id', $funnel->id );
			WC()->session->set( 'checkflow_funnel', $funnel->slug );
		}
		if ( $step ) {
			WC()->session->set( 'checkflow_step_id', $step->id );
			WC()->session->set( 'checkflow_step_key', $step->key );
			$variant = Checkflow_Variants::for_step( $step );
			if ( $variant ) {
				WC()->session->set( 'checkflow_variant_id', $variant->id );
			}
		}
	}

	/**
	 * Attach funnel context to every order.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Posted data.
	 * @return void
	 */
	public static function stamp_order( $order, $data = array() ) {
		list( $funnel, $step ) = Checkflow_Auth::checkout_context();
		$variant = $step ? Checkflow_Variants::for_step( $step ) : null;

		$order->update_meta_data( '_checkflow_session', checkflow_sid() );
		if ( $funnel ) {
			$order->update_meta_data( '_checkflow_funnel_id', $funnel->id );
			$order->update_meta_data( '_checkflow_funnel', $funnel->slug );
		}
		if ( $step ) {
			$order->update_meta_data( '_checkflow_step_id', $step->id );
			$order->update_meta_data( '_checkflow_step', $step->key );
		}
		$variant_id = $variant ? (int) $variant->id : 0;
		if ( ! $step && ! $variant_id && function_exists( 'WC' ) && WC()->session ) {
			$variant_id = (int) WC()->session->get( 'checkflow_variant_id', 0 );
		}
		if ( $variant_id ) {
			$order->update_meta_data( '_checkflow_variant_id', $variant_id );
		}

		// Keep every step variant this visitor saw, so the order is attributed
		// to the landing, cart and offer tests as well as the checkout test.
		$variants = array();
		foreach ( (array) Checkflow_Variants::assignments() as $assigned_step => $assigned_variant ) {
			$assigned_step    = (int) $assigned_step;
			$assigned_variant = (int) $assigned_variant;
			if ( $assigned_step > 0 && $assigned_variant > 0 ) {
				$variants[ $assigned_step ] = $assigned_variant;
			}
		}
		if ( $step && $variant_id > 0 ) {
			$variants[ (int) $step->id ] = $variant_id;
		}
		if ( $variants ) {
			$order->update_meta_data( '_checkflow_variants', $variants );
		}
		if ( is_user_logged_in() ) {
			$order->update_meta_data( '_checkflow_auth', Checkflow_Auth::phone_verified() ? 'phone_verified' : 'account' );
		}
	}

	/**
	 * Record analytics for a placed order.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function record_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$funnel_id = (int) $order->get_meta( '_checkflow_funnel_id' );
		if ( ! $funnel_id ) {
			return;
		}
		$main_step_id = (int) $order->get_meta( '_checkflow_step_id' );
		$session_id   = (string) $order->get_meta( '_checkflow_session' );
		$value        = (float) $order->get_total();
		$source       = Checkflow_Attribution::source();
		Checkflow_Events::record(
			'order_created',
			array(
				'funnel_id'  => $funnel_id,
				'step_id'    => $main_step_id,
				'variant_id' => (int) $order->get_meta( '_checkflow_variant_id' ),
				'session_id' => $session_id,
				'value'      => $value,
				'currency'   => $order->get_currency(),
				'order_id'   => $order->get_id(),
				'source'     => $source,
			)
		);

		// One extra event per tested step keeps order totals counted once
		// (`order_created`) while every step gets its own conversion and
		// revenue numbers. Skip the main checkout step, which already owns
		// `order_created`, so the same order is never counted twice for it.
		$variants = $order->get_meta( '_checkflow_variants' );
		if ( is_array( $variants ) && $variants ) {
			foreach ( $variants as $step_id => $variant_id ) {
				$step_id    = (int) $step_id;
				$variant_id = (int) $variant_id;
				if ( $step_id <= 0 || $variant_id <= 0 || $step_id === $main_step_id ) {
					continue;
				}
				$step = Checkflow_Repository::get_step( $step_id );
				if ( ! $step || (int) $step->funnel_id !== $funnel_id || 'thankyou' === $step->type ) {
					continue;
				}
				Checkflow_Events::record(
					'variant_order',
					array(
						'funnel_id'  => $funnel_id,
						'step_id'    => $step_id,
						'variant_id' => $variant_id,
						'session_id' => $session_id,
						'value'      => $value,
						'currency'   => $order->get_currency(),
						'order_id'   => $order->get_id(),
						'source'     => $source,
					)
				);
			}
		}
	}

	/**
	 * Keep analytics revenue in sync with refunds and cancellations.
	 *
	 * @param int|WC_Order $order_id Order id or object.
	 * @param mixed        $old      Old status or refund id.
	 * @param string       $new      New status.
	 * @param WC_Order     $order    Order object (status changes).
	 * @return void
	 */
	public static function sync_order_revenue( $order_id, $old = '', $new = '', $order = null ) {
		if ( $order_id instanceof WC_Order ) {
			$order = $order_id;
		}
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( (int) $order_id );
		}
		if ( ! $order || ! $order->get_meta( '_checkflow_funnel_id' ) ) {
			return;
		}
		Checkflow_Events::update_order_revenue( $order->get_id(), self::net_revenue( $order ), $order->get_currency() );
	}

	/**
	 * Revenue still attributable to an order after refunds and cancellations.
	 *
	 * @param WC_Order $order Order.
	 * @return float
	 */
	protected static function net_revenue( $order ) {
		$status = $order->get_status();
		if ( in_array( $status, array( 'cancelled', 'refunded', 'failed', 'trash' ), true ) ) {
			return 0.0;
		}
		return max( 0.0, (float) $order->get_total() - (float) $order->get_total_refunded() );
	}

	/**
	 * Re-sync the recorded revenue of every order Checkflow has tracking for.
	 * Used by the admin repair action and after lifecycle logic changes.
	 *
	 * @return array{updated:int,missing:int}
	 */
	public static function repair_order_revenue() {
		global $wpdb;
		$table   = Checkflow_Schema::table( 'events' );
		$offset  = 0;
		$updated = 0;
		$missing = 0;

		do {
			$order_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT order_id FROM {$table} WHERE event IN ('order_created','variant_order') AND order_id > 0 ORDER BY order_id ASC LIMIT 200 OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$offset
				)
			);

			foreach ( (array) $order_ids as $order_id ) {
				$order = wc_get_order( (int) $order_id );
				if ( ! $order ) {
					$missing++;
					continue;
				}
				Checkflow_Events::update_order_revenue( $order->get_id(), self::net_revenue( $order ), $order->get_currency() );
				$updated++;
			}

			$offset += 200;
		} while ( count( (array) $order_ids ) === 200 );

		return array(
			'updated' => $updated,
			'missing' => $missing,
		);
	}

	/**
	 * Send buyers to the funnel thank-you step.
	 *
	 * @param string   $url   Order received URL.
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function order_received_url( $url, $order ) {
		$funnel_id = (int) $order->get_meta( '_checkflow_funnel_id' );
		$funnel    = $funnel_id ? Checkflow_Repository::get( $funnel_id ) : Checkflow_Resolver::funnel();
		if ( ! $funnel ) {
			return $url;
		}
		$step = $funnel->step_of_type( 'thankyou' );
		if ( ! $step ) {
			return $url;
		}
		if ( $step->page_id && (int) $step->page_id === (int) wc_get_page_id( 'checkout' ) ) {
			return $url;
		}
		return add_query_arg(
			array(
				'cf_funnel' => $funnel->slug,
				'cf_step'   => $step->key,
				'cf_order'  => $order->get_id(),
				'key'       => $order->get_order_key(),
			),
			$step->is_virtual() ? $step->base_url() : get_permalink( $step->page_id )
		);
	}

	/**
	 * Apply offer prices stored on pre-purchase offer cart lines.
	 *
	 * @param WC_Cart $cart Cart.
	 * @return void
	 */
	public static function apply_offer_prices( $cart ) {
		if ( ! $cart || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$prices = (array) WC()->session->get( 'checkflow_offer_prices', array() );
		if ( ! $prices ) {
			return;
		}
		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['checkflow_offer'] ) || empty( $item['data'] ) || ! is_object( $item['data'] ) ) {
				continue;
			}
			$product_id = (int) $item['product_id'];
			if ( isset( $prices[ $product_id ] ) ) {
				$item['data']->set_price( (float) $prices[ $product_id ] );
			}
		}
	}
}
