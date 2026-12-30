<?php
/**
 * Plugin Name:       Checkflow — Checkout Funnels for WooCommerce
 * Plugin URI:        https://virtualwave.dev/checkflow
 * Description:       Design customer journeys across cart, checkout, thank-you and offer steps. A/B test every step, gate checkout behind phone/JWT/SSO login, and conditionally control fields, shipping and payment gateways.
 * Version:           0.10.188
 * Author:            Virtualwave
 * Author URI:        https://virtualwave.dev
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       checkflow
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.8
 * WC tested up to:   10.0
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

define( 'CHECKFLOW_VERSION', '0.10.188' );
define( 'CHECKFLOW_FILE', __FILE__ );
define( 'CHECKFLOW_DIR', plugin_dir_path( __FILE__ ) );
define( 'CHECKFLOW_URL', plugin_dir_url( __FILE__ ) );
define( 'CHECKFLOW_DB_VERSION', '1.5.0' );

$checkflow_includes = array(
	'includes/helpers.php',
	'includes/class-settings.php',
	'includes/class-schema.php',
	'includes/class-models.php',
	'includes/class-repository.php',
	'includes/class-wpml.php',
	'includes/class-conditions.php',
	'includes/class-segments.php',
	'includes/class-attribution.php',
	'includes/class-variants.php',
	'includes/class-step-types.php',
	'includes/class-sms.php',
	'includes/class-auth.php',
	'includes/class-bumps.php',
	'includes/class-calendar.php',
	'includes/class-fields.php',
	'includes/class-capture.php',
	'includes/class-forms.php',
	'includes/class-preview-data.php',
	'includes/class-branches.php',
	'includes/class-rules.php',
	'includes/class-coupons.php',
	'includes/class-offers.php',
	'includes/class-stripe-charging.php',
	'includes/class-woopayments-charging.php',
	'includes/class-paypal-charging.php',
	'includes/class-square-charging.php',
	'includes/class-mollie-charging.php',
	'includes/class-charging.php',
	'includes/class-commerce.php',
	'includes/class-events.php',
	'includes/class-recovery.php',
	'includes/class-blocks.php',
	'includes/class-health.php',
	'includes/class-portability.php',
	'includes/class-template-tools.php',
	'includes/class-copy.php',
	'includes/class-privacy.php',
	'includes/class-stats.php',
	'includes/class-resolver.php',
	'includes/class-steps.php',
	'includes/class-router.php',
	'includes/class-assets.php',
	'includes/class-shortcodes.php',
	'includes/class-pdf-text.php',
	'includes/class-invoice.php',
	'includes/class-rest.php',
	'includes/class-admin.php',
	'includes/class-plugin.php',
);

foreach ( $checkflow_includes as $checkflow_include ) {
	require_once CHECKFLOW_DIR . $checkflow_include;
}
unset( $checkflow_includes, $checkflow_include );

// Refuse template preview POSTs before any init, wp_loaded or wp handler runs.
add_action( 'plugins_loaded', array( 'Checkflow_Router', 'guard_template_preview_post' ), 1 );
add_action( 'plugins_loaded', array( 'Checkflow_Plugin', 'boot' ), 20 );

/**
 * Load translations. WordPress.org installs do this automatically; a plugin
 * shipped as a zip needs the explicit call.
 */
add_action(
	'init',
	function () {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- The plugin is also shipped as a zip, where WordPress does not load translations automatically.
		load_plugin_textdomain( 'checkflow', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

register_activation_hook( __FILE__, array( 'Checkflow_Schema', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Checkflow_Schema', 'deactivate' ) );

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS).
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);
