<?php
/**
 * Dummy products, cart, bumps, offers and orders for template previews.
 *
 * Everything here lives in memory for one preview request. Nothing is saved
 * to the database or to the shopper session.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds read-only sample commerce data for the template preview.
 */
class Checkflow_Preview_Data {

	/** @var int */
	protected static $next_id = 900000000;

	/**
	 * Cart properties that are replaced and restored around a preview render.
	 *
	 * @return string[]
	 */
	protected static function cart_properties() {
		return array(
			'cart_contents',
			'totals',
			'fees',
			'coupon_discount_totals',
			'coupon_discount_tax_totals',
			'applied_coupons',
			'removed_cart_contents',
		);
	}

	/**
	 * In-memory product with a name and price, never saved.
	 *
	 * @param string $name  Product name.
	 * @param float  $price Product price.
	 * @return WC_Product_Simple|null
	 */
	public static function product( $name, $price ) {
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			return null;
		}
		$product = new class() extends WC_Product_Simple {
			/**
			 * An unsaved preview product has no database row.
			 *
			 * @return bool
			 */
			public function exists() {
				return true;
			}

			/**
			 * Use a local illustration instead of the WooCommerce placeholder.
			 *
			 * @param string $size        Image size.
			 * @param array  $attr        Image attributes.
			 * @param bool   $placeholder Whether to use a placeholder.
			 * @return string
			 */
			public function get_image( $size = 'woocommerce_thumbnail', $attr = array(), $placeholder = true ) {
				$url = defined( 'CHECKFLOW_URL' ) ? CHECKFLOW_URL . 'assets/images/preview-product.svg' : '';
				if ( '' === $url ) {
					return '';
				}
				$class = 'checkflow-preview-product-image';
				if ( ! empty( $attr['class'] ) ) {
					$class .= ' ' . $attr['class'];
				}
				return '<img src="' . esc_url( $url ) . '" alt="' . esc_attr( $this->get_name() ) . '" class="' . esc_attr( $class ) . '" loading="lazy">';
			}
		};
		if ( method_exists( $product, 'set_id' ) ) {
			$product->set_id( ++self::$next_id );
		}
		$product->set_name( (string) $name );
		$product->set_slug( sanitize_title( (string) $name ) );
		$price = max( 0, (float) $price );
		$product->set_regular_price( (string) $price );
		$product->set_price( (string) $price );
		$product->set_sale_price( '' );
		$product->set_virtual( true );
		$product->set_tax_status( 'none' );
		$product->set_stock_status( 'instock' );
		$product->set_manage_stock( false );
		$product->set_catalog_visibility( 'visible' );
		return $product;
	}

	/**
	 * Sample line items used by the dummy cart, order bump and thank-you page.
	 *
	 * @return array[]
	 */
	public static function items() {
		return array(
			array(
				'name'        => __( 'Sample product', 'checkflow' ),
				'description' => __( 'Dummy item for the template preview.', 'checkflow' ),
				'price'       => 49.00,
				'quantity'    => 1,
			),
			array(
				'name'        => __( 'Sample add-on', 'checkflow' ),
				'description' => __( 'Dummy add-on for the template preview.', 'checkflow' ),
				'price'       => 19.00,
				'quantity'    => 1,
			),
		);
	}

	/**
	 * Sample cart contents using in-memory product objects.
	 *
	 * @return array
	 */
	public static function cart_contents() {
		$contents = array();
		$index    = 0;
		foreach ( self::items() as $item ) {
			$index++;
			$product = self::product( $item['name'], $item['price'] );
			if ( ! $product ) {
				continue;
			}
			$quantity = max( 1, (int) $item['quantity'] );
			$total    = (float) $item['price'] * $quantity;
			$key      = 'checkflow-preview-' . $index;
			$contents[ $key ] = array(
				'key'          => $key,
				'product_id'   => (int) $product->get_id(),
				'variation_id' => 0,
				'variation'    => array(),
				'quantity'     => $quantity,
				'data'         => $product,
				'data_hash'    => '',
				'line_subtotal'     => $total,
				'line_subtotal_tax' => 0,
				'line_total'        => $total,
				'line_tax'          => 0,
				'line_tax_data'     => array(
					'subtotal' => array(),
					'total'    => array(),
				),
				'checkflow_preview' => true,
			);
		}
		return $contents;
	}

	/**
	 * Cart totals that match the sample cart contents.
	 *
	 * @param array $contents Cart contents.
	 * @return array
	 */
	public static function totals( $contents ) {
		$subtotal = 0.0;
		$total    = 0.0;
		foreach ( (array) $contents as $item ) {
			$subtotal += isset( $item['line_subtotal'] ) ? (float) $item['line_subtotal'] : 0.0;
			$total    += isset( $item['line_total'] ) ? (float) $item['line_total'] : 0.0;
		}
		return array(
			'fees_total'            => 0,
			'fees_total_tax'        => 0,
			'shipping_total'        => 0,
			'shipping_tax_total'    => 0,
			'shipping_taxes'        => array(),
			'discount_total'        => 0,
			'discount_tax'          => 0,
			'subtotal'              => $subtotal,
			'subtotal_ex_tax'       => $subtotal,
			'tax_total'             => 0,
			'total'                 => $total,
			'total_ex_tax'          => $total,
			'cart_contents_total'   => $total,
			'cart_contents_tax'     => 0,
			'cart_contents_taxes'   => array(),
			'fee_total'             => 0,
			'fee_tax'               => 0,
			'fee_taxes'             => array(),
		);
	}

	/**
	 * Replace the live cart with sample items for one render and return the snapshot.
	 *
	 * @return array|null Cart snapshot, or null when WooCommerce has no cart.
	 */
	public static function seed_cart() {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->cart ) {
			return null;
		}
		$cart = WC()->cart;
		$backup = array();
		foreach ( self::cart_properties() as $property ) {
			if ( property_exists( $cart, $property ) ) {
				$backup[ $property ] = $cart->$property;
			}
		}
		$contents = self::cart_contents();
		if ( property_exists( $cart, 'cart_contents' ) ) {
			$cart->cart_contents = $contents;
		}
		if ( property_exists( $cart, 'totals' ) ) {
			$cart->totals = self::totals( $contents );
		}
		foreach ( array( 'fees', 'coupon_discount_totals', 'coupon_discount_tax_totals', 'applied_coupons', 'removed_cart_contents' ) as $property ) {
			if ( property_exists( $cart, $property ) ) {
				$cart->$property = array();
			}
		}
		return $backup;
	}

	/**
	 * Put the live cart back after a preview render.
	 *
	 * @param array|null $backup Snapshot from seed_cart().
	 * @return void
	 */
	public static function restore_cart( $backup ) {
		if ( ! is_array( $backup ) || ! function_exists( 'WC' ) || ! WC() || ! WC()->cart ) {
			return;
		}
		$cart = WC()->cart;
		foreach ( $backup as $property => $value ) {
			if ( property_exists( $cart, $property ) ) {
				$cart->$property = $value;
			}
		}
	}
}
