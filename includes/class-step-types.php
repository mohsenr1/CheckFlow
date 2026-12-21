<?php
/**
 * Step types and the public API add-ons use to add one.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registry of step types.
 *
 * The built-in types are the ones the journey itself renders. An add-on can
 * add a type of its own with checkflow_register_step_type() (or the
 * `checkflow_step_types` filter) and render its content with the `render`
 * callback; Checkflow keeps owning routing, conditions, A/B testing and
 * analytics for it, exactly as it does for a landing step.
 */
class Checkflow_Step_Types {

	/** @var array<string,array> Types an add-on registered. */
	protected static $registered = array();

	/**
	 * Built-in types that lead with a WooCommerce component (cart, checkout
	 * form, thank-you details, offers, login wall), so `hide_default` can
	 * hide it. An add-on type renders its own content and is never one of
	 * these.
	 *
	 * @var string[]
	 */
	const COMMERCE_TYPES = array( 'cart', 'checkout', 'thankyou', 'offer', 'login' );

	/**
	 * Types that ship with Checkflow.
	 *
	 * @return array<string,string> Labels keyed by type.
	 */
	public static function built_in() {
		return array(
			'cart'     => __( 'Cart', 'checkflow' ),
			'checkout' => __( 'Checkout', 'checkflow' ),
			'thankyou' => __( 'Thank you', 'checkflow' ),
			'offer'    => __( 'Offer (upsell / downsell)', 'checkflow' ),
			'login'    => __( 'Login / verification', 'checkflow' ),
			'custom'   => __( 'Custom page', 'checkflow' ),
			'landing'  => __( 'Landing / form page', 'checkflow' ),
		);
	}

	/**
	 * Register a step type.
	 *
	 * @param string $key  Type key (a-z, 0-9, `_`, `-`).
	 * @param array  $args label, render.
	 * @return bool False for an empty key, a built-in type or a duplicate key.
	 */
	public static function register( $key, $args = array() ) {
		$key      = self::clean_key( $key );
		$built_in = self::built_in();
		if ( '' === $key || isset( $built_in[ $key ] ) || isset( self::$registered[ $key ] ) ) {
			return false;
		}
		self::$registered[ $key ] = self::normalize( $key, $args );
		return true;
	}

	/**
	 * Clean a type key without warning on a non-scalar value.
	 *
	 * @param mixed $key Raw key.
	 * @return string
	 */
	protected static function clean_key( $key ) {
		return is_scalar( $key ) ? sanitize_key( (string) $key ) : '';
	}

	/**
	 * Every type: built-in, registered, then whatever the filter adds.
	 *
	 * Recomputed per call rather than memoized, so an add-on that registers
	 * a type late is still picked up by the editor and at render time.
	 *
	 * @return array<string,array> `label` and `render` keyed by type.
	 */
	public static function all() {
		$types = array();
		foreach ( self::built_in() as $key => $label ) {
			$types[ $key ] = array( 'label' => $label, 'render' => null );
		}
		foreach ( self::$registered as $key => $args ) {
			$types[ $key ] = $args;
		}

		/**
		 * Register step types.
		 *
		 * Each entry accepts the same arguments as
		 * checkflow_register_step_type(): `label` and `render`.
		 *
		 * @param array<string,array> $types Types keyed by type key.
		 */
		$filtered = apply_filters( 'checkflow_step_types', $types );
		if ( is_array( $filtered ) ) {
			$types = $filtered;
		}

		$clean = array();
		foreach ( $types as $key => $args ) {
			$key = self::clean_key( $key );
			if ( '' === $key ) {
				continue;
			}
			$clean[ $key ] = self::normalize( $key, $args );
		}
		return $clean;
	}

	/**
	 * Normalize type arguments.
	 *
	 * @param string $key  Type key.
	 * @param mixed  $args Arguments.
	 * @return array
	 */
	protected static function normalize( $key, $args ) {
		$args  = is_array( $args ) ? $args : array();
		$label = isset( $args['label'] ) && is_scalar( $args['label'] ) ? trim( wp_strip_all_tags( (string) $args['label'] ) ) : '';
		return array(
			'label'  => '' !== $label ? $label : $key,
			'render' => isset( $args['render'] ) && is_callable( $args['render'] ) ? $args['render'] : null,
		);
	}

	/**
	 * Labels keyed by type, for editor pickers.
	 *
	 * @return array<string,string>
	 */
	public static function labels() {
		$labels = array();
		foreach ( self::all() as $key => $args ) {
			$labels[ $key ] = $args['label'];
		}
		return $labels;
	}

	/**
	 * Whether a type is known.
	 *
	 * @param string $key Type key.
	 * @return bool
	 */
	public static function exists( $key ) {
		$types = self::all();
		return isset( $types[ self::clean_key( $key ) ] );
	}

	/**
	 * Whether the step leads with a WooCommerce component.
	 *
	 * @param string $key Type key.
	 * @return bool
	 */
	public static function uses_commerce( $key ) {
		return in_array( self::clean_key( $key ), self::COMMERCE_TYPES, true );
	}

	/**
	 * Render callback of a registered type.
	 *
	 * @param string $key Type key.
	 * @return callable|null
	 */
	public static function renderer( $key ) {
		$key   = self::clean_key( $key );
		$types = self::all();
		return isset( $types[ $key ]['render'] ) ? $types[ $key ]['render'] : null;
	}
}
