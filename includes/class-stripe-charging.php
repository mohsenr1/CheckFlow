<?php
/**
 * Charges accepted post-purchase offers to the card a Stripe order was paid
 * with.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Off-session Stripe charging for the “Charge the saved payment method after
 * purchase” switch.
 *
 * The amount of the accepted offer is charged as a separate PaymentIntent
 * against the payment method the shopper already used for the order, so no
 * card details are collected again and no redirect is needed. Because the
 * shopper is not present, Stripe runs the payment off-session: a card that
 * requires authentication is declined instead of prompting.
 *
 * A store that runs its own gateway integration can remove this listener and
 * implement `checkflow_charge_upsell` itself, or filter
 * `checkflow_stripe_charge_enabled` to false.
 */
class Checkflow_Stripe_Charging {

	/**
	 * Overall state of the charge on the order.
	 *
	 * Values: requested, charged, processing, unknown, failed, unavailable.
	 */
	const META = '_checkflow_offer_charge';

	/**
	 * Per-offer record of every attempt.
	 */
	const RECORDS = '_checkflow_offer_charges';

	/**
	 * Stripe endpoint for a PaymentIntent.
	 */
	const API = 'https://api.stripe.com/v1/payment_intents';

	/**
	 * Currencies Stripe charges in whole units.
	 *
	 * @var string[]
	 */
	protected static $zero_decimal = array( 'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf' );

	/**
	 * Currencies Stripe charges in thousandths.
	 *
	 * @var string[]
	 */
	protected static $three_decimal = array( 'bhd', 'jod', 'kwd', 'omr', 'tnd' );

	/**
	 * Register the gateway listener.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'checkflow_charge_upsell', array( __CLASS__, 'charge' ), 10, 3 );
		add_action( 'checkflow_reconcile_offer_charges', array( __CLASS__, 'reconcile' ) );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
	}

	/**
	 * Keep the reconciliation sweep scheduled.
	 *
	 * Activation schedules it, but an install upgraded in place, or one whose
	 * cron events were cleared, would otherwise leave pending charges
	 * unchecked forever.
	 *
	 * @return void
	 */
	public static function ensure_schedule() {
		if ( ! wp_next_scheduled( 'checkflow_reconcile_offer_charges' ) ) {
			wp_schedule_event( time() + ( 15 * MINUTE_IN_SECONDS ), 'checkflow_fifteen_minutes', 'checkflow_reconcile_offer_charges' );
		}
	}

