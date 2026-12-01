<?php
/**
 * Conditional payment gateways and shipping methods.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Filters gateways/rates according to the funnel step rules.
 */
class Checkflow_Rules {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'filter_gateways' ), 99 );
		add_filter( 'woocommerce_package_rates', array( __CLASS__, 'filter_shipping' ), 99, 2 );
	}

	/**
	 * Rules for the active checkout step.
	 *
	 * @param string $type payment|shipping.
	 * @return array
	 */
	public static function config( $type ) {
		$step = Checkflow_Bumps::checkout_step();
		if ( ! $step ) {
			return array();
		}
		$variant  = Checkflow_Variants::for_step( $step );
		$settings = $step->settings_for( $variant );
		$key      = 'payment' === $type ? 'payment_rules' : 'shipping_rules';
		$rules    = isset( $settings[ $key ] ) && is_array( $settings[ $key ] ) ? $settings[ $key ] : array();
		return $rules;
	}

	/**
	 * Payment gateways offered in the admin rule builder.
	 *
	 * @return array<string,string>
	 */
	public static function gateway_choices() {
		$out = array();
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways ) {
			return $out;
		}
		foreach ( (array) WC()->payment_gateways->payment_gateways() as $id => $gateway ) {
			$title       = method_exists( $gateway, 'get_title' ) ? $gateway->get_title() : '';
			$out[ $id ] = ( $title ? $title : $id ) . ' (' . $id . ')';
		}
		return $out;
	}

	/**
	 * Shipping methods offered in the admin rule builder.
	 *
	 * @return array<string,string>
	 */
	public static function shipping_choices() {
		$out = array();
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return $out;
		}
		$zones = WC_Shipping_Zones::get_zones();
		$zones[] = array(
			'zone_name'        => __( 'Rest of the world', 'checkflow' ),
			'shipping_methods' => WC_Shipping_Zones::get_zone( 0 )->get_shipping_methods(),
		);
		foreach ( $zones as $zone ) {
			foreach ( (array) $zone['shipping_methods'] as $method ) {
				if ( ! is_object( $method ) ) {
					continue;
				}
				// Rates are keyed `method_id:instance_id` in woocommerce_package_rates.
				$method_id = isset( $method->id ) ? (string) $method->id : '';
				$instance  = method_exists( $method, 'get_instance_id' ) ? (int) $method->get_instance_id() : (int) ( isset( $method->instance_id ) ? $method->instance_id : 0 );
				$rate_id   = '' !== $method_id ? $method_id . ':' . $instance : (string) $instance;
				$title     = method_exists( $method, 'get_title' ) ? $method->get_title() : '';
				$out[ $rate_id ] = $zone['zone_name'] . ' — ' . ( $title ? $title : $rate_id ) . ' (' . $rate_id . ')';
			}
		}
		return $out;
	}

	/**
	 * Remove payment gateways that do not satisfy the configured rules.
	 *
	 * @param array $gateways Gateways.
	 * @return array
	 */
	public static function filter_gateways( $gateways ) {
		$rules = self::config( 'payment' );
		if ( empty( $rules ) || ! is_array( $gateways ) ) {
			return $gateways;
		}

		$context = Checkflow_Conditions::context();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['rules'] ) ) {
				continue;
			}
			if ( ! Checkflow_Conditions::evaluate( $rule['rules'], $context ) ) {
				continue;
			}
			if ( ! empty( $rule['hide'] ) ) {
				foreach ( (array) $rule['hide'] as $gateway_id ) {
					unset( $gateways[ $gateway_id ] );
				}
			}
			if ( ! empty( $rule['allow'] ) ) {
				$allow = (array) $rule['allow'];
				foreach ( array_keys( $gateways ) as $gateway_id ) {
					if ( ! in_array( $gateway_id, $allow, true ) ) {
						unset( $gateways[ $gateway_id ] );
					}
				}
			}
		}

		return $gateways;
	}

	/**
	 * Remove shipping rates that do not satisfy the configured rules.
	 *
	 * @param array $rates   Rates.
	 * @param array $package Package.
	 * @return array
	 */
	public static function filter_shipping( $rates, $package ) {
		$rules = self::config( 'shipping' );
		if ( empty( $rules ) || ! is_array( $rates ) ) {
			return $rates;
		}

		$context = Checkflow_Conditions::context();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['rules'] ) ) {
				continue;
			}
			if ( ! Checkflow_Conditions::evaluate( $rule['rules'], $context ) ) {
				continue;
			}
			$hide = array();
			if ( ! empty( $rule['hide'] ) ) {
				$hide = array_map( 'strval', (array) $rule['hide'] );
			}
			foreach ( $rates as $rate_key => $rate ) {
				$id = method_exists( $rate, 'get_id' ) ? $rate->get_id() : $rate_key;
				if ( in_array( (string) $id, $hide, true ) || in_array( (string) $rate_key, $hide, true ) ) {
					unset( $rates[ $rate_key ] );
				}
			}
			if ( ! empty( $rule['allow'] ) ) {
				foreach ( $rates as $rate_key => $rate ) {
					$id = method_exists( $rate, 'get_id' ) ? $rate->get_id() : $rate_key;
					if ( ! in_array( (string) $id, $rule['allow'], true ) && ! in_array( (string) $rate_key, $rule['allow'], true ) ) {
						unset( $rates[ $rate_key ] );
					}
				}
			}
		}

		return $rates;
	}
}
