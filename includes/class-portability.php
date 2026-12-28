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

		// Importing never takes the cart or checkout override: that is a
		// deliberate, store-specific decision and two funnels cannot both hold it.
		$settings['override_checkout'] = 0;
		$settings['override_cart']     = 0;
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
				// A variant page is kept only when it exists in this store;
				// otherwise the variant falls back to the step page.
				if ( isset( $variant_settings['page_id'] ) ) {
					$variant_page = (int) $variant_settings['page_id'];
					if ( $variant_page > 0 && get_post( $variant_page ) ) {
						$variant_settings['page_id'] = $variant_page;
					} else {
						unset( $variant_settings['page_id'] );
					}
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
			return checkflow_kses_blocks( $value );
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
				'category'    => 'checkout',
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
				'category'    => 'checkout',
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
				'category'    => 'checkout',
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
				'category'    => 'lead-capture',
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
				'category'    => 'lead-capture',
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
				'category'    => 'lead-capture',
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

		$templates = array_merge( $templates, self::designer_templates() );

		$bundled = $templates;
		$templates = apply_filters( 'checkflow_funnel_templates', $templates );
		if ( ! is_array( $templates ) ) {
			$templates = array();
		}
		$filtered = array();
		foreach ( $templates as $id => $template ) {
			if ( ! is_array( $template ) ) {
				continue;
			}
			if ( isset( $bundled[ $id ] ) ) {
				$template['source'] = 'bundled';
			} elseif ( ! isset( $template['source'] ) || ! in_array( $template['source'], array( 'bundled', 'pack', 'catalogue' ), true ) ) {
				$template['source'] = 'pack';
			}
			$filtered[ $id ] = $template;
		}

		// A catalogue entry never replaces a bundled or filtered starter.
		return $filtered + self::catalogue_templates();
	}

	/**
	 * Designer starters built with core block markup and step CSS.
	 *
	 * Each template carries a full landing design: hero header, value points,
	 * call to action, styled form and a matching confirmation step. The block
	 * markup renders through do_blocks(), and the step CSS supplies the palette
	 * and layout, so every page builder and theme gets the same result after
	 * import.
	 *
	 * @return array[]
	 */
	protected static function designer_templates() {
		$builders = array_keys( self::builders() );
		$email = array(
			'name'        => 'email',
			'label'       => __( 'Email address', 'checkflow' ),
			'type'        => 'email',
			'required'    => 1,
			'placeholder' => 'you@example.com',
		);
		$notify = array(
			array(
				'label'        => __( 'Email every new lead to the store admin', 'checkflow' ),
				'rules'        => array(),
				'notify_email' => (string) get_option( 'admin_email' ),
			),
		);

		$aurora_landing = __(
			'<!-- wp:group {"className":"cf-aurora cf-aurora--hero"} -->
<div class="wp-block-group cf-aurora cf-aurora--hero">
<!-- wp:paragraph {"className":"cf-aurora__eyebrow"} -->
<p class="cf-aurora__eyebrow">FREE PLAYBOOK · 12 PAGES</p>
<!-- /wp:paragraph -->
<!-- wp:heading {"level":1,"className":"cf-aurora__title"} -->
<h1 class="wp-block-heading cf-aurora__title">Turn first-time buyers into loyal fans</h1>
<!-- /wp:heading -->
<!-- wp:paragraph {"className":"cf-aurora__lead"} -->
<p class="cf-aurora__lead">A practical playbook for running checkout journeys that feel effortless, convert better and bring people back.</p>
<!-- /wp:paragraph -->
<!-- wp:buttons {"className":"cf-aurora__cta"} -->
<div class="wp-block-buttons cf-aurora__cta"><!-- wp:button {"className":"cf-aurora__button"} -->
<div class="wp-block-button cf-aurora__button"><a class="wp-block-button__link wp-element-button" href="#checkflow-form">Get the playbook free</a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons -->
<!-- wp:paragraph {"className":"cf-aurora__micro"} -->
<p class="cf-aurora__micro">No spam. Unsubscribe in one click.</p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
<!-- wp:group {"className":"cf-aurora cf-aurora--proof"} -->
<div class="wp-block-group cf-aurora cf-aurora--proof">
<!-- wp:paragraph -->
<p>4.9/5 from 2,400+ stores</p>
<!-- /wp:paragraph -->
<!-- wp:paragraph -->
<p>12 ready-to-run templates</p>
<!-- /wp:paragraph -->
<!-- wp:paragraph -->
<p>Instant email delivery</p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
<!-- wp:heading {"level":2,"className":"cf-aurora__formtitle"} -->
<h2 class="wp-block-heading cf-aurora__formtitle">Where should we send your copy?</h2>
<!-- /wp:heading -->',
			'checkflow'
		);
		$aurora_thanks  = __(
			'<!-- wp:group {"className":"cf-aurora cf-aurora--thanks"} -->
<div class="wp-block-group cf-aurora cf-aurora--thanks">
<!-- wp:paragraph {"className":"cf-aurora__eyebrow"} -->
<p class="cf-aurora__eyebrow">PLAYBOOK ON THE WAY</p>
<!-- /wp:paragraph -->
<!-- wp:heading {"level":1,"className":"cf-aurora__title"} -->
<h1 class="wp-block-heading cf-aurora__title">Check your inbox</h1>
<!-- /wp:heading -->
<!-- wp:paragraph {"className":"cf-aurora__lead"} -->
<p class="cf-aurora__lead">Your playbook is on its way. If you do not see it in a minute, look in the spam or promotions folder.</p>
<!-- /wp:paragraph -->
<!-- wp:paragraph {"className":"cf-aurora__micro"} -->
<p class="cf-aurora__micro">Next: open the checklist on page 4 and pick one journey to improve this week.</p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->',
			'checkflow'
		);

		$atelier_landing = __(
			'<!-- wp:group {"className":"cf-atelier cf-atelier--hero"} -->
<div class="wp-block-group cf-atelier cf-atelier--hero">
<!-- wp:paragraph {"className":"cf-atelier__eyebrow"} -->
<p class="cf-atelier__eyebrow">PRIVATE SESSIONS · LIMITED SLOTS</p>
<!-- /wp:paragraph -->
<!-- wp:heading {"level":1,"className":"cf-atelier__title"} -->
<h1 class="wp-block-heading cf-atelier__title">A style session that feels like you</h1>
<!-- /wp:heading -->
<!-- wp:paragraph {"className":"cf-atelier__lead"} -->
<p class="cf-atelier__lead">Work one to one with a stylist to build outfits you love, from the pieces already in your wardrobe to the few that complete it.</p>
<!-- /wp:paragraph -->
<!-- wp:list {"className":"cf-atelier__list"} -->
<ul class="wp-block-list cf-atelier__list"><!-- wp:list-item -->
<li>A wardrobe plan built around your week</li>
<!-- /wp:list-item -->
<!-- wp:list-item -->
<li>Honest advice on fit, colour and fabric</li>
<!-- /wp:list-item -->
<!-- wp:list-item -->
<li>A session by video or in the studio, your choice</li>
<!-- /wp:list-item --></ul>
<!-- /wp:list -->
<!-- wp:buttons {"className":"cf-atelier__cta"} -->
<div class="wp-block-buttons cf-atelier__cta"><!-- wp:button {"className":"cf-atelier__button"} -->
<div class="wp-block-button cf-atelier__button"><a class="wp-block-button__link wp-element-button" href="#checkflow-form">Request my session</a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons -->
</div>
<!-- /wp:group -->
<!-- wp:group {"className":"cf-atelier cf-atelier--form"} -->
<div class="wp-block-group cf-atelier cf-atelier--form">
<!-- wp:heading {"level":2,"className":"cf-atelier__formtitle"} -->
<h2 class="wp-block-heading cf-atelier__formtitle">Tell us what you need</h2>
<!-- /wp:heading -->
<!-- wp:paragraph {"className":"cf-atelier__note"} -->
<p class="cf-atelier__note">We reply within one working day with available times and a clear price.</p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->',
			'checkflow'
		);
		$atelier_thanks  = __(
			'<!-- wp:group {"className":"cf-atelier cf-atelier--thanks"} -->
<div class="wp-block-group cf-atelier cf-atelier--thanks">
<!-- wp:paragraph {"className":"cf-atelier__eyebrow"} -->
<p class="cf-atelier__eyebrow">REQUEST RECEIVED</p>
<!-- /wp:paragraph -->
<!-- wp:heading {"level":1,"className":"cf-atelier__title"} -->
<h1 class="wp-block-heading cf-atelier__title">Thank you. Your request is in.</h1>
<!-- /wp:heading -->
<!-- wp:paragraph {"className":"cf-atelier__lead"} -->
<p class="cf-atelier__lead">We will email you within one working day with a few times that fit your request. Reply to that email if anything changes.</p>
<!-- /wp:paragraph -->
<!-- wp:paragraph {"className":"cf-atelier__note"} -->
<p class="cf-atelier__note">While you wait, make a list of three outfits you reach for most. It helps us plan the session.</p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->',
			'checkflow'
		);

		$summit_landing = __(
			'<!-- wp:group {"className":"cf-summit cf-summit--hero"} -->
<div class="wp-block-group cf-summit cf-summit--hero">
<!-- wp:paragraph {"className":"cf-summit__eyebrow"} -->
<p class="cf-summit__eyebrow">EARLY ACCESS · SPRING 2027</p>
<!-- /wp:paragraph -->
<!-- wp:heading {"level":1,"className":"cf-summit__title"} -->
<h1 class="wp-block-heading cf-summit__title">The checkout summit is almost open</h1>
<!-- /wp:heading -->
<!-- wp:paragraph {"className":"cf-summit__lead"} -->
<p class="cf-summit__lead">Join the waitlist for early access, launch pricing and a seat at the first live teardown of real store checkouts.</p>
<!-- /wp:paragraph -->
<!-- wp:buttons {"className":"cf-summit__cta"} -->
<div class="wp-block-buttons cf-summit__cta"><!-- wp:button {"className":"cf-summit__button"} -->
<div class="wp-block-button cf-summit__button"><a class="wp-block-button__link wp-element-button" href="#checkflow-form">Reserve my spot</a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons -->
</div>
<!-- /wp:group -->
<!-- wp:group {"className":"cf-summit cf-summit--stats"} -->
<div class="wp-block-group cf-summit cf-summit--stats">
<!-- wp:paragraph -->
<p><strong>01</strong> Live teardowns</p>
<!-- /wp:paragraph -->
<!-- wp:paragraph -->
<p><strong>02</strong> Launch pricing</p>
<!-- /wp:paragraph -->
<!-- wp:paragraph -->
<p><strong>03</strong> No card needed</p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
<!-- wp:quote {"className":"cf-summit__quote"} -->
<blockquote class="wp-block-quote cf-summit__quote"><!-- wp:paragraph -->
<p>“We changed one thank-you page from this playbook and recovered a week of revenue.”</p>
<!-- /wp:paragraph --><cite>Mina, founder of a small ceramics studio</cite></blockquote>
<!-- /wp:quote -->
<!-- wp:heading {"level":2,"className":"cf-summit__formtitle"} -->
<h2 class="wp-block-heading cf-summit__formtitle">Get the first invite</h2>
<!-- /wp:heading -->',
			'checkflow'
		);
		$summit_thanks  = __(
			'<!-- wp:group {"className":"cf-summit cf-summit--thanks"} -->
<div class="wp-block-group cf-summit cf-summit--thanks">
<!-- wp:paragraph {"className":"cf-summit__eyebrow"} -->
<p class="cf-summit__eyebrow">YOU ARE ON THE LIST</p>
<!-- /wp:paragraph -->
<!-- wp:heading {"level":1,"className":"cf-summit__title"} -->
<h1 class="wp-block-heading cf-summit__title">See you at the summit</h1>
<!-- /wp:heading -->
<!-- wp:paragraph {"className":"cf-summit__lead"} -->
<p class="cf-summit__lead">We will email your early-access link first, before the public launch. Nothing else to do until then.</p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->',
			'checkflow'
		);

		return array(
			'aurora-lead-magnet' => array(
				'label'       => __( 'Aurora lead magnet', 'checkflow' ),
				'category'    => 'lead-capture',
				'builders'    => $builders,
				'tags'        => array( __( 'lead', 'checkflow' ), __( 'guide', 'checkflow' ), __( 'block design', 'checkflow' ) ),
				'description' => __( 'A block-designed landing page with a gradient hero, proof strip, styled email form and a matching confirmation.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Aurora lead magnet', 'checkflow' ),
					'slug'     => 'aurora-lead-magnet',
					'settings' => array( 'progress' => 0, 'entry_step' => 'landing' ),
				),
				'steps'       => array(
					array(
						'key'      => 'landing',
						'type'     => 'landing',
						'title'    => __( 'Get the playbook', 'checkflow' ),
						'settings' => array(
							'next_step'   => 'thankyou',
							'body'        => $aurora_landing,
							'custom_css'  => self::aurora_css(),
							'branches'    => $notify,
							'form_fields' => array(
								array( 'name' => 'name', 'label' => __( 'First name', 'checkflow' ), 'type' => 'text', 'required' => 1, 'placeholder' => __( 'Alex', 'checkflow' ) ),
								$email,
							),
							'button'      => array( 'label' => __( 'Send my free playbook', 'checkflow' ), 'method' => 'post' ),
						),
					),
					array(
						'key'      => 'thankyou',
						'type'     => 'thankyou',
						'title'    => __( 'Your playbook is on its way', 'checkflow' ),
						'settings' => array(
							'body'       => $aurora_thanks,
							'custom_css' => self::aurora_css(),
						),
					),
				),
			),
			'atelier-booking'    => array(
				'label'       => __( 'Atelier booking request', 'checkflow' ),
				'category'    => 'booking',
				'builders'    => $builders,
				'tags'        => array( __( 'booking', 'checkflow' ), __( 'service', 'checkflow' ), __( 'block design', 'checkflow' ) ),
				'description' => __( 'A warm editorial booking page with a serif hero, benefit list, service form and a calm confirmation.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Atelier booking request', 'checkflow' ),
					'slug'     => 'atelier-booking',
					'settings' => array( 'progress' => 0, 'entry_step' => 'landing' ),
				),
				'steps'       => array(
					array(
						'key'      => 'landing',
						'type'     => 'landing',
						'title'    => __( 'Request a styling session', 'checkflow' ),
						'settings' => array(
							'next_step'   => 'thankyou',
							'body'        => $atelier_landing,
							'custom_css'  => self::atelier_css(),
							'branches'    => $notify,
							'form_fields' => array(
								array( 'name' => 'name', 'label' => __( 'Your name', 'checkflow' ), 'type' => 'text', 'required' => 1, 'placeholder' => '' ),
								$email,
								array(
									'name'        => 'service',
									'label'       => __( 'Session type', 'checkflow' ),
									'type'        => 'select',
									'required'    => 1,
									'options'     => __( 'Wardrobe edit, Personal shopping, Event styling', 'checkflow' ),
									'placeholder' => '',
								),
								array( 'name' => 'about', 'label' => __( 'What would you like help with?', 'checkflow' ), 'type' => 'textarea', 'required' => 0, 'placeholder' => __( 'A new role, a trip, a fresh start…', 'checkflow' ) ),
							),
							'button'      => array( 'label' => __( 'Request my session', 'checkflow' ), 'method' => 'post' ),
						),
					),
					array(
						'key'      => 'thankyou',
						'type'     => 'thankyou',
						'title'    => __( 'Request received', 'checkflow' ),
						'settings' => array(
							'body'       => $atelier_thanks,
							'custom_css' => self::atelier_css(),
						),
					),
				),
			),
			'summit-waitlist'    => array(
				'label'       => __( 'Summit waitlist', 'checkflow' ),
				'category'    => 'waitlist',
				'builders'    => $builders,
				'tags'        => array( __( 'waitlist', 'checkflow' ), __( 'launch', 'checkflow' ), __( 'block design', 'checkflow' ) ),
				'description' => __( 'A dark launch waitlist with a bold hero, stat strip, quote, interest form and a bright confirmation.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Summit waitlist', 'checkflow' ),
					'slug'     => 'summit-waitlist',
					'settings' => array( 'progress' => 0, 'entry_step' => 'landing' ),
				),
				'steps'       => array(
					array(
						'key'      => 'landing',
						'type'     => 'landing',
						'title'    => __( 'Join the summit waitlist', 'checkflow' ),
						'settings' => array(
							'next_step'   => 'thankyou',
							'body'        => $summit_landing,
							'custom_css'  => self::summit_css(),
							'branches'    => $notify,
							'form_fields' => array(
								$email,
								array(
									'name'        => 'interest',
									'label'       => __( 'I would like to', 'checkflow' ),
									'type'        => 'select',
									'required'    => 1,
									'options'     => __( 'Get early access, Watch a live teardown, Partner with the summit', 'checkflow' ),
									'placeholder' => '',
								),
							),
							'button'      => array( 'label' => __( 'Reserve my spot', 'checkflow' ), 'method' => 'post' ),
						),
					),
					array(
						'key'      => 'thankyou',
						'type'     => 'thankyou',
						'title'    => __( 'You are on the list', 'checkflow' ),
						'settings' => array(
							'body'       => $summit_thanks,
							'custom_css' => self::summit_css(),
						),
					),
				),
			),
		);
	}

	/**
	 * Step CSS for the Aurora lead-magnet template.
	 *
	 * @return string
	 */
	protected static function aurora_css() {
		return <<<'CSS'
.checkflow--landing .checkflow__inner { max-width: 980px; border: 0; border-radius: 28px; padding: 0; background: radial-gradient(120% 120% at 85% 0%, #f3e8ff 0%, #ffffff 48%, #eef2ff 100%); box-shadow: 0 30px 80px rgba(76, 29, 149, 0.18); overflow: hidden; }
.checkflow--landing .checkflow__content { margin: 0; }
.checkflow--landing .checkflow-step__body { margin: 0; }
.cf-aurora--hero, .cf-aurora--thanks { padding: 56px 40px 32px; background: linear-gradient(135deg, #312e81 0%, #6d28d9 55%, #c026d3 100%); color: #fff; }
.cf-aurora--thanks { padding-bottom: 52px; }
.cf-aurora__eyebrow { margin: 0 0 14px; color: #fde68a; font-size: 12px; font-weight: 700; letter-spacing: 0.16em; }
.cf-aurora__title { margin: 0 0 16px; color: #fff; font-size: 44px; font-weight: 800; line-height: 1.08; letter-spacing: -0.03em; }
.cf-aurora__lead { max-width: 620px; margin: 0 0 26px; color: #ede9fe; font-size: 18px; line-height: 1.55; }
.cf-aurora__cta { margin: 0 0 14px; }
.cf-aurora__button .wp-block-button__link { display: inline-block; padding: 14px 26px; border-radius: 999px; background: #fde68a; color: #312e81; font-weight: 800; text-decoration: none; box-shadow: 0 12px 30px rgba(0, 0, 0, 0.2); }
.cf-aurora__button .wp-block-button__link:hover { background: #fef3c7; }
.cf-aurora__micro { margin: 0; color: #ffffff; font-size: 13px; }
.cf-aurora--proof { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; padding: 22px 36px; background: #faf5ff; border-bottom: 1px solid #ede9fe; }
.cf-aurora--proof p { margin: 0; text-align: center; color: #4c1d95; font-size: 13px; font-weight: 700; }
.cf-aurora__formtitle { margin: 0; padding: 28px 36px 0; color: #2e1065; font-size: 22px; }
.checkflow--landing .checkflow-form { display: grid; gap: 14px; padding: 16px 36px 40px; }
.checkflow--landing .checkflow-form__row > label { display: block; margin-bottom: 6px; color: #4c1d95; font-size: 13px; font-weight: 700; }
.checkflow--landing .checkflow-form input[type="text"], .checkflow--landing .checkflow-form input[type="email"], .checkflow--landing .checkflow-form select, .checkflow--landing .checkflow-form textarea { width: 100%; padding: 13px 14px; border: 1px solid #d8b4fe; border-radius: 12px; background: #fff; color: #2e1065; font-size: 15px; }
.checkflow--landing .checkflow-form input:focus, .checkflow--landing .checkflow-form select:focus, .checkflow--landing .checkflow-form textarea:focus { outline: 3px solid rgba(109, 40, 217, 0.25); border-color: #7c3aed; }
.checkflow--landing .checkflow-form input::placeholder, .checkflow--landing .checkflow-form textarea::placeholder { color: #675a82; opacity: 1; }
.checkflow--landing .checkflow-form__req { color: #b42318; }
.checkflow--landing .checkflow-form .checkflow-btn--primary { width: 100%; padding: 15px 22px; border: 0; border-radius: 999px; background: linear-gradient(135deg, #6d28d9, #c026d3); color: #fff; font-size: 16px; font-weight: 800; box-shadow: 0 14px 30px rgba(109, 40, 217, 0.3); }
.checkflow--landing .checkflow-form .checkflow-btn--primary:hover { filter: brightness(1.08); }
@media (max-width: 640px) {
	.cf-aurora--hero, .cf-aurora--thanks { padding: 36px 22px 24px; }
	.cf-aurora__title { font-size: 32px; }
	.cf-aurora--proof { grid-template-columns: 1fr; padding: 16px 22px; }
	.cf-aurora__formtitle { padding: 22px 22px 0; }
	.checkflow--landing .checkflow-form { padding: 14px 22px 28px; }
}
CSS;
	}

	/**
	 * Step CSS for the Atelier booking template.
	 *
	 * @return string
	 */
	protected static function atelier_css() {
		return <<<'CSS'
.checkflow--landing .checkflow__inner { max-width: 1000px; padding: 0; border: 1px solid #e7dccb; border-radius: 20px; background: #fbf7f0; box-shadow: 0 24px 60px rgba(68, 46, 22, 0.12); overflow: hidden; }
.checkflow--landing .checkflow__content { margin: 0; }
.checkflow--landing .checkflow-step__body { margin: 0; }
.cf-atelier--hero { padding: 52px 48px 36px; background: linear-gradient(180deg, #f4ecdf 0%, #fbf7f0 100%); border-bottom: 1px solid #e7dccb; }
.cf-atelier--thanks { padding: 52px 48px; }
.cf-atelier__eyebrow { margin: 0 0 14px; color: #9a5b2b; font-size: 12px; font-weight: 700; letter-spacing: 0.18em; }
.cf-atelier__title { max-width: 720px; margin: 0 0 16px; color: #2f3a2f; font-family: Georgia, "Times New Roman", serif; font-size: 46px; font-weight: 500; line-height: 1.08; letter-spacing: -0.02em; }
.cf-atelier__lead { max-width: 600px; margin: 0 0 22px; color: #5d5a4f; font-size: 17px; line-height: 1.6; }
.cf-atelier__list { margin: 0 0 26px; padding-inline-start: 20px; color: #3d4638; }
.cf-atelier__list li { margin-bottom: 8px; }
.cf-atelier__cta { margin: 0; }
.cf-atelier__button .wp-block-button__link { display: inline-block; padding: 13px 24px; border-radius: 6px; background: #2f6f4e; color: #fff; font-weight: 700; text-decoration: none; }
.cf-atelier__button .wp-block-button__link:hover { background: #245a3e; }
.cf-atelier--form { padding: 30px 48px 0; }
.cf-atelier__formtitle { margin: 0 0 6px; color: #2f3a2f; font-family: Georgia, "Times New Roman", serif; font-size: 26px; font-weight: 500; }
.cf-atelier__note { margin: 0; color: #77715f; font-size: 14px; }
.checkflow--landing .checkflow-form { display: grid; gap: 14px; padding: 18px 48px 46px; }
.checkflow--landing .checkflow-form__row > label { display: block; margin-bottom: 6px; color: #3d4638; font-size: 13px; font-weight: 700; }
.checkflow--landing .checkflow-form input[type="text"], .checkflow--landing .checkflow-form input[type="email"], .checkflow--landing .checkflow-form select, .checkflow--landing .checkflow-form textarea { width: 100%; padding: 12px 13px; border: 1px solid #d6c8b4; border-radius: 6px; background: #fffdf9; color: #2f3a2f; font-size: 15px; }
.checkflow--landing .checkflow-form input:focus, .checkflow--landing .checkflow-form select:focus, .checkflow--landing .checkflow-form textarea:focus { outline: 3px solid rgba(47, 111, 78, 0.18); border-color: #2f6f4e; }
.checkflow--landing .checkflow-form input::placeholder, .checkflow--landing .checkflow-form textarea::placeholder { color: #6b6557; opacity: 1; }
.checkflow--landing .checkflow-form__req { color: #b42318; }
.checkflow--landing .checkflow-form .checkflow-btn--primary { justify-self: start; padding: 13px 26px; border: 0; border-radius: 6px; background: #b45309; color: #fff; font-size: 15px; font-weight: 700; }
.checkflow--landing .checkflow-form .checkflow-btn--primary:hover { background: #92400e; }
@media (max-width: 640px) {
	.cf-atelier--hero, .cf-atelier--thanks { padding: 34px 22px 24px; }
	.cf-atelier__title { font-size: 34px; }
	.cf-atelier--form { padding: 24px 22px 0; }
	.checkflow--landing .checkflow-form { padding: 16px 22px 30px; }
}
CSS;
	}

	/**
	 * Step CSS for the Summit waitlist template.
	 *
	 * @return string
	 */
	protected static function summit_css() {
		return <<<'CSS'
.checkflow--landing .checkflow__inner { max-width: 1000px; padding: 0; border: 1px solid #1e293b; border-radius: 24px; background: #0f172a; box-shadow: 0 30px 80px rgba(15, 23, 42, 0.4); overflow: hidden; }
.checkflow--landing .checkflow__content { margin: 0; }
.checkflow--landing .checkflow-step__body { margin: 0; }
.cf-summit--hero, .cf-summit--thanks { padding: 54px 42px 34px; background: radial-gradient(90% 100% at 100% 0%, #164e63 0%, #0f172a 60%); }
.cf-summit--thanks { padding-bottom: 54px; }
.cf-summit__eyebrow { margin: 0 0 14px; color: #a3e635; font-size: 12px; font-weight: 700; letter-spacing: 0.18em; }
.cf-summit__title { margin: 0 0 16px; color: #f8fafc; font-size: 46px; font-weight: 800; line-height: 1.04; letter-spacing: -0.03em; }
.cf-summit__lead { max-width: 590px; margin: 0 0 26px; color: #cbd5e1; font-size: 18px; line-height: 1.55; }
.cf-summit__cta { margin: 0; }
.cf-summit__button .wp-block-button__link { display: inline-block; padding: 14px 26px; border-radius: 10px; background: #a3e635; color: #0f172a; font-weight: 800; text-decoration: none; box-shadow: 0 14px 34px rgba(163, 230, 53, 0.28); }
.cf-summit__button .wp-block-button__link:hover { background: #bef264; }
.cf-summit--stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; padding: 20px 42px; background: #111c33; border-top: 1px solid #1e293b; border-bottom: 1px solid #1e293b; }
.cf-summit--stats p { margin: 0; color: #cbd5e1; font-size: 13px; }
.cf-summit--stats strong { display: block; margin-bottom: 4px; color: #a3e635; font-size: 20px; }
.cf-summit__quote { margin: 0; padding: 26px 42px; border: 0; background: #0f172a; color: #e2e8f0; }
.cf-summit__quote p { margin: 0 0 8px; font-size: 18px; line-height: 1.5; }
.cf-summit__quote cite { color: #94a3b8; font-size: 13px; font-style: normal; }
.cf-summit__formtitle { margin: 0; padding: 6px 42px 0; color: #f8fafc; font-size: 24px; }
.checkflow--landing .checkflow-form { display: grid; gap: 14px; padding: 16px 42px 42px; }
.checkflow--landing .checkflow-form__row > label { display: block; margin-bottom: 6px; color: #e2e8f0; font-size: 13px; font-weight: 700; }
.checkflow--landing .checkflow-form input[type="text"], .checkflow--landing .checkflow-form input[type="email"], .checkflow--landing .checkflow-form select, .checkflow--landing .checkflow-form textarea { width: 100%; padding: 13px 14px; border: 1px solid #334155; border-radius: 10px; background: #1e293b; color: #f8fafc; font-size: 15px; }
.checkflow--landing .checkflow-form input:focus, .checkflow--landing .checkflow-form select:focus, .checkflow--landing .checkflow-form textarea:focus { outline: 3px solid rgba(163, 230, 53, 0.25); border-color: #a3e635; }
.checkflow--landing .checkflow-form input::placeholder, .checkflow--landing .checkflow-form textarea::placeholder { color: #94a3b8; opacity: 1; }
.checkflow--landing .checkflow-form select option { background: #1e293b; color: #f8fafc; }
.checkflow--landing .checkflow-form__req { color: #fca5a5; }
.checkflow--landing .checkflow-form__error-text { color: #fecaca; }
.checkflow--landing .checkflow-form [aria-invalid="true"] { border-color: #fca5a5; }
.checkflow--landing .checkflow-form .checkflow-btn--primary { width: 100%; padding: 15px 22px; border: 0; border-radius: 10px; background: #a3e635; color: #0f172a; font-size: 16px; font-weight: 800; }
.checkflow--landing .checkflow-form .checkflow-btn--primary:hover { background: #bef264; }
@media (max-width: 640px) {
	.cf-summit--hero, .cf-summit--thanks { padding: 36px 22px 24px; }
	.cf-summit__title { font-size: 34px; }
	.cf-summit--stats { grid-template-columns: 1fr; padding: 16px 22px; }
	.cf-summit__quote { padding: 20px 22px; }
	.cf-summit__formtitle { padding: 4px 22px 0; }
	.checkflow--landing .checkflow-form { padding: 14px 22px 28px; }
}
CSS;
	}

	/**
	 * Human label for a template category.
	 *
	 * Bundled categories use stable keys; a catalogue or pack can use its own
	 * readable category string, which is shown as written.
	 *
	 * @param string $category Category key or label.
	 * @return string
	 */
	public static function category_label( $category ) {
		$category = (string) $category;
		$labels   = array(
			'checkout'     => __( 'Checkout', 'checkflow' ),
			'lead-capture' => __( 'Lead capture', 'checkflow' ),
			'booking'      => __( 'Booking', 'checkflow' ),
			'waitlist'     => __( 'Waitlist', 'checkflow' ),
			'other'        => __( 'Other', 'checkflow' ),
		);
		return isset( $labels[ $category ] ) ? $labels[ $category ] : $category;
	}

	/**
	 * Human label for where a template came from.
	 *
	 * @param string $source bundled, pack or catalogue.
	 * @return string
	 */
	public static function source_label( $source ) {
		$labels = array(
			'bundled'   => __( 'Built in', 'checkflow' ),
			'pack'      => __( 'Add-on', 'checkflow' ),
			'catalogue' => __( 'Catalogue', 'checkflow' ),
		);
		return isset( $labels[ $source ] ) ? $labels[ $source ] : $labels['pack'];
	}

	/**
	 * Page builders a template can work with.
	 *
	 * @return array<string,string> Builder key and human label.
	 */
	public static function builders() {
		return array(
			'block-editor'   => __( 'Block editor', 'checkflow' ),
			'elementor'      => __( 'Elementor', 'checkflow' ),
			'divi'           => __( 'Divi', 'checkflow' ),
			'bricks'         => __( 'Bricks', 'checkflow' ),
			'beaver-builder' => __( 'Beaver Builder', 'checkflow' ),
		);
	}

	/**
	 * Human label for a page builder key.
	 *
	 * @param string $builder Builder key.
	 * @return string
	 */
	public static function builder_label( $builder ) {
		$builders = self::builders();
		$key      = sanitize_key( (string) $builder );
		return isset( $builders[ $key ] ) ? $builders[ $key ] : (string) $builder;
	}

	/**
	 * Keep only known page builder keys from a template value.
	 *
	 * @param mixed $value Builder key, comma list or array.
	 * @return string[]
	 */
	protected static function normalize_builders( $value ) {
		$list    = is_array( $value ) ? $value : explode( ',', (string) $value );
		$known   = array_keys( self::builders() );
		$aliases = array(
			'gutenberg' => 'block-editor',
			'block'     => 'block-editor',
			'beaver'    => 'beaver-builder',
		);
		$out     = array();
		foreach ( $list as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$key = sanitize_key( trim( (string) $item ) );
			if ( isset( $aliases[ $key ] ) ) {
				$key = $aliases[ $key ];
			}
			if ( in_array( $key, $known, true ) && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Page builders one template can work with.
	 *
	 * Checkflow renders template steps itself, so a template without its own
	 * builder list works with every supported builder.
	 *
	 * @param array $template Template definition.
	 * @return string[]
	 */
	public static function template_builders( $template ) {
		$builders = is_array( $template ) && isset( $template['builders'] ) ? self::normalize_builders( $template['builders'] ) : array();
		return $builders ? $builders : array_keys( self::builders() );
	}

	/**
	 * Category key for a template.
	 *
	 * @param array $template Template definition.
	 * @return string
	 */
	public static function template_category( $template ) {
		if ( is_array( $template ) && isset( $template['category'] ) && is_string( $template['category'] ) && '' !== trim( $template['category'] ) ) {
			return trim( $template['category'] );
		}
		return 'other';
	}

	/**
	 * Human label for the category of one template.
	 *
	 * Bundled category keys keep their translated labels. A remote pack can
	 * give its own category keys readable labels in the pack's "categories"
	 * map; those labels are stored on the template as "category_label".
	 *
	 * @param array $template Template definition.
	 * @return string
	 */
	public static function template_category_label( $template ) {
		$category = self::template_category( $template );
		if ( in_array( $category, array( 'checkout', 'lead-capture', 'booking', 'waitlist', 'other' ), true ) ) {
			return self::category_label( $category );
		}
		if ( is_array( $template ) && isset( $template['category_label'] ) && is_string( $template['category_label'] ) && '' !== trim( $template['category_label'] ) ) {
			return $template['category_label'];
		}
		return self::category_label( $category );
	}

	/**
	 * Categories in a template library with their template counts.
	 *
	 * @param array $templates Template map.
	 * @return array<string,array{key:string,label:string,count:int}>
	 */
	public static function categories( $templates ) {
		$categories = array();
		foreach ( (array) $templates as $template ) {
			if ( ! is_array( $template ) ) {
				continue;
			}
			$key = self::template_category( $template );
			if ( ! isset( $categories[ $key ] ) ) {
				$categories[ $key ] = array(
					'key'   => $key,
					'label' => self::template_category_label( $template ),
					'count' => 0,
				);
			}
			$categories[ $key ]['count']++;
		}
		uasort(
			$categories,
			function ( $a, $b ) {
				return strcasecmp( $a['label'], $b['label'] );
			}
		);
		return $categories;
	}

	/**
	 * Narrow the template library by search text, category and source.
	 *
	 * Search reads labels, descriptions, tags, funnel names and step titles,
	 * keys and types. Every word in the search must match somewhere in the
	 * template.
	 *
	 * @param array  $templates Template map.
	 * @param string $search    Search text.
	 * @param string $category  Category key, or empty for all.
	 * @param string $source    Source key, or empty for all.
	 * @param string $builder   Page builder key, or empty for all.
	 * @return array
	 */
	public static function filter_templates( $templates, $search = '', $category = '', $source = '', $builder = '' ) {
		$search   = trim( sanitize_text_field( (string) $search ) );
		$category = sanitize_text_field( (string) $category );
		$source   = sanitize_key( (string) $source );
		$builder  = sanitize_key( (string) $builder );
		$lower    = function_exists( 'mb_strtolower' ) ? 'mb_strtolower' : 'strtolower';
		$terms    = '' !== $search ? preg_split( '/\s+/u', $lower( $search ) ) : array();
		$terms    = is_array( $terms ) ? array_values( array_filter( $terms, 'strlen' ) ) : array();
		$matches  = array();

		foreach ( (array) $templates as $id => $template ) {
			if ( ! is_array( $template ) ) {
				continue;
			}
			if ( '' !== $category && self::template_category( $template ) !== $category ) {
				continue;
			}
			$template_source = isset( $template['source'] ) ? (string) $template['source'] : 'bundled';
			if ( '' !== $source && $template_source !== $source ) {
				continue;
			}
			$template_builders = self::template_builders( $template );
			if ( '' !== $builder && ! in_array( $builder, $template_builders, true ) ) {
				continue;
			}
			if ( $terms ) {
				$haystack = array(
					isset( $template['label'] ) ? (string) $template['label'] : '',
					isset( $template['description'] ) ? (string) $template['description'] : '',
					self::template_category_label( $template ),
					isset( $template['funnel']['name'] ) ? (string) $template['funnel']['name'] : '',
					(string) $id,
				);
				if ( ! empty( $template['tags'] ) && is_array( $template['tags'] ) ) {
					$haystack = array_merge( $haystack, array_map( 'strval', $template['tags'] ) );
				}
				foreach ( $template_builders as $builder_key ) {
					$haystack[] = self::builder_label( $builder_key );
				}
				if ( ! empty( $template['steps'] ) && is_array( $template['steps'] ) ) {
					foreach ( $template['steps'] as $step ) {
						if ( ! is_array( $step ) ) {
							continue;
						}
						foreach ( array( 'title', 'key', 'type' ) as $field ) {
							if ( ! empty( $step[ $field ] ) ) {
								$haystack[] = (string) $step[ $field ];
							}
						}
					}
				}
				$text  = $lower( implode( ' ', $haystack ) );
				$found = true;
				foreach ( $terms as $term ) {
					if ( false === strpos( $text, $term ) ) {
						$found = false;
						break;
					}
				}
				if ( ! $found ) {
					continue;
				}
			}
			$matches[ $id ] = $template;
		}

		return $matches;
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

		$labels = array();
		if ( isset( $pack['categories'] ) && is_array( $pack['categories'] ) ) {
			$label_count = 0;
			foreach ( $pack['categories'] as $key => $label ) {
				if ( ++$label_count > 50 ) {
					break;
				}
				if ( ! is_string( $key ) || ! is_scalar( $label ) ) {
					continue;
				}
				$key   = sanitize_key( $key );
				$label = sanitize_text_field( (string) $label );
				if ( '' !== $key && '' !== $label && ! isset( $labels[ $key ] ) ) {
					$labels[ $key ] = $label;
				}
			}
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
			if ( isset( $template['category'] ) && is_string( $template['category'] ) ) {
				$template['category'] = sanitize_text_field( $template['category'] );
				if ( '' === $template['category'] ) {
					unset( $template['category'] );
				} else {
					$label_key = sanitize_key( $template['category'] );
					if ( isset( $labels[ $label_key ] ) ) {
						$template['category_label'] = $labels[ $label_key ];
					}
				}
			}
			if ( isset( $template['builders'] ) ) {
				$builders = self::normalize_builders( $template['builders'] );
				if ( $builders ) {
					$template['builders'] = $builders;
				} else {
					unset( $template['builders'] );
				}
			}
			if ( isset( $template['tags'] ) ) {
				$raw_tags = is_array( $template['tags'] ) ? $template['tags'] : explode( ',', (string) $template['tags'] );
				$tags     = array();
				foreach ( $raw_tags as $tag ) {
					if ( ! is_scalar( $tag ) ) {
						continue;
					}
					$tag = sanitize_text_field( (string) $tag );
					if ( '' !== $tag ) {
						$tags[] = $tag;
					}
					if ( count( $tags ) >= 10 ) {
						break;
					}
				}
				if ( $tags ) {
					$template['tags'] = $tags;
				} else {
					unset( $template['tags'] );
				}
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
