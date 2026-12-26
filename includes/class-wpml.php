<?php
/**
 * WPML integration: WooCommerce page language continuity and funnel strings.
 *
 * WooCommerce reads the cart, checkout and account pages from single options,
 * so every language is sent to the default-language page. WooCommerce
 * Multilingual normally maps those lookups per language; this covers the same
 * ground when it is not installed, as long as WPML owns a translation.
 *
 * Funnel titles and bodies live in the plugin's own tables, which WPML cannot
 * read on its own, so they are registered as dynamic strings instead. They then
 * appear under String Translation → domain "Checkflow funnels".
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * WPML compatibility.
 */
class Checkflow_WPML {

	/**
	 * String Translation group for funnel content.
	 */
	const GROUP = 'Checkflow funnels';

	/**
	 * WooCommerce pages that can have a translated counterpart.
	 *
	 * @var string[]
	 */
	protected static $pages = array( 'shop', 'cart', 'checkout', 'myaccount', 'terms' );

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		// WooCommerce reads each page through its own filter, and WPML only
		// registers its lookup after plugins load, so the WPML check belongs in
		// the callback rather than here.
		foreach ( self::$pages as $page ) {
			add_filter( 'woocommerce_get_' . $page . '_page_id', array( __CLASS__, 'page_id' ) );
		}
		add_action( 'admin_init', array( __CLASS__, 'register_strings' ) );
	}

	/**
	 * Return the translated page for the active language, when one exists.
	 *
	 * @param int $id Page ID stored in the WooCommerce option.
	 * @return int
	 */
	public static function page_id( $id ) {
		$id = (int) $id;
		if ( $id <= 0 || defined( 'WCML_VERSION' ) || ! has_filter( 'wpml_object_id' ) ) {
			return $id;
		}
		$translated = (int) apply_filters( 'wpml_object_id', $id, 'page', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML hook.
		return $translated > 0 ? $translated : $id;
	}

	/**
	 * Translate one registered funnel string.
	 *
	 * @param string $text      Source text.
	 * @param string $name      Stable string name.
	 * @param bool   $multiline Whether the value can hold HTML.
	 * @return string
	 */
	public static function translate( $text, $name, $multiline = false ) {
		$text = (string) $text;
		if ( '' === $text || ! function_exists( 'icl_register_string' ) ) {
			return $text;
		}
		icl_register_string( self::GROUP, $name, $text, false, $multiline );
		$translated = apply_filters( 'wpml_translate_single_string', $text, self::GROUP, $name ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML hook.
		return is_string( $translated ) && '' !== $translated ? $translated : $text;
	}

	/**
	 * Add the active language prefix to a plugin-generated URL.
	 *
	 * Funnel step URLs are built from home_url(), which WPML does not rewrite,
	 * so redirects and progress links would otherwise leave the language.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function localize_url( $url ) {
		$url = (string) $url;
		if ( '' === $url || ! has_filter( 'wpml_permalink' ) ) {
			return $url;
		}
		$language  = apply_filters( 'wpml_current_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML hook.
		$localized = apply_filters( 'wpml_permalink', $url, $language ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML hook.
		return is_string( $localized ) && '' !== $localized ? $localized : $url;
	}

	/**
	 * Register every step title and body so translators see them without
	 * visiting each funnel first.
	 *
	 * @return void
	 */
	public static function register_strings() {
		if ( ! function_exists( 'icl_register_string' ) || ! class_exists( 'Checkflow_Repository' ) ) {
			return;
		}
		foreach ( (array) Checkflow_Repository::all() as $funnel ) {
			foreach ( (array) $funnel->steps as $step ) {
				icl_register_string( self::GROUP, 'step-' . $step->id . '-title', $step->title );
				$body = isset( $step->settings['body'] ) ? (string) $step->settings['body'] : '';
				if ( '' !== $body ) {
					icl_register_string( self::GROUP, 'step-' . $step->id . '-body', $body, false, true );
				}
				foreach ( (array) $step->variants as $variant ) {
					$variant_body = isset( $variant->settings['body'] ) ? (string) $variant->settings['body'] : '';
					if ( '' !== $variant_body ) {
						icl_register_string( self::GROUP, 'step-' . $step->id . '-body-v' . $variant->id, $variant_body, false, true );
					}
				}
			}
		}
	}
}
