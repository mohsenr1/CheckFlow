<?php
/**
 * Funnel export, import and starter templates.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Moves a funnel between stores as one JSON document.
 *
 * The document is intentionally the same shape the repository writes, so an
 * export is a faithful copy: step keys, settings, variants and the flow
 * layout all survive a round trip. Ids do not — importing always creates a new
 * funnel so it can never overwrite the store it is imported into.
 */
class Checkflow_Portability {

	const FORMAT = 2;

	/**
	 * Build the export document for a funnel.
	 *
	 * @param int $id Funnel id.
	 * @return array|null
	 */
	public static function export_funnel( $id ) {
		$funnel = Checkflow_Repository::get( $id );
		if ( ! $funnel ) {
			return null;
		}

		$steps = array();
		foreach ( array_values( $funnel->steps ) as $step ) {
			$variants = array();
			foreach ( (array) $step->variants as $variant ) {
				$variants[] = array(
					'label'    => $variant->label,
					'weight'   => (int) $variant->weight,
					'settings' => $variant->settings,
				);
			}
			$steps[] = array(
				'key'      => $step->key,
				'type'     => $step->type,
				'title'    => $step->title,
				'page_id'  => (int) $step->page_id,
				'settings' => $step->settings,
				'variants' => $variants,
			);
		}

		return array(
			'format'      => self::FORMAT,
			'plugin'      => 'checkflow',
			'version'     => CHECKFLOW_VERSION,
			'exported_at' => gmdate( 'c' ),
			// Segments are store-wide, and this funnel's rules may name any
			// of them, so the export carries the ones that exist here.
			'segments'    => Checkflow_Segments::all(),
			'funnel'      => array(
				'name'     => $funnel->name,
				'slug'     => $funnel->slug,
				'status'   => $funnel->status,
				'priority' => (int) $funnel->priority,
				'settings' => $funnel->settings,
			),
			'steps'       => $steps,
		);
	}

