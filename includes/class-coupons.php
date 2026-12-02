<?php
/**
 * Conditional coupons.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applies coupons to the cart when a step's coupon conditions match.
 *
 * Rules live on the step (`settings.coupon_rules`) as one condition plus a
 * coupon code each, using the same rule grammar as gateways, shipping and
 * step conditions. Coupons are applied, never removed: WooCommerce's own
 * restrictions, usage limits and expiry decide whether they stick.
 */
class Checkflow_Coupons {

	/** @var bool */
	protected static $applying = false;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		// template_redirect is late enough that WooCommerce has loaded the cart
		// from the session, and early enough that totals and the rendered
		// checkout already include the coupon.
		add_action( 'template_redirect', array( __CLASS__, 'maybe_apply' ), 15 );
	}

	/**
	 * Coupon rules for the step being viewed.
	 *
	 * @return array
	 */
	public static function config() {
		$step = Checkflow_Resolver::step();
		if ( ! $step ) {
			$step = Checkflow_Bumps::checkout_step();
		}
		if ( ! $step ) {
			return array();
		}
		$variant  = Checkflow_Variants::for_step( $step );
		$settings = $step->settings_for( $variant );
		return isset( $settings['coupon_rules'] ) && is_array( $settings['coupon_rules'] ) ? $settings['coupon_rules'] : array();
	}

	/**
	 * Coupon codes whose single condition matches the current context.
	 *
	 * @param array $rules Flat rules: source, operator, value, code.
	 * @return string[]
	 */
	public static function matching( $rules ) {
		$context = Checkflow_Conditions::context();
		$codes   = array();
		foreach ( (array) $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['code'] ) ) {
				continue;
			}
			$condition = array(
				'all' => array(
					array(
						'source'   => isset( $rule['source'] ) ? $rule['source'] : '',
						'operator' => isset( $rule['operator'] ) ? $rule['operator'] : 'is',
						'value'    => isset( $rule['value'] ) ? $rule['value'] : '',
					),
				),
			);
			if ( Checkflow_Conditions::evaluate( $condition, $context ) ) {
				$codes[] = (string) $rule['code'];
			}
		}
		return array_values( array_unique( $codes ) );
	}

	/**
	 * Apply every matching coupon that is not in the cart yet.
	 *
	 * @param array|null $rules Rules to use instead of the active step's.
	 * @return void
	 */
	public static function maybe_apply( $rules = null ) {
		if ( self::$applying || is_admin() || ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}
		// Hooks pass '' for a no-argument action, so only an array is an
		// explicit override; anything else means "read the active step".
		$rules = is_array( $rules ) ? $rules : self::config();
		if ( ! $rules ) {
			return;
		}
		$codes = self::matching( $rules );
		if ( ! $codes ) {
			return;
		}

		self::$applying = true;
		$applied        = array_map( 'strtolower', (array) WC()->cart->get_applied_coupons() );
		foreach ( $codes as $code ) {
			if ( in_array( strtolower( $code ), $applied, true ) ) {
				continue;
			}
			$result = WC()->cart->apply_coupon( $code );
			if ( is_wp_error( $result ) ) {
				checkflow_log( 'Coupon ' . $code . ' could not be applied automatically: ' . $result->get_error_message(), 'error' );
				continue;
			}
			$applied[] = strtolower( $code );
		}
		self::$applying = false;
	}
}
