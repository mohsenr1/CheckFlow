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

	/** @var array<string,bool> Conditional fields removed from the posted data. */
	protected static $suppressed = array();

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
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'render_admin_order_fields' ), 20 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'render_order_fields' ), 20 );
		add_action( 'woocommerce_email_order_meta', array( __CLASS__, 'render_email_order_fields' ), 20, 4 );
		add_filter( 'woocommerce_admin_shipping_fields', array( __CLASS__, 'filter_admin_block_fields' ), 20, 2 );
		add_filter( 'woocommerce_filter_fields_for_order_confirmation', array( __CLASS__, 'filter_block_confirmation_fields' ), 10, 4 );
		// The block checkout only renders fields that the Additional Fields
		// API knows about, so the plugin's own fields are registered there
		// as well and the value is mirrored onto the classic meta key.
		add_action( 'woocommerce_init', array( __CLASS__, 'register_block_fields' ), 20 );
		add_action( 'woocommerce_set_additional_field_value', array( __CLASS__, 'mirror_block_value' ), 10, 4 );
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
			if ( 'date' === $type ) {
				$date = Checkflow_Calendar::resolve_field( $custom );
				$field['custom_attributes']['data-cf-date']        = '1';
				$field['custom_attributes']['data-calendar']       = $date['calendar'];
				$field['custom_attributes']['data-picker']         = $date['picker'];
				$field['custom_attributes']['data-style']          = $date['style'];
				$field['custom_attributes']['data-lang']           = $date['lang'];
				$field['custom_attributes']['data-digits']         = $date['digits'];
				$field['custom_attributes']['data-week-start']     = $date['week_start'];
				$field['custom_attributes']['data-format']         = $date['format'];
				$field['custom_attributes']['data-date-placeholder'] = isset( $custom['placeholder'] ) ? sanitize_text_field( (string) $custom['placeholder'] ) : '';
			}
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
		self::$suppressed = array();
		$config = self::settings();
		if ( $config && ! empty( $config['conditional'] ) ) {
			$context = Checkflow_Conditions::context();
			$context['data'] = array_merge( (array) ( isset( $context['data'] ) ? $context['data'] : array() ), (array) $data );
			// The checkout form carries the address being submitted, which is
			// newer than the customer session a background AJAX refresh may not
			// have written yet. Evaluate against those posted values.
			$context['geo'] = self::geo_from_posted_data( $data, ! empty( $context['cart']['needs_shipping'] ) );
			foreach ( (array) $config['conditional'] as $rule ) {
				$field = isset( $rule['field'] ) ? sanitize_key( $rule['field'] ) : '';
				if ( ! $field || empty( $rule['rules'] ) ) {
					continue;
				}
				if ( ! Checkflow_Conditions::evaluate( $rule['rules'], $context ) ) {
					unset( $data[ $field ] );
					self::$suppressed[ $field ] = true;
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
			if ( isset( self::$suppressed[ $key ] ) ) {
				continue;
			}
			if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				continue;
			}
			$raw   = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$value = is_array( $raw ) ? implode( ', ', array_map( 'sanitize_text_field', $raw ) ) : sanitize_textarea_field( (string) $raw );
			$value = self::normalize_custom_value( $custom, $value );
			$order->update_meta_data( '_' . $key, $value );
		}
		$order->save();
	}

	/**
	 * Normalize one custom field value for storage.
	 *
	 * A date field stores the standard ISO date (YYYY-MM-DD). A picked date
	 * in another calendar is converted with the field's calendar; a value
	 * that is already an ISO date stays as it is.
	 *
	 * @param array $custom Custom field configuration.
	 * @param mixed $value  Raw value.
	 * @return string
	 */
	public static function normalize_custom_value( $custom, $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		$type  = isset( $custom['type'] ) ? sanitize_key( (string) $custom['type'] ) : 'text';
		if ( 'date' !== $type ) {
			return $value;
		}
		$value = trim( $value );
		if ( '' === $value || Checkflow_Calendar::is_iso_date( $value ) ) {
			return $value;
		}
		$date = Checkflow_Calendar::resolve_field( $custom );
		return Checkflow_Calendar::to_standard( $value, $date['calendar'] );
	}

	/**
	 * Custom field configuration for a field key.
	 *
	 * @param string     $key    Field key.
	 * @param array|null $config Field rule config; current checkout when null.
	 * @return array Custom field config, or empty array when not found.
	 */
	public static function custom_field_config( $key, $config = null ) {
		if ( ! is_array( $config ) ) {
			$config = self::block_settings();
			if ( empty( $config['custom'] ) ) {
				$config = self::settings();
			}
		}
		$key     = sanitize_key( (string) $key );
		$key     = 0 === strpos( $key, 'checkflow_' ) ? $key : 'checkflow_' . $key;
		$customs = self::custom_fields( $config );
		return isset( $customs[ $key ] ) ? $customs[ $key ] : array();
	}

	/**
	 * Field rule config belonging to an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function config_for_order( $order ) {
		$step = null;
		if ( $order && is_a( $order, 'WC_Order' ) ) {
			$step_id = (int) $order->get_meta( '_checkflow_step_id' );
			$step    = $step_id ? Checkflow_Repository::get_step( $step_id ) : null;
		}
		if ( $step ) {
			$variant_id = (int) $order->get_meta( '_checkflow_variant_id' );
			$variant    = null;
			if ( $variant_id ) {
				foreach ( $step->variants() as $candidate ) {
					if ( (int) $candidate->id === $variant_id ) {
						$variant = $candidate;
						break;
					}
				}
			}
			$settings = $step->settings_for( $variant );
			$rules    = isset( $settings['field_rules'] ) && is_array( $settings['field_rules'] ) ? $settings['field_rules'] : array();
			if ( ! empty( $rules['custom'] ) ) {
				return $rules;
			}
		}
		$config = self::settings();
		if ( empty( $config['custom'] ) ) {
			$config = self::block_settings();
		}
		return is_array( $config ) ? $config : array();
	}

	/**
	 * Value of a custom field for display.
	 *
	 * Date fields show the saved ISO date in the calendar chosen for the
	 * field; every other field shows its stored value.
	 *
	 * The PDF uses bundled fonts that have no Chinese glyphs, so a Chinese
	 * display falls back to numeric calendar dates with Latin digits there.
	 *
	 * @param array $custom Custom field configuration.
	 * @param mixed $value  Stored value.
	 * @param bool  $pdf    Whether the value is for the invoice PDF.
	 * @return string
	 */
	public static function custom_field_display( $custom, $value, $pdf = false ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		$type  = isset( $custom['type'] ) ? sanitize_key( (string) $custom['type'] ) : 'text';
		if ( 'date' !== $type || '' === $value ) {
			return $value;
		}
		$date = Checkflow_Calendar::resolve_field( $custom );
		$iso  = Checkflow_Calendar::is_iso_date( $value ) ? $value : Checkflow_Calendar::to_standard( $value, $date['calendar'] );
		if ( '' === $iso ) {
			return $value;
		}
		$display = Checkflow_Calendar::format_iso( $iso, $date['calendar'], $date );
		if ( $pdf && '' !== $display && preg_match( '/[\x{2E80}-\x{9FFF}\x{F900}-\x{FAFF}\x{20000}-\x{2FFFF}]/u', $display ) ) {
			$safe = Checkflow_Calendar::format_iso(
				$iso,
				$date['calendar'],
				array_merge(
					$date,
					array(
						'lang'   => 'en',
						'digits' => 'latin',
						'format' => 'numeric',
					)
				)
			);
			if ( '' !== $safe ) {
				$display = $safe;
			}
		}
		return '' !== $display ? $display : $value;
	}

	/**
	 * Saved custom checkout field values of an order, for display.
	 *
	 * @param WC_Order $order Order.
	 * @param bool     $pdf   Whether the rows are for the invoice PDF.
	 * @return array<int,array{key:string,label:string,value:string,display:string}>
	 */
	public static function order_field_rows( $order, $pdf = false ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return array();
		}
		$rows = array();
		foreach ( self::custom_fields( self::config_for_order( $order ) ) as $key => $custom ) {
			$raw = $order->get_meta( '_' . $key );
			if ( ! is_scalar( $raw ) || '' === trim( (string) $raw ) ) {
				continue;
			}
			$label  = isset( $custom['label'] ) && '' !== trim( (string) $custom['label'] ) ? sanitize_text_field( (string) $custom['label'] ) : $key;
			$rows[] = array(
				'key'     => $key,
				'label'   => $label,
				'value'   => (string) $raw,
				'display' => self::custom_field_display( $custom, $raw, $pdf ),
			);
		}
		return $rows;
	}

	/**
	 * Show custom checkout fields on the order edit screen.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function render_admin_order_fields( $order ) {
		$rows = self::order_field_rows( $order );
		if ( ! $rows ) {
			return;
		}
		echo '<div class="checkflow-order-fields"><h3>' . esc_html__( 'Checkout fields', 'checkflow' ) . '</h3>';
		foreach ( $rows as $row ) {
			echo '<p><strong>' . esc_html( $row['label'] ) . ':</strong> ' . esc_html( $row['display'] ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Show custom checkout fields on the customer order details page.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function render_order_fields( $order ) {
		$rows = self::order_field_rows( $order );
		if ( ! $rows ) {
			return;
		}
		echo '<section class="checkflow-order-fields"><h2>' . esc_html__( 'Checkout fields', 'checkflow' ) . '</h2>';
		foreach ( $rows as $row ) {
			echo '<p><strong>' . esc_html( $row['label'] ) . ':</strong> ' . esc_html( $row['display'] ) . '</p>';
		}
		echo '</section>';
	}

	/**
	 * Hide Checkflow block fields from WooCommerce's confirmation lists.
	 *
	 * The customer order details page, order confirmation page and order
	 * emails print the fields in the Checkflow panel with the chosen
	 * calendar, so WooCommerce's own Additional information list would
	 * repeat the raw ISO values.
	 *
	 * @param bool  $show    Whether WooCommerce shows the field.
	 * @param array $field   Field definition and value.
	 * @param array $fields  All fields in the list.
	 * @param array $context Context supplied by WooCommerce.
	 * @return bool
	 */
	public static function filter_block_confirmation_fields( $show, $field = array(), $fields = array(), $context = array() ) {
		if ( ! $show ) {
			return $show;
		}
		$id = isset( $field['id'] ) ? (string) $field['id'] : '';
		if ( '' === $id || ( 0 !== strpos( $id, 'checkflow/' ) && false === strpos( $id, '/checkflow/' ) ) ) {
			return $show;
		}
		$caller  = isset( $context['caller'] ) ? (string) $context['caller'] : '';
		$callers = array(
			'CheckoutFieldsFrontend::render_order_other_fields',
			'WC_Email::additional_checkout_fields',
			'AdditionalFields::render_content',
		);
		return in_array( $caller, $callers, true ) ? false : $show;
	}

	/**
	 * Show custom checkout fields in order emails.
	 *
	 * @param WC_Order      $order         Order.
	 * @param bool          $sent_to_admin Whether the email goes to the admin.
	 * @param bool          $plain_text    Whether the email is plain text.
	 * @param WC_Email|null $email         Email object.
	 * @return void
	 */
	public static function render_email_order_fields( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( ! is_a( $order, 'WC_Order' ) ) {
			return;
		}
		$rows = self::order_field_rows( $order );
		if ( ! $rows ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Checkout fields', 'checkflow' ) . ":\n";
			foreach ( $rows as $row ) {
				echo esc_html( $row['label'] ) . ': ' . esc_html( $row['display'] ) . "\n";
			}
			return;
		}
		echo '<h2>' . esc_html__( 'Checkout fields', 'checkflow' ) . '</h2><p>';
		$parts = array();
		foreach ( $rows as $row ) {
			$parts[] = '<strong>' . esc_html( $row['label'] ) . ':</strong> ' . esc_html( $row['display'] );
		}
		echo wp_kses_post( implode( '<br>', $parts ) ) . '</p>';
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
			'conditional'   => array_values( (array) $config['conditional'] ),
			'defaults'      => (object) self::field_defaults( $config ),
			'needsShipping' => function_exists( 'WC' ) && WC()->cart ? (bool) WC()->cart->needs_shipping() : false,
		);
	}

	/**
	 * Geo values for the address a classic checkout submission will use.
	 *
	 * The shipping address wins when the cart needs shipping and that field
	 * has a value; an empty shipping field falls back to billing, exactly as
	 * WooCommerce ships to billing until the shopper fills it. This mirrors
	 * the context Checkflow_Conditions builds from the customer session, but
	 * reads the posted form so a just-changed address is not missed.
	 *
	 * @param array $data           Posted checkout data.
	 * @param bool  $needs_shipping Whether the cart needs shipping.
	 * @return array<string,string>
	 */
	public static function geo_from_posted_data( $data, $needs_shipping = false ) {
		$data = is_array( $data ) ? $data : array();
		$geo  = array();
		foreach ( array( 'country', 'state', 'postcode', 'city' ) as $key ) {
			$billing      = isset( $data[ 'billing_' . $key ] ) && is_scalar( $data[ 'billing_' . $key ] ) ? sanitize_text_field( (string) $data[ 'billing_' . $key ] ) : '';
			$geo[ $key ] = $billing;
		}
		if ( $needs_shipping ) {
			foreach ( array( 'country', 'state', 'postcode', 'city' ) as $key ) {
				$shipping = isset( $data[ 'shipping_' . $key ] ) && is_scalar( $data[ 'shipping_' . $key ] ) ? sanitize_text_field( (string) $data[ 'shipping_' . $key ] ) : '';
				if ( '' !== $shipping ) {
					$geo[ $key ] = $shipping;
				}
			}
		}
		return $geo;
	}

	/**
	 * Custom fields configured on the checkout step.
	 *
	 * Classic checkout adds them to the billing group and saves them on the
	 * order, and the block registers the same rows through the Additional
	 * Fields API, so both checkouts offer the same fields under the same
	 * names (the `checkflow_` prefix is kept because the order meta and the
	 * condition sources already use it).
	 *
	 * @param array|null $config Field rule config.
	 * @return array<string,array> Normalized key => custom row.
	 */
	public static function custom_fields( $config = null ) {
		$config = is_array( $config ) ? $config : self::settings();
		if ( ! $config || empty( $config['custom'] ) || ! is_array( $config['custom'] ) ) {
			return array();
		}
		$fields = array();
		foreach ( $config['custom'] as $custom ) {
			if ( ! is_array( $custom ) ) {
				continue;
			}
			$key = isset( $custom['key'] ) ? sanitize_key( $custom['key'] ) : '';
			if ( '' === $key ) {
				continue;
			}
			$key = 0 === strpos( $key, 'checkflow_' ) ? $key : 'checkflow_' . $key;
			if ( isset( $fields[ $key ] ) ) {
				continue;
			}
			$custom['key'] = $key;
			$type          = isset( $custom['type'] ) ? sanitize_key( (string) $custom['type'] ) : 'text';
			if ( 'date' === $type ) {
				$date = Checkflow_Calendar::resolve_field( $custom );
				$custom['calendar']   = $date['calendar'];
				$custom['picker']     = $date['picker'];
				$custom['style']      = $date['style'];
				$custom['lang']       = $date['lang'];
				$custom['digits']     = $date['digits'];
				$custom['week_start'] = $date['week_start'];
				$custom['format']     = $date['format'];
			}
			$fields[ $key ] = $custom;
		}
		return $fields;
	}

	/**
	 * Fields the “show this field when” picker offers.
	 *
	 * WooCommerce's own fields come first, then the fields this step adds,
	 * so a custom field can be shown or hidden conditionally in both
	 * checkouts.
	 *
	 * @param array|null $config Field rule config.
	 * @return array<string,string> Key => label.
	 */
	public static function conditional_fields( $config = null ) {
		$fields = self::known_fields();
		foreach ( self::custom_fields( $config ) as $key => $custom ) {
			$fields[ $key ] = isset( $custom['label'] ) && '' !== trim( (string) $custom['label'] ) ? sanitize_text_field( (string) $custom['label'] ) : $key;
		}
		return $fields;
	}

	/**
	 * Id a custom field is registered under in the Checkout block.
	 *
	 * @param string $key Normalized field key.
	 * @return string
	 */
	public static function block_id( $key ) {
		$key = (string) $key;
		return 'checkflow/' . ( 0 === strpos( $key, 'checkflow_' ) ? substr( $key, strlen( 'checkflow_' ) ) : $key );
	}

	/**
	 * Field rule config for the block checkout registration.
	 *
	 * Registration runs on `woocommerce_init`, before the request is
	 * resolved, so the step comes from the session or from the funnel that
	 * replaces checkout rather than from the current URL.
	 *
	 * @return array
	 */
	public static function block_settings() {
		// A block checkout page runs the field rules of the step assigned
		// to that page. The request is not resolved yet at registration
		// time (and a Store API request never reaches `wp`), so the page
		// identifies the step directly.
		$step = null;
		if ( function_exists( 'wc_get_page_id' ) ) {
			$page_id = (int) wc_get_page_id( 'checkout' );
			$stored  = $page_id > 0 ? Checkflow_Repository::step_for_page( $page_id ) : null;
			if ( $stored && 'checkout' === $stored->type ) {
				$step = $stored;
			}
		}
		if ( ! $step ) {
			$step = Checkflow_Bumps::checkout_step();
		}
		if ( ! $step ) {
			$funnel = Checkflow_Repository::override_funnel();
			$step   = $funnel ? $funnel->step_of_type( 'checkout' ) : null;
		}
		if ( ! $step ) {
			return array();
		}
		$variant  = Checkflow_Variants::for_step( $step );
		$settings = $step->settings_for( $variant );
		$config   = isset( $settings['field_rules'] ) && is_array( $settings['field_rules'] ) ? $settings['field_rules'] : array();
		return wp_parse_args(
			$config,
			array(
				'custom'      => array(),
				'conditional' => array(),
			)
		);
	}

	/**
	 * Registration options for the Checkout block's Additional Fields API.
	 *
	 * Only the fields this plugin adds are registered: the API adds fields,
	 * it cannot hide or require a WooCommerce field, so the hide, require
	 * and label rules on WooCommerce's own fields stay with the classic
	 * checkout. A custom field that a conditional rule names is hidden and
	 * required by a JSON Schema for the conditions the block can follow
	 * (the billing address, the cart count and total, and the other
	 * custom fields); a rule it cannot describe leaves the field visible
	 * and optional, because the API has no validator for it.
	 *
	 * @param array|null $config Field rule config.
	 * @return array<string,array> Field id => registration options.
	 */
	public static function block_fields( $config = null ) {
		$config  = is_array( $config ) ? $config : self::block_settings();
		$customs = self::custom_fields( $config );
		if ( ! $customs ) {
			return array();
		}

		$fields = array();
		foreach ( $customs as $key => $custom ) {
			$label    = isset( $custom['label'] ) && '' !== trim( (string) $custom['label'] ) ? sanitize_text_field( (string) $custom['label'] ) : $key;
			$required = ! empty( $custom['required'] );
			$options  = self::block_options( $custom );
			$type     = isset( $custom['type'] ) ? sanitize_key( (string) $custom['type'] ) : 'text';
			$is_date  = 'date' === $type;
			if ( 'select' === $type && ! $options ) {
				$type = 'text';
			}
						$type = in_array( $type, array( 'select', 'checkbox' ), true ) ? $type : 'text';


			$rules = self::conditional_rules( $key, $config );
			$match = $rules && 1 === count( $rules ) ? self::block_schema( $rules[0], $customs ) : null;
			$unmet = $match ? self::block_schema( $rules[0], $customs, true ) : null;

			$field = array(
				'id'                => self::block_id( $key ),
				'label'             => $label,
				'location'          => 'order',
				'type'              => $type,
				'attributes'        => array( 'data-checkflow-field' => $key ),
				'sanitize_callback' => self::block_sanitize_callback( $is_date ? 'date' : $type, $custom ),
			);
			if ( $is_date ) {
				$date = Checkflow_Calendar::resolve_field( $custom );
				$field['attributes']['data-cf-date']    = '1';
				$field['attributes']['data-calendar']   = $date['calendar'];
				$field['attributes']['data-picker']     = $date['picker'];
				$field['attributes']['data-style']      = $date['style'];
				$field['attributes']['data-lang']       = $date['lang'];
				$field['attributes']['data-digits']     = $date['digits'];
				$field['attributes']['data-week-start'] = $date['week_start'];
				$field['attributes']['data-format']     = $date['format'];
				if ( ! empty( $custom['placeholder'] ) ) {
					$field['attributes']['data-date-placeholder'] = sanitize_text_field( (string) $custom['placeholder'] );
				}
			}
			if ( 'select' === $type ) {
				$field['options'] = $options;
				if ( ! empty( $custom['placeholder'] ) ) {
					$field['placeholder'] = sanitize_text_field( (string) $custom['placeholder'] );
				}
			}

			if ( $rules ) {
				// A conditional field is hidden when its conditions do not
				// match, so it can never be registered as always required.
				// WooCommerce only enforces a required field from the
				// schema (an empty value is skipped otherwise), so a
				// condition it cannot describe cannot require one.
				$field['required'] = ( $required && $match ) ? $match : false;
				if ( $unmet ) {
					$field['hidden'] = $unmet;
				}
			} else {
				$field['required'] = $required;
			}

			$fields[ $field['id'] ] = $field;
		}
		return $fields;
	}

	/**
	 * Keep block checkout fields out of WooCommerce's admin address box.
	 *
	 * The order edit screen shows the fields in the Checkout fields panel
	 * with their chosen calendar, so the raw values in the shipping address
	 * box would repeat every date in ISO format.
	 *
	 * @param array         $fields Admin shipping fields.
	 * @param WC_Order|bool $order  Order.
	 * @return array
	 */
	public static function filter_admin_block_fields( $fields, $order = null ) {
		if ( ! is_array( $fields ) || ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return $fields;
		}
		foreach ( array_keys( $fields ) as $key ) {
			$key = (string) $key;
			if ( 0 === strpos( $key, 'checkflow/' ) || false !== strpos( $key, '/checkflow/' ) ) {
				unset( $fields[ $key ] );
			}
		}
		return $fields;
	}

	/**
	 * Register the plugin's fields for the Checkout block.
	 *
	 * @return void
	 */
	public static function register_block_fields() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		foreach ( self::block_fields() as $options ) {
			$result = woocommerce_register_additional_checkout_field( $options );
			if ( is_wp_error( $result ) ) {
				checkflow_log( 'Checkout block field ' . $options['id'] . ' was not registered: ' . $result->get_error_message(), 'warning' );
			}
		}
	}

	/**
	 * Mirror a block value onto the classic order meta key.
	 *
	 * The Additional Fields API stores the field under its own prefixed
	 * key; the rest of the plugin (emails, invoices, exports) reads
	 * `_checkflow_<key>`, so the value is copied when it is saved.
	 *
	 * @param string $key    Field id.
	 * @param mixed  $value  Value.
	 * @param string $group  Storage group.
	 * @param mixed  $object Order or customer.
	 * @return void
	 */
	public static function mirror_block_value( $key, $value, $group, $object ) {
		if ( 'other' !== $group || ! $object || ! is_a( $object, 'WC_Order' ) ) {
			return;
		}
		$key = (string) $key;
		if ( 0 !== strpos( $key, 'checkflow/' ) ) {
			return;
		}
		$meta  = '_checkflow_' . substr( $key, strlen( 'checkflow/' ) );
		$value = is_scalar( $value ) ? (string) $value : '';
		$field = self::custom_field_config( 'checkflow_' . substr( $key, strlen( 'checkflow/' ) ) );
		if ( $field ) {
			$value = self::normalize_custom_value( $field, $value );
		}
		$object->update_meta_data( $meta, '0' === $value ? '' : $value );
	}

	/**
	 * Conditions that show a custom field.
	 *
	 * Rows are ANDed like every other rule set. A grouped `any`/`none`
	 * rule set cannot be described by one schema, so `null` is returned
	 * and the field is registered without the rule.
	 *
	 * @param string     $key    Normalized custom field key.
	 * @param array|null $config Field rule config.
	 * @return array|null Conditions, or null when they cannot be read.
	 */
	public static function conditional_rules( $key, $config = null ) {
		$config = is_array( $config ) ? $config : self::settings();
		$rows   = isset( $config['conditional'] ) && is_array( $config['conditional'] ) ? $config['conditional'] : array();
		$rules  = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['field'] ) || sanitize_key( $row['field'] ) !== $key ) {
				continue;
			}
			if ( empty( $row['rules'] ) || ! is_array( $row['rules'] ) ) {
				continue;
			}
			$set = $row['rules'];
			if ( isset( $set['source'] ) ) {
				$set = array( $set );
			} elseif ( isset( $set['all'] ) && is_array( $set['all'] ) ) {
				$set = $set['all'];
			} else {
				return null;
			}
			foreach ( $set as $rule ) {
				if ( ! is_array( $rule ) || empty( $rule['source'] ) ) {
					return null;
				}
				$rules[] = $rule;
			}
		}
		return $rules ? $rules : null;
	}

	/**
	 * JSON Schema one condition maps to.
	 *
	 * The conditions WooCommerce's checkout document can express are the
	 * address the order is placed with (see block_address_schema()), the
	 * cart item count and the cart total (in minor units, like the
	 * document); a threshold is converted from the base currency the
	 * rule was written in. Any other source has no schema.
	 *
	 * @param array $condition Condition.
	 * @param array $customs   Registered custom fields.
	 * @param bool  $invert    Invert the condition (hide when it fails).
	 * @return array|null
	 */
	protected static function block_schema( $condition, $customs, $invert = false ) {
		$source   = isset( $condition['source'] ) ? (string) $condition['source'] : '';
		$operator = isset( $condition['operator'] ) ? (string) $condition['operator'] : 'is';
		$value    = array_key_exists( 'value', $condition ) ? $condition['value'] : '';
		$numeric  = false;

		$address = array(
			'geo.country'  => 'country',
			'geo.state'    => 'state',
			'geo.postcode' => 'postcode',
			'geo.city'     => 'city',
		);

		$effective = '';
		if ( isset( $address[ $source ] ) ) {
			// A field in this plugin is rendered in Order information, so
			// the checkout document carries no dynamic
			// `customer.address`; the condition reads the address the
			// order is placed with, the same address the `geo.*`
			// sources read on the server.
			$effective = $address[ $source ];
		} elseif ( 'cart.items_count' === $source ) {
			$group   = 'cart';
			$path    = array( 'items_count' );
			$numeric = true;
		} elseif ( 'cart.total' === $source ) {
			$group   = 'cart';
			$path    = array( 'totals', 'total_price' );
			$numeric = true;
		} elseif ( 0 === strpos( $source, 'data.' ) ) {
			$key = sanitize_key( substr( $source, 5 ) );
			$key = 0 === strpos( $key, 'checkflow_' ) ? $key : 'checkflow_' . $key;
			if ( ! isset( $customs[ $key ] ) ) {
				return null;
			}
			$group = 'checkout';
			$path  = array( 'additional_fields', self::block_id( $key ) );
		} else {
			return null;
		}

		if ( $invert ) {
			$flipped = array(
				'is'     => 'is_not',
				'is_not' => 'is',
				'in'     => 'not_in',
				'not_in' => 'in',
				'gt'     => 'lte',
				'gte'    => 'lt',
				'lt'     => 'gte',
				'lte'    => 'gt',
			);
			if ( ! isset( $flipped[ $operator ] ) ) {
				return null;
			}
			$operator = $flipped[ $operator ];
		}

		if ( $numeric ) {
			$value = self::block_numbers( $value, 'cart.total' === $source );
			if ( null === $value ) {
				return null;
			}
		}

		$leaf = self::block_leaf( $operator, $value, $numeric );
		if ( ! $leaf ) {
			return null;
		}

		if ( '' !== $effective ) {
			return self::block_address_schema( $effective, $leaf );
		}

		$schema = $leaf;
		foreach ( array_reverse( $path ) as $part ) {
			$schema = array( 'properties' => array( $part => $schema ) );
		}
		return array( $group => $schema );
	}

	/**
	 * JSON Schema for a condition on the address the order uses.
	 *
	 * A field in Order information renders before the shopper fills an
	 * address, so the block's document carries no dynamic
	 * `customer.address`; the condition reads the shipping address when
	 * the cart needs shipping and the billing address otherwise (and the
	 * billing address while a shipping field is still empty, which is
	 * the address WooCommerce ships to when the shopper ships to the
	 * same address). Each branch carries the comparison itself, so
	 * hiding needs no top-level `not`.
	 *
	 * @param string $field Address property (`country`, `state`, …).
	 * @param array  $leaf  Comparison for that property.
	 * @return array
	 */
	protected static function block_address_schema( $field, $leaf ) {
		$at     = function ( $address, $rule ) use ( $field ) {
			return array( $address => array( 'properties' => array( $field => $rule ) ) );
		};
		$branch = function ( $needs_shipping, $addresses ) {
			return array(
				'properties' => array(
					'cart'     => array( 'properties' => array( 'needs_shipping' => array( 'const' => $needs_shipping ) ) ),
					'customer' => array( 'properties' => $addresses ),
				),
			);
		};
		return array(
			'anyOf' => array(
				// No shipping: the order uses the billing address.
				$branch( false, $at( 'billing_address', $leaf ) ),
				// Shipping is filled: the order uses the shipping address.
				$branch( true, $at( 'shipping_address', $leaf ) ),
				// Shipping is still empty: WooCommerce ships to billing.
				$branch(
					true,
					array_merge(
						$at( 'shipping_address', array( 'const' => '' ) ),
						$at( 'billing_address', $leaf )
					)
				),
			),
		);
	}

	/**
	 * Map the rule operator onto JSON Schema keywords.
	 *
	 * @param string $operator Operator.
	 * @param mixed  $value    Normalized value (or values).
	 * @param bool   $numeric  Whether the compared value is a number.
	 * @return array|null
	 */
	protected static function block_leaf( $operator, $value, $numeric = false ) {
		switch ( $operator ) {
			case 'is':
				return $numeric ? array( 'const' => (int) $value ) : array( 'const' => (string) $value );
			case 'is_not':
				$const = $numeric ? array( 'const' => (int) $value ) : array( 'const' => (string) $value );
				return array( 'not' => $const );
			case 'in':
			case 'not_in':
				$values = array();
				foreach ( (array) $value as $candidate ) {
					if ( is_scalar( $candidate ) && '' !== trim( (string) $candidate ) ) {
						$values[] = $numeric ? (int) $candidate : (string) $candidate;
					}
				}
				$values = array_values( array_unique( $values ) );
				if ( ! $values ) {
					return null;
				}
				return 'not_in' === $operator ? array( 'not' => array( 'enum' => $values ) ) : array( 'enum' => $values );
			case 'gt':
			case 'gte':
			case 'lt':
			case 'lte':
			case 'between':
				if ( ! $numeric ) {
					return null;
				}
				if ( 'between' === $operator ) {
					$bounds = array_values( (array) $value );
					if ( 2 !== count( $bounds ) ) {
						return null;
					}
					return array( 'minimum' => (int) min( $bounds ), 'maximum' => (int) max( $bounds ) );
				}
				return array(
					'gt'  => array( 'exclusiveMinimum' => (int) $value ),
					'gte' => array( 'minimum' => (int) $value ),
					'lt'  => array( 'exclusiveMaximum' => (int) $value ),
					'lte' => array( 'maximum' => (int) $value ),
				)[ $operator ];
		}
		return null;
	}

	/**
	 * Convert a rule threshold into the number the document carries.
	 *
	 * The cart total is in the shopper's currency in the checkout
	 * document and in minor units, so the authored base-currency
	 * threshold is converted and rounded like the Store API does.
	 *
	 * @param mixed $value   Rule value (a list for `between`/`in`).
	 * @param bool  $amount  Whether the value is a price.
	 * @return array|int|null
	 */
	protected static function block_numbers( $value, $amount ) {
		if ( is_array( $value ) ) {
			$values = array();
			foreach ( $value as $candidate ) {
				if ( ! is_scalar( $candidate ) || '' === trim( (string) $candidate ) ) {
					continue;
				}
				$values[] = self::block_number( $candidate, $amount );
			}
			return $values ? $values : null;
		}
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
			return null;
		}
		return self::block_number( $value, $amount );
	}

	/**
	 * One numeric rule value as a document number.
	 *
	 * @param mixed $value  Rule value.
	 * @param bool  $amount Whether the value is a price.
	 * @return int
	 */
	protected static function block_number( $value, $amount ) {
		$number = (float) $value;
		if ( $amount && function_exists( 'checkflow_convert_amount' ) ) {
			$converted = checkflow_convert_amount( $number, 'offer' );
			if ( null !== $converted ) {
				$number = (float) $converted;
			}
		}
		if ( $amount ) {
			$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
			$number   = $number * pow( 10, $decimals );
		}
		return (int) round( $number );
	}

	/**
	 * Select options in the shape the API expects.
	 *
	 * @param array $custom Custom field row.
	 * @return array<int,array{value:string,label:string}>
	 */
	protected static function block_options( $custom ) {
		$rows    = isset( $custom['options'] ) && is_array( $custom['options'] ) ? $custom['options'] : array();
		$options = array();
		foreach ( $rows as $option ) {
			$value = is_array( $option ) && isset( $option['value'] ) ? $option['value'] : $option;
			$label = is_array( $option ) && isset( $option['label'] ) ? $option['label'] : $value;
			if ( ! is_scalar( $value ) || ! is_scalar( $label ) ) {
				continue;
			}
			$value = sanitize_text_field( (string) $value );
			if ( '' === $value || isset( $options[ $value ] ) ) {
				continue;
			}
			$options[ $value ] = sanitize_text_field( (string) $label );
		}
		$out = array();
		foreach ( $options as $value => $label ) {
			$out[] = array( 'value' => (string) $value, 'label' => (string) $label );
		}
		return $out;
	}

	/**
	 * Sanitize callback for a registered field.
	 *
	 * @param string $type Registered type.
	 * @return callable
	 */
	protected static function block_sanitize_callback( $type, $custom = array() ) {
		return function ( $field_value ) use ( $type, $custom ) {
			if ( 'checkbox' === $type ) {
				return '1' === (string) $field_value ? '1' : '0';
			}
			$field_value = is_array( $field_value ) ? implode( ', ', array_map( 'sanitize_text_field', $field_value ) ) : (string) $field_value;
			$field_value = sanitize_textarea_field( $field_value );
			if ( 'date' === $type ) {
				return self::normalize_custom_value( $custom, $field_value );
			}
			return $field_value;
		};
	}

}