	/**
	 * Import an export document as a new funnel.
	 *
	 * @param string|array $document JSON string or decoded document.
	 * @return int|WP_Error New funnel id.
	 */
	public static function import_funnel( $document ) {
		if ( is_string( $document ) ) {
			$document = json_decode( $document, true );
		}
		if ( ! is_array( $document ) ) {
			return new WP_Error( 'checkflow_import_json', __( 'That file is not valid JSON.', 'checkflow' ) );
		}
		if ( empty( $document['funnel'] ) || ! is_array( $document['funnel'] ) ) {
			return new WP_Error( 'checkflow_import_shape', __( 'That file does not look like a Checkflow funnel export.', 'checkflow' ) );
		}
		if ( isset( $document['format'] ) && (int) $document['format'] > self::FORMAT ) {
			return new WP_Error( 'checkflow_import_format', __( 'That export was made by a newer version of Checkflow.', 'checkflow' ) );
		}

		$source  = $document['funnel'];
		$name    = isset( $source['name'] ) && '' !== trim( (string) $source['name'] ) ? sanitize_text_field( $source['name'] ) : __( 'Imported funnel', 'checkflow' );
		$slug    = isset( $source['slug'] ) ? sanitize_title( $source['slug'] ) : sanitize_title( $name );
		$settings = self::sanitize_settings( isset( $source['settings'] ) ? $source['settings'] : array() );

		// Audience segments are store-wide. Import what the document carries
		// (or the legacy copy inside the funnel settings) and repoint the
		// imported rules when an id had to change, so the imported funnel
		// cannot silently change meaning.
		$segments = isset( $document['segments'] ) && is_array( $document['segments'] ) ? $document['segments'] : array();
		if ( ! $segments && isset( $source['settings']['segments'] ) && is_array( $source['settings']['segments'] ) ) {
			$segments = $source['settings']['segments'];
		}
		unset( $settings['segments'] );
		$segment_map = $segments ? Checkflow_Segments::merge( $segments ) : array();
		if ( $segment_map ) {
			Checkflow_Segments::repoint( $settings, $segment_map );
		}

		// Importing never takes the checkout override: that is a deliberate,
		// store-specific decision and two funnels cannot both hold it.
		$settings['override_checkout'] = 0;
		if ( empty( $settings['entry_step'] ) ) {
			$settings['entry_step'] = 'cart';
		}

		$funnel_id = Checkflow_Repository::save(
			array(
				'name'     => $name,
				'slug'     => $slug,
				'status'   => 'draft',
				'priority' => isset( $source['priority'] ) ? (int) $source['priority'] : 10,
				'settings' => $settings,
			)
		);
		if ( ! $funnel_id ) {
			return new WP_Error( 'checkflow_import_save', __( 'The funnel could not be created.', 'checkflow' ) );
		}

		$steps = array();
		foreach ( (array) ( isset( $document['steps'] ) ? $document['steps'] : array() ) as $index => $step ) {
			$type  = isset( $step['type'] ) ? sanitize_key( $step['type'] ) : 'custom';
			$key   = isset( $step['key'] ) ? sanitize_key( $step['key'] ) : 'step-' . ( $index + 1 );
			$page  = isset( $step['page_id'] ) ? (int) $step['page_id'] : 0;
			$variants = array();
			foreach ( (array) ( isset( $step['variants'] ) ? $step['variants'] : array() ) as $variant ) {
				$variant_settings = self::sanitize_settings( isset( $variant['settings'] ) ? $variant['settings'] : array() );
				if ( $segment_map ) {
					Checkflow_Segments::repoint( $variant_settings, $segment_map );
				}
				$variants[] = array(
					'label'    => isset( $variant['label'] ) ? sanitize_text_field( $variant['label'] ) : '',
					'weight'   => isset( $variant['weight'] ) ? (int) $variant['weight'] : 100,
					'settings' => $variant_settings,
				);
			}
			$step_settings = self::sanitize_settings( isset( $step['settings'] ) ? $step['settings'] : array() );
			if ( $segment_map ) {
				Checkflow_Segments::repoint( $step_settings, $segment_map );
			}
			$steps[] = array(
				'key'      => $key,
				'type'     => Checkflow_Step_Types::exists( $type ) ? $type : 'custom',
				'title'    => isset( $step['title'] ) ? sanitize_text_field( $step['title'] ) : '',
				// Keep the page only when it exists in this store.
				'page_id'  => $page && get_post( $page ) ? $page : 0,
				'settings' => $step_settings,
				'variants' => $variants ? $variants : array( array( 'label' => __( 'Control', 'checkflow' ), 'weight' => 100, 'settings' => array() ) ),
			);
		}

		if ( $steps ) {
			Checkflow_Repository::save_steps( $funnel_id, $steps );
		}

		return $funnel_id;
	}

