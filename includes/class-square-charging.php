<?php
/**
 * Charges accepted post-purchase offers to the card a Square order was paid
 * with.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Off-session Square charging for the “Charge the saved payment method after
 * purchase” switch.
 *
 * The amount of the accepted offer is charged as a separate Square payment
 * against the card on file the shopper already used for the order, so no card
 * details are collected again and no redirect is needed. Because the shopper
 * is not present, a card that requires authentication is declined instead of
 * prompting.
 *
 * The outcome uses the same order meta, rollback and order notes as the
 * Stripe, WooPayments and PayPal listeners, so the offer editor, the shopper
 * notice and the reconciliation sweep treat every gateway the same way.
 */
class Checkflow_Square_Charging {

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
	 * Square API version sent with every request.
	 */
	const API_VERSION = '2024-06-04';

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
	 * Charge an accepted offer to the order's saved Square card.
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
		 * Whether the bundled Square listener should charge this offer.
		 *
		 * @param bool     $enabled Whether to charge.
		 * @param WC_Order $order   Order.
		 * @param array    $offer   Offer.
		 */
		if ( ! apply_filters( 'checkflow_square_charge_enabled', true, $order, $offer ) ) {
			return;
		}

		$records  = self::records( $order );
		$offer_id = (string) $offer['id'];
		if ( isset( $records[ $offer_id ] ) && in_array( $records[ $offer_id ]['status'], array( 'charged', 'processing', 'unknown' ), true ) ) {
			return;
		}

		if ( ! self::is_square_order( $order ) ) {
			return;
		}

		if ( $order->needs_payment() ) {
			self::finish( $order, $offer, 'unavailable', __( 'the order has not been paid yet, so the saved card was not charged.', 'checkflow' ) );
			return;
		}

		$credentials = self::credentials( $order );
		if ( '' === (string) $credentials['access_token'] ) {
			self::finish( $order, $offer, 'unavailable', __( 'the Square access token is not configured.', 'checkflow' ) );
			return;
		}

		$token = self::payment_token( $order );
		if ( ! is_array( $token ) || empty( $token['card_id'] ) || empty( $token['customer_id'] ) ) {
			self::finish( $order, $offer, 'failed', __( 'the order has no saved Square card to charge.', 'checkflow' ) );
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
			if ( 'checkflow_square_declined' === $code ) {
				$status = 'failed';
			} elseif ( 'checkflow_square_unavailable' === $code ) {
				$status = 'unavailable';
			} else {
				$status = 'unknown';
			}
			self::finish( $order, $offer, $status, $result->get_error_message(), $extra );
			return;
		}

		$state = isset( $result['status'] ) ? strtoupper( (string) $result['status'] ) : '';
		$extra['intent'] = isset( $result['id'] ) ? (string) $result['id'] : '';
		$extra['charge'] = $extra['intent'];

