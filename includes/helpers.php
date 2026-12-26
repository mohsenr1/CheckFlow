<?php
/**
 * Checkflow helpers.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings, merged with defaults.
 *
 * @return array
 */
function checkflow_settings( $refresh = false ) {
	static $settings = null;
	if ( null === $settings || $refresh ) {
		$stored   = get_option( Checkflow_Settings::OPTION, array() );
		$settings = wp_parse_args( is_array( $stored ) ? $stored : array(), Checkflow_Settings::defaults() );
	}
	return $settings;
}

/**
 * Single setting value.
 *
 * @param string $key     Setting key.
 * @param mixed  $default Fallback.
 * @return mixed
 */
function checkflow_setting( $key, $default = '' ) {
	$settings = checkflow_settings();
	return array_key_exists( $key, $settings ) ? $settings[ $key ] : $default;
}

/**
 * Decode a JSON string coming from funnel/step settings.
 *
 * @param mixed $raw      Raw value (string JSON or array).
 * @param array $fallback Fallback value.
 * @return array
 */
function checkflow_json_decode( $raw, $fallback = array() ) {
	if ( is_array( $raw ) ) {
		return $raw;
	}
	if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
		return $fallback;
	}
	$decoded = json_decode( $raw, true );
	return is_array( $decoded ) ? $decoded : $fallback;
}

/**
 * Register a step type from an add-on.
 *
 * `$args` takes a `label` and an optional `render` callback that receives
 * `( $step, $funnel, $settings, $order )` and returns the step's content;
 * without one the step is content-only, like a landing step. Only the
 * built-in cart, checkout, thank-you, offer and login types lead with a
 * WooCommerce component, so `hide_default` does not apply to an add-on type.
 * Checkflow still owns routing, conditions, A/B variants and analytics for
 * it. Read the registry through the `checkflow_step_types` filter, and call
 * this on `plugins_loaded` (after Checkflow booted).
 *
 * @param string $key  Type key.
 * @param array  $args label, render.
 * @return bool
 */
function checkflow_register_step_type( $key, $args = array() ) {
	return Checkflow_Step_Types::register( $key, $args );
}

/**
 * Anonymous visitor id (32 hex chars), stored in a first-party cookie.
 *
 * @return string
 */
