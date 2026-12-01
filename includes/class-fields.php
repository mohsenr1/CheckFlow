<?php
/**
 * Conditional checkout fields.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds, hides, requires and validates checkout fields per funnel step/variant.
 */
class Checkflow_Fields {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'filter_fields' ), 60 );
		add_filter( 'woocommerce_checkout_posted_data', array( __CLASS__, 'filter_posted_data' ), 60 );
		add_filter( 'woocommerce_checkout_get_value', array( __CLASS__, 'filter_checkout_value' ), 20, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'apply_customer_location' ), 3 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_custom_fields' ), 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'save_custom_fields' ), 20 );
	}

	/**
	 * Field configuration for the active checkout step.
	 *
	 * @return array
	 */
	public static function settings() {
		$step = Checkflow_Bumps::checkout_step();
		if ( ! $step ) {
			return array();
		}
		$variant  = Checkflow_Variants::for_step( $step );
		$settings = $step->settings_for( $variant );
		$config   = isset( $settings['field_rules'] ) && is_array( $settings['field_rules'] ) ? $settings['field_rules'] : array();
		return wp_parse_args(
			$config,
			array(
				'hide'         => array(),
				'require'      => array(),
				'optional'     => array(),
				'labels'       => array(),
				'placeholders' => array(),
				'defaults'     => array(),
				'custom'       => array(),
				'conditional'  => array(),
				'smart_country' => 0,
			)
		);
	}

	/**
	 * Checkout fields the admin rule table offers.
	 *
	 * @return array<string,string>
	 */
	public static function known_fields() {
		$fields = array(
			'billing_first_name'  => __( 'Billing: first name', 'checkflow' ),
			'billing_last_name'   => __( 'Billing: last name', 'checkflow' ),
			'billing_company'     => __( 'Billing: company', 'checkflow' ),
			'billing_country'     => __( 'Billing: country', 'checkflow' ),
			'billing_address_1'   => __( 'Billing: address line 1', 'checkflow' ),
			'billing_address_2'   => __( 'Billing: address line 2', 'checkflow' ),
			'billing_city'        => __( 'Billing: city', 'checkflow' ),
			'billing_state'       => __( 'Billing: state', 'checkflow' ),
			'billing_postcode'    => __( 'Billing: postcode', 'checkflow' ),
			'billing_phone'       => __( 'Billing: phone', 'checkflow' ),
			'billing_email'       => __( 'Billing: email', 'checkflow' ),
			'shipping_first_name' => __( 'Shipping: first name', 'checkflow' ),
			'shipping_last_name'  => __( 'Shipping: last name', 'checkflow' ),
			'shipping_company'    => __( 'Shipping: company', 'checkflow' ),
			'shipping_country'    => __( 'Shipping: country', 'checkflow' ),
			'shipping_address_1'  => __( 'Shipping: address line 1', 'checkflow' ),
			'shipping_address_2'  => __( 'Shipping: address line 2', 'checkflow' ),
			'shipping_city'       => __( 'Shipping: city', 'checkflow' ),
			'shipping_state'      => __( 'Shipping: state', 'checkflow' ),
			'shipping_postcode'   => __( 'Shipping: postcode', 'checkflow' ),
			'shipping_phone'      => __( 'Shipping: phone', 'checkflow' ),
			'order_comments'      => __( 'Order notes', 'checkflow' ),
		);

		/**
		 * Filter the checkout fields listed in the admin field rules table.
		 *
		 * @param array $fields Field key => label.
		 */
		return apply_filters( 'checkflow_field_rule_fields', $fields );
	}

	/**
	 * Countries the store is allowed to sell to.
	 *
	 * @return array<string,string>
	 */
	public static function selling_countries() {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return array();
		}
		$countries = (array) WC()->countries->get_allowed_countries();
		return $countries;
	}

	/**
	 * The single country the store sells to, when there is exactly one.
	 *
	 * @return string Country code, or an empty string.
	 */
	public static function only_selling_country() {
		$countries = self::selling_countries();
		if ( 1 !== count( $countries ) ) {
			return '';
		}
		$codes = array_keys( $countries );
		return sanitize_text_field( (string) $codes[0] );
	}

	/**
	 * Values that hidden/empty fields should fall back to.
	 *
	 * @param array|null $config Field rule config.
	 * @return array<string,string>
	 */
	public static function field_defaults( $config = null ) {
		$config   = is_array( $config ) ? $config : self::settings();
		$defaults = array();

		if ( ! empty( $config['smart_country'] ) ) {
			$country = self::only_selling_country();
			if ( '' !== $country ) {
				$defaults['billing_country']  = $country;
				$defaults['shipping_country'] = $country;
			}
		}

		$rows = isset( $config['defaults'] ) && is_array( $config['defaults'] ) ? $config['defaults'] : array();
		foreach ( $rows as $key => $value ) {
			$key = sanitize_key( $key );
			if ( '' === $key || ! is_scalar( $value ) ) {
				continue;
			}
			$defaults[ $key ] = (string) $value;
		}

		$clean = array();
		foreach ( $defaults as $key => $value ) {
			$value = self::sanitize_default( $key, $value, $clean );
			if ( '' !== $value ) {
				$clean[ $key ] = $value;
			}
		}
		return $clean;
	}

	/**
	 * Validate a default value against WooCommerce's field expectations.
	 *
	 * @param string $key      Field key.
	 * @param string $value    Raw value.
	 * @param array  $resolved Defaults already accepted (used for states).
	 * @return string
	 */
	protected static function sanitize_default( $key, $value, $resolved ) {
		$value = trim( sanitize_text_field( (string) $value ) );
		if ( '' === $value ) {
			return '';
		}

		if ( '_country' === substr( $key, -8 ) ) {
			$value = strtoupper( $value );
			$selling = self::selling_countries();
			if ( ! in_array( $value, array_map( 'strval', array_keys( $selling ) ), true ) ) {
				return '';
			}
			return $value;
		}

		if ( '_state' === substr( $key, -6 ) ) {
			if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
				return '';
			}
			$prefix  = 0 === strpos( $key, 'shipping_' ) ? 'shipping_country' : 'billing_country';
			$country = isset( $resolved[ $prefix ] ) ? $resolved[ $prefix ] : '';
			if ( '' === $country ) {
				return '';
			}
			$states = (array) WC()->countries->get_states( $country );
			if ( ! isset( $states[ $value ] ) ) {
				return '';
			}
			return $value;
		}

		if ( '_email' === substr( $key, -6 ) ) {
			return sanitize_email( $value );
		}

		if ( '_phone' === substr( $key, -6 ) ) {
			return preg_replace( '/[^0-9+()\-\s]/', '', $value );
		}

		return $value;
	}

	/**
	 * Apply the configuration to the WooCommerce field array.
	 *
	 * @param array $fields Checkout fields.
	 * @return array
	 */
	public static function filter_fields( $fields ) {
		$config = self::settings();
		if ( ! $config ) {
			return $fields;
		}

		foreach ( $fields as $group => $group_fields ) {
			foreach ( (array) $group_fields as $key => $field ) {
				if ( in_array( $key, (array) $config['hide'], true ) ) {
					unset( $fields[ $group ][ $key ] );
					continue;
				}
				if ( in_array( $key, (array) $config['require'], true ) ) {
					$fields[ $group ][ $key ]['required'] = true;
				}
				if ( in_array( $key, (array) $config['optional'], true ) ) {
					$fields[ $group ][ $key ]['required'] = false;
				}
				if ( ! empty( $config['labels'][ $key ] ) ) {
					$fields[ $group ][ $key ]['label'] = $config['labels'][ $key ];
				}
				if ( ! empty( $config['placeholders'][ $key ] ) ) {
					$fields[ $group ][ $key ]['placeholder'] = $config['placeholders'][ $key ];
				}
			}
		}

		$defaults = self::field_defaults( $config );
		foreach ( $defaults as $key => $value ) {
			foreach ( array( 'billing', 'shipping', 'order' ) as $group ) {
				if ( isset( $fields[ $group ][ $key ] ) && 'country' !== $fields[ $group ][ $key ]['type'] ) {
					$fields[ $group ][ $key ]['default'] = $value;
				}
			}
		}

		foreach ( (array) $config['custom'] as $custom ) {
			$key = isset( $custom['key'] ) ? sanitize_key( $custom['key'] ) : '';
			if ( ! $key ) {
				continue;
			}
			$key = 0 === strpos( $key, 'checkflow_' ) ? $key : 'checkflow_' . $key;
			if ( isset( $fields['billing'][ $key ] ) || isset( $fields['shipping'][ $key ] ) ) {
				continue;
			}
			$type = isset( $custom['type'] ) ? $custom['type'] : 'text';
			$allowed_types = array( 'text', 'textarea', 'select', 'checkbox', 'number', 'tel', 'email', 'date' );
			$type = in_array( $type, $allowed_types, true ) ? $type : 'text';

			$field = array(
				'type'        => $type,
				'label'       => isset( $custom['label'] ) ? $custom['label'] : $key,
				'required'    => ! empty( $custom['required'] ),
				'class'       => array( 'form-row-wide' ),
				'priority'    => isset( $custom['priority'] ) ? (int) $custom['priority'] : 60,
				'placeholder' => isset( $custom['placeholder'] ) ? $custom['placeholder'] : '',
				'custom_attributes' => array( 'data-checkflow-custom' => '1' ),
			);
			if ( 'select' === $type && ! empty( $custom['options'] ) ) {
				$options = array();
				foreach ( (array) $custom['options'] as $option ) {
					$value             = is_array( $option ) && isset( $option['value'] ) ? $option['value'] : $option;
					$label             = is_array( $option ) && isset( $option['label'] ) ? $option['label'] : $value;
					$options[ $value ] = $label;
				}
				$field['options'] = $options;
			}
			$fields['billing'][ $key ] = $field;
		}

		return $fields;
	}

	/**
	 * Render a default value for an empty checkout field.
	 *
	 * @param string $value Current value.
	 * @param string $input Field key.
	 * @return string
	 */
	public static function filter_checkout_value( $value, $input ) {
		if ( '' !== (string) $value ) {
			return $value;
		}
		$defaults = self::field_defaults();
		return isset( $defaults[ $input ] ) ? $defaults[ $input ] : $value;
	}

	/**
	 * Seed the WooCommerce customer's country before totals are calculated.
	 *
	 * Hidden country fields still have to influence taxes and shipping, so the
	 * default is written to the customer/session as soon as checkout loads.
	 *
	 * @return void
	 */
	public static function apply_customer_location() {
		if ( is_admin() || wp_doing_ajax() || ! function_exists( 'WC' ) || ! WC()->customer ) {
			return;
		}
		$step = Checkflow_Resolver::step();
		if ( ! $step || 'checkout' !== $step->type ) {
			return;
		}
		$defaults = self::field_defaults();
		if ( empty( $defaults['billing_country'] ) && empty( $defaults['shipping_country'] ) ) {
			return;
		}
		$customer = WC()->customer;
		$changed  = false;
		$billing  = isset( $defaults['billing_country'] ) ? $defaults['billing_country'] : $defaults['shipping_country'];
		$shipping = isset( $defaults['shipping_country'] ) ? $defaults['shipping_country'] : $billing;

		if ( '' === (string) $customer->get_billing_country() && '' !== $billing ) {
			$customer->set_billing_country( $billing );
			$changed = true;
		}
		if ( '' === (string) $customer->get_shipping_country() && '' !== $shipping ) {
			$customer->set_shipping_country( $shipping );
			$changed = true;
		}
		if ( $changed ) {
			$customer->save();
		}
	}

	/**
	 * Remove values of conditional fields whose conditions are not met, fill in
	 * defaults, and synthesize an email when the store runs without addresses.
	 *
	 * @param array $data Posted checkout data.
	 * @return array
	 */
	public static function filter_posted_data( $data ) {
		$config = self::settings();
		if ( $config && ! empty( $config['conditional'] ) ) {
			$context = Checkflow_Conditions::context();
			$context['data'] = array_merge( (array) ( isset( $context['data'] ) ? $context['data'] : array() ), (array) $data );
			foreach ( (array) $config['conditional'] as $rule ) {
				$field = isset( $rule['field'] ) ? sanitize_key( $rule['field'] ) : '';
				if ( ! $field || empty( $rule['rules'] ) ) {
					continue;
				}
				if ( ! Checkflow_Conditions::evaluate( $rule['rules'], $context ) ) {
					unset( $data[ $field ] );
				}
			}
		}

		foreach ( self::field_defaults( $config ) as $key => $default ) {
			if ( ! isset( $data[ $key ] ) || '' === trim( (string) $data[ $key ] ) ) {
				$data[ $key ] = $default;
			}
		}

		if ( empty( $data['billing_email'] ) ) {
			$funnel = Checkflow_Resolver::funnel();
			$auth   = Checkflow_Auth::config( $funnel );
			if ( $funnel && 'optional' !== $auth['email_policy'] ) {
				$phone = isset( $data['billing_phone'] ) ? preg_replace( '/[^0-9]/', '', (string) $data['billing_phone'] ) : '';
				$local = $phone ? $phone : 'guest' . wp_rand( 1000, 9999 );
				$data['billing_email'] = $local . '@' . checkflow_setting( 'guest_email_domain', 'no-email.invalid' );
			}
		}

		return $data;
	}

	/**
	 * Persist custom field values on the order.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function save_custom_fields( $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}
		$config = self::settings();
		if ( empty( $config['custom'] ) ) {
			return;
		}
		foreach ( (array) $config['custom'] as $custom ) {
			$key = isset( $custom['key'] ) ? sanitize_key( $custom['key'] ) : '';
			if ( ! $key ) {
				continue;
			}
			$key = 0 === strpos( $key, 'checkflow_' ) ? $key : 'checkflow_' . $key;
			if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				continue;
			}
			$raw   = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$value = is_array( $raw ) ? implode( ', ', array_map( 'sanitize_text_field', $raw ) ) : sanitize_textarea_field( (string) $raw );
			$order->update_meta_data( '_' . $key, $value );
		}
		$order->save();
	}

	/**
	 * Page-builder field mappings for the current step.
	 *
	 * @return array<int,array{source:string,target:string}>
	 */
	public static function field_map() {
		$step = Checkflow_Resolver::step();
		if ( ! $step ) {
			return array();
		}
		$variant  = Checkflow_Variants::for_step( $step );
		$settings = $step->settings_for( $variant );
		$rows     = isset( $settings['field_map'] ) && is_array( $settings['field_map'] ) ? $settings['field_map'] : array();
		$map      = array();
		foreach ( $rows as $row ) {
			$source = isset( $row['source'] ) ? trim( (string) $row['source'] ) : '';
			$target = isset( $row['target'] ) ? sanitize_key( $row['target'] ) : '';
			if ( '' === $source || '' === $target ) {
				continue;
			}
			$map[] = array(
				'source' => $source,
				'target' => $target,
			);
		}
		return $map;
	}

	/**
	 * Client-side configuration for dynamic visibility.
	 *
	 * @return array
	 */
	public static function js_config() {
		$config = self::settings();
		if ( ! $config ) {
			return array( 'conditional' => array() );
		}
		return array(
			'conditional' => array_values( (array) $config['conditional'] ),
			'defaults'    => (object) self::field_defaults( $config ),
		);
	}
}