	/**
	 * Fifteen minute schedule used by the reconciliation sweep.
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
	 * Charge an accepted offer to the order's saved card.
	 *
	 * @param bool     $charge Whether the offer asked for a charge.
	 * @param WC_Order $order  Order.
	 * @param array    $offer  Offer.
	 * @return void
	 */
	public static function charge( $charge, $order, $offer ) {
		if ( ! $charge || ! is_a( $order, 'WC_Order' ) || empty( $offer['id'] ) ) {
			return;
		}

		/**
		 * Whether the bundled Stripe listener should charge this offer.
		 *
		 * @param bool     $enabled Whether to charge.
		 * @param WC_Order $order   Order.
		 * @param array    $offer   Offer.
		 */
		if ( ! apply_filters( 'checkflow_stripe_charge_enabled', true, $order, $offer ) ) {
			return;
		}

		$records = self::records( $order );
		$offer_id = (string) $offer['id'];
		if ( isset( $records[ $offer_id ] ) && in_array( $records[ $offer_id ]['status'], array( 'charged', 'processing', 'unknown' ), true ) ) {
			// The same offer was already charged; the idempotency key protects
			// the retry path, this protects the repeat path.
			return;
		}

		if ( ! self::is_stripe_order( $order ) ) {
			if ( Checkflow_WooPayments_Charging::is_woopayments_order( $order ) ) {
				return;
			}
			if ( Checkflow_PayPal_Charging::is_paypal_order( $order ) ) {
				return;
			}
			self::finish(
				$order,
				$offer,
				'unavailable',
				sprintf(
					/* translators: %s: payment method id */
					__( 'the order was paid with %s, which Checkflow cannot charge automatically.', 'checkflow' ),
					$order->get_payment_method() ? $order->get_payment_method() : __( 'an unsupported gateway', 'checkflow' )
				)
			);
			return;
		}

		if ( $order->needs_payment() ) {
			self::finish( $order, $offer, 'unavailable', __( 'the order has not been paid yet, so the saved card was not charged.', 'checkflow' ) );
			return;
		}

		$secret = self::secret_key();
		if ( '' === $secret ) {
			self::finish( $order, $offer, 'unavailable', __( 'the Stripe API secret key is not configured.', 'checkflow' ) );
			return;
		}

		$payment_method = self::payment_method_id( $order );
		if ( '' === $payment_method ) {
			self::finish( $order, $offer, 'failed', __( 'the order has no saved card to charge.', 'checkflow' ) );
			return;
		}

		$amount   = self::amount( $order, $offer );
		$currency = strtolower( (string) $order->get_currency() );
		$units    = self::minor_units( $amount, $currency );
		if ( $units <= 0 ) {
			self::finish( $order, $offer, 'failed', __( 'the offer amount is not chargeable in this currency.', 'checkflow' ) );
			return;
		}

		$params = array(
			'amount'         => $units,
			'currency'       => $currency,
			'payment_method' => $payment_method,
			'confirm'        => 'true',
			'off_session'    => 'true',
			'description'    => sprintf(
				/* translators: 1: order number, 2: offer title */
				__( 'Checkflow offer for order #%1$s: %2$s', 'checkflow' ),
				$order->get_order_number(),
				isset( $offer['title'] ) && '' !== (string) $offer['title'] ? $offer['title'] : $offer_id
			),
			'metadata'       => array(
				'checkflow_order' => (string) $order->get_id(),
				'checkflow_offer' => $offer_id,
			),
		);
		$customer = self::customer_id( $order );
		if ( '' !== $customer ) {
			$params['customer'] = $customer;
		}

		// A retry after a recorded failure needs a new key, otherwise Stripe
		// replays the declined PaymentIntent from its 24h cache. Any other
		// retry keeps the key, so a timeout cannot charge the card twice.
		$attempt = 1;
		if ( isset( $records[ $offer_id ]['attempt'] ) ) {
			$attempt = (int) $records[ $offer_id ]['attempt'] + ( isset( $records[ $offer_id ]['status'] ) && 'failed' === $records[ $offer_id ]['status'] ? 1 : 0 );
		}
		$idempotency = 'checkflow-upsell-' . $order->get_id() . '-' . $offer_id . ( $attempt > 1 ? '-' . $attempt : '' );

		$extra  = array(
			'attempt'     => $attempt,
			'idempotency' => $idempotency,
		);
		$result = self::request( $params, $idempotency, $secret );
		if ( is_wp_error( $result ) ) {
			$reason = $result->get_error_message();
			if ( $result->get_error_code() === 'checkflow_stripe_declined' ) {
				self::finish( $order, $offer, 'failed', $reason, $extra );
			} else {
				self::finish( $order, $offer, 'unknown', $reason, $extra );
			}
			return;
		}

		$status = isset( $result['status'] ) ? (string) $result['status'] : '';
		$extra['intent'] = isset( $result['id'] ) ? (string) $result['id'] : '';
		$extra['charge'] = isset( $result['latest_charge'] ) && is_string( $result['latest_charge'] ) ? $result['latest_charge'] : '';

		if ( 'succeeded' === $status ) {
			self::finish( $order, $offer, 'charged', '', $extra );
		} elseif ( in_array( $status, array( 'processing', 'requires_capture' ), true ) ) {
			self::finish( $order, $offer, 'processing', '', $extra );
		} else {
			self::finish( $order, $offer, 'failed', self::error_message( $result, $status ), $extra );
		}
	}