function checkflow_sid() {
	static $sid = null;
	if ( null !== $sid ) {
		return $sid;
	}
	if ( ! empty( $_COOKIE['checkflow_sid'] ) ) {
		$candidate = preg_replace( '/[^a-f0-9]/', '', strtolower( (string) $_COOKIE['checkflow_sid'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only hex characters are kept.
		if ( 32 === strlen( $candidate ) ) {
			$sid = $candidate;
			return $sid;
		}
	}
	$sid = bin2hex( random_bytes( 16 ) );
	if ( ! headers_sent() ) {
		setcookie( 'checkflow_sid', $sid, time() + ( 400 * DAY_IN_SECONDS ), COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
		$_COOKIE['checkflow_sid'] = $sid;
	}
	return $sid;
}

/**
 * Set a first-party cookie.
 *
 * @param string   $name  Cookie name.
 * @param string   $value Value.
 * @param int|null $days  Lifetime in days; null keeps it for the browser
 *                        session only.
 * @return void
 */
function checkflow_set_cookie( $name, $value, $days = 30 ) {
	if ( headers_sent() ) {
		return;
	}
	$expires = null === $days ? 0 : time() + ( (int) $days * DAY_IN_SECONDS );
	setcookie( $name, $value, $expires, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
	$_COOKIE[ $name ] = $value;
}

/**
 * Whether a manager has preview on: from a signed ?cf_preview=<nonce> link,
 * or from the session cookie that remembers it. This is any page the manager
 * posts an order or a payment from.
 *
 * @return bool
 */
function checkflow_is_previewing() {
	if ( ! is_user_logged_in() || ! current_user_can( 'manage_woocommerce' ) ) {
		return false;
	}
	if ( isset( $_GET['cf_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! is_scalar( $_GET['cf_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized on the next line.
			return false;
		}
		$nonce = sanitize_text_field( wp_unslash( (string) $_GET['cf_preview'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return '' !== $nonce && (bool) wp_verify_nonce( $nonce, 'checkflow_preview' );
	}
	return isset( $_COOKIE['checkflow_preview'] ) && '1' === (string) $_COOKIE['checkflow_preview']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read-only flag compared with 1.
}

/**
 * Query arguments that turn a manager's preview on.
 *
 * The value is a nonce tied to the signed-in manager, so a bare
 * ?cf_preview=1 URL cannot open a draft funnel or a draft builder page.
 *
 * @return array<string,string>
 */
function checkflow_preview_args() {
	return array( 'cf_preview' => wp_create_nonce( 'checkflow_preview' ) );
}

/**
 * Whether this request is a preview response: a Checkflow preview, a
 * WordPress preview, or a URL that carries a preview flag even when the
 * visitor cannot preview. Page caches and search engines must leave these
 * responses alone.
 *
 * @return bool
 */
function checkflow_is_preview_response() {
	if ( checkflow_is_preview_request() ) {
		return true;
	}
	if ( isset( $_GET['cf_preview'] ) && is_scalar( $_GET['cf_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Unslashed and only checked against an empty value below.
		$value = (string) wp_unslash( $_GET['cf_preview'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Unslashed and only checked against an empty value.
		if ( '' !== $value && '0' !== $value ) {
			return true;
		}
	}
	if ( isset( $_GET['preview'] ) && is_scalar( $_GET['preview'] ) && '' !== (string) wp_unslash( $_GET['preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only checked for a non-empty value.
		return true;
	}
	return function_exists( 'is_preview' ) && is_preview();
}

/**
 * Whether the current request is an authenticated funnel preview. The
 * remembered preview belongs to the funnel journey, so normal browsing of
 * the rest of the store never silently counts as preview.
 *
 * @return bool
 */
function checkflow_is_preview_request() {
	if ( ! checkflow_is_previewing() ) {
		return false;
	}
	if ( isset( $_GET['cf_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return true;
	}
	return (bool) ( get_query_var( 'cf_funnel' ) || get_query_var( 'cf_step' ) || ( function_exists( 'is_checkout' ) && is_checkout() ) );
}

/**
 * URL that turns the remembered preview off.
 *
 * @return string
 */
function checkflow_preview_off_url() {
	return add_query_arg( 'cf_preview', '0', remove_query_arg( 'cf_preview' ) );
}

/**
 * Normalize a phone number towards E.164. Keeps a leading "+" when present.
 *
 * @param string $phone   Raw phone.
 * @param string $country Two letter default country (optional).
 * @return string
 */
function checkflow_normalize_phone( $phone, $country = '' ) {
	$phone = trim( (string) $phone );
	$plus  = ( 0 === strpos( $phone, '+' ) );
	$phone = preg_replace( '/[^0-9]/', '', $phone );

	if ( '' === $phone ) {
		return '';
	}
	if ( $plus ) {
		return '+' . $phone;
	}
	$country = strtoupper( (string) $country );
	$codes   = array(
		'US' => '1',
		'CA' => '1',
		'GB' => '44',
		'DE' => '49',
		'FR' => '33',
		'IR' => '98',
		'TR' => '90',
		'AE' => '971',
		'AU' => '61',
		'NL' => '31',
		'ES' => '34',
		'IT' => '39',
		'IN' => '91',
	);
	if ( isset( $codes[ $country ] ) ) {
		return '+' . $codes[ $country ] . ltrim( $phone, '0' );
	}
	return '+' . $phone;
}

/**
 * Admin URL for a Checkflow screen.
 *
 * @param array $args Extra query args.
 * @return string
 */
function checkflow_admin_url( $args = array() ) {
	$args = wp_parse_args( $args, array( 'page' => 'checkflow' ) );
	return add_query_arg( $args, admin_url( 'admin.php' ) );
}

/**
 * Log through WooCommerce when available, error_log otherwise.
 *
 * @param string $message Message.
 * @param string $level   WC log level.
 * @return void
 */
function checkflow_log( $message, $level = 'info' ) {
	if ( function_exists( 'wc_get_logger' ) ) {
		wc_get_logger()->log( $level, $message, array( 'source' => 'checkflow' ) );
		return;
	}
	error_log( '[checkflow] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

/**
 * Format money with WooCommerce when available.
 *
 * @param float $amount Amount.
 * @return string
 */
function checkflow_price( $amount ) {
	if ( function_exists( 'wc_price' ) ) {
		return wc_price( $amount );
	}
	return number_format_i18n( (float) $amount, 2 );
}

/**
 * Sanitize a CSS selector supplied by an administrator.
 *
 * Selectors are only ever handed to querySelector on the front end, so the
 * dangerous characters are the ones that could break out of a JS or CSS
 * context. The value never reaches HTML unslashed or unescaped.
 *
 * @param string $selector Raw selector.
 * @return string
 */
function checkflow_sanitize_selector( $selector ) {
	$selector = preg_replace( '/[;{}<>]/', '', (string) $selector );
	$selector = preg_replace( '/\s+/', ' ', (string) $selector );
	return substr( trim( (string) $selector ), 0, 200 );
}

/**
 * Sanitize administrator CSS.
 *
 * Strips tags and the CSS features that can execute script or load remote
 * behaviour, while leaving normal declarations and selectors intact.
 *
 * @param string $css Raw CSS.
 * @return string
 */
function checkflow_sanitize_css( $css ) {
	$css = wp_strip_all_tags( (string) $css );
	$css = str_ireplace(
		array( '</style', 'expression(', 'javascript:', '@import', 'behavior:', '-moz-binding' ),
		'',
		$css
	);
	return trim( $css );
}

/**
 * Step title or body in the active WPML language.
 *
 * Funnel content lives in the plugin's own tables, so WPML cannot pick it up
 * from a config file; the strings are registered with String Translation and
 * read back through this helper.
 *
 * @param Checkflow_Step $step       Step.
 * @param string         $text       Source text.
 * @param string         $field      title|body.
 * @param int            $variant_id Variant whose override is rendered, if any.
 * @return string
 */
function checkflow_step_string( $step, $text, $field = 'title', $variant_id = 0 ) {
	$text = (string) $text;
	if ( '' === $text || ! is_object( $step ) || empty( $step->id ) || ! class_exists( 'Checkflow_WPML' ) ) {
		return $text;
	}
	$name = 'step-' . (int) $step->id . '-' . $field;
	if ( $variant_id ) {
		$name .= '-v' . (int) $variant_id;
	}
	return Checkflow_WPML::translate( $text, $name, 'body' === $field );
}

/**
 * Native WooCommerce page URL (cart, checkout, my-account…).
 *
 * @param string $page Page key.
 * @return string
 */
function checkflow_native_page_url( $page ) {
	if ( ! function_exists( 'wc_get_page_id' ) ) {
		return '';
	}
	$id = wc_get_page_id( $page );
	if ( $id <= 0 ) {
		return '';
	}
	$url = get_permalink( $id );
	return $url ? $url : '';
}

/**
 * Store base currency (the one fixed price overrides are written in).
 *
 * @return string
 */
function checkflow_base_currency() {
	return strtoupper( (string) get_option( 'woocommerce_currency', 'USD' ) );
}

/**
 * Currency the shopper is being charged in right now.
 *
 * @return string
 */
function checkflow_active_currency() {
	$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : checkflow_base_currency();
	return strtoupper( (string) $currency );
}

/**
 * Whether a currency switcher changed the price currency for this request.
 *
 * @return bool
 */
function checkflow_is_multi_currency() {
	return checkflow_active_currency() !== checkflow_base_currency();
}

/**
 * Convert a fixed price override from the base currency to the active one.
 *
 * Fixed bump/offer prices are authored in the store's base currency. On a
 * multi-currency store applying them unchanged charges the wrong amount, so
 * the caller falls back to the catalogue price unless a conversion is known.
 * Supports WooCommerce Multilingual, the Aelia currency switcher and a
 * generic `checkflow_convert_amount` filter.
 *
 * @param float  $amount  Amount in the base currency.
 * @param string $context `bump` or `offer`.
 * @return float|null Converted amount, or null when it cannot be determined.
 */
function checkflow_convert_amount( $amount, $context = 'offer' ) {
	$amount  = (float) $amount;
	$base    = checkflow_base_currency();
	$current = checkflow_active_currency();
	if ( $base === $current ) {
		return $amount;
	}

	/**
	 * Convert a Checkflow fixed price into the shopper's currency.
	 *
	 * @param float|null $converted Converted amount, null when unknown.
	 * @param float      $amount    Amount in the base currency.
	 * @param string     $base      Base currency code.
	 * @param string     $current   Active currency code.
	 * @param string     $context   `bump` or `offer`.
	 */
	$converted = apply_filters( 'checkflow_convert_amount', null, $amount, $base, $current, $context );
	if ( is_numeric( $converted ) ) {
		return (float) $converted;
	}

	if ( has_filter( 'wcml_raw_price_amount' ) ) {
		$converted = apply_filters( 'wcml_raw_price_amount', $amount, $current ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WCML hook.
		if ( is_numeric( $converted ) && (float) $converted > 0 ) {
			return (float) $converted;
		}
	}

	if ( class_exists( '\Aelia\WC\CurrencySwitcher\WC_Aelia_CurrencySwitcher' ) ) {
		$switcher = \Aelia\WC\CurrencySwitcher\WC_Aelia_CurrencySwitcher::instance();
		if ( $switcher && method_exists( $switcher, 'convert' ) ) {
			$converted = $switcher->convert( $amount, $base, $current );
			if ( is_numeric( $converted ) ) {
				return (float) $converted;
			}
		}
	}

	return null;
}

/**
 * Round an amount to the store's price precision.
 *
 * @param float $amount Amount.
 * @return float
 */
function checkflow_round_price( $amount ) {
	$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
	return round( (float) $amount, (int) $decimals );
}

/**
 * Trimmed, escaped redirect target restricted to this site.
 *
 * @param string $url Requested URL.
 * @param string $fallback Fallback URL.
 * @return string
 */
function checkflow_safe_redirect( $url, $fallback = '' ) {
	if ( '' === $fallback ) {
		$fallback = home_url( '/' );
	}
	$url = wp_validate_redirect( (string) $url, '' );
	return $url ? $url : $fallback;
}
