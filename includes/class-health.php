<?php
/**
 * Configuration health checks.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Checkflow stores its data in custom tables created by Checkflow_Schema.

/**
 * Answers "why is this funnel not doing what I expect?" without a support
 * round trip: routing, page assignments, caching, currencies, SMS and the
 * page-builder field map.
 */
class Checkflow_Health {

	/**
	 * Run every check.
	 *
	 * @return array[] Each: id, label, status (pass|warn|fail), detail, fix.
	 */
	public static function checks() {
		$checks = array();

		$checks[] = self::tables();
		$checks[] = self::rewrites();
		$checks[] = self::override();
		$checks[] = self::cart_override();
		$checks[] = self::pages();
		$checks[] = self::block_checkout();
		$checks[] = self::page_cache();
		$checks[] = self::currency();
		$checks[] = self::sms();
		$checks[] = self::lead_email_failures();
		$checks[] = self::volume();
		$checks[] = self::recovery();
		$checks[] = self::upsell_charging();

		return array_values( array_filter( $checks ) );
	}

	/**
	 * Failed lead-email branches have a place to be inspected.
	 *
	 * @return array|null
	 */
	protected static function lead_email_failures() {
		$failures = Checkflow_Branches::failed_emails();
		if ( ! $failures ) {
			return null;
		}
		$count  = count( $failures );
		$drops  = Checkflow_Branches::failed_email_drops();
		$detail = sprintf(
			/* translators: %d number of failed lead emails */
			_n( '%d lead email failed. The submission details are kept below so the lead is not lost.', '%d lead emails failed. The submission details are kept below so the leads are not lost.', $count, 'checkflow' ),
			$count
		);
		if ( $drops['count'] ) {
			$detail .= ' ' . sprintf(
				/* translators: 1: number dropped, 2: limit */
				__( '%1$d older failure(s) were dropped when the stored list reached its limit of %2$d; raise “Failed lead emails to keep” in Settings.', 'checkflow' ),
				$drops['count'],
				Checkflow_Branches::failed_email_limit()
			);
		}
		return self::check(
			'lead-email',
			__( 'Lead email delivery', 'checkflow' ),
			'warn',
			$detail,
			__( 'Check the store’s mail transport (SMTP) and the recipient address, then resend or follow up using the stored lead data.', 'checkflow' )
		);
	}

