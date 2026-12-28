<?php
/**
 * Charges accepted post-purchase offers to the payment method a Mollie order
 * was paid with.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Off-session Mollie charging for the “Charge the saved payment method after
 * purchase” switch.
 *
 * The amount of the accepted offer is charged as a separate recurring Mollie
 * payment against the customer and mandate the shopper already used for the
 * order, so no card details are collected again and no redirect is needed.
 * Because the shopper is not present, a payment that needs authentication is
 * declined instead of prompting.
 *
 * The outcome uses the same order meta, rollback and order notes as the
 * Stripe, WooPayments, PayPal and Square listeners, so the offer editor, the
 * shopper notice and the reconciliation sweep treat every gateway the same
 * way.
 */
class Checkflow_Mollie_Charging {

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
	 * Mollie Payments API endpoint.
	 */
	const API = 'https://api.mollie.com/v2/payments';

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
	 * Charge an accepted offer to the order's saved Mollie payment method.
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
		 * Whether the bundled Mollie listener should charge this offer.
		 *
		 * @param bool     $enabled Whether to charge.
		 * @param WC_Order $order   Order.
		 * @param array    $offer   Offer.
		 */
		if ( ! apply_filters( 'checkflow_mollie_charge_enabled', true, $order, $offer ) ) {
			return;
		}

		$records  = self::records( $order );
		$offer_id = (string) $offer['id'];
		if ( isset( $records[ $offer_id ] ) && in_array( $records[ $offer_id ]['status'], array( 'charged', 'processing', 'unknown' ), true ) ) {
			return;
		}

		// Other gateways are handled by their own listener.
		if ( ! self::is_mollie_order( $order ) ) {
			return;
		}

		if ( $order->needs_payment() ) {
			self::finish( $order, $offer, 'unavailable', __( 'the order has not been paid yet, so the saved payment method was not charged.', 'checkflow' ) );
			return;
		}

		$credentials = self::credentials( $order );
		if ( '' === (string) $credentials['api_key'] ) {
			self::finish( $order, $offer, 'unavailable', __( 'the Mollie API key is not configured.', 'checkflow' ) );
			return;
		}

		$token = self::payment_token( $order );
		if ( ! is_array( $token ) || empty( $token['customer_id'] ) ) {
			self::finish( $order, $offer, 'failed', __( 'the order has no saved Mollie customer to charge.', 'checkflow' ) );
			return;
		}

		$amount   = Checkflow_Stripe_Charging::amount( $order, $offer );
		$currency = strtoupper( (string) $order->get_currency() );
		if ( Checkflow_Stripe_Charging::minor_units( $amount, $currency ) <= 0 ) {
			self::finish( $order, $offer, 'failed', __( 'the offer amount is not chargeable in this currency.', 'checkflow' ) );
			return;
		}

		$title  = isset( $offer['title'] ) && '' !== (string) $offer['title'] ? (string) $offer['title'] : $offer_id;
		$params = self::payment_params( $order, $offer_id, $title, $token, $amount );

		$attempt = 1;
		if ( isset( $records[ $offer_id ]['attempt'] ) ) {
			$attempt = (int) $records[ $offer_id ]['attempt'] + ( isset( $records[ $offer_id ]['status'] ) && 'failed' === $records[ $offer_id ]['status'] ? 1 : 0 );
		}
		$idempotency = self::idempotency_key( $order, $offer_id, $attempt );

		$extra  = array(
			'attempt'     => $attempt,
			'idempotency' => $idempotency,
		);
		$result = self::request_charge( $params, $idempotency, $order, $offer );
		if ( is_wp_error( $result ) ) {
			$code = $result->get_error_code();
			if ( 'checkflow_mollie_declined' === $code ) {
				$status = 'failed';
			} elseif ( 'checkflow_mollie_unavailable' === $code ) {
				$status = 'unavailable';
			} else {
				$status = 'unknown';
			}
			self::finish( $order, $offer, $status, $result->get_error_message(), $extra );
			return;
		}

		$state           = isset( $result['status'] ) ? strtolower( (string) $result['status'] ) : '';
		$extra['intent'] = isset( $result['id'] ) ? (string) $result['id'] : '';
		$extra['charge'] = $extra['intent'];

