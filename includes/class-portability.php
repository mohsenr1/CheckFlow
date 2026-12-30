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
	 * Every bundled template is built from core block markup with step CSS, a
	 * human photo and one of the three full-width page layouts. The markup
	 * renders through do_blocks(), so the block editor can edit it after
	 * import.
	 *
	 * @return array[]
	 */
	public static function templates() {
		$templates = self::designed_templates();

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
	 * Bundled block-designed templates.
	 *
	 * Each template has a split hero with a human photo, a working form or
	 * WooCommerce step, a lead-notification branch, a designed confirmation
	 * and a full-width page layout.
	 *
	 * @return array[]
	 */
	protected static function designed_templates() {
		$email = array(
			'name'        => 'email',
			'label'       => __( 'Email address', 'checkflow' ),
			'type'        => 'email',
			'required'    => 1,
			'placeholder' => 'you@example.com',
		);
		$name  = array(
			'name'        => 'name',
			'label'       => __( 'Your name', 'checkflow' ),
			'type'        => 'text',
			'required'    => 1,
			'placeholder' => __( 'Alex Morgan', 'checkflow' ),
		);
		$notify = array(
			array(
				'label'        => __( 'Email every new lead to the store admin', 'checkflow' ),
				'rules'        => array(),
				'notify_email' => (string) get_option( 'admin_email' ),
			),
		);
		$creator_photo  = 'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?auto=format&fit=crop&w=900&q=80';
		$student_photo  = 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?auto=format&fit=crop&w=900&q=80';
		$designer_photo = 'https://images.unsplash.com/photo-1494790108377-be9c29b29330?auto=format&fit=crop&w=900&q=80';
		$coach_photo    = 'https://images.unsplash.com/photo-1544005313-94ddf0286df2?auto=format&fit=crop&w=900&q=80';
		$runner_photo   = 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?auto=format&fit=crop&w=900&q=80';
		$team_photo     = 'https://images.unsplash.com/photo-1521737711867-e3b97375f902?auto=format&fit=crop&w=900&q=80';

		$creator_css = self::template_css(
			'creator',
			array(
				'hero'         => 'linear-gradient(135deg, #0f172a 0%, #1e3a8a 100%)',
				'hero_ink'     => '#f8fafc',
				'hero_muted'   => '#cbd5e1',
				'accent'       => '#fbbf24',
				'accent_hover' => '#fcd34d',
				'button_ink'   => '#0f172a',
				'form_bg'      => '#ffffff',
				'ink'          => '#101828',
				'muted'        => '#475467',
				'border'       => '#d0d5dd',
				'input_bg'     => '#ffffff',
				'input_ink'    => '#101828',
				'placeholder'  => '#667085',
				'focus'        => 'rgba(30, 58, 138, 0.25)',
				'req'          => '#b42318',
				'error'        => '#b42318',
			)
		);
		$brandkit_css = self::template_css(
			'brandkit',
			array(
				'hero'         => 'linear-gradient(135deg, #292524 0%, #9a3412 100%)',
				'hero_ink'     => '#fffbf5',
				'hero_muted'   => '#f5e9d9',
				'accent'       => '#fde68a',
				'accent_hover' => '#fef3c7',
				'button_ink'   => '#292524',
				'form_bg'      => '#fffbf5',
				'ink'          => '#292524',
				'muted'        => '#6b5f55',
				'border'       => '#e2d6c8',
				'input_bg'     => '#ffffff',
				'input_ink'    => '#292524',
				'placeholder'  => '#6b5f55',
				'focus'        => 'rgba(154, 52, 18, 0.25)',
				'req'          => '#b42318',
				'error'        => '#b42318',
			)
		);
		$wellness_css = self::template_css(
			'wellness',
			array(
				'hero'         => 'linear-gradient(135deg, #134e4a 0%, #0f766e 100%)',
				'hero_ink'     => '#f0fdfa',
				'hero_muted'   => '#ccfbf1',
				'accent'       => '#fde68a',
				'accent_hover' => '#fef3c7',
				'button_ink'   => '#134e4a',
				'form_bg'      => '#f8fafc',
				'ink'          => '#0f2f2c',
				'muted'        => '#475569',
				'border'       => '#cbd5e1',
				'input_bg'     => '#ffffff',
				'input_ink'    => '#0f2f2c',
				'placeholder'  => '#64748b',
				'focus'        => 'rgba(15, 118, 110, 0.25)',
				'req'          => '#b42318',
				'error'        => '#b42318',
			)
		);
		$fitness_css = self::template_css(
			'fitness',
			array(
				'hero'         => 'linear-gradient(135deg, #18181b 0%, #b91c1c 100%)',
				'hero_ink'     => '#ffffff',
				'hero_muted'   => '#fee2e2',
				'accent'       => '#facc15',
				'accent_hover' => '#fde047',
				'button_ink'   => '#18181b',
				'form_bg'      => '#ffffff',
				'ink'          => '#18181b',
				'muted'        => '#52525b',
				'border'       => '#d4d4d8',
				'input_bg'     => '#ffffff',
				'input_ink'    => '#18181b',
				'placeholder'  => '#71717a',
				'focus'        => 'rgba(185, 28, 28, 0.25)',
				'req'          => '#b42318',
				'error'        => '#b42318',
			)
		);
		$workshop_css = self::template_css(
			'workshop',
			array(
				'hero'         => 'linear-gradient(135deg, #312e81 0%, #6d28d9 55%, #c026d3 100%)',
				'hero_ink'     => '#ffffff',
				'hero_muted'   => '#ede9fe',
				'accent'       => '#fde68a',
				'accent_hover' => '#fef3c7',
				'button_ink'   => '#312e81',
				'form_bg'      => '#ffffff',
				'ink'          => '#1f1b4b',
				'muted'        => '#4c4a63',
				'border'       => '#d8b4fe',
				'input_bg'     => '#ffffff',
				'input_ink'    => '#2e1065',
				'placeholder'  => '#675a82',
				'focus'        => 'rgba(109, 40, 217, 0.25)',
				'req'          => '#b42318',
				'error'        => '#b42318',
			)
		);

		$creator_cart = self::hero_body(
			'creator',
			__( 'STEP 1 OF 5', 'checkflow' ),
			__( 'Your creator course bundle', 'checkflow' ),
			__( 'You are one step from lifetime access to the lessons, workbook and live coaching calls.', 'checkflow' ),
			array(
				__( 'Lifetime access to every lesson', 'checkflow' ),
				__( 'Downloadable workbook and templates', 'checkflow' ),
				__( 'Monthly live Q&A with the coach', 'checkflow' ),
			),
			'',
			$creator_photo,
			__( 'Course creator smiling at her desk', 'checkflow' )
		);
		$creator_checkout = self::hero_body(
			'creator',
			__( 'SECURE CHECKOUT', 'checkflow' ),
			__( 'Almost yours', 'checkflow' ),
			__( 'Complete your order below and we will email your course login right away.', 'checkflow' ),
			array(),
			'',
			$student_photo,
			__( 'Student smiling after finishing the course', 'checkflow' )
		);
		$creator_thanks = self::thanks_body(
			'creator',
			__( 'WELCOME ABOARD', 'checkflow' ),
			__( 'Your course is ready', 'checkflow' ),
			__( 'We emailed your login and the first lesson. Open the workbook and start with lesson one today.', 'checkflow' ),
			__( 'Need help? Reply to the welcome email and the team will answer within one working day.', 'checkflow' )
		);

		$brandkit_landing = self::landing_body(
			'brandkit',
			self::hero_body(
				'brandkit',
				__( 'FREE BRAND KIT · 24 ASSETS', 'checkflow' ),
				__( 'Build a brand people remember', 'checkflow' ),
				__( 'Get the colour palette, type pairs, social templates and logo checklists that make a small store look established.', 'checkflow' ),
				array(
					__( '24 editable Canva and Figma assets', 'checkflow' ),
					__( 'A colour palette that passes contrast checks', 'checkflow' ),
					__( 'A one-page launch checklist', 'checkflow' ),
				),
				__( 'Get the brand kit', 'checkflow' ),
				$designer_photo,
				__( 'Designer smiling in a bright studio', 'checkflow' )
			),
			__( 'Where should we send your brand kit?', 'checkflow' ),
			__( 'Instant download. No spam, ever.', 'checkflow' )
		);
		$brandkit_thanks = self::thanks_body(
			'brandkit',
			__( 'KIT ON ITS WAY', 'checkflow' ),
			__( 'Check your inbox', 'checkflow' ),
			__( 'Your brand kit is on its way. If you do not see it in a minute, look in the spam or promotions folder.', 'checkflow' ),
			__( 'Open the palette first and pick the two colours you will use everywhere.', 'checkflow' )
		);

		$wellness_landing = self::landing_body(
			'wellness',
			self::hero_body(
				'wellness',
				__( 'ONE TO ONE COACHING', 'checkflow' ),
				__( 'A calmer week starts with one session', 'checkflow' ),
				__( 'Work with a certified wellness coach on sleep, energy and simple habits that fit your real schedule.', 'checkflow' ),
				array(
					__( 'A 50-minute video session', 'checkflow' ),
					__( 'A personal habit plan after the call', 'checkflow' ),
					__( 'A short check-in two weeks later', 'checkflow' ),
				),
				__( 'Request my session', 'checkflow' ),
				$coach_photo,
				__( 'Wellness coach smiling outdoors', 'checkflow' )
			),
			__( 'Tell us what you need', 'checkflow' ),
			__( 'We reply within one working day with available times.', 'checkflow' )
		);
		$wellness_thanks = self::thanks_body(
			'wellness',
			__( 'REQUEST RECEIVED', 'checkflow' ),
			__( 'Thank you. Your request is in.', 'checkflow' ),
			__( 'We will email you within one working day with a few times that fit your request. Reply to that email if anything changes.', 'checkflow' ),
			__( 'While you wait, make a list of three habits you want to change first.', 'checkflow' )
		);

		$fitness_landing = self::landing_body(
			'fitness',
			self::hero_body(
				'fitness',
				__( 'NEXT CHALLENGE · STARTS SOON', 'checkflow' ),
				__( 'Six weeks. One stronger you.', 'checkflow' ),
				__( 'Join the waitlist for the next group challenge: short daily workouts, a coach check-in and a plan for real weeks.', 'checkflow' ),
				array(
					__( '20-minute workouts you can do at home', 'checkflow' ),
					__( 'A weekly plan with one rest day built in', 'checkflow' ),
					__( 'A private group for questions and wins', 'checkflow' ),
				),
				__( 'Join the waitlist', 'checkflow' ),
				$runner_photo,
				__( 'Runner smiling after a workout', 'checkflow' )
			),
			__( 'Get the first invite', 'checkflow' ),
			__( 'Early access is limited to the first 200 sign-ups.', 'checkflow' )
		);
		$fitness_thanks = self::thanks_body(
			'fitness',
			__( 'YOU ARE ON THE LIST', 'checkflow' ),
			__( 'See you at the start line', 'checkflow' ),
			__( 'We will email your early-access link first, before the public launch. Nothing else to do until then.', 'checkflow' ),
			''
		);

		$workshop_landing = self::landing_body(
			'workshop',
			self::hero_body(
				'workshop',
				__( 'LIVE TEAM WORKSHOP', 'checkflow' ),
				__( 'A checkout workshop your team will use', 'checkflow' ),
				__( 'Book a private session for your team. We walk through real store journeys and leave you with a plan you can run.', 'checkflow' ),
				array(
					__( '90 minutes, live by video', 'checkflow' ),
					__( 'Up to 12 people on the call', 'checkflow' ),
					__( 'A written action plan the next day', 'checkflow' ),
				),
				__( 'Book a workshop call', 'checkflow' ),
				$team_photo,
				__( 'Team laughing together around a table', 'checkflow' )
			),
			__( 'Book a workshop for your team', 'checkflow' ),
			__( 'Tell us the team size and we will suggest two times.', 'checkflow' )
		);
		$workshop_thanks = self::thanks_body(
			'workshop',
			__( 'REQUEST RECEIVED', 'checkflow' ),
			__( 'We will be in touch', 'checkflow' ),
			__( 'We will email two suggested times within one working day. Reply with the one that suits your team.', 'checkflow' ),
			__( 'Send this page to your team lead so everyone saves the same time.', 'checkflow' )
		);

		return array(
			'creator-course-checkout'      => array(
				'label'       => __( 'Creator course checkout', 'checkflow' ),
				'category'    => 'checkout',
				'tags'        => array( __( 'course', 'checkflow' ), __( 'checkout', 'checkflow' ), __( 'creator', 'checkflow' ) ),
				'description' => __( 'Guide students from their course bundle through payment to an order confirmation.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Creator course checkout', 'checkflow' ),
					'slug'     => 'creator-course-checkout',
					'settings' => array( 'progress' => 1, 'entry_step' => 'cart', 'page_layout' => 'full' ),
				),
				'steps'       => array(
					array(
						'key'      => 'cart',
						'type'     => 'cart',
						'title'    => __( 'Your course bundle', 'checkflow' ),
						'settings' => array(
							'next_step'  => 'checkout',
							'body'       => $creator_cart,
							'custom_css' => $creator_css,
						),
					),
					array(
						'key'      => 'checkout',
						'type'     => 'checkout',
						'title'    => __( 'Checkout', 'checkflow' ),
						'settings' => array(
							'next_step'  => 'thankyou',
							'body'       => $creator_checkout,
							'custom_css' => $creator_css,
							'bumps'      => array(
								array(
									'id'          => 'course-workbook',
									'product_id'  => 0,
									'title'       => __( 'Course workbook bundle', 'checkflow' ),
									'description' => __( 'Printable worksheets and lesson checklists.', 'checkflow' ),
									'price'       => '19',
									'quantity'    => 1,
								),
							),
						),
					),
					array(
						'key'      => 'thankyou',
						'type'     => 'thankyou',
						'title'    => __( 'Thank you', 'checkflow' ),
						'settings' => array(
							'next_step'  => 'upsell',
							'body'       => $creator_thanks,
							'custom_css' => $creator_css,
						),
					),
					array(
						'key'      => 'upsell',
						'type'     => 'offer',
						'title'    => __( 'Coaching call', 'checkflow' ),
						'settings' => array(
							'custom_css' => $creator_css,
							'offers'     => array(
								array(
									'id'           => 'coaching-call',
									'product_id'   => 0,
									'title'        => __( 'One private coaching call', 'checkflow' ),
									'description'  => __( 'A 60-minute call to plan your launch and course schedule.', 'checkflow' ),
									'price'        => '69',
									'accept_step'  => 'downsell',
									'decline_step' => Checkflow_Funnel::END_ROUTE,
								),
							),
						),
					),
					array(
						'key'      => 'downsell',
						'type'     => 'offer',
						'title'    => __( 'Workbook offer', 'checkflow' ),
						'settings' => array(
							'next_step'  => Checkflow_Funnel::END_ROUTE,
							'custom_css' => $creator_css,
							'offers'     => array(
								array(
									'id'           => 'workbook-downsell',
									'product_id'   => 0,
									'title'        => __( 'Course workbook only', 'checkflow' ),
									'description'  => __( 'The workbook and lesson checklists at a lower price.', 'checkflow' ),
									'price'        => '19',
									'accept_step'  => Checkflow_Funnel::END_ROUTE,
									'decline_step' => Checkflow_Funnel::END_ROUTE,
								),
							),
						),
					),
				),
			),
			'brand-kit-landing'            => array(
				'label'       => __( 'Brand kit landing page', 'checkflow' ),
				'category'    => 'lead-capture',
				'tags'        => array( __( 'lead magnet', 'checkflow' ), __( 'design', 'checkflow' ), __( 'block design', 'checkflow' ) ),
				'description' => __( 'Collect names and email addresses from visitors who want your free brand kit.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Brand kit landing page', 'checkflow' ),
					'slug'     => 'brand-kit-landing',
					'settings' => array( 'progress' => 0, 'entry_step' => 'landing', 'page_layout' => 'full-no-header-footer' ),
				),
				'steps'       => array(
					array(
						'key'      => 'landing',
						'type'     => 'landing',
						'title'    => __( 'Get the brand kit', 'checkflow' ),
						'settings' => array(
							'next_step'   => 'thankyou',
							'body'        => $brandkit_landing,
							'custom_css'  => $brandkit_css,
							'branches'    => $notify,
							'form_fields' => array( $name, $email ),
							'button'      => array( 'label' => __( 'Send my brand kit', 'checkflow' ), 'method' => 'post' ),
						),
					),
					array(
						'key'      => 'thankyou',
						'type'     => 'thankyou',
						'title'    => __( 'Check your inbox', 'checkflow' ),
						'settings' => array(
							'body'       => $brandkit_thanks,
							'custom_css' => $brandkit_css,
						),
					),
				),
			),
			'wellness-coaching-booking'    => array(
				'label'       => __( 'Wellness coaching booking', 'checkflow' ),
				'category'    => 'booking',
				'tags'        => array( __( 'booking', 'checkflow' ), __( 'wellness', 'checkflow' ), __( 'block design', 'checkflow' ) ),
				'description' => __( 'Let clients choose a coaching service and request a preferred date.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Wellness coaching booking', 'checkflow' ),
					'slug'     => 'wellness-coaching-booking',
					'settings' => array( 'progress' => 0, 'entry_step' => 'landing', 'page_layout' => 'full-no-header' ),
				),
				'steps'       => array(
					array(
						'key'      => 'landing',
						'type'     => 'landing',
						'title'    => __( 'Request a coaching session', 'checkflow' ),
						'settings' => array(
							'next_step'   => 'thankyou',
							'body'        => $wellness_landing,
							'custom_css'  => $wellness_css,
							'branches'    => $notify,
							'form_fields' => array(
								$name,
								$email,
								array(
									'name'        => 'service',
									'label'       => __( 'Session type', 'checkflow' ),
									'type'        => 'select',
									'required'    => 1,
									'options'     => __( 'Starter session, Six-week reset, Group workshop', 'checkflow' ),
									'placeholder' => '',
								),
								array(
									'name'        => 'preferred_date',
									'label'       => __( 'Preferred date', 'checkflow' ),
									'type'        => 'text',
									'required'    => 0,
									'placeholder' => __( 'e.g. 2027-01-15', 'checkflow' ),
								),
							),
							'button'      => array( 'label' => __( 'Request my session', 'checkflow' ), 'method' => 'post' ),
						),
					),
					array(
						'key'      => 'thankyou',
						'type'     => 'thankyou',
						'title'    => __( 'Request received', 'checkflow' ),
						'settings' => array(
							'body'       => $wellness_thanks,
							'custom_css' => $wellness_css,
						),
					),
				),
			),
			'fitness-challenge-waitlist'   => array(
				'label'       => __( 'Fitness challenge waitlist', 'checkflow' ),
				'category'    => 'waitlist',
				'tags'        => array( __( 'waitlist', 'checkflow' ), __( 'fitness', 'checkflow' ), __( 'block design', 'checkflow' ) ),
				'description' => __( 'Build a waitlist and ask each participant about their fitness goal.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Fitness challenge waitlist', 'checkflow' ),
					'slug'     => 'fitness-challenge-waitlist',
					'settings' => array( 'progress' => 0, 'entry_step' => 'landing', 'page_layout' => 'full-no-header-footer' ),
				),
				'steps'       => array(
					array(
						'key'      => 'landing',
						'type'     => 'landing',
						'title'    => __( 'Join the challenge waitlist', 'checkflow' ),
						'settings' => array(
							'next_step'   => 'thankyou',
							'body'        => $fitness_landing,
							'custom_css'  => $fitness_css,
							'branches'    => $notify,
							'form_fields' => array(
								$name,
								$email,
								array(
									'name'        => 'interest',
									'label'       => __( 'What is your goal?', 'checkflow' ),
									'type'        => 'select',
									'required'    => 1,
									'options'     => __( 'Lose weight, Build strength, Run my first 5K', 'checkflow' ),
									'placeholder' => '',
								),
							),
							'button'      => array( 'label' => __( 'Save my spot', 'checkflow' ), 'method' => 'post' ),
						),
					),
					array(
						'key'      => 'thankyou',
						'type'     => 'thankyou',
						'title'    => __( 'You are on the list', 'checkflow' ),
						'settings' => array(
							'body'       => $fitness_thanks,
							'custom_css' => $fitness_css,
						),
					),
				),
			),
			'team-workshop-landing'        => array(
				'label'       => __( 'Team workshop landing page', 'checkflow' ),
				'category'    => 'lead-capture',
				'tags'        => array( __( 'workshop', 'checkflow' ), __( 'b2b', 'checkflow' ), __( 'block design', 'checkflow' ) ),
				'description' => __( 'Show workshop outcomes and collect team sizes before a discovery call.', 'checkflow' ),
				'funnel'      => array(
					'name'     => __( 'Team workshop landing page', 'checkflow' ),
					'slug'     => 'team-workshop-landing',
					'settings' => array( 'progress' => 0, 'entry_step' => 'landing', 'page_layout' => 'full' ),
				),
				'steps'       => array(
					array(
						'key'      => 'landing',
						'type'     => 'landing',
						'title'    => __( 'Book a workshop', 'checkflow' ),
						'settings' => array(
							'next_step'   => 'thankyou',
							'body'        => $workshop_landing,
							'custom_css'  => $workshop_css,
							'branches'    => $notify,
							'form_fields' => array(
								$name,
								$email,
								array(
									'name'        => 'team_size',
									'label'       => __( 'Team size', 'checkflow' ),
									'type'        => 'select',
									'required'    => 1,
									'options'     => __( '1–5, 6–20, 21–100', 'checkflow' ),
									'placeholder' => '',
								),
							),
							'button'      => array( 'label' => __( 'Book a workshop call', 'checkflow' ), 'method' => 'post' ),
						),
					),
					array(
						'key'      => 'thankyou',
						'type'     => 'thankyou',
						'title'    => __( 'Request received', 'checkflow' ),
						'settings' => array(
							'body'       => $workshop_thanks,
							'custom_css' => $workshop_css,
						),
					),
				),
			),
		);
	}

	/**
	 * Split hero with copy on one side and a human photo on the other.
	 *
	 * @param string $slug    Class prefix without "cf-".
	 * @param string $eyebrow Small text above the title.
	 * @param string $title   Hero heading.
	 * @param string $lead    Hero paragraph.
	 * @param array  $points  Short benefit points.
	 * @param string $cta     Button label, or empty for no button.
	 * @param string $image   Image URL.
	 * @param string $alt     Image alt text.
	 * @return string
	 */
	protected static function hero_body( $slug, $eyebrow, $title, $lead, $points, $cta, $image, $alt ) {
		$class = 'cf-' . sanitize_key( (string) $slug );
		$html  = '<!-- wp:group {"className":"' . $class . ' ' . $class . '--hero"} -->' . "\n";
		$html .= '<div class="wp-block-group ' . $class . ' ' . $class . '--hero">' . "\n";
		$html .= '<!-- wp:group {"className":"' . $class . '__copy"} -->' . "\n";
		$html .= '<div class="wp-block-group ' . $class . '__copy">' . "\n";
		$html .= '<!-- wp:paragraph {"className":"' . $class . '__eyebrow"} -->' . "\n";
		$html .= '<p class="' . $class . '__eyebrow">' . esc_html( $eyebrow ) . '</p>' . "\n";
		$html .= '<!-- /wp:paragraph -->' . "\n";
		$html .= '<!-- wp:heading {"level":1,"className":"' . $class . '__title"} -->' . "\n";
		$html .= '<h1 class="wp-block-heading ' . $class . '__title">' . esc_html( $title ) . '</h1>' . "\n";
		$html .= '<!-- /wp:heading -->' . "\n";
		$html .= '<!-- wp:paragraph {"className":"' . $class . '__lead"} -->' . "\n";
		$html .= '<p class="' . $class . '__lead">' . esc_html( $lead ) . '</p>' . "\n";
		$html .= '<!-- /wp:paragraph -->' . "\n";
		if ( $points ) {
			$html .= '<!-- wp:list {"className":"' . $class . '__list"} -->' . "\n";
			$html .= '<ul class="wp-block-list ' . $class . '__list">';
			foreach ( $points as $point ) {
				$html .= '<!-- wp:list-item -->' . "\n" . '<li>' . esc_html( $point ) . '</li>' . "\n" . '<!-- /wp:list-item -->' . "\n";
			}
			$html .= '</ul>' . "\n" . '<!-- /wp:list -->' . "\n";
		}
		if ( '' !== $cta ) {
			$html .= '<!-- wp:buttons {"className":"' . $class . '__cta"} -->' . "\n";
			$html .= '<div class="wp-block-buttons ' . $class . '__cta"><!-- wp:button {"className":"' . $class . '__button"} -->' . "\n";
			$html .= '<div class="wp-block-button ' . $class . '__button"><a class="wp-block-button__link wp-element-button" href="#checkflow-form">' . esc_html( $cta ) . '</a></div>' . "\n";
			$html .= '<!-- /wp:button --></div>' . "\n" . '<!-- /wp:buttons -->' . "\n";
		}
		$html .= '</div>' . "\n" . '<!-- /wp:group -->' . "\n";
		$html .= '<!-- wp:image {"className":"' . $class . '__portrait"} -->' . "\n";
		$html .= '<figure class="wp-block-image ' . $class . '__portrait"><img src="' . esc_url( $image ) . '" alt="' . esc_attr( $alt ) . '" loading="lazy" width="900" height="1100"/></figure>' . "\n";
		$html .= '<!-- /wp:image -->' . "\n";
		$html .= '</div>' . "\n" . '<!-- /wp:group -->';
		return $html;
	}

	/**
	 * Landing body: the hero followed by the form heading and note.
	 *
	 * @param string $slug       Class prefix without "cf-".
	 * @param string $hero       Hero markup.
	 * @param string $form_title Heading above the form.
	 * @param string $form_note  One line under the heading.
	 * @return string
	 */
	protected static function landing_body( $slug, $hero, $form_title, $form_note ) {
		$class = 'cf-' . sanitize_key( (string) $slug );
		$html  = $hero . "\n";
		$html .= '<!-- wp:heading {"level":2,"className":"' . $class . '__formtitle"} -->' . "\n";
		$html .= '<h2 class="wp-block-heading ' . $class . '__formtitle">' . esc_html( $form_title ) . '</h2>' . "\n";
		$html .= '<!-- /wp:heading -->' . "\n";
		$html .= '<!-- wp:paragraph {"className":"' . $class . '__note"} -->' . "\n";
		$html .= '<p class="' . $class . '__note">' . esc_html( $form_note ) . '</p>' . "\n";
		$html .= '<!-- /wp:paragraph -->';
		return $html;
	}

	/**
	 * Designed confirmation body.
	 *
	 * @param string $slug    Class prefix without "cf-".
	 * @param string $eyebrow Small text above the title.
	 * @param string $title   Confirmation heading.
	 * @param string $lead    Confirmation paragraph.
	 * @param string $note    Small note, or empty.
	 * @return string
	 */
	protected static function thanks_body( $slug, $eyebrow, $title, $lead, $note ) {
		$class = 'cf-' . sanitize_key( (string) $slug );
		$html  = '<!-- wp:group {"className":"' . $class . ' ' . $class . '--thanks"} -->' . "\n";
		$html .= '<div class="wp-block-group ' . $class . ' ' . $class . '--thanks">' . "\n";
		$html .= '<!-- wp:paragraph {"className":"' . $class . '__eyebrow"} -->' . "\n";
		$html .= '<p class="' . $class . '__eyebrow">' . esc_html( $eyebrow ) . '</p>' . "\n";
		$html .= '<!-- /wp:paragraph -->' . "\n";
		$html .= '<!-- wp:heading {"level":1,"className":"' . $class . '__title"} -->' . "\n";
		$html .= '<h1 class="wp-block-heading ' . $class . '__title">' . esc_html( $title ) . '</h1>' . "\n";
		$html .= '<!-- /wp:heading -->' . "\n";
		$html .= '<!-- wp:paragraph {"className":"' . $class . '__lead"} -->' . "\n";
		$html .= '<p class="' . $class . '__lead">' . esc_html( $lead ) . '</p>' . "\n";
		$html .= '<!-- /wp:paragraph -->' . "\n";
		if ( '' !== $note ) {
			$html .= '<!-- wp:paragraph {"className":"' . $class . '__note"} -->' . "\n";
			$html .= '<p class="' . $class . '__note">' . esc_html( $note ) . '</p>' . "\n";
			$html .= '<!-- /wp:paragraph -->' . "\n";
		}
		$html .= '</div>' . "\n" . '<!-- /wp:group -->';
		return $html;
	}

	/**
	 * Step CSS for one template, filled with its palette.
	 *
	 * @param string $slug    Class prefix without "cf-".
	 * @param array  $palette Palette values.
	 * @return string
	 */
	protected static function template_css( $slug, $palette ) {
		$palette = array_merge(
			array(
				'hero'         => 'linear-gradient(135deg, #0f172a 0%, #1e3a8a 100%)',
				'hero_ink'     => '#f8fafc',
				'hero_muted'   => '#cbd5e1',
				'accent'       => '#fbbf24',
				'accent_hover' => '#fcd34d',
				'button_ink'   => '#0f172a',
				'form_bg'      => '#ffffff',
				'ink'          => '#101828',
				'muted'        => '#475467',
				'border'       => '#d0d5dd',
				'input_bg'     => '#ffffff',
				'input_ink'    => '#101828',
				'placeholder'  => '#667085',
				'focus'        => 'rgba(30, 58, 138, 0.25)',
				'req'          => '#b42318',
				'error'        => '#b42318',
			),
			(array) $palette
		);
		$tokens  = array( '{slug}' => sanitize_key( (string) $slug ) );
		foreach ( $palette as $key => $value ) {
			$tokens[ '{' . $key . '}' ] = (string) $value;
		}
		return strtr( self::template_css_shell(), $tokens );
	}

	/**
	 * Shared CSS skeleton for the designed templates.
	 *
	 * @return string
	 */
	protected static function template_css_shell() {
		return <<<'CSS'
.checkflow .checkflow__inner { max-width: 1060px; margin-inline: auto; padding: 0; border: 0; border-radius: 28px; background: #ffffff; box-shadow: 0 30px 80px rgba(15, 23, 42, 0.16); overflow: hidden; }
.checkflow .checkflow__content { margin: 0; }
.checkflow .checkflow-step__body { margin: 0; }
.checkflow .checkflow-progress { padding: 24px 36px 0; }
.checkflow .checkflow-commerce { padding: 24px 36px 36px; }
.checkflow .checkflow-thankyou, .checkflow .checkflow-actions { padding: 24px 36px 36px; }
.checkflow .checkflow__secure { justify-content: center; margin-top: 0; padding: 0 36px 28px; }
.cf-{slug}--hero { display: grid; grid-template-columns: 1.05fr 0.95fr; align-items: stretch; background: {hero}; color: {hero_ink}; }
.cf-{slug}__copy { display: flex; flex-direction: column; justify-content: center; padding: 56px 48px; }
.cf-{slug}__eyebrow { margin: 0 0 14px; color: {accent}; font-size: 12px; font-weight: 700; letter-spacing: 0.16em; }
.cf-{slug}__title { margin: 0 0 16px; color: {hero_ink}; font-size: 42px; font-weight: 800; line-height: 1.06; letter-spacing: -0.03em; }
.cf-{slug}__lead { max-width: 560px; margin: 0 0 22px; color: {hero_muted}; font-size: 18px; line-height: 1.55; }
.cf-{slug}__list { margin: 0 0 26px; padding-inline-start: 20px; color: {hero_muted}; }
.cf-{slug}__list li { margin-bottom: 8px; }
.cf-{slug}__cta { margin: 0; }
.cf-{slug}__button .wp-block-button__link { display: inline-block; padding: 14px 26px; border-radius: 999px; background: {accent}; color: {button_ink}; font-weight: 800; text-decoration: none; box-shadow: 0 12px 30px rgba(0, 0, 0, 0.16); }
.cf-{slug}__button .wp-block-button__link:hover { background: {accent_hover}; }
.cf-{slug}__portrait { margin: 0; min-height: 100%; }
.cf-{slug}__portrait img { display: block; width: 100%; height: 100%; min-height: 440px; max-height: 640px; object-fit: cover; }
.cf-{slug}__formtitle { margin: 0; padding: 30px 48px 0; background: {form_bg}; color: {ink}; font-size: 24px; }
.cf-{slug}__note { margin: 6px 0 0; padding: 0 48px; background: {form_bg}; color: {muted}; font-size: 14px; }
.checkflow .checkflow-form { display: grid; gap: 14px; padding: 16px 48px 44px; background: {form_bg}; }
.checkflow .checkflow-form__row > label { display: block; margin-bottom: 6px; color: {ink}; font-size: 13px; font-weight: 700; }
.checkflow .checkflow-form input[type="text"], .checkflow .checkflow-form input[type="email"], .checkflow .checkflow-form input[type="tel"], .checkflow .checkflow-form select, .checkflow .checkflow-form textarea { width: 100%; padding: 13px 14px; border: 1px solid {border}; border-radius: 12px; background: {input_bg}; color: {input_ink}; font-size: 15px; }
.checkflow .checkflow-form input:focus, .checkflow .checkflow-form select:focus, .checkflow .checkflow-form textarea:focus { outline: 3px solid {focus}; border-color: {accent}; }
.checkflow .checkflow-form input::placeholder, .checkflow .checkflow-form textarea::placeholder { color: {placeholder}; opacity: 1; }
.checkflow .checkflow-form select option { background: {input_bg}; color: {input_ink}; }
.checkflow .checkflow-form__req { color: {req}; }
.checkflow .checkflow-form__error-text { color: {error}; }
.checkflow .checkflow-form [aria-invalid="true"] { border-color: {error}; }
.checkflow .checkflow-form .checkflow-btn--primary { width: 100%; padding: 15px 22px; border: 0; border-radius: 999px; background: {accent}; color: {button_ink}; font-size: 16px; font-weight: 800; box-shadow: 0 14px 30px rgba(0, 0, 0, 0.14); }
.checkflow .checkflow-form .checkflow-btn--primary:hover { background: {accent_hover}; }
.cf-{slug}--thanks { padding: 56px 48px; background: {hero}; color: {hero_ink}; text-align: center; }
.cf-{slug}--thanks .cf-{slug}__title { max-width: 660px; margin-inline: auto; }
.cf-{slug}--thanks .cf-{slug}__lead { max-width: 620px; margin-inline: auto; margin-bottom: 0; }
.cf-{slug}--thanks .cf-{slug}__note { max-width: 560px; margin: 14px auto 0; padding: 0; background: transparent; color: {hero_muted}; }
@media (max-width: 780px) {
	.cf-{slug}--hero { grid-template-columns: 1fr; }
	.cf-{slug}__portrait img { min-height: 240px; max-height: 320px; }
	.cf-{slug}__copy { padding: 34px 22px 28px; }
	.cf-{slug}__title { font-size: 32px; }
	.cf-{slug}__formtitle { padding: 24px 22px 0; }
	.cf-{slug}__note { padding: 0 22px; }
	.checkflow .checkflow-form { padding: 14px 22px 30px; }
	.checkflow .checkflow-progress { padding: 18px 18px 0; }
	.checkflow .checkflow-commerce, .checkflow .checkflow-thankyou, .checkflow .checkflow-actions { padding: 18px 18px 26px; }
	.checkflow .checkflow__secure { padding: 0 18px 22px; }
	.cf-{slug}--thanks { padding: 40px 22px; }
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
	 * Template bodies are core block markup rendered by Checkflow, so the block
	 * editor is the default and only builder that can edit them. A catalogue
	 * pack can declare another builder list in its metadata.
	 *
	 * @param array $template Template definition.
	 * @return string[]
	 */
	public static function template_builders( $template ) {
		$builders = is_array( $template ) && isset( $template['builders'] ) ? self::normalize_builders( $template['builders'] ) : array();
		return $builders ? $builders : array( 'block-editor' );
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
	 * Build an unsaved funnel from a template for the preview page.
	 *
	 * The models live in memory only, so previewing never creates a funnel,
	 * a step or an option.
	 *
	 * @param string $id Template id.
	 * @return Checkflow_Funnel|null
	 */
	public static function preview_funnel( $id ) {
		$templates = self::templates();
		$id        = sanitize_key( (string) $id );
		if ( '' === $id || ! isset( $templates[ $id ] ) || ! is_array( $templates[ $id ] ) ) {
			return null;
		}
		$template = $templates[ $id ];
		if ( empty( $template['steps'] ) || ! is_array( $template['steps'] ) ) {
			return null;
		}
		$funnel           = new Checkflow_Funnel();
		$funnel->id       = 0;
		$funnel->slug     = isset( $template['funnel']['slug'] ) ? sanitize_title( $template['funnel']['slug'] ) : $id;
		$funnel->name     = isset( $template['funnel']['name'] ) ? sanitize_text_field( $template['funnel']['name'] ) : ( isset( $template['label'] ) ? sanitize_text_field( $template['label'] ) : $id );
		$funnel->status   = 'draft';
		$funnel->settings = isset( $template['funnel']['settings'] ) && is_array( $template['funnel']['settings'] ) ? self::sanitize_settings( $template['funnel']['settings'] ) : array();
		$position         = 0;
		foreach ( $template['steps'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$key = isset( $row['key'] ) ? sanitize_key( $row['key'] ) : '';
			if ( '' === $key || isset( $funnel->steps[ $key ] ) ) {
				continue;
			}
			$type             = isset( $row['type'] ) ? sanitize_key( $row['type'] ) : 'custom';
			$step             = new Checkflow_Step();
			$step->id         = 0;
			$step->funnel_id  = 0;
			$step->key        = $key;
			$step->type       = Checkflow_Step_Types::exists( $type ) ? $type : 'custom';
			$step->title      = isset( $row['title'] ) ? sanitize_text_field( $row['title'] ) : '';
			$step->page_id    = 0;
			$step->position   = $position++;
			$step->settings   = self::sanitize_settings( isset( $row['settings'] ) && is_array( $row['settings'] ) ? $row['settings'] : array() );
			$step->funnel     = $funnel;
			$funnel->steps[ $key ] = $step;
		}
		return $funnel->steps ? $funnel : null;
	}

	/**
	 * Full-width page layouts a funnel or a template can use.
	 *
	 * @return array<string,string> Layout key and label.
	 */
	public static function page_layouts() {
		return array(
			'full'                  => __( 'Full width', 'checkflow' ),
			'full-no-header'        => __( 'Full width without header', 'checkflow' ),
			'full-no-header-footer' => __( 'Full width without header and footer', 'checkflow' ),
		);
	}

	/**
	 * Normalize a page layout key.
	 *
	 * @param string $layout  Layout key.
	 * @param string $default Value when the key is empty or unknown.
	 * @return string
	 */
	public static function page_layout( $layout, $default = 'full' ) {
		$layout  = sanitize_key( (string) $layout );
		$layouts = self::page_layouts();
		if ( isset( $layouts[ $layout ] ) ) {
			return $layout;
		}
		return isset( $layouts[ $default ] ) ? $default : '';
	}

	/**
	 * Whether a page layout shows the page header and footer.
	 *
	 * @param string $layout Layout key.
	 * @return array{show_header:bool,show_footer:bool}
	 */
	public static function page_layout_flags( $layout ) {
		$layout = self::page_layout( $layout );
		return array(
			'show_header' => ! in_array( $layout, array( 'full-no-header', 'full-no-header-footer' ), true ),
			'show_footer' => ! in_array( $layout, array( 'full-no-header-footer' ), true ),
		);
	}

	/**
	 * Front-end preview URL for a template.
	 *
	 * @param string $id       Template id.
	 * @param string $step_key Optional step key.
	 * @param string $layout   Optional page layout key.
	 * @return string
	 */
	public static function preview_url( $id, $step_key = '', $layout = '' ) {
		$id = sanitize_key( (string) $id );
		if ( '' === $id ) {
			return '';
		}
		$args = array(
			'checkflow_template_preview' => $id,
			'cf_tpl_nonce'               => wp_create_nonce( 'checkflow_template_preview_' . $id ),
		);
		if ( '' !== $step_key ) {
			$args['template_step'] = sanitize_key( (string) $step_key );
		}
		$layout = sanitize_key( (string) $layout );
		if ( '' !== $layout && isset( self::page_layouts()[ $layout ] ) ) {
			$args['template_layout'] = $layout;
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * Create a funnel from a starter template.
	 *
	 * @param string $id   Template id.
	 * @param string $name Optional draft name.
	 * @return int|WP_Error
	 */
	public static function create_from_template( $id, $name = '' ) {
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
		$name = sanitize_text_field( $name );
		if ( '' !== $name && $name !== ( $template['funnel']['name'] ?? '' ) ) {
			$template['funnel']['name'] = $name;
			// Leave room for a uniqueness suffix in the 120-byte slug.
			$template['funnel']['slug'] = utf8_uri_encode( rawurldecode( sanitize_title( $name ) ), 110 );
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
