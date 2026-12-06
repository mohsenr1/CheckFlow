<?php
/**
 * Routes funnel requests and redirects the native WooCommerce pages.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * URL routing for funnels.
 */
class Checkflow_Router {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'init', array( __CLASS__, 'rewrites' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect_native_pages' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ), 20 );
		add_filter( 'redirect_canonical', array( __CLASS__, 'canonical' ) );
		add_action( 'init', array( __CLASS__, 'remember_preview' ), 0 );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'block_preview_order' ), 1 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'block_preview_pay' ), 1, 1 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'block_preview_rest' ), 10, 3 );
		add_filter( 'woocommerce_order_button_html', array( __CLASS__, 'preview_order_button' ) );
	}

	/**
	 * Pretty URLs: /checkflow/{funnel}/{step}/.
	 *
	 * @return void
	 */
	public static function rewrites() {
		add_rewrite_rule( '^checkflow/([^/]+)/?$', 'index.php?cf_funnel=$matches[1]', 'top' );
		add_rewrite_rule( '^checkflow/([^/]+)/([^/]+)/?$', 'index.php?cf_funnel=$matches[1]&cf_step=$matches[2]', 'top' );
	}

	/**
	 * Public query vars.
	 *
	 * @param array $vars Vars.
	 * @return array
	 */
	public static function query_vars( $vars ) {
		$vars[] = 'cf_funnel';
		$vars[] = 'cf_step';
		return $vars;
	}

	/**
	 * Send native cart/checkout traffic into the funnel.
	 *
	 * @return void
	 */
	public static function maybe_redirect_native_pages() {
		if ( is_admin() || wp_doing_ajax() || self::is_post() ) {
			return;
		}

		// A funnel that replaces checkout stops using its own slug for that
		// step: the old funnel URL forwards to the native checkout page.
		if ( ! Checkflow_Resolver::is_native_override() && ! checkflow_is_preview_request() && ! isset( $_GET['cf_variant'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$override_step   = Checkflow_Resolver::step();
			$override_funnel = Checkflow_Resolver::funnel();
			if ( $override_step && 'checkout' === $override_step->type && $override_step->is_virtual() && $override_funnel && $override_funnel->overrides( 'checkout' ) ) {
				$native = checkflow_native_page_url( 'checkout' );
				if ( $native ) {
					wp_safe_redirect( $native, 301 );
					exit;
				}
			}
		}

		if ( isset( $_GET['cf_funnel'] ) || isset( $_GET['cf_step'] ) || isset( $_GET['order-received'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( isset( $_GET['pay_for_order'] ) || isset( $_GET['key'] ) && is_wc_endpoint_url( 'order-pay' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$funnel = Checkflow_Resolver::funnel();
		$step   = Checkflow_Resolver::step();

		// The checkout override is rendered in place on the native checkout
		// URL, so there is nothing to redirect.
		if ( function_exists( 'is_cart' ) && is_cart() && ! $step && $funnel && $funnel->overrides( 'cart' ) ) {
			$cart = $funnel->step_of_type( 'cart' );
			if ( $cart ) {
				$target = $cart->url();
				$current = home_url( add_query_arg( array() ) );
				if ( $target && $target !== $current ) {
					wp_safe_redirect( $target, 302 );
					exit;
				}
			}
		}
	}

	/**
	 * Render virtual steps.
	 *
	 * @return void
	 */
	public static function maybe_render() {
		$step = Checkflow_Resolver::step();
		if ( ! $step ) {
			return;
		}
		$native = Checkflow_Resolver::is_native_override();
		if ( ! $step->is_virtual() && ! $native ) {
			return;
		}
		// A step button posting forward is the funnel sending a shopper on, so
		// the checkout step renders here. Every other POST to the native
		// checkout is WooCommerce processing the order (or re-rendering
		// validation errors) and must stay on its page.
		if ( $native && ! self::is_step_handoff() ) {
			return;
		}
		Checkflow_Steps::render_standalone();
	}

	/**
	 * Whether the request is a POST.
	 *
	 * @return bool
	 */
	protected static function is_post() {
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
	}

	/**
	 * Whether this request is a step button sending a shopper to the next
	 * step. The button posts its data forward with cf_from; WooCommerce's
	 * own checkout submissions carry no such marker.
	 *
	 * @return bool
	 */
	protected static function is_step_handoff() {
		if ( ! self::is_post() ) {
			return true;
		}
		if ( isset( $_POST['wc-ajax'] ) || isset( $_POST['woocommerce-process-checkout-nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return false;
		}
		$from   = isset( $_POST['cf_from'] ) ? sanitize_key( wp_unslash( $_POST['cf_from'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$funnel = Checkflow_Resolver::funnel();
		return '' !== $from && $funnel && (bool) $funnel->step( $from );
	}

	/**
	 * Remember the preview link in a session cookie so the preview bar and
	 * the order guard follow the funnel journey until the browser session
	 * ends, and forget it on ?cf_preview=0.
	 *
	 * @return void
	 */
	public static function remember_preview() {
		if ( ! isset( $_GET['cf_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( checkflow_is_previewing() ) {
			checkflow_set_cookie( 'checkflow_preview', '1', null );
			return;
		}
		checkflow_set_cookie( 'checkflow_preview', '', -1 );
	}

	/**
	 * The preview notice every order guard shows.
	 *
	 * @return string
	 */
	protected static function preview_message() {
		return sprintf(
			/* translators: %s preview off link. */
			__( 'Preview mode is on, so nothing was ordered or paid. <a href="%s">Turn preview off</a> to check out for real.', 'checkflow' ),
			esc_url( checkflow_preview_off_url() )
		);
	}

	/**
	 * Tell a previewing manager why their order was not placed.
	 *
	 * @return void
	 */
	protected static function preview_notice() {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( self::preview_message(), 'error' );
		}
	}

	/**
	 * Replace the Place order button while previewing, so the checkout step
	 * shows its preview state before a click instead of an error after one.
	 * The button cannot submit; the server guard still refuses an order.
	 *
	 * @param string $html Button HTML.
	 * @return string
	 */
	public static function preview_order_button( $html ) {
		if ( ! checkflow_is_preview_request() ) {
			return $html;
		}
		return '<button type="button" class="button alt checkflow-preview-place" disabled aria-disabled="true">' . esc_html__( 'Preview: no order is placed', 'checkflow' ) . '</button>';
	}

	/**
	 * No order can be placed through the classic checkout while previewing,
	 * as the preview bar promises. Only managers can preview, so this
	 * never blocks a real shopper.
	 *
	 * @return void
	 */
	public static function block_preview_order() {
		if ( ! checkflow_is_previewing() ) {
			return;
		}
		self::preview_notice();
	}

	/**
	 * No existing order can be paid through the order-pay page while
	 * previewing: the page posts before the gateway takes a payment, so
	 * send the manager back to it with the reason.
	 *
	 * @param WC_Order $order Order being paid.
	 * @return void
	 */
	public static function block_preview_pay( $order ) {
		if ( ! checkflow_is_previewing() || ! $order instanceof WC_Order ) {
			return;
		}
		self::preview_notice();
		wp_safe_redirect( $order->get_checkout_payment_url() );
		exit;
	}

	/**
	 * No order can be placed or paid through the checkout block/Store API
	 * while previewing: blocking the POST routes before their callbacks
	 * run keeps the block from creating a draft order or calling a
	 * gateway, including express payment buttons.
	 *
	 * @param mixed           $result  Value that short-circuits the request.
	 * @param WP_REST_Server  $server  REST server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function block_preview_rest( $result, $server, $request ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request ) {
			return $result;
		}
		if ( 'POST' !== $request->get_method() || ! checkflow_is_previewing() ) {
			return $result;
		}
		if ( ! preg_match( '#^/wc/store/v\d+/checkout(/|$)#', (string) $request->get_route() ) ) {
			return $result;
		}
		return new WP_Error(
			'checkflow_preview_order',
			wp_strip_all_tags( self::preview_message() ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Avoid canonical redirects stripping funnel query vars.
	 *
	 * @param string $redirect Redirect URL.
	 * @return string|false
	 */
	public static function canonical( $redirect ) {
		if ( get_query_var( 'cf_funnel' ) ) {
			return false;
		}
		return $redirect;
	}
}
