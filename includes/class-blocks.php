<?php
/**
 * Checkout Block integration (order bumps).
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders bump toggles inside the block checkout and keeps them in the cart.
 *
 * The block checkout is a React app, so the UI is mounted through
 * WooCommerce's own order-summary slot. When that slot is not exposed (Woo
 * Commerce has moved parts of it to script modules over time) the script
 * quietly does nothing and the server-side support still applies: bump cart
 * sync through the Store API and cart line prices.
 */
class Checkflow_Blocks {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_after', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Enqueue the block bump UI when the checkout has bumps.
	 *
	 * @return void
	 */
	public static function assets() {
		$bumps = Checkflow_Bumps::active();
		if ( ! $bumps ) {
			return;
		}

		$config = array();
		foreach ( $bumps as $id => $bump ) {
			$config[] = array(
				'id'          => (string) $id,
				'title'       => wp_strip_all_tags( (string) $bump['title'] ),
				'description' => isset( $bump['description'] ) ? wp_strip_all_tags( (string) $bump['description'] ) : '',
				'price'       => html_entity_decode( wp_strip_all_tags( checkflow_price( (float) $bump['price'] ) ), ENT_QUOTES, 'UTF-8' ),
				'image'       => (string) $bump['product']->get_image( 'woocommerce_thumbnail' ),
			);
		}

		wp_enqueue_script( 'checkflow-blocks', CHECKFLOW_URL . 'assets/js/checkflow-blocks.js', array( 'wp-element', 'wp-i18n' ), CHECKFLOW_VERSION, true );
		wp_localize_script(
			'checkflow-blocks',
			'CheckflowBlocks',
			array(
				'bumps'     => $config,
				'selected'  => array_map( 'strval', Checkflow_Bumps::selected_ids() ),
				'title'     => __( 'Add to your order', 'checkflow' ),
				'namespace' => 'checkflow',
			)
		);
	}

	/**
	 * Whether the store's checkout page is the block checkout.
	 *
	 * @return bool
	 */
	public static function is_block_checkout() {
		$page_id = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'checkout' ) : 0;
		if ( $page_id <= 0 ) {
			return false;
		}
		return false !== strpos( (string) get_post_field( 'post_content', $page_id ), 'woocommerce/checkout' );
	}
}