	/**
	 * Sanitize a settings tree coming from a file.
	 *
	 * Values are later escaped at every output, so this only removes the things
	 * that could execute: CSS is stripped of the dangerous features, custom JS
	 * requires the capability that owns it, and nothing else is trusted to be
	 * shaped like the editor would produce.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	protected static function sanitize_settings( $value ) {
		if ( is_array( $value ) ) {
			$clean = array();
			foreach ( $value as $key => $item ) {
				$key = is_string( $key ) ? preg_replace( '/[^A-Za-z0-9_\-]/', '', $key ) : (int) $key;
				if ( 'custom_js' === $key ) {
					$clean[ $key ] = current_user_can( 'unfiltered_html' ) ? (string) $item : '';
					continue;
				}
				if ( 'custom_css' === $key ) {
					$clean[ $key ] = checkflow_sanitize_css( (string) $item );
					continue;
				}
				if ( 'page_id' === $key || 'product_id' === $key || 'quantity' === $key || 'weight' === $key ) {
					$clean[ $key ] = (int) $item;
					continue;
				}
				$clean[ $key ] = self::sanitize_settings( $item );
			}
			return $clean;
		}
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return wp_kses_post( $value );
		}
		return '';
	}

	/**
	 * Starter funnels offered in the admin.
	 *
	 * @return array[]
	 */
	public static function templates() {
		$cart = array(
			'key'      => 'cart',
			'type'     => 'cart',
			'title'    => __( 'Your cart', 'checkflow' ),
			'settings' => array( 'next_step' => 'checkout' ),
		);
		$checkout = array(
			'key'      => 'checkout',
			'type'     => 'checkout',
			'title'    => __( 'Checkout', 'checkflow' ),
			'settings' => array( 'next_step' => 'thankyou' ),
		);
		$thankyou = array(
			'key'      => 'thankyou',
			'type'     => 'thankyou',
			'title'    => __( 'Thank you', 'checkflow' ),
			'settings' => array(),
		);
		$control  = array( array( 'label' => __( 'Control', 'checkflow' ), 'weight' => 100, 'settings' => array() ) );

		return array(
			'single-product' => array(
				'label'       => __( 'Single-product checkout', 'checkflow' ),
				'description' => __( 'Cart → checkout → thank you with the progress bar, ready for a one-product store.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Single-product checkout', 'checkflow' ),
					'slug'     => 'single-product',
					'settings' => array( 'progress' => 1, 'entry_step' => 'cart' ),
				),
				'steps'       => array( $cart, $checkout, $thankyou ),
			),
			'phone-gate'     => array(
				'label'       => __( 'Phone-gated checkout', 'checkflow' ),
				'description' => __( 'Login required before checkout, phone OTP sign-in, email field hidden — the cash-on-delivery pattern.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Phone-gated checkout', 'checkflow' ),
					'slug'     => 'phone-gate',
					'settings' => array(
						'progress'    => 1,
						'entry_step'  => 'cart',
						'auth'        => array(
							'mode'                   => 'required',
							'providers'              => array( 'phone_otp' ),
							'require_verified_phone' => 1,
							'email_policy'           => 'discouraged',
						),
					),
				),
				'steps'       => array( $cart, $checkout, $thankyou ),
			),
			'upsell'         => array(
				'label'       => __( 'Checkout with post-purchase upsell', 'checkflow' ),
				'description' => __( 'Cart → checkout → offer → thank you, with the offer step placed after the order exists.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Checkout with upsell', 'checkflow' ),
					'slug'     => 'checkout-upsell',
					'settings' => array( 'progress' => 1, 'entry_step' => 'cart' ),
				),
				'steps'       => array(
					$cart,
					array(
						'key'      => 'checkout',
						'type'     => 'checkout',
						'title'    => __( 'Checkout', 'checkflow' ),
						'settings' => array( 'next_step' => 'offer' ),
					),
					array(
						'key'      => 'offer',
						'type'     => 'offer',
						'title'    => __( 'One more thing', 'checkflow' ),
						'settings' => array(
							'next_step'     => 'thankyou',
							'offer_title'   => __( 'Add this at half price', 'checkflow' ),
							'accept_step'   => 'thankyou',
							'decline_step'  => 'thankyou',
						),
					),
					$thankyou,
				),
			),
		);
	}

	/**
	 * Create a funnel from a starter template.
	 *
	 * @param string $id Template id.
	 * @return int|WP_Error
	 */
	public static function create_from_template( $id ) {
		$templates = self::templates();
		if ( ! isset( $templates[ $id ] ) ) {
			return new WP_Error( 'checkflow_template', __( 'Unknown starter funnel.', 'checkflow' ) );
		}
		$template = $templates[ $id ];
		$steps    = array();
		foreach ( $template['steps'] as $step ) {
			$step['page_id']  = 0;
			$step['variants'] = array( array( 'label' => __( 'Control', 'checkflow' ), 'weight' => 100, 'settings' => array() ) );
			$steps[]          = $step;
		}
		return self::import_funnel(
			array(
				'format' => self::FORMAT,
				'funnel' => $template['funnel'],
				'steps'  => $steps,
			)
		);
	}
}