	/**
	 * Charge records for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function records( $order ) {
		$records = $order->get_meta( self::RECORDS );
		return is_array( $records ) ? $records : array();
	}

	/**
	 * Whether the order was paid through the WooCommerce Stripe Gateway.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_stripe_order( $order ) {
		$method = (string) $order->get_payment_method();
		if ( '' === $method ) {
			return false;
		}

		/**
		 * Gateway ids the bundled Stripe listener may charge.
		 *
		 * @param string[] $ids Gateway ids or id prefixes.
		 */
		$gateways = (array) apply_filters( 'checkflow_stripe_gateway_ids', array( 'stripe' ) );
		foreach ( $gateways as $gateway ) {
			$gateway = (string) $gateway;
			if ( '' !== $gateway && ( $method === $gateway || 0 === strpos( $method, $gateway . '_' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stripe secret key for the mode the store is in.
	 *
	 * The key comes from the WooCommerce Stripe Gateway settings so a store
	 * configures it once. A filter can override it for another Stripe account.
	 *
	 * @return string
	 */
	public static function secret_key() {
		$settings = get_option( 'woocommerce_stripe_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		$test     = ( isset( $settings['testmode'] ) && 'yes' === $settings['testmode'] );
		$key      = $test ? 'test_secret_key' : 'secret_key';
		$secret   = isset( $settings[ $key ] ) ? trim( (string) $settings[ $key ] ) : '';

		/**
		 * Filters the Stripe secret key Checkflow charges with.
		 *
		 * @param string $secret Secret key.
		 * @param bool   $test   Whether the gateway is in test mode.
		 */
		return (string) apply_filters( 'checkflow_stripe_secret_key', $secret, $test );
	}

	/**
	 * Whether the Stripe gateway is in test mode.
	 *
	 * @return bool
	 */
	public static function is_test_mode() {
		$settings = get_option( 'woocommerce_stripe_settings', array() );
		return is_array( $settings ) && isset( $settings['testmode'] ) && 'yes' === $settings['testmode'];
	}

	/**
	 * Payment method the order was paid with.
	 *
	 * The Stripe plugin stores the PaymentMethod id on the order; older orders
	 * only carry the customer's saved token.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function payment_method_id( $order ) {
		$source = (string) $order->get_meta( '_stripe_source_id' );
		if ( '' !== $source ) {
			return $source;
		}

		$customer = (int) $order->get_customer_id();
		if ( $customer && function_exists( 'WC_Payment_Tokens' ) ) {
			$tokens = \WC_Payment_Tokens::get_customer_tokens( $customer, $order->get_payment_method() );
			foreach ( (array) $tokens as $token ) {
				$value = (string) $token->get_token();
				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		return '';
	}

	/**
	 * Stripe customer id for the order.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function customer_id( $order ) {
		$customer = (string) $order->get_meta( '_stripe_customer_id' );
		if ( '' !== $customer && 0 === strpos( $customer, 'cus_' ) ) {
			return $customer;
		}
		$user_id = (int) $order->get_customer_id();
		if ( $user_id ) {
			$stored = (string) get_user_meta( $user_id, '_stripe_customer_id', true );
			if ( '' !== $stored ) {
				return $stored;
			}
		}
		return '';
	}

	/**
	 * The amount actually added to the order by the offer.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $offer Offer.
	 * @return float
	 */
	public static function amount( $order, $offer ) {
		$offer_id = isset( $offer['id'] ) ? (string) $offer['id'] : '';
		foreach ( $order->get_items() as $item ) {
			if ( '' !== $offer_id && (string) $item->get_meta( '_checkflow_offer' ) === $offer_id ) {
				return (float) $item->get_total() + (float) $item->get_total_tax();
			}
		}
		$quantity = isset( $offer['quantity'] ) ? max( 1, (int) $offer['quantity'] ) : 1;
		return (float) ( isset( $offer['price'] ) ? $offer['price'] : 0 ) * $quantity;
	}

	/**
	 * Convert a decimal amount to Stripe's smallest unit.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return int
	 */
	public static function minor_units( $amount, $currency ) {
		$currency = strtolower( (string) $currency );
		if ( in_array( $currency, self::$zero_decimal, true ) ) {
			return (int) round( (float) $amount );
		}
		if ( in_array( $currency, self::$three_decimal, true ) ) {
			return (int) round( (float) $amount * 1000 );
		}
		return (int) round( (float) $amount * 100 );
	}

	/**
	 * POST a PaymentIntent to Stripe.
	 *
	 * @param array  $params        Request parameters.
	 * @param string $idempotency   Idempotency key.
	 * @param string $secret        Secret key.
	 * @return array|WP_Error
	 */
	public static function request( $params, $idempotency, $secret ) {
		$response = wp_remote_post(
			self::API,
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => array(
					'Authorization'   => 'Bearer ' . $secret,
					'Content-Type'    => 'application/x-www-form-urlencoded',
					'Idempotency-Key' => $idempotency,
					'User-Agent'      => 'Checkflow/' . CHECKFLOW_VERSION,
				),
				'body'        => http_build_query( $params, '', '&' ),
			)
		);

		return self::parse( $response );
	}

	/**
	 * Read a PaymentIntent from Stripe.
	 *
	 * @param string $intent PaymentIntent id.
	 * @param string $secret Secret key.
	 * @return array|WP_Error
	 */
	public static function retrieve( $intent, $secret ) {
		$response = wp_remote_get(
			self::API . '/' . rawurlencode( (string) $intent ),
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $secret,
					'User-Agent'    => 'Checkflow/' . CHECKFLOW_VERSION,
				),
			)
		);

		return self::parse( $response );
	}

	/**
	 * Turn a Stripe HTTP response into the decoded body or an error.
	 *
	 * @param array|WP_Error $response HTTP response.
	 * @return array|WP_Error
	 */
	protected static function parse( $response ) {
		// A network error (timeout, DNS, TLS) leaves it unknowable whether Stripe
		// processed the request, so it keeps its own code: the caller must not
		// treat it as a decline.
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'checkflow_stripe_http',
				sprintf(
					/* translators: %s: error message */
					__( 'Stripe could not be reached: %s', 'checkflow' ),
					$response->get_error_message()
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			return new WP_Error(
				'checkflow_stripe_response',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Stripe returned HTTP %d.', 'checkflow' ),
					$code
				)
			);
		}

		if ( $code >= 400 || isset( $body['error'] ) ) {
			$message = isset( $body['error']['message'] ) ? (string) $body['error']['message'] : '';
			if ( '' === $message ) {
				$message = sprintf(
					/* translators: %d: HTTP status code */
					__( 'Stripe returned HTTP %d.', 'checkflow' ),
					$code
				);
			}
			// 4xx is Stripe refusing the payment (a decline); 5xx, or a body we
			// cannot read, may have been processed before the failure.
			$refused = $code >= 400 && $code < 500;
			return new WP_Error( $refused ? 'checkflow_stripe_declined' : 'checkflow_stripe_error', $message );
		}

		return $body;
	}

	/**
	 * Settle charges Stripe left in the processing state.
	 *
	 * A PaymentIntent that returns `processing`, or whose request ended in an
	 * ambiguous way, is checked again here. When Stripe reports it succeeded
	 * the order is marked charged and keeps the extra item; when the intent ends
	 * in a state that cannot complete, the offer is removed from the order and
	 * the charge is recorded as failed, so nothing stays pending forever.
	 *
	 * The scheduler runs this every fifteen minutes. A store with WP-Cron
	 * disabled has no sweep, so Checkflow → Health also has a button that runs
	 * it on demand.
	 *
	 * @param bool $force Run even when a sweep holds the lock, for a manual run.
	 * @return int Number of offers settled.
	 */
	public static function reconcile( $force = false ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$secret = self::secret_key();
		if ( '' === $secret ) {
			return 0;
		}
		if ( ! $force && get_transient( 'checkflow_offer_reconcile_lock' ) ) {
			return 0;
		}
		set_transient( 'checkflow_offer_reconcile_lock', 1, 5 * MINUTE_IN_SECONDS );

		$settled = 0;
		try {
			// "unknown" is an attempt whose request never got a definite answer
			// (timeout, 5xx): Stripe may have charged the card, so the intent is
			// looked up instead of the offer being taken away.
			$orders = self::pending_orders();

			foreach ( $orders as $order ) {
				if ( ! is_a( $order, 'WC_Order' ) || ! in_array( (string) $order->get_meta( self::META ), array( 'processing', 'unknown' ), true ) ) {
					continue;
				}
				if ( ! self::is_stripe_order( $order ) ) {
					continue;
				}
				foreach ( self::records( $order ) as $offer_id => $record ) {
					if ( ! is_array( $record ) || ! in_array( isset( $record['status'] ) ? (string) $record['status'] : '', array( 'processing', 'unknown' ), true ) ) {
						continue;
					}
					if ( isset( $record['gateway'] ) && in_array( $record['gateway'], array( 'woopayments', 'paypal' ), true ) ) {
						continue;
					}
					$intent = isset( $record['intent'] ) ? (string) $record['intent'] : '';

					if ( '' === $intent ) {
						if ( 'unknown' === (string) $record['status'] && ! empty( $record['idempotency'] ) ) {
							// The request may still have reached Stripe: replaying it
							// with the same key returns the original PaymentIntent
							// instead of charging the card a second time.
							$result = self::request( self::replay_params( $order, $offer_id, $record ), (string) $record['idempotency'], $secret );
							if ( is_wp_error( $result ) ) {
								continue;
							}
						} else {
							continue;
						}
					} else {
						$result = self::retrieve( $intent, $secret );
						if ( is_wp_error( $result ) ) {
							continue;
						}
					}
					$state = isset( $result['status'] ) ? (string) $result['status'] : '';
					if ( 'succeeded' !== $state && ! in_array( $state, array( 'canceled', 'requires_payment_method', 'requires_action', 'requires_confirmation' ), true ) ) {
						// Still processing, or authorized but not captured: leave it
						// for the next sweep instead of guessing.
						continue;
					}

					$offer = array(
						'id'       => (string) $offer_id,
						'title'    => self::offer_title( $order, $offer_id ),
						'price'    => isset( $record['amount'] ) ? (float) $record['amount'] : 0,
						'quantity' => 1,
					);
					$extra = array(
						'intent'  => '' !== $intent ? $intent : ( isset( $result['id'] ) ? (string) $result['id'] : '' ),
						'charge'  => isset( $result['latest_charge'] ) && is_string( $result['latest_charge'] ) ? $result['latest_charge'] : ( isset( $record['charge'] ) ? (string) $record['charge'] : '' ),
						'attempt' => isset( $record['attempt'] ) ? (int) $record['attempt'] : 1,
						'settled' => time(),
					);

					if ( 'succeeded' === $state ) {
						self::finish( $order, $offer, 'charged', '', $extra );
					} else {
						Checkflow_Offers::rollback( $order, $offer_id );
						self::finish( $order, $offer, 'failed', self::error_message( $result, $state ), $extra );
					}
					$settled++;
				}
			}
		} finally {
			delete_transient( 'checkflow_offer_reconcile_lock' );
		}

		return $settled;
	}

	/**
	 * Orders with an offer charge waiting to be settled.
	 *
	 * The scheduled sweep and the manual run on the Health screen read the same
	 * set, so both settle what the order notes promise to settle.
	 *
	 * @return WC_Order[]
	 */
	public static function pending_orders() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		return (array) wc_get_orders(
			array(
				'limit'      => 25,
				'type'       => 'shop_order',
				'meta_query' => array(
					array(
						'key'     => self::META,
						'value'   => array( 'processing', 'unknown' ),
						'compare' => 'IN',
					),
				),
				'orderby'    => 'date',
				'order'      => 'ASC',
			)
		);
	}

