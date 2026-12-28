<?php
/**
 * REST API for authentication, tracking and reporting.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers checkflow/v1 routes.
 */
class Checkflow_Rest {

	const NS = 'checkflow/v1';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Routes.
	 *
	 * @return void
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/auth/otp',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'otp' ),
				'permission_callback' => array( __CLASS__, 'public_permission' ),
				'args'                => array(
					'phone'  => array( 'required' => true, 'type' => 'string' ),
					'funnel' => array( 'type' => 'string' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/auth/verify',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'verify' ),
				'permission_callback' => array( __CLASS__, 'public_permission' ),
			)
		);

		register_rest_route(
			self::NS,
			'/auth/logout',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'logout' ),
				'permission_callback' => array( __CLASS__, 'logged_in_permission' ),
			)
		);

		register_rest_route(
			self::NS,
			'/events',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'track' ),
				'permission_callback' => array( __CLASS__, 'public_permission' ),
			)
		);

		register_rest_route(
			self::NS,
			'/stats',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'stats' ),
				'permission_callback' => array( __CLASS__, 'admin_permission' ),
			)
		);

		register_rest_route(
			self::NS,
			'/funnels',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'funnels' ),
				'permission_callback' => array( __CLASS__, 'admin_permission' ),
			)
		);
	}

	/**
	 * Public routes still require a REST nonce (CSRF protection).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function public_permission( $request ) {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error( 'checkflow_nonce', __( 'Security check failed. Reload the page and try again.', 'checkflow' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Logged in permission.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function logged_in_permission( $request ) {
		$checked = self::public_permission( $request );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		return is_user_logged_in() ? true : new WP_Error( 'checkflow_auth', __( 'You are not signed in.', 'checkflow' ), array( 'status' => 401 ) );
	}

	/**
	 * Admin permission.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function admin_permission( $request ) {
		$checked = self::public_permission( $request );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		return current_user_can( 'manage_woocommerce' ) ? true : new WP_Error( 'checkflow_forbidden', __( 'Not allowed.', 'checkflow' ), array( 'status' => 403 ) );
	}

	/**
	 * Send a one-time code.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function otp( $request ) {
		$result = Checkflow_Auth::send_otp(
			(string) $request->get_param( 'phone' ),
			sanitize_title( (string) $request->get_param( 'funnel' ) )
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Verify a credential and log the customer in.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function verify( $request ) {
		$provider = sanitize_key( (string) $request->get_param( 'provider' ) );
		$remember = (bool) $request->get_param( 'remember' );
		$redirect = (string) $request->get_param( 'redirect' );

		switch ( $provider ) {
			case 'phone_otp':
			case 'phone':
				$user = Checkflow_Auth::verify_otp(
					(string) $request->get_param( 'phone' ),
					(string) $request->get_param( 'code' )
				);
				break;
			case 'jwt':
				$user = Checkflow_Auth::verify_jwt( (string) $request->get_param( 'token' ) );
				break;
			case 'sso':
				$user = Checkflow_Auth::verify_sso( (string) $request->get_param( 'token' ) );
				break;
			case 'password':
				$user = Checkflow_Auth::password_login(
					(string) $request->get_param( 'login' ),
					(string) $request->get_param( 'password' )
				);
				break;
			default:
				return new WP_Error( 'checkflow_provider', __( 'Unknown sign-in method.', 'checkflow' ), array( 'status' => 400 ) );
		}

		if ( is_wp_error( $user ) ) {
			return $user;
		}

		if ( 'password' !== $provider ) {
			Checkflow_Auth::login( $user, $remember );
		}

		return new WP_REST_Response(
			array(
				'ok'       => true,
				'redirect' => Checkflow_Auth::redirect_after_login( Checkflow_Resolver::funnel(), $redirect ),
				'user'     => array(
					'id'   => $user->ID,
					'name' => $user->display_name,
				),
			),
			200
		);
	}

	/**
	 * Log out.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function logout( $request ) {
		wp_logout();
		return new WP_REST_Response(
			array(
				'ok'       => true,
				'redirect' => home_url( '/' ),
			),
			200
		);
	}

	/**
	 * Record a client-side event.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function track( $request ) {
		$event = sanitize_key( (string) $request->get_param( 'event' ) );
		$allowed = array( 'view', 'checkout_started', 'field_interaction', 'offer_shown' );
		if ( ! in_array( $event, $allowed, true ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}
		Checkflow_Events::record(
			$event,
			array(
				'value' => (float) $request->get_param( 'value' ),
				'ref'   => (string) $request->get_param( 'ref' ),
			)
		);
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Funnel statistics.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function stats( $request ) {
		$funnel_id = (int) $request->get_param( 'funnel_id' );
		$days      = max( 1, (int) ( $request->get_param( 'days' ) ? $request->get_param( 'days' ) : 30 ) );
		return new WP_REST_Response(
			array(
				'totals' => Checkflow_Stats::totals( $funnel_id, $days ),
				'steps'  => array_map(
					function ( $row ) {
						return array(
							'step_id'  => $row['step']->id,
							'key'      => $row['step']->key,
							'title'    => $row['step']->title,
							'views'               => $row['views'],
							'orders'              => $row['orders'],
							'buyers'              => $row['buyers'],
							'conversion'          => $row['conversion'],
							'dropoff'             => $row['dropoff'],
							'dropoff_rate'        => $row['dropoff_rate'],
							'revenue'             => $row['revenue'],
							'revenue_by_currency' => $row['revenue_by_currency'],
							'revenue_unconverted' => $row['revenue_unconverted'],
							'variants'            => $row['variants'],
						);
					},
					array_values( Checkflow_Stats::steps( $funnel_id, $days ) )
				),
			),
			200
		);
	}

	/**
	 * Funnel list for the builder.
	 *
	 * @return WP_REST_Response
	 */
	public static function funnels() {
		$data = array();
		foreach ( Checkflow_Repository::all() as $funnel ) {
			$data[] = array(
				'id'    => $funnel->id,
				'slug'  => $funnel->slug,
				'name'  => $funnel->name,
				'steps' => count( $funnel->steps ),
			);
		}
		return new WP_REST_Response( $data, 200 );
	}
}
