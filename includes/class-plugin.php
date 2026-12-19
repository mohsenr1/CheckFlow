<?php
/**
 * Plugin container and boot sequence.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin modules together once WooCommerce is available.
 */
class Checkflow_Plugin {

	/** @var bool */
	protected static $booted = false;

	/**
	 * Boot the plugin.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					if ( current_user_can( 'activate_plugins' ) ) {
						echo '<div class="notice notice-error"><p>' . esc_html__( 'Checkflow needs WooCommerce to be installed and active.', 'checkflow' ) . '</p></div>';
					}
				}
			);
			return;
		}

		Checkflow_Schema::maybe_upgrade();

		// Audience segments used to be saved on each funnel; move the
		// funnels saved before this version into the store-wide list once.
		Checkflow_Segments::maybe_migrate();

		// Activation flushes rewrite rules before this plugin's rules exist, so
		// flush once more on the first request after each version change.
		if ( get_option( 'checkflow_rewrites_version' ) !== CHECKFLOW_VERSION ) {
			add_action(
				'init',
				function () {
					flush_rewrite_rules( false );
					update_option( 'checkflow_rewrites_version', CHECKFLOW_VERSION );
				},
				99
			);
		}

		Checkflow_Attribution::boot();
		Checkflow_WPML::boot();
		Checkflow_Resolver::boot();
		Checkflow_Router::boot();
		Checkflow_Steps::boot();
		Checkflow_Commerce::boot();
		Checkflow_Bumps::boot();
		Checkflow_Fields::boot();
		Checkflow_Capture::boot();
		Checkflow_Branches::boot();
		Checkflow_Rules::boot();
		Checkflow_Coupons::boot();
		Checkflow_Offers::boot();
		Checkflow_Stripe_Charging::boot();
		Checkflow_WooPayments_Charging::boot();
		Checkflow_PayPal_Charging::boot();
		Checkflow_Events::boot();
		Checkflow_Recovery::boot();
		Checkflow_Blocks::boot();
		Checkflow_Privacy::boot();
		Checkflow_Shortcodes::boot();
		Checkflow_Invoice::boot();
		Checkflow_Assets::boot();
		Checkflow_Rest::boot();

		if ( is_admin() ) {
			Checkflow_Admin::boot();
		}
	}
}