	/**
	 * How many offer charges are waiting to be settled.
	 *
	 * Counts attempts, not orders: one order can carry several pending offers.
	 *
	 * @return int
	 */
	public static function pending_count() {
		$count = 0;
		foreach ( self::pending_orders() as $order ) {
			if ( ! is_a( $order, 'WC_Order' ) ) {
				continue;
			}
			foreach ( self::records( $order ) as $record ) {
				if ( is_array( $record ) && in_array( isset( $record['status'] ) ? (string) $record['status'] : '', array( 'processing', 'unknown' ), true ) ) {
					$count++;
				}
			}
		}
		return $count;
	}

	/**
	 * PaymentIntent parameters for replaying an ambiguous attempt.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @param array    $record   Charge record.
	 * @return array
	 */
	protected static function replay_params( $order, $offer_id, $record ) {
		$params = array(
			'amount'         => self::minor_units( isset( $record['amount'] ) ? (float) $record['amount'] : 0, $order->get_currency() ),
			'currency'       => strtolower( (string) $order->get_currency() ),
			'confirm'        => 'true',
			'off_session'    => 'true',
			'description'    => sprintf(
				/* translators: 1: order number, 2: offer title */
				__( 'Checkflow offer for order #%1$s: %2$s', 'checkflow' ),
				$order->get_order_number(),
				$offer_id
			),
			'metadata'       => array(
				'checkflow_order' => (string) $order->get_id(),
				'checkflow_offer' => (string) $offer_id,
			),
		);
		$payment_method = self::payment_method_id( $order );
		if ( '' !== $payment_method ) {
			$params['payment_method'] = $payment_method;
		}
		$customer = self::customer_id( $order );
		if ( '' !== $customer ) {
			$params['customer'] = $customer;
		}
		return $params;
	}

