<?php
/**
 * Charges accepted post-purchase offers to the payment method a PayPal
 * Payments order was paid with.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Off-session PayPal charging for the "Charge the saved payment method after
 * purchase" switch.
 *
 * The amount of the accepted offer is charged as a separate PayPal order
 * against the vaulted payment method the shopper already used for the order,
 * so no card details are collected again and no redirect is needed. Because
 * the shopper is not present, a payment that needs authentication is
 * declined instead of prompting.
 *
 * The outcome uses the same order meta, rollback and order notes as the
 * Stripe and WooPayments listeners, so the offer editor, the shopper notice
 * and the reconciliation sweep treat all three gateways the same way.
 */
class Checkflow_PayPal_Charging {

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
	 * Charge an accepted offer to the order's saved PayPal payment method.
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
		 * Whether the bundled PayPal listener should charge this offer.
		 *
		 * @param bool     $enabled Whether to charge.
		 * @param WC_Order $order   Order.
		 * @param array    $offer   Offer.
		 */
		if ( ! apply_filters( 'checkflow_paypal_charge_enabled', true, $order, $offer ) ) {
			return;
		}

		$records  = self::records( $order );
		$offer_id = (string) $offer['id'];
		if ( isset( $records[ $offer_id ] ) && in_array( $records[ $offer_id ]['status'], array( 'charged', 'processing', 'unknown' ), true ) ) {
			return;
		}

		// Other gateways are handled by their own listener.
		if ( ! self::is_paypal_order( $order ) ) {
			return;
		}

		if ( $order->needs_payment() ) {
			self::finish( $order, $offer, 'unavailable', __( 'the order has not been paid yet, so the saved payment method was not charged.', 'checkflow' ) );
			return;
		}

		$token = self::payment_token( $order );
		if ( ! is_array( $token ) || empty( $token['vault_id'] ) ) {
			self::finish( $order, $offer, 'failed', __( 'the order has no saved PayPal payment method to charge.', 'checkflow' ) );
			return;
		}

		$amount   = Checkflow_Stripe_Charging::amount( $order, $offer );
		$currency = strtolower( (string) $order->get_currency() );
		$units    = Checkflow_Stripe_Charging::minor_units( $amount, $currency );
		if ( $units <= 0 ) {
			self::finish( $order, $offer, 'failed', __( 'the offer amount is not chargeable in this currency.', 'checkflow' ) );
			return;
		}

