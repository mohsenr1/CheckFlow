<?php
/**
 * Order bumps and pre-purchase offers.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders and maintains checkout order bumps.
 */
class Checkflow_Bumps {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'render' ), 20 );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'sync_from_review' ), 5 );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'sync_from_post' ), 5 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'apply_price' ), 99 );
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api' ) );
	}

	/**
	 * Checkout step currently in play.
	 *
	 * @return Checkflow_Step|null
	 */
	public static function checkout_step() {
		$step = Checkflow_Resolver::step();
		if ( $step && 'checkout' === $step->type ) {
			return $step;
		}
		$step_id = function_exists( 'WC' ) && WC()->session ? (int) WC()->session->get( 'checkflow_step_id', 0 ) : 0;
		if ( $step_id ) {
			$stored = Checkflow_Repository::get_step( $step_id );
			if ( $stored && 'checkout' === $stored->type ) {
				return $stored;
			}
		}
		$funnel = Checkflow_Resolver::funnel();
		return $funnel ? $funnel->step_of_type( 'checkout' ) : null;
	}

	/**
	 * Step settings with the active variant applied.
	 *
	 * @param Checkflow_Step|null $step Step.
	 * @return array
	 */
	public static function settings( $step = null ) {
		$step = $step ? $step : self::checkout_step();
		if ( ! $step ) {
			return array();
		}
		$variant = Checkflow_Variants::for_step( $step );
		return $step->settings_for( $variant );
	}

	/**
	 * Bumps available on the current checkout.
	 *
	 * @param array $context Condition context.
	 * @return array
	 */
	public static function active( $context = array() ) {
		$settings = self::settings();
		$bumps    = isset( $settings['bumps'] ) && is_array( $settings['bumps'] ) ? $settings['bumps'] : array();
		$active   = array();

		$in_cart = self::cart_product_ids();
		$preview = Checkflow_Resolver::is_template_preview();

		foreach ( $bumps as $index => $bump ) {
			if ( $preview ) {
				$bump['id'] = isset( $bump['id'] ) && $bump['id'] ? sanitize_key( $bump['id'] ) : 'bump-' . ( $index + 1 );
				$title      = isset( $bump['title'] ) && '' !== $bump['title'] ? $bump['title'] : __( 'Sample add-on', 'checkflow' );
				$price      = isset( $bump['price'] ) && '' !== $bump['price'] && null !== $bump['price'] ? (float) $bump['price'] : 19.00;
				$product    = Checkflow_Preview_Data::product( $title, $price );
				if ( ! $product ) {
					continue;
				}
				$bump['title']         = $title;
				$bump['quantity']      = isset( $bump['quantity'] ) ? max( 1, (int) $bump['quantity'] ) : 1;
				$bump['price']         = $price;
				$bump['product']       = $product;
				$active[ $bump['id'] ] = $bump;
				continue;
			}
			$product_id = isset( $bump['product_id'] ) ? (int) $bump['product_id'] : 0;
			if ( ! $product_id ) {
				continue;
			}
			$product = wc_get_product( $product_id );
			if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				continue;
			}
			$bump['id'] = isset( $bump['id'] ) && $bump['id'] ? sanitize_key( $bump['id'] ) : 'bump-' . ( $index + 1 );
			// Never offer a product the shopper already has, unless it is this bump's own line.
			if ( in_array( $product_id, $in_cart, true ) && ! self::cart_has_bump( $bump['id'] ) ) {
				continue;
			}
			if ( ! empty( $bump['rules'] ) && ! Checkflow_Conditions::evaluate( $bump['rules'], $context ) ) {
				continue;
			}
			$bump['title']         = isset( $bump['title'] ) && '' !== $bump['title'] ? $bump['title'] : $product->get_name();
			$bump['quantity']      = isset( $bump['quantity'] ) ? max( 1, (int) $bump['quantity'] ) : 1;
			$bump['price']         = self::price_for( $bump, $product );
			$bump['product']       = $product;
			$active[ $bump['id'] ] = $bump;
		}

		return $active;
	}

	/**
	 * Unit price for a bump.
	 *
	 * @param array       $bump    Bump config.
	 * @param WC_Product  $product Product.
	 * @return float
	 */
	public static function price_for( $bump, $product ) {
		if ( isset( $bump['price'] ) && '' !== $bump['price'] && null !== $bump['price'] ) {
			$converted = checkflow_convert_amount( (float) $bump['price'], 'bump' );
			if ( null !== $converted ) {
				return checkflow_round_price( $converted );
			}
			// The override is stored in the base currency and no converter is
			// available, so charging it as-is would bill the wrong amount.
			checkflow_log( 'Bump ' . ( isset( $bump['id'] ) ? $bump['id'] : '' ) . ' has a fixed price but no currency conversion is available; using the catalogue price.', 'warning' );
			return (float) $product->get_price();
		}
		$price    = (float) $product->get_price();
		$discount = isset( $bump['discount_percent'] ) ? (float) $bump['discount_percent'] : 0;
		if ( $discount > 0 ) {
			$price = $price * ( 1 - ( $discount / 100 ) );
			$price = max( 0, round( $price, wc_get_price_decimals() ) );
		}
		return $price;
	}

	/**
	 * Render bump checkboxes in the order review table.
	 *
	 * @return void
	 */
	public static function render() {
		$active = self::active();
		if ( ! $active ) {
			return;
		}
		$selected = self::selected_ids();

		echo '<div class="checkflow-bumps">';
		echo '<div class="checkflow-bumps__list"><p class="checkflow-bumps__title"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> ' . esc_html__( 'Add to your order', 'checkflow' ) . '</p>';

		foreach ( $active as $id => $bump ) {
			$product   = $bump['product'];
			$checked   = in_array( $id, $selected, true );
			$checkbox  = sprintf(
				'<input type="checkbox" name="checkflow_bumps[]" value="%1$s" id="checkflow-bump-%1$s" %2$s data-checkflow-bump="1" data-checkflow-bump-total="%3$s">',
				esc_attr( $id ),
				checked( $checked, true, false ),
				esc_attr( (string) ( (float) $bump['price'] * (int) $bump['quantity'] ) )
			);
			$image = $product->get_image( 'woocommerce_thumbnail' );

			echo '<label class="checkflow-bump" for="checkflow-bump-' . esc_attr( $id ) . '">';
			echo $checkbox; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( $image ) {
				echo '<span class="checkflow-bump__image">' . wp_kses_post( $image ) . '</span>';
			}
			echo '<span class="checkflow-bump__body">';
			echo '<span class="checkflow-bump__name">' . esc_html( $bump['title'] ) . '</span>';
			if ( ! empty( $bump['description'] ) ) {
				echo '<span class="checkflow-bump__desc">' . esc_html( $bump['description'] ) . '</span>';
			}
			echo '</span>';
			echo '<span class="checkflow-bump__price">' . wp_kses_post( checkflow_price( $bump['price'] ) ) . '</span>';
			echo '</label>';
		}

		echo '</div></div>';
	}

	/**
	 * Selected bump ids, derived from the cart lines themselves.
	 *
	 * @return string[]
	 */
	public static function selected_ids() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return array();
		}
		$selected = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item['checkflow_bump'] ) ) {
				$selected[] = (string) $item['checkflow_bump'];
			}
		}
		return $selected;
	}

	/**
	 * Product ids already in the cart (bumps included).
	 *
	 * @return int[]
	 */
	protected static function cart_product_ids() {
		$ids = array();
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $ids;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			$ids[] = (int) $item['product_id'];
		}
		return $ids;
	}

	/**
	 * Sync from the checkout AJAX order-review request.
	 *
	 * @param string $post_data Serialized checkout data.
	 * @return void
	 */
	public static function sync_from_review( $post_data ) {
		$data = array();
		parse_str( (string) $post_data, $data );
		$ids = isset( $data['checkflow_bumps'] ) ? (array) $data['checkflow_bumps'] : array();
		self::sync( $ids );
	}

	/**
	 * Sync from a normal checkout POST.
	 *
	 * @return void
	 */
	public static function sync_from_post() {
		$ids = isset( $_POST['checkflow_bumps'] ) ? (array) wp_unslash( $_POST['checkflow_bumps'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each bump id is sanitized with sanitize_key() below.
		self::sync( array_map( 'sanitize_key', $ids ) );
	}

	/**
	 * Add/remove bump products in the cart so totals stay accurate.
	 *
	 * @param string[] $ids Selected bump ids.
	 * @return void
	 */
	public static function sync( $ids ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		$ids    = array_map( 'sanitize_key', (array) $ids );
		$active = self::active();

		// Remove deselected bump lines.
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			if ( empty( $item['checkflow_bump'] ) ) {
				continue;
			}
			if ( ! in_array( (string) $item['checkflow_bump'], $ids, true ) || ! isset( $active[ $item['checkflow_bump'] ] ) ) {
				WC()->cart->remove_cart_item( $key );
			}
		}

		foreach ( $ids as $id ) {
			if ( ! isset( $active[ $id ] ) ) {
				continue;
			}
			$bump = $active[ $id ];
			if ( self::cart_has_bump( $id ) ) {
				continue;
			}
			WC()->cart->add_to_cart(
				$bump['product_id'],
				$bump['quantity'],
				0,
				array(),
				array(
					'checkflow_bump'       => $id,
					'checkflow_bump_price' => $bump['price'],
				)
			);
		}
	}

	/**
	 * Whether the cart already contains a bump line.
	 *
	 * @param string $id Bump id.
	 * @return bool
	 */
	protected static function cart_has_bump( $id ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( isset( $item['checkflow_bump'] ) && (string) $item['checkflow_bump'] === (string) $id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Apply the configured bump price to cart lines.
	 *
	 * @param WC_Cart $cart Cart.
	 * @return void
	 */
	public static function apply_price( $cart ) {
		if ( ! $cart || is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['checkflow_bump'] ) ) {
				continue;
			}
			if ( empty( $item['checkflow_bump_price'] ) || ! isset( $item['data'] ) || ! is_object( $item['data'] ) ) {
				continue;
			}
			$item['data']->set_price( (float) $item['checkflow_bump_price'] );
		}
	}

	/**
	 * Expose bumps to the Checkout Block through the Store API.
	 *
	 * @return void
	 */
	public static function register_store_api() {
		if ( ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'checkflow',
				'callback'  => function ( $data ) {
					if ( isset( $data['bumps'] ) && is_array( $data['bumps'] ) ) {
						self::sync( array_map( 'sanitize_key', $data['bumps'] ) );
					}
				},
			)
		);
	}
}