	/**
	 * Name of the line item added for an offer, when it is still there.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @return string
	 */
	protected static function offer_title( $order, $offer_id ) {
		foreach ( $order->get_items() as $item ) {
			if ( (string) $item->get_meta( '_checkflow_offer' ) === (string) $offer_id ) {
				return (string) $item->get_name();
			}
		}
		return '';
	}

	/**
	 * Human message for a PaymentIntent that did not succeed.
	 *
	 * @param array  $result Intent.
	 * @param string $status Intent status.
	 * @return string
	 */
	protected static function error_message( $result, $status ) {
		if ( isset( $result['error']['message'] ) ) {
			return (string) $result['error']['message'];
		}
		if ( isset( $result['last_payment_error']['message'] ) ) {
			return (string) $result['last_payment_error']['message'];
		}
		if ( 'requires_action' === $status ) {
			return __( 'the card needs the shopper to authenticate the payment, which is not possible after checkout.', 'checkflow' );
		}
		return sprintf(
			/* translators: %s: PaymentIntent status */
			__( 'Stripe left the payment in the "%s" state.', 'checkflow' ),
			'' !== $status ? $status : 'unknown'
		);
	}

	/**
	 * Record the outcome on the order.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $offer   Offer.
	 * @param string   $status  charged, processing, failed or unavailable.
	 * @param string   $message Reason for anything but a charge.
	 * @param array    $extra   Intent ids.
	 * @return void
	 */
	protected static function finish( $order, $offer, $status, $message = '', $extra = array() ) {
		$offer_id = (string) $offer['id'];
		$records  = self::records( $order );
		$entry    = array_merge(
			array(
				'status'   => $status,
				'amount'   => self::amount( $order, $offer ),
				'currency' => $order->get_currency(),
				'message'  => $message,
				'intent'   => '',
				'charge'   => '',
				'gateway'  => 'stripe',
				'test'     => self::is_test_mode(),
				'time'     => time(),
			),
			$extra
		);

		$records[ $offer_id ] = $entry;
		$order->update_meta_data( self::RECORDS, $records );
		$order->update_meta_data( self::META, $status );
		$order->add_order_note( self::note( $order, $offer, $entry ) );
		$order->save();

		if ( 'charged' === $status ) {
			/**
			 * Fires after an offer was charged successfully.
			 *
			 * @param WC_Order $order Order.
			 * @param array    $offer Offer.
			 * @param array    $entry Charge record.
			 */
			do_action( 'checkflow_upsell_charged', $order, $offer, $entry );
		} elseif ( 'failed' === $status ) {
			checkflow_log(
				sprintf(
					/* translators: 1: order id, 2: offer id, 3: reason */
					__( 'Stripe could not charge offer %2$s on order %1$d: %3$s', 'checkflow' ),
					$order->get_id(),
					$offer_id,
					$message
				),
				'error'
			);
			/**
			 * Fires after an offer charge failed.
			 *
			 * @param WC_Order $order Order.
			 * @param array    $offer Offer.
			 * @param array    $entry Charge record.
			 */
			do_action( 'checkflow_upsell_charge_failed', $order, $offer, $entry );
		}
	}

