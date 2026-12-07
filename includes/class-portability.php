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
		$email    = array(
			'name'        => 'email',
			'label'       => __( 'Email address', 'checkflow' ),
			'type'        => 'email',
			'required'    => 1,
			'placeholder' => 'you@example.com',
		);

		$templates = array(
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
			'lead-capture'   => array(
				'label'       => __( 'Lead-capture landing page', 'checkflow' ),
				'description' => __( 'A landing page with an email form, then a confirmation. No cart or checkout — for guides, waitlists and lead magnets.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Lead capture', 'checkflow' ),
					'slug'     => 'lead-capture',
					'settings' => array( 'progress' => 0, 'entry_step' => 'landing' ),
				),
				'steps'       => array(
					array(
						'key'      => 'landing',
						'type'     => 'landing',
						'title'    => __( 'Get the guide', 'checkflow' ),
						'settings' => array(
							'next_step'   => 'thankyou',
							'body'        => '<h2>Get the free guide</h2><p>Tell us where to send it and the download link will arrive by email.</p>',
							// Keep a copy outside the WooCommerce session: every lead is
							// emailed to the store admin so a cleared session or browser
							// does not lose it. A branch with no conditions always matches.
							'branches'    => array(
								array(
									'label'        => __( 'Email every new lead to the store admin', 'checkflow' ),
									'rules'        => array(),
									'notify_email' => (string) get_option( 'admin_email' ),
								),
							),
							'form_fields' => array(
								$email,
							),
							'button'      => array(
								'label'  => __( 'Send me the guide', 'checkflow' ),
								'method' => 'post',
							),
						),
					),
					array(
						'key'      => 'thankyou',
						'type'     => 'thankyou',
						'title'    => __( 'Thank you', 'checkflow' ),
						'settings' => array(
							'body' => '<h2>Check your inbox</h2><p>The guide is on its way. If it does not arrive, look in the spam or promotions folder.</p>',
						),
					),
				),
			),
			'webinar'        => array(
				'label'       => __( 'Webinar registration', 'checkflow' ),
				'description' => __( 'A registration form for a live session, with name and email, followed by a confirmation step.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Webinar registration', 'checkflow' ),
					'slug'     => 'webinar',
					'settings' => array( 'progress' => 0, 'entry_step' => 'landing' ),
				),
				'steps'       => array(
					array(
						'key'      => 'landing',
						'type'     => 'landing',
						'title'    => __( 'Save your seat', 'checkflow' ),
						'settings' => array(
							'next_step'   => 'thankyou',
							'body'        => '<h2>Save your seat</h2><p>Join the live session. We will email the joining link before it starts.</p>',
							'form_fields' => array(
								array(
									'name'        => 'name',
									'label'       => __( 'Your name', 'checkflow' ),
									'type'        => 'text',
									'required'    => 1,
									'placeholder' => '',
								),
								$email,
							),
							'button'      => array(
								'label'  => __( 'Register', 'checkflow' ),
								'method' => 'post',
							),
						),
					),
					array(
						'key'      => 'thankyou',
						'type'     => 'thankyou',
						'title'    => __( 'You are registered', 'checkflow' ),
						'settings' => array(
							'body' => '<h2>You are registered</h2><p>Watch your inbox for the joining link and a reminder on the day.</p>',
						),
					),
				),
			),
			'waitlist'       => array(
				'label'       => __( 'Waitlist with a survey', 'checkflow' ),
				'description' => __( 'Collect an email and one multiple-choice answer, then confirm. Handy for a launch waitlist that also tells you what people want.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Waitlist', 'checkflow' ),
					'slug'     => 'waitlist',
					'settings' => array( 'progress' => 0, 'entry_step' => 'landing' ),
				),
				'steps'       => array(
					array(
						'key'      => 'landing',
						'type'     => 'landing',
						'title'    => __( 'Join the waitlist', 'checkflow' ),
						'settings' => array(
							'next_step'   => 'thankyou',
							'body'        => '<h2>Join the waitlist</h2><p>Be first through the door when we open.</p>',
							'form_fields' => array(
								$email,
								array(
									'name'        => 'interest',
									'label'       => __( 'What are you interested in?', 'checkflow' ),
									'type'        => 'select',
									'required'    => 1,
									'options'     => __( 'Starter, Pro, Team', 'checkflow' ),
									'placeholder' => '',
								),
							),
							'button'      => array(
								'label'  => __( 'Join the waitlist', 'checkflow' ),
								'method' => 'post',
							),
						),
					),
					array(
						'key'      => 'thankyou',
						'type'     => 'thankyou',
						'title'    => __( 'You are on the list', 'checkflow' ),
						'settings' => array(
							'body' => '<h2>You are on the list</h2><p>We will email you the moment the doors open.</p>',
						),
					),
				),
			),
		);

		$templates = apply_filters( 'checkflow_funnel_templates', $templates );
		if ( ! is_array( $templates ) ) {
			$templates = array();
		}

		// A catalogue entry never replaces a bundled or filtered starter.
		return $templates + self::catalogue_templates();
	}

	/**
	 * Templates from the configured remote pack.
	 *
	 * The URL is merchant-owned, so it is read from settings. Only valid
	 * entries are cached, and a failed fetch is cached briefly so a broken
	 * URL does not slow every Funnels screen load.
	 *
	 * @return array[]
	 */
	public static function catalogue_templates() {
		$configured = checkflow_setting( 'template_catalogue_url', '' );
		$url        = is_string( $configured ) ? trim( $configured ) : '';
		if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
			return array();
		}
		$url = esc_url_raw( $url );
		if ( '' === $url ) {
			return array();
		}

		$key        = 'checkflow_catalogue_' . md5( $url );
		$status_key = 'checkflow_catalogue_status_' . md5( $url );
		$cached     = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$templates = self::fetch_catalogue( $url );
		if ( is_wp_error( $templates ) ) {
			$ttl = 15 * MINUTE_IN_SECONDS;
			set_transient( $key, array(), $ttl );
			set_transient(
				$status_key,
				array(
					'state' => 'error',
					'count' => 0,
					'error' => $templates->get_error_message(),
				),
				$ttl
			);
			return array();
		}

		$ttl = max( 60, (int) apply_filters( 'checkflow_catalogue_ttl', 12 * HOUR_IN_SECONDS ) );
		set_transient( $key, $templates, $ttl );
		set_transient(
			$status_key,
			array(
				'state' => 'loaded',
				'count' => count( $templates ),
				'error' => '',
			),
			$ttl
		);

		return $templates;
	}

	/**
	 * Last known state of the configured pack, without fetching it again.
	 *
	 * @return array{state:string,count:int,error:string}|null
	 */
	public static function catalogue_status() {
		$configured = checkflow_setting( 'template_catalogue_url', '' );
		$url        = is_string( $configured ) ? trim( $configured ) : '';
		if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
			return null;
		}
		$url = esc_url_raw( $url );
		if ( '' === $url ) {
			return null;
		}

		$status = get_transient( 'checkflow_catalogue_status_' . md5( $url ) );
		if ( is_array( $status ) && isset( $status['state'] ) && in_array( $status['state'], array( 'loaded', 'error' ), true ) ) {
			return array(
				'state' => $status['state'],
				'count' => isset( $status['count'] ) ? (int) $status['count'] : 0,
				'error' => isset( $status['error'] ) ? (string) $status['error'] : '',
			);
		}

		$cached = get_transient( 'checkflow_catalogue_' . md5( $url ) );
		if ( is_array( $cached ) ) {
			if ( $cached ) {
				return array(
					'state' => 'loaded',
					'count' => count( $cached ),
					'error' => '',
				);
			}
			return array(
				'state' => 'error',
				'count' => 0,
				'error' => __( 'The catalogue could not be loaded.', 'checkflow' ),
			);
		}

		return array(
			'state' => 'unknown',
			'count' => 0,
			'error' => '',
		);
	}

	/**
	 * Drop the cached pack and its last status for a URL.
	 *
	 * @param string|null $url URL; the configured one when null.
	 * @return void
	 */
	public static function flush_catalogue( $url = null ) {
		if ( null === $url ) {
			$url = checkflow_setting( 'template_catalogue_url', '' );
		}
		$url = is_string( $url ) ? trim( $url ) : '';
		if ( '' === $url ) {
			return;
		}
		$url = esc_url_raw( $url );
		if ( '' === $url ) {
			return;
		}
		delete_transient( 'checkflow_catalogue_' . md5( $url ) );
		delete_transient( 'checkflow_catalogue_status_' . md5( $url ) );
	}

	/**
	 * Fetch one remote pack.
	 *
	 * @param string $url Catalogue URL.
	 * @return array|WP_Error
	 */
	protected static function fetch_catalogue( $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 3,
				'headers'     => array( 'Accept' => 'application/json' ),
				'user-agent'  => 'Checkflow/' . CHECKFLOW_VERSION,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error(
				'checkflow_catalogue_http',
				sprintf(
					/* translators: %d HTTP status code */
					__( 'The template catalogue returned HTTP %d.', 'checkflow' ),
					$code
				)
			);
		}

		$body = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > 524288 ) {
			return new WP_Error( 'checkflow_catalogue_size', __( 'The template catalogue is too large.', 'checkflow' ) );
		}

		$pack = json_decode( $body, true, 512 );
		if ( ! is_array( $pack ) ) {
			return new WP_Error( 'checkflow_catalogue_json', __( 'The template catalogue is not valid JSON.', 'checkflow' ) );
		}

		return self::parse_catalogue( $pack );
	}

	/**
	 * Validate a decoded pack and keep its usable templates.
	 *
	 * @param array $pack Decoded pack.
	 * @return array|WP_Error
	 */
	protected static function parse_catalogue( $pack ) {
		if ( ! isset( $pack['format'] ) || 1 !== (int) $pack['format'] || empty( $pack['templates'] ) || ! is_array( $pack['templates'] ) ) {
			return new WP_Error( 'checkflow_catalogue_shape', __( 'That URL is not a version 1 Checkflow template pack.', 'checkflow' ) );
		}

		$templates = array();
		$count     = 0;
		foreach ( $pack['templates'] as $id => $template ) {
			if ( ++$count > 100 ) {
				break;
			}
			$id = (string) $id;
			if ( '' === $id || $id !== sanitize_key( $id ) || strlen( $id ) > 64 || ! self::is_valid_template( $template ) ) {
				continue;
			}
			$template['label']       = sanitize_text_field( $template['label'] );
			$template['description'] = sanitize_text_field( $template['description'] );
			if ( '' === $template['label'] || '' === $template['description'] ) {
				continue;
			}
			$template['source']      = 'catalogue';
			$templates[ $id ]        = $template;
		}

		if ( ! $templates ) {
			return new WP_Error( 'checkflow_catalogue_empty', __( 'The template catalogue has no valid templates.', 'checkflow' ) );
		}

		return $templates;
	}

	/**
	 * Whether a template can be shown in the gallery and imported.
	 *
	 * @param mixed $template Template definition.
	 * @return bool
	 */
	protected static function is_valid_template( $template ) {
		if (
			! is_array( $template )
			|| ! isset( $template['label'], $template['description'], $template['funnel'], $template['steps'] )
			|| ! is_string( $template['label'] )
			|| '' === trim( $template['label'] )
			|| ! is_string( $template['description'] )
			|| '' === trim( $template['description'] )
			|| ! is_array( $template['funnel'] )
			|| ! $template['funnel']
			|| ! is_array( $template['steps'] )
			|| ! $template['steps']
		) {
			return false;
		}

		$keys = array();
		foreach ( $template['steps'] as $step ) {
			if ( ! is_array( $step ) || empty( $step['key'] ) || empty( $step['type'] ) || ! is_string( $step['key'] ) || ! is_string( $step['type'] ) ) {
				return false;
			}
			$key = sanitize_key( $step['key'] );
			if ( '' === $key || $key !== $step['key'] || isset( $keys[ $key ] ) ) {
				return false;
			}
			$keys[ $key ] = true;
		}

		return true;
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
		if ( ! is_array( $template ) || empty( $template['funnel'] ) || ! is_array( $template['funnel'] ) || empty( $template['steps'] ) || ! is_array( $template['steps'] ) ) {
			return new WP_Error( 'checkflow_template', __( 'That template is not complete.', 'checkflow' ) );
		}
		$steps = array();
		foreach ( $template['steps'] as $step ) {
			if ( ! is_array( $step ) ) {
				return new WP_Error( 'checkflow_template', __( 'That template is not complete.', 'checkflow' ) );
			}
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