		if ( 'paid' === $state ) {
			self::finish( $order, $offer, 'charged', '', $extra );
		} elseif ( in_array( $state, array( 'pending', 'open', 'authorized', 'processing' ), true ) ) {
			self::finish( $order, $offer, 'processing', '', $extra );
		} else {
			self::finish( $order, $offer, 'failed', self::error_message( $result, $state ), $extra );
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
	 * Whether the order was paid through a Mollie gateway.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_mollie_order( $order ) {
		$method = (string) $order->get_payment_method();
		if ( '' === $method ) {
			return false;
		}

		/**
		 * Gateway ids the bundled Mollie listener may charge.
		 *
		 * A value matches the gateway itself and any id that starts with it
		 * plus an underscore, so `mollie_wc_gateway` covers every Mollie
		 * gateway id.
		 *
		 * @param string[] $ids Gateway ids.
		 */
		$gateways = (array) apply_filters( 'checkflow_mollie_gateway_ids', array( 'mollie_wc_gateway' ) );
		foreach ( $gateways as $gateway ) {
			$gateway = (string) $gateway;
			if ( '' !== $gateway && ( $method === $gateway || 0 === strpos( $method, $gateway . '_' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether Mollie credentials are configured.
	 *
	 * @return bool
	 */
	public static function is_available() {
		$credentials = self::credentials();
		return '' !== (string) $credentials['api_key'];
	}

	/**
	 * Mollie API credentials.
	 *
	 * The API key comes from the Mollie Payments for WooCommerce plugin
	 * settings, so a store connects once. A filter can replace it for another
	 * account or a test key.
	 *
	 * @param WC_Order|null $order Order.
	 * @return array{api_key:string,sandbox:bool}
	 */
	public static function credentials( $order = null ) {
		$test_option = get_option( 'mollie-payments-for-woocommerce_test_mode_enabled', 'no' );
		$sandbox     = in_array( $test_option, array( 'yes', '1', 1, true ), true );
		$live        = trim( (string) get_option( 'mollie-payments-for-woocommerce_live_api_key', '' ) );
		$test        = trim( (string) get_option( 'mollie-payments-for-woocommerce_test_api_key', '' ) );
		$key         = $sandbox ? $test : $live;
		if ( '' === $key ) {
			$key = $sandbox ? $live : $test;
		}
		if ( 0 === strpos( $key, 'test_' ) ) {
			$sandbox = true;
		} elseif ( 0 === strpos( $key, 'live_' ) ) {
			$sandbox = false;
		}

		$credentials = array(
			'api_key' => $key,
			'sandbox' => (bool) $sandbox,
		);

		/**
		 * Filters the Mollie credentials Checkflow charges with.
		 *
		 * @param array         $credentials Credentials.
		 * @param WC_Order|null $order       Order.
		 */
		$filtered = apply_filters( 'checkflow_mollie_credentials', $credentials, $order );
		if ( ! is_array( $filtered ) ) {
			$filtered = $credentials;
		}
		$filtered['api_key'] = isset( $filtered['api_key'] ) ? trim( (string) $filtered['api_key'] ) : '';
		$filtered['sandbox'] = ! empty( $filtered['sandbox'] );

		return $filtered;
	}

	/**
	 * Whether Mollie is in test mode for this order.
	 *
	 * @param WC_Order|null $order Order.
	 * @return bool
	 */
	public static function is_test_mode( $order = null ) {
		$credentials = self::credentials( $order );
		return ! empty( $credentials['sandbox'] );
	}

	/**
	 * Mollie customer id and optional mandate saved for the order.
	 *
	 * @param WC_Order $order Order.
	 * @return array{customer_id:string,mandate_id:string}|null
	 */
	protected static function payment_token( $order ) {
		/**
		 * Override the saved Mollie customer for this order.
		 *
		 * @param array|null $token  Saved customer and mandate.
		 * @param WC_Order   $order  Order.
		 */
		$override = apply_filters( 'checkflow_mollie_payment_token', null, $order );
		if ( is_array( $override ) && ! empty( $override['customer_id'] ) ) {
			return array(
				'customer_id' => (string) $override['customer_id'],
				'mandate_id'  => isset( $override['mandate_id'] ) ? (string) $override['mandate_id'] : '',
			);
		}

		$customer_id = trim( (string) $order->get_meta( '_mollie_customer_id' ) );
		if ( '' === $customer_id ) {
			$customer_id = trim( (string) $order->get_meta( 'mollie_customer_id' ) );
		}
		$mandate_id = trim( (string) $order->get_meta( '_mollie_mandate_id' ) );
		if ( '' === $mandate_id ) {
			$mandate_id = trim( (string) $order->get_meta( 'mollie_mandate_id' ) );
		}

		$user_id = (int) $order->get_customer_id();
		if ( '' === $customer_id && $user_id ) {
			foreach ( array( 'mollie_customer_id', '_mollie_customer_id' ) as $key ) {
				$value = trim( (string) get_user_meta( $user_id, $key, true ) );
				if ( '' !== $value ) {
					$customer_id = $value;
					break;
				}
			}
		}
		if ( '' === $mandate_id && $user_id ) {
			foreach ( array( 'mollie_mandate_id', '_mollie_mandate_id' ) as $key ) {
				$value = trim( (string) get_user_meta( $user_id, $key, true ) );
				if ( '' !== $value ) {
					$mandate_id = $value;
					break;
				}
			}
		}

		if ( '' === $customer_id ) {
			return null;
		}
		return array(
			'customer_id' => $customer_id,
			'mandate_id'  => $mandate_id,
		);
	}

	/**
	 * Mollie create-payment parameters for an offer.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @param string   $title    Offer title.
	 * @param array    $token    Saved customer.
	 * @param float    $amount   Decimal amount.
	 * @return array
	 */
	protected static function payment_params( $order, $offer_id, $title, $token, $amount ) {
		$currency    = strtoupper( (string) $order->get_currency() );
		$description = sprintf(
			/* translators: 1: order number, 2: offer title */
			__( 'Checkflow offer for order #%1$s: %2$s', 'checkflow' ),
			$order->get_order_number(),
			$title
		);
		$description = function_exists( 'mb_substr' ) ? mb_substr( $description, 0, 255 ) : substr( $description, 0, 255 );

		$params = array(
			'amount'       => array(
				'currency' => $currency,
				'value'    => self::amount_value( $amount, $currency ),
			),
			'customerId'   => (string) $token['customer_id'],
			'sequenceType' => 'recurring',
			'description'  => $description,
			'metadata'     => array(
				'checkflow_order' => (string) $order->get_id(),
				'checkflow_offer' => $offer_id,
			),
		);
		if ( ! empty( $token['mandate_id'] ) ) {
			$params['mandateId'] = (string) $token['mandate_id'];
		}

		return $params;
	}

	/**
	 * Decimal amount string for the Mollie amount object.
	 *
	 * @param float  $amount   Decimal amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	protected static function amount_value( $amount, $currency ) {
		$currency = strtolower( (string) $currency );
		$units    = Checkflow_Stripe_Charging::minor_units( $amount, $currency );
		$factor   = Checkflow_Stripe_Charging::minor_units( 1, $currency );
		if ( $factor <= 0 ) {
			$factor = 100;
		}
		if ( 1 === $factor ) {
			$decimals = 0;
		} elseif ( 1000 === $factor ) {
			$decimals = 3;
		} else {
			$decimals = 2;
		}
		return number_format( $units / $factor, $decimals, '.', '' );
	}

	/**
	 * Idempotency key for one attempt.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @param int      $attempt  Attempt number.
	 * @return string
	 */
	protected static function idempotency_key( $order, $offer_id, $attempt ) {
		$key = 'checkflow-upsell-' . $order->get_id() . '-' . $offer_id;
		if ( $attempt > 1 ) {
			$key .= '-' . (int) $attempt;
		}
		return $key;
	}

	/**
	 * Create a Mollie payment.
	 *
	 * @param array    $params      Create-payment parameters.
	 * @param string   $idempotency Idempotency key.
	 * @param WC_Order $order       Order.
	 * @param array    $offer       Offer.
	 * @return array|WP_Error Normalized result.
	 */
	protected static function request_charge( $params, $idempotency, $order, $offer ) {
		/**
		 * Short-circuit the Mollie payment request.
		 *
		 * Return a normalized result array, a WP_Error, or null to use the
		 * Mollie Payments API.
		 *
		 * @param null|array|WP_Error $result      Result to use.
		 * @param array               $params      Payment parameters.
		 * @param string              $idempotency Idempotency key.
		 * @param WC_Order            $order       Order.
		 * @param array               $offer       Offer.
		 */
		$override = apply_filters( 'checkflow_mollie_create_payment', null, $params, $idempotency, $order, $offer );
		if ( null !== $override ) {
			return self::normalize_result( $override );
		}

		$credentials = self::credentials( $order );
		$key         = (string) $credentials['api_key'];
		if ( '' === $key ) {
			return new WP_Error( 'checkflow_mollie_unavailable', __( 'the Mollie API key is not configured.', 'checkflow' ) );
		}

		$response = self::api_request( 'POST', self::API, $key, $params, $idempotency );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return self::normalize_result( $response );
	}

	/**
	 * Read a Mollie payment back.
	 *
	 * @param string        $payment_id Mollie payment id.
	 * @param WC_Order|null $order      Order.
	 * @return array|WP_Error Normalized result.
	 */
	protected static function retrieve_payment( $payment_id, $order = null ) {
		/**
		 * Short-circuit the Mollie payment lookup.
		 *
		 * @param null|array|WP_Error $result     Result to use.
		 * @param string              $payment_id Mollie payment id.
		 */
		$override = apply_filters( 'checkflow_mollie_retrieve_payment', null, $payment_id );
		if ( null !== $override ) {
			return self::normalize_result( $override );
		}

		$credentials = self::credentials( $order );
		$key         = (string) $credentials['api_key'];
		if ( '' === $key ) {
			return new WP_Error( 'checkflow_mollie_unavailable', __( 'the Mollie API key is not configured.', 'checkflow' ) );
		}

		$response = self::api_request( 'GET', self::API . '/' . rawurlencode( (string) $payment_id ), $key );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return self::normalize_result( $response );
	}

	/**
	 * HTTP request helper.
	 *
	 * @param string     $method      HTTP method.
	 * @param string     $url         URL.
	 * @param string     $key         API key.
	 * @param array|null $body        Request body.
	 * @param string     $idempotency Idempotency key.
	 * @return array|WP_Error
	 */
	protected static function api_request( $method, $url, $key, $body = null, $idempotency = '' ) {
		$args = array(
			'timeout'     => 30,
			'redirection' => 0,
			'method'      => $method,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $key,
				'Accept'        => 'application/json',
				'User-Agent'    => 'Checkflow/' . CHECKFLOW_VERSION,
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		if ( '' !== $idempotency ) {
			$args['headers']['Idempotency-Key'] = $idempotency;
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'checkflow_mollie_error', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );
		$data = is_array( $data ) ? $data : array();

		if ( $code >= 500 ) {
			return new WP_Error( 'checkflow_mollie_error', self::api_error_message( $data, $code ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			$error_code = ( 401 === $code || 403 === $code ) ? 'checkflow_mollie_unavailable' : 'checkflow_mollie_declined';
			return new WP_Error( $error_code, self::api_error_message( $data, $code ) );
		}

		return $data;
	}

	/**
	 * Normalize an API response or override.
	 *
	 * @param mixed $data Response.
	 * @return array|WP_Error
	 */
	protected static function normalize_result( $data ) {
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( is_object( $data ) ) {
			$data = (array) $data;
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'checkflow_mollie_error', __( 'Mollie returned an unexpected response.', 'checkflow' ) );
		}

		$message = '';
		foreach ( array( 'detail', 'message', 'title' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) && '' !== $data[ $key ] ) {
				$message = $data[ $key ];
				break;
			}
		}

		return array(
			'id'      => isset( $data['id'] ) ? (string) $data['id'] : '',
			'status'  => isset( $data['status'] ) ? strtolower( (string) $data['status'] ) : '',
			'message' => $message,
		);
	}

	/**
	 * Mollie API error message.
	 *
	 * @param array $data Response data.
	 * @param int   $code HTTP code.
	 * @return string
	 */
	protected static function api_error_message( $data, $code ) {
		foreach ( array( 'detail', 'message', 'title' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) && '' !== $data[ $key ] ) {
				return $data[ $key ];
			}
		}
		/* translators: %d HTTP status code */
		return sprintf( __( 'Mollie returned HTTP %d.', 'checkflow' ), $code );
	}

	/**
	 * Settle charges Mollie left in the processing state.
	 *
	 * @param bool $force Run even when a sweep holds the lock.
	 * @return int Number of offers settled.
	 */
	public static function reconcile( $force = false ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		if ( ! $force && get_transient( 'checkflow_mollie_reconcile_lock' ) ) {
			return 0;
		}
		set_transient( 'checkflow_mollie_reconcile_lock', 1, 5 * MINUTE_IN_SECONDS );

		$settled = 0;
		try {
			$orders = Checkflow_Stripe_Charging::pending_orders();
			foreach ( $orders as $order ) {
				if ( ! is_a( $order, 'WC_Order' ) || ! in_array( (string) $order->get_meta( self::META ), array( 'processing', 'unknown' ), true ) ) {
					continue;
				}
				if ( ! self::is_mollie_order( $order ) ) {
					continue;
				}
				foreach ( self::records( $order ) as $offer_id => $record ) {
					if ( ! is_array( $record ) || ! in_array( isset( $record['status'] ) ? (string) $record['status'] : '', array( 'processing', 'unknown' ), true ) ) {
						continue;
					}
					$gateway = isset( $record['gateway'] ) ? (string) $record['gateway'] : '';
					if ( '' !== $gateway && 'mollie' !== $gateway ) {
						continue;
					}

					$payment_id = isset( $record['intent'] ) ? (string) $record['intent'] : '';
					$offer      = array(
						'id'       => (string) $offer_id,
						'title'    => self::offer_title( $order, $offer_id ),
						'price'    => isset( $record['amount'] ) ? (float) $record['amount'] : 0,
						'quantity' => 1,
					);

					if ( '' === $payment_id ) {
						if ( 'unknown' === (string) $record['status'] && ! empty( $record['idempotency'] ) ) {
							$token = self::payment_token( $order );
							if ( ! is_array( $token ) ) {
								continue;
							}
							$title  = '' !== $offer['title'] ? $offer['title'] : $offer_id;
							$result = self::request_charge(
								self::payment_params( $order, $offer_id, $title, $token, (float) $offer['price'] ),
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
						$result = self::retrieve_payment( $payment_id, $order );
						if ( is_wp_error( $result ) ) {
							continue;
						}
					}

					$state = isset( $result['status'] ) ? strtolower( (string) $result['status'] ) : '';
					$extra = array(
						'intent'  => '' !== $payment_id ? $payment_id : ( isset( $result['id'] ) ? (string) $result['id'] : '' ),
						'charge'  => '' !== $payment_id ? $payment_id : ( isset( $result['id'] ) ? (string) $result['id'] : '' ),
						'attempt' => isset( $record['attempt'] ) ? (int) $record['attempt'] : 1,
						'settled' => time(),
					);

					if ( 'paid' === $state ) {
						self::finish( $order, $offer, 'charged', '', $extra );
						$settled++;
					} elseif ( in_array( $state, array( 'pending', 'open', 'authorized', 'processing' ), true ) ) {
						continue;
					} elseif ( in_array( $state, array( 'failed', 'canceled', 'cancelled', 'expired' ), true ) ) {
						Checkflow_Offers::rollback( $order, $offer_id );
						self::finish( $order, $offer, 'failed', self::error_message( $result, $state ), $extra );
						$settled++;
					}
				}
			}
		} finally {
			delete_transient( 'checkflow_mollie_reconcile_lock' );
		}

		return $settled;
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
	 * Human message for a Mollie payment that did not complete.
	 *
	 * @param array  $result Normalized result.
	 * @param string $status Payment status.
	 * @return string
	 */
	protected static function error_message( $result, $status ) {
		if ( isset( $result['message'] ) && is_string( $result['message'] ) && '' !== $result['message'] ) {
			return $result['message'];
		}
		return sprintf(
			/* translators: %s: Mollie payment status */
			__( 'Mollie left the payment in the "%s" state.', 'checkflow' ),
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
	 * @param array    $extra   Payment ids.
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
				'gateway'  => 'mollie',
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
					__( 'Mollie could not charge offer %2$s on order %1$d: %3$s', 'checkflow' ),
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
				/* translators: 1: amount, 2: offer title, 3: payment id, 4: mode */
				__( 'Mollie charged %1$s for offer "%2$s" (payment %3$s, %4$s).', 'checkflow' ),
				$money,
				$title,
				'' !== $entry['charge'] ? $entry['charge'] : $entry['intent'],
				$entry['test'] ? __( 'test mode', 'checkflow' ) : __( 'live mode', 'checkflow' )
			);
		}
		if ( 'processing' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title */
				__( 'Mollie is still processing the %1$s charge for offer "%2$s". The offer is not on the order yet; it is added once the payment completes.', 'checkflow' ),
				$money,
				$title
			);
		}
		if ( 'failed' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title, 3: reason */
				__( 'Mollie could not charge %1$s for offer "%2$s": %3$s The offer was removed from the order.', 'checkflow' ),
				$money,
				$title,
				$entry['message']
			);
		}
		if ( 'unknown' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title, 3: reason */
				__( 'The Mollie request for %1$s on offer "%2$s" got no answer (%3$s), so the payment may or may not have been charged. The offer was removed from the order while Checkflow looks the payment up; it is added back only if the payment is confirmed. Do not charge it manually until Checkflow has settled it.', 'checkflow' ),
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