	/**
	 * Order note describing one attempt.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $offer Offer.
	 * @param array    $entry Charge record.
	 * @return string
	 */
	protected static function note( $order, $offer, $entry ) {
		$title = isset( $offer['title'] ) && '' !== (string) $offer['title'] ? $offer['title'] : (string) $offer['id'];
		$money = html_entity_decode(
			wp_strip_all_tags(
				wc_price(
					$entry['amount'],
					array( 'currency' => $order->get_currency() )
				)
			),
			ENT_QUOTES,
			'UTF-8'
		);

		if ( 'charged' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title, 3: charge id, 4: mode */
				__( 'Stripe charged %1$s for offer "%2$s" (charge %3$s, %4$s).', 'checkflow' ),
				$money,
				$title,
				'' !== $entry['charge'] ? $entry['charge'] : $entry['intent'],
				$entry['test'] ? __( 'test mode', 'checkflow' ) : __( 'live mode', 'checkflow' )
			);
		}
		if ( 'processing' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title */
				__( 'Stripe is still processing the %1$s charge for offer "%2$s".', 'checkflow' ),
				$money,
				$title
			);
		}
		if ( 'failed' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title, 3: reason */
				__( 'Stripe could not charge %1$s for offer "%2$s": %3$s The offer was removed from the order.', 'checkflow' ),
				$money,
				$title,
				$entry['message']
			);
		}
		if ( 'unknown' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title, 3: reason */
				__( 'The Stripe request for %1$s on offer "%2$s" got no answer (%3$s), so the card may or may not have been charged. The offer stays on the order while Checkflow looks the payment up; do not charge it manually until Checkflow has settled it.', 'checkflow' ),
				$money,
				$title,
				$entry['message']
			);
		}
		return sprintf(
			/* translators: 1: offer title, 2: reason */
			__( 'Offer "%1$s" was not charged automatically: %2$s', 'checkflow' ),
			$title,
			$entry['message']
		);
	}
}