		$title = isset( $offer['title'] ) && '' !== (string) $offer['title'] ? (string) $offer['title'] : $offer_id;
		$params = self::order_params(
			$order,
			$offer_id,
			$title,
			(string) $token['vault_id'],
			isset( $token['source'] ) ? (string) $token['source'] : 'paypal',
			$amount
		);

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
			$code   = $result->get_error_code();
			if ( 'checkflow_paypal_declined' === $code ) {
				$status = 'failed';
			} elseif ( 'checkflow_paypal_unavailable' === $code ) {
				$status = 'unavailable';
			} else {
				$status = 'unknown';
			}
			self::finish( $order, $offer, $status, $reason, $extra );
			return;
		}

		$status = isset( $result['status'] ) ? strtoupper( (string) $result['status'] ) : '';
		$extra['intent'] = isset( $result['id'] ) ? (string) $result['id'] : '';
		$extra['charge'] = isset( $result['capture'] ) ? (string) $result['capture'] : '';

		if ( 'COMPLETED' === $status ) {
			self::finish( $order, $offer, 'charged', '', $extra );
		} elseif ( in_array( $status, array( 'PENDING', 'CREATED', 'APPROVED', 'SAVED' ), true ) ) {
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
	 * Whether the order was paid through PayPal Payments.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_paypal_order( $order ) {
		$method = (string) $order->get_payment_method();
		if ( '' === $method ) {
			return false;
		}

		/**
		 * Gateway ids the bundled PayPal listener may charge.
		 *
		 * @param string[] $ids Gateway ids.
		 */
		$gateways = (array) apply_filters( 'checkflow_paypal_gateway_ids', array( 'ppcp-gateway', 'ppcp-credit-card-gateway', 'ppcp-card-button-gateway' ) );
		foreach ( $gateways as $gateway ) {
			$gateway = (string) $gateway;
			if ( '' !== $gateway && ( $method === $gateway || 0 === strpos( $method, $gateway . '_' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether PayPal credentials are configured.
	 *
	 * @return bool
	 */
	public static function is_available() {
		$credentials = self::credentials();
		return '' !== (string) ( $credentials['client_id'] ?? '' ) && '' !== (string) ( $credentials['client_secret'] ?? '' );
	}

	/**
	 * PayPal API credentials.
	 *
	 * @param WC_Order|null $order Order.
	 * @return array{client_id:string,client_secret:string,sandbox:bool}
	 */
	public static function credentials( $order = null ) {
		$common = get_option( 'woocommerce-ppcp-data-common', array() );
		$legacy = get_option( 'woocommerce-ppcp-settings', array() );
		$common = is_array( $common ) ? $common : array();
		$legacy = is_array( $legacy ) ? $legacy : array();

		$client_id     = '';
		$client_secret = '';
		$sandbox       = false;
		$sandbox_set   = false;

		foreach ( array( $common, $legacy ) as $data ) {
			if ( ! is_array( $data ) ) {
				continue;
			}
			if ( '' === $client_id && isset( $data['client_id'] ) ) {
				$client_id = trim( (string) $data['client_id'] );
			}
			if ( '' === $client_secret && isset( $data['client_secret'] ) ) {
				$client_secret = trim( (string) $data['client_secret'] );
			}
			if ( ! $sandbox_set ) {
				if ( isset( $data['sandbox_merchant'] ) ) {
					$sandbox     = ! empty( $data['sandbox_merchant'] );
					$sandbox_set = true;
				} elseif ( isset( $data['sandbox_on'] ) ) {
					$sandbox     = in_array( strtolower( (string) $data['sandbox_on'] ), array( 'yes', '1', 'true', 'on' ), true );
					$sandbox_set = true;
				} elseif ( isset( $data['use_sandbox'] ) ) {
					$sandbox     = ! empty( $data['use_sandbox'] );
					$sandbox_set = true;
				}
			}
		}

		$credentials = array(
			'client_id'     => $client_id,
			'client_secret' => $client_secret,
			'sandbox'       => $sandbox,
		);

		/**
		 * Filters the PayPal credentials Checkflow charges with.
		 *
		 * @param array $credentials Credentials.
		 */
		$filtered = apply_filters( 'checkflow_paypal_credentials', $credentials, $order );
		if ( ! is_array( $filtered ) ) {
			$filtered = $credentials;
		}
		$filtered['client_id']     = isset( $filtered['client_id'] ) ? trim( (string) $filtered['client_id'] ) : '';
		$filtered['client_secret'] = isset( $filtered['client_secret'] ) ? trim( (string) $filtered['client_secret'] ) : '';
		$filtered['sandbox']       = ! empty( $filtered['sandbox'] );

		return $filtered;
	}

	/**
	 * Whether PayPal is in test mode for this order.
	 *
	 * @param WC_Order|null $order Order.
	 * @return bool
	 */
	public static function is_test_mode( $order = null ) {
		if ( is_a( $order, 'WC_Order' ) ) {
			$mode = trim( (string) $order->get_meta( '_ppcp_paypal_payment_mode' ) );
			if ( '' !== $mode ) {
				return 'sandbox' === strtolower( $mode );
			}
		}
		$credentials = self::credentials( $order );
		return ! empty( $credentials['sandbox'] );
	}

	/**
	 * PayPal API host.
	 *
	 * @param WC_Order|null $order Order.
	 * @return string
	 */
	protected static function host( $order = null ) {
		$credentials = self::credentials( $order );
		return ! empty( $credentials['sandbox'] ) ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
	}

	/**
	 * Access token for the PayPal API.
	 *
	 * @param array         $credentials Credentials.
	 * @param WC_Order|null $order       Order.
	 * @return string|WP_Error
	 */
	protected static function access_token( $credentials, $order = null ) {
		$client_id = isset( $credentials['client_id'] ) ? trim( (string) $credentials['client_id'] ) : '';
		$secret    = isset( $credentials['client_secret'] ) ? trim( (string) $credentials['client_secret'] ) : '';
		if ( '' === $client_id || '' === $secret ) {
			return new WP_Error( 'checkflow_paypal_unavailable', __( 'PayPal API credentials are not configured.', 'checkflow' ) );
		}

		$host      = self::host( $order );
		$cache_key = 'checkflow_paypal_token_' . md5( $client_id . '|' . $host );
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$response = wp_remote_post(
			$host . '/v1/oauth2/token',
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Basic ' . base64_encode( $client_id . ':' . $secret ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'Content-Type'  => 'application/x-www-form-urlencoded',
					'User-Agent'    => 'Checkflow/' . CHECKFLOW_VERSION,
				),
				'body'        => 'grant_type=client_credentials',
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'checkflow_paypal_error', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body = is_array( $body ) ? $body : array();

		if ( $code < 200 || $code >= 300 ) {
			$message = self::paypal_error_message( $body, $code );
			$error_code = ( 401 === $code || 403 === $code ) ? 'checkflow_paypal_unavailable' : 'checkflow_paypal_error';
			return new WP_Error( $error_code, $message );
		}

		$token   = isset( $body['access_token'] ) ? (string) $body['access_token'] : '';
		$expires = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600;
		if ( '' === $token ) {
			return new WP_Error( 'checkflow_paypal_error', __( 'PayPal returned no access token.', 'checkflow' ) );
		}

		set_transient( $cache_key, $token, max( 60, $expires - 60 ) );
		return $token;
	}

	/**
	 * PayPal payment method saved on the order.
	 *
	 * @param WC_Order $order Order.
	 * @return array{vault_id:string,source:string,gateway:string}|null
	 */
	protected static function payment_token( $order ) {
		/**
		 * Override the saved PayPal payment method for this order.
		 *
		 * @param array|null $token Saved payment method.
		 * @param WC_Order   $order Order.
		 */
		$override = apply_filters( 'checkflow_paypal_payment_token', null, $order );
		if ( is_array( $override ) && ! empty( $override['vault_id'] ) ) {
			return array(
				'vault_id' => (string) $override['vault_id'],
				'source'   => isset( $override['source'] ) ? (string) $override['source'] : 'paypal',
				'gateway'  => isset( $override['gateway'] ) ? (string) $override['gateway'] : (string) $order->get_payment_method(),
			);
		}

		$meta = trim( (string) $order->get_meta( '_payment_method_id' ) );
		if ( '' === $meta ) {
			$meta = trim( (string) $order->get_meta( '_ppcp_paypal_vault_id' ) );
		}
		if ( '' !== $meta ) {
			$method = (string) $order->get_payment_method();
			$source = 'paypal';
			if ( false !== strpos( $method, 'credit' ) || false !== strpos( $method, 'card' ) ) {
				$source = 'card';
			} elseif ( false !== strpos( $method, 'venmo' ) ) {
				$source = 'venmo';
			} elseif ( false !== strpos( $method, 'apple' ) ) {
				$source = 'apple_pay';
			}
			return array(
				'vault_id' => $meta,
				'source'   => $source,
				'gateway'  => $method,
			);
		}

		$customer = (int) $order->get_customer_id();
		if ( ! $customer || ! function_exists( 'WC_Payment_Tokens' ) ) {
			return null;
		}

		$gateways = array_unique(
			array_merge(
				array( (string) $order->get_payment_method() ),
				(array) apply_filters( 'checkflow_paypal_gateway_ids', array( 'ppcp-gateway', 'ppcp-credit-card-gateway', 'ppcp-card-button-gateway' ) )
			)
		);

		foreach ( $gateways as $gateway ) {
			$gateway = (string) $gateway;
			if ( '' === $gateway ) {
				continue;
			}
			$tokens = \WC_Payment_Tokens::get_customer_tokens( $customer, $gateway );
			foreach ( (array) $tokens as $token ) {
				if ( ! is_object( $token ) || ! method_exists( $token, 'get_token' ) ) {
					continue;
				}
				$vault = trim( (string) $token->get_token() );
				if ( '' === $vault ) {
					continue;
				}
				$class  = get_class( $token );
				$type   = method_exists( $token, 'get_type' ) ? strtolower( (string) $token->get_type() ) : '';
				$source = 'paypal';
				if ( false !== strpos( $class, 'Venmo' ) || 'venmo' === $type ) {
					$source = 'venmo';
				} elseif ( false !== strpos( $class, 'ApplePay' ) || in_array( $type, array( 'apple_pay', 'applepay' ), true ) ) {
					$source = 'apple_pay';
				} elseif ( $token instanceof \WC_Payment_Token_CC || 'ppcp-credit-card-gateway' === $gateway || in_array( $type, array( 'cc', 'card' ), true ) ) {
					$source = 'card';
				}
				return array(
					'vault_id' => $vault,
					'source'   => $source,
					'gateway'  => $gateway,
				);
			}
		}

		return null;
	}

	/**
	 * PayPal order parameters.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @param string   $title    Offer title.
	 * @param string   $vault_id Vault id.
	 * @param string   $source   Payment source.
	 * @param float    $amount   Decimal amount.
	 * @return array
	 */
	protected static function order_params( $order, $offer_id, $title, $vault_id, $source, $amount ) {
		$currency = (string) $order->get_currency();
		$params   = array(
			'intent'         => 'CAPTURE',
			'purchase_units' => array(
				array(
					'amount'      => array(
						'currency_code' => strtoupper( $currency ),
						'value'         => self::format_amount( $amount, $currency ),
					),
					'description' => sprintf(
						/* translators: 1: order number, 2: offer title */
						__( 'Checkflow offer for order #%1$s: %2$s', 'checkflow' ),
						$order->get_order_number(),
						$title
					),
					'custom_id'   => substr( 'cf-' . $order->get_id() . '-' . $offer_id, 0, 127 ),
				),
			),
		);

		$source_key  = $source;
		$source_data = array( 'vault_id' => $vault_id );
		if ( 'card' === $source ) {
			$source_data['stored_credential'] = array(
				'payment_initiator' => 'MERCHANT',
				'payment_type'      => 'UNSCHEDULED',
				'usage'             => 'SUBSEQUENT',
			);
		} else {
			$source_data['experience_context'] = array(
				'payment_method_preference' => 'IMMEDIATE_PAYMENT_REQUIRED',
			);
		}
		$params['payment_source'] = array( $source_key => $source_data );

		return $params;
	}

	/**
	 * Format a decimal amount for PayPal.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	protected static function format_amount( $amount, $currency ) {
		$currency = strtolower( (string) $currency );
		$decimals = 2;
		$zero     = array( 'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf' );
		$three    = array( 'bhd', 'jod', 'kwd', 'omr', 'tnd' );
		if ( in_array( $currency, $zero, true ) ) {
			$decimals = 0;
		} elseif ( in_array( $currency, $three, true ) ) {
			$decimals = 3;
		}
		return number_format( (float) $amount, $decimals, '.', '' );
	}

	/**
	 * Create and capture a PayPal order.
	 *
	 * @param array    $params      Order parameters.
	 * @param string   $idempotency Idempotency key.
	 * @param WC_Order $order       Order.
	 * @param array    $offer       Offer.
	 * @return array|WP_Error Normalized result.
	 */
	protected static function request_charge( $params, $idempotency, $order, $offer ) {
		/**
		 * Short-circuit the PayPal charge request.
		 *
		 * Return a normalized result array, a WP_Error, or null to use the
		 * PayPal Orders API.
		 *
		 * @param null|array|WP_Error $result      Result to use.
		 * @param array               $params      Order parameters.
		 * @param string              $idempotency Idempotency key.
		 * @param WC_Order            $order       Order.
		 * @param array               $offer       Offer.
		 */
		$override = apply_filters( 'checkflow_paypal_create_order', null, $params, $idempotency, $order, $offer );
		if ( null !== $override ) {
			return self::normalize_result( $override );
		}

		$credentials = self::credentials( $order );
		$token       = self::access_token( $credentials, $order );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$host   = self::host( $order );
		$create = self::api_request( 'POST', $host . '/v2/checkout/orders', $token, $params, $idempotency );
		if ( is_wp_error( $create ) ) {
			if ( 'checkflow_paypal_unavailable' === $create->get_error_code() ) {
				delete_transient( 'checkflow_paypal_token_' . md5( (string) ( $credentials['client_id'] ?? '' ) . '|' . $host ) );
			}
			return $create;
		}

		$order_id = isset( $create['id'] ) ? (string) $create['id'] : '';
		if ( '' === $order_id ) {
			return new WP_Error( 'checkflow_paypal_error', __( 'PayPal returned an order without an id.', 'checkflow' ) );
		}

		$status = isset( $create['status'] ) ? strtoupper( (string) $create['status'] ) : '';
		if ( 'COMPLETED' === $status ) {
			return self::normalize_result( $create );
		}
		if ( in_array( $status, array( 'PAYER_ACTION_REQUIRED' ), true ) ) {
			return self::normalize_result( $create );
		}
		if ( ! in_array( $status, array( 'CREATED', 'APPROVED', 'SAVED' ), true ) ) {
			return self::normalize_result( $create );
		}

		$capture = self::api_request( 'POST', $host . '/v2/checkout/orders/' . rawurlencode( $order_id ) . '/capture', $token, null, $idempotency . '-capture' );
		if ( is_wp_error( $capture ) ) {
			$fetched = self::api_request( 'GET', $host . '/v2/checkout/orders/' . rawurlencode( $order_id ), $token, null, '' );
			if ( is_array( $fetched ) ) {
				$fetched_status = isset( $fetched['status'] ) ? strtoupper( (string) $fetched['status'] ) : '';
				if ( 'COMPLETED' === $fetched_status ) {
					return self::normalize_result( $fetched );
				}
			}
			return $capture;
		}

		return self::normalize_result( $capture );
	}

	/**
	 * Read a PayPal order back.
	 *
	 * @param string       $order_id PayPal order id.
	 * @param WC_Order|null $order   Order.
	 * @return array|WP_Error
	 */
	protected static function retrieve_order( $order_id, $order = null ) {
		/**
		 * Short-circuit the PayPal order lookup.
		 *
		 * @param null|array|WP_Error $result    Result to use.
		 * @param string              $order_id  PayPal order id.
		 */
		$override = apply_filters( 'checkflow_paypal_retrieve_order', null, $order_id );
		if ( null !== $override ) {
			return self::normalize_result( $override );
		}

		$credentials = self::credentials( $order );
		$token       = self::access_token( $credentials, $order );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$host     = self::host( $order );
		$response = self::api_request( 'GET', $host . '/v2/checkout/orders/' . rawurlencode( $order_id ), $token, null, '' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return self::normalize_result( $response );
	}

	/**
	 * HTTP request helper.
	 *
	 * @param string      $method       HTTP method.
	 * @param string      $url          URL.
	 * @param string      $token        Access token.
	 * @param array|null  $body         Request body.
	 * @param string      $idempotency  Idempotency key.
	 * @return array|WP_Error
	 */
	protected static function api_request( $method, $url, $token, $body = null, $idempotency = '' ) {
		$args = array(
			'timeout'     => 30,
			'redirection' => 0,
			'method'      => $method,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
				'User-Agent'    => 'Checkflow/' . CHECKFLOW_VERSION,
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                   = wp_json_encode( $body );
		}
		if ( '' !== $idempotency ) {
			$args['headers']['PayPal-Request-Id'] = $idempotency;
		}
		if ( 'POST' === $method ) {
			$args['headers']['Prefer'] = 'return=representation';
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'checkflow_paypal_error', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) && '' !== trim( $raw ) ) {
			$data = array();
		}
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		if ( $code >= 500 ) {
			return new WP_Error( 'checkflow_paypal_error', self::paypal_error_message( $data, $code ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			$error_code = ( 401 === $code || 403 === $code ) ? 'checkflow_paypal_unavailable' : 'checkflow_paypal_declined';
			return new WP_Error( $error_code, self::paypal_error_message( $data, $code ) );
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
			if ( method_exists( $data, 'to_array' ) ) {
				$data = $data->to_array();
			} elseif ( method_exists( $data, 'toArray' ) ) {
				$data = $data->toArray();
			}
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'checkflow_paypal_error', __( 'PayPal returned an unexpected response.', 'checkflow' ) );
		}

		$result = array(
			'id'      => isset( $data['id'] ) ? (string) $data['id'] : '',
			'status'  => isset( $data['status'] ) ? strtoupper( (string) $data['status'] ) : '',
			'capture' => '',
			'message' => isset( $data['message'] ) && is_string( $data['message'] ) ? $data['message'] : '',
		);

		$capture_id     = '';
		$capture_status = '';
		if ( isset( $data['purchase_units'][0]['payments']['captures'][0] ) && is_array( $data['purchase_units'][0]['payments']['captures'][0] ) ) {
			$capture        = $data['purchase_units'][0]['payments']['captures'][0];
			$capture_id     = isset( $capture['id'] ) ? (string) $capture['id'] : '';
			$capture_status = isset( $capture['status'] ) ? strtoupper( (string) $capture['status'] ) : '';
		}
		if ( isset( $data['capture'] ) && is_string( $data['capture'] ) ) {
			$capture_id = $data['capture'];
		}
		if ( isset( $data['capture_status'] ) && is_string( $data['capture_status'] ) ) {
			$capture_status = strtoupper( $data['capture_status'] );
		}
		$result['capture'] = $capture_id;

		if ( 'COMPLETED' === $result['status'] && '' !== $capture_status && 'COMPLETED' !== $capture_status ) {
			if ( 'PENDING' === $capture_status ) {
				$result['status'] = 'PENDING';
			} elseif ( in_array( $capture_status, array( 'DECLINED', 'FAILED' ), true ) ) {
				$result['status'] = $capture_status;
			}
		}

		return $result;
	}

	/**
	 * PayPal error message.
	 *
	 * @param array $data Response data.
	 * @param int   $code HTTP code.
	 * @return string
	 */
	protected static function paypal_error_message( $data, $code ) {
		$message = '';
		if ( is_array( $data ) ) {
			if ( isset( $data['details'][0]['description'] ) && is_string( $data['details'][0]['description'] ) ) {
				$message = $data['details'][0]['description'];
			} elseif ( isset( $data['details'][0]['issue'] ) && is_string( $data['details'][0]['issue'] ) ) {
				$message = $data['details'][0]['issue'];
			} elseif ( isset( $data['message'] ) && is_string( $data['message'] ) ) {
				$message = $data['message'];
			} elseif ( isset( $data['error_description'] ) && is_string( $data['error_description'] ) ) {
				$message = $data['error_description'];
			} elseif ( isset( $data['name'] ) && is_string( $data['name'] ) ) {
				$message = $data['name'];
			}
		}
		if ( '' === $message ) {
			/* translators: %d HTTP status code */
			$message = sprintf( __( 'PayPal returned HTTP %d.', 'checkflow' ), $code );
		}
		return $message;
	}

	/**
	 * Settle charges PayPal left in the processing state.
	 *
	 * @param bool $force Run even when a sweep holds the lock.
	 * @return int Number of offers settled.
	 */
	public static function reconcile( $force = false ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		if ( ! $force && get_transient( 'checkflow_paypal_reconcile_lock' ) ) {
			return 0;
		}
		set_transient( 'checkflow_paypal_reconcile_lock', 1, 5 * MINUTE_IN_SECONDS );

		$settled = 0;
		try {
			$orders = Checkflow_Stripe_Charging::pending_orders();
			foreach ( $orders as $order ) {
				if ( ! is_a( $order, 'WC_Order' ) || ! in_array( (string) $order->get_meta( self::META ), array( 'processing', 'unknown' ), true ) ) {
					continue;
				}
				if ( ! self::is_paypal_order( $order ) ) {
					continue;
				}
				foreach ( self::records( $order ) as $offer_id => $record ) {
					if ( ! is_array( $record ) || ! in_array( isset( $record['status'] ) ? (string) $record['status'] : '', array( 'processing', 'unknown' ), true ) ) {
						continue;
					}
					$gateway = isset( $record['gateway'] ) ? (string) $record['gateway'] : '';
					if ( '' !== $gateway && 'paypal' !== $gateway ) {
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
							$token = self::payment_token( $order );
							if ( ! is_array( $token ) || empty( $token['vault_id'] ) ) {
								continue;
							}
							$result = self::request_charge(
								self::replay_params( $order, $offer_id, $record, $token ),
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
						$result = self::retrieve_order( $intent, $order );
						if ( is_wp_error( $result ) ) {
							continue;
						}
					}

					$state = isset( $result['status'] ) ? strtoupper( (string) $result['status'] ) : '';
					if ( 'COMPLETED' === $state ) {
						$extra = array(
							'intent'  => '' !== $intent ? $intent : ( isset( $result['id'] ) ? (string) $result['id'] : '' ),
							'charge'  => isset( $result['capture'] ) && '' !== $result['capture'] ? (string) $result['capture'] : ( isset( $record['charge'] ) ? (string) $record['charge'] : '' ),
							'attempt' => isset( $record['attempt'] ) ? (int) $record['attempt'] : 1,
							'settled' => time(),
						);
						self::finish( $order, $offer, 'charged', '', $extra );
						$settled++;
					} elseif ( in_array( $state, array( 'PENDING', 'CREATED', 'APPROVED', 'SAVED' ), true ) ) {
						continue;
					} elseif ( in_array( $state, array( 'PAYER_ACTION_REQUIRED', 'DECLINED', 'FAILED', 'VOIDED', 'CANCELLED', 'CANCELED', 'EXPIRED' ), true ) ) {
						Checkflow_Offers::rollback( $order, $offer_id );
						$extra = array(
							'intent'  => '' !== $intent ? $intent : ( isset( $result['id'] ) ? (string) $result['id'] : '' ),
							'charge'  => isset( $result['capture'] ) && '' !== $result['capture'] ? (string) $result['capture'] : ( isset( $record['charge'] ) ? (string) $record['charge'] : '' ),
							'attempt' => isset( $record['attempt'] ) ? (int) $record['attempt'] : 1,
							'settled' => time(),
						);
						self::finish( $order, $offer, 'failed', self::error_message( $result, $state ), $extra );
						$settled++;
					}
				}
			}
		} finally {
			delete_transient( 'checkflow_paypal_reconcile_lock' );
		}

		return $settled;
	}

	/**
	 * Normalized parameters for replaying an ambiguous attempt.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @param array    $record   Charge record.
	 * @param array    $token    Saved payment method.
	 * @return array
	 */
	protected static function replay_params( $order, $offer_id, $record, $token = array() ) {
		$title = self::offer_title( $order, $offer_id );
		if ( '' === $title ) {
			$title = $offer_id;
		}
		$vault_id = isset( $token['vault_id'] ) ? (string) $token['vault_id'] : '';
		$source   = isset( $token['source'] ) ? (string) $token['source'] : 'paypal';
		$amount   = isset( $record['amount'] ) ? (float) $record['amount'] : 0;
		return self::order_params( $order, $offer_id, $title, $vault_id, $source, $amount );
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
	 * Human message for a PayPal order that did not complete.
	 *
	 * @param array  $result Normalized result.
	 * @param string $status Order status.
	 * @return string
	 */
	protected static function error_message( $result, $status ) {
		if ( isset( $result['message'] ) && is_string( $result['message'] ) && '' !== $result['message'] ) {
			return $result['message'];
		}
		if ( isset( $result['error']['message'] ) && is_string( $result['error']['message'] ) ) {
			return $result['error']['message'];
		}
		if ( 'PAYER_ACTION_REQUIRED' === $status ) {
			return __( 'the payment needs the shopper to authenticate, which is not possible after checkout.', 'checkflow' );
		}
		return sprintf(
			/* translators: %s: PayPal order status */
			__( 'PayPal left the payment in the "%s" state.', 'checkflow' ),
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
	 * @param array    $extra   Order ids.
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
				'gateway'  => 'paypal',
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
					__( 'PayPal could not charge offer %2$s on order %1$d: %3$s', 'checkflow' ),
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
				__( 'PayPal charged %1$s for offer "%2$s" (charge %3$s, %4$s).', 'checkflow' ),
				$money,
				$title,
				'' !== $entry['charge'] ? $entry['charge'] : $entry['intent'],
				$entry['test'] ? __( 'test mode', 'checkflow' ) : __( 'live mode', 'checkflow' )
			);
		}
		if ( 'processing' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title */
				__( 'PayPal is still processing the %1$s charge for offer "%2$s". The offer is not on the order yet; it is added once the payment completes.', 'checkflow' ),
				$money,
				$title
			);
		}
		if ( 'failed' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title, 3: reason */
				__( 'PayPal could not charge %1$s for offer "%2$s": %3$s The offer was removed from the order.', 'checkflow' ),
				$money,
				$title,
				$entry['message']
			);
		}
		if ( 'unknown' === $entry['status'] ) {
			return sprintf(
				/* translators: 1: amount, 2: offer title, 3: reason */
				__( 'The PayPal request for %1$s on offer "%2$s" got no answer (%3$s), so the payment may or may not have been completed. The offer was removed from the order while Checkflow looks the payment up; it is added back only if the payment is confirmed. Do not charge it manually until Checkflow has settled it.', 'checkflow' ),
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
