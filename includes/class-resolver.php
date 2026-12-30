<?php
/**
 * Resolves the funnel and step for the current request.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Determines which funnel step the visitor is on.
 */
class Checkflow_Resolver {

	/** @var bool */
	protected static $resolved = false;

	/** @var Checkflow_Funnel|null */
	protected static $funnel = null;

	/** @var Checkflow_Step|null */
	protected static $step = null;

	/** @var bool */
	protected static $resolving = false;

	/** @var bool */
	protected static $native_checkout = false;

	/** @var bool */
	protected static $native_cart = false;

	/** @var bool */
	protected static $template_preview = false;

	/** @var string */
	protected static $template_preview_url = '';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'wp', array( __CLASS__, 'resolve' ), 1 );
		add_filter( 'woocommerce_is_checkout', array( __CLASS__, 'filter_is_checkout' ) );
		add_filter( 'woocommerce_get_checkout_url', array( __CLASS__, 'filter_checkout_url' ), 99 );
	}

	/**
	 * Resolve for the current request.
	 *
	 * @return void
	 */
	public static function resolve() {
		if ( self::$resolved || self::$resolving ) {
			return;
		}
		self::$resolving = true;
		self::$template_preview = false;
		self::$template_preview_url = '';

		$slug = '';
		$key  = '';

		foreach ( array( 'cf_funnel', 'cf_step' ) as $var ) {
			$value = get_query_var( $var );
			if ( $value ) {
				if ( 'cf_funnel' === $var ) {
					$slug = sanitize_title( $value );
				} else {
					$key = sanitize_key( $value );
				}
			}
		}
		if ( ! $slug && isset( $_GET['cf_funnel'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$slug = sanitize_title( wp_unslash( $_GET['cf_funnel'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( ! $key && isset( $_GET['cf_step'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$key = sanitize_key( wp_unslash( $_GET['cf_step'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		if ( ! $slug && is_singular() ) {
			$step = Checkflow_Repository::step_for_page( get_queried_object_id() );
			if ( $step ) {
				self::$step   = $step;
				self::$funnel = $step->funnel;
			}
		}

		if ( $slug ) {
			$funnel = Checkflow_Repository::get_by_slug( $slug );
			if ( $funnel && self::is_visible( $funnel ) ) {
				self::$funnel = $funnel;
				if ( $key ) {
					self::$step = $funnel->step( $key );
				} else {
					self::$step = $funnel->entry_step();
				}
			}
		}

		if ( ! self::$funnel && isset( $_COOKIE['checkflow_funnel'] ) ) {
			$cookie_funnel = Checkflow_Repository::get_by_slug( sanitize_title( wp_unslash( $_COOKIE['checkflow_funnel'] ) ) );
			if ( $cookie_funnel && self::is_visible( $cookie_funnel ) ) {
				self::$funnel = $cookie_funnel;
			}
		}

		// The funnel that replaces checkout serves its checkout step on the
		// native WooCommerce checkout URL instead of its own slug.
		if ( ! self::$step && function_exists( 'wc_get_page_id' ) ) {
			$checkout_page = (int) wc_get_page_id( 'checkout' );
			if ( $checkout_page > 0 && is_page( $checkout_page ) ) {
				$override_funnel = Checkflow_Repository::override_funnel();
				$override_step   = $override_funnel ? $override_funnel->step_of_type( 'checkout' ) : null;
				if ( $override_step ) {
					self::$funnel          = $override_funnel;
					self::$step            = $override_step;
					self::$native_checkout = true;
				}
			}
		}

		// The funnel that replaces the cart serves its cart step on the
		// native WooCommerce cart URL instead of its own slug.
		if ( ! self::$step && function_exists( 'wc_get_page_id' ) ) {
			$cart_page = (int) wc_get_page_id( 'cart' );
			if ( $cart_page > 0 && is_page( $cart_page ) ) {
				$override_funnel = Checkflow_Repository::cart_override_funnel();
				$override_step   = $override_funnel ? $override_funnel->step_of_type( 'cart' ) : null;
				if ( $override_step ) {
					self::$funnel      = $override_funnel;
					self::$step        = $override_step;
					self::$native_cart = true;
				}
			}
		}

		if ( self::$funnel ) {
			checkflow_set_cookie( 'checkflow_funnel', self::$funnel->slug, 7 );
		}
		if ( self::$step && self::$funnel ) {
			checkflow_set_cookie( 'checkflow_step', self::$step->key, 7 );
		}

		self::$resolved = true;
		self::$resolving = false;
	}

	/**
	 * Whether a funnel may serve this request.
	 *
	 * A draft or archived funnel is hidden from visitors, but a manager with
	 * preview on can still open it to check the journey before publishing.
	 *
	 * @param Checkflow_Funnel $funnel Funnel.
	 * @return bool
	 */
	protected static function is_visible( $funnel ) {
		return 'active' === $funnel->status || checkflow_is_previewing();
	}

	/**
	 * Current funnel.
	 *
	 * @return Checkflow_Funnel|null
	 */
	public static function funnel() {
		if ( ! self::$resolved && did_action( 'wp' ) ) {
			self::resolve();
		}
		return self::$funnel;
	}

	/**
	 * Whether the current request is a native WooCommerce cart or checkout
	 * page rendered by a funnel that overrides it.
	 *
	 * @return bool
	 */
	public static function is_native_override() {
		if ( ! self::$resolved && did_action( 'wp' ) ) {
			self::resolve();
		}
		return self::$native_checkout || self::$native_cart;
	}

	/**
	 * Current step.
	 *
	 * @return Checkflow_Step|null
	 */
	public static function step() {
		if ( ! self::$resolved && did_action( 'wp' ) ) {
			self::resolve();
		}
		return self::$step;
	}

	/**
	 * Serve a template preview request with in-memory models.
	 *
	 * Nothing is saved to the database. Assets and the step renderer read the
	 * preview funnel and step through the normal resolver methods.
	 *
	 * @param Checkflow_Funnel $funnel       Preview funnel.
	 * @param Checkflow_Step   $step         Preview step.
	 * @param string           $preview_url  Signed URL this preview renders, used as the inert form action.
	 * @return void
	 */
	public static function set_preview( $funnel, $step, $preview_url = '' ) {
		self::$funnel                = $funnel;
		self::$step                  = $step;
		self::$resolved              = true;
		self::$resolving             = false;
		self::$native_checkout       = false;
		self::$native_cart           = false;
		self::$template_preview      = true;
		self::$template_preview_url  = (string) $preview_url;
	}

	/**
	 * Whether this request renders an unsaved template preview.
	 *
	 * @return bool
	 */
	public static function is_template_preview() {
		return self::$template_preview;
	}

	/**
	 * Signed URL of the current template preview page.
	 *
	 * @return string
	 */
	public static function template_preview_url() {
		return self::$template_preview_url;
	}

	/**
	 * Signed URL of another step in the current template preview.
	 *
	 * @param string $step_key Step key.
	 * @return string
	 */
	public static function template_preview_step_url( $step_key ) {
		if ( '' === (string) self::$template_preview_url ) {
			return '';
		}
		$url = remove_query_arg( 'template_step', (string) self::$template_preview_url );
		$step_key = sanitize_key( (string) $step_key );
		return '' !== $step_key ? add_query_arg( 'template_step', $step_key, $url ) : $url;
	}

	/**
	 * Force checkout conditionals on funnel checkout steps so gateways and
	 * WooCommerce scripts behave as on a native checkout page.
	 *
	 * @param bool $is Current value.
	 * @return bool
	 */
	public static function filter_is_checkout( $is ) {
		$step = self::step();
		if ( $step && 'checkout' === $step->type ) {
			return true;
		}
		if ( function_exists( 'WC' ) && WC()->session ) {
			$stored = (int) WC()->session->get( 'checkflow_step_id', 0 );
			if ( $stored && ( isset( $_GET['wc-ajax'] ) || wp_doing_ajax() ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$session_step = Checkflow_Repository::get_step( $stored );
				if ( $session_step && 'checkout' === $session_step->type ) {
					return true;
				}
			}
		}
		return $is;
	}

	/**
	 * Point WooCommerce checkout links at the funnel checkout step.
	 *
	 * @param string $url Checkout URL.
	 * @return string
	 */
	public static function filter_checkout_url( $url ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $url;
		}
		$funnel = self::funnel();
		$step   = $funnel ? $funnel->step_of_type( 'checkout' ) : null;
		if ( ! $step ) {
			return $url;
		}
		if ( ! $funnel->overrides( 'checkout' ) ) {
			return $url;
		}
		// The overriding funnel lives on the native checkout slug, so this is
		// the same URL WooCommerce already asked for.
		return $step->url();
	}
}
