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
		if ( is_admin() || wp_doing_ajax() || 'GET' !== strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET' ) ) {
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
		// GET only: a POST to the native checkout is WooCommerce processing the
		// order (or re-rendering validation errors) and must stay on its page.
		if ( $native && isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) ) {
			return;
		}
		Checkflow_Steps::render_standalone();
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
