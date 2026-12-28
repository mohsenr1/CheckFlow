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
 * Whether this request is internal traffic: preview, store manager or bot.
 *
 * Internal traffic is kept out of A/B views at write time and any event it
 * does record is flagged so reports and auto-stop can leave it out.
 *
 * @return bool
 */
function checkflow_is_internal_traffic() {
	if ( checkflow_is_previewing() || checkflow_is_preview_request() || checkflow_is_preview_response() ) {
		return true;
	}
	if ( is_user_logged_in() && ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' ) ) ) {
		return true;
	}
	return function_exists( 'checkflow_is_bot' ) && checkflow_is_bot();
}

/**
 * Whether the current request comes from a crawler or other automated
 * client that should not count as a shopper.
 *
 * @return bool
 */
function checkflow_is_bot() {
	$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
	if ( '' === trim( $ua ) ) {
		return false;
	}
	return (bool) preg_match( '/bot|crawl|spider|slurp|headless|lighthouse|phantom|selenium/i', $ua );
}

/**
 * Normalise a UTC date or date start to Y-m-d 00:00:00.
 *
 * @param mixed $value Date (Y-m-d) or UTC datetime start (Y-m-d 00:00:00).
 * @return string Normalised cutoff, or an empty string when invalid.
 */
function checkflow_utc_cutoff( $value ) {
	$value = trim( (string) $value );
	if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})(?: 00:00:00)?$/', $value, $matches ) ) {
		return '';
	}
	$parts = explode( '-', $matches[1] );
	return checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ? $matches[1] . ' 00:00:00' : '';
}

/**
 * UTC cutoff before which events are left out of every report.
 *
 * Old bot, preview and test rows stored before the internal flag existed
 * have no saved user agent. The merchant can set a date cutoff to exclude
 * them, or use the maintenance action to delete them.
 *
 * @return string UTC datetime (Y-m-d 00:00:00), or an empty string when off.
 */
