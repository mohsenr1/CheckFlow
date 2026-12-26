<?php
/**
 * Front-end assets.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues styles, scripts and localized config.
 */
class Checkflow_Assets {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'front' ), 100 );
	}

	/**
	 * Front-end assets.
	 *
	 * @return void
	 */
	public static function front() {
		$step = Checkflow_Resolver::step();
		if ( ! $step ) {
			return;
		}

		wp_enqueue_style( 'dashicons' );
		wp_enqueue_style( 'checkflow', CHECKFLOW_URL . 'assets/css/checkflow.css', array(), CHECKFLOW_VERSION );
		wp_enqueue_script( 'checkflow', CHECKFLOW_URL . 'assets/js/checkflow.js', array(), CHECKFLOW_VERSION, true );
		wp_enqueue_script( 'checkflow-date-picker', CHECKFLOW_URL . 'assets/js/date-picker.js', array( 'checkflow' ), CHECKFLOW_VERSION, true );

		if ( in_array( $step->type, array( 'cart', 'checkout' ), true ) && function_exists( 'WC' ) ) {
			foreach ( array( 'wc-cart', 'wc-checkout', 'wc-cart-fragments', 'wc-add-to-cart' ) as $handle ) {
				if ( wp_script_is( $handle, 'registered' ) ) {
					wp_enqueue_script( $handle );
				}
			}
			if ( wp_style_is( 'woocommerce-general', 'registered' ) ) {
				wp_enqueue_style( 'woocommerce-general' );
			}
		}

		$variant  = Checkflow_Variants::for_step( $step );
		$settings = $step->settings_for( $variant );
		$css      = isset( $settings['custom_css'] ) ? checkflow_sanitize_css( $settings['custom_css'] ) : '';
		if ( '' !== $css ) {
			wp_add_inline_style( 'checkflow', $css );
		}
		$js = isset( $settings['custom_js'] ) ? (string) $settings['custom_js'] : '';
		if ( '' !== $js ) {
			// Saved only by users allowed to publish unfiltered HTML; the tag
			// boundary is still neutralised so the script cannot be closed early.
			$js = str_ireplace( array( '</script', '<!--', '-->' ), '', $js );
			wp_add_inline_script( 'checkflow', $js, 'after' );
		}

		/**
		 * Filters whether the checkout moves the wallet block to the top.
		 *
		 * Return false when a payment gateway misbehaves with the moved
		 * block. The block then stays where the gateway put it.
		 *
		 * @param bool                $enabled Whether the express layout runs.
		 * @param Checkflow_Step|null $step    The step being shown.
		 */
		$express = (bool) apply_filters( 'checkflow_express_layout', true, $step );

		wp_localize_script(
			'checkflow',
			'CheckflowData',
			array(
				'rest'       => esc_url_raw( rest_url( 'checkflow/v1/' ) ),
				'nonce'      => wp_create_nonce( 'wp_rest' ),
				'funnel'     => Checkflow_Resolver::funnel() ? Checkflow_Resolver::funnel()->slug : '',
				'step'       => $step->key,
				'stepType'   => $step->type,
				'isCheckout' => 'checkout' === $step->type,
				'express'    => $express ? 'yes' : 'no',
				'debug'      => (bool) ( is_user_logged_in() && current_user_can( 'manage_woocommerce' ) && isset( $_GET['cf_debug'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['cf_debug'] ) ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'fields'     => Checkflow_Fields::js_config(),
				'fieldMap'   => Checkflow_Fields::field_map(),
				'date'       => Checkflow_Calendar::js_config(),
				'stepData'   => array(
					'button'      => Checkflow_Forms::button_config( $step ),
					'prefill'     => Checkflow_Capture::prefill_rows( $step ),
					'hasBranches' => Checkflow_Branches::branches( $step ) ? 1 : 0,
					'showIf'      => Checkflow_Forms::conditions( $step ),
				),
				'i18n'       => array(
					'sending'      => __( 'Sending…', 'checkflow' ),
					'sent'         => __( 'We sent a code to your phone.', 'checkflow' ),
					'verifying'    => __( 'Verifying…', 'checkflow' ),
					'error'        => __( 'Something went wrong. Please try again.', 'checkflow' ),
					'enterCode'    => __( 'Enter the code we sent you.', 'checkflow' ),
					'codeLabel'    => __( 'Verification code', 'checkflow' ),
					'resend'       => __( 'Resend code', 'checkflow' ),
					'expressLabel' => __( 'Express checkout', 'checkflow' ),
					'expressNote'  => __( 'Or enter your details below.', 'checkflow' ),
				),
			)
		);
	}
}