		if ( 'COMPLETED' === $state ) {
			self::finish( $order, $offer, 'charged', '', $extra );
		} elseif ( in_array( $state, array( 'APPROVED', 'PENDING' ), true ) ) {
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
	 * Whether the order was paid through Square for WooCommerce.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_square_order( $order ) {
		$method = (string) $order->get_payment_method();
		if ( '' === $method ) {
			return false;
		}

		/**
		 * Gateway ids the bundled Square listener may charge.
		 *
		 * @param string[] $ids Gateway ids.
		 */
		$gateways = (array) apply_filters( 'checkflow_square_gateway_ids', array( 'square_credit_card' ) );
		foreach ( $gateways as $gateway ) {
			$gateway = (string) $gateway;
			if ( '' !== $gateway && ( $method === $gateway || 0 === strpos( $method, $gateway . '_' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether Square credentials are configured.
	 *
	 * @return bool
	 */
	public static function is_available() {
		$credentials = self::credentials();
		return '' !== (string) $credentials['access_token'];
	}

	/**
	 * Square API credentials.
	 *
	 * The access token comes from the Square plugin when it is active, so a
	 * store connects once. A filter can replace it for another account.
	 *
	 * @param WC_Order|null $order Order.
	 * @return array{access_token:string,sandbox:bool,location_id:string}
	 */
	public static function credentials( $order = null ) {
		$settings    = get_option( 'wc_square_settings', array() );
		$settings    = is_array( $settings ) ? $settings : array();
		$sandbox     = ( isset( $settings['enable_sandbox'] ) && 'yes' === $settings['enable_sandbox'] ) || ( defined( 'WC_SQUARE_SANDBOX' ) && WC_SQUARE_SANDBOX );
		$location_id = '';
		$token       = '';

		if ( function_exists( 'wc_square' ) ) {
			try {
				$handler = wc_square()->get_settings_handler();
				if ( is_object( $handler ) ) {
					if ( method_exists( $handler, 'get_access_token' ) ) {
						$token = (string) $handler->get_access_token();
					}
					if ( method_exists( $handler, 'is_sandbox' ) ) {
						$sandbox = (bool) $handler->is_sandbox();
					}
					if ( method_exists( $handler, 'get_location_id' ) ) {
						$location_id = (string) $handler->get_location_id();
					}
				}
			} catch ( \Throwable $throwable ) {
				$token = '';
			}
		}

		if ( '' === $token ) {
			$environment = $sandbox ? 'sandbox' : 'production';
			$tokens      = (array) get_option( 'wc_square_access_tokens', array() );
			$token       = isset( $tokens[ $environment ] ) ? (string) $tokens[ $environment ] : '';
		}
		if ( '' === $location_id ) {
			$key         = ( $sandbox ? 'sandbox' : 'production' ) . '_location_id';
			$location_id = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
		}

		$credentials = array(
			'access_token' => trim( $token ),
			'sandbox'      => (bool) $sandbox,
			'location_id'  => trim( $location_id ),
		);

		/**
		 * Filters the Square credentials Checkflow charges with.
		 *
		 * @param array    $credentials Credentials.
		 * @param WC_Order|null $order  Order.
		 */
		$filtered = apply_filters( 'checkflow_square_credentials', $credentials, $order );
		if ( ! is_array( $filtered ) ) {
			$filtered = $credentials;
		}
		$filtered['access_token'] = isset( $filtered['access_token'] ) ? trim( (string) $filtered['access_token'] ) : '';
		$filtered['sandbox']      = ! empty( $filtered['sandbox'] );
		$filtered['location_id']  = isset( $filtered['location_id'] ) ? trim( (string) $filtered['location_id'] ) : '';

		return $filtered;
	}

	/**
	 * Square API host for the order's environment.
	 *
	 * @param WC_Order|null $order Order.
	 * @return string
	 */
	protected static function host( $order = null ) {
		$credentials = self::credentials( $order );
		return ! empty( $credentials['sandbox'] ) ? 'https://connect.squareupsandbox.com' : 'https://connect.squareup.com';
	}

	/**
	 * Whether Square is in sandbox mode for this order.
	 *
	 * @param WC_Order|null $order Order.
	 * @return bool
	 */
	public static function is_test_mode( $order = null ) {
		$credentials = self::credentials( $order );
		return ! empty( $credentials['sandbox'] );
	}

	/**
	 * Square customer id and card on file id saved on the order.
	 *
	 * @param WC_Order $order Order.
	 * @return array{card_id:string,customer_id:string}|null
	 */
	protected static function payment_token( $order ) {
		/**
		 * Override the saved Square card for this order.
		 *
		 * @param array|null $token Saved card.
		 * @param WC_Order   $order Order.
		 */
		$override = apply_filters( 'checkflow_square_payment_token', null, $order );
		if ( is_array( $override ) && ! empty( $override['card_id'] ) && ! empty( $override['customer_id'] ) ) {
			return array(
				'card_id'     => (string) $override['card_id'],
				'customer_id' => (string) $override['customer_id'],
			);
		}

		$customer_id = trim( (string) $order->get_meta( '_wc_square_credit_card_customer_id' ) );
		$card_id     = trim( (string) $order->get_meta( '_wc_square_credit_card_payment_token' ) );

		$user_id = (int) $order->get_customer_id();
		if ( '' === $customer_id && $user_id ) {
			$customer_id = trim( (string) get_user_meta( $user_id, 'wc_square_customer_id', true ) );
		}

		if ( '' === $card_id && $user_id && function_exists( 'WC_Payment_Tokens' ) ) {
			$method = (string) $order->get_payment_method();
			$tokens = \WC_Payment_Tokens::get_customer_tokens( $user_id, '' !== $method ? $method : 'square_credit_card' );
			foreach ( (array) $tokens as $token ) {
				if ( is_object( $token ) && method_exists( $token, 'get_token' ) ) {
					$value = trim( (string) $token->get_token() );
					if ( '' !== $value ) {
						$card_id = $value;
						break;
					}
				}
			}
		}

		if ( '' === $card_id || '' === $customer_id ) {
			return null;
		}
		return array(
			'card_id'     => $card_id,
			'customer_id' => $customer_id,
		);
	}

	/**
	 * Square CreatePayment parameters for an offer.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @param string   $title    Offer title.
	 * @param array    $token    Saved card.
	 * @param float    $amount   Decimal amount.
	 * @return array
	 */
	protected static function payment_params( $order, $offer_id, $title, $token, $amount ) {
		$currency = strtoupper( (string) $order->get_currency() );
		$params   = array(
			'source_id'       => (string) $token['card_id'],
			'customer_id'     => (string) $token['customer_id'],
			'amount_money'    => array(
				'amount'   => Checkflow_Stripe_Charging::minor_units( $amount, $currency ),
				'currency' => $currency,
			),
			'autocomplete'    => true,
			'reference_id'    => (string) $order->get_order_number(),
			'note'            => sprintf(
				/* translators: 1: order number, 2: offer title */
				__( 'Checkflow offer for order #%1$s: %2$s', 'checkflow' ),
				$order->get_order_number(),
				$title
			),
		);

		$credentials = self::credentials( $order );
		if ( '' !== (string) $credentials['location_id'] ) {
			$params['location_id'] = (string) $credentials['location_id'];
		}

		return $params;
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
		// Square accepts at most 45 characters for this key.
		$key = 'cf-' . $order->get_id() . '-' . substr( md5( (string) $offer_id ), 0, 12 );
		if ( $attempt > 1 ) {
			$key .= '-' . (int) $attempt;
		}
		return $key;
	}

	/**
	 * Create a Square payment.
	 *
	 * @param array    $params      CreatePayment parameters.
	 * @param string   $idempotency Idempotency key.
	 * @param WC_Order $order       Order.
	 * @param array    $offer       Offer.
	 * @return array|WP_Error Normalized result.
	 */
	protected static function request_charge( $params, $idempotency, $order, $offer ) {
		/**
		 * Short-circuit the Square payment request.
		 *
		 * Return a normalized result array, a WP_Error, or null to use the
		 * Square Payments API.
		 *
		 * @param null|array|WP_Error $result      Result to use.
		 * @param array               $params      Payment parameters.
		 * @param string              $idempotency Idempotency key.
		 * @param WC_Order            $order       Order.
		 * @param array               $offer       Offer.
		 */
		$override = apply_filters( 'checkflow_square_create_payment', null, $params, $idempotency, $order, $offer );
		if ( null !== $override ) {
			return self::normalize_result( $override );
		}

		$credentials = self::credentials( $order );
		$token       = (string) $credentials['access_token'];
		if ( '' === $token ) {
			return new WP_Error( 'checkflow_square_unavailable', __( 'the Square access token is not configured.', 'checkflow' ) );
		}

		$params['idempotency_key'] = $idempotency;
		$response                  = self::api_request( 'POST', self::host( $order ) . '/v2/payments', $token, $params );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return self::normalize_result( $response );
	}

	/**
	 * Read a Square payment back.
	 *
	 * @param string        $payment_id Square payment id.
	 * @param WC_Order|null $order      Order.
	 * @return array|WP_Error Normalized result.
	 */
	protected static function retrieve_payment( $payment_id, $order = null ) {
		/**
		 * Short-circuit the Square payment lookup.
		 *
		 * @param null|array|WP_Error $result     Result to use.
		 * @param string              $payment_id Square payment id.
		 */
		$override = apply_filters( 'checkflow_square_retrieve_payment', null, $payment_id );
		if ( null !== $override ) {
			return self::normalize_result( $override );
		}

		$credentials = self::credentials( $order );
		$token       = (string) $credentials['access_token'];
		if ( '' === $token ) {
			return new WP_Error( 'checkflow_square_unavailable', __( 'the Square access token is not configured.', 'checkflow' ) );
		}

		$response = self::api_request( 'GET', self::host( $order ) . '/v2/payments/' . rawurlencode( (string) $payment_id ), $token );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return self::normalize_result( $response );
	}

	/**
	 * HTTP request helper.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $url    URL.
	 * @param string     $token  Access token.
	 * @param array|null $body   Request body.
	 * @return array|WP_Error
	 */
	protected static function api_request( $method, $url, $token, $body = null ) {
		$args = array(
			'timeout'     => 30,
			'redirection' => 0,
			'method'      => $method,
			'headers'     => array(
				'Authorization'  => 'Bearer ' . $token,
				'Accept'         => 'application/json',
				'Square-Version' => self::API_VERSION,
				'User-Agent'     => 'Checkflow/' . CHECKFLOW_VERSION,
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'checkflow_square_error', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();

		if ( $code >= 500 ) {
			return new WP_Error( 'checkflow_square_error', self::square_error_message( $data, $code ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			$error_code = ( 401 === $code || 403 === $code ) ? 'checkflow_square_unavailable' : 'checkflow_square_declined';
			return new WP_Error( $error_code, self::square_error_message( $data, $code ) );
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
			return new WP_Error( 'checkflow_square_error', __( 'Square returned an unexpected response.', 'checkflow' ) );
		}

		$payment = isset( $data['payment'] ) && is_array( $data['payment'] ) ? $data['payment'] : $data;
		return array(
			'id'      => isset( $payment['id'] ) ? (string) $payment['id'] : '',
			'status'  => isset( $payment['status'] ) ? strtoupper( (string) $payment['status'] ) : '',
			'message' => isset( $payment['message'] ) && is_string( $payment['message'] ) ? $payment['message'] : '',
		);
	}

	/**
	 * Square error message.
	 *
	 * @param array $data Response data.
	 * @param int   $code HTTP code.
	 * @return string
	 */
	protected static function square_error_message( $data, $code ) {
		$message = '';
		if ( isset( $data['errors'][0] ) && is_array( $data['errors'][0] ) ) {
			if ( isset( $data['errors'][0]['detail'] ) && is_string( $data['errors'][0]['detail'] ) ) {
				$message = $data['errors'][0]['detail'];
			} elseif ( isset( $data['errors'][0]['code'] ) && is_string( $data['errors'][0]['code'] ) ) {
				$message = $data['errors'][0]['code'];
			}
		}
		if ( '' === $message ) {
			/* translators: %d HTTP status code */
			$message = sprintf( __( 'Square returned HTTP %d.', 'checkflow' ), $code );
		}
		return $message;
	}

	/**
	 * Settle charges Square left in the processing state.
	 *
	 * @param bool $force Run even when a sweep holds the lock.
	 * @return int Number of offers settled.
	 */
	public static function reconcile( $force = false ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		if ( ! $force && get_transient( 'checkflow_square_reconcile_lock' ) ) {
			return 0;
		}
		set_transient( 'checkflow_square_reconcile_lock', 1, 5 * MINUTE_IN_SECONDS );

		$settled = 0;
		try {
			$orders = Checkflow_Stripe_Charging::pending_orders();
			foreach ( $orders as $order ) {
				if ( ! is_a( $order, 'WC_Order' ) || ! in_array( (string) $order->get_meta( self::META ), array( 'processing', 'unknown' ), true ) ) {
					continue;
				}
				if ( ! self::is_square_order( $order ) ) {
					continue;
				}
				foreach ( self::records( $order ) as $offer_id => $record ) {
					if ( ! is_array( $record ) || ! in_array( isset( $record['status'] ) ? (string) $record['status'] : '', array( 'processing', 'unknown' ), true ) ) {
						continue;
					}
					$gateway = isset( $record['gateway'] ) ? (string) $record['gateway'] : '';
					if ( '' !== $gateway && 'square' !== $gateway ) {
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

					$state = isset( $result['status'] ) ? strtoupper( (string) $result['status'] ) : '';
					$extra = array(
						'intent'  => '' !== $payment_id ? $payment_id : ( isset( $result['id'] ) ? (string) $result['id'] : '' ),
						'charge'  => '' !== $payment_id ? $payment_id : ( isset( $result['id'] ) ? (string) $result['id'] : '' ),
						'attempt' => isset( $record['attempt'] ) ? (int) $record['attempt'] : 1,
						'settled' => time(),
					);

					if ( 'COMPLETED' === $state ) {
						self::finish( $order, $offer, 'charged', '', $extra );
						$settled++;
					} elseif ( in_array( $state, array( 'APPROVED', 'PENDING' ), true ) ) {
						continue;
					} elseif ( in_array( $state, array( 'FAILED', 'CANCELED', 'CANCELLED' ), true ) ) {
						Checkflow_Offers::rollback( $order, $offer_id );
						self::finish( $order, $offer, 'failed', self::error_message( $result, $state ), $extra );
						$settled++;
					}
				}
			}
		} finally {
			delete_transient( 'checkflow_square_reconcile_lock' );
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
	 * Human message for a Square payment that did not complete.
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
			/* translators: %s: Square payment status */
			__( 'Square left the payment in the "%s" state.', 'checkflow' ),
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
				'gateway'  => 'square',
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
					__( 'Square could not charge offer %2$s on order %1$d: %3$s', 'checkflow' ),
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
				__( 'Square charged %1$s for offer "%2$s" (charge %3$s, %4$s).', 'checkflow' ),
				$money,
				$title,
				'' !== $entry['charge'] ? $entry['charge'] : $entry['intent'],
				$entry['test'] ? __( 'sandbox mode', 'checkflow' ) : __( 'live mode', 'checkflow' )
			);
		}
		if ( 'processing' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title */
				__( 'Square is still processing the %1$s charge for offer "%2$s". The offer is not on the order yet; it is added once the payment completes.', 'checkflow' ),
				$money,
				$title
			);
		}
		if ( 'failed' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title, 3: reason */
				__( 'Square could not charge %1$s for offer "%2$s": %3$s The offer was removed from the order.', 'checkflow' ),
				$money,
				$title,
				$entry['message']
			);
		}
		if ( 'unknown' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title, 3: reason */
				__( 'The Square request for %1$s on offer "%2$s" got no answer (%3$s), so the card may or may not have been charged. The offer was removed from the order while Checkflow looks the payment up; it is added back only if the payment is confirmed. Do not charge it manually until Checkflow has settled it.', 'checkflow' ),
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