	/**
	 * Tables exist at the current schema.
	 *
	 * @return array
	 */
	protected static function tables() {
		global $wpdb;
		$missing = array();
		foreach ( array( 'funnels', 'steps', 'variants', 'visitors', 'events', 'recoveries' ) as $name ) {
			$table = Checkflow_Schema::table( $name );
			if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
				$missing[] = $name;
			}
		}
		if ( $missing ) {
			return self::check( 'tables', __( 'Database tables', 'checkflow' ), 'fail', sprintf( /* translators: %s table names */ __( 'Missing tables: %s. Deactivate and reactivate the plugin, or reload any admin page.', 'checkflow' ), implode( ', ', $missing ) ) );
		}
		return self::check( 'tables', __( 'Database tables', 'checkflow' ), 'pass', sprintf( /* translators: %s schema version */ __( 'All tables present (schema %s).', 'checkflow' ), CHECKFLOW_DB_VERSION ) );
	}

	/**
	 * Rewrite rules are current.
	 *
	 * @return array
	 */
	protected static function rewrites() {
		if ( get_option( 'checkflow_rewrites_version' ) !== CHECKFLOW_VERSION ) {
			return self::check( 'rewrites', __( 'Funnel URLs', 'checkflow' ), 'warn', __( 'The funnel URL rules have not been flushed for this version yet. Load any admin page once, or save Settings → Permalinks.', 'checkflow' ) );
		}
		return self::check( 'rewrites', __( 'Funnel URLs', 'checkflow' ), 'pass', __( 'Rewrite rules match the current version.', 'checkflow' ) );
	}

	/**
	 * Exactly one funnel owns checkout.
	 *
	 * @return array
	 */
	protected static function override() {
		$owners = array();
		foreach ( Checkflow_Repository::all( 'active' ) as $funnel ) {
			if ( $funnel->overrides( 'checkout' ) ) {
				$owners[] = $funnel->name;
			}
		}
		if ( count( $owners ) > 1 ) {
			return self::check( 'override', __( 'Checkout override', 'checkflow' ), 'fail', sprintf( /* translators: %s funnel names */ __( 'More than one active funnel replaces checkout (%s). Re-save one funnel so the flag is cleared on the others.', 'checkflow' ), implode( ', ', $owners ) ) );
		}
		if ( ! $owners ) {
			return self::check( 'override', __( 'Checkout override', 'checkflow' ), 'warn', __( 'No funnel replaces checkout, so the store is running the native WooCommerce checkout. That is correct if you use Checkflow only for offers or landing steps.', 'checkflow' ) );
		}
		$funnel = Checkflow_Repository::override_funnel();
		if ( ! $funnel || ! $funnel->step_of_type( 'checkout' ) ) {
			return self::check( 'override', __( 'Checkout override', 'checkflow' ), 'fail', __( 'A funnel has the override flag but no checkout step, so nothing can replace checkout.', 'checkflow' ) );
		}
		return self::check( 'override', __( 'Checkout override', 'checkflow' ), 'pass', sprintf( /* translators: %s funnel name */ __( '%s is serving its checkout step at the native /checkout/ URL.', 'checkflow' ), $funnel->name ) );
	}

	/**
	 * Exactly one funnel owns the cart override.
	 *
	 * @return array
	 */
	protected static function cart_override() {
		$owners = array();
		foreach ( Checkflow_Repository::all( 'active' ) as $funnel ) {
			if ( $funnel->overrides( 'cart' ) ) {
				$owners[] = $funnel->name;
			}
		}
		if ( count( $owners ) > 1 ) {
			return self::check( 'cart-override', __( 'Cart override', 'checkflow' ), 'fail', sprintf( /* translators: %s funnel names */ __( 'More than one active funnel replaces the cart (%s). Re-save one funnel so the flag is cleared on the others.', 'checkflow' ), implode( ', ', $owners ) ) );
		}
		if ( ! $owners ) {
			return self::check( 'cart-override', __( 'Cart override', 'checkflow' ), 'warn', __( 'No funnel replaces the cart, so the store is running the native WooCommerce cart. That is correct if you do not want the cart takeover.', 'checkflow' ) );
		}
		$funnel = Checkflow_Repository::cart_override_funnel();
		if ( ! $funnel || ! $funnel->step_of_type( 'cart' ) ) {
			return self::check( 'cart-override', __( 'Cart override', 'checkflow' ), 'fail', __( 'A funnel has the cart override flag but no cart step, so nothing can replace the cart.', 'checkflow' ) );
		}
		return self::check( 'cart-override', __( 'Cart override', 'checkflow' ), 'pass', sprintf( /* translators: %s funnel name */ __( '%s is serving its cart step at the native /cart/ URL.', 'checkflow' ), $funnel->name ) );
	}

	/**
	 * Assigned pages are published and render the step.
	 *
	 * @return array
	 */
	protected static function pages() {
		$affected = array();
		$count    = 0;
		foreach ( Checkflow_Repository::all() as $funnel ) {
			$problems = array();
			foreach ( $funnel->steps as $step ) {
				$step_label = $step->title ? $step->title : $step->key;
				$entries    = array();
				if ( $step->page_id ) {
					$entries[] = array( (int) $step->page_id, $step_label );
				}
				foreach ( (array) $step->variants as $variant ) {
					$variant_page = isset( $variant->settings['page_id'] ) ? (int) $variant->settings['page_id'] : 0;
					if ( ! $variant_page ) {
						continue;
					}
					$variant_label = $variant->label ? $variant->label : __( 'Variant', 'checkflow' );
					$entries[]     = array(
						$variant_page,
						sprintf( /* translators: 1: step label, 2: variant label */ __( '%1$s (%2$s)', 'checkflow' ), $step_label, $variant_label ),
					);
				}
				foreach ( $entries as $entry ) {
					list( $page_id, $label ) = $entry;
					$count++;
					$page = get_post( $page_id );
					if ( ! $page ) {
						$problems[] = sprintf( /* translators: 1: step or variant label, 2: page id */ __( '%1$s points at page #%2$d, which no longer exists.', 'checkflow' ), $label, $page_id );
						continue;
					}
					if ( 'publish' !== $page->post_status ) {
						$problems[] = sprintf( /* translators: 1: step or variant label, 2: page status */ __( '%1$s uses “%2$s”, a page that is not published.', 'checkflow' ), $label, $page->post_title . ' (' . $page->post_status . ')' );
					}
					if ( ! Checkflow_Step::page_renders_step( $page_id, (string) $step->type ) ) {
						if ( 'checkout' === $step->type ) {
							$problems[] = sprintf( /* translators: %s page title */ __( 'The checkout page “%s” contains neither [checkflow_step] nor the WooCommerce checkout form, so no order form is rendered.', 'checkflow' ), $page->post_title );
						} else {
							$problems[] = sprintf( /* translators: 1: page title, 2: step or variant label */ __( 'The builder page “%1$s” used by %2$s does not contain [checkflow_step], so the step will not render on that page.', 'checkflow' ), $page->post_title, $label );
						}
					}
				}
			}
			if ( $problems ) {
				$affected[ $funnel->id ] = array(
					'name'   => $funnel->name,
					'detail' => implode( ' ', $problems ),
				);
			}
		}
		if ( $affected ) {
			$detail = sprintf(
				/* translators: %d: number of funnels with invalid page assignments. */
				_n( '%d funnel has a missing, unpublished or incomplete step page.', '%d funnels have missing, unpublished or incomplete step pages.', count( $affected ), 'checkflow' ),
				count( $affected )
			);
			return self::check( 'pages', __( 'Step pages', 'checkflow' ), 'fail', $detail ) + array( 'affected' => $affected );
		}
		if ( ! $count ) {
			return self::check( 'pages', __( 'Step pages', 'checkflow' ), 'pass', __( 'Every step is rendered by Checkflow; no builder pages are assigned.', 'checkflow' ) );
		}
		return self::check( 'pages', __( 'Step pages', 'checkflow' ), 'pass', sprintf( /* translators: %d page count */ _n( '%d assigned page is published and reachable.', '%d assigned pages are published and reachable.', $count, 'checkflow' ), $count ) );
	}

	/**
	 * Native checkout page uses the block or the classic form.
	 *
	 * @return array
	 */
	protected static function block_checkout() {
		$page_id = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'checkout' ) : 0;
		$content = $page_id > 0 ? (string) get_post_field( 'post_content', $page_id ) : '';
		$block   = false !== strpos( $content, 'woocommerce/checkout' );

		if ( ! $block ) {
			return self::check( 'blocks', __( 'Checkout page type', 'checkflow' ), 'pass', __( 'The WooCommerce checkout page uses the classic form, which Checkflow can wrap completely.', 'checkflow' ) );
		}

		$override = Checkflow_Repository::override_funnel();
		if ( $override ) {
			return self::check( 'blocks', __( 'Checkout page type', 'checkflow' ), 'pass', __( 'The checkout page holds the Checkout block, but a funnel replaces checkout, so shoppers get the funnel’s classic checkout form at that URL.', 'checkflow' ) );
		}
		return self::check(
			'blocks',
			__( 'Checkout page type', 'checkflow' ),
			'warn',
			__( 'Your checkout page uses the Checkout block and no funnel replaces it. Field rules, payment/shipping rules and bump cart sync still run, but bump checkboxes and step content need the classic checkout: add [checkflow_step] to a page and assign it to the checkout step, or turn on the override.', 'checkflow' )
		);
	}

	/**
	 * Full-page cache in front of the funnel.
	 *
	 * @return array
	 */
	protected static function page_cache() {
		$cache = array();
		if ( defined( 'WP_CACHE' ) && WP_CACHE ) {
			$cache[] = 'WP_CACHE';
		}
		foreach ( array( 'WP_ROCKET_VERSION' => 'WP Rocket', 'LSCWP_V' => 'LiteSpeed Cache', 'W3TC' => 'W3 Total Cache', 'WPFC_MAIN_PATH' => 'WP Fastest Cache', 'AUTOPTIMIZE_PLUGIN_VERSION' => 'Autoptimize', 'CE_FILE' => 'Cache Enabler' ) as $constant => $label ) {
			if ( defined( $constant ) ) {
				$cache[] = $label;
			}
		}
		if ( ! $cache ) {
			return self::check( 'cache', __( 'Page cache', 'checkflow' ), 'pass', __( 'No full-page cache detected. Funnel steps send nocache_headers(), which is enough here.', 'checkflow' ) );
		}
		return self::check(
			'cache',
			__( 'Page cache', 'checkflow' ),
			'warn',
			sprintf( /* translators: %s cache plugin names */ __( 'Detected: %s. Funnel steps send nocache_headers(), but confirm that the plugin honours them; otherwise A/B assignments and gated steps can be served from cache to the wrong shopper.', 'checkflow' ), implode( ', ', $cache ) ),
			__( 'Exclude /checkflow/* and any page assigned to a step.', 'checkflow' )
		);
	}

	/**
	 * Fixed prices on a multi-currency store.
	 *
	 * @return array
	 */
	protected static function currency() {
		$switcher = array();
		foreach ( array( 'WCML_Multi_Currency' => 'WooCommerce Multilingual', 'Aelia\WC\CurrencySwitcher\WC_Aelia_CurrencySwitcher' => 'Aelia Currency Switcher', 'WOOCS' => 'WOOCS' ) as $class => $label ) {
			if ( class_exists( $class ) ) {
				$switcher[] = $label;
			}
		}
		if ( ! $switcher ) {
			return self::check( 'currency', __( 'Currencies', 'checkflow' ), 'pass', sprintf( /* translators: %s currency code */ __( 'Single currency (%s); fixed bump and offer prices are charged as written.', 'checkflow' ), checkflow_base_currency() ) );
		}

		$fixed = 0;
		foreach ( Checkflow_Repository::all() as $funnel ) {
			foreach ( $funnel->steps as $step ) {
				$settings = $step->settings;
				foreach ( (array) ( isset( $settings['bumps'] ) ? $settings['bumps'] : array() ) as $bump ) {
					if ( isset( $bump['price'] ) && '' !== (string) $bump['price'] ) {
						$fixed++;
					}
				}
				foreach ( (array) ( isset( $settings['offers'] ) ? $settings['offers'] : array() ) as $offer ) {
					if ( isset( $offer['price'] ) && '' !== (string) $offer['price'] ) {
						$fixed++;
					}
				}
			}
		}
		if ( ! $fixed ) {
			return self::check( 'currency', __( 'Currencies', 'checkflow' ), 'pass', sprintf( /* translators: %s plugin names */ __( 'Multi-currency detected (%s); no fixed bump/offer prices are set, so catalogue prices are used.', 'checkflow' ), implode( ', ', $switcher ) ) );
		}
		$converted = null !== checkflow_convert_amount( 1, 'bump' );
		return self::check(
			'currency',
			__( 'Currencies', 'checkflow' ),
			$converted ? 'pass' : 'warn',
			sprintf(
				/* translators: 1: plugin names, 2: number of fixed prices */
				__( 'Multi-currency detected (%1$s) and %2$d fixed bump/offer price(s) exist. %3$s', 'checkflow' ),
				implode( ', ', $switcher ),
				$fixed,
				$converted
					? __( 'Fixed prices are converted from the base currency before they are charged.', 'checkflow' )
					: __( 'No conversion is available, so those overrides fall back to the catalogue price instead of charging the wrong amount. Discount percentages keep working: they are relative.', 'checkflow' )
			),
			$converted ? '' : __( 'Set prices as a discount percentage, or hook checkflow_convert_amount.', 'checkflow' )
		);
	}

	/**
	 * SMS gateway configuration.
	 *
	 * @return array
	 */
	protected static function sms() {
		$gateway = (string) checkflow_setting( 'sms_gateway', 'log' );
		if ( 'none' === $gateway ) {
			return self::check( 'sms', __( 'SMS gateway', 'checkflow' ), 'warn', __( 'SMS delivery is disabled, so phone codes cannot be sent. Use the log gateway while developing.', 'checkflow' ) );
		}
		if ( 'log' === $gateway ) {
			return self::check( 'sms', __( 'SMS gateway', 'checkflow' ), 'warn', __( 'The log gateway is active: codes are written to the WooCommerce log and never reach a phone.', 'checkflow' ) );
		}
		$endpoint = (string) checkflow_setting( 'sms_endpoint', '' );
		if ( ! $endpoint || ! wp_http_validate_url( $endpoint ) ) {
			return self::check( 'sms', __( 'SMS gateway', 'checkflow' ), 'fail', __( 'The HTTP gateway has no valid endpoint URL, so every code send will fail.', 'checkflow' ) );
		}
		if ( 0 !== strpos( $endpoint, 'https://' ) && 'local' !== wp_get_environment_type() ) {
			return self::check( 'sms', __( 'SMS gateway', 'checkflow' ), 'fail', __( 'The SMS endpoint must use HTTPS outside a local environment.', 'checkflow' ) );
		}
		return self::check( 'sms', __( 'SMS gateway', 'checkflow' ), 'pass', __( 'An HTTPS HTTP gateway is configured. Send a code from the login wall to confirm the provider accepts the payload.', 'checkflow' ) );
	}

	/**
	 * Event volume versus retention.
	 *
	 * @return array
	 */
	protected static function volume() {
		global $wpdb;
		$table = Checkflow_Schema::table( 'events' );
		$since = gmdate( 'Y-m-d H:i:s', time() - ( 30 * DAY_IN_SECONDS ) );
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at >= %s", $since ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$days  = max( 7, (int) checkflow_setting( 'event_retention_days', 180 ) );

		if ( $count < 1 ) {
			return self::check( 'volume', __( 'Analytics volume', 'checkflow' ), 'pass', __( 'No events in the last 30 days yet.', 'checkflow' ) );
		}
		if ( $count > 200000 ) {
			return self::check( 'volume', __( 'Analytics volume', 'checkflow' ), 'warn', sprintf( /* translators: 1: event count, 2: retention days */ __( '%1$s events in 30 days (retention %2$d days). Reports read live aggregates with a 60-second cache; consider lowering retention.', 'checkflow' ), number_format_i18n( $count ), $days ) );
		}
		return self::check( 'volume', __( 'Analytics volume', 'checkflow' ), 'pass', sprintf( /* translators: 1: event count, 2: retention days */ __( '%1$s events in 30 days, retention %2$d days.', 'checkflow' ), number_format_i18n( $count ), $days ) );
	}

	/**
	 * Abandoned checkout recovery state.
	 *
	 * @return array
	 */
	protected static function recovery() {
		if ( ! checkflow_setting( 'recovery_enabled', 0 ) ) {
			return self::check( 'recovery', __( 'Abandoned checkout recovery', 'checkflow' ), 'warn', __( 'Off. Checkflow already captures checkout carts; turning it on sends a reminder with a cart-restoring link.', 'checkflow' ) );
		}
		global $wpdb;
		$table = Checkflow_Schema::table( 'recoveries' );
		$open  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'open'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$next  = wp_next_scheduled( 'checkflow_recovery_scan' );
		$detail = sprintf( /* translators: %d open carts */ __( '%d abandoned cart(s) open. Reminders run every 15 minutes via WP-Cron.', 'checkflow' ), $open );
		if ( ! $next ) {
			return self::check( 'recovery', __( 'Abandoned checkout recovery', 'checkflow' ), 'warn', $detail . ' ' . __( 'The scan event is not scheduled yet; it is scheduled on the next admin request.', 'checkflow' ) );
		}
		return self::check( 'recovery', __( 'Abandoned checkout recovery', 'checkflow' ), 'pass', $detail );
	}

	/**
	 * Enabled gateways have an offer charge listener.
	 *
	 * @return array|null
	 */
	protected static function upsell_charging() {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return null;
		}
		/**
		 * Gateway ids that never need a one-click charge listener.
		 *
		 * @param string[] $ids Offline gateway ids.
		 */
		$offline = (array) apply_filters( 'checkflow_charge_offline_gateways', array( 'cod', 'cheque', 'bacs' ) );
		$missing = array();
		foreach ( (array) WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( ! is_object( $gateway ) || ! method_exists( $gateway, 'is_available' ) || ! $gateway->is_available() ) {
				continue;
			}
			$id = isset( $gateway->id ) ? (string) $gateway->id : '';
			if ( '' === $id || in_array( $id, $offline, true ) || Checkflow_Charging::has_listener( $id ) ) {
				continue;
			}
			$missing[] = isset( $gateway->method_title ) && '' !== (string) $gateway->method_title ? (string) $gateway->method_title : $id;
		}
		if ( $missing ) {
			return self::check(
				'upsell-charging',
				__( 'Offer one-click charging', 'checkflow' ),
				'warn',
				sprintf(
					/* translators: %s gateway names */
					__( 'No automatic charge listener handles %s yet. Orders paid with it keep the accepted offer on the order, and the order note says the store must charge it by hand.', 'checkflow' ),
					implode( ', ', $missing )
				)
			);
		}
		return self::check( 'upsell-charging', __( 'Offer one-click charging', 'checkflow' ), 'pass', __( 'Every enabled online gateway has an automatic offer charge listener (Stripe, WooPayments, PayPal, Square or Mollie), or is an offline method that needs none.', 'checkflow' ) );
	}

	/**
	 * Field mappings configured across the funnels.
	 *
	 * @return array[]
	 */
	public static function field_maps() {
		$rows = array();
		foreach ( Checkflow_Repository::all() as $funnel ) {
			foreach ( $funnel->steps as $step ) {
				$maps = isset( $step->settings['field_map'] ) && is_array( $step->settings['field_map'] ) ? $step->settings['field_map'] : array();
				foreach ( $maps as $map ) {
					$rows[] = array(
						'funnel' => $funnel->name,
						'step'   => $step->title ? $step->title : $step->key,
						'source' => isset( $map['source'] ) ? (string) $map['source'] : '',
						'target' => isset( $map['target'] ) ? (string) $map['target'] : '',
						'url'    => $step->url( array( 'cf_debug' => 1 ) ),
					);
				}
			}
		}
		return $rows;
	}

	/**
	 * Build one check row.
	 *
	 * @param string $id     Check id.
	 * @param string $label  Label.
	 * @param string $status pass|warn|fail.
	 * @param string $detail Detail.
	 * @param string $fix    Suggested fix.
	 * @return array
	 */
	protected static function check( $id, $label, $status, $detail, $fix = '' ) {
		return array(
			'id'     => $id,
			'label'  => $label,
			'status' => $status,
			'detail' => $detail,
			'fix'    => $fix,
		);
	}
}
