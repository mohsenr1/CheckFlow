<?php
/**
 * Shortcodes for page builders.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers [checkflow_*] shortcodes so any builder can place funnel parts.
 */
class Checkflow_Shortcodes {

	/**
	 * Register shortcodes.
	 *
	 * @return void
	 */
	public static function boot() {
		add_shortcode( 'checkflow_step', array( __CLASS__, 'step' ) );
		add_shortcode( 'checkflow_progress', array( __CLASS__, 'progress' ) );
		add_shortcode( 'checkflow_login', array( __CLASS__, 'login' ) );
		add_shortcode( 'checkflow_offers', array( __CLASS__, 'offers' ) );
		add_shortcode( 'checkflow_continue', array( __CLASS__, 'continue_button' ) );
		add_shortcode( 'checkflow_link', array( __CLASS__, 'link' ) );
		add_shortcode( 'checkflow_form', array( __CLASS__, 'form' ) );
		add_shortcode( 'checkflow_button', array( __CLASS__, 'button' ) );
	}

	/**
	 * Resolve funnel/step from shortcode attributes or the request.
	 *
	 * @param array $atts Attributes.
	 * @return array [funnel, step]
	 */
	public static function resolve( $atts ) {
		$atts   = shortcode_atts(
			array(
				'funnel' => '',
				'step'   => '',
			),
			$atts,
			'checkflow'
		);
		$funnel = $atts['funnel'] ? Checkflow_Repository::get_by_slug( sanitize_title( $atts['funnel'] ) ) : Checkflow_Resolver::funnel();
		$step   = null;
		if ( $funnel ) {
			$step = $atts['step'] ? $funnel->step( sanitize_key( $atts['step'] ) ) : null;
			if ( ! $step ) {
				$step = Checkflow_Resolver::step();
			}
			if ( ! $step ) {
				$step = $funnel->entry_step();
			}
		}
		return array( $funnel, $step );
	}

	/**
	 * [checkflow_step]
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function step( $atts ) {
		list( $funnel, $step ) = self::resolve( $atts );
		if ( ! $funnel || ! $step ) {
			return '';
		}
		return Checkflow_Steps::render( $funnel, $step );
	}

	/**
	 * [checkflow_progress]
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function progress( $atts ) {
		list( $funnel, $step ) = self::resolve( $atts );
		if ( ! $funnel || ! $step ) {
			return '';
		}
		return Checkflow_Steps::progress( $funnel, $step );
	}

	/**
	 * [checkflow_login]
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function login( $atts ) {
		list( $funnel, $step ) = self::resolve( $atts );
		if ( ! $funnel ) {
			return '';
		}
		if ( ! $step ) {
			$step = $funnel->entry_step();
		}
		if ( Checkflow_Auth::satisfied( $funnel ) ) {
			return '';
		}
		return Checkflow_Steps::auth_screen( $funnel, $step );
	}

	/**
	 * [checkflow_offers]
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function offers( $atts ) {
		list( $funnel, $step ) = self::resolve( $atts );
		if ( ! $step ) {
			return '';
		}
		if ( $funnel && Checkflow_Auth::step_blocked( $funnel, $step ) ) {
			return '';
		}
		$order = Checkflow_Steps::order_for_step( $step );
		return Checkflow_Offers::render( $step, $order );
	}

	/**
	 * [checkflow_continue label="Continue"]
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function continue_button( $atts ) {
		list( $funnel, $step ) = self::resolve( $atts );
		if ( ! $funnel || ! $step ) {
			return '';
		}
		if ( Checkflow_Auth::step_blocked( $funnel, $step ) ) {
			return '';
		}
		$atts = shortcode_atts(
			array(
				'label' => __( 'Continue', 'checkflow' ),
				'class' => '',
			),
			$atts,
			'checkflow_continue'
		);
		$next = $funnel->next_step( $step );
		if ( ! $next ) {
			return '';
		}
		return '<a class="checkflow-btn checkflow-btn--primary ' . esc_attr( $atts['class'] ) . '" href="' . esc_url( $next->url() ) . '"><span class="dashicons dashicons-arrow-right-alt" aria-hidden="true"></span> ' . esc_html( $atts['label'] ) . '</a>';
	}

	/**
	 * [checkflow_form] — the fields configured on the current step.
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function form( $atts ) {
		$atts = shortcode_atts(
			array(
				'funnel' => '',
				'step'   => '',
				'label'  => '',
			),
			$atts,
			'checkflow_form'
		);
		list( $funnel, $step ) = self::resolve( $atts );
		if ( ! $step ) {
			return '';
		}
		if ( $funnel && Checkflow_Auth::step_blocked( $funnel, $step ) ) {
			return '';
		}
		return Checkflow_Forms::render( $step, array( 'label' => $atts['label'] ) );
	}

	/**
	 * [checkflow_button label="Get started" step="next"]
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function button( $atts ) {
		$atts = shortcode_atts(
			array(
				'funnel' => '',
				'step'   => '',
				'label'  => '',
				'class'  => '',
			),
			$atts,
			'checkflow_button'
		);
		list( $funnel, $current ) = self::resolve( $atts );
		if ( ! $funnel ) {
			return '';
		}
		$target = $atts['step'] ? $funnel->step( sanitize_key( $atts['step'] ) ) : $current;
		if ( ! $target ) {
			return '';
		}
		if ( Checkflow_Auth::step_blocked( $funnel, $current ? $current : $target ) ) {
			return '';
		}
		$html = Checkflow_Forms::button( $target, $atts['label'], $atts['step'] ? $target->url() : '', $atts['step'] ? $current : null );
		if ( '' === $html ) {
			return '';
		}
		if ( '' !== $atts['class'] ) {
			$html = str_replace( 'class="checkflow-btn', 'class="' . esc_attr( $atts['class'] ) . ' checkflow-btn', $html );
		}
		return '<span class="checkflow-actions">' . $html . '</span>';
	}

	/**
	 * [checkflow_link step="checkout" label="Checkout"]
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function link( $atts ) {
		list( $funnel, $step ) = self::resolve( $atts );
		if ( ! $funnel ) {
			return '';
		}
		$atts  = shortcode_atts(
			array(
				'step'  => '',
				'label' => '',
				'class' => '',
			),
			$atts,
			'checkflow_link'
		);
		$target = $atts['step'] ? $funnel->step( sanitize_key( $atts['step'] ) ) : $step;
		if ( ! $target ) {
			return '';
		}
		if ( Checkflow_Auth::step_blocked( $funnel, $step ? $step : $target ) ) {
			return '';
		}
		$label = $atts['label'] ? $atts['label'] : $target->title;
		return '<a class="checkflow-link ' . esc_attr( $atts['class'] ) . '" href="' . esc_url( $target->url() ) . '">' . esc_html( $label ) . '</a>';
	}
}
