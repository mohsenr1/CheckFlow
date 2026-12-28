<?php
/**
 * Charges accepted post-purchase offers to the card a WooPayments order was
 * paid with.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Off-session WooPayments charging for the “Charge the saved payment method
 * after purchase” switch.
 *
 * The amount of the accepted offer is charged as a separate PaymentIntent
 * through WooPayments against the payment method the shopper already used for
 * the order. Because the shopper is not present, WooPayments runs the payment
 * off-session: a card that requires authentication is declined instead of
 * prompting.
 *
 * The outcome uses the same order meta, rollback and order notes as the Stripe
 * listener, so the offer editor, the shopper notice and the reconciliation
 * sweep treat both gateways the same way.
 */
class Checkflow_WooPayments_Charging {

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
	 * Register the gateway listener.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'checkflow_charge_upsell', array( __CLASS__, 'charge' ), 10, 3 );
		add_action( 'checkflow_reconcile_offer_charges', array( __CLASS__, 'reconcile' ) );
	}

	/**
	 * Charge an accepted offer to the order's saved WooPayments card.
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
		 * Whether the bundled WooPayments listener should charge this offer.
		 *
		 * @param bool     $enabled Whether to charge.
		 * @param WC_Order $order   Order.
		 * @param array    $offer   Offer.
		 */
		if ( ! apply_filters( 'checkflow_woopayments_charge_enabled', true, $order, $offer ) ) {
			return;
		}

		$records  = self::records( $order );
		$offer_id = (string) $offer['id'];
		if ( isset( $records[ $offer_id ] ) && in_array( $records[ $offer_id ]['status'], array( 'charged', 'processing', 'unknown' ), true ) ) {
			return;
		}

		// Other gateways are handled by their own listener; the Stripe listener
		// records an unavailable outcome for gateways no bundled listener owns.
		if ( ! self::is_woopayments_order( $order ) ) {
			return;
		}

		if ( $order->needs_payment() ) {
			self::finish( $order, $offer, 'unavailable', __( 'the order has not been paid yet, so the saved card was not charged.', 'checkflow' ) );
			return;
		}

		$payment_method = self::payment_method_id( $order );
		if ( '' === $payment_method ) {
			self::finish( $order, $offer, 'failed', __( 'the order has no saved card to charge.', 'checkflow' ) );
			return;
		}

		$customer = self::customer_id( $order );
		if ( '' === $customer ) {
			self::finish( $order, $offer, 'failed', __( 'the order has no WooPayments customer to charge.', 'checkflow' ) );
			return;
		}

		$amount   = Checkflow_Stripe_Charging::amount( $order, $offer );
		$currency = strtolower( (string) $order->get_currency() );
		$units    = Checkflow_Stripe_Charging::minor_units( $amount, $currency );
		if ( $units <= 0 ) {
			self::finish( $order, $offer, 'failed', __( 'the offer amount is not chargeable in this currency.', 'checkflow' ) );
			return;
		}

		$params = self::intent_params(
			$order,
			$offer_id,
			isset( $offer['title'] ) && '' !== (string) $offer['title'] ? (string) $offer['title'] : $offer_id,
			array(
				'amount'         => $units,
				'payment_method' => $payment_method,
				'customer'       => $customer,
			)
		);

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
		$result = self::request_charge( $params, $idempotency, $order, $offer );
		if ( is_wp_error( $result ) ) {
			$reason = $result->get_error_message();
			if ( in_array( $result->get_error_code(), array( 'checkflow_woopayments_declined', 'checkflow_woopayments_unavailable' ), true ) ) {
				$status = 'checkflow_woopayments_unavailable' === $result->get_error_code() ? 'unavailable' : 'failed';
				self::finish( $order, $offer, $status, $reason, $extra );
			} else {
				self::finish( $order, $offer, 'unknown', $reason, $extra );
			}
			return;
		}

		$status = isset( $result['status'] ) ? (string) $result['status'] : '';
		$extra['intent'] = isset( $result['id'] ) ? (string) $result['id'] : '';
		$extra['charge'] = isset( $result['charge'] ) ? (string) $result['charge'] : '';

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
	 * Whether the order was paid through WooPayments.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_woopayments_order( $order ) {
		$method = (string) $order->get_payment_method();
		if ( '' === $method ) {
			return false;
		}

		/**
		 * Gateway ids the bundled WooPayments listener may charge.
		 *
		 * @param string[] $ids Gateway ids or id prefixes.
		 */
		$gateways = (array) apply_filters( 'checkflow_woopayments_gateway_ids', array( 'woocommerce_payments' ) );
		foreach ( $gateways as $gateway ) {
			$gateway = (string) $gateway;
			if ( '' !== $gateway && ( $method === $gateway || 0 === strpos( $method, $gateway . '_' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the WooPayments request classes are loaded.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return class_exists( '\WCPay\Core\Server\Request\Create_And_Confirm_Intention' );
	}

	/**
	 * Payment method the order was paid with.
	 *
	 * WooPayments stores the PaymentMethod id on the order; older orders only
	 * carry the customer's saved token.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function payment_method_id( $order ) {
		$source = (string) $order->get_meta( '_payment_method_id' );
		if ( '' !== $source ) {
			return $source;
		}

		$customer = (int) $order->get_customer_id();
		if ( ! $customer || ! function_exists( 'WC_Payment_Tokens' ) ) {
			return '';
		}
		$gateways = array_unique(
			array_merge(
				array( (string) $order->get_payment_method(), 'woocommerce_payments' ),
				(array) apply_filters( 'checkflow_woopayments_gateway_ids', array( 'woocommerce_payments' ) )
			)
		);
		foreach ( $gateways as $gateway ) {
			if ( '' === (string) $gateway ) {
				continue;
			}
			$tokens = \WC_Payment_Tokens::get_customer_tokens( $customer, (string) $gateway );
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
	 * WooPayments customer id for the order.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function customer_id( $order ) {
		$customer = (string) $order->get_meta( '_stripe_customer_id' );
		if ( '' === $customer ) {
			$user_id = (int) $order->get_customer_id();
			if ( $user_id ) {
				foreach ( array( '_wcpay_customer_id_live', '_wcpay_customer_id_test', '_wcpay_customer_id' ) as $key ) {
					$stored = (string) get_user_meta( $user_id, $key, true );
					if ( '' !== $stored ) {
						$customer = $stored;
						break;
					}
				}
			}
		}

		/**
		 * Filters the WooPayments customer id Checkflow charges against.
		 *
		 * @param string   $customer Customer id.
		 * @param WC_Order $order    Order.
		 */
		return (string) apply_filters( 'checkflow_woopayments_customer_id', $customer, $order );
	}

	/**
	 * Whether the order was paid in WooPayments test mode.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_test_mode( $order = null ) {
		if ( is_a( $order, 'WC_Order' ) ) {
			$stored = (string) $order->get_meta( '_wcpay_mode' );
			if ( '' !== $stored ) {
				return in_array( strtolower( $stored ), array( 'test', 'test_mode' ), true );
			}
		}
		if ( class_exists( '\WC_Payments' ) && method_exists( '\WC_Payments', 'mode' ) ) {
			$mode = \WC_Payments::mode();
			if ( is_object( $mode ) && method_exists( $mode, 'is_test' ) ) {
				return (bool) $mode->is_test();
			}
		}
		return false;
	}

	/**
	 * Normalized PaymentIntent parameters shared by charge and replay.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @param string   $title    Offer title.
	 * @param array    $overrides Amount, payment method and customer.
	 * @return array
	 */
	protected static function intent_params( $order, $offer_id, $title, $overrides = array() ) {
		$amount   = isset( $overrides['amount'] ) ? (int) $overrides['amount'] : 0;
		$currency = strtolower( (string) $order->get_currency() );
		$params   = array(
			'amount'         => $amount,
			'currency'       => $currency,
			'off_session'    => true,
			'confirm'        => true,
			'description'    => sprintf(
				/* translators: 1: order number, 2: offer title */
				__( 'Checkflow offer for order #%1$s: %2$s', 'checkflow' ),
				$order->get_order_number(),
				$title
			),
			'metadata'       => array(
				'order_id'        => (string) $order->get_id(),
				'order_number'    => (string) $order->get_order_number(),
				'order_key'       => (string) $order->get_order_key(),
				'site_url'        => esc_url_raw( get_site_url() ),
				'checkflow_order' => (string) $order->get_id(),
				'checkflow_offer' => (string) $offer_id,
			),
		);
		if ( ! empty( $overrides['payment_method'] ) ) {
			$params['payment_method'] = (string) $overrides['payment_method'];
		}
		if ( ! empty( $overrides['customer'] ) ) {
			$params['customer'] = (string) $overrides['customer'];
		}
		return $params;
	}

	/**
	 * Create and confirm a PaymentIntent through WooPayments.
	 *
	 * @param array    $params      Normalized intent parameters.
	 * @param string   $idempotency Idempotency key.
	 * @param WC_Order $order       Order.
	 * @param array    $offer       Offer.
	 * @return array|WP_Error Normalized result.
	 */
	protected static function request_charge( $params, $idempotency, $order, $offer ) {
		/**
		 * Short-circuit the WooPayments charge request.
		 *
		 * Return a normalized result array, a WP_Error, or null to use the
		 * WooPayments API client.
		 *
		 * @param null|array|WP_Error $result      Result to use.
		 * @param array               $params      Intent parameters.
		 * @param string              $idempotency Idempotency key.
		 * @param WC_Order            $order       Order.
		 * @param array               $offer       Offer.
		 */
		$override = apply_filters( 'checkflow_woopayments_create_intent', null, $params, $idempotency, $order, $offer );
		if ( null !== $override ) {
			return self::normalize_result( $override );
		}

		if ( ! self::is_available() ) {
			return new WP_Error( 'checkflow_woopayments_unavailable', __( 'WooPayments is not active, so the saved card was not charged.', 'checkflow' ) );
		}

		try {
			$class   = '\WCPay\Core\Server\Request\Create_And_Confirm_Intention';
			$request = $class::create();
			$request->set_amount( (int) $params['amount'] );
			$request->set_currency_code( (string) $params['currency'] );
			if ( ! empty( $params['payment_method'] ) ) {
				$request->set_payment_method( (string) $params['payment_method'] );
			}
			if ( ! empty( $params['customer'] ) ) {
				$request->set_customer( (string) $params['customer'] );
			}
			$request->set_metadata( (array) $params['metadata'] );
			$request->set_off_session( true );

			$headers_filter = function ( $headers ) use ( $idempotency ) {
				if ( empty( $headers['Idempotency-Key'] ) ) {
					$headers['Idempotency-Key'] = $idempotency;
				}
				return $headers;
			};
			add_filter( 'wcpay_api_request_headers', $headers_filter, 99 );
			try {
				$intent = $request->send();
			} finally {
				remove_filter( 'wcpay_api_request_headers', $headers_filter, 99 );
			}
			return self::normalize_result( $intent );
		} catch ( \Throwable $e ) {
			$http     = method_exists( $e, 'get_http_code' ) ? (int) $e->get_http_code() : 0;
			$type     = method_exists( $e, 'get_error_type' ) ? (string) $e->get_error_type() : '';
			$declined = ( $http >= 400 && $http < 500 ) || 'card_error' === $type;
			return new WP_Error( $declined ? 'checkflow_woopayments_declined' : 'checkflow_woopayments_error', $e->getMessage() );
		}
	}

	/**
	 * Read a PaymentIntent back from WooPayments.
	 *
	 * @param string $intent_id PaymentIntent id.
	 * @return array|WP_Error Normalized result.
	 */
	protected static function retrieve_intent( $intent_id ) {
		/**
		 * Short-circuit the WooPayments intent lookup.
		 *
		 * Return a normalized result array, a WP_Error, or null to use the
		 * WooPayments API client.
		 *
		 * @param null|array|WP_Error $result    Result to use.
		 * @param string              $intent_id PaymentIntent id.
		 */
		$override = apply_filters( 'checkflow_woopayments_retrieve_intent', null, $intent_id );
		if ( null !== $override ) {
			return self::normalize_result( $override );
		}

		try {
			if ( class_exists( '\WC_Payments' ) && method_exists( '\WC_Payments', 'get_payments_api_client' ) ) {
				$client = \WC_Payments::get_payments_api_client();
				if ( is_object( $client ) && method_exists( $client, 'get_intent' ) ) {
					return self::normalize_result( $client->get_intent( $intent_id ) );
				}
			}
			$class = '\WCPay\Core\Server\Request\Get_Intention';
			if ( class_exists( $class ) ) {
				$request = $class::create( $intent_id );
				return self::normalize_result( $request->send() );
			}
		} catch ( \Throwable $e ) {
			return new WP_Error( 'checkflow_woopayments_error', $e->getMessage() );
		}
		return new WP_Error( 'checkflow_woopayments_unavailable', __( 'WooPayments is not active.', 'checkflow' ) );
	}

	/**
	 * Turn an intent object or response array into the normalized result.
	 *
	 * @param mixed $result Intent object or array.
	 * @return array|WP_Error
	 */
	protected static function normalize_result( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( is_object( $result ) ) {
			if ( ! method_exists( $result, 'get_status' ) ) {
				return new WP_Error( 'checkflow_woopayments_error', __( 'WooPayments returned an unexpected response.', 'checkflow' ) );
			}
			$charge = method_exists( $result, 'get_charge' ) ? $result->get_charge() : null;
			$charge_id = '';
			if ( is_object( $charge ) && method_exists( $charge, 'get_id' ) ) {
				$charge_id = (string) $charge->get_id();
			} elseif ( is_array( $charge ) && isset( $charge['id'] ) ) {
				$charge_id = (string) $charge['id'];
			}
			$error = method_exists( $result, 'get_last_payment_error' ) ? $result->get_last_payment_error() : array();
			return array(
				'id'                 => method_exists( $result, 'get_id' ) ? (string) $result->get_id() : '',
				'status'             => (string) $result->get_status(),
				'charge'             => $charge_id,
				'last_payment_error' => is_array( $error ) ? $error : array(),
			);
		}
		if ( is_array( $result ) ) {
			$charge = '';
			if ( isset( $result['latest_charge'] ) && is_string( $result['latest_charge'] ) ) {
				$charge = $result['latest_charge'];
			} elseif ( isset( $result['charge'] ) && is_string( $result['charge'] ) ) {
				$charge = $result['charge'];
			}
			return array(
				'id'                 => isset( $result['id'] ) ? (string) $result['id'] : '',
				'status'             => isset( $result['status'] ) ? (string) $result['status'] : '',
				'charge'             => $charge,
				'last_payment_error' => isset( $result['last_payment_error'] ) && is_array( $result['last_payment_error'] ) ? $result['last_payment_error'] : array(),
				'error'              => isset( $result['error'] ) && is_array( $result['error'] ) ? $result['error'] : array(),
			);
		}
		return new WP_Error( 'checkflow_woopayments_error', __( 'WooPayments returned an unexpected response.', 'checkflow' ) );
	}

	/**
	 * Settle charges WooPayments left in the processing state.
	 *
	 * Behaves like the Stripe sweep: a succeeded intent keeps the offer, while
	 * an intent that can no longer complete removes the offer, restores the
	 * order total and records the reason.
	 *
	 * @param bool $force Run even when a sweep holds the lock, for a manual run.
	 * @return int Number of offers settled.
	 */
	public static function reconcile( $force = false ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		if ( ! $force && get_transient( 'checkflow_woopayments_reconcile_lock' ) ) {
			return 0;
		}
		set_transient( 'checkflow_woopayments_reconcile_lock', 1, 5 * MINUTE_IN_SECONDS );

		$settled = 0;
		try {
			$orders = Checkflow_Stripe_Charging::pending_orders();

			foreach ( $orders as $order ) {
				if ( ! is_a( $order, 'WC_Order' ) || ! in_array( (string) $order->get_meta( self::META ), array( 'processing', 'unknown' ), true ) ) {
					continue;
				}
				foreach ( self::records( $order ) as $offer_id => $record ) {
					if ( ! is_array( $record ) || ! in_array( isset( $record['status'] ) ? (string) $record['status'] : '', array( 'processing', 'unknown' ), true ) ) {
						continue;
					}
					$gateway = isset( $record['gateway'] ) ? (string) $record['gateway'] : '';
					if ( 'woopayments' !== $gateway && ! ( '' === $gateway && self::is_woopayments_order( $order ) ) ) {
						continue;
					}
					if ( ! self::is_woopayments_order( $order ) ) {
						continue;
					}

					$intent = isset( $record['intent'] ) ? (string) $record['intent'] : '';
					$offer  = array(
						'id'       => (string) $offer_id,
						'title'    => self::offer_title( $order, $offer_id ),
						'price'    => isset( $record['amount'] ) ? (float) $record['amount'] : 0,
						'quantity' => 1,
					);

					if ( '' === $intent ) {
						if ( 'unknown' === (string) $record['status'] && ! empty( $record['idempotency'] ) ) {
							// The request may still have reached WooPayments: replaying
							// it with the same key returns the original PaymentIntent
							// instead of charging the card a second time.
							$result = self::request_charge(
								self::replay_params( $order, $offer_id, $record ),
								(string) $record['idempotency'],
								$order,
								$offer
							);
							if ( is_wp_error( $result ) ) {
								continue;
							}
						} else {
							continue;
						}
					} else {
						$result = self::retrieve_intent( $intent );
						if ( is_wp_error( $result ) ) {
							continue;
						}
					}
					$state = isset( $result['status'] ) ? (string) $result['status'] : '';
					if ( 'succeeded' !== $state && ! in_array( $state, array( 'canceled', 'requires_payment_method', 'requires_action', 'requires_confirmation' ), true ) ) {
						continue;
					}

					$extra = array(
						'intent'  => '' !== $intent ? $intent : ( isset( $result['id'] ) ? (string) $result['id'] : '' ),
						'charge'  => isset( $result['charge'] ) && '' !== $result['charge'] ? (string) $result['charge'] : ( isset( $record['charge'] ) ? (string) $record['charge'] : '' ),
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
			delete_transient( 'checkflow_woopayments_reconcile_lock' );
		}

		return $settled;
	}

	/**
	 * Normalized intent parameters for replaying an ambiguous attempt.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @param array    $record   Charge record.
	 * @return array
	 */
	protected static function replay_params( $order, $offer_id, $record ) {
		$title = self::offer_title( $order, $offer_id );
		return self::intent_params(
			$order,
			$offer_id,
			'' !== $title ? $title : $offer_id,
			array(
				'amount'         => Checkflow_Stripe_Charging::minor_units( isset( $record['amount'] ) ? (float) $record['amount'] : 0, $order->get_currency() ),
				'payment_method' => self::payment_method_id( $order ),
				'customer'       => self::customer_id( $order ),
			)
		);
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
	 * @param array  $result Normalized result.
	 * @param string $status Intent status.
	 * @return string
	 */
	protected static function error_message( $result, $status ) {
		if ( isset( $result['last_payment_error']['message'] ) ) {
			return (string) $result['last_payment_error']['message'];
		}
		if ( isset( $result['error']['message'] ) ) {
			return (string) $result['error']['message'];
		}
		if ( 'requires_action' === $status ) {
			return __( 'the card needs the shopper to authenticate the payment, which is not possible after checkout.', 'checkflow' );
		}
		return sprintf(
			/* translators: %s: PaymentIntent status */
			__( 'WooPayments left the payment in the "%s" state.', 'checkflow' ),
			'' !== $status ? $status : 'unknown'
		);
	}

	/**
	 * Record the outcome on the order.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $offer   Offer.
	 * @param string   $status  charged, processing, failed, unknown or unavailable.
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
				'amount'   => Checkflow_Stripe_Charging::amount( $order, $offer ),
				'currency' => $order->get_currency(),
				'message'  => $message,
				'intent'   => '',
				'charge'   => '',
				'gateway'  => 'woopayments',
				'test'     => self::is_test_mode( $order ),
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
					__( 'WooPayments could not charge offer %2$s on order %1$d: %3$s', 'checkflow' ),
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
				__( 'WooPayments charged %1$s for offer "%2$s" (charge %3$s, %4$s).', 'checkflow' ),
				$money,
				$title,
				'' !== $entry['charge'] ? $entry['charge'] : $entry['intent'],
				$entry['test'] ? __( 'test mode', 'checkflow' ) : __( 'live mode', 'checkflow' )
			);
		}
		if ( 'processing' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title */
				__( 'WooPayments is still processing the %1$s charge for offer "%2$s". The offer is not on the order yet; it is added once the payment completes.', 'checkflow' ),
				$money,
				$title
			);
		}
		if ( 'failed' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title, 3: reason */
				__( 'WooPayments could not charge %1$s for offer "%2$s": %3$s The offer was removed from the order.', 'checkflow' ),
				$money,
				$title,
				$entry['message']
			);
		}
		if ( 'unknown' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title, 3: reason */
				__( 'The WooPayments request for %1$s on offer "%2$s" got no answer (%3$s), so the card may or may not have been charged. The offer was removed from the order while Checkflow looks the payment up; it is added back only if the payment is confirmed. Do not charge it manually until Checkflow has settled it.', 'checkflow' ),
				$money,
				$title,
				$entry['message']
			);
		}
		return sprintf(
			/* translators: 1: offer title, 2: reason */
			__( 'Offer "%1$s" was not charged automatically: %2$s The offer was removed from the order and nothing was charged for it.', 'checkflow' ),
			$title,
			$entry['message']
		);
	}
}
