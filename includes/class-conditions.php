<?php
/**
 * Conditional logic engine.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Evaluates rule sets against a request context.
 */
class Checkflow_Conditions {

	const MAX_DEPTH = 6;

	/**
	 * Evaluate a rule set.
	 *
	 * @param mixed $rules   Rule set (['all'=>[]], ['any'=>[]], ['none'=>[]] or a list of rules).
	 * @param array $context Context.
	 * @param int   $depth   Recursion guard.
	 * @return bool
	 */
	public static function evaluate( $rules, $context = array(), $depth = 0 ) {
		if ( null === $rules || '' === $rules || array() === $rules ) {
			return true;
		}
		if ( ! is_array( $rules ) ) {
			return false;
		}
		if ( $depth > self::MAX_DEPTH ) {
			return false;
		}
		if ( $context === array() ) {
			$context = self::context();
		}

		// A rule set may name one or more groups; every group present must
		// pass, so a hand-written `all` + `any` cannot silently ignore one.
		$has_group = false;
		foreach ( array( 'all', 'any', 'none' ) as $group ) {
			if ( ! array_key_exists( $group, $rules ) ) {
				continue;
			}
			$has_group = true;
			if ( ! is_array( $rules[ $group ] ) ) {
				return false;
			}
			$results = array();
			foreach ( $rules[ $group ] as $rule ) {
				if ( ! is_array( $rule ) ) {
					return false;
				}
				$results[] = self::evaluate( $rule, $context, $depth + 1 );
			}
			if ( 'all' === $group && in_array( false, $results, true ) ) {
				return false;
			}
			if ( 'any' === $group && ! in_array( true, $results, true ) ) {
				return false;
			}
			if ( 'none' === $group && in_array( true, $results, true ) ) {
				return false;
			}
		}
		if ( $has_group ) {
			return true;
		}

		if ( isset( $rules['source'] ) ) {
			return self::evaluate_rule( $rules, $context, $depth );
		}

		foreach ( $rules as $rule ) {
			if ( ! self::evaluate( $rule, $context, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Evaluate a single condition.
	 *
	 * @param array $rule    Rule.
	 * @param array $context Context.
	 * @param int   $depth   Recursion guard.
	 * @return bool
	 */
	protected static function evaluate_rule( $rule, $context, $depth = 0 ) {
		$source   = isset( $rule['source'] ) ? (string) $rule['source'] : '';
		$operator = isset( $rule['operator'] ) ? (string) $rule['operator'] : 'is';

		// An audience segment is a named rule set saved on the funnel, so a
		// rule that names one evaluates those rules with the same context
		// as a rule written inline would get.
		if ( 0 === strpos( $source, 'segment.' ) ) {
			$matches = Checkflow_Segments::matches( substr( $source, 8 ), $context, $depth );
			if ( 'is_not' === $operator ) {
				return ! $matches;
			}
			return 'is' === $operator ? $matches : false;
		}

		$expected = array_key_exists( 'value', $rule ) ? $rule['value'] : '';
		$actual   = self::value( $source, $context );

		return self::compare( $actual, $operator, $expected );
	}

	/**
	 * Resolve a dot path from the context.
	 *
	 * @param string $path    Dot path, e.g. cart.subtotal.
	 * @param array  $context Context.
	 * @return mixed
	 */
	public static function value( $path, $context ) {
		if ( '' === $path ) {
			return null;
		}
		if ( array_key_exists( $path, $context ) ) {
			return $context[ $path ];
		}
		$current = $context;
		foreach ( explode( '.', $path ) as $part ) {
			if ( is_array( $current ) && array_key_exists( $part, $current ) ) {
				$current = $current[ $part ];
			} else {
				return null;
			}
		}
		return $current;
	}

	/**
	 * Compare a value.
	 *
	 * @param mixed  $actual   Actual value.
	 * @param string $operator Operator.
	 * @param mixed  $expected Expected value.
	 * @return bool
	 */
	public static function compare( $actual, $operator, $expected ) {
		$is_array_actual = is_array( $actual );

		switch ( $operator ) {
			case 'exists':
				return null !== $actual && '' !== $actual && array() !== $actual;
			case 'empty':
				return null === $actual || '' === $actual || array() === $actual || 0 === $actual || 0.0 === $actual || false === $actual;
			case 'is':
				if ( $is_array_actual ) {
					return in_array( self::scalar( $expected ), array_map( array( __CLASS__, 'scalar' ), $actual ), true );
				}
				return self::scalar( $actual ) === self::scalar( $expected );
			case 'is_not':
				if ( $is_array_actual ) {
					return ! in_array( self::scalar( $expected ), array_map( array( __CLASS__, 'scalar' ), $actual ), true );
				}
				return self::scalar( $actual ) !== self::scalar( $expected );
			case 'in':
			case 'not_in':
				$haystack = is_array( $expected ) ? $expected : array( $expected );
				$values   = $is_array_actual ? $actual : array( $actual );
				$found    = false;
				foreach ( $values as $value ) {
					foreach ( $haystack as $candidate ) {
						if ( self::scalar( $value ) === self::scalar( $candidate ) ) {
							$found = true;
							break 2;
						}
					}
				}
				return 'in' === $operator ? $found : ! $found;
			case 'gt':
			case 'gte':
			case 'lt':
			case 'lte':
				$a = is_array( $actual ) ? 0.0 : (float) $actual;
				$b = is_array( $expected ) ? 0.0 : (float) $expected;
				if ( 'gt' === $operator ) {
					return $a > $b;
				}
				if ( 'gte' === $operator ) {
					return $a >= $b;
				}
				if ( 'lt' === $operator ) {
					return $a < $b;
				}
				return $a <= $b;
			case 'between':
				$bounds = $expected;
				if ( is_string( $bounds ) ) {
					$bounds = array_map( 'trim', explode( ',', $bounds ) );
				}
				$bounds = is_array( $bounds ) ? array_values( $bounds ) : array( $bounds );
				$min    = isset( $bounds[0] ) && is_scalar( $bounds[0] ) && '' !== trim( (string) $bounds[0] ) ? (float) $bounds[0] : 0.0;
				$max    = isset( $bounds[1] ) && is_scalar( $bounds[1] ) && '' !== trim( (string) $bounds[1] ) ? (float) $bounds[1] : 0.0;
				$a      = is_array( $actual ) ? 0.0 : (float) $actual;
				return $a >= $min && $a <= $max;
			case 'contains':
			case 'not_contains':
				$needle = self::scalar( $expected );
				$found  = false;
				if ( is_array( $actual ) ) {
					foreach ( $actual as $value ) {
						if ( false !== stripos( (string) self::scalar( $value ), (string) $needle ) ) {
							$found = true;
							break;
						}
					}
				} else {
					$found = false !== stripos( (string) $actual, (string) $needle );
				}
				return 'contains' === $operator ? $found : ! $found;
			case 'starts_with':
				return 0 === strpos( self::scalar( $actual ), self::scalar( $expected ) );
			case 'ends_with':
				$needle = self::scalar( $expected );
				if ( '' === $needle ) {
					return true;
				}
				return 0 === substr_compare( self::scalar( $actual ), $needle, -strlen( $needle ) );
		}

		return false;
	}

	/**
	 * Normalize a value for comparison.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	protected static function scalar( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( null === $value ) {
			return '';
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			return '';
		}
		return (string) $value;
	}

	/**
	 * Build the rule context for the current request.
	 *
	 * @return array
	 */
	public static function context() {
		static $context = null;
		if ( null !== $context ) {
			return $context;
		}

		$customer = array(
			'logged_in'      => is_user_logged_in(),
			'id'             => get_current_user_id(),
			'role'           => array(),
			'email_domain'   => '',
			'phone_verified' => false,
			'orders_count'   => 0,
		);
		if ( is_user_logged_in() ) {
			$user                      = wp_get_current_user();
			$customer['role']          = (array) $user->roles;
			$email                     = (string) $user->user_email;
			$customer['email_domain']  = $email && false !== strpos( $email, '@' ) ? substr( $email, strpos( $email, '@' ) + 1 ) : '';
			$customer['phone_verified'] = (bool) get_user_meta( $user->ID, 'checkflow_phone_verified', true );
			if ( function_exists( 'wc_get_customer_order_count' ) ) {
				$customer['orders_count'] = (int) wc_get_customer_order_count( $user->ID );
			}
		}

		$cart = array(
			'subtotal'    => 0,
			'total'       => 0,
			'items_count' => 0,
			'products'    => array(),
			'categories'  => array(),
			'coupons'     => array(),
			'needs_shipping' => false,
		);
		if ( function_exists( 'WC' ) && WC()->cart ) {
			$cart['subtotal']       = (float) WC()->cart->get_subtotal();
			$cart['total']          = (float) WC()->cart->get_total( 'edit' );
			$cart['items_count']    = (int) WC()->cart->get_cart_contents_count();
			$cart['needs_shipping'] = (bool) WC()->cart->needs_shipping();
			foreach ( WC()->cart->get_cart() as $item ) {
				$product_id = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
				if ( $product_id ) {
					$cart['products'][] = $product_id;
					$terms              = get_the_terms( $product_id, 'product_cat' );
					if ( $terms && ! is_wp_error( $terms ) ) {
						foreach ( $terms as $term ) {
							$cart['categories'][] = $term->slug;
						}
					}
				}
			}
			$cart['products']   = array_values( array_unique( $cart['products'] ) );
			$cart['categories'] = array_values( array_unique( $cart['categories'] ) );
			$cart['coupons']    = array_values( array_map( 'strtolower', WC()->cart->get_applied_coupons() ) );
		}

		$geo = array_fill_keys( array( 'country', 'state', 'postcode', 'city' ), '' );
		if ( function_exists( 'WC' ) && WC()->customer ) {
			$wc_customer = WC()->customer;
			$geo         = array(
				'country'  => $wc_customer->get_billing_country(),
				'state'    => $wc_customer->get_billing_state(),
				'postcode' => $wc_customer->get_billing_postcode(),
				'city'     => $wc_customer->get_billing_city(),
			);
			// The order ships to the shipping address when the cart needs
			// shipping; until the shopper fills a shipping field WooCommerce
			// ships to the billing address (ship to the same address), so the
			// billing value applies there too.
			if ( ! empty( $cart['needs_shipping'] ) ) {
				$shipping = array(
					'country'  => $wc_customer->get_shipping_country(),
					'state'    => $wc_customer->get_shipping_state(),
					'postcode' => $wc_customer->get_shipping_postcode(),
					'city'     => $wc_customer->get_shipping_city(),
				);
				foreach ( $shipping as $key => $value ) {
					if ( '' !== (string) $value ) {
						$geo[ $key ] = $value;
					}
				}
			}
		}

		$request = array(
			'device'        => function_exists( 'wp_is_mobile' ) && wp_is_mobile() ? 'mobile' : 'desktop',
			'utm_source'    => isset( $_GET['utm_source'] ) ? sanitize_text_field( wp_unslash( $_GET['utm_source'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'referrer_host' => '',
			'path'          => isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '',
		);
		if ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
			$host = wp_parse_url( wp_unslash( $_SERVER['HTTP_REFERER'] ), PHP_URL_HOST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$request['referrer_host'] = $host ? sanitize_text_field( $host ) : '';
		}
		if ( ! empty( $_COOKIE['checkflow_utm'] ) ) {
			$request['utm_source'] = sanitize_text_field( wp_unslash( $_COOKIE['checkflow_utm'] ) );
		}

		$context = array(
			'visitor'  => array(
				'source' => class_exists( 'Checkflow_Attribution' ) ? Checkflow_Attribution::source() : '',
			),
			'cart'     => $cart,
			'customer' => $customer,
			'geo'      => $geo,
			'request'  => $request,
			'time'     => array(
				'hour' => (int) current_time( 'G' ),
				'day'  => (int) current_time( 'N' ),
				'date' => current_time( 'Y-m-d' ),
			),
			'order'    => array(
				'total'       => 0,
				'items_count' => 0,
				'status'      => '',
				'payment'     => '',
			),
			'funnel'   => array(
				'id'   => 0,
				'slug' => '',
			),
			'step'     => array(
				'key'  => '',
				'type' => '',
			),
		);

		$funnel = Checkflow_Resolver::funnel();
		$step   = Checkflow_Resolver::step();
		if ( $funnel ) {
			$context['funnel']['id']   = $funnel->id;
			$context['funnel']['slug'] = $funnel->slug;
		}

		// Store-wide rule sets resolve from the context alone, so every rule
		// set that names one (a step's conditions, an offer, a bump, a coupon
		// rule, a branch) in every funnel shares the definition and an edit
		// applies to all of them.
		$context['segments'] = Checkflow_Segments::rules();
		if ( $step ) {
			$context['step']['key']  = $step->key;
			$context['step']['type'] = $step->type;
		} elseif ( function_exists( 'WC' ) && WC()->session ) {
			$context['step']['key'] = (string) WC()->session->get( 'checkflow_step_key', '' );
		}

		if ( function_exists( 'WC' ) && WC()->session ) {
			$chosen = WC()->session->get( 'chosen_payment_method' );
			if ( $chosen ) {
				$context['order']['payment'] = $chosen;
			}
		}

		// Every value captured on any step so far, newest first, so rules on
		// gateway/shipping/step visibility can react to what a shopper entered
		// earlier in the journey (data.plan, data.company, …).
		$captured = array();
		foreach ( Checkflow_Capture::session_data() as $bucket ) {
			if ( is_array( $bucket ) ) {
				$captured = array_replace( $captured, $bucket );
			}
		}
		$context['data'] = array_replace( $captured, Checkflow_Capture::request_data() );

		/**
		 * Filter the condition context so add-ons can expose their own sources.
		 *
		 * @param array $context Context.
		 */
		$context = apply_filters( 'checkflow_condition_context', $context );
		return $context;
	}

	/**
	 * Whether a step's visibility conditions are satisfied.
	 *
	 * A step with no conditions always matches.
	 *
	 * @param Checkflow_Step $step    Step.
	 * @param array          $context Optional context.
	 * @return bool
	 */
	public static function step_matches( $step, $context = array() ) {
		if ( ! $step ) {
			return true;
		}
		$variant  = Checkflow_Variants::for_step( $step );
		$settings = $step->settings_for( $variant );
		$resolved = $context ? $context : self::context();

		// "Skip this step when …" is the inverse of "show this step when …",
		// so the two read naturally in the builder and can be combined.
		if ( ! empty( $settings['skip_conditions'] ) && is_array( $settings['skip_conditions'] ) ) {
			if ( self::evaluate( $settings['skip_conditions'], $resolved ) ) {
				return false;
			}
		}

		if ( empty( $settings['conditions'] ) || ! is_array( $settings['conditions'] ) ) {
			return true;
		}
		return self::evaluate( $settings['conditions'], $resolved );
	}

	/**
	 * Context augmented with order data (thank-you steps).
	 *
	 * @param WC_Order|null $order Order.
	 * @return array
	 */
	public static function context_for_order( $order ) {
		$context = self::context();
		if ( $order && is_a( $order, 'WC_Order' ) ) {
			$context['order'] = array(
				'total'       => (float) $order->get_total(),
				'items_count' => (int) $order->get_item_count(),
				'status'      => $order->get_status(),
				'payment'     => $order->get_payment_method(),
				'country'     => $order->get_billing_country(),
			);
		}
		return $context;
	}

	/**
	 * Sources available to the rule builder.
	 *
	 * @return array
	 */
	public static function sources() {
		$sources = array(
			'cart.subtotal'      => array( 'label' => __( 'Cart subtotal', 'checkflow' ), 'type' => 'number' ),
			'cart.total'         => array( 'label' => __( 'Cart total', 'checkflow' ), 'type' => 'number' ),
			'cart.items_count'   => array( 'label' => __( 'Cart item count', 'checkflow' ), 'type' => 'number' ),
			'cart.products'      => array( 'label' => __( 'Cart product IDs', 'checkflow' ), 'type' => 'list' ),
			'cart.categories'    => array( 'label' => __( 'Cart category slugs', 'checkflow' ), 'type' => 'list' ),
			'cart.coupons'       => array( 'label' => __( 'Applied coupons', 'checkflow' ), 'type' => 'list' ),
			'cart.needs_shipping' => array( 'label' => __( 'Cart needs shipping', 'checkflow' ), 'type' => 'bool' ),
			'customer.logged_in' => array( 'label' => __( 'Customer is logged in', 'checkflow' ), 'type' => 'bool' ),
			'customer.role'      => array( 'label' => __( 'Customer role', 'checkflow' ), 'type' => 'list' ),
			'customer.phone_verified' => array( 'label' => __( 'Phone verified', 'checkflow' ), 'type' => 'bool' ),
			'customer.orders_count'   => array( 'label' => __( 'Customer order count', 'checkflow' ), 'type' => 'number' ),
			'customer.email_domain'   => array( 'label' => __( 'Customer email domain', 'checkflow' ), 'type' => 'string' ),
			'geo.country'        => array( 'label' => __( 'Billing/shipping country', 'checkflow' ), 'type' => 'string' ),
			'geo.state'          => array( 'label' => __( 'Billing/shipping state', 'checkflow' ), 'type' => 'string' ),
			'geo.postcode'       => array( 'label' => __( 'Billing/shipping postcode', 'checkflow' ), 'type' => 'string' ),
			'geo.city'           => array( 'label' => __( 'Billing/shipping city', 'checkflow' ), 'type' => 'string' ),
			'request.device'     => array( 'label' => __( 'Device type', 'checkflow' ), 'type' => 'string' ),
			'request.utm_source' => array( 'label' => __( 'UTM source', 'checkflow' ), 'type' => 'string' ),
			'request.referrer_host' => array( 'label' => __( 'Referrer host', 'checkflow' ), 'type' => 'string' ),
			'visitor.source'     => array( 'label' => __( 'Traffic source (first touch)', 'checkflow' ), 'type' => 'string' ),
			'time.hour'          => array( 'label' => __( 'Hour of day (0-23)', 'checkflow' ), 'type' => 'number' ),
			'time.day'           => array( 'label' => __( 'Day of week (1-7)', 'checkflow' ), 'type' => 'number' ),
			'step.key'           => array( 'label' => __( 'Current step key', 'checkflow' ), 'type' => 'string' ),
			'step.type'          => array( 'label' => __( 'Current step type', 'checkflow' ), 'type' => 'string' ),
			'order.total'        => array( 'label' => __( 'Order total', 'checkflow' ), 'type' => 'number' ),
			'order.payment'      => array( 'label' => __( 'Chosen payment method', 'checkflow' ), 'type' => 'string' ),
			'order.status'       => array( 'label' => __( 'Order status', 'checkflow' ), 'type' => 'string' ),
		);

		// Values submitted on earlier steps are addressable as data.<field>.
		$known = array();
		foreach ( array_reverse( Checkflow_Capture::session_data(), true ) as $bucket ) {
			foreach ( (array) $bucket as $key => $value ) {
				if ( is_array( $value ) || isset( $known[ $key ] ) || ! preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', (string) $key ) ) {
					continue;
				}
				$known[ $key ] = true;
				$sources[ 'data.' . $key ] = array(
					/* translators: %s captured field name */
					'label' => sprintf( __( 'Submitted value: %s', 'checkflow' ), $key ),
					'type'  => 'string',
				);
				if ( count( $known ) >= 40 ) {
					break 2;
				}
			}
		}

		/**
		 * Filter available condition sources.
		 *
		 * @param array $sources Sources.
		 */
		return apply_filters( 'checkflow_condition_sources', $sources );
	}

	/**
	 * Supported operators.
	 *
	 * @return array
	 */
	public static function operators() {
		return array(
			'is'           => __( 'is', 'checkflow' ),
			'is_not'       => __( 'is not', 'checkflow' ),
			'in'           => __( 'is one of', 'checkflow' ),
			'not_in'       => __( 'is none of', 'checkflow' ),
			'contains'     => __( 'contains', 'checkflow' ),
			'not_contains' => __( 'does not contain', 'checkflow' ),
			'starts_with'  => __( 'starts with', 'checkflow' ),
			'ends_with'    => __( 'ends with', 'checkflow' ),
			'gt'           => __( 'greater than', 'checkflow' ),
			'gte'          => __( 'greater or equal', 'checkflow' ),
			'lt'           => __( 'less than', 'checkflow' ),
			'lte'          => __( 'less or equal', 'checkflow' ),
			'between'      => __( 'between', 'checkflow' ),
			'exists'       => __( 'exists', 'checkflow' ),
			'empty'        => __( 'is empty', 'checkflow' ),
		);
	}

	/**
	 * Validate a rule set shape (used by the admin editor).
	 *
	 * @param mixed $rules Rules.
	 * @return true|WP_Error
	 */
	public static function validate( $rules ) {
		if ( null === $rules || array() === $rules ) {
			return true;
		}
		if ( ! is_array( $rules ) ) {
			return new WP_Error( 'checkflow_rules', __( 'Rules must be a JSON object or array.', 'checkflow' ) );
		}
		foreach ( array( 'all', 'any', 'none' ) as $group ) {
			if ( ! array_key_exists( $group, $rules ) ) {
				continue;
			}
			if ( ! is_array( $rules[ $group ] ) ) {
				return new WP_Error( 'checkflow_rules', __( 'Each rule group must be a list of rules.', 'checkflow' ) );
			}
			foreach ( $rules[ $group ] as $child ) {
				if ( ! is_array( $child ) ) {
					return new WP_Error( 'checkflow_rules', __( 'Each rule must be an object.', 'checkflow' ) );
				}
				$valid = self::validate( $child );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
			}
		}
		if ( ! array_key_exists( 'source', $rules ) && ( array_key_exists( 'operator', $rules ) || array_key_exists( 'value', $rules ) ) ) {
			return new WP_Error( 'checkflow_rules', __( 'A rule needs a source.', 'checkflow' ) );
		}
		if ( isset( $rules['source'] ) && ! isset( $rules['operator'] ) ) {
			return new WP_Error( 'checkflow_rules', __( 'A rule with a source needs an operator.', 'checkflow' ) );
		}
		if ( isset( $rules['source'] ) ) {
			$operator  = (string) $rules['operator'];
			$operators = self::operators();
			if ( ! isset( $operators[ $operator ] ) ) {
				return new WP_Error( 'checkflow_rules', __( 'Unknown rule operator.', 'checkflow' ) );
			}
			if ( 'between' === $operator ) {
				$value = isset( $rules['value'] ) ? $rules['value'] : '';
				if ( is_string( $value ) ) {
					$value = array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' ) );
				}
				if ( ! is_array( $value ) || 2 !== count( $value ) ) {
					return new WP_Error( 'checkflow_rules', __( 'A between rule needs two values, like 10, 20.', 'checkflow' ) );
				}
			}
		}
		foreach ( $rules as $key => $value ) {
			if ( in_array( $key, array( 'all', 'any', 'none' ), true ) ) {
				continue;
			}
			if ( ! is_array( $value ) ) {
				if ( is_int( $key ) ) {
					return new WP_Error( 'checkflow_rules', __( 'Each rule must be an object.', 'checkflow' ) );
				}
				continue;
			}
			if ( isset( $rules['source'] ) && in_array( $key, array( 'source', 'operator', 'value' ), true ) ) {
				continue;
			}
			$valid = self::validate( $value );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
		return true;
	}
}