function checkflow_exclude_before() {
	return checkflow_utc_cutoff( get_option( 'checkflow_exclude_before', '' ) );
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
 * @param float  $amount   Amount.
 * @param string $currency Optional currency code.
 * @return string
 */
function checkflow_price( $amount, $currency = '' ) {
	if ( function_exists( 'wc_price' ) ) {
		$args = '' !== (string) $currency ? array( 'currency' => strtoupper( (string) $currency ) ) : array();
		return wc_price( $amount, $args );
	}
	$text = number_format_i18n( (float) $amount, 2 );
	return '' !== (string) $currency ? $text . ' ' . strtoupper( (string) $currency ) : $text;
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
 * Sanitize HTML and keep WordPress block delimiter comments.
 *
 * wp_kses_post() can drop an HTML comment whose text holds characters such as
 * < or >, including a <!-- wp:... --> marker that makes block content editable.
 * Block delimiters are protected before the HTML filter runs, then put back.
 *
 * @param string $html Raw HTML.
 * @return string
 */
function checkflow_kses_blocks( $html ) {
	$html = (string) $html;
	if ( '' === $html || false === strpos( $html, '<!--' ) ) {
		return wp_kses_post( $html );
	}
	$tokens    = array();
	$prefix    = 'CFBLOCK' . substr( md5( $html ), 0, 8 ) . 'X';
	$protected = preg_replace_callback(
		'/<!--\s*\/?wp:.*?-->/s',
		function ( $match ) use ( &$tokens, $prefix ) {
			$token            = $prefix . count( $tokens ) . 'X';
			$tokens[ $token ] = $match[0];
			return $token;
		},
		$html
	);
	if ( null === $protected ) {
		return wp_kses_post( $html );
	}
	$clean = wp_kses_post( $protected );
	return strtr( $clean, $tokens );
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
 * Parse manual exchange rates from the settings textarea.
 *
 * Each non-empty line is `CODE = RATE` (a colon or space also separates the
 * two). RATE is how many base-currency units one unit of CODE is worth, so
 * `EUR = 1.10` on a USD store means one euro is worth 1.10 US dollars.
 *
 * @param string $raw Raw textarea value.
 * @return array{rates:array<string,float>,errors:string[],normalized:string}
 */
function checkflow_parse_exchange_rates( $raw ) {
	$rates  = array();
	$errors = array();
	$lines  = array();
	$base   = checkflow_base_currency();
	$rows   = preg_split( '/\r\n|\r|\n/', (string) $raw );
	foreach ( (array) $rows as $row ) {
		$row = trim( (string) $row );
		if ( '' === $row || '#' === $row[0] ) {
			continue;
		}
		if ( ! preg_match( '/^([A-Za-z]{3})\s*(?:=|:)?\s*([0-9]+(?:\.[0-9]+)?)$/', $row, $match ) ) {
			$errors[] = $row;
			continue;
		}
		$code = strtoupper( $match[1] );
		$rate = (float) $match[2];
		if ( $code === $base ) {
			continue;
		}
		if ( $rate <= 0 ) {
			$errors[] = $row;
			continue;
		}
		$rates[ $code ] = $rate;
		$lines[ $code ] = $code . ' = ' . rtrim( rtrim( number_format( $rate, 8, '.', '' ), '0' ), '.' );
	}
	return array(
		'rates'      => $rates,
		'errors'     => $errors,
		'normalized' => implode( "\n", array_values( $lines ) ),
	);
}

/**
 * Manual exchange rates saved under Checkflow → Settings → Currency conversion.
 *
 * @return array<string,float> Currency code => base-currency units per unit.
 */
function checkflow_manual_exchange_rates() {
	$parsed = checkflow_parse_exchange_rates( (string) checkflow_setting( 'exchange_rates', '' ) );

	/**
	 * Filter the manual exchange rates used for reports and fixed prices.
	 *
	 * @param array $rates Currency code => base-currency value of one unit.
	 */
	$rates = apply_filters( 'checkflow_manual_exchange_rates', $parsed['rates'] );
	return is_array( $rates ) ? $rates : array();
}

/**
 * Convert between two currencies with a rate table.
 *
 * @param float  $amount Amount in `$from`.
 * @param string $from   Source currency.
 * @param string $to     Target currency.
 * @param array  $rates  Currency code => base-currency units per unit.
 * @return float|null Converted amount, or null when a rate is missing.
 */
function checkflow_convert_with_rates( $amount, $from, $to, $rates ) {
	$from  = strtoupper( trim( (string) $from ) );
	$to    = strtoupper( trim( (string) $to ) );
	$base  = checkflow_base_currency();
	$clean = array();
	foreach ( (array) $rates as $code => $rate ) {
		$code = strtoupper( trim( (string) $code ) );
		if ( is_numeric( $rate ) && (float) $rate > 0 ) {
			$clean[ $code ] = (float) $rate;
		}
	}
	$from_rate = $from === $base ? 1.0 : ( isset( $clean[ $from ] ) ? $clean[ $from ] : null );
	$to_rate   = $to === $base ? 1.0 : ( isset( $clean[ $to ] ) ? $clean[ $to ] : null );
	if ( null === $from_rate || null === $to_rate ) {
		return null;
	}
	return (float) $amount * $from_rate / $to_rate;
}

/**
 * Exchange rates from WooCommerce Multilingual, when it is active.
 *
 * WooCommerce Multilingual keeps every rate against the shop base currency,
 * so reading its table converts in both directions.
 *
 * @return array<string,float>
 */
function checkflow_wcml_exchange_rates() {
	if ( ! isset( $GLOBALS['woocommerce_wpml'] ) || ! is_object( $GLOBALS['woocommerce_wpml'] ) ) {
		return array();
	}
	$wcml = $GLOBALS['woocommerce_wpml'];
	if ( ! isset( $wcml->multi_currency ) || ! is_object( $wcml->multi_currency ) || ! method_exists( $wcml->multi_currency, 'get_exchange_rates' ) ) {
		return array();
	}
	$raw = $wcml->multi_currency->get_exchange_rates();
	if ( ! is_array( $raw ) ) {
		return array();
	}
	// WooCommerce Multilingual stores how many foreign units one base unit
	// buys; the shared converter expects base units per foreign unit.
	$rates = array();
	$base  = checkflow_base_currency();
	foreach ( $raw as $code => $rate ) {
		$code = strtoupper( trim( (string) $code ) );
		if ( $code === $base || ! is_numeric( $rate ) || (float) $rate <= 0 ) {
			continue;
		}
		$rates[ $code ] = 1 / (float) $rate;
	}
	return $rates;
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

	$manual = checkflow_convert_with_rates( $amount, $base, $current, checkflow_manual_exchange_rates() );
	if ( null !== $manual ) {
		return $manual;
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
 * Convert an amount between two currencies for reporting.
 *
 * Fixed-price conversion uses the active request currency; reports need to
 * convert historical order totals from their stored order currency into the
 * store base currency. Supports a generic `checkflow_convert_currency`
 * filter, a compatible `checkflow_convert_amount` filter, WCML for
 * base-currency amounts and the Aelia currency switcher.
 *
 * @param float  $amount  Amount in `$from`.
 * @param string $from    Source currency code.
 * @param string $to      Target currency code.
 * @param string $context `report` by default.
 * @return float|null Converted amount, or null when no rate is available.
 */
function checkflow_convert_currency( $amount, $from, $to, $context = 'report' ) {
	$amount = (float) $amount;
	$from   = strtoupper( trim( (string) $from ) );
	$to     = strtoupper( trim( (string) $to ) );
	if ( '' === $from || '' === $to || $from === $to ) {
		return $amount;
	}

	/**
	 * Convert an amount between two currencies for reporting.
	 *
	 * @param float|null $converted Converted amount, null when unknown.
	 * @param float      $amount    Amount in the source currency.
	 * @param string     $from      Source currency code.
	 * @param string     $to        Target currency code.
	 * @param string     $context   Conversion context.
	 */
	$converted = apply_filters( 'checkflow_convert_currency', null, $amount, $from, $to, $context );
	if ( is_numeric( $converted ) ) {
		return (float) $converted;
	}

	// A converter registered for fixed bump/offer prices uses the same
	// signature, so it can also convert historical reports when it handles
	// the supplied currency pair.
	$converted = apply_filters( 'checkflow_convert_amount', null, $amount, $from, $to, $context );
	if ( is_numeric( $converted ) ) {
		return (float) $converted;
	}

	$manual = checkflow_convert_with_rates( $amount, $from, $to, checkflow_manual_exchange_rates() );
	if ( null !== $manual ) {
		return $manual;
	}

	// WooCommerce Multilingual keeps its rates against the shop base currency,
	// so reading its table works from a foreign currency into base too. The
	// wcml_raw_price_amount filter below only converts base → foreign.
	$wcml = checkflow_convert_with_rates( $amount, $from, $to, checkflow_wcml_exchange_rates() );
	if ( null !== $wcml ) {
		return $wcml;
	}

	if ( $from === checkflow_base_currency() && has_filter( 'wcml_raw_price_amount' ) ) {
		$converted = apply_filters( 'wcml_raw_price_amount', $amount, $to ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WCML hook.
		if ( is_numeric( $converted ) && (float) $converted > 0 ) {
			return (float) $converted;
		}
	}

	if ( class_exists( '\Aelia\WC\CurrencySwitcher\WC_Aelia_CurrencySwitcher' ) ) {
		$switcher = \Aelia\WC\CurrencySwitcher\WC_Aelia_CurrencySwitcher::instance();
		if ( $switcher && method_exists( $switcher, 'convert' ) ) {
			$converted = $switcher->convert( $amount, $from, $to );
			if ( is_numeric( $converted ) ) {
				return (float) $converted;
			}
		}
	}

	return null;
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
