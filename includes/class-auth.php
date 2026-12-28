<?php
/**
 * Login wall, OTP, JWT and SSO authentication.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Authentication providers and the funnel login gate.
 */
class Checkflow_Auth {

	const MODE_GUEST    = 'guest';
	const MODE_OPTIONAL = 'optional';
	const MODE_REQUIRED = 'required';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic_checkout' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'validate_store_api_checkout' ), 99, 1 );
		add_filter( 'woocommerce_store_api_cart_errors', array( __CLASS__, 'store_api_cart_errors' ), 10, 1 );
	}

	/**
	 * Funnel auth configuration normalized.
	 *
	 * @param Checkflow_Funnel|null $funnel Funnel.
	 * @return array
	 */
	public static function config( $funnel = null ) {
		$funnel = $funnel ? $funnel : Checkflow_Resolver::funnel();
		$config = $funnel ? $funnel->setting( 'auth', array() ) : array();
		$config = is_array( $config ) ? $config : array();
		return wp_parse_args(
			$config,
			array(
				'mode'                   => self::MODE_GUEST,
				'providers'              => array( 'phone_otp', 'password' ),
				'require_verified_phone' => 0,
				'email_policy'           => 'optional',
				'message'                => '',
			)
		);
	}

	/**
	 * Available providers.
	 *
	 * @return array
	 */
	public static function providers() {
		$providers = array(
			'phone_otp' => array(
				'label' => __( 'Phone code (SMS)', 'checkflow' ),
				'icon'  => 'dashicons-smartphone',
				'desc'  => __( 'Send a one-time code to the customer phone.', 'checkflow' ),
			),
			'password'  => array(
				'label' => __( 'Password or passkey', 'checkflow' ),
				'icon'  => 'dashicons-lock',
				'desc'  => __( 'Native WordPress login; email is not required.', 'checkflow' ),
			),
			'jwt'       => array(
				'label' => __( 'Signed token (JWT)', 'checkflow' ),
				'icon'  => 'dashicons-admin-network',
				'desc'  => __( 'Verify an HS256/384/512 token from your own API.', 'checkflow' ),
			),
			'sso'       => array(
				'label' => __( 'SSO / API verification', 'checkflow' ),
				'icon'  => 'dashicons-groups',
				'desc'  => __( 'Delegate verification to an SSO provider through a filter.', 'checkflow' ),
			),
		);

		/**
		 * Filter available auth providers.
		 *
		 * @param array $providers Providers.
		 */
		$providers = apply_filters( 'checkflow_auth_providers', $providers );
		return is_array( $providers ) ? $providers : array();
	}

	/**
	 * Providers enabled for a funnel.
	 *
	 * @param Checkflow_Funnel|null $funnel Funnel.
	 * @return array
	 */
	public static function enabled_providers( $funnel = null ) {
		$config     = self::config( $funnel );
		$available  = array_keys( self::providers() );
		$configured = is_array( $config['providers'] ) ? $config['providers'] : array( $config['providers'] );
		$configured = array_map( 'strval', array_filter( $configured, 'is_scalar' ) );
		$enabled    = array_values( array_intersect( $configured, $available ) );
		return $enabled ? $enabled : array( 'password' );
	}

	/**
	 * Effective mode.
	 *
	 * @param Checkflow_Funnel|null $funnel Funnel.
	 * @return string
	 */
	public static function mode( $funnel = null ) {
		$config = self::config( $funnel );
		return in_array( $config['mode'], array( self::MODE_GUEST, self::MODE_OPTIONAL, self::MODE_REQUIRED ), true ) ? $config['mode'] : self::MODE_GUEST;
	}

	/**
	 * Whether the gate blocks the current visitor.
	 *
	 * @param Checkflow_Funnel|null $funnel Funnel.
	 * @return bool
	 */
	public static function required( $funnel = null ) {
		return self::MODE_REQUIRED === self::mode( $funnel ) && ! self::satisfied( $funnel );
	}

	/**
	 * Whether this step is blocked by the funnel's login wall.
	 *
	 * The thank-you step is an order receipt, never a gated step. Its order
	 * key is the credential, and hiding it breaks receipts and downloads for
	 * buyers who are signed out or on another device.
	 *
	 * @param Checkflow_Funnel|null $funnel Funnel.
	 * @param Checkflow_Step|null   $step   Step.
	 * @return bool
	 */
	public static function step_blocked( $funnel, $step = null ) {
		if ( ! $funnel || ! self::required( $funnel ) ) {
			return false;
		}
		return ! ( $step && isset( $step->type ) && 'thankyou' === $step->type );
	}

	/**
	 * Funnel whose login wall blocks the current checkout request, or null.
	 *
	 * Runs for classic checkout validation and Store API order creation. The
	 * request may carry no resolved page (AJAX, REST), so it also checks the
	 * WooCommerce session and the funnel that owns the checkout page.
	 *
	 * @param WC_Order|null $order Order for a Store API request, when available.
	 * @return Checkflow_Funnel|null
	 */
	public static function checkout_wall_funnel( $order = null ) {
		$funnel      = null;
		$step        = null;
		$order_funnel = false;

		if ( is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
			$funnel_id = (int) $order->get_meta( '_checkflow_funnel_id' );
			$step_id   = (int) $order->get_meta( '_checkflow_step_id' );
			$funnel    = $funnel_id ? Checkflow_Repository::get( $funnel_id ) : null;
			$step      = $step_id ? Checkflow_Repository::get_step( $step_id ) : null;
			$order_funnel = (bool) $funnel;
		}

		list( $context_funnel, $context_step ) = self::checkout_context();
		if ( ! $funnel ) {
			$funnel = $context_funnel;
		}
		if ( ! $step ) {
			$step = $context_step;
		}

		if ( $step && 'thankyou' === $step->type ) {
			return null;
		}
		if ( $funnel && ( $step || $order_funnel ) && self::required( $funnel ) ) {
			return $funnel;
		}
		return null;
	}

	/**
	 * Resolve funnel and step for a checkout request without relying on a page.
	 *
	 * @return array [Checkflow_Funnel|null, Checkflow_Step|null]
	 */
	public static function checkout_context() {
		$funnel = null;
		$step   = null;

		$funnel = Checkflow_Resolver::funnel();
		$step   = Checkflow_Resolver::step();

		if ( function_exists( 'WC' ) && WC()->session ) {
			if ( ! $funnel ) {
				$funnel_id = (int) WC()->session->get( 'checkflow_funnel_id', 0 );
				$funnel    = $funnel_id ? Checkflow_Repository::get( $funnel_id ) : null;
			}
			if ( ! $step ) {
				$step_id = (int) WC()->session->get( 'checkflow_step_id', 0 );
				$step    = $step_id ? Checkflow_Repository::get_step( $step_id ) : null;
			}
		}

		// Store API / AJAX requests do not always carry the WooCommerce session
		// that was populated while the shopper viewed the funnel step, but the
		// funnel and step slugs are stored in cookies during that visit. Use
		// them before falling back to the site-wide checkout override.
		if ( ! $funnel && isset( $_COOKIE['checkflow_funnel'] ) && is_scalar( $_COOKIE['checkflow_funnel'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$cookie_slug = sanitize_title( wp_unslash( $_COOKIE['checkflow_funnel'] ) );
			$cookie_funnel = $cookie_slug ? Checkflow_Repository::get_by_slug( $cookie_slug ) : null;
			if ( $cookie_funnel && ( 'active' === $cookie_funnel->status || checkflow_is_previewing() ) ) {
				$funnel = $cookie_funnel;
			}
		}
		if ( ! $step && $funnel && isset( $_COOKIE['checkflow_step'] ) && is_scalar( $_COOKIE['checkflow_step'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$cookie_step = $funnel->step( sanitize_key( wp_unslash( $_COOKIE['checkflow_step'] ) ) );
			if ( $cookie_step ) {
				$step = $cookie_step;
			}
		}
		if ( ! $step && $funnel ) {
			$step = $funnel->step_of_type( 'checkout' );
		}

		if ( ! $step && function_exists( 'wc_get_page_id' ) ) {
			$checkout_page = (int) wc_get_page_id( 'checkout' );
			if ( $checkout_page > 0 ) {
				$override = Checkflow_Repository::override_funnel();
				if ( $override ) {
					$override_step = $override->step_of_type( 'checkout' );
					if ( $override_step ) {
						$funnel = $override;
						$step   = $override_step;
					}
				}
				if ( ! $step ) {
					$page_step = Checkflow_Repository::step_for_page( $checkout_page );
					if ( $page_step ) {
						$step   = $page_step;
						$funnel = $page_step->funnel ? $page_step->funnel : $funnel;
					}
				}
			}
		}

		if ( $step && ! $funnel ) {
			if ( ! empty( $step->funnel ) ) {
				$funnel = $step->funnel;
			} elseif ( ! empty( $step->funnel_id ) ) {
				$funnel = Checkflow_Repository::get( (int) $step->funnel_id );
			}
		}

		return array( $funnel, $step );
	}

	/**
	 * Reject a classic checkout order when the funnel login wall is unmet.
	 *
	 * @param array    $data   Posted checkout data.
	 * @param WP_Error $errors Checkout validation errors.
	 * @return void
	 */
	public static function validate_classic_checkout( $data = array(), $errors = null ) {
		if ( ! self::checkout_wall_funnel() ) {
			return;
		}
		$message = __( 'Sign in to continue to checkout.', 'checkflow' );
		if ( $errors instanceof WP_Error ) {
			$errors->add( 'checkflow_auth', $message );
			return;
		}
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $message, 'error' );
		}
	}

	/**
	 * Reject a Store API order when the funnel login wall is unmet.
	 *
	 * @param WC_Order $order Order being created.
	 * @return void
	 * @throws Exception When the Store API exception class is unavailable.
	 */
	public static function validate_store_api_checkout( $order ) {
		if ( ! self::checkout_wall_funnel( $order ) ) {
			return;
		}
		$message   = __( 'Sign in to continue to checkout.', 'checkflow' );
		$exception = '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException';
		if ( class_exists( $exception ) ) {
			throw new $exception( 'checkflow_auth', $message, 401 );
		}
		throw new RuntimeException( $message );
	}

	/**
	 * Show the login wall error in the Checkout Block cart errors.
	 *
	 * @param WP_Error $errors Cart errors.
	 * @return WP_Error
	 */
	public static function store_api_cart_errors( $errors ) {
		if ( ! self::checkout_wall_funnel() ) {
			return $errors;
		}
		if ( ! ( $errors instanceof WP_Error ) ) {
			$errors = new WP_Error();
		}
		$errors->add( 'checkflow_auth', __( 'Sign in to continue to checkout.', 'checkflow' ) );
		return $errors;
	}

	/**
	 * Whether the visitor passes the gate.
	 *
	 * @param Checkflow_Funnel|null $funnel Funnel.
	 * @return bool
	 */
	public static function satisfied( $funnel = null ) {
		$config = self::config( $funnel );
		if ( ! is_user_logged_in() ) {
			return false;
		}
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		if ( ! empty( $config['require_verified_phone'] ) && ! self::phone_verified() ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether the current user has a verified phone.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public static function phone_verified( $user_id = 0 ) {
		$user_id = $user_id ? $user_id : get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		return (bool) get_user_meta( $user_id, 'checkflow_phone_verified', true );
	}

	/**
	 * Send a one-time code.
	 *
	 * @param string $phone  Raw phone.
	 * @param string $funnel Funnel slug (context only).
	 * @return array|WP_Error
	 */
	public static function send_otp( $phone, $funnel = '' ) {
		$config = self::config();
		if ( ! is_scalar( $phone ) ) {
			return new WP_Error( 'checkflow_phone', __( 'Enter a valid phone number.', 'checkflow' ), array( 'status' => 400 ) );
		}
		$phone   = checkflow_normalize_phone( (string) $phone, (string) checkflow_setting( 'default_country', '' ) );
		$digits  = preg_replace( '/[^0-9]/', '', $phone );
		if ( strlen( $digits ) < 7 || strlen( $digits ) > 15 ) {
			return new WP_Error( 'checkflow_phone', __( 'Enter a valid phone number.', 'checkflow' ), array( 'status' => 400 ) );
		}

		$ip_limit = self::throttle( 'ip_' . self::client_ip(), 20, 10 * MINUTE_IN_SECONDS );
		if ( is_wp_error( $ip_limit ) ) {
			return $ip_limit;
		}
		$phone_limit = self::throttle( 'phone_' . md5( $phone ), 5, 10 * MINUTE_IN_SECONDS );
		if ( is_wp_error( $phone_limit ) ) {
			return $phone_limit;
		}

		$length = min( 8, max( 4, (int) checkflow_setting( 'otp_length', 6 ) ) );
		$code   = (string) wp_rand( (int) pow( 10, $length - 1 ), (int) pow( 10, $length ) - 1 );
		$ttl    = max( 2, (int) checkflow_setting( 'otp_ttl', 10 ) ) * MINUTE_IN_SECONDS;

		$message = sprintf(
			/* translators: 1: code, 2: site name, 3: minutes */
			__( '%1$s is your %2$s verification code. It expires in %3$d minutes.', 'checkflow' ),
			$code,
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			(int) ( $ttl / MINUTE_IN_SECONDS )
		);

		$sent = Checkflow_Sms::send( $phone, $message, array( 'code' => $code, 'funnel' => $funnel ) );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}

		set_transient(
			self::otp_key( $phone ),
			array(
				'hash'     => wp_hash_password( $code ),
				'attempts' => 0,
				'funnel'   => $funnel,
				'created'  => time(),
				'ttl'      => $ttl,
			),
			$ttl
		);

		$response = array(
			'sent'       => true,
			'phone'      => $phone,
			'expires_in' => $ttl,
		);

		// Local/development environments may reveal the code for testing.
		if ( 'local' === wp_get_environment_type() && 'log' === checkflow_setting( 'sms_gateway', 'log' ) ) {
			$response['debug_code'] = $code;
		}

		return $response;
	}

	/**
	 * Verify a one-time code and return (or create) the customer.
	 *
	 * @param string $phone Raw phone.
	 * @param string $code  Code.
	 * @return WP_User|WP_Error
	 */
	public static function verify_otp( $phone, $code ) {
		if ( ! is_scalar( $phone ) ) {
			return new WP_Error( 'checkflow_phone', __( 'Enter a valid phone number.', 'checkflow' ), array( 'status' => 400 ) );
		}
		$phone = checkflow_normalize_phone( (string) $phone, (string) checkflow_setting( 'default_country', '' ) );
		$code  = is_scalar( $code ) ? (string) $code : '';
		$key   = self::otp_key( $phone );
		$data  = get_transient( $key );
		if ( ! is_array( $data ) || empty( $data['hash'] ) || ! is_string( $data['hash'] ) ) {
			return new WP_Error( 'checkflow_otp_expired', __( 'That code expired. Request a new one.', 'checkflow' ), array( 'status' => 400 ) );
		}
		$attempts = isset( $data['attempts'] ) ? (int) $data['attempts'] : 0;
		if ( $attempts >= 5 ) {
			delete_transient( $key );
			return new WP_Error( 'checkflow_otp_attempts', __( 'Too many attempts. Request a new code.', 'checkflow' ), array( 'status' => 429 ) );
		}
		$default_ttl = max( 2, (int) checkflow_setting( 'otp_ttl', 10 ) ) * MINUTE_IN_SECONDS;
		$ttl         = isset( $data['ttl'] ) && (int) $data['ttl'] > 0 ? (int) $data['ttl'] : $default_ttl;
		$created     = isset( $data['created'] ) ? (int) $data['created'] : 0;
		$expires     = $created + $ttl;
		if ( $created <= 0 || time() >= $expires ) {
			delete_transient( $key );
			return new WP_Error( 'checkflow_otp_expired', __( 'That code expired. Request a new one.', 'checkflow' ), array( 'status' => 400 ) );
		}
		$data['attempts'] = $attempts + 1;
		set_transient( $key, $data, max( 1, $expires - time() ) );

		if ( ! wp_check_password( $code, $data['hash'] ) ) {
			return new WP_Error( 'checkflow_otp_invalid', __( 'That code is not correct.', 'checkflow' ), array( 'status' => 400 ) );
		}
		delete_transient( $key );

		$user = self::user_for_phone( $phone, true );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		update_user_meta( $user->ID, 'checkflow_phone_verified', time() );
		// Do not overwrite a billing phone the customer already gave at checkout.
		if ( '' === (string) get_user_meta( $user->ID, 'billing_phone', true ) ) {
			update_user_meta( $user->ID, 'billing_phone', $user->get( 'checkflow_phone' ) ? $user->get( 'checkflow_phone' ) : $phone );
		}
		return $user;
	}

	/**
	 * Find or create a user by phone.
	 *
	 * @param string $phone  Normalized phone.
	 * @param bool   $create Create when missing.
	 * @return WP_User|WP_Error
	 */
	public static function user_for_phone( $phone, $create = true ) {
		$users = get_users(
			array(
				'meta_key'   => 'checkflow_phone', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $phone, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'number'     => 1,
				'fields'     => 'all',
			)
		);
		if ( ! empty( $users ) ) {
			return $users[0];
		}

		if ( ! $create ) {
			return new WP_Error( 'checkflow_user_missing', __( 'No account found for this phone number.', 'checkflow' ), array( 'status' => 404 ) );
		}

		$digits   = preg_replace( '/[^0-9]/', '', $phone );
		$username = 'cf_' . $digits;
		$suffix   = 1;
		while ( username_exists( $username ) ) {
			$username = 'cf_' . $digits . '_' . $suffix++;
		}

		$email = '';
		if ( apply_filters( 'checkflow_require_email_on_signup', false ) ) {
			$email = $digits . '@' . checkflow_setting( 'guest_email_domain', 'no-email.invalid' );
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => $username,
				'user_pass'    => wp_generate_password( 32, true, true ),
				'user_email'   => $email,
				'display_name' => $phone,
				'role'         => 'customer',
			)
		);
		if ( is_wp_error( $user_id ) ) {
			// Some hosting stacks reject empty emails; retry with a reserved domain.
			$user_id = wp_insert_user(
				array(
					'user_login'   => $username,
					'user_pass'    => wp_generate_password( 32, true, true ),
					'user_email'   => $digits . '@' . checkflow_setting( 'guest_email_domain', 'no-email.invalid' ),
					'display_name' => $phone,
					'role'         => 'customer',
				)
			);
		}
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		update_user_meta( $user_id, 'checkflow_phone', $phone );
		update_user_meta( $user_id, 'billing_phone', $phone );
		return get_user_by( 'id', $user_id );
	}

	/**
	 * Verify a signed JWT.
	 *
	 * @param string $token Token.
	 * @return WP_User|WP_Error
	 */
	public static function verify_jwt( $token ) {
		if ( ! is_scalar( $token ) ) {
			return new WP_Error( 'checkflow_jwt_format', __( 'Malformed token.', 'checkflow' ), array( 'status' => 400 ) );
		}
		$parts = explode( '.', (string) $token );
		if ( 3 !== count( $parts ) ) {
			return new WP_Error( 'checkflow_jwt_format', __( 'Malformed token.', 'checkflow' ), array( 'status' => 400 ) );
		}

		$header = json_decode( (string) self::base64url_decode( $parts[0] ), true );
		$claims = json_decode( (string) self::base64url_decode( $parts[1] ), true );
		if ( ! is_array( $header ) || ! is_array( $claims ) ) {
			return new WP_Error( 'checkflow_jwt_format', __( 'Malformed token payload.', 'checkflow' ), array( 'status' => 400 ) );
		}

		$alg      = isset( $header['alg'] ) && is_scalar( $header['alg'] ) ? (string) $header['alg'] : '';
		$expected = (string) checkflow_setting( 'jwt_alg', 'HS256' );
		$allowed  = array(
			'HS256' => 'sha256',
			'HS384' => 'sha384',
			'HS512' => 'sha512',
		);
		if ( ! isset( $allowed[ $alg ] ) || $alg !== $expected ) {
			return new WP_Error( 'checkflow_jwt_alg', __( 'Unsupported token algorithm.', 'checkflow' ), array( 'status' => 400 ) );
		}
		$secret = (string) checkflow_setting( 'jwt_secret', '' );
		if ( '' === $secret ) {
			return new WP_Error( 'checkflow_jwt_unconfigured', __( 'Token login is not configured.', 'checkflow' ), array( 'status' => 501 ) );
		}

		$signature = hash_hmac( $allowed[ $alg ], $parts[0] . '.' . $parts[1], $secret, true );
		if ( ! hash_equals( $signature, (string) self::base64url_decode( $parts[2] ) ) ) {
			return new WP_Error( 'checkflow_jwt_signature', __( 'Invalid token signature.', 'checkflow' ), array( 'status' => 401 ) );
		}

		$now = time();
		if ( isset( $claims['nbf'] ) && '' !== $claims['nbf'] && ( ! is_numeric( $claims['nbf'] ) || $now < (int) $claims['nbf'] ) ) {
			return new WP_Error( 'checkflow_jwt_nbf', __( 'Token is not valid yet.', 'checkflow' ), array( 'status' => 401 ) );
		}
		if ( isset( $claims['exp'] ) ) {
			if ( ! is_numeric( $claims['exp'] ) || $now >= (int) $claims['exp'] ) {
				return new WP_Error( 'checkflow_jwt_exp', __( 'Token expired.', 'checkflow' ), array( 'status' => 401 ) );
			}
		} elseif ( checkflow_setting( 'jwt_require_exp', 1 ) ) {
			return new WP_Error( 'checkflow_jwt_exp', __( 'Token has no expiry.', 'checkflow' ), array( 'status' => 401 ) );
		}

		$issuer = (string) checkflow_setting( 'jwt_issuer', '' );
		if ( $issuer && ( ! isset( $claims['iss'] ) || $claims['iss'] !== $issuer ) ) {
			return new WP_Error( 'checkflow_jwt_issuer', __( 'Token issuer mismatch.', 'checkflow' ), array( 'status' => 401 ) );
		}
		$audience = (string) checkflow_setting( 'jwt_audience', '' );
		if ( $audience ) {
			$aud      = isset( $claims['aud'] ) ? $claims['aud'] : '';
			$aud_list = is_array( $aud ) ? $aud : array( $aud );
			if ( ! in_array( $audience, $aud_list, true ) ) {
				return new WP_Error( 'checkflow_jwt_audience', __( 'Token audience mismatch.', 'checkflow' ), array( 'status' => 401 ) );
			}
		}

		$claim      = (string) checkflow_setting( 'jwt_claim', 'sub' );
		$raw_subject = isset( $claims[ $claim ] ) ? $claims[ $claim ] : '';
		$sub        = is_scalar( $raw_subject ) ? (string) $raw_subject : '';
		if ( '' === $sub && ! empty( $claims['sub'] ) && is_scalar( $claims['sub'] ) ) {
			$sub = (string) $claims['sub'];
		}
		if ( '' === $sub ) {
			return new WP_Error( 'checkflow_jwt_subject', __( 'Token has no subject.', 'checkflow' ), array( 'status' => 401 ) );
		}

		$user = null;
		if ( ctype_digit( (string) $sub ) ) {
			$user = get_user_by( 'id', (int) $sub );
		} elseif ( false !== strpos( (string) $sub, '@' ) ) {
			$user = get_user_by( 'email', (string) $sub );
		} else {
			$user = self::user_for_phone( checkflow_normalize_phone( (string) $sub, (string) checkflow_setting( 'default_country', '' ) ), (bool) checkflow_setting( 'jwt_provision_users', 0 ) );
			if ( is_wp_error( $user ) ) {
				return $user;
			}
		}

		if ( ! $user ) {
			return new WP_Error( 'checkflow_jwt_user', __( 'No matching customer account.', 'checkflow' ), array( 'status' => 404 ) );
		}
		return $user;
	}

	/**
	 * Delegate verification to an SSO / external API integration.
	 *
	 * @param string $token Token or assertion.
	 * @return WP_User|WP_Error
	 */
	public static function verify_sso( $token ) {
		if ( ! is_scalar( $token ) ) {
			return new WP_Error( 'checkflow_sso_format', __( 'Malformed token.', 'checkflow' ), array( 'status' => 400 ) );
		}
		/**
		 * Verify an external identity assertion.
		 *
		 * Return a WP_User on success, WP_Error on failure, or null when no
		 * provider handled the token.
		 *
		 * @param WP_User|WP_Error|null $result Result.
		 * @param string                $token  Assertion.
		 */
		$result = apply_filters( 'checkflow_verify_sso', null, (string) $token );
		if ( $result instanceof WP_User ) {
			return $result;
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_Error( 'checkflow_sso_unconfigured', __( 'No SSO provider is connected for this store.', 'checkflow' ), array( 'status' => 501 ) );
	}

	/**
	 * Login with username/phone and password.
	 *
	 * @param string $login    Username, phone or email.
	 * @param string $password Password.
	 * @return WP_User|WP_Error
	 */
	public static function password_login( $login, $password ) {
		$login    = is_scalar( $login ) ? trim( (string) $login ) : '';
		$password = is_scalar( $password ) ? (string) $password : '';
		if ( false !== strpos( $login, '@' ) || ctype_digit( preg_replace( '/[^0-9]/', '', $login ) ) && strlen( preg_replace( '/[^0-9]/', '', $login ) ) > 6 ) {
			// Phone login: resolve the account created by the phone provider.
			$phone = checkflow_normalize_phone( $login, (string) checkflow_setting( 'default_country', '' ) );
			$users = get_users(
				array(
					'meta_key'   => 'checkflow_phone', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $phone, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'number'     => 1,
				)
			);
			if ( ! empty( $users ) ) {
				$login = $users[0]->user_login;
			}
		}

		$user = wp_signon(
			array(
				'user_login'    => $login,
				'user_password' => (string) $password,
				'remember'      => true,
			),
			is_ssl()
		);
		if ( is_wp_error( $user ) ) {
			return new WP_Error( 'checkflow_login', __( 'Those credentials are not correct.', 'checkflow' ), array( 'status' => 401 ) );
		}
		wp_set_current_user( $user->ID );
		return $user;
	}

	/**
	 * Log a user in without a password challenge.
	 *
	 * @param WP_User $user     User.
	 * @param bool    $remember Remember.
	 * @return void
	 */
	public static function login( $user, $remember = true ) {
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, (bool) $remember, is_ssl() );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook.
	}

	/**
	 * Where to send the visitor after login.
	 *
	 * @param Checkflow_Funnel|null $funnel Funnel.
	 * @param string                $requested Requested URL.
	 * @return string
	 */
	public static function redirect_after_login( $funnel = null, $requested = '' ) {
		if ( $requested && is_scalar( $requested ) ) {
			return checkflow_safe_redirect( (string) $requested );
		}
		$funnel = $funnel ? $funnel : Checkflow_Resolver::funnel();
		if ( $funnel ) {
			$step = Checkflow_Resolver::step();
			if ( ! $step || 'login' === $step->type ) {
				$step = $funnel->step_of_type( 'cart' );
			}
			if ( $step ) {
				return $step->url();
			}
		}
		return home_url( '/' );
	}

	/**
	 * URL of the funnel login step, when present.
	 *
	 * @param Checkflow_Funnel|null $funnel Funnel.
	 * @return string
	 */
	public static function login_url( $funnel = null ) {
		$funnel = $funnel ? $funnel : Checkflow_Resolver::funnel();
		if ( ! $funnel ) {
			return wp_login_url();
		}
		$step = $funnel->step_of_type( 'login' );
		if ( ! $step ) {
			return wp_login_url( Checkflow_Auth::redirect_after_login( $funnel ) );
		}
		return $step->url( array( 'redirect_to' => Checkflow_Auth::redirect_after_login( $funnel ) ) );
	}

	/**
	 * OTP transient key.
	 *
	 * @param string $phone Phone.
	 * @return string
	 */
	protected static function otp_key( $phone ) {
		return 'checkflow_otp_' . md5( $phone );
	}

	/**
	 * Simple transient throttle.
	 *
	 * @param string $key    Key.
	 * @param int    $limit  Max hits.
	 * @param int    $window Window in seconds.
	 * @return true|WP_Error
	 */
	protected static function throttle( $key, $limit, $window ) {
		$name  = 'checkflow_rl_' . md5( $key );
		$count = (int) get_transient( $name );
		if ( $count >= $limit ) {
			return new WP_Error( 'checkflow_throttled', __( 'Too many requests. Please wait a few minutes and try again.', 'checkflow' ), array( 'status' => 429 ) );
		}
		set_transient( $name, $count + 1, $window );
		return true;
	}

	/**
	 * Client IP (best effort, behind proxies aware).
	 *
	 * @return string
	 */
	protected static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return $ip ? $ip : 'unknown';
	}

	/**
	 * Base64url decode.
	 *
	 * @param string $data Data.
	 * @return string|false
	 */
	protected static function base64url_decode( $data ) {
		$data = strtr( (string) $data, '-_', '+/' );
		$pad  = strlen( $data ) % 4;
		if ( $pad ) {
			$data .= str_repeat( '=', 4 - $pad );
		}
		return base64_decode( $data, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}
}
