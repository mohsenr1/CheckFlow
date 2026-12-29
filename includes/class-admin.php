<?php
/**
 * Admin screens: funnels, stats, settings.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI and form handlers.
 */
class Checkflow_Admin {

	/** @var Checkflow_Step[] Steps of the funnel being edited. */
	protected static $editor_steps = array();

	/** @var Checkflow_Funnel|null Funnel being edited. */
	protected static $editor_funnel = null;

	/** @var array<string,array> Condition sources grouped for the picker. */
	protected static $source_catalogue = array();

	/** @var array|null Cached pages and builder URLs for one editor render. */
	protected static $page_options = null;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_checkflow_save_funnel', array( __CLASS__, 'save_funnel' ) );
		add_action( 'admin_post_checkflow_delete_funnel', array( __CLASS__, 'delete_funnel' ) );
		add_action( 'admin_post_checkflow_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_checkflow_refresh_catalogue', array( __CLASS__, 'refresh_catalogue' ) );
		add_action( 'admin_post_checkflow_forget_failed_email', array( __CLASS__, 'forget_failed_email' ) );
		add_action( 'admin_post_checkflow_resend_failed_email', array( __CLASS__, 'resend_failed_email' ) );
		add_action( 'admin_post_checkflow_settle_charges', array( __CLASS__, 'settle_charges' ) );
		add_action( 'admin_post_checkflow_repair_revenue', array( __CLASS__, 'repair_revenue' ) );
		add_action( 'admin_post_checkflow_ignore_test_events', array( __CLASS__, 'ignore_test_events' ) );
		add_action( 'admin_post_checkflow_delete_test_events', array( __CLASS__, 'delete_test_events' ) );
		add_action( 'admin_post_checkflow_old_test_rows', array( __CLASS__, 'old_test_rows' ) );
		add_action( 'admin_post_checkflow_export_funnel', array( __CLASS__, 'export_funnel' ) );
		add_action( 'admin_post_checkflow_import_funnel', array( __CLASS__, 'import_funnel' ) );
		add_action( 'wp_ajax_checkflow_test_rule', array( __CLASS__, 'test_rule' ) );
		add_action( 'wp_ajax_checkflow_ai_copy', array( __CLASS__, 'ai_copy' ) );
		add_action( 'wp_ajax_checkflow_create_page', array( __CLASS__, 'create_page' ) );
		add_action( 'wp_ajax_checkflow_publish_page', array( __CLASS__, 'publish_page' ) );
		add_action( 'wp_ajax_checkflow_page_states', array( __CLASS__, 'page_states' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Admin menu.
	 *
	 * @return void
	 */
	public static function menu() {
		add_menu_page(
			__( 'Checkflow', 'checkflow' ),
			__( 'Checkflow', 'checkflow' ),
			'manage_woocommerce',
			'checkflow',
			array( __CLASS__, 'screen_funnels' ),
			'dashicons-networking',
			56
		);
		add_submenu_page( 'checkflow', __( 'Funnels', 'checkflow' ), __( 'Funnels', 'checkflow' ), 'manage_woocommerce', 'checkflow', array( __CLASS__, 'screen_funnels' ) );
		add_submenu_page( 'checkflow', __( 'Templates', 'checkflow' ), __( 'Templates', 'checkflow' ), 'manage_woocommerce', 'checkflow-templates', array( __CLASS__, 'screen_templates' ) );
		add_submenu_page( 'checkflow', __( 'Statistics', 'checkflow' ), __( 'Statistics', 'checkflow' ), 'manage_woocommerce', 'checkflow-stats', array( __CLASS__, 'screen_stats' ) );
		add_submenu_page( 'checkflow', __( 'Settings', 'checkflow' ), __( 'Settings', 'checkflow' ), 'manage_woocommerce', 'checkflow-settings', array( __CLASS__, 'screen_settings' ) );
		add_submenu_page( 'checkflow', __( 'Health', 'checkflow' ), __( 'Health', 'checkflow' ), 'manage_woocommerce', 'checkflow-health', array( __CLASS__, 'screen_health' ) );
	}

	/**
	 * Admin assets.
	 *
	 * @param string $hook Current screen.
	 * @return void
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'checkflow' ) ) {
			return;
		}
		wp_enqueue_style( 'dashicons' );
		wp_enqueue_style( 'checkflow-admin', CHECKFLOW_URL . 'assets/css/admin.css', array(), CHECKFLOW_VERSION );
		wp_enqueue_script( 'checkflow-admin', CHECKFLOW_URL . 'assets/js/admin.js', array(), CHECKFLOW_VERSION, true );
		wp_enqueue_script( 'checkflow-flow', CHECKFLOW_URL . 'assets/js/flow.js', array( 'checkflow-admin' ), CHECKFLOW_VERSION, true );
		wp_localize_script(
			'checkflow-admin',
			'CheckflowAdmin',
			array(
				'confirmDelete' => __( 'Delete this funnel and all of its steps?', 'checkflow' ),
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'testRuleNonce' => wp_create_nonce( 'checkflow_test_rule' ),
				'aiNonce'       => wp_create_nonce( 'checkflow_ai_copy' ),
				'createPageNonce' => wp_create_nonce( 'checkflow_create_page' ),
				'publishPageNonce' => wp_create_nonce( 'checkflow_publish_page' ),
				'pageStatesNonce'  => wp_create_nonce( 'checkflow_page_states' ),
				'stepIcons'      => self::step_icon_map(),
				'i18n'          => array(
					'ruleMatch'      => __( 'These rules match the current request.', 'checkflow' ),
					'ruleMiss'       => __( 'These rules do not match the current request.', 'checkflow' ),
					'aiWriting'      => __( 'Writing variants…', 'checkflow' ),
					'aiAdded'        => __( 'Variants added. Read the copy, then save the funnel.', 'checkflow' ),
					'aiFailed'       => __( 'Could not write variants.', 'checkflow' ),
					'aiEmpty'        => __( 'Write a title or some content first.', 'checkflow' ),
					/* translators: %d: variant number. */
					'aiLabel'        => __( 'AI variant %d', 'checkflow' ),
					'pageCreating'   => __( 'Creating draft page…', 'checkflow' ),
					'pageCreated'    => __( 'Draft page created and selected. Save the funnel.', 'checkflow' ),
					'pageFailed'     => __( 'Could not create the draft page.', 'checkflow' ),
					'pageUntitled'   => __( 'Draft page', 'checkflow' ),
					'pagePublishing' => __( 'Publishing page…', 'checkflow' ),
					'pagePublished'  => __( 'Page published. Visitors can see it now.', 'checkflow' ),
					'pagePublishFailed' => __( 'Could not publish the page.', 'checkflow' ),
					'pageStateDraft' => __( 'Draft', 'checkflow' ),
					'pageStatePublished' => __( 'Published', 'checkflow' ),
					'pageMissingStep' => __( 'This page does not contain [checkflow_step], so the step will not render on it.', 'checkflow' ),
					'pageMissingCheckout' => __( 'This page contains neither [checkflow_step] nor the WooCommerce checkout form, so the step will not render on it.', 'checkflow' ),
					'ruleEmpty'      => __( 'Add a rule first.', 'checkflow' ),
					'ruleTesting'    => __( 'Testing…', 'checkflow' ),
					'ruleFailed'     => __( 'Could not test these rules.', 'checkflow' ),
					/* translators: 1: segment name, 2: list of rules that name the segment. */
					'removeSegment'  => __( 'Remove “%1$s”? These rules name it and would stop matching as soon as you save:\n\n%2$s', 'checkflow' ),
					/* translators: %s: segment name. */
					'removeSegmentUnused' => __( 'Remove “%s”?', 'checkflow' ),
					'segmentUnknown' => __( 'this segment', 'checkflow' ),
					'removeSegmentIsNot' => __( 'These use “is not” and would match everyone if this segment is removed:', 'checkflow' ),
					'unsaved'        => __( 'Unsaved changes', 'checkflow' ),
					'saving'         => __( 'Saving…', 'checkflow' ),
					'saved'          => __( 'Saved', 'checkflow' ),
					'leave'          => __( 'You have unsaved changes to this funnel. Leave without saving?', 'checkflow' ),
					'newStep'        => __( 'New step', 'checkflow' ),
					'stepTitle'      => __( 'Step settings', 'checkflow' ),
					/* translators: %1$s: step title. */
					'routeExplicit'  => __( 'Always goes to %1$s', 'checkflow' ),
					/* translators: %1$s: step title. */
					'routeAuto'      => __( 'Next in order: %1$s', 'checkflow' ),
					'routeEnd'       => __( 'End of journey', 'checkflow' ),
					/* translators: %1$s: step title. */
					'routeMissing'   => __( 'Goes to missing step “%1$s”', 'checkflow' ),
					'orderBadge'     => __( 'List order', 'checkflow' ),
					/* translators: %1$s: comma-separated list of step titles. */
					'saveListOrder'  => __( '%1$s follow the journey list, so reordering the list changes where shoppers go. Save anyway?', 'checkflow' ),
					/* translators: %1$s: step title. */
					'saveListOrderOne' => __( '“%1$s” follows the journey list, so reordering the list changes where shoppers go. Save anyway?', 'checkflow' ),
					/* translators: %1$s: step title. */
					'saveThanksOrder' => __( 'The thank-you page “%1$s” goes on to the next step in the list. Most funnels end after the order. Cancel and choose “End of journey here” in “Then go to”, or save anyway.', 'checkflow' ),
					'endRoute'       => Checkflow_Funnel::END_ROUTE,
					/* translators: %1$s: step title. */
					'routeWarnAuto'  => __( 'Goes to “%1$s” because the journey list decides. Reordering the list changes it. Pick a step in “Then go to” to keep it fixed.', 'checkflow' ),
					/* translators: %1$s: step title. */
					'routeWarnThanks' => __( 'This thank-you page continues to “%1$s” because “Then go to” is empty. Most funnels end here. Pick a step, or move this step to the end of the list.', 'checkflow' ),
					/* translators: %1$s: step title. */
					'autoNext'       => __( 'Next step in order: %1$s', 'checkflow' ),
					'autoEnd'        => __( 'End of journey (last step)', 'checkflow' ),
					/* translators: %1$s: step title. */
					'startAt'        => __( 'Customers start at %1$s.', 'checkflow' ),
					'removeStep'     => __( 'Remove this step?', 'checkflow' ),
					/* translators: %1$s: step title. */
					'removeTitle'    => __( 'Remove “%1$s”?', 'checkflow' ),
					'removeEntry'    => __( 'This is where customers start.', 'checkflow' ),
					/* translators: 1: number of steps, 2: comma-separated step titles. */
					'removeRefs'     => __( '%1$d step(s) go here by explicit routing: %2$s. They fall back to the next step in order.', 'checkflow' ),
					/* translators: 1: number of branches, 2: comma-separated step titles. */
					'removeBranches' => __( '%1$d branch(es) redirect here: %2$s.', 'checkflow' ),
					'reorderBlocked' => __( 'Keep cart before checkout and before thank you. Other steps can go between them.', 'checkflow' ),
					'removeAsk'      => __( 'Remove the step and its settings?', 'checkflow' ),
					'hidden'         => __( 'Hidden', 'checkflow' ),
					'required'       => __( 'Required', 'checkflow' ),
					'optional'       => __( 'Optional', 'checkflow' ),
					'textChanged'    => __( 'Text changed', 'checkflow' ),
					'asSet'          => __( 'As set by WooCommerce', 'checkflow' ),
					/* translators: 1: number of changed fields, 2: total number of fields. */
					'changedCount'   => __( '%1$d of %2$d changed', 'checkflow' ),
					/* translators: %1$d: step position. */
					'noTitle'        => __( 'Step %1$d has no customer-facing title.', 'checkflow' ),
					/* translators: %1$d: step position. */
					'noKey'          => __( 'Step %1$d has no key, so it would not be saved.', 'checkflow' ),
					/* translators: 1: step key, 2: step position. */
					'badKey'         => __( 'The key “%1$s” on step %2$d can only use letters, numbers, dashes and underscores.', 'checkflow' ),
					/* translators: %1$s: step key. */
					'duplicateKey'   => __( 'Two steps use the key “%1$s”.', 'checkflow' ),
					/* translators: 1: step position, 2: step title. */
					'missingNext'    => __( 'Step %1$d routes to “%2$s”, which is not in the journey.', 'checkflow' ),
					/* translators: %1$s: field label. */
					'invalidJson'    => __( 'Invalid JSON in “%1$s”.', 'checkflow' ),
					/* translators: %1$s: field label. */
					'fieldConflict'  => __( '“%1$s” is hidden and required at the same time.', 'checkflow' ),
					'takeover'       => __( 'Tick the takeover confirmation in Funnel settings before replacing checkout.', 'checkflow' ),
					'takeoverCart'   => __( 'Tick the takeover confirmation in Funnel settings before replacing the cart.', 'checkflow' ),
					'takeoverCartNoStep' => __( 'This funnel has no Cart step, so it cannot replace the WooCommerce cart. Add a Cart step, or turn the takeover off.', 'checkflow' ),
					'openSetting'    => __( 'Go to this setting', 'checkflow' ),
					/* translators: %1$d: number of order bumps. */
					'bumpOne'        => __( '%1$d order bump', 'checkflow' ),
					/* translators: %1$d: number of order bumps. */
					'bumpMany'       => __( '%1$d order bumps', 'checkflow' ),
					/* translators: %1$d: number of offers. */
					'offerOne'       => __( '%1$d offer', 'checkflow' ),
					/* translators: %1$d: number of offers. */
					'offerMany'      => __( '%1$d offers', 'checkflow' ),
					/* translators: %1$d: number of variants. */
					'variantOne'     => __( '%1$d variant', 'checkflow' ),
					/* translators: %1$d: number of variants. */
					'variantMany'    => __( '%1$d variants', 'checkflow' ),
					'startBadge'     => __( 'Start', 'checkflow' ),
					'help'           => array(
						'cart'     => __( 'Shows the WooCommerce cart, then sends shoppers on. Order bumps can add products before they continue.', 'checkflow' ),
						'checkout' => __( 'Collects the checkout fields. Checkout fields, payment, shipping, coupons and order bumps are edited below and apply to this step only.', 'checkflow' ),
						'thankyou' => __( 'Confirms the order. Lead with the confirmation content and offers; put invoice shortcodes in the content.', 'checkflow' ),
						'offer'    => __( 'Upsell or downsell after the order. Offers choose where the accept and decline buttons go next.', 'checkflow' ),
						'login'    => __( 'Sign-in or phone verification. Provider settings live under Funnel settings → Customer sign-in.', 'checkflow' ),
						'custom'   => __( 'A page of your own. Pick a WordPress page built with any builder, or write the content below.', 'checkflow' ),
						'landing'  => __( 'A landing or form page. Pick a page, or build the form from the fields in “Buttons & forms”.', 'checkflow' ),
					),
				),
			)
		);
		wp_localize_script(
			'checkflow-flow',
			'CheckflowFlow',
			array(
				'i18n' => array(
					'empty'        => __( 'Add a step to start drawing the journey.', 'checkflow' ),
					'removeLink'   => __( 'Remove this link?', 'checkflow' ),
					'linked'       => __( 'Linked. Save the funnel to keep it.', 'checkflow' ),
					'moved'        => __( 'Step moved. Save the funnel to keep it.', 'checkflow' ),
					'blocked'      => __( 'That move would break the journey order. Keep cart before checkout and before thank you.', 'checkflow' ),
					'branch'       => __( 'Branch', 'checkflow' ),
					'next'         => __( 'Next', 'checkflow' ),
					'entry'        => __( 'Entry', 'checkflow' ),
					'skip'         => __( 'Skip', 'checkflow' ),
					'start'        => __( 'Start', 'checkflow' ),
					'end'          => __( 'End of the journey', 'checkflow' ),
					'endShort'     => __( 'End', 'checkflow' ),
					'endHint'      => __( 'The journey ends here.', 'checkflow' ),
					'endRoute'     => Checkflow_Funnel::END_ROUTE,
					/* translators: %s: step title. */
					'nextSet'      => __( 'Next: %s', 'checkflow' ),
					/* translators: %s: step title. */
					'nextList'     => __( 'Next in list: %s', 'checkflow' ),
					/* translators: %s: step title. */
					'backTo'       => __( 'Back to %s', 'checkflow' ),
					/* translators: %s: missing step title. */
					'missingNext'  => __( 'Next: missing step “%s”', 'checkflow' ),
					'notReached'   => __( 'Not reached from the start step.', 'checkflow' ),
					'notReachedShort' => __( 'Not reached from start', 'checkflow' ),
					/* translators: %d: number of steps. */
					'stepsCount'   => __( 'Steps: %d', 'checkflow' ),
					/* translators: %d: number of rules. */
					'rulesCount'   => __( 'Rules: %d', 'checkflow' ),
					/* translators: %d: number of branches. */
					'branchesCount' => __( 'Branches: %d', 'checkflow' ),
					/* translators: %d: number of skip rules. */
					'skipsCount'   => __( 'Skip rules: %d', 'checkflow' ),
					/* translators: %d: number of steps not reached from the start. */
					'orphansCount' => __( 'Not reached: %d', 'checkflow' ),
					/* translators: %d: number of branches. */
					'branchCount'  => __( 'Branches: %d', 'checkflow' ),
					/* translators: 1: branch number, 2: step title. */
					'branchTo'     => __( 'Branch %1$d → %2$s', 'checkflow' ),
					/* translators: %s: step title. */
					'orphan'       => __( '“%s” is not reached from the start step.', 'checkflow' ),
					/* translators: 1: step title, 2: missing step title. */
					'missingLink'  => __( '“%1$s” points at a step that no longer exists (“%2$s”).', 'checkflow' ),
					'choiceLabel' => __( 'Link options', 'checkflow' ),
					/* translators: %s: skipped step title. */
					'choiceTitle' => __( 'This link would skip “%s”.', 'checkflow' ),
					'choiceNext'  => __( 'Make it the next step', 'checkflow' ),
					/* translators: %s: skipped step title. */
					'choiceSkip'  => __( 'Skip “%s” when a rule matches', 'checkflow' ),
					'skipAdded'   => __( 'Skip rule added. Choose when it applies, then save the funnel.', 'checkflow' ),
					'srTitle'      => __( 'How the steps connect', 'checkflow' ),
					/* translators: 1: the step number, 2: the step title. */
					'srStep'       => __( 'Step %1$s “%2$s”', 'checkflow' ),
					/* translators: 1: step name, 2: step name. */
					'srGoesTo'     => __( '%1$s goes to %2$s.', 'checkflow' ),
					/* translators: 1: step name, 2: step name. */
					'srFollows'    => __( '%1$s is followed by %2$s.', 'checkflow' ),
					/* translators: 1: step name, 2: step name. */
					'srBack'       => __( '%1$s goes back to %2$s.', 'checkflow' ),
					/* translators: 1: branch number, 2: step name, 3: step name. */
					'srBranch'     => __( 'Branch %1$s: %2$s goes to %3$s.', 'checkflow' ),
					/* translators: 1: step name, 2: step name. */
					'srSkip'       => __( '%1$s skips to %2$s when its skip rule matches.', 'checkflow' ),
				),
			)
		);
	}

	/**
	 * Create a draft page that renders the step and return its builder URL.
	 *
	 * The editor calls this so a merchant can make a builder page, open it in
	 * the builder and keep their unsaved funnel changes on screen. A variant
	 * copies its selected page, or the step page when none is selected, so the
	 * new draft starts from that design instead of a blank page.
	 *
	 * @return void
	 */
	public static function create_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to create pages.', 'checkflow' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'checkflow_create_page', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has expired. Reload the editor and try again.', 'checkflow' ) ), 403 );
		}

		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		if ( '' === trim( $title ) ) {
			$title = __( 'Funnel step', 'checkflow' );
		}
		$title   = sprintf(
			/* translators: %s step title */
			__( '%s — step page', 'checkflow' ),
			$title
		);
		$source_id = 0;
		foreach ( array( 'source_id', 'source_page_id', 'from_page_id', 'copy_from' ) as $source_key ) {
			if ( isset( $_POST[ $source_key ] ) ) {
				$source_id = absint( wp_unslash( $_POST[ $source_key ] ) );
				break;
			}
		}
		$page_id = self::insert_step_page( $title, $source_id );
		if ( is_wp_error( $page_id ) || ! $page_id ) {
			wp_send_json_error( array( 'message' => __( 'The draft page could not be created.', 'checkflow' ) ), 500 );
		}

		wp_send_json_success(
			array(
				'id'      => (int) $page_id,
				'title'   => get_the_title( $page_id ),
				'editUrl' => self::builder_url( (int) $page_id, true ),
				'state'   => 'draft',
				'render'  => Checkflow_Step::page_render_mode( (int) $page_id ),
			)
		);
	}

	/**
	 * Insert a draft step page, optionally copied from an existing page design.
	 *
	 * @param string $title     New page title.
	 * @param int    $source_id Existing page to copy, or 0 for a blank step page.
	 * @return int|WP_Error Page id or error.
	 */
	protected static function insert_step_page( $title, $source_id = 0 ) {
		$source_id = (int) $source_id;
		$source    = $source_id > 0 ? get_post( $source_id ) : null;
		if ( ! $source || 'page' !== $source->post_type || 'trash' === $source->post_status ) {
			$source    = null;
			$source_id = 0;
		}
		$content = $source ? (string) $source->post_content : (string) apply_filters( 'checkflow_new_step_page_content', '[checkflow_step]' );
		$excerpt = $source ? (string) $source->post_excerpt : '';
		$page_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => $title,
					'post_content' => $content,
					'post_excerpt' => $excerpt,
					'post_author'  => get_current_user_id(),
				)
			),
			true
		);
		if ( is_wp_error( $page_id ) || ! $page_id ) {
			return $page_id;
		}
		if ( $source ) {
			self::copy_page_design_meta( $source_id, (int) $page_id );
		}
		// Keep the builder URL for this page after a reload.
		update_post_meta( (int) $page_id, '_checkflow_builder_page', 1 );
		return (int) $page_id;
	}

	/**
	 * Copy builder and page metadata from a source page to a new draft.
	 *
	 * @param int $source_id Source page id.
	 * @param int $target_id New draft page id.
	 * @return void
	 */
	protected static function copy_page_design_meta( $source_id, $target_id ) {
		$skip = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_trash_meta_status', '_wp_trash_meta_time', '_checkflow_builder_page', '_elementor_element_cache' );
		$meta = get_post_meta( (int) $source_id );
		if ( ! is_array( $meta ) ) {
			return;
		}
		foreach ( $meta as $key => $values ) {
			if ( in_array( $key, $skip, true ) ) {
				continue;
			}
			foreach ( (array) $values as $value ) {
				add_post_meta( (int) $target_id, $key, wp_slash( $value ) );
			}
		}
	}

	/**
	 * Publish a builder page selected in the editor.
	 *
	 * @return void
	 */
	public static function publish_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to publish pages.', 'checkflow' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'checkflow_publish_page', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has expired. Reload the editor and try again.', 'checkflow' ) ), 403 );
		}
		$page_id = isset( $_POST['page_id'] ) ? absint( wp_unslash( $_POST['page_id'] ) ) : 0;
		$page    = $page_id ? get_post( $page_id ) : null;
		if ( ! $page || 'page' !== $page->post_type || 'trash' === $page->post_status ) {
			wp_send_json_error( array( 'message' => __( 'The page could not be found.', 'checkflow' ) ), 404 );
		}
		if ( ! current_user_can( 'publish_pages' ) || ! current_user_can( 'edit_post', $page_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to publish this page.', 'checkflow' ) ), 403 );
		}
		if ( 'publish' !== $page->post_status ) {
			$updated = wp_update_post(
				array(
					'ID'          => $page_id,
					'post_status' => 'publish',
				),
				true
			);
			if ( is_wp_error( $updated ) || ! $updated ) {
				wp_send_json_error( array( 'message' => __( 'The page could not be published.', 'checkflow' ) ), 500 );
			}
		}
		wp_send_json_success(
			array(
				'id'      => (int) $page_id,
				'state'   => 'published',
				'label'   => __( 'Published', 'checkflow' ),
				'message' => __( 'Page published. Visitors can see it now.', 'checkflow' ),
			)
		);
	}

	/**
	 * Current status and render mode of the pages picked in the editor.
	 *
	 * The editor asks for this when its tab regains focus, so a page that was
	 * published or edited in another tab updates its badge, Publish button and
	 * render warning without a reload.
	 *
	 * @return void
	 */
	public static function page_states() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to check pages.', 'checkflow' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'checkflow_page_states', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has expired. Reload the editor and try again.', 'checkflow' ) ), 403 );
		}
		$raw_ids = isset( $_POST['page_ids'] ) ? (string) wp_unslash( $_POST['page_ids'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each id is cast with absint() below.
		$ids     = array();
		foreach ( explode( ',', $raw_ids ) as $raw_id ) {
			$page_id = absint( trim( $raw_id ) );
			if ( $page_id > 0 && ! in_array( $page_id, $ids, true ) ) {
				$ids[] = $page_id;
			}
			if ( count( $ids ) >= 100 ) {
				break;
			}
		}
		wp_send_json_success( array( 'pages' => self::page_state_rows( $ids ) ) );
	}

	/**
	 * Status and render mode for a list of page ids.
	 *
	 * @param int[] $page_ids Page ids.
	 * @return array<int,array{id:int,state:string,render:string}>
	 */
	protected static function page_state_rows( $page_ids ) {
		$rows = array();
		foreach ( (array) $page_ids as $page_id ) {
			$page_id = (int) $page_id;
			if ( $page_id <= 0 ) {
				continue;
			}
			$page   = get_post( $page_id );
			$status = ( $page && 'page' === $page->post_type && 'trash' !== $page->post_status ) ? $page->post_status : '';
			$rows[] = array(
				'id'     => $page_id,
				'state'  => '' === $status ? '' : ( 'publish' === $status ? 'published' : 'draft' ),
				'render' => '' === $status ? '' : Checkflow_Step::page_render_mode( $page_id ),
			);
		}
		return $rows;
	}

	/**
	 * URL that opens a page in the builder the store uses.
	 *
	 * Elementor and Beaver Builder get their own editor URL. Every other
	 * builder keeps the WordPress edit link, which a builder can replace
	 * through the checkflow_page_builder_url filter.
	 *
	 * @param int  $page_id Page id.
	 * @param bool $fresh   Whether the page was just created for the builder.
	 * @return string
	 */
	protected static function builder_url( $page_id, $fresh = false ) {
		$page_id = (int) $page_id;
		if ( $page_id <= 0 ) {
			return '';
		}
		$url     = '';
		$created = $fresh || (bool) get_post_meta( $page_id, '_checkflow_builder_page', true );
		if ( class_exists( '\Elementor\Plugin' ) && ( $created || 'builder' === get_post_meta( $page_id, '_elementor_edit_mode', true ) ) ) {
			$url = admin_url( 'post.php?post=' . $page_id . '&action=elementor' );
		} elseif ( class_exists( 'FLBuilderModel' ) && method_exists( 'FLBuilderModel', 'get_edit_url' ) && ( $created || get_post_meta( $page_id, '_fl_builder_enabled', true ) ) ) {
			$url = (string) FLBuilderModel::get_edit_url( $page_id );
		}
		if ( '' === $url ) {
			$url = (string) get_edit_post_link( $page_id, 'raw' );
		}
		if ( '' === $url ) {
			$url = admin_url( 'post.php?post=' . $page_id . '&action=edit' );
		}
		return (string) esc_url_raw( apply_filters( 'checkflow_page_builder_url', $url, $page_id ) );
	}

	/**
	 * Warning shown when a selected builder page cannot render the step.
	 *
	 * @param int                 $page_id Page id.
	 * @param Checkflow_Step|null $step    Step.
	 * @return string Empty when the page can render the step.
	 */
	protected static function page_render_warning( $page_id, $step = null ) {
		$page_id = (int) $page_id;
		$page    = $page_id > 0 ? get_post( $page_id ) : null;
		if ( ! $page || 'page' !== $page->post_type || 'trash' === $page->post_status ) {
			return '';
		}
		$type = $step ? (string) $step->type : '';
		if ( Checkflow_Step::page_renders_step( $page_id, $type ) ) {
			return '';
		}
		if ( 'checkout' === $type ) {
			return __( 'This page contains neither [checkflow_step] nor the WooCommerce checkout form, so the step will not render on it.', 'checkflow' );
		}
		return __( 'This page does not contain [checkflow_step], so the step will not render on it.', 'checkflow' );
	}

	/**
	 * Page options shared by every step and variant selector in an editor render.
	 *
	 * @return array<int,array{id:int,title:string,url:string,state:string,render:string}>
	 */
	protected static function editor_page_options() {
		if ( null !== self::$page_options ) {
			return self::$page_options;
		}
		self::$page_options = array();
		$pages = get_pages(
			array(
				'post_status'  => array( 'publish', 'draft', 'pending', 'private' ),
				'hierarchical' => true,
				'sort_column'  => 'post_title',
				'sort_order'   => 'ASC',
			)
		);
		foreach ( (array) $pages as $page ) {
			if ( ! $page instanceof WP_Post ) {
				continue;
			}
			self::$page_options[] = array(
				'id'    => (int) $page->ID,
				'title' => '' !== (string) $page->post_title ? (string) $page->post_title : sprintf(
					/* translators: %d page id */
					__( '(no title) #%d', 'checkflow' ),
					(int) $page->ID
				),
				'url'    => self::builder_url( (int) $page->ID ),
				'state'  => 'publish' === $page->post_status ? 'published' : 'draft',
				'render' => Checkflow_Step::page_render_mode( (int) $page->ID ),
			);
		}
		return self::$page_options;
	}

	/**
	 * Page selector with drafts included and the builder URL on every option.
	 *
	 * @param string $name       Field name.
	 * @param int    $selected   Selected page id.
	 * @param string $none_label Label for the no-page option.
	 * @return string
	 */
	protected static function page_select( $name, $selected, $none_label ) {
		$selected = (int) $selected;
		$html     = '<select name="' . esc_attr( $name ) . '" class="checkflow-page-select" data-builder-page-select>';
		$html    .= '<option value="0" data-builder-url="" data-builder-state="" data-builder-render="">' . esc_html( $none_label ) . '</option>';
		foreach ( self::editor_page_options() as $page ) {
			$html .= '<option value="' . esc_attr( (string) $page['id'] ) . '" data-builder-url="' . esc_url( $page['url'] ) . '" data-builder-state="' . esc_attr( $page['state'] ) . '" data-builder-render="' . esc_attr( $page['render'] ) . '"' . selected( $selected, $page['id'], false ) . '>' . esc_html( $page['title'] ) . '</option>';
		}
		$html .= '</select>';
		return $html;
	}

	/**
	 * Test the unsaved rules from the editor against the current request.
	 *
	 * The rules are evaluated exactly as they would be on the storefront, with
	 * the values the visitor would have now. This is AJAX and not a form submit
	 * because the merchant wants an answer, not a saved funnel.
	 *
	 * @return void
	 */
	public static function test_rule() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to test rules.', 'checkflow' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'checkflow_test_rule', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has expired. Reload the editor and try again.', 'checkflow' ) ), 403 );
		}

		$raw = isset( $_POST['rules'] ) ? (string) wp_unslash( $_POST['rules'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Decoded and validated by Checkflow_Conditions::validate() below.
		if ( '' === trim( $raw ) ) {
			wp_send_json_error( array( 'message' => __( 'Add a rule first.', 'checkflow' ) ) );
		}
		if ( strlen( $raw ) > 20000 ) {
			wp_send_json_error( array( 'message' => __( 'These rules are too large to test.', 'checkflow' ) ) );
		}

		$rules = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $rules ) ) {
			wp_send_json_error( array( 'message' => __( 'The rules are not valid JSON.', 'checkflow' ) ) );
		}
		$valid = Checkflow_Conditions::validate( $rules );
		if ( is_wp_error( $valid ) ) {
			wp_send_json_error( array( 'message' => $valid->get_error_message() ) );
		}

		// The context already carries the store-wide segments, so the editor
		// and the storefront resolve `segment.<id>` the same way.
		$context = Checkflow_Conditions::context();

		$values = array();
		foreach ( self::rule_sources( $rules ) as $source ) {
			if ( 0 === strpos( $source, 'segment.' ) ) {
				continue;
			}
			$value            = Checkflow_Conditions::value( $source, $context );
			$values[ $source ] = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : ( null === $value ? '' : (string) $value );
		}

		wp_send_json_success(
			array(
				'matched' => (bool) Checkflow_Conditions::evaluate( $rules, $context ),
				'values'  => $values,
			)
		);
	}

	/**
	 * Write A/B variants for a step through the configured AI endpoint.
	 *
	 * The editor sends the copy it has on screen, so unsaved edits are the
	 * input. Nothing is stored here: the answer goes back as JSON and the
	 * editor adds it as variant rows, which the normal save then keeps.
	 *
	 * @return void
	 */
	public static function ai_copy() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to write copy.', 'checkflow' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'checkflow_ai_copy', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has expired. Reload the editor and try again.', 'checkflow' ) ), 403 );
		}

		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$body  = isset( $_POST['body'] ) ? wp_kses_post( wp_unslash( $_POST['body'] ) ) : '';
		$type  = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : 'custom';
		$count = isset( $_POST['count'] ) ? (int) $_POST['count'] : 2;

		$result = Checkflow_Copy::variants( $title, $body, $type, $count );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success( array( 'variants' => $result ) );
	}

	/**
	 * Sources a rule set reads, for the editor's test values.
	 *
	 * @param mixed $rules Rule set.
	 * @return string[]
	 */
	protected static function rule_sources( $rules ) {
		$sources = array();
		if ( ! is_array( $rules ) ) {
			return $sources;
		}
		if ( isset( $rules['source'] ) && is_string( $rules['source'] ) ) {
			$sources[] = $rules['source'];
		}
		foreach ( $rules as $value ) {
			if ( is_array( $value ) ) {
				$sources = array_merge( $sources, self::rule_sources( $value ) );
			}
		}
		return array_values( array_unique( $sources ) );
	}

	/**
	 * Funnel list / editor router.
	 *
	 * @return void
	 */
	public static function screen_funnels() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::notice();
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'edit' === $view ) {
			self::screen_editor();
			return;
		}
		$funnels = Checkflow_Repository::all();
		?>
		<div class="wrap checkflow-admin">
			<?php echo self::wireframe_sprite(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<h1 class="checkflow-title">
				<span class="dashicons dashicons-networking" aria-hidden="true"></span>
				<?php esc_html_e( 'Funnels', 'checkflow' ); ?>
				<a href="<?php echo esc_url( checkflow_admin_url( array( 'view' => 'edit' ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add funnel', 'checkflow' ); ?></a>
			</h1>
			<p class="description"><?php esc_html_e( 'A funnel is a journey of steps: a landing page and form, or cart → checkout → thank you, with optional offer steps. Assign any page built with any builder to a step, or let Checkflow render it.', 'checkflow' ); ?></p>

			<?php if ( empty( $funnels ) ) : ?>
				<div class="checkflow-empty">
					<span class="dashicons dashicons-plus-alt" aria-hidden="true"></span>
					<p><?php esc_html_e( 'No funnels yet. Create your first one to build a journey.', 'checkflow' ); ?></p>
				</div>
			<?php else : ?>
				<div class="checkflow-table-wrap">
				<table class="widefat striped checkflow-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Funnel', 'checkflow' ); ?></th>
							<th><?php esc_html_e( 'Steps', 'checkflow' ); ?></th>
							<th><?php esc_html_e( 'Status', 'checkflow' ); ?></th>
							<th><?php esc_html_e( 'Priority', 'checkflow' ); ?></th>
							<th><?php esc_html_e( 'Preview', 'checkflow' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $funnels as $funnel ) : ?>
						<tr>
							<td>
								<strong><a href="<?php echo esc_url( checkflow_admin_url( array( 'view' => 'edit', 'id' => $funnel->id ) ) ); ?>"><?php echo esc_html( $funnel->name ); ?></a></strong>
								<div class="row-actions visible">
									<span class="edit"><a href="<?php echo esc_url( checkflow_admin_url( array( 'view' => 'edit', 'id' => $funnel->id ) ) ); ?>"><?php esc_html_e( 'Edit', 'checkflow' ); ?></a> | </span>
									<span class="stats"><a href="<?php echo esc_url( checkflow_admin_url( array( 'page' => 'checkflow-stats', 'funnel_id' => $funnel->id ) ) ); ?>"><?php esc_html_e( 'Statistics', 'checkflow' ); ?></a> | </span>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="checkflow-inline-form" onsubmit="return confirm(CheckflowAdmin.confirmDelete);">
										<?php wp_nonce_field( 'checkflow_delete_funnel_' . $funnel->id ); ?>
										<input type="hidden" name="action" value="checkflow_delete_funnel">
										<input type="hidden" name="id" value="<?php echo esc_attr( (string) $funnel->id ); ?>">
										<button class="button-link checkflow-danger" type="submit"><?php esc_html_e( 'Delete', 'checkflow' ); ?></button>
									</form>
									<span class="checkflow-mono checkflow-rowslug">/<?php echo esc_html( $funnel->slug ); ?></span>
								</div>
							</td>
							<?php
							$step_items = array();
							foreach ( array_values( $funnel->steps ) as $step ) {
								$step_items[] = array(
									'label' => $step->title ? $step->title : $step->key,
									'icon'  => self::wireframe_key( $step->type ),
								);
							}
							$step_extra  = max( 0, count( $step_items ) - 4 );
							?>
							<td>
								<span class="checkflow-steps-line">
									<?php foreach ( array_slice( $step_items, 0, 4 ) as $step_item ) : ?>
										<span class="checkflow-steps-line__item">
											<?php echo self::wireframe( $step_item['icon'], 'checkflow-wireframe--mini' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											<span><?php echo esc_html( $step_item['label'] ); ?></span>
										</span>
									<?php endforeach; ?>
									<?php if ( $step_extra ) : ?>
										<span class="checkflow-mono"><?php echo esc_html( sprintf( /* translators: %d: number of steps not shown. */ _n( '+%d more step', '+%d more steps', $step_extra, 'checkflow' ), $step_extra ) ); ?></span>
									<?php endif; ?>
								</span>
							</td>
							<td><span class="checkflow-pill checkflow-pill--<?php echo esc_attr( $funnel->status ); ?>"><?php echo esc_html( self::status_label( $funnel->status ) ); ?></span></td>
							<td><?php echo esc_html( (string) $funnel->priority ); ?></td>
							<td><a class="button button-small" target="_blank" rel="noopener" href="<?php echo esc_url( $funnel->url() ); ?>"><?php esc_html_e( 'Open', 'checkflow' ); ?></a></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			<?php endif; ?>

			<div class="checkflow-card">
				<h2><span class="dashicons dashicons-layout" aria-hidden="true"></span> <?php esc_html_e( 'Start from a template', 'checkflow' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Browse built-in starters and any templates from the configured catalogue. Each template creates a new draft funnel with its steps, copy and settings in place.', 'checkflow' ); ?></p>
				<p><a class="button button-primary" href="<?php echo esc_url( checkflow_admin_url( array( 'page' => 'checkflow-templates' ) ) ); ?>"><?php esc_html_e( 'Browse templates', 'checkflow' ); ?></a></p>
			</div>

			<div class="checkflow-card">
				<h2><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Import a funnel', 'checkflow' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
					<?php wp_nonce_field( 'checkflow_import_funnel' ); ?>
					<input type="hidden" name="action" value="checkflow_import_funnel">
					<label><?php esc_html_e( 'Export file (.json)', 'checkflow' ); ?>
						<input type="file" name="checkflow_file" accept="application/json,.json">
					</label>
					<label class="checkflow-textarea"><?php esc_html_e( '…or paste the JSON', 'checkflow' ); ?>
						<textarea name="checkflow_json" rows="4" class="checkflow-mono" placeholder='{"format":1,"funnel":{…},"steps":[…]}'></textarea>
					</label>
					<p class="checkflow-submit"><button class="button button-primary" type="submit"><?php esc_html_e( 'Import as a new draft funnel', 'checkflow' ); ?></button></p>
					<p class="description"><?php esc_html_e( 'An import always creates a new funnel and never takes the cart or checkout override, so it cannot disturb the funnels that are live now. Steps keep their keys and settings; a page that does not exist in this store is dropped and that step falls back to Checkflow’s own rendering.', 'checkflow' ); ?></p>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Template marketplace browser.
	 *
	 * Shows bundled starters, templates registered by add-ons and the configured
	 * remote catalogue in one place, with search, category and source filters.
	 *
	 * @return void
	 */
	public static function screen_templates() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::notice();
		$templates  = Checkflow_Portability::templates();
		$categories = Checkflow_Portability::categories( $templates );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$search   = isset( $_GET['templates_search'] ) ? sanitize_text_field( wp_unslash( $_GET['templates_search'] ) ) : '';
		$category = isset( $_GET['templates_category'] ) ? sanitize_text_field( wp_unslash( $_GET['templates_category'] ) ) : '';
		$source   = isset( $_GET['templates_source'] ) ? sanitize_key( wp_unslash( $_GET['templates_source'] ) ) : '';
		$builder  = isset( $_GET['templates_builder'] ) ? sanitize_key( wp_unslash( $_GET['templates_builder'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$sources  = array(
			'bundled'   => Checkflow_Portability::source_label( 'bundled' ),
			'pack'      => Checkflow_Portability::source_label( 'pack' ),
			'catalogue' => Checkflow_Portability::source_label( 'catalogue' ),
		);
		$builders = Checkflow_Portability::builders();
		if ( ! isset( $sources[ $source ] ) ) {
			$source = '';
		}
		if ( ! isset( $builders[ $builder ] ) ) {
			$builder = '';
		}
		if ( ! isset( $categories[ $category ] ) ) {
			$category = '';
		}
		$filtered        = Checkflow_Portability::filter_templates( $templates, $search, $category, $source, $builder );
		$filters_active  = '' !== $search || '' !== $category || '' !== $source || '' !== $builder;
		$clear_url       = checkflow_admin_url( array( 'page' => 'checkflow-templates' ) );
		$settings_url    = checkflow_admin_url( array( 'page' => 'checkflow-settings' ) ) . '#checkflow-set-content';
		$catalogue_url   = trim( (string) checkflow_setting( 'template_catalogue_url', '' ) );
		$catalogue_state = $catalogue_url ? Checkflow_Portability::catalogue_status() : null;
		?>
		<div class="wrap checkflow-admin">
			<?php echo self::wireframe_sprite(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<h1 class="checkflow-title">
				<span class="dashicons dashicons-layout" aria-hidden="true"></span>
				<?php esc_html_e( 'Templates', 'checkflow' ); ?>
			</h1>
			<p class="description"><?php esc_html_e( 'Browse the template library. Each template creates a new draft funnel with its steps, copy and settings in place. Nothing goes live until you publish it.', 'checkflow' ); ?></p>

			<?php if ( '' === $catalogue_url ) : ?>
				<p class="description checkflow-template-catalogue-note">
					<?php esc_html_e( 'Using built-in templates only.', 'checkflow' ); ?>
					<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Add a template catalogue URL in Settings', 'checkflow' ); ?></a>
				</p>
			<?php elseif ( $catalogue_state && 'error' === $catalogue_state['state'] ) : ?>
				<p class="description checkflow-template-catalogue-note checkflow-template-catalogue-note--error">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: catalogue error message */
							__( 'The template catalogue could not be loaded: %s', 'checkflow' ),
							'' !== $catalogue_state['error'] ? $catalogue_state['error'] : __( 'The catalogue could not be loaded.', 'checkflow' )
						)
					);
					?>
					<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Check the catalogue settings', 'checkflow' ); ?></a>
				</p>
			<?php elseif ( $catalogue_state && 'loaded' === $catalogue_state['state'] ) : ?>
				<p class="description checkflow-template-catalogue-note">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of templates in the catalogue */
							_n( 'Catalogue loaded: %s template.', 'Catalogue loaded: %s templates.', $catalogue_state['count'], 'checkflow' ),
							number_format_i18n( $catalogue_state['count'] )
						)
					);
					?>
				</p>
			<?php endif; ?>

			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="checkflow-template-filters">
				<input type="hidden" name="page" value="checkflow-templates">
				<label><?php esc_html_e( 'Search templates', 'checkflow' ); ?>
					<input type="search" name="templates_search" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Name, step or tag', 'checkflow' ); ?>">
				</label>
				<label><?php esc_html_e( 'Category', 'checkflow' ); ?>
					<select name="templates_category">
						<option value=""><?php esc_html_e( 'All categories', 'checkflow' ); ?></option>
						<?php foreach ( $categories as $category_row ) : ?>
							<option value="<?php echo esc_attr( $category_row['key'] ); ?>" <?php selected( $category, $category_row['key'] ); ?>>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: category label, 2: number of templates */
										__( '%1$s (%2$s)', 'checkflow' ),
										$category_row['label'],
										number_format_i18n( $category_row['count'] )
									)
								);
								?>
							</option>
						<?php endforeach; ?>
					</select>
				</label>
				<label><?php esc_html_e( 'Source', 'checkflow' ); ?>
					<select name="templates_source">
						<option value=""><?php esc_html_e( 'All sources', 'checkflow' ); ?></option>
						<?php foreach ( $sources as $source_key => $source_label ) : ?>
							<option value="<?php echo esc_attr( $source_key ); ?>" <?php selected( $source, $source_key ); ?>><?php echo esc_html( $source_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label><?php esc_html_e( 'Page builder', 'checkflow' ); ?>
					<select name="templates_builder">
						<option value=""><?php esc_html_e( 'All page builders', 'checkflow' ); ?></option>
						<?php foreach ( $builders as $builder_key => $builder_label ) : ?>
							<option value="<?php echo esc_attr( $builder_key ); ?>" <?php selected( $builder, $builder_key ); ?>><?php echo esc_html( $builder_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<p class="checkflow-template-filters__actions">
					<button class="button" type="submit"><?php esc_html_e( 'Filter', 'checkflow' ); ?></button>
					<?php if ( $filters_active ) : ?>
						<a class="button-link" href="<?php echo esc_url( $clear_url ); ?>"><?php esc_html_e( 'Clear filters', 'checkflow' ); ?></a>
					<?php endif; ?>
				</p>
			</form>

			<p class="checkflow-template-count">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: templates shown, 2: templates in the whole library */
						__( 'Showing %1$s of %2$s templates.', 'checkflow' ),
						number_format_i18n( count( $filtered ) ),
						number_format_i18n( count( $templates ) )
					)
				);
				?>
			</p>

			<?php if ( $filtered ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'checkflow_import_funnel' ); ?>
					<input type="hidden" name="action" value="checkflow_import_funnel">
					<div class="checkflow-grid checkflow-template-grid">
						<?php foreach ( $filtered as $template_id => $template ) : ?>
							<?php
							$template_source = isset( $template['source'] ) ? (string) $template['source'] : 'bundled';
							?>
							<div class="checkflow-template">
								<?php echo self::template_thumbnail( $template ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<h3><?php echo esc_html( isset( $template['label'] ) ? $template['label'] : $template_id ); ?></h3>
								<p class="checkflow-template-meta">
									<span class="checkflow-pill"><?php echo esc_html( Checkflow_Portability::template_category_label( $template ) ); ?></span>
									<span class="checkflow-pill"><?php echo esc_html( Checkflow_Portability::source_label( $template_source ) ); ?></span>
								</p>
								<p class="description"><?php echo esc_html( isset( $template['description'] ) ? $template['description'] : '' ); ?></p>
								<p class="checkflow-mono"><?php echo esc_html( self::template_steps( $template ) ); ?></p>
								<?php if ( ! empty( $template['tags'] ) && is_array( $template['tags'] ) ) : ?>
									<p class="checkflow-template-tags"><?php echo esc_html( implode( ', ', array_map( 'strval', $template['tags'] ) ) ); ?></p>
								<?php endif; ?>
								<?php $template_builders = Checkflow_Portability::template_builders( $template ); ?>
								<p class="checkflow-template-builders">
									<span class="checkflow-template-builders__label"><?php esc_html_e( 'Works with', 'checkflow' ); ?></span>
									<?php foreach ( $template_builders as $builder_key ) : ?>
										<?php $builder_label = Checkflow_Portability::builder_label( $builder_key ); ?>
										<span class="checkflow-builder-badge checkflow-builder-badge--<?php echo esc_attr( $builder_key ); ?>" title="<?php echo esc_attr( $builder_label ); ?>">
											<?php echo self::builder_icon( $builder_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											<span class="screen-reader-text"><?php echo esc_html( $builder_label ); ?></span>
										</span>
									<?php endforeach; ?>
								</p>
								<p class="checkflow-template__actions">
									<a class="button" href="<?php echo esc_url( Checkflow_Portability::preview_url( $template_id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Preview', 'checkflow' ); ?></a>
									<button class="button" type="submit" name="checkflow_template" value="<?php echo esc_attr( $template_id ); ?>"><?php esc_html_e( 'Use this template', 'checkflow' ); ?></button>
								</p>
							</div>
						<?php endforeach; ?>
					</div>
				</form>
			<?php else : ?>
				<div class="checkflow-empty">
					<span class="dashicons dashicons-search" aria-hidden="true"></span>
					<p><?php esc_html_e( 'No templates match these filters.', 'checkflow' ); ?></p>
					<p><a class="button" href="<?php echo esc_url( $clear_url ); ?>"><?php esc_html_e( 'Clear filters', 'checkflow' ); ?></a></p>
				</div>
			<?php endif; ?>

			<p class="description">
				<a href="<?php echo esc_url( checkflow_admin_url( array( 'page' => 'checkflow' ) ) ); ?>"><?php esc_html_e( 'Back to funnels', 'checkflow' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * One-line journey preview for a starter template.
	 *
	 * @param array $template Template definition.
	 * @return string
	 */
	protected static function template_steps( $template ) {
		$rows = isset( $template['steps'] ) ? (array) $template['steps'] : array();
		$out  = array();
		foreach ( $rows as $step ) {
			if ( is_array( $step ) && ! empty( $step['title'] ) ) {
				$out[] = $step['title'];
			}
		}
							return implode( ' → ', $out );
	}

	/**
	 * Wireframe icons used for step and template thumbnails.
	 *
	 * Every icon is an 80×104 portrait page drawing with thin 1.5 strokes
	 * and no colour of its own: the wrapper SVG draws it with
	 * `stroke="currentColor"` and no fill, so one icon is one colour and
	 * scales with its container.
	 *
	 * @return array<string,string> Inner SVG markup keyed by icon name.
	 */
	protected static function wireframes() {
		static $icons = null;
		if ( null !== $icons ) {
			return $icons;
		}
		$frame = '<rect x="8" y="5" width="64" height="94" rx="6"/><path d="M8 17h64"/><circle cx="14" cy="11" r="1.1" fill="currentColor" stroke="none"/><circle cx="18.5" cy="11" r="1.1" fill="currentColor" stroke="none"/><circle cx="23" cy="11" r="1.1" fill="currentColor" stroke="none"/><rect x="34" y="8.5" width="30" height="5" rx="2.5"/>';
		$icons = array(
			'cart'      => $frame . '<rect x="12" y="22" width="16" height="16" rx="2"/><path d="M15 34l4-8 3 4.5 2-2.5 3 6"/><path d="M34 26h22M34 31h14"/><rect x="34" y="36" width="26" height="7" rx="2"/><path d="M38 39.5h4M52 39.5h4M54 37.5v4"/><rect x="12" y="44" width="16" height="16" rx="2"/><path d="M15 56l4-8 3 4.5 2-2.5 3 6"/><path d="M34 48h22M34 53h14"/><rect x="34" y="58" width="26" height="7" rx="2"/><path d="M38 61.5h4M52 61.5h4M54 59.5v4"/><path d="M12 69h56"/><path d="M12 75h24M52 75h16M12 81h20M52 81h16"/><rect x="20" y="87" width="40" height="8" rx="3"/><path d="M35 91h10"/>',
			'checkout'  => $frame . '<path d="M12 23h14M42 23h18"/><rect x="12" y="27" width="26" height="8" rx="2"/><rect x="42" y="27" width="26" height="8" rx="2"/><path d="M12 41h20"/><rect x="12" y="45" width="56" height="8" rx="2"/><rect x="12" y="58" width="26" height="8" rx="2"/><rect x="42" y="58" width="26" height="8" rx="2"/><rect x="12" y="71" width="34" height="14" rx="2"/><path d="M12 75h34M17 80h8"/><rect x="50" y="71" width="18" height="14" rx="2"/><path d="M54 75h10M54 79.5h7"/><rect x="12" y="89" width="56" height="8" rx="3"/><path d="M34 93h12"/>',
			'thankyou'  => $frame . '<circle cx="40" cy="33" r="11"/><path d="M35 33l3.5 3.5L46 29.5"/><path d="M24 51h32M28 57h24"/><rect x="12" y="63" width="56" height="20" rx="2"/><path d="M17 68h20M52 68h11M17 73h16M52 73h11M17 78h22M52 78h11"/><rect x="22" y="88" width="36" height="8" rx="3"/><path d="M34 92h12"/>',
			'offer'     => $frame . '<rect x="12" y="22" width="56" height="13" rx="2"/><path d="M17 26.5h16M17 31h10"/><circle cx="60" cy="28.5" r="2.5"/><rect x="12" y="40" width="24" height="24" rx="2"/><path d="M15 60l6-11 4 6 3-4 4 9"/><path d="M42 43h18M42 49h24M42 55h14"/><rect x="42" y="58" width="18" height="7" rx="2"/><rect x="12" y="70" width="26" height="10" rx="3"/><path d="M20 75l3 3 6-6"/><rect x="42" y="70" width="26" height="10" rx="3"/><path d="M52 75h8"/><circle cx="17" cy="92" r="3"/><path d="M17 90.5V92l1.5 1M25 92h28"/>',
			'upsell'    => $frame . '<rect x="20" y="22" width="40" height="9" rx="4.5"/><path d="M31 26.5h18"/><rect x="16" y="36" width="48" height="30" rx="2"/><rect x="20" y="40" width="16" height="16" rx="1.5"/><path d="M23 52l3-6 2.5 3.5 2-2 2.5 4.5"/><path d="M40 43h20M40 49h14"/><rect x="40" y="54" width="14" height="7" rx="2"/><circle cx="62" cy="64" r="5"/><path d="M62 66.5v-5M59.5 63.5L62 61l2.5 2.5"/><rect x="12" y="74" width="34" height="9" rx="3"/><path d="M22 78.5h14"/><rect x="50" y="74" width="18" height="9" rx="3"/><path d="M56 78.5h6"/><path d="M24 92h32"/>',
			'downsell'  => $frame . '<rect x="20" y="22" width="40" height="9" rx="4.5"/><path d="M32 26.5h16"/><rect x="16" y="36" width="48" height="30" rx="2"/><rect x="20" y="40" width="16" height="16" rx="1.5"/><path d="M23 52l3-6 2.5 3.5 2-2 2.5 4.5"/><path d="M40 43h20M40 49h14"/><path d="M40 54h10" stroke-dasharray="2 2"/><rect x="40" y="56" width="14" height="7" rx="2"/><circle cx="62" cy="64" r="5"/><path d="M62 61.5v5M59.5 64L62 66.5l2.5-2.5"/><rect x="12" y="74" width="34" height="9" rx="3"/><path d="M22 78.5h14"/><rect x="50" y="74" width="18" height="9" rx="3"/><path d="M56 78.5h6"/><path d="M22 92h36"/>',
			'crosssell' => $frame . '<path d="M16 24h24"/><rect x="10" y="32" width="26" height="34" rx="2"/><rect x="13" y="35" width="20" height="16" rx="1.5"/><path d="M15.5 48l3.5-6 2.5 3.5 2-2.5 3 5"/><path d="M13 56h16M13 61h10"/><rect x="44" y="32" width="26" height="34" rx="2"/><rect x="47" y="35" width="20" height="16" rx="1.5"/><path d="M49.5 48l3.5-6 2.5 3.5 2-2.5 3 5"/><path d="M47 56h16M47 61h10"/><circle cx="40" cy="49" r="5"/><path d="M40 46.5v5M37.5 49h5"/><rect x="14" y="76" width="52" height="10" rx="3"/><path d="M32 81h16"/><path d="M20 93h40"/>',
			'bump'      => $frame . '<path d="M14 24h20"/><rect x="10" y="30" width="60" height="26" rx="2"/><rect x="15" y="38" width="9" height="9" rx="2"/><path d="M17.2 42.2l2 2 3-3.2"/><rect x="29" y="35" width="16" height="16" rx="1.5"/><path d="M32 47l3-6 2.5 3.5 2-2 2.5 4.5"/><path d="M50 40h14M50 45h10M50 51h8"/><path d="M10 62h60"/><path d="M14 69h20M54 69h10"/><rect x="10" y="78" width="60" height="11" rx="3"/><path d="M29 83.5h6M32 80.5v6M43 83.5h9"/><path d="M24 95h32"/>',
			'login'     => $frame . '<rect x="22" y="21" width="36" height="56" rx="6"/><path d="M35 26h10"/><rect x="32" y="35" width="16" height="13" rx="3"/><path d="M35.5 35v-2.8a4.5 4.5 0 0 1 9 0V35"/><circle cx="40" cy="41" r="1.5"/><path d="M40 42.5V45"/><rect x="24.5" y="55" width="6" height="8" rx="1.5"/><rect x="33" y="55" width="6" height="8" rx="1.5"/><rect x="41.5" y="55" width="6" height="8" rx="1.5"/><rect x="50" y="55" width="6" height="8" rx="1.5"/><path d="M35 68h10"/><path d="M27 84h26"/><rect x="26" y="89" width="28" height="7" rx="3.5"/>',
			'landing'   => $frame . '<path d="M12 25h34M12 31h24"/><rect x="12" y="38" width="24" height="18" rx="2"/><path d="M15 52l5-7 3 4 3-3 4 6"/><circle cx="44" cy="42" r="1.5"/><path d="M49 42h18"/><circle cx="44" cy="48" r="1.5"/><path d="M49 48h14"/><circle cx="44" cy="54" r="1.5"/><path d="M49 54h16"/><rect x="12" y="63" width="56" height="8" rx="2"/><path d="M16 67h18"/><rect x="12" y="75" width="56" height="8" rx="2"/><path d="M16 79h24"/><rect x="12" y="87" width="26" height="8" rx="3"/><path d="M20 91h10"/><path d="M44 91h16"/>',
			'custom'    => $frame . '<rect x="12" y="22" width="56" height="9" rx="2"/><path d="M16 26.5h16"/><circle cx="60" cy="26.5" r="1.5"/><path d="M14 38h30M14 43h44M14 48h36"/><rect x="12" y="55" width="26" height="18" rx="2"/><path d="M16 69l4-6 3 4 2-2 4 4"/><rect x="42" y="55" width="26" height="18" rx="2"/><path d="M46 69l4-6 3 4 2-2 4 4"/><rect x="12" y="79" width="56" height="10" rx="2"/><path d="M36 84h8"/><path d="M14 94h18M38 94h12"/>',
		);
		return $icons;
	}

	/**
	 * Pick the wireframe icon for a step type or commerce piece.
	 *
	 * Built-in step types map to their own icon. Upsell, downsell, cross-sell,
	 * order bump and common aliases map as well, and any other add-on step
	 * type falls back to the generic page wireframe.
	 *
	 * @param string $type Step type or icon name.
	 * @return string Icon key.
	 */
	protected static function wireframe_key( $type ) {
		$key     = str_replace( array( '-', ' ' ), '_', strtolower( trim( (string) $type ) ) );
		$aliases = array(
			'thank_you'          => 'thankyou',
			'thanks'             => 'thankyou',
			'thank_you_page'     => 'thankyou',
			'order_bump'         => 'bump',
			'bumps'              => 'bump',
			'up_sell'            => 'upsell',
			'down_sell'          => 'downsell',
			'cross_sell'         => 'crosssell',
			'cross_sells'        => 'crosssell',
			'offer_page'         => 'offer',
			'landing_page'       => 'landing',
			'form'               => 'landing',
			'form_page'          => 'landing',
			'login_verification' => 'login',
		);
		if ( isset( $aliases[ $key ] ) ) {
			$key = $aliases[ $key ];
		}
		$symbols = self::wireframes();
		return isset( $symbols[ $key ] ) ? $key : 'custom';
	}

	/**
	 * Readable label for a type or commerce piece in a thumbnail title.
	 *
	 * @param string $type Step type or icon key.
	 * @return string
	 */
	protected static function type_label( $type ) {
		$types = self::step_types();
		if ( isset( $types[ $type ] ) ) {
			return $types[ $type ];
		}
		$labels = array(
			'bump'      => __( 'Order bump', 'checkflow' ),
			'upsell'    => __( 'Upsell', 'checkflow' ),
			'downsell'  => __( 'Downsell', 'checkflow' ),
			'crosssell' => __( 'Cross-sell', 'checkflow' ),
		);
		$key = self::wireframe_key( $type );
		if ( isset( $labels[ $key ] ) ) {
			return $labels[ $key ];
		}
		return ucwords( str_replace( array( '_', '-' ), ' ', (string) $type ) );
	}

	/**
	 * Page builder badge icons, keyed by builder.
	 *
	 * Each icon is a 24×24 inline mark drawn with currentColor, so the badge
	 * CSS decides the colour and the mark stays sharp at any size.
	 *
	 * @return array<string,string> Inner SVG markup keyed by builder key.
	 */
	protected static function builder_icons() {
		return array(
			'block-editor'   => '<path d="M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z"/>',
			'elementor'      => '<rect x="4" y="4" width="3" height="16" rx="1"/><rect x="9" y="4" width="11" height="3" rx="1"/><rect x="9" y="10.5" width="8" height="3" rx="1"/><rect x="9" y="17" width="11" height="3" rx="1"/>',
			'divi'           => '<path d="M5 4h6.5a8 8 0 0 1 0 16H5V4Zm4 4v8h2.5a4 4 0 0 0 0-8H9Z"/>',
			'bricks'         => '<path d="M3 3h8v5H3zM13 3h8v5h-8zM1 10h5v5H1zM8 10h8v5H8zM18 10h5v5h-5zM3 17h8v4H3zM13 17h8v4h-8z"/>',
			'beaver-builder' => '<path d="M5 3h8a4 4 0 0 1 2 7.5A4.5 4.5 0 0 1 13 19H5V3Zm4 4v3h4a1.5 1.5 0 0 0 0-3h-4Zm0 6v3h4.5a1.5 1.5 0 0 0 0-3H9Z"/>',
		);
	}

	/**
	 * Inline SVG icon for one page builder badge.
	 *
	 * @param string $key Builder key.
	 * @return string
	 */
	protected static function builder_icon( $key ) {
		$icons = self::builder_icons();
		if ( ! isset( $icons[ $key ] ) ) {
			return '';
		}
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true" focusable="false">' . $icons[ $key ] . '</svg>';
	}

	/**
	 * Inline SVG for one wireframe icon.
	 *
	 * @param string $key Icon key.
	 * @return string
	 */
	protected static function wireframe_svg( $key ) {
		$symbols = self::wireframes();
		$key     = isset( $symbols[ $key ] ) ? (string) $key : 'custom';
		return '<svg viewBox="0 0 80 104" preserveAspectRatio="xMidYMid meet" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><use href="#checkflow-wire-' . esc_attr( $key ) . '"></use></svg>';
	}

	/**
	 * White-background wireframe tile.
	 *
	 * @param string $key         Icon key.
	 * @param string $extra_class Extra CSS class.
	 * @return string
	 */
	protected static function wireframe( $key, $extra_class = '' ) {
		$symbols = self::wireframes();
		$key     = isset( $symbols[ $key ] ) ? (string) $key : 'custom';
		$classes = 'checkflow-wireframe' . ( '' !== $extra_class ? ' ' . $extra_class : '' );
		return '<span class="' . esc_attr( $classes ) . '" data-wireframe="' . esc_attr( $key ) . '" aria-hidden="true">' . self::wireframe_svg( $key ) . '</span>';
	}

	/**
	 * Hidden SVG sprite with every wireframe symbol, printed once per screen.
	 *
	 * @return string
	 */
	protected static function wireframe_sprite() {
		$out = '<svg class="checkflow-wireframes" xmlns="http://www.w3.org/2000/svg" width="0" height="0" aria-hidden="true" focusable="false">';
		foreach ( self::wireframes() as $key => $markup ) {
			$out .= '<symbol id="checkflow-wire-' . esc_attr( $key ) . '" viewBox="0 0 80 104">' . $markup . '</symbol>';
		}
		return $out . '</svg>';
	}

	/**
	 * Wireframe icon key for each step type, localized for the editor script.
	 *
	 * @return array<string,string>
	 */
	protected static function step_icon_map() {
		$map = array();
		foreach ( array_keys( self::step_types() ) as $type ) {
			$map[ $type ] = self::wireframe_key( $type );
		}
		return $map;
	}

	/**
	 * Wireframe strip shown at the top of a template card.
	 *
	 * Draws one tile per step in order, plus a tile for an order bump or offer
	 * configured on the step, so templates using those pieces show them too.
	 *
	 * @param array $template Template definition.
	 * @return string
	 */
	protected static function template_thumbnail( $template ) {
		$rows  = isset( $template['steps'] ) && is_array( $template['steps'] ) ? $template['steps'] : array();
		$tiles = array();
		foreach ( $rows as $step ) {
			if ( ! is_array( $step ) ) {
				continue;
			}
			$type    = isset( $step['type'] ) ? (string) $step['type'] : 'custom';
			$tiles[] = array(
				'key'   => self::wireframe_key( $type ),
				'label' => self::type_label( $type ),
			);
			$settings = isset( $step['settings'] ) && is_array( $step['settings'] ) ? $step['settings'] : array();
			if ( ! empty( $settings['bumps'] ) && is_array( $settings['bumps'] ) ) {
				$tiles[] = array(
					'key'   => 'bump',
					'label' => self::type_label( 'bump' ),
				);
			}
			if ( ! empty( $settings['offers'] ) && is_array( $settings['offers'] ) ) {
				foreach ( array_slice( $settings['offers'], 0, 3 ) as $offer ) {
					$offer_type = is_array( $offer ) && isset( $offer['type'] ) ? (string) $offer['type'] : '';
					$key        = '' !== $offer_type ? self::wireframe_key( $offer_type ) : 'offer';
					if ( ! in_array( $key, array( 'offer', 'upsell', 'downsell', 'crosssell' ), true ) ) {
						$key = 'offer';
					}
					$tiles[] = array(
						'key'   => $key,
						'label' => self::type_label( $key ),
					);
				}
			}
		}
		if ( empty( $tiles ) ) {
			return '';
		}
		$out = '<div class="checkflow-template-thumb">';
		foreach ( $tiles as $tile ) {
			$out .= '<span class="checkflow-wireframe-tile"><span class="checkflow-wireframe-tile__label">' . esc_html( $tile['label'] ) . '</span><span class="checkflow-wireframe checkflow-wireframe--template" title="' . esc_attr( $tile['label'] ) . '">' . self::wireframe_svg( $tile['key'] ) . '</span></span>';
		}
		return $out . '</div>';
	}

	/**
	 * Readable label for a funnel status.
	 *
	 * The stored value stays the machine key; only the interface says "Live"
	 * so the list, the editor and the pickers never disagree on wording.
	 *
	 * @param string $status Stored status.
	 * @return string
	 */
	protected static function status_label( $status ) {
		$labels = array(
			'active'   => __( 'Live', 'checkflow' ),
			'draft'    => __( 'Draft', 'checkflow' ),
			'archived' => __( 'Archived', 'checkflow' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	/**
	 * Pill class for a health status.
	 *
	 * Health talks in pass/warn/fail while the pill colours are named after
	 * funnel statuses. The mapping lives here so the table and the summary
	 * above it can never drift apart.
	 *
	 * @param string $status Health status.
	 * @return string
	 */
	protected static function health_pill_class( $status ) {
		$map = array(
			'pass' => 'active',
			'warn' => 'draft',
			'fail' => 'archived',
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : 'draft';
	}

	/**
	 * Funnel editor.
	 *
	 * @return void
	 */
	/**
	 * Funnel editor: the Journey workspace, funnel settings and the flow view.
	 *
	 * The form holds every step, so saving always writes the whole journey.
	 * A step that is not selected is hidden with a class rather than removed,
	 * which keeps its fields in the POST and keeps switching panes lossless.
	 *
	 * @return void
	 */
	protected static function screen_editor() {
		$id     = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$funnel = $id ? Checkflow_Repository::get( $id ) : null;
		$auth   = $funnel ? Checkflow_Auth::config( $funnel ) : Checkflow_Auth::config( new Checkflow_Funnel() );
		$steps  = $funnel ? array_values( $funnel->steps ) : array();
		$keys   = $funnel ? array_keys( $funnel->steps ) : array();

		self::$editor_steps     = $steps;
		self::$editor_funnel    = $funnel;
		self::$source_catalogue = self::build_source_catalogue( $steps );
		self::$page_options     = null;

		$entry = $funnel ? (string) $funnel->setting( 'entry_step', '' ) : '';
		$start       = $funnel ? $funnel->entry_step() : null;
		$types       = self::step_types();

		// The funnels that replace the WooCommerce checkout and cart right now.
		// Saving this funnel with a takeover on reassigns it, so name the funnel
		// that loses the assignment before anything is written.
		$owner      = Checkflow_Repository::override_funnel();
		$owner      = ( $owner && ( ! $funnel || $owner->id !== $funnel->id ) ) ? $owner : null;
		$cart_owner = Checkflow_Repository::cart_override_funnel();
		$cart_owner = ( $cart_owner && ( ! $funnel || $cart_owner->id !== $funnel->id ) ) ? $cart_owner : null;

		$is_login_wall     = $funnel && Checkflow_Auth::required( $funnel );
		$has_checkout_step = $funnel && (bool) $funnel->step_of_type( 'checkout' );
		$has_cart_step     = $funnel && (bool) $funnel->step_of_type( 'cart' );
		// A funnel with no cart or checkout step has nothing for WooCommerce to
		// take over, so its journey rail should not suggest a takeover.
		$has_checkout_flow = $has_cart_step || $has_checkout_step;
		// Only a funnel with a real Checkout step can replace the WooCommerce
		// checkout; a cart step alone must not make the takeover look available.
		$takeover          = $funnel && $has_checkout_step && $funnel->overrides( 'checkout' );
		$cart_takeover     = $funnel && $has_cart_step && $funnel->overrides( 'cart' );
		$live              = $funnel && 'active' === $funnel->status;

		$export_url = $funnel ? wp_nonce_url( admin_url( 'admin-post.php?action=checkflow_export_funnel&id=' . (int) $funnel->id ), 'checkflow_export_funnel_' . (int) $funnel->id ) : '';
		$test_url   = $funnel ? $funnel->url( '', checkflow_preview_args() ) : '';
		?>
		<div class="wrap checkflow-admin checkflow-journey" id="checkflow-journey">
			<?php echo self::wireframe_sprite(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<div class="checkflow-journey__top">
				<a class="checkflow-journey__back" href="<?php echo esc_url( checkflow_admin_url() ); ?>">&larr; <?php esc_html_e( 'All funnels', 'checkflow' ); ?></a>
				<span class="checkflow-journey__crumb"><?php esc_html_e( 'Funnel editor', 'checkflow' ); ?></span>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="checkflow-journey__form" id="checkflow-editor" data-journey-form>
				<?php wp_nonce_field( 'checkflow_save_funnel' ); ?>
				<input type="hidden" name="action" value="checkflow_save_funnel">
				<input type="hidden" name="funnel_id" value="<?php echo esc_attr( (string) ( $funnel ? $funnel->id : 0 ) ); ?>">

				<header class="checkflow-journey__header">
					<div class="checkflow-journey__identity">
						<h1 class="checkflow-journey__name" data-funnel-name><?php echo esc_html( $funnel && $funnel->name ? $funnel->name : __( 'New funnel', 'checkflow' ) ); ?></h1>
						<div class="checkflow-journey__statusline">
							<span class="checkflow-pill checkflow-pill--<?php echo esc_attr( $funnel ? $funnel->status : 'draft' ); ?>"><?php echo esc_html( self::status_label( $funnel ? $funnel->status : 'draft' ) ); ?></span>
							<?php if ( $takeover ) : ?>
								<span class="checkflow-pill checkflow-pill--override"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php esc_html_e( 'Controls WooCommerce checkout', 'checkflow' ); ?></span>
							<?php elseif ( $has_checkout_step ) : ?>
								<span class="checkflow-pill checkflow-pill--muted"><?php esc_html_e( 'WooCommerce checkout unchanged', 'checkflow' ); ?></span>
							<?php endif; ?>
							<span class="checkflow-savestate" data-save-state data-state="saved" aria-live="polite"><?php esc_html_e( 'Saved', 'checkflow' ); ?></span>
						</div>
					</div>
					<div class="checkflow-journey__actions">
						<?php if ( $test_url && $start ) : ?>
							<a class="button" target="_blank" rel="noopener" href="<?php echo esc_url( $test_url ); ?>"><?php esc_html_e( 'Test saved journey', 'checkflow' ); ?></a>
						<?php endif; ?>
						<button type="submit" class="button button-primary checkflow-save" data-save-button><?php esc_html_e( 'Save changes', 'checkflow' ); ?></button>
					</div>
				</header>
				<p class="checkflow-journey__savenote" data-save-note>
					<?php
					if ( $live && $takeover ) {
						esc_html_e( 'This funnel is live: saving applies to the WooCommerce checkout immediately.', 'checkflow' );
					} elseif ( $live && $has_checkout_flow ) {
						esc_html_e( 'This funnel is active but does not replace WooCommerce checkout. Saving updates the funnel only.', 'checkflow' );
					} elseif ( $live ) {
						esc_html_e( 'This funnel is live. Saving updates the funnel only.', 'checkflow' );
					} elseif ( $has_checkout_flow ) {
						esc_html_e( 'This funnel is not live. Saving stores your changes without touching checkout.', 'checkflow' );
					} else {
						esc_html_e( 'This funnel is not live. Saving stores your changes.', 'checkflow' );
					}
					?>
				</p>

				<nav class="checkflow-journey__tabs" aria-label="<?php esc_attr_e( 'Funnel editor', 'checkflow' ); ?>">
					<div class="checkflow-tabs" role="tablist">
						<button type="button" class="checkflow-tabs__tab is-active" role="tab" id="checkflow-tab-journey" aria-controls="checkflow-pane-journey" aria-selected="true" data-journey-nav="journey"><?php esc_html_e( 'Journey', 'checkflow' ); ?></button>
						<button type="button" class="checkflow-tabs__tab" role="tab" id="checkflow-tab-settings" aria-controls="checkflow-pane-settings" aria-selected="false" data-journey-nav="settings"><?php esc_html_e( 'Funnel settings', 'checkflow' ); ?></button>
					</div>
					<div class="checkflow-journey__tools">
						<button type="button" class="button" data-journey-nav="flow" aria-expanded="false"><?php esc_html_e( 'View flow', 'checkflow' ); ?></button>
						<?php if ( $export_url ) : ?>
							<details class="checkflow-menu">
								<summary class="button"><?php esc_html_e( 'More', 'checkflow' ); ?></summary>
								<div class="checkflow-menu__list">
									<a href="<?php echo esc_url( $export_url ); ?>"><?php esc_html_e( 'Export JSON', 'checkflow' ); ?></a>
									<a href="<?php echo esc_url( checkflow_admin_url( array( 'page' => 'checkflow-health' ) ) ); ?>"><?php esc_html_e( 'Health', 'checkflow' ); ?></a>
									<a href="<?php echo esc_url( checkflow_admin_url( array( 'page' => 'checkflow-stats', 'funnel_id' => $funnel->id ) ) ); ?>"><?php esc_html_e( 'Statistics', 'checkflow' ); ?></a>
								</div>
							</details>
						<?php endif; ?>
					</div>
				</nav>

				<div class="checkflow-journey__errors" data-journey-errors role="alert" hidden>
					<h2><?php esc_html_e( 'Fix these before saving', 'checkflow' ); ?></h2>
					<ul data-journey-error-list></ul>
				</div>

				<p class="checkflow-journey__notice" data-journey-notice role="status" aria-live="polite" hidden></p>

				<div class="checkflow-journey__panes">
					<section class="checkflow-pane" id="checkflow-pane-journey" role="tabpanel" aria-labelledby="checkflow-tab-journey" data-journey-pane="journey">
						<div class="checkflow-journey__workspace">
							<aside class="checkflow-journey__rail" aria-label="<?php esc_attr_e( 'Journey steps', 'checkflow' ); ?>">
								<div class="checkflow-journey__railhead">
									<p class="checkflow-label"><?php esc_html_e( 'Journey', 'checkflow' ); ?></p>
									<p class="checkflow-journey__start" data-start-note>
										<?php
										if ( $start ) {
											printf(
												/* translators: %s step name */
												esc_html__( 'Customers start at %s.', 'checkflow' ),
												'<strong data-start-name>' . esc_html( self::step_name( $start, $types ) ) . '</strong>'
											);
										} else {
											esc_html_e( 'Add the first step to decide where the journey starts.', 'checkflow' );
										}
										?>
									</p>
									<?php if ( $takeover ) : ?>
										<p class="checkflow-journey__takeover">
											<span class="dashicons dashicons-cart" aria-hidden="true"></span>
											<?php esc_html_e( 'This funnel replaces the WooCommerce checkout page.', 'checkflow' ); ?>
										</p>
									<?php elseif ( $cart_takeover ) : ?>
										<p class="checkflow-journey__takeover">
											<span class="dashicons dashicons-cart" aria-hidden="true"></span>
											<?php esc_html_e( 'This funnel replaces the WooCommerce cart page.', 'checkflow' ); ?>
										</p>
									<?php elseif ( $has_checkout_flow ) : ?>
										<p class="checkflow-journey__takeover checkflow-journey__takeover--off">
											<?php esc_html_e( 'WooCommerce still shows its own cart and checkout.', 'checkflow' ); ?>
											<a href="#" data-journey-nav="settings"><?php esc_html_e( 'Set up takeover', 'checkflow' ); ?></a>
										</p>
									<?php endif; ?>
								</div>

								<ol class="checkflow-journeylist" id="checkflow-journeylist">
									<?php
									$position = 0;
									foreach ( $steps as $step ) {
										$route = self::routing_state( $funnel, $step, $types );
										?>
										<li class="checkflow-journeylist__item">
											<button type="button" class="checkflow-journeylist__button<?php echo 0 === $position ? ' is-active' : ''; ?>" data-step-select="<?php echo esc_attr( (string) $position ); ?>" <?php echo 0 === $position ? 'aria-current="step"' : ''; ?>>
												<span class="checkflow-journeylist__index"><?php echo esc_html( (string) ( $position + 1 ) ); ?></span>
												<span class="checkflow-journeylist__text">
													<span class="checkflow-journeylist__name"><?php echo esc_html( self::step_name( $step, $types ) ); ?></span>
													<span class="checkflow-journeylist__meta"><?php echo esc_html( isset( $types[ $step->type ] ) ? $types[ $step->type ] : $step->type ); ?> &middot; <?php echo esc_html( $route['label'] ); ?></span>
												</span>
												<?php if ( $start && $start->key === $step->key ) : ?>
													<span class="checkflow-journeylist__badge"><?php esc_html_e( 'Start', 'checkflow' ); ?></span>
												<?php endif; ?>
												<?php if ( 'broken' === $route['state'] ) : ?>
													<span class="dashicons dashicons-warning checkflow-journeylist__warn" aria-hidden="true" title="<?php echo esc_attr( $route['label'] ); ?>"></span>
												<?php elseif ( 'auto' === $route['state'] && '' !== $route['warning'] ) : ?>
													<span class="checkflow-journeylist__order" title="<?php echo esc_attr( $route['warning'] ); ?>"><?php esc_html_e( 'List order', 'checkflow' ); ?></span>
												<?php endif; ?>
											</button>
										</li>
										<?php
										$position++;
									}
									?>
								</ol>

								<button type="button" class="button checkflow-journey__add" id="checkflow-add-step">
									<span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add step', 'checkflow' ); ?>
								</button>
								<p class="description"><?php esc_html_e( 'The order here is the journey. Drag a step to reorder it, use the arrow buttons in a step, or focus a step and press Alt + ↑ / Alt + ↓.', 'checkflow' ); ?></p>
							</aside>

							<div class="checkflow-journey__main">
								<div class="checkflow-journey__mainhead">
									<button type="button" class="button-link checkflow-journey__mobileback" data-journey-back>
										<span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span> <?php esc_html_e( 'Back to journey', 'checkflow' ); ?>
									</button>
									<h2 class="checkflow-journey__editing">
										<?php esc_html_e( 'Step settings', 'checkflow' ); ?>
										<span data-panel-heading></span>
									</h2>
								</div>

								<div id="checkflow-steps">
									<?php
									$position = 0;
									foreach ( $steps as $step ) {
										self::step_card( $position, $step );
										$position++;
									}
									?>
								</div>

								<div class="checkflow-hidden-template" aria-hidden="true">
									<?php self::step_card( '__i__', null ); ?>
								</div>

								<?php if ( empty( $steps ) ) : ?>
									<p class="checkflow-journey__empty"><?php esc_html_e( 'No steps yet. Add your first step to build the journey.', 'checkflow' ); ?></p>
								<?php endif; ?>
							</div>
						</div>
					</section>

					<section class="checkflow-pane" id="checkflow-pane-settings" role="tabpanel" aria-labelledby="checkflow-tab-settings" data-journey-pane="settings">
						<div class="checkflow-card">
							<h2><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span> <?php esc_html_e( 'General', 'checkflow' ); ?></h2>
							<div class="checkflow-grid">
								<label><?php esc_html_e( 'Name', 'checkflow' ); ?>
									<input type="text" name="name" value="<?php echo esc_attr( $funnel ? $funnel->name : '' ); ?>" data-funnel-name-input>
								</label>
								<label><?php esc_html_e( 'Slug', 'checkflow' ); ?>
									<input type="text" name="slug" value="<?php echo esc_attr( $funnel ? $funnel->slug : '' ); ?>" placeholder="main">
									<span class="checkflow-hint"><?php esc_html_e( 'The web address of this funnel.', 'checkflow' ); ?></span>
								</label>
								<label><?php esc_html_e( 'Status', 'checkflow' ); ?>
									<select name="status">
										<?php foreach ( array( 'active', 'draft', 'archived' ) as $status ) : ?>
											<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $funnel ? $funnel->status : 'active', $status ); ?>><?php echo esc_html( self::status_label( $status ) ); ?></option>
										<?php endforeach; ?>
									</select>
									<span class="checkflow-hint"><?php esc_html_e( 'Only Live funnels are served to shoppers.', 'checkflow' ); ?></span>
								</label>
								<label><?php esc_html_e( 'Priority', 'checkflow' ); ?>
									<input type="number" name="priority" value="<?php echo esc_attr( (string) ( $funnel ? $funnel->priority : 10 ) ); ?>">
									<span class="checkflow-hint"><?php esc_html_e( 'When funnels compete, the lowest number wins.', 'checkflow' ); ?></span>
								</label>
								<label><?php esc_html_e( 'Customers start at', 'checkflow' ); ?>
									<?php echo self::step_select( 'entry_step', $entry, __( '— First step in the list —', 'checkflow' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									<span class="checkflow-hint"><?php esc_html_e( 'The first screen a shopper sees.', 'checkflow' ); ?></span>
								</label>
								<label><?php esc_html_e( 'Page layout', 'checkflow' ); ?>
									<select name="settings[page_layout]">
										<option value=""><?php esc_html_e( 'Default', 'checkflow' ); ?></option>
										<?php foreach ( Checkflow_Portability::page_layouts() as $layout_key => $layout_label ) : ?>
											<option value="<?php echo esc_attr( $layout_key ); ?>" <?php selected( $funnel ? (string) $funnel->setting( 'page_layout', '' ) : '', $layout_key ); ?>><?php echo esc_html( $layout_label ); ?></option>
										<?php endforeach; ?>
									</select>
									<span class="checkflow-hint"><?php esc_html_e( 'Sets the full-width page shell for Checkflow-rendered steps.', 'checkflow' ); ?></span>
								</label>
							</div>
							<?php if ( $has_checkout_step ) : ?>
								<p class="description"><?php esc_html_e( 'Priority also decides which funnel replaces the WooCommerce checkout when several are live.', 'checkflow' ); ?></p>
							<?php endif; ?>
							<label class="checkflow-switch"><input type="hidden" name="settings[progress]" value="0"><input type="checkbox" name="settings[progress]" value="1" <?php checked( $funnel ? $funnel->setting( 'progress', 1 ) : 1 ); ?>><span></span><?php esc_html_e( 'Show the journey progress bar', 'checkflow' ); ?></label>
						</div>

						<?php // The checkout takeover card and its pill belong to a real Checkout step; a Cart step alone never shows them. ?>
						<?php if ( $has_checkout_step ) : ?>
						<div class="checkflow-card">
							<h2><span class="dashicons dashicons-cart" aria-hidden="true"></span> <?php esc_html_e( 'WooCommerce checkout', 'checkflow' ); ?></h2>
							<p class="checkflow-takeoverstate">
								<?php if ( $takeover ) : ?>
									<span class="checkflow-pill checkflow-pill--active"><?php esc_html_e( 'This funnel replaces checkout', 'checkflow' ); ?></span>
									<?php esc_html_e( 'Shoppers who reach the checkout page stay inside this funnel. The checkout step is served from its own URL too.', 'checkflow' ); ?>
								<?php else : ?>
									<span class="checkflow-pill checkflow-pill--muted"><?php esc_html_e( 'WooCommerce reaches its own checkout', 'checkflow' ); ?></span>
									<?php if ( $owner ) : ?>
										<?php
										printf(
											/* translators: %s funnel name */
											esc_html__( '“%s” currently replaces checkout for this store.', 'checkflow' ),
											esc_html( $owner->name )
										);
										?>
									<?php endif; ?>
								<?php endif; ?>
							</p>
							<?php // The hidden "0" makes an unticked box post a value, so a missing field means the control was not rendered at all. ?>
							<label class="checkflow-switch"><input type="hidden" name="settings[override_checkout]" value="0"><input type="checkbox" name="settings[override_checkout]" value="1" <?php checked( $takeover ); ?> data-takeover><span></span><?php esc_html_e( 'Replace the WooCommerce checkout page with this funnel', 'checkflow' ); ?></label>
							<p class="description"><?php esc_html_e( 'Only one funnel can replace checkout at a time. Turning this on takes the assignment away from the funnel named above; its checkout step then lives at the native /checkout/ URL instead of the funnel slug. Turning it off restores the WooCommerce checkout.', 'checkflow' ); ?></p>
							<?php if ( $owner ) : ?>
								<label class="checkflow-switch checkflow-switch--confirm" data-takeover-confirm hidden>
									<input type="checkbox" name="settings[confirm_takeover]" value="1" data-takeover-confirm-input><span></span>
									<?php
									printf(
										/* translators: %s funnel name */
										esc_html__( 'Take the checkout takeover away from “%s”', 'checkflow' ),
										esc_html( $owner->name )
									);
									?>
								</label>
							<?php endif; ?>
						</div>
						<?php endif; ?>

						<?php if ( $has_cart_step ) : ?>
						<div class="checkflow-card">
							<h2><span class="dashicons dashicons-cart" aria-hidden="true"></span> <?php esc_html_e( 'WooCommerce cart', 'checkflow' ); ?></h2>
							<p class="checkflow-takeoverstate">
								<?php if ( $cart_takeover ) : ?>
									<span class="checkflow-pill checkflow-pill--active"><?php esc_html_e( 'This funnel replaces the cart', 'checkflow' ); ?></span>
									<?php esc_html_e( 'Shoppers who open the WooCommerce cart page stay inside this funnel. The cart step is served from the native /cart/ URL.', 'checkflow' ); ?>
								<?php else : ?>
									<span class="checkflow-pill checkflow-pill--muted"><?php esc_html_e( 'WooCommerce reaches its own cart', 'checkflow' ); ?></span>
									<?php if ( $cart_owner ) : ?>
										<?php
										printf(
											/* translators: %s funnel name */
											esc_html__( '“%s” currently replaces the cart for this store.', 'checkflow' ),
											esc_html( $cart_owner->name )
										);
										?>
									<?php endif; ?>
								<?php endif; ?>
							</p>
							<label class="checkflow-switch"><input type="hidden" name="settings[override_cart]" value="0"><input type="checkbox" name="settings[override_cart]" value="1" <?php checked( $cart_takeover ); ?> data-cart-takeover><span></span><?php echo $has_checkout_step ? esc_html__( 'Replace the WooCommerce cart page too', 'checkflow' ) : esc_html__( 'Replace the WooCommerce cart page with this funnel', 'checkflow' ); ?></label>
							<p class="description"><?php esc_html_e( 'Only one funnel can replace the cart at a time. Turning this on takes the assignment away from the funnel named above; its cart step then lives at the native /cart/ URL instead of the funnel slug. Turning it off restores the WooCommerce cart.', 'checkflow' ); ?></p>
							<?php if ( $cart_owner ) : ?>
								<label class="checkflow-switch checkflow-switch--confirm" data-cart-takeover-confirm hidden>
									<input type="checkbox" name="settings[confirm_cart_takeover]" value="1" data-cart-takeover-confirm-input><span></span>
									<?php
									printf(
										/* translators: %s funnel name */
										esc_html__( 'Take the cart takeover away from “%s”', 'checkflow' ),
										esc_html( $cart_owner->name )
									);
									?>
								</label>
							<?php endif; ?>
						</div>
						<?php endif; ?>

						<div class="checkflow-card">
							<h2><span class="dashicons dashicons-lock" aria-hidden="true"></span> <?php esc_html_e( 'Customer sign-in', 'checkflow' ); ?></h2>
							<div class="checkflow-grid">
								<label><?php esc_html_e( 'Shoppers may', 'checkflow' ); ?>
									<select name="auth[mode]">
										<option value="guest" <?php selected( $auth['mode'], 'guest' ); ?>><?php esc_html_e( 'Guests continue without signing in', 'checkflow' ); ?></option>
										<option value="optional" <?php selected( $auth['mode'], 'optional' ); ?>><?php esc_html_e( 'Offer sign-in, guests still allowed', 'checkflow' ); ?></option>
										<option value="required" <?php selected( $auth['mode'], 'required' ); ?>><?php esc_html_e( 'Require sign-in first', 'checkflow' ); ?></option>
									</select>
								</label>
								<?php if ( $has_checkout_step ) : ?>
									<label><?php esc_html_e( 'Email at checkout', 'checkflow' ); ?>
										<select name="auth[email_policy]">
											<option value="optional" <?php selected( $auth['email_policy'], 'optional' ); ?>><?php esc_html_e( 'Ask for an email address', 'checkflow' ); ?></option>
											<option value="discouraged" <?php selected( $auth['email_policy'], 'discouraged' ); ?>><?php esc_html_e( 'Hide the email field, generate an address', 'checkflow' ); ?></option>
										</select>
									</label>
								<?php endif; ?>
							</div>
							<?php if ( $has_checkout_step ) : ?>
								<p class="checkflow-guidance">
									<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
									<span>
										<?php esc_html_e( 'This policy only fills in an email address when the checkout step did not collect one.', 'checkflow' ); ?>
									</span>
								</p>
								<details class="checkflow-more">
									<summary><?php esc_html_e( 'How generated addresses work', 'checkflow' ); ?></summary>
									<p class="description"><?php esc_html_e( 'The Checkout step’s own email field settings run first. A generated address uses the phone number, or “guest” plus random digits, followed by the guest email domain in Checkflow → Settings. Order and account emails go to that address, so the shopper never receives them. If you hide the email field on the checkout step but keep “Ask for an email address” here, no address is generated and WooCommerce rejects the order for a missing email.', 'checkflow' ); ?></p>
								</details>
							<?php endif; ?>
							<?php if ( $is_login_wall ) : ?>
								<p class="description"><?php esc_html_e( 'Right now shoppers must sign in first, so the journey starts at the sign-in screen.', 'checkflow' ); ?></p>
							<?php endif; ?>
							<p class="checkflow-label"><?php esc_html_e( 'Sign-in methods', 'checkflow' ); ?></p>
							<div class="checkflow-providers">
								<?php // A marker, because “no provider ticked” and “this group was not on screen” both post nothing the save can see. ?>
								<input type="hidden" name="auth[providers_posted]" value="1">
								<?php foreach ( Checkflow_Auth::providers() as $key => $provider ) : ?>
									<label class="checkflow-provider">
										<input type="checkbox" name="auth[providers][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $auth['providers'], true ) ); ?>>
										<span class="dashicons <?php echo esc_attr( $provider['icon'] ); ?>" aria-hidden="true"></span>
										<strong><?php echo esc_html( $provider['label'] ); ?></strong>
										<small><?php echo esc_html( $provider['desc'] ); ?></small>
									</label>
								<?php endforeach; ?>
							</div>
							<label class="checkflow-switch"><input type="hidden" name="auth[require_verified_phone]" value="0"><input type="checkbox" name="auth[require_verified_phone]" value="1" <?php checked( ! empty( $auth['require_verified_phone'] ) ); ?>><span></span><?php esc_html_e( 'Require a verified phone number, not just any account', 'checkflow' ); ?></label>
							<p class="description"><?php esc_html_e( 'Phone codes and sign-in providers are configured in Checkflow → Settings. A provider you tick here does nothing until its keys are saved there.', 'checkflow' ); ?> <a href="<?php echo esc_url( checkflow_admin_url( array( 'page' => 'checkflow-settings' ) ) ); ?>"><?php esc_html_e( 'Open provider setup', 'checkflow' ); ?></a></p>
						</div>

						<p class="checkflow-submit">
							<button type="submit" class="button button-primary button-hero" data-save-button><?php esc_html_e( 'Save changes', 'checkflow' ); ?></button>
							<a class="button" href="<?php echo esc_url( checkflow_admin_url() ); ?>"><?php esc_html_e( 'All funnels', 'checkflow' ); ?></a>
						</p>
					</section>

					<section class="checkflow-flowpanel" data-journey-pane="flow" aria-label="<?php esc_attr_e( 'Funnel flow', 'checkflow' ); ?>">
						<div class="checkflow-card checkflow-flow-card">
							<div class="checkflow-flow__head">
								<h2><span class="dashicons dashicons-share-alt2" aria-hidden="true"></span> <?php esc_html_e( 'Flow', 'checkflow' ); ?></h2>
								<div class="checkflow-flow__tools">
									<button type="button" class="button" data-flow-action="layout"><?php esc_html_e( 'Auto-arrange', 'checkflow' ); ?></button>
									<button type="button" class="button" data-flow-action="add"><?php esc_html_e( 'Add step', 'checkflow' ); ?></button>
									<button type="button" class="button" data-journey-nav="journey"><?php esc_html_e( 'Back to journey', 'checkflow' ); ?></button>
									<span class="description"><?php esc_html_e( 'The boxes follow the journey from the start step, and each one says where the shopper goes next. Drag a box to move that step in the journey list: the boxes then follow the new order, and the list decides every route that follows it. Cart stays before checkout and before thank you, so a move that would break that order is refused. Drag from the dot on a box onto another step to change where it goes, or drop it on a later step to choose between linking past the steps in between and skipping one when a rule matches. Double-click a line to remove it. Keyboard: focus a box and press Alt+↑ or Alt+↓ to move that step, Enter then Enter on the next step to link it, and Delete to remove its link.', 'checkflow' ); ?></span>
								</div>
							</div>
							<div class="checkflow-flow__key">
								<p class="checkflow-flow__summary" data-flow-summary></p>
								<ul class="checkflow-flow__legend">
									<li><span class="checkflow-flow__swatch is-start" aria-hidden="true"></span><?php esc_html_e( 'Start step', 'checkflow' ); ?></li>
									<li><span class="checkflow-flow__swatch is-set" aria-hidden="true"></span><?php esc_html_e( 'Goes where you set it', 'checkflow' ); ?></li>
									<li><span class="checkflow-flow__swatch is-list" aria-hidden="true"></span><?php esc_html_e( 'Goes to the next step in the list', 'checkflow' ); ?></li>
									<li><span class="checkflow-flow__swatch is-skip" aria-hidden="true"></span><?php esc_html_e( 'Skipped when a rule matches', 'checkflow' ); ?></li>
									<li><span class="checkflow-flow__swatch is-branch" aria-hidden="true"></span><?php esc_html_e( 'Branch', 'checkflow' ); ?></li>
								</ul>
							</div>
							<div class="checkflow-flow" id="checkflow-flow" tabindex="0" role="application" aria-label="<?php esc_attr_e( 'Funnel flow diagram', 'checkflow' ); ?>"></div>
							<p class="description checkflow-flow__touchhint"><?php esc_html_e( 'On a touch screen: drag a card to move it, and pan the diagram with one finger on the empty background.', 'checkflow' ); ?></p>
							<p class="checkflow-flow__status" id="checkflow-flow-status" aria-live="polite"></p>
							<div class="checkflow-flow__notes" data-flow-notes role="status" aria-live="polite" hidden></div>
						</div>
					</section>
				</div>
			</form>

			<datalist id="checkflow-step-keys">
				<?php foreach ( $keys as $key ) : ?><option value="<?php echo esc_attr( $key ); ?>"></option><?php endforeach; ?>
			</datalist>
			<datalist id="checkflow-source-keys">
				<?php foreach ( array_keys( Checkflow_Conditions::sources() ) as $source_key ) : ?><option value="<?php echo esc_attr( $source_key ); ?>"></option><?php endforeach; ?>
				<option value="data.email"></option>
				<option value="data.plan"></option>
				<option value="data.company"></option>
				<option value="billing_company"></option>
				<option value="billing_state"></option>
			</datalist>
			<datalist id="checkflow-target-keys">
				<?php foreach ( array_merge( array_keys( Checkflow_Rules::gateway_choices() ), array_keys( Checkflow_Rules::shipping_choices() ) ) as $target_key ) : ?><option value="<?php echo esc_attr( $target_key ); ?>"></option><?php endforeach; ?>
			</datalist>
		</div>
		<?php
	}
	/**
	 * Everything a condition can test, grouped for the picker.
	 *
	 * The first groups are the answers the funnel itself collects, labelled
	 * with the step that collects them, so authors pick a field by name instead
	 * of remembering its machine key. Built-in sources (cart, customer, geo,
	 * request, time, order) follow.
	 *
	 * @param Checkflow_Step[] $steps Funnel steps.
	 * @return array
	 */
	protected static function build_source_catalogue( $steps ) {
		$groups = array();
		$add    = function ( $group, $group_label, $source, $label, $type = 'text', $options = array() ) use ( &$groups ) {
			if ( ! isset( $groups[ $group ] ) ) {
				$groups[ $group ] = array( 'label' => $group_label, 'sources' => array() );
			}
			$groups[ $group ]['sources'][ $source ] = array( 'label' => $label, 'type' => $type, 'options' => $options );
		};

		foreach ( $steps as $step ) {
			$fields = isset( $step->settings['form_fields'] ) && is_array( $step->settings['form_fields'] ) ? $step->settings['form_fields'] : array();
			foreach ( $fields as $field ) {
				$name = isset( $field['name'] ) ? sanitize_key( (string) $field['name'] ) : '';
				if ( ! $name ) {
					continue;
				}
				$options = array();
				if ( ! empty( $field['options'] ) && is_string( $field['options'] ) ) {
					foreach ( preg_split( '/\r\n|\r|\n/', $field['options'] ) as $line ) {
						$line = trim( $line );
						if ( '' === $line ) {
							continue;
						}
						$parts = array_map( 'trim', explode( '|', $line ) );
						$options[ isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : $parts[0] ] = $parts[0];
					}
				}
				$label = isset( $field['label'] ) && '' !== (string) $field['label'] ? (string) $field['label'] : $name;
				$add(
					'step:' . $step->key,
					/* translators: %s step title */
					sprintf( __( 'Answers · %s', 'checkflow' ), $step->title ? $step->title : $step->key ),
					'data.' . $name,
					$label,
					isset( $field['type'] ) ? (string) $field['type'] : 'text',
					$options
				);
			}
		}

		$countries = array();
		if ( function_exists( 'WC' ) && WC()->countries ) {
			$countries = (array) WC()->countries->get_countries();
		}
		foreach ( Checkflow_Fields::known_fields() as $key => $label ) {
			$options = in_array( $key, array( 'billing_country', 'shipping_country' ), true ) ? $countries : array();
			$add( 'checkout', __( 'Checkout fields', 'checkflow' ), 'data.' . $key, $label, $options ? 'select' : 'text', $options );
		}

		$prefix_labels = array(
			'cart'     => __( 'Cart', 'checkflow' ),
			'customer' => __( 'Customer', 'checkflow' ),
			'geo'      => __( 'Location', 'checkflow' ),
			'request'  => __( 'Request', 'checkflow' ),
			'time'     => __( 'Time', 'checkflow' ),
			'order'    => __( 'Order', 'checkflow' ),
			'step'     => __( 'Current step', 'checkflow' ),
			'funnel'   => __( 'Funnel', 'checkflow' ),
			'visitor'  => __( 'Traffic', 'checkflow' ),
		);
		foreach ( Checkflow_Conditions::sources() as $source => $meta ) {
			$parts  = explode( '.', $source );
			$prefix = $parts[0];
			$type   = isset( $meta['type'] ) ? (string) $meta['type'] : 'text';
			$option_list = array();
			if ( 'bool' === $type ) {
				$option_list = array( '1' => __( 'Yes', 'checkflow' ), '0' => __( 'No', 'checkflow' ) );
			} elseif ( 'geo.country' === $source && $countries ) {
				$option_list = $countries;
			}
			$add(
				'builtin:' . $prefix,
				isset( $prefix_labels[ $prefix ] ) ? $prefix_labels[ $prefix ] : ucfirst( $prefix ),
				$source,
				isset( $meta['label'] ) ? $meta['label'] : $source,
				$type,
				$option_list
			);
		}

		foreach ( array( 'email', 'phone', 'name', 'plan', 'company' ) as $common ) {
			$add( 'common', __( 'Answers', 'checkflow' ), 'data.' . $common, 'data.' . $common );
		}

		return $groups;
	}

	/**
	 * Source picker for one condition.
	 *
	 * @param string $name   Field name prefix.
	 * @param string $source Stored source.
	 * @return string
	 */
	protected static function source_select( $name, $source ) {
		// Segments sit in their own group, so one store-wide definition is
		// offered next to the step's own fields in every rule picker.
		$catalogue   = self::$source_catalogue;
		$segments    = Checkflow_Segments::sources();
		$catalogue[] = array( 'label' => __( 'Audience segments', 'checkflow' ), 'sources' => $segments );
		$known = false;
		foreach ( $catalogue as $group ) {
			if ( isset( $group['sources'][ $source ] ) ) {
				$known = true;
				break;
			}
		}
		ob_start();
		?>
		<select class="checkflow-condition__source" name="<?php echo esc_attr( $name ); ?>[source]" data-condition-source>
			<option value=""><?php esc_html_e( '— Pick a field or value —', 'checkflow' ); ?></option>
			<?php foreach ( $catalogue as $group ) : ?>
			<optgroup label="<?php echo esc_attr( $group['label'] ); ?>">
					<?php foreach ( $group['sources'] as $key => $meta ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"
							data-type="<?php echo esc_attr( $meta['type'] ); ?>"
							data-options="<?php echo esc_attr( $meta['options'] ? (string) wp_json_encode( $meta['options'] ) : '' ); ?>"
							<?php selected( $source, $key ); ?>><?php echo esc_html( $meta['label'] ); ?></option>
					<?php endforeach; ?>
				</optgroup>
			<?php endforeach; ?>
			<option value="__custom" <?php selected( ! $known && '' !== $source ); ?>><?php esc_html_e( 'Custom key…', 'checkflow' ); ?></option>
		</select>
		<input type="text" class="checkflow-mono checkflow-condition__custom" name="<?php echo esc_attr( $name ); ?>[source_custom]" value="<?php echo esc_attr( $known ? '' : $source ); ?>" placeholder="data.plan" <?php echo $known ? 'hidden' : ''; ?>>
		<?php
		return ob_get_clean();
	}

	/**
	 * Operator + value controls shared by every condition row.
	 *
	 * @param string $name Field name prefix.
	 * @param array  $rule Rule values.
	 * @return string
	 */
	protected static function condition_controls( $name, $rule ) {
		$operator = isset( $rule['operator'] ) ? (string) $rule['operator'] : 'is';
		$value    = isset( $rule['value'] ) ? $rule['value'] : '';
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_map( 'strval', $value ) );
		}
		ob_start();
		?>
		<label class="checkflow-condition__op">
			<span class="screen-reader-text"><?php esc_html_e( 'Comparison', 'checkflow' ); ?></span>
			<select name="<?php echo esc_attr( $name ); ?>[operator]" data-condition-operator>
				<?php foreach ( Checkflow_Conditions::operators() as $op_key => $op_label ) : ?>
					<option value="<?php echo esc_attr( $op_key ); ?>" <?php selected( $operator, $op_key ); ?>><?php echo esc_html( $op_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label class="checkflow-condition__value" data-condition-value-wrap>
			<span class="screen-reader-text"><?php esc_html_e( 'Value', 'checkflow' ); ?></span>
			<input type="text" name="<?php echo esc_attr( $name ); ?>[value]" value="<?php echo esc_attr( (string) $value ); ?>" placeholder="<?php esc_attr_e( 'Value', 'checkflow' ); ?>" data-condition-value>
		</label>
		<?php
		return ob_get_clean();
	}

	/**
	 * Step picker (next step, branch target, offer target, entry step).
	 *
	 * @param string $name        Field name.
	 * @param string $value       Selected key.
	 * @param string $placeholder Empty option label.
	 * @return string
	 */
	protected static function step_select( $name, $value, $placeholder ) {
		$found = false;
		ob_start();
		?>
		<select name="<?php echo esc_attr( $name ); ?>" class="checkflow-step-select">
			<option value=""><?php echo esc_html( $placeholder ); ?></option>
			<?php foreach ( self::$editor_steps as $step ) : ?>
				<?php $found = $found || $step->key === $value; ?>
				<option value="<?php echo esc_attr( $step->key ); ?>" <?php selected( $value, $step->key ); ?>><?php echo esc_html( $step->title ? $step->title . ' (' . $step->key . ')' : $step->key ); ?></option>
			<?php endforeach; ?>
			<?php if ( '' !== (string) $value && ! $found ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" selected><?php echo esc_html( $value . ' ' . __( '(missing step)', 'checkflow' ) ); ?></option>
			<?php endif; ?>
		</select>
		<?php
		return ob_get_clean();
	}

	/**
	 * Step card markup (also used as the JS template).
	 *
	 * @param int|string           $i    Index.
	 * @param Checkflow_Step|null  $step Step.
	 * @param string[]             $keys Existing step keys.
	 * @return void
	 */
	/**
	 * Step type labels shared by the journey rail, the panel and the diagram.
	 *
	 * @return array<string,string>
	 */
	protected static function step_types() {
		// Built-in types plus whatever an add-on registered, so a plugin's
		// type is selectable and its journeys read like the built-in ones.
		return Checkflow_Step_Types::labels();
	}

	/**
	 * Customer-facing name of a step, falling back to a friendly label.
	 *
	 * @param Checkflow_Step|null $step  Step.
	 * @param array              $types Type labels.
	 * @return string
	 */
	protected static function step_name( $step, $types ) {
		if ( ! $step ) {
			return __( 'New step', 'checkflow' );
		}
		if ( '' !== (string) $step->title ) {
			return (string) $step->title;
		}
		$labels = array(
			'cart'     => __( 'Your cart', 'checkflow' ),
			'checkout' => __( 'Checkout', 'checkflow' ),
			'thankyou' => __( 'Thank you', 'checkflow' ),
			'offer'    => __( 'Offer', 'checkflow' ),
			'login'    => __( 'Sign in', 'checkflow' ),
			'custom'   => __( 'Custom page', 'checkflow' ),
			'landing'  => __( 'Landing page', 'checkflow' ),
		);
		if ( isset( $labels[ $step->type ] ) ) {
			return $labels[ $step->type ];
		}
		if ( isset( $types[ $step->type ] ) ) {
			return $types[ $step->type ];
		}
		return (string) $step->key;
	}

	/**
	 * Where a step sends shoppers next, as the funnel actually routes.
	 *
	 * An empty “next step” follows the list order and the last step ends the
	 * journey, so only those states are described. A stored destination that
	 * no longer exists is reported instead of silently following order.
	 *
	 * @param Checkflow_Funnel|null $funnel Funnel.
	 * @param Checkflow_Step        $step   Step.
	 * @param array                 $types  Type labels.
	 * The `warning` field explains a route the list decides, so the step panel
	 * and the journey list can say the same thing in the same words.
	 *
	 * @return array{state:string,label:string,next:\?Checkflow_Step,warning:string}
	 */
	protected static function routing_state( $funnel, $step, $types ) {
		$next = (string) $step->setting( 'next_step', '' );
		if ( '' !== $next ) {
			$target = $funnel ? $funnel->step( $next ) : null;
							if ( $target ) {
					return array(
						'state'   => 'explicit',
						'label'   => sprintf( /* translators: %s step name */ __( 'Always goes to %s', 'checkflow' ), self::step_name( $target, $types ) ),
						'next'    => $target,
						'warning' => '',
					);
				}
				if ( Checkflow_Funnel::END_ROUTE === $next ) {
					return array(
						'state'   => 'end',
						'label'   => __( 'End of journey', 'checkflow' ),
						'next'    => null,
						'warning' => '',
					);
				}
				return array(
				'state'   => 'broken',
				'label'   => sprintf( /* translators: %s step key */ __( 'Goes to missing step “%s”', 'checkflow' ), $next ),
				'next'    => null,
				'warning' => '',
			);
		}
		$keys = $funnel ? array_keys( $funnel->steps ) : array();
		$pos  = array_search( $step->key, $keys, true );
		if ( false !== $pos && isset( $keys[ $pos + 1 ] ) ) {
			$following      = $funnel->steps[ $keys[ $pos + 1 ] ];
			$following_name = self::step_name( $following, $types );
			return array(
				'state'   => 'auto',
				'label'   => sprintf( /* translators: %s step name */ __( 'Next in order: %s', 'checkflow' ), $following_name ),
				'next'    => $following,
				'warning' => 'thankyou' === $step->type
					? sprintf(
						/* translators: %s step name */
						__( 'This thank-you page continues to “%s” because “Then go to” is empty. Most funnels end here. Pick a step, or move this step to the end of the list.', 'checkflow' ),
						$following_name
					)
					: sprintf(
						/* translators: %s step name */
						__( 'Goes to “%s” because the journey list decides. Reordering the list changes it. Pick a step in “Then go to” to keep it fixed.', 'checkflow' ),
						$following_name
					),
			);
		}
		return array(
			'state'   => 'end',
			'label'   => __( 'End of journey', 'checkflow' ),
			'next'    => null,
			'warning' => '',
		);
	}

	/**
	 * A collapsible editor section.
	 *
	 * @param string $key     Section key.
	 * @param string $icon    Dashicon class, or `wire:{key}` for a wireframe icon.
	 * @param string $title   Section title.
	 * @param string $caption Short summary, empty to hide.
	 * @param string $body    Section markup.
	 * @param bool   $open    Whether the section starts open.
	 * @return string
	 */
	protected static function section( $key, $icon, $title, $caption, $body, $open = false ) {
		$wire_icon = 0 === strpos( (string) $icon, 'wire:' ) ? substr( (string) $icon, 5 ) : '';
		ob_start();
		?>
		<details class="checkflow-section" data-section="<?php echo esc_attr( $key ); ?>" <?php echo $open ? 'open' : ''; ?>>
			<summary>
				<?php if ( '' !== $wire_icon ) : ?>
					<?php echo self::wireframe( $wire_icon, 'checkflow-wireframe--section' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php else : ?>
					<span class="dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
				<?php endif; ?>
				<span class="checkflow-section__title"><?php echo esc_html( $title ); ?></span>
				<?php if ( '' !== (string) $caption ) : ?>
					<small><?php echo esc_html( $caption ); ?></small>
				<?php endif; ?>
			</summary>
			<div class="checkflow-section__body"><?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
		</details>
		<?php
		return ob_get_clean();
	}

	/**
	 * One step panel. The panel is a direct child of #checkflow-steps so the
	 * flow diagram and the drag handles keep working exactly as before.
	 *
	 * Sections the selected step type does not lead with are still rendered,
	 * under “More settings”, so nothing stored on an older funnel is hidden
	 * on a step whose type normally would not show it.
	 *
	 * @param int|string           $i    Step index.
	 * @param Checkflow_Step|null $step Step.
	 * @return void
	 */
	protected static function step_card( $i, $step ) {
		$types      = self::step_types();
		$settings   = $step ? $step->settings : array();
		$type       = $step ? (string) $step->type : 'custom';
		$step_icon  = self::wireframe_key( $type );
		$title      = $step ? (string) $step->title : '';
		$name       = self::step_name( $step, $types );
		$position   = (int) $i;
		$last       = count( self::$editor_steps ) > 0 && $position >= count( self::$editor_steps ) - 1;
		$next_key   = isset( $settings['next_step'] ) ? (string) $settings['next_step'] : '';
		$next_found = false;
		foreach ( self::$editor_steps as $other ) {
			if ( $other->key === $next_key ) {
				$next_found = true;
			}
		}

		$counts = array(
			'conditions' => count( self::rules_to_rows( isset( $settings['conditions'] ) ? $settings['conditions'] : array(), false ) ) + count( self::rules_to_rows( isset( $settings['skip_conditions'] ) ? $settings['skip_conditions'] : array(), false ) ),
			'variants'   => $step ? count( $step->variants ) : 0,
			'bumps'      => isset( $settings['bumps'] ) && is_array( $settings['bumps'] ) ? count( $settings['bumps'] ) : 0,
			'offers'     => isset( $settings['offers'] ) && is_array( $settings['offers'] ) ? count( $settings['offers'] ) : 0,
			'branches'   => isset( $settings['branches'] ) && is_array( $settings['branches'] ) ? count( $settings['branches'] ) : 0,
		);

		$sections = array(
			'content'    => self::section_content( $i, $settings, $type ),
			'fields'     => self::section_fields( $i, $settings ),
			'payment'    => self::section_payment( $i, $settings ),
			'shipping'   => self::section_shipping( $i, $settings ),
			'coupons'    => self::section_coupons( $i, $settings ),
			'bumps'      => self::section_bumps( $i, $settings ),
			'offers'     => self::section_offers( $i, $settings ),
			'forms'      => self::section_forms( $i, $settings ),
			'conditions' => self::section_conditions( $i, $settings ),
			'variants'   => self::section_variants( $i, $step ),
			'triggers'   => self::section_triggers( $i, $settings ),
			'json'       => self::section_json( $i, $settings ),
			'identity'   => self::section_identity( $i, $step ),
		);

		$lead_by_type = array(
			'cart'     => array( 'content', 'bumps' ),
			'checkout' => array( 'fields', 'payment', 'shipping', 'coupons', 'bumps' ),
			'thankyou' => array( 'content', 'offers' ),
			'offer'    => array( 'offers', 'content' ),
			'login'    => array( 'content' ),
			'custom'   => array( 'content', 'forms' ),
			'landing'  => array( 'content', 'forms' ),
		);
		$lead = isset( $lead_by_type[ $type ] ) ? $lead_by_type[ $type ] : array( 'content' );

		// The key field is rendered first so a row template's placeholder
		// input can never be mistaken for the step's own key.
		$rest = array_diff( array_keys( $sections ), $lead, array( 'identity' ) );
		$help = array(
			'cart'     => __( 'Shows the WooCommerce cart, then sends shoppers on. Order bumps can add products before they continue.', 'checkflow' ),
			'checkout' => __( 'Collects the checkout fields. Checkout fields, payment, shipping, coupons and order bumps are edited below and apply to this step only.', 'checkflow' ),
			'thankyou' => __( 'Confirms the order. Lead with the confirmation content and offers; put invoice shortcodes in the content.', 'checkflow' ),
			'offer'    => __( 'Upsell or downsell after the order. Offers choose where the accept and decline buttons go next.', 'checkflow' ),
			'login'    => __( 'Sign-in or phone verification. Settings for providers live under Funnel settings → Customer sign-in.', 'checkflow' ),
			'custom'   => __( 'A page of your own. Pick a WordPress page built with any builder, or write the content below.', 'checkflow' ),
			'landing'  => __( 'A landing or form page. Pick a page, or build the form from the fields in “Buttons & forms”.', 'checkflow' ),
		);
		$rest_caption = array();
		foreach ( array( 'conditions' => __( 'conditions', 'checkflow' ), 'variants' => __( 'variants', 'checkflow' ), 'bumps' => __( 'bumps', 'checkflow' ), 'offers' => __( 'offers', 'checkflow' ), 'branches' => __( 'branches', 'checkflow' ) ) as $key => $label ) {
			if ( ! empty( $counts[ $key ] ) ) {
				$rest_caption[] = $counts[ $key ] . ' ' . $label;
			}
		}
		?>
		<div class="checkflow-card checkflow-step<?php echo 0 === $position ? ' is-active' : ''; ?>" data-index="<?php echo esc_attr( (string) $i ); ?>" data-step-type="<?php echo esc_attr( $type ); ?>">
			<div class="checkflow-step__head">
				<span class="checkflow-step__index"><?php echo is_numeric( $i ) ? esc_html( (string) ( (int) $i + 1 ) ) : '&ndash;'; ?></span>
				<span class="dashicons dashicons-menu checkflow-drag" draggable="true" role="button" tabindex="0" aria-label="<?php esc_attr_e( 'Drag to reorder step, or press Arrow Up or Arrow Down', 'checkflow' ); ?>" title="<?php esc_attr_e( 'Drag to reorder', 'checkflow' ); ?>"></span>
				<span class="checkflow-wireframe checkflow-step__thumb" data-step-thumb data-wireframe="<?php echo esc_attr( $step_icon ); ?>" aria-hidden="true"><?php echo self::wireframe_svg( $step_icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				<strong class="checkflow-step__name" data-panel-name><?php echo esc_html( $name ); ?></strong>
				<span class="checkflow-pill" data-panel-type><?php echo esc_html( isset( $types[ $type ] ) ? $types[ $type ] : $type ); ?></span>
				<span class="checkflow-step__tools">
					<button type="button" class="button-link checkflow-move-step" data-direction="up" title="<?php esc_attr_e( 'Move up', 'checkflow' ); ?>"><span class="dashicons dashicons-arrow-up-alt2" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Move step up', 'checkflow' ); ?></span></button>
					<button type="button" class="button-link checkflow-move-step" data-direction="down" title="<?php esc_attr_e( 'Move down', 'checkflow' ); ?>"><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Move step down', 'checkflow' ); ?></span></button>
					<button type="button" class="button-link checkflow-remove-step" title="<?php esc_attr_e( 'Remove step', 'checkflow' ); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Remove step', 'checkflow' ); ?></span></button>
				</span>
			</div>

			<div class="checkflow-step__primary">
				<label class="checkflow-step__title"><?php esc_html_e( 'Customer-facing title', 'checkflow' ); ?>
					<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][title]" value="<?php echo esc_attr( $title ); ?>" data-checkflow-step-name placeholder="<?php echo esc_attr( $name ); ?>">
				</label>
				<p class="description"><?php esc_html_e( 'Shown in the progress bar, the page heading and the journey list. Keep it short and customer-facing.', 'checkflow' ); ?></p>

				<div class="checkflow-step__meta-row">
					<label><?php esc_html_e( 'Step type', 'checkflow' ); ?>
						<select name="steps[<?php echo esc_attr( (string) $i ); ?>][type]" data-step-type>
							<?php foreach ( $types as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $type, $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<?php
					$page_id      = $step ? (int) $step->page_id : 0;
					$builder_url  = $page_id ? self::builder_url( $page_id ) : '';
					$page_status  = $page_id ? get_post_status( $page_id ) : false;
					$page_state   = ( $page_status && 'trash' !== $page_status ) ? ( 'publish' === $page_status ? 'published' : 'draft' ) : '';
					$page_warning = self::page_render_warning( $page_id, $step );
					?>
					<div class="checkflow-page-field">
						<label><?php esc_html_e( 'Page (any builder, optional)', 'checkflow' ); ?>
							<?php echo self::page_select( 'steps[' . $i . '][page_id]', $page_id, __( '— Rendered by Checkflow —', 'checkflow' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</label>
						<div class="checkflow-page-actions">
							<span class="checkflow-page-state<?php echo '' !== $page_state ? ' checkflow-page-state--' . esc_attr( $page_state ) : ''; ?>" data-page-state<?php echo '' === $page_state ? ' hidden' : ''; ?>><?php echo esc_html( 'published' === $page_state ? __( 'Published', 'checkflow' ) : ( 'draft' === $page_state ? __( 'Draft', 'checkflow' ) : '' ) ); ?></span>
							<a class="button button-small checkflow-open-builder" href="<?php echo esc_url( $builder_url ? $builder_url : '#' ); ?>" target="_blank" rel="noopener" data-open-builder<?php echo '' === $builder_url ? ' hidden' : ''; ?>><?php esc_html_e( 'Open in builder', 'checkflow' ); ?></a>
							<button type="button" class="button button-small checkflow-create-page" data-create-page><?php esc_html_e( 'Create draft page', 'checkflow' ); ?></button>
							<button type="button" class="button button-small checkflow-publish-page" data-publish-page<?php echo 'draft' === $page_state ? '' : ' hidden'; ?>><?php esc_html_e( 'Publish page', 'checkflow' ); ?></button>
							<span class="checkflow-page-status" data-page-status aria-live="polite"></span>
						</div>
						<p class="checkflow-page-warning" data-page-warning<?php echo '' === $page_warning ? ' hidden' : ''; ?>><?php echo esc_html( $page_warning ); ?></p>
						<p class="description"><?php esc_html_e( 'Create a draft page with [checkflow_step], or open the selected page in your builder.', 'checkflow' ); ?></p>
					</div>
				</div>
				<p class="description checkflow-step__typehelp" data-step-typehelp><?php echo esc_html( isset( $help[ $type ] ) ? $help[ $type ] : '' ); ?></p>

				<div class="checkflow-routing">
					<label class="checkflow-routing__pick"><?php esc_html_e( 'Then go to', 'checkflow' ); ?>
						<select name="steps[<?php echo esc_attr( (string) $i ); ?>][next_step]" data-step-next>
							<option value="" <?php selected( '', $next_key ); ?> data-auto-option>
								<?php
								if ( $last ) {
									esc_html_e( 'End of journey (last step)', 'checkflow' );
								} elseif ( isset( self::$editor_steps[ $position + 1 ] ) ) {
									printf(
										/* translators: %s step name */
										esc_html__( 'Next step in order: %s', 'checkflow' ),
										esc_html( self::step_name( self::$editor_steps[ $position + 1 ], $types ) )
									);
								} else {
									esc_html_e( 'Next step in order', 'checkflow' );
								}
								?>
							</option>
							<?php foreach ( self::$editor_steps as $other ) : ?>
								<?php if ( $step && $other->key === $step->key ) : ?>
									<?php continue; ?>
								<?php endif; ?>
								<option value="<?php echo esc_attr( $other->key ); ?>" <?php selected( $next_key, $other->key ); ?>><?php echo esc_html( self::step_name( $other, $types ) ); ?></option>
							<?php endforeach; ?>
							<?php if ( '' !== $next_key && Checkflow_Funnel::END_ROUTE !== $next_key && ! $next_found ) : ?>
								<option value="<?php echo esc_attr( $next_key ); ?>" selected><?php echo esc_html( $next_key . ' ' . __( '(missing step)', 'checkflow' ) ); ?></option>
							<?php endif; ?>
							<option value="<?php echo esc_attr( Checkflow_Funnel::END_ROUTE ); ?>" <?php selected( Checkflow_Funnel::END_ROUTE, $next_key ); ?>><?php esc_html_e( 'End of journey here', 'checkflow' ); ?></option>
						</select>
					</label>
					<p class="checkflow-routing__state" data-route-state aria-live="polite"></p>
					<?php
					// An empty “Then go to” is a real route, and it is the one a
					// list reorder silently changes. Say it in the panel, not only
					// on the diagram.
					$auto_warning = '';
					if ( $step ) {
						$route_state  = self::routing_state( self::$editor_funnel, $step, $types );
						$auto_warning = (string) $route_state['warning'];
					}
					?>
					<p class="checkflow-routing__warning" data-route-warning role="status"<?php echo '' === $auto_warning ? ' hidden' : ''; ?>><?php echo esc_html( $auto_warning ); ?></p>
				</div>
			</div>

			<div class="checkflow-step__sections">
				<?php echo $sections['identity']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php
				foreach ( $lead as $key ) {
					echo $sections[ $key ]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				?>
				<details class="checkflow-details checkflow-more" data-section="more">
					<summary>
						<span class="dashicons dashicons-admin-settings" aria-hidden="true"></span>
						<span><?php esc_html_e( 'More settings', 'checkflow' ); ?></span>
						<?php foreach ( $rest_caption as $caption ) : ?>
							<small><?php echo esc_html( $caption ); ?></small>
						<?php endforeach; ?>
					</summary>
					<p class="description"><?php esc_html_e( 'Conditions, A/B tests, triggers and anything stored on this step whose type does not lead with it. Editing a step type never hides its saved settings; they stay listed here with their counts.', 'checkflow' ); ?></p>
					<?php
					foreach ( $rest as $key ) {
						echo $sections[ $key ]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}
					?>
				</details>
			</div>
		</div>
		<?php
	}

	/**
	 * Step content and shortcodes.
	 *
	 * @param int|string $i        Step index.
	 * @param array      $settings Step settings.
	 * @param string     $type     Step type.
	 * @return string
	 */
	protected static function section_content( $i, $settings, $type ) {
		$body   = isset( $settings['body'] ) ? (string) $settings['body'] : '';
		$hide   = ! empty( $settings['hide_default'] );
		$labels = array(
			'thankyou' => __( 'Confirmation content', 'checkflow' ),
			'offer'    => __( 'Offer content', 'checkflow' ),
			'login'    => __( 'Sign-in content', 'checkflow' ),
			'custom'   => __( 'Page content (HTML or any builder shortcodes)', 'checkflow' ),
			'landing'  => __( 'Page content (HTML or any builder shortcodes)', 'checkflow' ),
		);
		$label = isset( $labels[ $type ] ) ? $labels[ $type ] : __( 'Step content (HTML or any builder shortcodes)', 'checkflow' );
		ob_start();
		?>
		<label class="checkflow-textarea"><?php echo esc_html( $label ); ?>
			<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][body]" rows="4" data-checkflow-body placeholder="&lt;h2&gt;Almost there&lt;/h2&gt;"><?php echo esc_textarea( $body ); ?></textarea>
		</label>
		<p class="checkflow-shortcodes">
			<span><?php esc_html_e( 'Insert:', 'checkflow' ); ?></span>
			<button type="button" class="button button-small checkflow-insert-shortcode" data-checkflow-insert="[checkflow_invoice]">[checkflow_invoice]</button>
			<button type="button" class="button button-small checkflow-insert-shortcode" data-checkflow-insert="[checkflow_invoice_button]" data-checkflow-insert-into="invoice">[checkflow_invoice_button]</button>
			<button type="button" class="button button-small checkflow-insert-shortcode" data-checkflow-insert="[checkflow_progress]">[checkflow_progress]</button>
			<button type="button" class="button button-small checkflow-insert-shortcode" data-checkflow-insert="[checkflow_continue]">[checkflow_continue]</button>
			<span class="description"><?php esc_html_e( 'Invoice shortcodes print the order with the design under Checkflow → Settings → Invoice designer.', 'checkflow' ); ?></span>
		</p>
		<label class="checkflow-switch"><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][hide_default]" value="1" <?php checked( $hide ); ?>><span></span><?php esc_html_e( 'Hide the default component and use only this content', 'checkflow' ); ?></label>
		<?php
		return self::section( 'content', 'dashicons-media-text', __( 'Content', 'checkflow' ), $body ? __( 'Has content', 'checkflow' ) : '', ob_get_clean(), 'checkout' !== $type );
	}

	/**
	 * Checkout fields as a compact, grouped list.
	 *
	 * Each row keeps the stored field-rule inputs. The summary shows the
	 * effective state so a merchant can scan which fields differ from
	 * WooCommerce without opening every field.
	 *
	 * @param int|string $i        Step index.
	 * @param array      $settings Step settings.
	 * @return string
	 */
	protected static function section_fields( $i, $settings ) {
		$rules      = isset( $settings['field_rules'] ) && is_array( $settings['field_rules'] ) ? $settings['field_rules'] : array();
		$hide       = isset( $rules['hide'] ) ? (array) $rules['hide'] : array();
		$require    = isset( $rules['require'] ) ? (array) $rules['require'] : array();
		$optional   = isset( $rules['optional'] ) ? (array) $rules['optional'] : array();
		$labels     = isset( $rules['labels'] ) ? (array) $rules['labels'] : array();
		$holders    = isset( $rules['placeholders'] ) ? (array) $rules['placeholders'] : array();
		$defaults   = isset( $rules['defaults'] ) ? (array) $rules['defaults'] : array();
		$conditional = isset( $rules['conditional'] ) ? (array) $rules['conditional'] : array();
		$smart      = ! empty( $rules['smart_country'] );
		$known      = Checkflow_Fields::known_fields();
		$targets    = Checkflow_Fields::conditional_fields( $rules );
		$custom_fields = Checkflow_Fields::custom_fields( $rules );
		$groups     = array( 'billing' => array( 'label' => __( 'Billing', 'checkflow' ), 'fields' => array() ), 'shipping' => array( 'label' => __( 'Shipping', 'checkflow' ), 'fields' => array() ), 'notes' => array( 'label' => __( 'Order notes', 'checkflow' ), 'fields' => array() ) );
		$customised = 0;
		foreach ( $known as $field_key => $field_label ) {
			if ( 0 === strpos( $field_key, 'billing_' ) ) {
				$group = 'billing';
			} elseif ( 0 === strpos( $field_key, 'shipping_' ) ) {
				$group = 'shipping';
			} else {
				$group = 'notes';
			}
			$is_hidden = in_array( $field_key, $hide, true );
			$mode      = in_array( $field_key, $require, true ) ? 'require' : ( in_array( $field_key, $optional, true ) ? 'optional' : 'default' );
			$label     = isset( $labels[ $field_key ] ) ? (string) $labels[ $field_key ] : '';
			$place     = isset( $holders[ $field_key ] ) ? (string) $holders[ $field_key ] : '';
			$default   = isset( $defaults[ $field_key ] ) ? (string) $defaults[ $field_key ] : '';
			$states    = array();
			if ( $is_hidden ) {
				$states[] = __( 'Hidden', 'checkflow' );
			}
			if ( 'require' === $mode ) {
				$states[] = __( 'Required', 'checkflow' );
			} elseif ( 'optional' === $mode ) {
				$states[] = __( 'Optional', 'checkflow' );
			}
			if ( '' !== $label || '' !== $place || '' !== $default ) {
				$states[] = __( 'Text changed', 'checkflow' );
			}
			$is_custom = (bool) $states;
			if ( $is_custom ) {
				$customised++;
			}
			$groups[ $group ]['fields'][] = array(
				'key'      => $field_key,
				'label'    => $field_label,
				'hidden'   => $is_hidden,
				'mode'     => $mode,
				'label_text' => $label,
				'placeholder' => $place,
				'default'  => $default,
				'states'   => $states,
				'custom'   => $is_custom,
			);
		}

		ob_start();
		?>
		<p class="description"><?php esc_html_e( 'Hiding a field never loses its value: the default value is written to the order anyway, so WooCommerce still validates the checkout. Grouped the way shoppers see them.', 'checkflow' ); ?></p>
		<div class="checkflow-fieldlist__tools">
			<label class="checkflow-check"><input type="checkbox" data-field-filter> <?php esc_html_e( 'Show only fields I changed', 'checkflow' ); ?></label>
			<span class="description" data-field-count><?php echo esc_html( sprintf( /* translators: 1: changed fields, 2: total fields */ __( '%1$d of %2$d changed', 'checkflow' ), $customised, count( $known ) ) ); ?></span>
		</div>
		<label class="checkflow-switch"><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][smart_country]" value="1" <?php checked( $smart ); ?>><span></span><?php esc_html_e( 'Use the store’s only selling country for a hidden country field', 'checkflow' ); ?></label>
		<?php foreach ( $groups as $group_key => $group ) : ?>
			<?php if ( empty( $group['fields'] ) ) : ?>
				<?php continue; ?>
			<?php endif; ?>
			<p class="checkflow-label checkflow-fieldgroup__title"><?php echo esc_html( $group['label'] ); ?></p>
			<div class="checkflow-fieldgroup">
				<?php foreach ( $group['fields'] as $field ) : ?>
					<details class="checkflow-field" data-field="<?php echo esc_attr( $field['key'] ); ?>" data-field-state="<?php echo $field['custom'] ? 'custom' : 'default'; ?>" data-field-hidden="<?php echo $field['hidden'] ? '1' : '0'; ?>" data-field-mode="<?php echo esc_attr( $field['mode'] ); ?>">
						<summary>
							<span class="checkflow-field__name"><?php echo esc_html( $field['label'] ); ?></span>
							<span class="checkflow-field__state" data-field-state-text>
								<?php echo esc_html( $field['states'] ? implode( ' · ', $field['states'] ) : __( 'As set by WooCommerce', 'checkflow' ) ); ?>
							</span>
						</summary>
						<div class="checkflow-field__body">
							<label class="checkflow-check"><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][hide][]" value="<?php echo esc_attr( $field['key'] ); ?>" <?php checked( $field['hidden'] ); ?> data-field-hide> <?php esc_html_e( 'Hide this field', 'checkflow' ); ?></label>
							<p class="description" data-field-hint><?php esc_html_e( 'Hidden: WooCommerce receives the default value below (or an empty value), and the checkout keeps validating. Set a default when the hidden field is required.', 'checkflow' ); ?></p>
							<p class="checkflow-field__conflict" data-field-conflict-wrap hidden><span class="dashicons dashicons-warning" aria-hidden="true"></span> <span data-field-conflict-text></span> <button type="button" class="button-link" data-field-conflict-focus><?php esc_html_e( 'Fix requirement', 'checkflow' ); ?></button></p>
							<div class="checkflow-field__grid">
								<label><?php esc_html_e( 'Requirement', 'checkflow' ); ?>
									<select name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][require_mode][<?php echo esc_attr( $field['key'] ); ?>]" data-field-mode-input>
										<option value="default" <?php selected( $field['mode'], 'default' ); ?>><?php esc_html_e( 'As set by WooCommerce', 'checkflow' ); ?></option>
										<option value="require" <?php selected( $field['mode'], 'require' ); ?>><?php esc_html_e( 'Required', 'checkflow' ); ?></option>
										<option value="optional" <?php selected( $field['mode'], 'optional' ); ?>><?php esc_html_e( 'Optional', 'checkflow' ); ?></option>
									</select>
								</label>
								<label><?php esc_html_e( 'Label', 'checkflow' ); ?>
									<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][labels][<?php echo esc_attr( $field['key'] ); ?>]" value="<?php echo esc_attr( $field['label_text'] ); ?>" data-field-text>
								</label>
								<label><?php esc_html_e( 'Placeholder', 'checkflow' ); ?>
									<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][placeholders][<?php echo esc_attr( $field['key'] ); ?>]" value="<?php echo esc_attr( $field['placeholder'] ); ?>" data-field-text>
								</label>
								<label><?php esc_html_e( 'Default value', 'checkflow' ); ?>
									<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][defaults][<?php echo esc_attr( $field['key'] ); ?>]" value="<?php echo esc_attr( $field['default'] ); ?>" placeholder="<?php echo esc_attr( 'billing_country' === $field['key'] ? __( 'e.g. IR', 'checkflow' ) : '' ); ?>" data-field-text>
								</label>
							</div>
							<p class="description"><?php esc_html_e( 'A country default must be a country you sell to; a state default must belong to that country.', 'checkflow' ); ?></p>
						</div>
					</details>
				<?php endforeach; ?>
			</div>
		<?php endforeach; ?>
		<p class="checkflow-label"><?php esc_html_e( 'Custom fields', 'checkflow' ); ?></p>
		<p class="description"><?php esc_html_e( 'Fields this step adds to the checkout. Date fields can use another calendar, language, digits or week start; the saved value is always the standard date. A non-Gregorian calendar or custom localization uses the Checkflow calendar picker.', 'checkflow' ); ?></p>
		<div class="checkflow-customfields-rows">
			<?php foreach ( $custom_fields as $cf_index => $custom_field ) : ?>
				<?php self::custom_field_row( $i, $custom_field, $cf_index ); ?>
			<?php endforeach; ?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::custom_field_row( $i, null ); ?>
		</div>
		<button type="button" class="button checkflow-add-customfield"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add custom field', 'checkflow' ); ?></button>
		<?php
		$conditional_html = '';
		if ( $conditional ) {
			ob_start();
			?>
			<p class="checkflow-label"><?php esc_html_e( 'Show or hide a field conditionally', 'checkflow' ); ?></p>
			<div class="checkflow-fieldcond-rows">
				<?php
				foreach ( $conditional as $fc_index => $field_cond ) {
					$row         = self::row_from_rule( isset( $field_cond['rules']['all'][0] ) ? $field_cond['rules']['all'][0] : array() );
					$row['field'] = isset( $field_cond['field'] ) ? $field_cond['field'] : '';
					self::field_condition_row( $i, $row, $fc_index, $targets );
				}
				?>
			</div>
			<div class="checkflow-row-template" hidden>
				<?php self::field_condition_row( $i, null, '{{fc}}', $targets ); ?>
			</div>
			<button type="button" class="button checkflow-add-fieldcond"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add field condition', 'checkflow' ); ?></button>
			<p class="description"><?php esc_html_e( 'The field is hidden and not submitted while the condition is false.', 'checkflow' ); ?></p>
			<?php
			$conditional_html = ob_get_clean();
		}
		$caption = $customised ? sprintf( /* translators: %d changed fields */ __( '%d changed', 'checkflow' ), $customised ) : '';
		return self::section( 'fields', 'dashicons-editor-table', __( 'Checkout fields', 'checkflow' ), $caption, ob_get_clean() . $conditional_html, true );
	}

	/**
	 * Payment gateway rules for a step.
	 *
	 * @param int|string $i        Step index.
	 * @param array      $settings Step settings.
	 * @return string
	 */
	protected static function section_payment( $i, $settings ) {
		$rows = self::rules_to_rows( isset( $settings['payment_rules'] ) ? $settings['payment_rules'] : array(), true );
		ob_start();
		?>
		<div class="checkflow-paymentrule-rows">
			<?php foreach ( $rows as $index => $rule_row ) : ?>
				<?php self::rule_row( $i, 'payment_rows', $rule_row, $index, true ); ?>
			<?php endforeach; ?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::rule_row( $i, 'payment_rows', null, '{{r}}', true ); ?>
		</div>
		<button type="button" class="button checkflow-add-paymentrule"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add payment rule', 'checkflow' ); ?></button>
		<p class="description"><?php esc_html_e( 'When the condition matches, hide or allow only the listed gateways. A gateway that is disabled or no longer installed stays listed and marked, so the rule is not silently lost.', 'checkflow' ); ?></p>
		<?php
		return self::section( 'payment', 'dashicons-money-alt', __( 'Payment', 'checkflow' ), count( $rows ) ? sprintf( /* translators: %d rules */ __( '%d rule(s)', 'checkflow' ), count( $rows ) ) : '', ob_get_clean() );
	}

	/**
	 * Shipping method rules for a step.
	 *
	 * @param int|string $i        Step index.
	 * @param array      $settings Step settings.
	 * @return string
	 */
	protected static function section_shipping( $i, $settings ) {
		$rows = self::rules_to_rows( isset( $settings['shipping_rules'] ) ? $settings['shipping_rules'] : array(), true );
		ob_start();
		?>
		<div class="checkflow-shippingrule-rows">
			<?php foreach ( $rows as $index => $rule_row ) : ?>
				<?php self::rule_row( $i, 'shipping_rows', $rule_row, $index, true ); ?>
			<?php endforeach; ?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::rule_row( $i, 'shipping_rows', null, '{{r}}', true ); ?>
		</div>
		<button type="button" class="button checkflow-add-shippingrule"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add shipping rule', 'checkflow' ); ?></button>
		<p class="description"><?php esc_html_e( 'When the condition matches, only the listed shipping methods stay available. A method that is disabled or missing stays listed and marked.', 'checkflow' ); ?></p>
		<?php
		return self::section( 'shipping', 'dashicons-car', __( 'Shipping', 'checkflow' ), count( $rows ) ? sprintf( /* translators: %d rules */ __( '%d rule(s)', 'checkflow' ), count( $rows ) ) : '', ob_get_clean() );
	}

	/**
	 * Coupon rules for a step.
	 *
	 * @param int|string $i        Step index.
	 * @param array      $settings Step settings.
	 * @return string
	 */
	protected static function section_coupons( $i, $settings ) {
		$rows = self::coupon_rows( isset( $settings['coupon_rules'] ) ? $settings['coupon_rules'] : array() );
		ob_start();
		?>
		<p class="description"><?php esc_html_e( 'When the condition matches the coupon is applied automatically. WooCommerce restrictions, usage limits and expiry still apply, and a coupon is never removed automatically.', 'checkflow' ); ?></p>
		<div class="checkflow-couponrule-rows">
			<?php foreach ( $rows as $index => $coupon_row ) : ?>
				<?php self::coupon_row( $i, $coupon_row, $index ); ?>
			<?php endforeach; ?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::coupon_row( $i, null, '{{r}}' ); ?>
		</div>
		<button type="button" class="button checkflow-add-couponrule"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add coupon rule', 'checkflow' ); ?></button>
		<?php
		return self::section( 'coupons', 'dashicons-tag', __( 'Coupons', 'checkflow' ), count( $rows ) ? sprintf( /* translators: %d rules */ __( '%d rule(s)', 'checkflow' ), count( $rows ) ) : '', ob_get_clean() );
	}

	/**
	 * Order bumps for a step.
	 *
	 * @param int|string $i        Step index.
	 * @param array      $settings Step settings.
	 * @return string
	 */
	protected static function section_bumps( $i, $settings ) {
		$bumps = isset( $settings['bumps'] ) && is_array( $settings['bumps'] ) ? $settings['bumps'] : array();
		ob_start();
		?>
		<div class="checkflow-bumps-rows">
			<?php foreach ( $bumps as $index => $bump ) : ?>
				<?php self::bump_row( $i, $bump, $index ); ?>
			<?php endforeach; ?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::bump_row( $i, null ); ?>
		</div>
		<button type="button" class="button checkflow-add-bump"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add bump', 'checkflow' ); ?></button>
		<p class="description"><?php esc_html_e( 'An order bump offers one extra product with a discount on this step; the shopper ticks it and it is added to the order.', 'checkflow' ); ?></p>
		<?php
		$count = count( $bumps );
		return self::section( 'bumps', 'wire:bump', __( 'Order bumps', 'checkflow' ), $count ? sprintf( /* translators: %d bumps */ _n( '%d order bump', '%d order bumps', $count, 'checkflow' ), $count ) : '', ob_get_clean() );
	}

	/**
	 * Offers for a step.
	 *
	 * @param int|string $i        Step index.
	 * @param array      $settings Step settings.
	 * @return string
	 */
	protected static function section_offers( $i, $settings ) {
		$offers = isset( $settings['offers'] ) && is_array( $settings['offers'] ) ? $settings['offers'] : array();
		ob_start();
		?>
		<div class="checkflow-offers-rows">
			<?php foreach ( $offers as $index => $offer ) : ?>
				<?php self::offer_row( $i, $offer, $index ); ?>
			<?php endforeach; ?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::offer_row( $i, null ); ?>
		</div>
		<button type="button" class="button checkflow-add-offer"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add offer', 'checkflow' ); ?></button>
		<p class="description"><?php esc_html_e( 'Upsell, downsell or cross-sell. Accept and decline each choose where the shopper goes next; leave a destination empty to keep the normal next step.', 'checkflow' ); ?></p>
		<?php
		return self::section( 'offers', 'wire:offer', __( 'Offers', 'checkflow' ), count( $offers ) ? sprintf( /* translators: %d offers */ _n( '%d offer', '%d offers', count( $offers ), 'checkflow' ), count( $offers ) ) : '', ob_get_clean(), count( $offers ) > 0 );
	}

	/**
	 * Buttons, forms and incoming data for a step.
	 *
	 * @param int|string $i        Step index.
	 * @param array      $settings Step settings.
	 * @return string
	 */
	protected static function section_forms( $i, $settings ) {
		$button      = isset( $settings['button'] ) && is_array( $settings['button'] ) ? $settings['button'] : array();
		$form_fields = isset( $settings['form_fields'] ) && is_array( $settings['form_fields'] ) ? $settings['form_fields'] : array();
		$prefill     = isset( $settings['prefill'] ) && is_array( $settings['prefill'] ) ? $settings['prefill'] : array();
		ob_start();
		?>
		<p class="description"><?php esc_html_e( 'A step can have no WooCommerce component: build a form here, or pick a button that already exists on the page. Collected data travels to the next step.', 'checkflow' ); ?></p>
		<div class="checkflow-grid">
			<label><?php esc_html_e( 'Existing button (CSS selector)', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][button][selector]" value="<?php echo esc_attr( isset( $button['selector'] ) ? $button['selector'] : '' ); ?>" placeholder="#hero .elementor-button">
			</label>
			<label><?php esc_html_e( 'Or render a button with this label', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][button][label]" value="<?php echo esc_attr( isset( $button['label'] ) ? $button['label'] : '' ); ?>" placeholder="<?php esc_attr_e( 'Get started', 'checkflow' ); ?>">
			</label>
			<label><?php esc_html_e( 'Pass data with', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][button][method]">
					<option value="post" <?php selected( isset( $button['method'] ) ? $button['method'] : 'post', 'post' ); ?>>POST</option>
					<option value="get" <?php selected( isset( $button['method'] ) ? $button['method'] : 'post', 'get' ); ?>>GET (query string)</option>
				</select>
			</label>
			<label><?php esc_html_e( 'Data source selector (optional)', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][button][scope]" value="<?php echo esc_attr( isset( $button['scope'] ) ? $button['scope'] : '' ); ?>" placeholder="form.cf-lead, .elementor-form">
			</label>
		</div>
		<p class="description"><?php esc_html_e( 'A picked button is intercepted: fields inside its form, or in the data source selector, are sent to the next step.', 'checkflow' ); ?></p>

		<p class="checkflow-label"><?php esc_html_e( 'Form fields (rendered by [checkflow_form] or on a landing step)', 'checkflow' ); ?></p>
		<p class="description"><?php esc_html_e( 'Date fields save the standard YYYY-MM-DD date. Calendar, picker, language, digits, week start and display options change only how the date is shown and picked.', 'checkflow' ); ?></p>
		<div class="checkflow-formfields-rows">
			<?php foreach ( $form_fields as $index => $form_field ) : ?>
				<?php self::form_field_row( $i, $form_field, $index ); ?>
			<?php endforeach; ?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::form_field_row( $i, null ); ?>
		</div>
		<button type="button" class="button checkflow-add-formfield"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add field', 'checkflow' ); ?></button>

		<p class="checkflow-label"><?php esc_html_e( 'Prefill fields from query string, POST or a cookie', 'checkflow' ); ?></p>
		<div class="checkflow-prefill-rows">
			<?php foreach ( $prefill as $index => $rule ) : ?>
				<?php self::prefill_row( $i, $rule, $index ); ?>
			<?php endforeach; ?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::prefill_row( $i, null ); ?>
		</div>
		<button type="button" class="button checkflow-add-prefill"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add prefill rule', 'checkflow' ); ?></button>
		<p class="description"><?php esc_html_e( 'Targets are CSS selectors or field names: #billing_phone, input[name="form_fields[phone]"], billing_email. Values are typed into the field, never printed as HTML.', 'checkflow' ); ?></p>
		<?php
		$count = count( $form_fields ) + count( $prefill );
		return self::section( 'forms', 'dashicons-forms', __( 'Buttons, forms & incoming data', 'checkflow' ), $count ? (string) $count : '', ob_get_clean() );
	}

	/**
	 * Step visibility and skip rules.
	 *
	 * @param int|string $i        Step index.
	 * @param array      $settings Step settings.
	 * @return string
	 */
	protected static function section_conditions( $i, $settings ) {
		$step_rows = self::rules_to_rows( isset( $settings['conditions'] ) ? $settings['conditions'] : array(), false );
		$skip_rows = self::rules_to_rows( isset( $settings['skip_conditions'] ) ? $settings['skip_conditions'] : array(), false );
		ob_start();
		?>
		<p class="checkflow-label"><?php esc_html_e( 'Skip this step when…', 'checkflow' ); ?></p>
		<p class="description"><?php esc_html_e( 'Any matching rule removes the step from the journey and the shopper moves on to the next visible step. Use it for “if plan is Free, skip the upsell”.', 'checkflow' ); ?></p>
		<div class="checkflow-skipcond-rows">
			<?php foreach ( $skip_rows as $index => $rule_row ) : ?>
				<?php self::rule_row( $i, 'skip_condition_rows', $rule_row, $index, false ); ?>
			<?php endforeach; ?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::rule_row( $i, 'skip_condition_rows', null, '{{r}}', false ); ?>
		</div>
		<button type="button" class="button checkflow-add-skipcond"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add skip rule', 'checkflow' ); ?></button>
		<button type="button" class="button checkflow-test-rules" data-test-rules=".checkflow-skipcond-rows"><span class="dashicons dashicons-controls-play" aria-hidden="true"></span> <?php esc_html_e( 'Test skip rules', 'checkflow' ); ?></button>
		<span class="checkflow-rule-test" data-rule-test=".checkflow-skipcond-rows" aria-live="polite"></span>

		<p class="checkflow-label"><?php esc_html_e( 'Show this step only when…', 'checkflow' ); ?></p>
		<p class="description"><?php esc_html_e( 'Every rule here must match; otherwise the shopper goes straight to the next visible step.', 'checkflow' ); ?></p>
		<div class="checkflow-stepcond-rows">
			<?php foreach ( $step_rows as $index => $rule_row ) : ?>
				<?php self::rule_row( $i, 'step_conditions', $rule_row, $index, false ); ?>
			<?php endforeach; ?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::rule_row( $i, 'step_conditions', null, '{{r}}', false ); ?>
		</div>
		<button type="button" class="button checkflow-add-stepcond"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add show rule', 'checkflow' ); ?></button>
		<button type="button" class="button checkflow-test-rules" data-test-rules=".checkflow-stepcond-rows"><span class="dashicons dashicons-controls-play" aria-hidden="true"></span> <?php esc_html_e( 'Test show rules', 'checkflow' ); ?></button>
		<span class="checkflow-rule-test" data-rule-test=".checkflow-stepcond-rows" aria-live="polite"></span>
		<p class="description"><?php esc_html_e( 'Rules can read answers collected on earlier steps (“Answers · …”), checkout fields, the cart, the customer, location, request and time.', 'checkflow' ); ?></p>
		<?php
		$count = count( $step_rows ) + count( $skip_rows );
		$bits  = array();
		if ( $step_rows ) {
			$bits[] = __( 'show', 'checkflow' );
		}
		if ( $skip_rows ) {
			$bits[] = __( 'skip', 'checkflow' );
		}
		return self::section( 'conditions', 'dashicons-filter', __( 'Conditions', 'checkflow' ), $count ? $count . ' · ' . implode( ' / ', $bits ) : '', ob_get_clean() );
	}

	/**
	 * A/B variants of a step.
	 *
	 * @param int|string           $i    Step index.
	 * @param Checkflow_Step|null $step Step.
	 * @return string
	 */
	protected static function section_variants( $i, $step ) {
		$variants = $step ? array_values( $step->variants ) : array();
		if ( empty( $variants ) ) {
			$variants = array( null );
		}
		$autostop = $step && ! empty( $step->settings['variant_autostop'] );
		ob_start();
		?>
		<div class="checkflow-variant-split" data-variant-split aria-hidden="true"></div>
		<div class="checkflow-variants-rows">
			<?php foreach ( $variants as $index => $variant ) : ?>
				<?php self::variant_row( $i, $variant, $index, $step ); ?>
			<?php endforeach; ?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::variant_row( $i, null ); ?>
		</div>
		<button type="button" class="button checkflow-add-variant"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add variant', 'checkflow' ); ?></button>
		<?php $ai_ready = Checkflow_Copy::configured(); ?>
		<button type="button" class="button checkflow-ai-variants" data-ai-step="<?php echo esc_attr( (string) $i ); ?>" <?php disabled( ! $ai_ready ); ?>><span class="dashicons dashicons-superhero" aria-hidden="true"></span> <?php esc_html_e( 'Write variants with AI', 'checkflow' ); ?></button>
		<span class="checkflow-ai-status" aria-live="polite" hidden></span>
		<?php if ( ! $ai_ready ) : ?>
			<p class="description"><?php esc_html_e( 'Add an endpoint and an API key under Checkflow → Settings → AI copy to write variants here.', 'checkflow' ); ?></p>
		<?php endif; ?>
		<label class="checkflow-switch"><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][variant_autostop]" value="1" <?php checked( $autostop ); ?>><span></span><?php esc_html_e( 'Send the rest of the traffic to the winning variant', 'checkflow' ); ?></label>
		<p class="description"><?php esc_html_e( 'Each variant can use its own builder page as its design, override the step content and hide the default component. Weights set the traffic split; the bar above previews it as you type. A start or end date keeps a variant out of rotation outside its window; preview links still open it. With the switch ticked, once every variant has at least 100 views, the variant that is at least 95% likely to convert best is served to the rest of the traffic; preview links still open any variant.', 'checkflow' ); ?></p>
		<?php
		$count = $step ? count( $step->variants ) : 0;
		return self::section( 'variants', 'dashicons-randomize', __( 'Variants (A/B test)', 'checkflow' ), $count ? sprintf( /* translators: %d variants */ _n( '%d variant', '%d variants', $count, 'checkflow' ), $count ) : '', ob_get_clean() );
	}

	/**
	 * Branches, destinations and per-step CSS/JS.
	 *
	 * @param int|string $i        Step index.
	 * @param array      $settings Step settings.
	 * @return string
	 */
	protected static function section_triggers( $i, $settings ) {
		$branches = isset( $settings['branches'] ) && is_array( $settings['branches'] ) ? $settings['branches'] : array();
		ob_start();
		?>
		<p class="description"><?php esc_html_e( 'A branch runs when the shopper leaves this step. The first matching branch emails or posts its payload to your CRM and can send the shopper to another step. A branch with no rules always matches. Branches never run in the preview or in the WordPress admin.', 'checkflow' ); ?></p>
		<div class="checkflow-branch-rows">
			<?php foreach ( $branches as $index => $branch ) : ?>
				<?php self::branch_row( $i, $branch, $index ); ?>
			<?php endforeach; ?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::branch_row( $i, null ); ?>
		</div>
		<button type="button" class="button checkflow-add-branch"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add branch', 'checkflow' ); ?></button>
		<p class="description"><?php esc_html_e( 'Rule sources include data.<field> for submitted values. Payload tokens: {{step}}, {{funnel}}, {{data.email}}.', 'checkflow' ); ?></p>

		<div class="checkflow-grid">
			<label class="checkflow-wide"><?php esc_html_e( 'Custom CSS for this step', 'checkflow' ); ?>
				<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][custom_css]" rows="4" class="checkflow-mono" placeholder=".checkflow__inner { max-width: 720px; }"><?php echo esc_textarea( isset( $settings['custom_css'] ) ? $settings['custom_css'] : '' ); ?></textarea>
			</label>
			<label class="checkflow-wide"><?php esc_html_e( 'Custom JavaScript for this step', 'checkflow' ); ?>
				<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][custom_js]" rows="4" class="checkflow-mono" placeholder="document.addEventListener('DOMContentLoaded', function () {});"><?php echo esc_textarea( isset( $settings['custom_js'] ) ? $settings['custom_js'] : '' ); ?></textarea>
			</label>
		</div>
		<p class="description"><?php esc_html_e( 'Custom JavaScript is saved only by users who may publish unfiltered HTML. CSS cannot load remote styles or use expression().', 'checkflow' ); ?></p>

		<p class="checkflow-label"><?php esc_html_e( 'Page-builder field mapping', 'checkflow' ); ?></p>
		<p class="description"><?php esc_html_e( 'Connect a field you built on this step’s page (Elementor, Divi, Bricks, Fluent Forms, a plain input) to a WooCommerce checkout field. Values sync as the shopper types and again on submit.', 'checkflow' ); ?></p>
		<div class="checkflow-fieldmap-rows">
			<?php
			$field_map = isset( $settings['field_map'] ) && is_array( $settings['field_map'] ) ? $settings['field_map'] : array();
			foreach ( $field_map as $index => $mapping ) :
				self::field_map_row( $i, $mapping, $index );
			endforeach;
			?>
		</div>
		<div class="checkflow-row-template" hidden>
			<?php self::field_map_row( $i, null ); ?>
		</div>
		<button type="button" class="button checkflow-add-fieldmap"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add field mapping', 'checkflow' ); ?></button>
		<?php
		$count = count( $branches );
		return self::section( 'triggers', 'dashicons-share-alt', __( 'Branches, webhooks & custom code', 'checkflow' ), $count ? sprintf( /* translators: %d branches */ _n( '%d branch', '%d branches', $count, 'checkflow' ), $count ) : '', ob_get_clean() );
	}

	/**
	 * Step key, kept in a secondary area.
	 *
	 * @param int|string           $i    Step index.
	 * @param Checkflow_Step|null $step Step.
	 * @return string
	 */
	protected static function section_identity( $i, $step ) {
		ob_start();
		?>
		<input type="hidden" name="steps[<?php echo esc_attr( (string) $i ); ?>][id]" value="<?php echo esc_attr( $step ? (string) $step->id : '' ); ?>">
		<label class="checkflow-step__key"><?php esc_html_e( 'Step key', 'checkflow' ); ?>
			<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][key]" value="<?php echo esc_attr( $step ? $step->key : '' ); ?>" placeholder="checkout" pattern="[a-z0-9_\-]+" data-step-key>
		</label>
		<p class="description"><?php esc_html_e( 'The internal name other settings, conditions, exports and the runtime use to find this step. A step without a key is not saved. Changing it breaks routing, conditions and branch targets that point at the old key.', 'checkflow' ); ?></p>
		<?php
		return self::section( 'identity', 'dashicons-editor-code', __( 'Step key', 'checkflow' ), '', ob_get_clean() );
	}

	/**
	 * Hand-written JSON for rules whose rows do not represent them.
	 *
	 * @param int|string $i        Step index.
	 * @param array      $settings Step settings.
	 * @return string
	 */
	protected static function section_json( $i, $settings ) {
		$field_rules = isset( $settings['field_rules'] ) && is_array( $settings['field_rules'] ) ? $settings['field_rules'] : array();
		ob_start();
		?>
		<p class="description"><?php esc_html_e( 'Optional. Rules that already appear as rows above are shown only there, so the two editors never store the same rule twice.', 'checkflow' ); ?></p>
		<div class="checkflow-grid checkflow-grid--json">
			<label><?php esc_html_e( 'Extra field rules (JSON)', 'checkflow' ); ?>
				<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules_advanced]" rows="3" class="checkflow-mono" data-json><?php echo esc_textarea( self::json_text( self::field_rules_remainder( $field_rules ) ) ); ?></textarea>
			</label>
			<label><?php esc_html_e( 'Extra payment rules (JSON)', 'checkflow' ); ?>
				<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][payment_rules]" rows="3" class="checkflow-mono" data-json><?php echo esc_textarea( self::json_text( self::rules_remainder( isset( $settings['payment_rules'] ) ? $settings['payment_rules'] : array(), true ) ) ); ?></textarea>
			</label>
			<label><?php esc_html_e( 'Extra shipping rules (JSON)', 'checkflow' ); ?>
				<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][shipping_rules]" rows="3" class="checkflow-mono" data-json><?php echo esc_textarea( self::json_text( self::rules_remainder( isset( $settings['shipping_rules'] ) ? $settings['shipping_rules'] : array(), true ) ) ); ?></textarea>
			</label>
			<label><?php esc_html_e( 'Extra show conditions (JSON)', 'checkflow' ); ?>
				<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][conditions]" rows="3" class="checkflow-mono" data-json><?php echo esc_textarea( self::json_text( self::rules_remainder( isset( $settings['conditions'] ) ? $settings['conditions'] : array(), false ) ) ); ?></textarea>
			</label>
			<label><?php esc_html_e( 'Extra skip conditions (JSON)', 'checkflow' ); ?>
				<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][skip_conditions]" rows="3" class="checkflow-mono" data-json><?php echo esc_textarea( self::json_text( self::rules_remainder( isset( $settings['skip_conditions'] ) ? $settings['skip_conditions'] : array(), false ) ) ); ?></textarea>
			</label>
		</div>
		<?php
		return self::section( 'json', 'dashicons-editor-code', __( 'Advanced JSON', 'checkflow' ), '', ob_get_clean() );
	}
	/**
	 * Bump editor row.
	 *
	 * @param int|string $i    Step index.
	 * @param array|null $bump Bump config.
	 * @return void
	 */
	protected static function bump_row( $i, $bump, $b = '{{b}}' ) {
		$bump = is_array( $bump ) ? $bump : array();
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-bump-row">
			<label><?php esc_html_e( 'Product', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][bumps][{{b}}][product_id]" data-checkflow-index="b">
					<option value=""><?php esc_html_e( '— Select —', 'checkflow' ); ?></option>
					<?php echo self::product_options( isset( $bump['product_id'] ) ? (int) $bump['product_id'] : 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Title', 'checkflow' ); ?><input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][bumps][{{b}}][title]" value="<?php echo esc_attr( isset( $bump['title'] ) ? $bump['title'] : '' ); ?>"></label>
			<label><?php esc_html_e( 'Price', 'checkflow' ); ?><input type="number" step="0.01" name="steps[<?php echo esc_attr( (string) $i ); ?>][bumps][{{b}}][price]" value="<?php echo esc_attr( isset( $bump['price'] ) ? $bump['price'] : '' ); ?>" placeholder="<?php esc_attr_e( 'product price', 'checkflow' ); ?>"></label>
			<label><?php esc_html_e( 'Discount %', 'checkflow' ); ?><input type="number" step="1" min="0" max="100" name="steps[<?php echo esc_attr( (string) $i ); ?>][bumps][{{b}}][discount_percent]" value="<?php echo esc_attr( isset( $bump['discount_percent'] ) ? $bump['discount_percent'] : '' ); ?>"></label>
			<label class="checkflow-wide"><?php esc_html_e( 'Description', 'checkflow' ); ?><input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][bumps][{{b}}][description]" value="<?php echo esc_attr( isset( $bump['description'] ) ? $bump['description'] : '' ); ?>"></label>
			<label class="checkflow-wide"><?php esc_html_e( 'Rules (JSON, optional)', 'checkflow' ); ?><input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][bumps][{{b}}][rules]" value="<?php echo esc_attr( isset( $bump['rules'] ) ? self::json_text( $bump['rules'] ) : '' ); ?>"></label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Remove bump', 'checkflow' ); ?></span></button>
		</div>
		<?php
		echo str_replace( '{{b}}', esc_attr( (string) $b ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Offer editor row.
	 *
	 * @param int|string $i     Step index.
	 * @param array|null $offer Offer.
	 * @return void
	 */
	protected static function offer_row( $i, $offer, $o = '{{o}}' ) {
		$offer = is_array( $offer ) ? $offer : array();
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-offer-row">
			<label><?php esc_html_e( 'Product', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][offers][{{o}}][product_id]" data-checkflow-index="o">
					<option value=""><?php esc_html_e( '— Select —', 'checkflow' ); ?></option>
					<?php echo self::product_options( isset( $offer['product_id'] ) ? (int) $offer['product_id'] : 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Title', 'checkflow' ); ?><input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][offers][{{o}}][title]" value="<?php echo esc_attr( isset( $offer['title'] ) ? $offer['title'] : '' ); ?>"></label>
			<label><?php esc_html_e( 'Price', 'checkflow' ); ?><input type="number" step="0.01" name="steps[<?php echo esc_attr( (string) $i ); ?>][offers][{{o}}][price]" value="<?php echo esc_attr( isset( $offer['price'] ) ? $offer['price'] : '' ); ?>" placeholder="<?php esc_attr_e( 'product price', 'checkflow' ); ?>"></label>
			<label class="checkflow-wide"><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][offers][{{o}}][charge]" value="1" <?php checked( ! empty( $offer['charge'] ) ); ?>> <?php esc_html_e( 'Charge the saved payment method after purchase', 'checkflow' ); ?>
				<span class="description"><?php esc_html_e( 'Stripe, WooPayments, PayPal, Square and Mollie orders are charged off-session against the payment method they were paid with. If the gateway declines it the offer is removed and the shopper sees a notice. Orders paid with any other gateway keep the item, and the order note says the charge must be done by hand.', 'checkflow' ); ?></span>
			</label>
			<label><?php esc_html_e( 'Accept → step', 'checkflow' ); ?><?php echo self::step_select( 'steps[' . $i . '][offers][{{o}}][accept_step]', isset( $offer['accept_step'] ) ? (string) $offer['accept_step'] : '', __( '— Next step —', 'checkflow' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
			<label><?php esc_html_e( 'Decline → step', 'checkflow' ); ?><?php echo self::step_select( 'steps[' . $i . '][offers][{{o}}][decline_step]', isset( $offer['decline_step'] ) ? (string) $offer['decline_step'] : '', __( '— Next step —', 'checkflow' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
			<label class="checkflow-wide"><?php esc_html_e( 'Description', 'checkflow' ); ?><input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][offers][{{o}}][description]" value="<?php echo esc_attr( isset( $offer['description'] ) ? $offer['description'] : '' ); ?>"></label>
			<label class="checkflow-wide"><?php esc_html_e( 'Rules (JSON, optional)', 'checkflow' ); ?><input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][offers][{{o}}][rules]" value="<?php echo esc_attr( isset( $offer['rules'] ) ? self::json_text( $offer['rules'] ) : '' ); ?>"></label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Remove offer', 'checkflow' ); ?></span></button>
		</div>
		<?php
		echo str_replace( '{{o}}', esc_attr( (string) $o ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Variant editor row.
	 *
	 * @param int|string           $i       Step index.
	 * @param Checkflow_Variant|null $variant Variant.
	 * @return void
	 */
	protected static function variant_row( $i, $variant, $v = '{{v}}', $step = null ) {
		$settings     = $variant ? $variant->settings : array();
		$body         = isset( $settings['body'] ) ? $settings['body'] : '';
		$variant_page = isset( $settings['page_id'] ) ? (int) $settings['page_id'] : 0;
		$hide         = ! empty( $settings['hide_default'] );
		$start        = isset( $settings['schedule_start'] ) ? (string) $settings['schedule_start'] : '';
		$end          = isset( $settings['schedule_end'] ) ? (string) $settings['schedule_end'] : '';
		$extra        = $settings;
		unset( $extra['body'], $extra['hide_default'], $extra['schedule_start'], $extra['schedule_end'], $extra['page_id'] );
		$weight              = $variant ? (int) $variant->weight : 50;
		$preview             = ( $variant && $variant->id && $step ) ? Checkflow_Variants::preview_url( $step, $variant ) : '';
		$variant_builder_url = $variant_page ? self::builder_url( $variant_page ) : '';
		$variant_page_status = $variant_page ? get_post_status( $variant_page ) : false;
		$variant_page_state  = ( $variant_page_status && 'trash' !== $variant_page_status ) ? ( 'publish' === $variant_page_status ? 'published' : 'draft' ) : '';
		$variant_page_warning = self::page_render_warning( $variant_page, $step );
		ob_start();
		?>
		<div class="checkflow-variant">
			<div class="checkflow-variant__head">
				<input type="hidden" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][id]" value="<?php echo esc_attr( $variant ? (string) $variant->id : '' ); ?>">
				<span class="checkflow-variant__dot" aria-hidden="true"></span>
				<input type="text" class="checkflow-variant__name" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][label]" value="<?php echo esc_attr( $variant ? $variant->label : '' ); ?>" placeholder="<?php esc_attr_e( 'Variant name (e.g. Short copy)', 'checkflow' ); ?>" aria-label="<?php esc_attr_e( 'Variant name', 'checkflow' ); ?>">
				<span class="checkflow-variant__share" data-share>—</span>
				<span class="checkflow-variant__actions">
					<?php if ( $preview ) : ?>
						<a class="button button-small" target="_blank" rel="noopener" href="<?php echo esc_url( $preview ); ?>"><?php esc_html_e( 'Preview', 'checkflow' ); ?></a>
					<?php endif; ?>
					<button type="button" class="button button-small checkflow-duplicate-variant"><?php esc_html_e( 'Duplicate', 'checkflow' ); ?></button>
					<button type="button" class="button-link checkflow-remove-row" title="<?php esc_attr_e( 'Remove variant', 'checkflow' ); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Remove variant', 'checkflow' ); ?></span></button>
				</span>
			</div>
			<div class="checkflow-variant__weight">
				<label><?php esc_html_e( 'Traffic weight', 'checkflow' ); ?></label>
				<input type="range" min="0" max="100" step="1" value="<?php echo esc_attr( (string) $weight ); ?>" data-variant-range aria-label="<?php esc_attr_e( 'Traffic weight slider', 'checkflow' ); ?>">
				<input type="number" min="0" step="1" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][weight]" value="<?php echo esc_attr( (string) $weight ); ?>" data-variant-number aria-label="<?php esc_attr_e( 'Traffic weight', 'checkflow' ); ?>">
			</div>
			<div class="checkflow-page-field">
				<label><?php esc_html_e( 'Page design (optional)', 'checkflow' ); ?>
					<?php echo self::page_select( 'steps[' . $i . '][variants][{{v}}][page_id]', $variant_page, __( '— Same page as the step —', 'checkflow' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<div class="checkflow-page-actions">
					<span class="checkflow-page-state<?php echo '' !== $variant_page_state ? ' checkflow-page-state--' . esc_attr( $variant_page_state ) : ''; ?>" data-page-state<?php echo '' === $variant_page_state ? ' hidden' : ''; ?>><?php echo esc_html( 'published' === $variant_page_state ? __( 'Published', 'checkflow' ) : ( 'draft' === $variant_page_state ? __( 'Draft', 'checkflow' ) : '' ) ); ?></span>
					<a class="button button-small checkflow-open-builder" href="<?php echo esc_url( $variant_builder_url ? $variant_builder_url : '#' ); ?>" target="_blank" rel="noopener" data-open-builder<?php echo '' === $variant_builder_url ? ' hidden' : ''; ?>><?php esc_html_e( 'Open in builder', 'checkflow' ); ?></a>
					<button type="button" class="button button-small checkflow-create-page" data-create-page><?php esc_html_e( 'Create draft page', 'checkflow' ); ?></button>
					<button type="button" class="button button-small checkflow-publish-page" data-publish-page<?php echo 'draft' === $variant_page_state ? '' : ' hidden'; ?>><?php esc_html_e( 'Publish page', 'checkflow' ); ?></button>
					<span class="checkflow-page-status" data-page-status aria-live="polite"></span>
				</div>
				<p class="checkflow-page-warning" data-page-warning<?php echo '' === $variant_page_warning ? ' hidden' : ''; ?>><?php echo esc_html( $variant_page_warning ); ?></p>
				<p class="description"><?php esc_html_e( 'Pick a page built with any builder to use as this variant’s design. Create draft page copies the selected page, or the step page when this field is empty. Leave empty to use the step’s page or the Checkflow layout.', 'checkflow' ); ?></p>
			</div>
			<label class="checkflow-textarea checkflow-variant__body"><?php esc_html_e( 'Variant content override (HTML or shortcodes)', 'checkflow' ); ?>
				<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][body]" rows="2" placeholder="<?php esc_attr_e( 'Leave empty to inherit the step content.', 'checkflow' ); ?>"><?php echo esc_textarea( $body ); ?></textarea>
			</label>
			<label class="checkflow-switch"><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][hide_default]" value="1" <?php checked( $hide ); ?>><span></span><?php esc_html_e( 'Hide the default component for this variant', 'checkflow' ); ?></label>
			<div class="checkflow-grid checkflow-variant__schedule">
				<label><?php esc_html_e( 'Starts (UTC)', 'checkflow' ); ?>
					<input type="datetime-local" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][schedule_start]" value="<?php echo esc_attr( $start ? str_replace( ' ', 'T', substr( $start, 0, 16 ) ) : '' ); ?>">
				</label>
				<label><?php esc_html_e( 'Ends (UTC)', 'checkflow' ); ?>
					<input type="datetime-local" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][schedule_end]" value="<?php echo esc_attr( $end ? str_replace( ' ', 'T', substr( $end, 0, 16 ) ) : '' ); ?>">
				</label>
			</div>
			<details class="checkflow-details checkflow-details--small">
				<summary><?php esc_html_e( 'More overrides (JSON)', 'checkflow' ); ?></summary>
				<p class="description"><?php esc_html_e( 'Optional: override bumps, offers, field/payment/shipping rules for this variant.', 'checkflow' ); ?></p>
				<input type="text" class="checkflow-mono checkflow-wide" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][settings]" value="<?php echo esc_attr( self::json_text( $extra ) ); ?>" placeholder='<?php esc_attr_e( '{"bumps":[...]}', 'checkflow' ); ?>' aria-label="<?php esc_attr_e( 'More overrides (JSON)', 'checkflow' ); ?>">
			</details>
		</div>
		<?php
		echo str_replace( '{{v}}', esc_attr( (string) $v ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Page-builder field mapping row.
	 *
	 * @param int|string $i       Step index.
	 * @param array|null $mapping Mapping (source, target).
	 * @param string     $f       Row key.
	 * @return void
	 */
	protected static function field_map_row( $i, $mapping, $f = '{{f}}' ) {
		$mapping = is_array( $mapping ) ? $mapping : array();
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-fieldmap-row">
			<label><?php esc_html_e( 'Source field selector', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_map][{{f}}][source]" value="<?php echo esc_attr( isset( $mapping['source'] ) ? $mapping['source'] : '' ); ?>" placeholder="#shipping_phone">
			</label>
			<label><?php esc_html_e( 'Checkout field', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][field_map][{{f}}][target]">
					<option value=""><?php esc_html_e( '— Select —', 'checkflow' ); ?></option>
					<?php foreach ( self::field_targets() as $target_key => $target_label ) : ?>
						<option value="<?php echo esc_attr( $target_key ); ?>" <?php selected( isset( $mapping['target'] ) ? $mapping['target'] : '', $target_key ); ?>><?php echo esc_html( $target_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Remove field mapping', 'checkflow' ); ?></span></button>
		</div>
		<?php
		echo str_replace( '{{f}}', esc_attr( (string) $f ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Localization selects shared by form and custom date field rows.
	 *
	 * @param string $prefix Field name prefix.
	 * @param array  $date   Resolved calendar settings.
	 * @return void
	 */
	protected static function calendar_local_selects( $prefix, $date ) {
		$groups = array(
			'lang'       => array( __( 'Picker language', 'checkflow' ), Checkflow_Calendar::languages() ),
			'digits'     => array( __( 'Digits', 'checkflow' ), Checkflow_Calendar::digit_sets() ),
			'week_start' => array( __( 'Week starts on', 'checkflow' ), Checkflow_Calendar::week_starts() ),
			'format'     => array( __( 'Date display', 'checkflow' ), Checkflow_Calendar::formats() ),
		);
		foreach ( $groups as $key => $group ) {
			$value = isset( $date[ $key ] ) ? $date[ $key ] : '';
			echo '<label>' . esc_html( $group[0] ) . "\n";
			echo '<select name="' . esc_attr( $prefix . '[' . $key . ']' ) . '">';
			foreach ( $group[1] as $option_value => $option_label ) {
				echo '<option value="' . esc_attr( $option_value ) . '" ' . selected( $value, $option_value, false ) . '>' . esc_html( $option_label ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo "</select>\n</label>\n";
		}
	}

	/**
	 * Form-builder field row.
	 *
	 * @param int|string $i     Step index.
	 * @param array|null $field Field config.
	 * @param string     $ff    Row key.
	 * @return void
	 */
	protected static function form_field_row( $i, $field, $ff = '{{ff}}' ) {
		$field = is_array( $field ) ? $field : array();
		$type  = isset( $field['type'] ) ? $field['type'] : 'text';
		$options_text = '';
		if ( isset( $field['options'] ) ) {
			if ( is_string( $field['options'] ) ) {
				$options_text = $field['options'];
			} elseif ( is_array( $field['options'] ) ) {
				$option_lines = array();
				foreach ( $field['options'] as $option ) {
					if ( is_array( $option ) ) {
						$option_value = isset( $option['value'] ) ? sanitize_text_field( (string) $option['value'] ) : '';
						$option_label = isset( $option['label'] ) ? sanitize_text_field( (string) $option['label'] ) : $option_value;
					} else {
						$option_value = sanitize_text_field( (string) $option );
						$option_label = $option_value;
					}
					if ( '' === $option_value ) {
						continue;
					}
					$option_lines[] = ( '' !== $option_label && $option_label !== $option_value ) ? $option_label . '|' . $option_value : $option_value;
				}
				$options_text = implode( ', ', $option_lines );
			}
		}
		$types = array(
			'text'     => __( 'Text', 'checkflow' ),
			'email'    => __( 'Email', 'checkflow' ),
			'tel'      => __( 'Phone', 'checkflow' ),
			'number'   => __( 'Number', 'checkflow' ),
			'date'     => __( 'Date', 'checkflow' ),
			'url'      => __( 'URL', 'checkflow' ),
			'textarea' => __( 'Long text', 'checkflow' ),
			'select'   => __( 'Select', 'checkflow' ),
			'radio'    => __( 'Radio', 'checkflow' ),
			'checkbox' => __( 'Checkbox', 'checkflow' ),
			'hidden'   => __( 'Hidden', 'checkflow' ),
		);
		$date    = Checkflow_Calendar::resolve_field( $field );
		$pickers = Checkflow_Calendar::pickers();
		$styles  = Checkflow_Calendar::styles();
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-formfield-row">
			<label><?php esc_html_e( 'Name', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][name]" value="<?php echo esc_attr( isset( $field['name'] ) ? $field['name'] : '' ); ?>" placeholder="email">
			</label>
			<label><?php esc_html_e( 'Label', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][label]" value="<?php echo esc_attr( isset( $field['label'] ) ? $field['label'] : '' ); ?>">
			</label>
			<label><?php esc_html_e( 'Type', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][type]">
					<?php foreach ( $types as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $type, $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Calendar', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][calendar]">
					<?php foreach ( Checkflow_Calendar::calendars() as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $date['calendar'], $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Picker library', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][picker]">
					<?php foreach ( $pickers as $value => $picker ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $date['picker'], $value ); ?>><?php echo esc_html( isset( $picker['label'] ) ? $picker['label'] : $value ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Picker style', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][style]">
					<?php foreach ( $styles as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $date['style'], $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<?php self::calendar_local_selects( 'steps[' . (string) $i . '][form_fields][{{ff}}]', $date ); ?>
			<label><?php esc_html_e( 'Placeholder', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][placeholder]" value="<?php echo esc_attr( isset( $field['placeholder'] ) ? $field['placeholder'] : '' ); ?>">
			</label>
			<label><?php esc_html_e( 'Options (select/radio, one per line or comma)', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][options]" value="<?php echo esc_attr( $options_text ); ?>" placeholder="Basic, Pro">
			</label>
			<label><?php esc_html_e( 'Default value', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][default]" value="<?php echo esc_attr( isset( $field['default'] ) ? $field['default'] : '' ); ?>" placeholder="Basic">
			</label>
			<label><?php esc_html_e( 'Show only when (source)', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" list="checkflow-source-keys" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][show_if_source]" value="<?php echo esc_attr( isset( $field['show_if']['source'] ) ? $field['show_if']['source'] : '' ); ?>" placeholder="field.plan">
			</label>
			<label><?php esc_html_e( 'Operator', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][show_if_operator]">
					<option value=""><?php esc_html_e( 'Always show', 'checkflow' ); ?></option>
					<?php foreach ( Checkflow_Conditions::operators() as $op_key => $op_label ) : ?>
						<option value="<?php echo esc_attr( $op_key ); ?>" <?php selected( isset( $field['show_if']['operator'] ) ? $field['show_if']['operator'] : '', $op_key ); ?>><?php echo esc_html( $op_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Value', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][show_if_value]" value="<?php echo esc_attr( isset( $field['show_if']['value'] ) ? $field['show_if']['value'] : '' ); ?>">
			</label>
			<label class="checkflow-check"><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][required]" value="1" <?php checked( ! empty( $field['required'] ) ); ?>> <?php esc_html_e( 'Required', 'checkflow' ); ?></label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Remove field', 'checkflow' ); ?></span></button>
		</div>
		<?php
		echo str_replace( '{{ff}}', esc_attr( (string) $ff ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Custom checkout field row.
	 *
	 * @param int|string $i     Step index.
	 * @param array|null $field Custom field config.
	 * @param string     $cf    Row key.
	 * @return void
	 */
	protected static function custom_field_row( $i, $field, $cf = '{{cf}}' ) {
		$field = is_array( $field ) ? $field : array();
		$type  = isset( $field['type'] ) ? (string) $field['type'] : 'text';
		$types = array(
			'text'     => __( 'Text', 'checkflow' ),
			'textarea' => __( 'Long text', 'checkflow' ),
			'select'   => __( 'Select', 'checkflow' ),
			'checkbox' => __( 'Checkbox', 'checkflow' ),
			'number'   => __( 'Number', 'checkflow' ),
			'tel'      => __( 'Phone', 'checkflow' ),
			'email'    => __( 'Email', 'checkflow' ),
			'date'     => __( 'Date', 'checkflow' ),
		);
		if ( ! isset( $types[ $type ] ) ) {
			$type = 'text';
		}
		$date         = Checkflow_Calendar::resolve_field( $field );
		$pickers      = Checkflow_Calendar::pickers();
		$styles       = Checkflow_Calendar::styles();
		$options_text = self::custom_options_text( isset( $field['options'] ) ? $field['options'] : array() );
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-customfield-row">
			<label><?php esc_html_e( 'Field key', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][custom][{{cf}}][key]" value="<?php echo esc_attr( isset( $field['key'] ) ? $field['key'] : '' ); ?>" placeholder="delivery_date">
			</label>
			<label><?php esc_html_e( 'Label', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][custom][{{cf}}][label]" value="<?php echo esc_attr( isset( $field['label'] ) ? $field['label'] : '' ); ?>">
			</label>
			<label><?php esc_html_e( 'Type', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][custom][{{cf}}][type]">
					<?php foreach ( $types as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $type, $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Calendar', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][custom][{{cf}}][calendar]">
					<?php foreach ( Checkflow_Calendar::calendars() as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $date['calendar'], $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Picker library', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][custom][{{cf}}][picker]">
					<?php foreach ( $pickers as $value => $picker ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $date['picker'], $value ); ?>><?php echo esc_html( isset( $picker['label'] ) ? $picker['label'] : $value ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Picker style', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][custom][{{cf}}][style]">
					<?php foreach ( $styles as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $date['style'], $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<?php self::calendar_local_selects( 'steps[' . (string) $i . '][field_rules][custom][{{cf}}]', $date ); ?>
			<label><?php esc_html_e( 'Placeholder', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][custom][{{cf}}][placeholder]" value="<?php echo esc_attr( isset( $field['placeholder'] ) ? $field['placeholder'] : '' ); ?>">
			</label>
			<label><?php esc_html_e( 'Options (select, one per line or comma)', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][custom][{{cf}}][options]" value="<?php echo esc_attr( $options_text ); ?>" placeholder="Basic, Pro">
			</label>
			<label class="checkflow-check"><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][custom][{{cf}}][required]" value="1" <?php checked( ! empty( $field['required'] ) ); ?>> <?php esc_html_e( 'Required', 'checkflow' ); ?></label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Remove custom field', 'checkflow' ); ?></span></button>
		</div>
		<?php
		echo str_replace( '{{cf}}', esc_attr( (string) $cf ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Write custom field options as label|value items.
	 *
	 * @param mixed $options Stored options.
	 * @return string
	 */
	protected static function custom_options_text( $options ) {
		if ( is_string( $options ) ) {
			return $options;
		}
		$lines = array();
		foreach ( (array) $options as $option ) {
			if ( is_array( $option ) ) {
				$value = isset( $option['value'] ) && is_scalar( $option['value'] ) ? sanitize_text_field( (string) $option['value'] ) : '';
				$label = isset( $option['label'] ) && is_scalar( $option['label'] ) ? sanitize_text_field( (string) $option['label'] ) : $value;
			} else {
				$value = is_scalar( $option ) ? sanitize_text_field( (string) $option ) : '';
				$label = $value;
			}
			if ( '' === $value ) {
				continue;
			}
			$lines[] = ( '' !== $label && $label !== $value ) ? $label . '|' . $value : $value;
		}
		return implode( ', ', $lines );
	}

	/**
	 * Prefill rule row.
	 *
	 * @param int|string $i    Step index.
	 * @param array|null $rule Rule config.
	 * @param string     $p    Row key.
	 * @return void
	 */
	protected static function prefill_row( $i, $rule, $p = '{{p}}' ) {
		$rule   = is_array( $rule ) ? $rule : array();
		$source = isset( $rule['source'] ) ? $rule['source'] : 'query';
		$sources = array(
			'query'   => __( 'Query string', 'checkflow' ),
			'post'    => __( 'POST data', 'checkflow' ),
			'cookie'  => __( 'Cookie', 'checkflow' ),
			'session' => __( 'Data from a previous step', 'checkflow' ),
		);
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-prefill-row">
			<label><?php esc_html_e( 'Source', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][prefill][{{p}}][source]">
					<?php foreach ( $sources as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $source, $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Parameter', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][prefill][{{p}}][key]" value="<?php echo esc_attr( isset( $rule['key'] ) ? $rule['key'] : '' ); ?>" placeholder="utm_campaign">
			</label>
			<label><?php esc_html_e( 'Field selector or name', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][prefill][{{p}}][target]" value="<?php echo esc_attr( isset( $rule['target'] ) ? $rule['target'] : '' ); ?>" placeholder="#billing_phone">
			</label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Remove prefill rule', 'checkflow' ); ?></span></button>
		</div>
		<?php
		echo str_replace( '{{p}}', esc_attr( (string) $p ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Branch (redirect + webhook/email) row.
	 *
	 * @param int|string $i      Step index.
	 * @param array|null $branch Branch config.
	 * @param string     $br     Row key.
	 * @return void
	 */
	protected static function branch_row( $i, $branch, $br = '{{br}}' ) {
		$branch = is_array( $branch ) ? $branch : array();
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-branch-row">
			<label><?php esc_html_e( 'Branch name', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][label]" value="<?php echo esc_attr( isset( $branch['label'] ) ? $branch['label'] : '' ); ?>" placeholder="Pro lead">
			</label>
			<label><?php esc_html_e( 'Then go to step', 'checkflow' ); ?>
				<?php echo self::step_select( 'steps[' . $i . '][branches][{{br}}][redirect_step]', isset( $branch['redirect_step'] ) ? (string) $branch['redirect_step'] : '', __( '— Keep the normal next step —', 'checkflow' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</label>
			<label><?php esc_html_e( 'Webhook URL', 'checkflow' ); ?>
				<input type="url" name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][webhook_url]" value="<?php echo esc_attr( isset( $branch['webhook_url'] ) ? $branch['webhook_url'] : '' ); ?>" placeholder="https://example.com/hooks/lead">
			</label>
			<label><?php esc_html_e( 'Method', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][webhook_method]">
					<option value="POST" <?php selected( isset( $branch['webhook_method'] ) ? $branch['webhook_method'] : 'POST', 'POST' ); ?>>POST</option>
					<option value="GET" <?php selected( isset( $branch['webhook_method'] ) ? $branch['webhook_method'] : 'POST', 'GET' ); ?>>GET</option>
				</select>
			</label>
			<label><?php esc_html_e( 'Email a CRM or inbox', 'checkflow' ); ?>
				<input type="email" name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][notify_email]" value="<?php echo esc_attr( isset( $branch['notify_email'] ) ? $branch['notify_email'] : '' ); ?>" placeholder="leads@example.com">
			</label>
			<label><?php esc_html_e( 'Email subject', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][notify_subject]" value="<?php echo esc_attr( isset( $branch['notify_subject'] ) ? $branch['notify_subject'] : '' ); ?>" placeholder="New {{data.plan}} lead">
			</label>
			<label class="checkflow-wide"><?php esc_html_e( 'Email body (plain text, tokens allowed)', 'checkflow' ); ?>
				<textarea rows="3" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][notify_body]" placeholder="Email: {{data.email}}"><?php echo esc_textarea( isset( $branch['notify_body'] ) ? $branch['notify_body'] : '' ); ?></textarea>
			</label>
			<label class="checkflow-wide"><?php esc_html_e( 'Rules (JSON, empty = always)', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][rules]" value="<?php echo esc_attr( isset( $branch['rules'] ) ? self::json_text( $branch['rules'] ) : '' ); ?>" placeholder='{"all":[{"source":"data.plan","operator":"is","value":"pro"}]}'>
			</label>
			<label class="checkflow-wide"><?php esc_html_e( 'Payload override (JSON)', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][payload]" value="<?php echo esc_attr( isset( $branch['payload'] ) ? self::json_text( $branch['payload'] ) : '' ); ?>" placeholder='{"crm":{"email":"{{data.email}}"}}'>
			</label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Remove branch', 'checkflow' ); ?></span></button>
		</div>
		<?php
		echo str_replace( '{{br}}', esc_attr( (string) $br ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Convert stored condition rules back into repeater rows.
	 *
	 * @param mixed $rules       Stored rules.
	 * @param bool  $with_target Whether the rules hide/allow named targets.
	 * @return array
	 */
	protected static function rules_to_rows( $rules, $with_target ) {
		$rows = array();
		if ( ! is_array( $rules ) ) {
			return $rows;
		}
		if ( ! $with_target ) {
			$flat = isset( $rules['all'] ) && is_array( $rules['all'] ) ? $rules['all'] : array();
			if ( ! $flat && isset( $rules['source'] ) ) {
				$flat = array( $rules );
			}
			$seen = array();
			foreach ( $flat as $rule ) {
				$row = self::row_from_rule( $rule );
				if ( ! $row ) {
					continue;
				}
				// Stores written before the dedupe fix can hold the same rule
				// several times; show it once so one save collapses it.
				$signature = self::rule_signature( $rule );
				if ( isset( $seen[ $signature ] ) ) {
					continue;
				}
				$seen[ $signature ] = true;
				$rows[]             = $row;
			}
			return $rows;
		}
		$seen = array();
		foreach ( $rules as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$inner = isset( $entry['rules'] ) && is_array( $entry['rules'] ) ? $entry['rules'] : array();
			$flat  = isset( $inner['all'] ) && is_array( $inner['all'] ) ? $inner['all'] : array();
			if ( ! $flat && isset( $inner['source'] ) ) {
				$flat = array( $inner );
			}
			// A row carries exactly one rule with targets. Entries with more
			// rules stay in the JSON box instead of being truncated here.
			if ( 1 !== count( $flat ) ) {
				continue;
			}
			$row = self::row_from_rule( reset( $flat ) );
			if ( ! $row ) {
				continue;
			}
			$signature = self::entry_signature( $entry );
			if ( isset( $seen[ $signature ] ) ) {
				continue;
			}
			$seen[ $signature ] = true;
			$targets            = array();
			if ( ! empty( $entry['hide'] ) ) {
				$row['action'] = 'hide';
				$targets       = (array) $entry['hide'];
			} elseif ( ! empty( $entry['allow'] ) ) {
				$row['action'] = 'allow';
				$targets       = (array) $entry['allow'];
			}
			$row['targets'] = implode( ', ', array_map( 'strval', $targets ) );
			$rows[]         = $row;
		}
		return $rows;
	}

	/**
	 * The part of a rule set that the builder rows do not already show.
	 *
	 * The advanced textareas are prefilled from storage, so echoing the rows
	 * back into them made every save append those rows again. Only rules with
	 * no row representation are rendered there, and saving merges the two
	 * halves with duplicates removed.
	 *
	 * @param mixed $rules       Stored rules.
	 * @param bool  $with_target Whether the rules target gateways/methods.
	 * @return array
	 */
	protected static function rules_remainder( $rules, $with_target ) {
		if ( ! is_array( $rules ) || ! $rules ) {
			return array();
		}
		if ( ! $with_target ) {
			if ( isset( $rules['source'] ) ) {
				return array();
			}
			if ( ! isset( $rules['all'] ) || ! is_array( $rules['all'] ) ) {
				return $rules;
			}
			$rest = $rules;
			unset( $rest['all'] );
			return $rest;
		}
		$keep = array();
		foreach ( $rules as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$inner = isset( $entry['rules'] ) && is_array( $entry['rules'] ) ? $entry['rules'] : array();
			$flat  = isset( $inner['all'] ) && is_array( $inner['all'] ) ? $inner['all'] : array();
			if ( ! $flat && isset( $inner['source'] ) ) {
				$flat = array( $inner );
			}
			$has_targets = ! empty( $entry['hide'] ) || ! empty( $entry['allow'] );
			if ( 1 === count( $flat ) && $has_targets ) {
				continue;
			}
			$keep[] = $entry;
		}
		return $keep;
	}

	/**
	 * The part of the field rules that the editor rows do not show.
	 *
	 * @param mixed $rules Stored field rules.
	 * @return array
	 */
	protected static function field_rules_remainder( $rules ) {
		if ( ! is_array( $rules ) ) {
			return array();
		}
		foreach ( array( 'hide', 'require', 'optional', 'labels', 'placeholders', 'defaults', 'conditional', 'custom', 'smart_country' ) as $key ) {
			unset( $rules[ $key ] );
		}
		return $rules;
	}

	/**
	 * Stable identity of a single rule, for de-duplication.
	 *
	 * @param mixed $rule Rule.
	 * @return string
	 */
	protected static function rule_signature( $rule ) {
		if ( ! is_array( $rule ) || empty( $rule['source'] ) ) {
			return '';
		}
		$value = isset( $rule['value'] ) ? $rule['value'] : '';
		if ( is_array( $value ) ) {
			$value = array_map( 'strval', $value );
			sort( $value );
		} else {
			$value = trim( (string) $value );
		}
		return strtolower( (string) $rule['source'] ) . '|' . ( isset( $rule['operator'] ) ? (string) $rule['operator'] : 'is' ) . '|' . wp_json_encode( $value );
	}

	/**
	 * Stable identity of a gateway/shipping rule entry.
	 *
	 * @param mixed $entry Entry.
	 * @return string
	 */
	protected static function entry_signature( $entry ) {
		$inner = isset( $entry['rules'] ) && is_array( $entry['rules'] ) ? $entry['rules'] : array();
		$flat  = isset( $inner['all'] ) && is_array( $inner['all'] ) ? $inner['all'] : array();
		if ( ! $flat && isset( $inner['source'] ) ) {
			$flat = array( $inner );
		}
		$rules = array();
		foreach ( $flat as $rule ) {
			$rules[] = self::rule_signature( $rule );
		}
		sort( $rules );
		$hide  = array_map( 'strval', (array) ( isset( $entry['hide'] ) ? $entry['hide'] : array() ) );
		$allow = array_map( 'strval', (array) ( isset( $entry['allow'] ) ? $entry['allow'] : array() ) );
		sort( $hide );
		sort( $allow );
		return implode( ';', $rules ) . '|h:' . implode( ',', $hide ) . '|a:' . implode( ',', $allow );
	}

	/**
	 * Remove repeated rules, keeping the first occurrence and order.
	 *
	 * @param array $rules Flat rule list.
	 * @return array
	 */
	protected static function dedupe_rules( $rules ) {
		$clean = array();
		$seen  = array();
		foreach ( (array) $rules as $rule ) {
			$signature = self::rule_signature( $rule );
			if ( '' === $signature || isset( $seen[ $signature ] ) ) {
				continue;
			}
			$seen[ $signature ] = true;
			$clean[]            = $rule;
		}
		return $clean;
	}

	/**
	 * Remove repeated gateway/shipping entries, keeping the first occurrence.
	 *
	 * @param array $entries Entries.
	 * @return array
	 */
	protected static function dedupe_entries( $entries ) {
		$clean = array();
		$seen  = array();
		foreach ( (array) $entries as $entry ) {
			$signature = self::entry_signature( $entry );
			if ( isset( $seen[ $signature ] ) ) {
				continue;
			}
			$seen[ $signature ] = true;
			$clean[]            = $entry;
		}
		return $clean;
	}

	/**
	 * A single condition rule as a repeater row.
	 *
	 * @param mixed $rule Rule.
	 * @return array
	 */
	protected static function row_from_rule( $rule ) {
		if ( ! is_array( $rule ) || empty( $rule['source'] ) ) {
			return array();
		}
		$value = isset( $rule['value'] ) ? $rule['value'] : '';
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_map( 'strval', $value ) );
		}
		return array(
			'source'   => (string) $rule['source'],
			'operator' => isset( $rule['operator'] ) ? (string) $rule['operator'] : 'is',
			'value'    => (string) $value,
		);
	}

	/**
	 * Condition rule editor row.
	 *
	 * @param int|string $i           Step index.
	 * @param string     $group       Repeater group name.
	 * @param array|null $rule        Rule values.
	 * @param string|int $row_key     Row placeholder.
	 * @param bool       $with_target Whether the row targets gateways/methods.
	 * @return void
	 */
	protected static function rule_row( $i, $group, $rule, $row_key = '{{r}}', $with_target = false ) {
		$rule    = is_array( $rule ) ? $rule : array();
		$source  = isset( $rule['source'] ) ? (string) $rule['source'] : '';
		$action  = isset( $rule['action'] ) ? (string) $rule['action'] : 'hide';
		$targets = isset( $rule['targets'] ) ? $rule['targets'] : '';
		$targets = is_array( $targets ) ? $targets : array_filter( array_map( 'trim', explode( ',', (string) $targets ) ) );
		$choices = array();
		if ( $with_target ) {
			$choices = 'payment_rows' === $group ? Checkflow_Rules::gateway_choices() : Checkflow_Rules::shipping_choices();
		}
		$name = 'steps[' . $i . '][' . $group . '][{{r}}]';
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-rule-row checkflow-condition-row">
			<div class="checkflow-condition">
				<span class="checkflow-condition__prefix"><?php esc_html_e( 'If', 'checkflow' ); ?></span>
				<label class="checkflow-condition__source-wrap">
					<span class="screen-reader-text"><?php esc_html_e( 'Field or value', 'checkflow' ); ?></span>
					<?php echo self::source_select( $name, $source ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<?php echo self::condition_controls( $name, $rule ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php if ( $with_target ) : ?>
					<label class="checkflow-condition__action">
						<span class="screen-reader-text"><?php esc_html_e( 'Action', 'checkflow' ); ?></span>
						<select name="<?php echo esc_attr( $name ); ?>[action]">
							<option value="hide" <?php selected( $action, 'hide' ); ?>><?php esc_html_e( 'hide', 'checkflow' ); ?></option>
							<option value="allow" <?php selected( $action, 'allow' ); ?>><?php esc_html_e( 'allow only', 'checkflow' ); ?></option>
						</select>
					</label>
					<label class="checkflow-condition__targets">
						<span class="checkflow-condition__targets-label"><?php esc_html_e( 'Methods', 'checkflow' ); ?></span>
						<select multiple size="<?php echo esc_attr( (string) min( 5, max( 2, count( $choices ) ) ) ); ?>" name="<?php echo esc_attr( $name ); ?>[targets][]">
							<?php foreach ( $choices as $choice_id => $choice_label ) : ?>
								<option value="<?php echo esc_attr( $choice_id ); ?>" <?php selected( in_array( $choice_id, $targets, true ) ); ?>><?php echo esc_html( $choice_label ); ?></option>
							<?php endforeach; ?>
							<?php
							// A gateway or method the rule references may be disabled or
							// no longer installed. Keep it selected and named instead of
							// dropping it on the next save.
							foreach ( $targets as $target_id ) :
								if ( isset( $choices[ $target_id ] ) ) :
									continue;
								endif;
								?>
								<option value="<?php echo esc_attr( $target_id ); ?>" selected><?php echo esc_html( $target_id . ' ' . __( '(not available)', 'checkflow' ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
				<?php endif; ?>
				<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span> <span class="screen-reader-text"><?php esc_html_e( 'Remove rule', 'checkflow' ); ?></span></button>
			</div>
			<p class="checkflow-condition__summary" data-condition-summary aria-live="polite"></p>
		</div>
		<?php
		echo str_replace( '{{r}}', esc_attr( (string) $row_key ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * One audience segment in the funnel settings: a name and its rule rows.
	 *
	 * The row names carry the segment id rather than its position, so
	 * renaming a segment does not repoint the rules that name it, and the
	 * id is submitted with the rules so a new segment keeps the id the
	 * pickers already added it under.
	 *
	 * @param array|null $segment Segment (id, name, rules).
	 * @param string     $key     Input key and segment id.
	 * @return string
	 */
	protected static function segment_row( $segment, $key = '{{s}}' ) {
		$segment = is_array( $segment ) ? $segment : array();
		$id      = isset( $segment['id'] ) ? (string) $segment['id'] : '';
		$name    = isset( $segment['name'] ) ? (string) $segment['name'] : '';
		$rules     = self::rules_to_rows( isset( $segment['rules'] ) ? $segment['rules'] : array(), false );
		$remainder = self::rules_remainder( isset( $segment['rules'] ) ? $segment['rules'] : array(), false );
		ob_start();
		?>
		<div class="checkflow-segment checkflow-repeater-row">
			<div class="checkflow-segment__head">
				<label class="checkflow-segment__name">
					<span class="screen-reader-text"><?php esc_html_e( 'Segment name', 'checkflow' ); ?></span>
					<input type="text" name="segments[<?php echo esc_attr( $key ); ?>][name]" value="<?php echo esc_attr( $name ); ?>" placeholder="<?php esc_attr_e( 'VIP customers', 'checkflow' ); ?>" data-segment-name>
				</label>
				<input type="hidden" name="segments[<?php echo esc_attr( $key ); ?>][id]" value="<?php echo esc_attr( $id ); ?>" data-segment-id>
				<span class="checkflow-segment__slug checkflow-mono" data-segment-slug><?php echo esc_html( '' !== $id ? 'segment.' . $id : '' ); ?></span>
				<?php $segment_uses = '' !== (string) $id ? Checkflow_Segments::usage_for( $id ) : array(); ?>
				<?php $segment_is_not_uses = '' !== (string) $id ? Checkflow_Segments::is_not_usage_for( $id ) : array(); ?>
				<button type="button" class="button-link checkflow-remove-row"<?php echo $segment_uses ? ' data-segment-uses="' . esc_attr( implode( "\n", $segment_uses ) ) . '"' : ''; ?><?php echo $segment_is_not_uses ? ' data-segment-is-not-uses="' . esc_attr( implode( "\n", $segment_is_not_uses ) ) . '"' : ''; ?>><span class="dashicons dashicons-trash" aria-hidden="true"></span> <span class="screen-reader-text"><?php esc_html_e( 'Remove segment', 'checkflow' ); ?></span></button>
			</div>
			<?php if ( '' !== (string) $id ) : ?>
				<p class="checkflow-segment__usage" data-segment-usage>
					<?php if ( $segment_uses ) : ?>
						<?php echo esc_html( sprintf( /* translators: %d rules */ _n( 'Used by %d rule:', 'Used by %d rules:', count( $segment_uses ), 'checkflow' ), count( $segment_uses ) ) ); ?>
						<?php foreach ( $segment_uses as $segment_use ) : ?>
							<span class="checkflow-segment__use"><?php echo esc_html( $segment_use ); ?></span>
						<?php endforeach; ?>
					<?php else : ?>
						<?php esc_html_e( 'Not used by any rule yet.', 'checkflow' ); ?>
					<?php endif; ?>
				</p>
			<?php endif; ?>
			<div class="checkflow-segmentrule-rows">
				<?php foreach ( $rules as $index => $rule_row ) : ?>
					<?php self::segment_rule_row( $key, $rule_row, $index ); ?>
				<?php endforeach; ?>
			</div>
			<div class="checkflow-row-template" hidden>
				<?php self::segment_rule_row( $key, null, '{{r}}' ); ?>
			</div>
			<button type="button" class="button checkflow-add-segmentrule"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add rule', 'checkflow' ); ?></button>
			<label class="checkflow-wide">
				<span class="checkflow-label"><?php esc_html_e( 'Advanced rules (JSON)', 'checkflow' ); ?></span>
				<textarea name="segments[<?php echo esc_attr( $key ); ?>][rules_json]" rows="3" class="checkflow-mono" placeholder='<?php echo esc_attr( '{"any":[…]}, {"none":[…]}, or more {"all":[…]} rules' ); ?>'><?php echo esc_textarea( $remainder ? (string) wp_json_encode( $remainder, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) : '' ); ?></textarea>
			</label>
			<p class="description"><?php esc_html_e( 'The rows must all match for the segment to match. A segment with no rules matches every visitor. A rule can test another segment, up to the condition depth limit. The JSON box takes the grouped rules the rows cannot show (any / none, or a hand-written all group); it is merged with the rows on save.', 'checkflow' ); ?></p>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * One rule inside an audience segment.
	 *
	 * @param string     $key     Segment id (or template placeholder).
	 * @param array|null $rule    Rule values.
	 * @param string|int $row_key Row placeholder.
	 * @return void
	 */
	protected static function segment_rule_row( $key, $rule, $row_key = '{{r}}' ) {
		$rule = is_array( $rule ) ? $rule : array();
		$name = 'segments[' . $key . '][rules][{{r}}]';
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-rule-row checkflow-condition-row">
			<div class="checkflow-condition">
				<span class="checkflow-condition__prefix"><?php esc_html_e( 'If', 'checkflow' ); ?></span>
				<label class="checkflow-condition__source-wrap">
					<span class="screen-reader-text"><?php esc_html_e( 'Field or value', 'checkflow' ); ?></span>
					<?php echo self::source_select( $name, isset( $rule['source'] ) ? (string) $rule['source'] : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<?php echo self::condition_controls( $name, $rule ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span> <span class="screen-reader-text"><?php esc_html_e( 'Remove rule', 'checkflow' ); ?></span></button>
			</div>
			<p class="checkflow-condition__summary" data-condition-summary aria-live="polite"></p>
		</div>
		<?php
		echo str_replace( '{{r}}', esc_attr( (string) $row_key ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Coupon rules normalized for the editor rows.
	 *
	 * @param array $rules Stored rules (one condition + coupon code each).
	 * @return array[]
	 */
	protected static function coupon_rows( $rules ) {
		$rows = array();
		foreach ( (array) $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['code'] ) ) {
				continue;
			}
			$value = isset( $rule['value'] ) ? $rule['value'] : '';
			if ( is_array( $value ) ) {
				$value = implode( ', ', $value );
			}
			$rows[] = array(
				'source'   => isset( $rule['source'] ) ? (string) $rule['source'] : '',
				'operator' => isset( $rule['operator'] ) ? (string) $rule['operator'] : 'is',
				'value'    => (string) $value,
				'code'     => (string) $rule['code'],
			);
		}
		return $rows;
	}

	/**
	 * Coupon rule editor row.
	 *
	 * @param int|string $i   Step index.
	 * @param array|null $row Row values.
	 * @param string|int $cr  Row placeholder.
	 * @return void
	 */
	protected static function coupon_row( $i, $row, $cr = '{{r}}' ) {
		$row   = is_array( $row ) ? $row : array();
		$code  = isset( $row['code'] ) ? (string) $row['code'] : '';
		$name  = 'steps[' . $i . '][coupon_rows][{{r}}]';
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-rule-row checkflow-coupon-row checkflow-condition-row">
			<div class="checkflow-condition">
				<span class="checkflow-condition__prefix"><?php esc_html_e( 'If', 'checkflow' ); ?></span>
				<label class="checkflow-condition__source-wrap">
					<span class="screen-reader-text"><?php esc_html_e( 'Field or value', 'checkflow' ); ?></span>
					<?php echo self::source_select( $name, isset( $row['source'] ) ? (string) $row['source'] : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<?php echo self::condition_controls( $name, $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<label class="checkflow-condition__code">
					<span><?php esc_html_e( 'apply coupon', 'checkflow' ); ?></span>
					<input type="text" class="checkflow-mono" name="<?php echo esc_attr( $name ); ?>[code]" value="<?php echo esc_attr( $code ); ?>" placeholder="SAVE10">
				</label>
				<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span> <span class="screen-reader-text"><?php esc_html_e( 'Remove rule', 'checkflow' ); ?></span></button>
			</div>
			<p class="checkflow-condition__summary" data-condition-summary aria-live="polite"></p>
		</div>
		<?php
		echo str_replace( '{{r}}', esc_attr( (string) $cr ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Field visibility row.
	 *
	 * @param int|string $i       Step index.
	 * @param array|null $row     Row values.
	 * @param string|int $fc      Row placeholder.
	 * @param array|null $targets Fields the picker offers.
	 * @return void
	 */
	protected static function field_condition_row( $i, $row, $fc = '{{fc}}', $targets = null ) {
		$row      = is_array( $row ) ? $row : array();
		$field    = isset( $row['field'] ) ? (string) $row['field'] : '';
		$targets  = is_array( $targets ) ? $targets : Checkflow_Fields::known_fields();
		$name  = 'steps[' . $i . '][field_rules][conditional][{{fc}}]';
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-rule-row checkflow-fieldcond-row checkflow-condition-row">
			<div class="checkflow-condition">
				<span class="checkflow-condition__prefix"><?php esc_html_e( 'Show', 'checkflow' ); ?></span>
				<label class="checkflow-condition__field-pick">
					<span class="screen-reader-text"><?php esc_html_e( 'Checkout field', 'checkflow' ); ?></span>
					<select name="<?php echo esc_attr( $name ); ?>[field]">
						<option value=""><?php esc_html_e( '— Pick a field —', 'checkflow' ); ?></option>
						<?php foreach ( $targets as $field_key => $field_label ) : ?>
							<option value="<?php echo esc_attr( $field_key ); ?>" <?php selected( $field, $field_key ); ?>><?php echo esc_html( $field_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<span class="checkflow-condition__prefix"><?php esc_html_e( 'when', 'checkflow' ); ?></span>
				<label class="checkflow-condition__source-wrap">
					<span class="screen-reader-text"><?php esc_html_e( 'Field or value', 'checkflow' ); ?></span>
					<?php echo self::source_select( $name, isset( $row['source'] ) ? (string) $row['source'] : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<?php echo self::condition_controls( $name, $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span> <span class="screen-reader-text"><?php esc_html_e( 'Remove rule', 'checkflow' ); ?></span></button>
			</div>
			<p class="checkflow-condition__summary" data-condition-summary aria-live="polite"></p>
		</div>
		<?php
		echo str_replace( '{{fc}}', esc_attr( (string) $fc ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * WooCommerce fields available as mapping targets.
	 *
	 * @return array<string,string>
	 */
	protected static function field_targets() {
		$targets = array(
			'billing_first_name' => __( 'Billing: first name', 'checkflow' ),
			'billing_last_name'  => __( 'Billing: last name', 'checkflow' ),
			'billing_company'    => __( 'Billing: company', 'checkflow' ),
			'billing_country'    => __( 'Billing: country', 'checkflow' ),
			'billing_address_1'  => __( 'Billing: address line 1', 'checkflow' ),
			'billing_address_2'  => __( 'Billing: address line 2', 'checkflow' ),
			'billing_city'       => __( 'Billing: city', 'checkflow' ),
			'billing_state'      => __( 'Billing: state', 'checkflow' ),
			'billing_postcode'   => __( 'Billing: postcode', 'checkflow' ),
			'billing_phone'      => __( 'Billing: phone', 'checkflow' ),
			'billing_email'      => __( 'Billing: email', 'checkflow' ),
			'shipping_first_name' => __( 'Shipping: first name', 'checkflow' ),
			'shipping_last_name' => __( 'Shipping: last name', 'checkflow' ),
			'shipping_address_1' => __( 'Shipping: address line 1', 'checkflow' ),
			'shipping_city'      => __( 'Shipping: city', 'checkflow' ),
			'shipping_postcode'  => __( 'Shipping: postcode', 'checkflow' ),
			'shipping_phone'     => __( 'Shipping: phone', 'checkflow' ),
			'order_comments'     => __( 'Order notes', 'checkflow' ),
		);

		/**
		 * Filter the checkout fields offered as mapping targets.
		 *
		 * @param array $targets Field key => label.
		 */
		return apply_filters( 'checkflow_field_map_targets', $targets );
	}

	/**
	 * Product <option> list.
	 *
	 * @param int $selected Selected product.
	 * @return string
	 */
	protected static function product_options( $selected ) {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return '';
		}
		$products = wc_get_products(
			array(
				'limit'   => 300,
				'status'  => array( 'publish', 'draft' ),
				'orderby' => 'title',
				'order'   => 'ASC',
			)
		);
		$html = '';
		foreach ( $products as $product ) {
			$html .= '<option value="' . esc_attr( (string) $product->get_id() ) . '" ' . selected( $selected, $product->get_id(), false ) . '>' . esc_html( $product->get_name() . ' (#' . $product->get_id() . ')' ) . '</option>';
		}
		return $html;
	}

	/**
	 * Encode JSON for a textarea/input.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	protected static function json_text( $value ) {
		if ( ! $value ) {
			return '';
		}
		return (string) wp_json_encode( $value );
	}

	/**
	 * Note listing revenue amounts in currencies without a conversion rate.
	 *
	 * @param array $unconverted Currency code => original amount.
	 * @return string Plain text, empty when every currency converted.
	 */
	protected static function unconverted_revenue_note( $unconverted ) {
		if ( ! is_array( $unconverted ) || ! $unconverted ) {
			return '';
		}
		$parts = array();
		foreach ( $unconverted as $currency => $amount ) {
			$parts[] = html_entity_decode( wp_strip_all_tags( checkflow_price( (float) $amount, (string) $currency ) ), ENT_QUOTES, 'UTF-8' );
		}
		/* translators: %s: comma-separated amounts in currencies that had no conversion rate. */
		return sprintf( __( 'Not converted: %s', 'checkflow' ), implode( ', ', $parts ) );
	}

	/**
	 * Statistics screen.
	 *
	 * @return void
	 */
	public static function screen_stats() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::notice();
		$funnels   = Checkflow_Repository::all();
		$funnel_id = isset( $_GET['funnel_id'] ) ? (int) $_GET['funnel_id'] : ( $funnels ? $funnels[0]->id : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$days      = isset( $_GET['days'] ) ? max( 1, (int) $_GET['days'] ) : 30; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$funnel    = $funnel_id ? Checkflow_Repository::get( $funnel_id ) : null;
		$fresh     = isset( $_GET['cf_refresh'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['cf_refresh'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$totals       = $funnel ? Checkflow_Stats::cached_totals( $funnel_id, $days, $fresh ) : array();
		$steps        = $funnel ? Checkflow_Stats::cached_steps( $funnel_id, $days, $fresh ) : array();
		$revenue_note = self::unconverted_revenue_note( isset( $totals['revenue_unconverted'] ) ? $totals['revenue_unconverted'] : array() );
		$old_confirm_before = '';
		$old_confirm_scope  = 'funnel';
		$old_confirm_count  = 0;
		if ( isset( $_GET['cf_old_confirm'], $_GET['old_before'], $_GET['old_scope'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['cf_old_confirm'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$old_confirm_before = checkflow_utc_cutoff( sanitize_text_field( wp_unslash( $_GET['old_before'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$old_confirm_scope  = 'all' === sanitize_key( wp_unslash( $_GET['old_scope'] ) ) ? 'all' : 'funnel'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( '' !== $old_confirm_before ) {
				$old_confirm_count = Checkflow_Events::count_events_before( $old_confirm_before, 'all' === $old_confirm_scope ? null : $funnel_id );
			}
		}
		$old_date_value = '' !== $old_confirm_before ? substr( $old_confirm_before, 0, 10 ) : substr( checkflow_exclude_before(), 0, 10 );
		?>
		<div class="wrap checkflow-admin">
			<h1 class="checkflow-title"><span class="dashicons dashicons-chart-area" aria-hidden="true"></span> <?php esc_html_e( 'Funnel statistics', 'checkflow' ); ?></h1>

			<form method="get" class="checkflow-filters">
				<input type="hidden" name="page" value="checkflow-stats">
				<label><?php esc_html_e( 'Funnel', 'checkflow' ); ?>
					<select name="funnel_id">
						<?php foreach ( $funnels as $item ) : ?>
							<option value="<?php echo esc_attr( (string) $item->id ); ?>" <?php selected( $funnel_id, $item->id ); ?>><?php echo esc_html( $item->name ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label><?php esc_html_e( 'Period', 'checkflow' ); ?>
					<select name="days">
						<?php foreach ( array( 7 => __( 'Last 7 days', 'checkflow' ), 30 => __( 'Last 30 days', 'checkflow' ), 90 => __( 'Last 90 days', 'checkflow' ), 365 => __( 'Last year', 'checkflow' ) ) as $value => $label ) : ?>
							<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( $days, $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<button class="button"><?php esc_html_e( 'Apply', 'checkflow' ); ?></button>
			</form>

			<details class="checkflow-maintenance"<?php echo $old_confirm_count > 0 ? ' open' : ''; ?>>
				<summary><?php esc_html_e( 'Maintenance', 'checkflow' ); ?></summary>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="checkflow-maintenance__form">
					<?php wp_nonce_field( 'checkflow_repair_revenue' ); ?>
					<input type="hidden" name="action" value="checkflow_repair_revenue">
					<input type="hidden" name="funnel_id" value="<?php echo esc_attr( (string) $funnel_id ); ?>">
					<button class="button" onclick="return confirm('<?php echo esc_js( __( 'Re-sync recorded revenue and currency for every tracked order? This can take a moment on a large store.', 'checkflow' ) ); ?>');"><span class="dashicons dashicons-update" aria-hidden="true"></span> <?php esc_html_e( 'Repair revenue', 'checkflow' ); ?></button>
					<span class="description"><?php esc_html_e( 'Re-syncs recorded revenue with refunds, cancellations and current order totals for every tracked order. Use it only when the numbers below look wrong.', 'checkflow' ); ?></span>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="checkflow-maintenance__form">
					<?php wp_nonce_field( 'checkflow_ignore_test_events' ); ?>
					<input type="hidden" name="action" value="checkflow_ignore_test_events">
					<input type="hidden" name="funnel_id" value="<?php echo esc_attr( (string) $funnel_id ); ?>">
					<button class="button" onclick="return confirm('<?php echo esc_js( __( 'Mark old manager and preview events in this funnel as excluded? They stay in the database but stop counting in reports.', 'checkflow' ) ); ?>');"><span class="dashicons dashicons-hidden" aria-hidden="true"></span> <?php esc_html_e( 'Ignore old test rows', 'checkflow' ); ?></button>
					<span class="description"><?php esc_html_e( 'Marks events from manager accounts and preview sessions in this funnel as excluded, including rows stored before internal traffic was flagged.', 'checkflow' ); ?></span>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="checkflow-maintenance__form">
					<?php wp_nonce_field( 'checkflow_delete_test_events' ); ?>
					<input type="hidden" name="action" value="checkflow_delete_test_events">
					<input type="hidden" name="funnel_id" value="<?php echo esc_attr( (string) $funnel_id ); ?>">
					<button class="button" onclick="return confirm('<?php echo esc_js( __( 'Permanently delete every excluded test event in this funnel? This cannot be undone.', 'checkflow' ) ); ?>');"><span class="dashicons dashicons-trash" aria-hidden="true"></span> <?php esc_html_e( 'Delete excluded test rows', 'checkflow' ); ?></button>
					<span class="description"><?php esc_html_e( 'Removes events already marked as excluded in this funnel. Normal shopper events are kept.', 'checkflow' ); ?></span>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="checkflow-maintenance__form">
					<?php wp_nonce_field( 'checkflow_old_test_rows' ); ?>
					<input type="hidden" name="action" value="checkflow_old_test_rows">
					<input type="hidden" name="funnel_id" value="<?php echo esc_attr( (string) $funnel_id ); ?>">
					<label><?php esc_html_e( 'Older than (UTC date)', 'checkflow' ); ?> <input type="date" name="before" value="<?php echo esc_attr( $old_date_value ); ?>" required></label>
					<label><?php esc_html_e( 'Delete scope', 'checkflow' ); ?>
						<select name="scope">
							<option value="funnel" <?php selected( $old_confirm_scope, 'funnel' ); ?>><?php esc_html_e( 'This funnel only', 'checkflow' ); ?></option>
							<option value="all" <?php selected( $old_confirm_scope, 'all' ); ?>><?php esc_html_e( 'All funnels', 'checkflow' ); ?></option>
						</select>
					</label>
					<button class="button" name="operation" value="exclude" onclick="return confirm('<?php echo esc_js( __( 'Hide every event before this UTC date from all reports? The rows stay in the database.', 'checkflow' ) ); ?>');"><span class="dashicons dashicons-hidden" aria-hidden="true"></span> <?php esc_html_e( 'Exclude rows before this date', 'checkflow' ); ?></button>
					<button class="button" name="operation" value="delete"><span class="dashicons dashicons-trash" aria-hidden="true"></span> <?php esc_html_e( 'Delete rows before this date', 'checkflow' ); ?></button>
					<?php if ( '' !== checkflow_exclude_before() ) : ?>
						<button class="button" name="operation" value="clear" formnovalidate><?php esc_html_e( 'Stop excluding old rows', 'checkflow' ); ?></button>
					<?php endif; ?>
					<span class="description"><?php esc_html_e( 'Old bot, preview and test events saved before 0.10.169 have no stored user agent, so Checkflow cannot tell them apart. Exclude hides every event before this date from all reports. Delete first shows how many rows match, then asks you to type DELETE and removes only the chosen scope. Dates use UTC.', 'checkflow' ); ?></span>
				</form>
				<?php if ( $old_confirm_count > 0 ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="checkflow-maintenance__form checkflow-old-confirm">
						<?php wp_nonce_field( 'checkflow_old_test_rows' ); ?>
						<input type="hidden" name="action" value="checkflow_old_test_rows">
						<input type="hidden" name="funnel_id" value="<?php echo esc_attr( (string) $funnel_id ); ?>">
						<input type="hidden" name="operation" value="delete">
						<input type="hidden" name="step" value="confirm">
						<input type="hidden" name="scope" value="<?php echo esc_attr( $old_confirm_scope ); ?>">
						<input type="hidden" name="before" value="<?php echo esc_attr( substr( $old_confirm_before, 0, 10 ) ); ?>">
						<p class="description"><strong><?php echo esc_html( sprintf( /* translators: 1: number of events, 2: UTC date */ _n( '%1$s event before %2$s UTC will be permanently deleted.', '%1$s events before %2$s UTC will be permanently deleted.', $old_confirm_count, 'checkflow' ), number_format_i18n( $old_confirm_count ), substr( $old_confirm_before, 0, 10 ) ) ); ?></strong> <?php echo esc_html( 'all' === $old_confirm_scope ? __( 'Scope: all funnels.', 'checkflow' ) : __( 'Scope: this funnel only.', 'checkflow' ) ); ?></p>
						<label><?php esc_html_e( 'Type DELETE to confirm', 'checkflow' ); ?> <input type="text" name="confirm" value="" autocomplete="off" required></label>
						<button class="button button-link-delete"><span class="dashicons dashicons-trash" aria-hidden="true"></span> <?php echo esc_html( sprintf( /* translators: %s number of events */ _n( 'Delete %s row permanently', 'Delete %s rows permanently', $old_confirm_count, 'checkflow' ), number_format_i18n( $old_confirm_count ) ) ); ?></button>
						<a class="button" href="<?php echo esc_url( checkflow_admin_url( array( 'page' => 'checkflow-stats', 'funnel_id' => $funnel_id ) ) ); ?>"><?php esc_html_e( 'Cancel', 'checkflow' ); ?></a>
					</form>
				<?php endif; ?>
			</details>

			<?php if ( ! $funnel ) : ?>
				<p><?php esc_html_e( 'Create a funnel first.', 'checkflow' ); ?></p>
			<?php else : ?>
				<?php
				$has_events = false;
				$has_ab     = false;
				foreach ( $steps as $scan_row ) {
					if ( (int) $scan_row['views'] > 0 || (int) $scan_row['orders'] > 0 ) {
						$has_events = true;
					}
					if ( count( $scan_row['step']->variants() ) > 1 ) {
						$has_ab = true;
					}
				}
				?>
				<div class="checkflow-kpis">
					<div class="checkflow-kpi"><span class="dashicons dashicons-visibility" aria-hidden="true"></span><strong><?php echo esc_html( number_format_i18n( $totals['visitors'] ) ); ?></strong><small><?php esc_html_e( 'Visitors', 'checkflow' ); ?></small></div>
					<div class="checkflow-kpi"><span class="dashicons dashicons-cart" aria-hidden="true"></span><strong><?php echo esc_html( number_format_i18n( $totals['orders'] ) ); ?></strong><small><?php esc_html_e( 'Orders', 'checkflow' ); ?></small></div>
					<div class="checkflow-kpi"><span class="dashicons dashicons-chart-line" aria-hidden="true"></span><strong><?php echo esc_html( number_format_i18n( $totals['conversion'], 2 ) ); ?>%</strong><small><?php esc_html_e( 'Conversion', 'checkflow' ); ?></small></div>
					<div class="checkflow-kpi"><span class="dashicons dashicons-money-alt" aria-hidden="true"></span><strong><?php echo wp_kses_post( checkflow_price( $totals['revenue'], checkflow_base_currency() ) ); ?></strong><small><?php esc_html_e( 'Revenue', 'checkflow' ); ?></small><?php if ( '' !== $revenue_note ) : ?><small class="description"><?php echo esc_html( $revenue_note ); ?></small><?php endif; ?></div>
					<div class="checkflow-kpi"><span class="dashicons dashicons-plus-alt" aria-hidden="true"></span><strong><?php echo esc_html( number_format_i18n( $totals['offers'] ) ); ?></strong><small><?php esc_html_e( 'Offers accepted', 'checkflow' ); ?></small></div>
				</div>
				<?php if ( ! empty( $totals['excluded'] ) ) : ?>
					<p class="description checkflow-excluded">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s number of internal or test events left out of the report */
								_n( 'Excluded: %s internal/test event is not counted in these numbers.', 'Excluded: %s internal/test events are not counted in these numbers.', (int) $totals['excluded'], 'checkflow' ),
								number_format_i18n( (int) $totals['excluded'] )
							)
						);
						?>
					</p>
				<?php endif; ?>

				<?php if ( ! $has_events ) : ?>
					<div class="checkflow-empty">
						<span class="dashicons dashicons-chart-area" aria-hidden="true"></span>
						<div>
							<strong><?php esc_html_e( 'Nothing recorded in this period yet', 'checkflow' ); ?></strong>
							<p class="description"><?php esc_html_e( 'Views and orders appear here as soon as shoppers reach a step of this funnel. If it has been live for longer than the selected period, widen the period. If it should be taking traffic now, check Health for unpublished step pages, a cached checkout, or a funnel that is still a draft.', 'checkflow' ); ?></p>
							<p class="checkflow-empty__actions">
								<a class="button" href="<?php echo esc_url( checkflow_admin_url( array( 'page' => 'checkflow-stats', 'funnel_id' => $funnel->id, 'days' => 365 ) ) ); ?>"><?php esc_html_e( 'Widen to last year', 'checkflow' ); ?></a>
								<a class="button" href="<?php echo esc_url( checkflow_admin_url( array( 'view' => 'edit', 'id' => $funnel->id ) ) ); ?>"><?php esc_html_e( 'Open the funnel', 'checkflow' ); ?></a>
								<a class="button" href="<?php echo esc_url( checkflow_admin_url( array( 'page' => 'checkflow-health' ) ) ); ?>"><?php esc_html_e( 'Run health checks', 'checkflow' ); ?></a>
							</p>
						</div>
					</div>
				<?php endif; ?>

				<?php if ( $has_events && $has_ab ) : ?>
					<p class="description checkflow-legend"><?php esc_html_e( 'Confidence is how sure the numbers are that a variant really differs from the control; chance to be best is how likely it is to win the test. Neither reads meaningfully below about 100 views per variant, so compare CVR and uplift first.', 'checkflow' ); ?></p>
				<?php endif; ?>
				<?php if ( $has_events ) : ?>
					<p class="description checkflow-legend"><?php esc_html_e( 'Drop-off follows each step’s real route, including branches, skipped steps and “End of journey here”. It counts sessions that viewed the step but did not view any next step on that route.', 'checkflow' ); ?></p>
				<?php endif; ?>

				<?php if ( $has_events ) : ?>
				<?php
				$step_position = 0;
				foreach ( $steps as $row ) :
					$step_position++;
					?>
					<?php
					$step      = $row['step'];
					$step_revenue_note = self::unconverted_revenue_note( isset( $row['revenue_unconverted'] ) ? $row['revenue_unconverted'] : array() );
					$variants  = $step->variants();
					$control   = null;
					foreach ( $variants as $variant ) {
						$views = isset( $row['variants'][ $variant->id ] ) ? $row['variants'][ $variant->id ]['views'] : 0;
						if ( null === $control ) {
							$control = array(
								'orders' => isset( $row['variants'][ $variant->id ] ) ? $row['variants'][ $variant->id ]['orders'] : 0,
								'buyers' => isset( $row['variants'][ $variant->id ] ) ? $row['variants'][ $variant->id ]['buyers'] : 0,
								'views'  => $views,
							);
						}
					}
					$max_views = 0;
					foreach ( $row['variants'] as $variant_row ) {
						$max_views = max( $max_views, (int) $variant_row['views'] );
					}

					// The same chance-to-be-best report the runtime serves from,
					// built from the views and orders this screen already loaded.
					$experiment = Checkflow_Stats::variant_report( $row['variants'], $variants );
					$chances    = array();
					foreach ( $experiment as $experiment_row ) {
						$chances[ $experiment_row['variant']->id ] = $experiment_row;
					}
					$auto_stop  = ! empty( $step->settings['variant_autostop'] );
					$winner     = $auto_stop ? Checkflow_Stats::auto_stop( $step, $days, $experiment ) : null;
					if ( $winner && ! Checkflow_Variants::is_scheduled_in( $winner ) ) {
						$winner = null;
					}
					$auto_label = '';
					if ( $auto_stop ) {
						if ( count( $variants ) < 2 ) {
							$auto_label = __( 'Auto-stop: needs a second variant', 'checkflow' );
						} elseif ( $winner ) {
							$auto_label = sprintf(
								/* translators: %s variant name */
								__( 'Auto-stop: serving %s', 'checkflow' ),
								$winner->label ? $winner->label : __( 'Control', 'checkflow' )
							);
						} else {
							$more_days = $auto_stop ? Checkflow_Stats::days_until_winner( $step, $days ) : null;
							if ( null !== $more_days && $more_days > 0 ) {
								$auto_label = sprintf(
									/* translators: %d estimated days */
									__( 'Auto-stop: waiting for a winner (~%d more days)', 'checkflow' ),
									$more_days
								);
							} else {
								$auto_label = __( 'Auto-stop: waiting for a winner', 'checkflow' );
							}
						}
					}
					?>
					<div class="checkflow-card">
						<div class="checkflow-step__head">
							<strong><?php echo esc_html( $step->title ? $step->title : $step->key ); ?></strong>
							<span class="checkflow-pill"><?php $step_types = self::step_types(); echo esc_html( isset( $step_types[ $step->type ] ) ? $step_types[ $step->type ] : $step->type ); ?></span>
							<?php if ( '' !== $auto_label ) : ?>
								<span class="checkflow-pill <?php echo esc_attr( $winner ? 'checkflow-pill--override' : 'checkflow-pill--muted' ); ?>" title="<?php echo esc_attr__( 'Visitors with no stored variant go to the winning variant once every variant has 100 views, at least 7 days have passed, and one is 99% likely to be best after guarding for repeated looks. Returning visitors keep the variant they saw, and preview links still open any variant.', 'checkflow' ); ?>"><?php echo esc_html( $auto_label ); ?></span>
							<?php endif; ?>
							<span class="checkflow-stat"><?php echo esc_html( number_format_i18n( $row['views'] ) ); ?> <?php esc_html_e( 'views', 'checkflow' ); ?></span>
							<span class="checkflow-stat"><?php echo esc_html( number_format_i18n( $row['orders'] ) ); ?> <?php esc_html_e( 'orders', 'checkflow' ); ?></span>
							<span class="checkflow-stat"><?php echo esc_html( number_format_i18n( isset( $row['conversion'] ) ? (float) $row['conversion'] : 0, 2 ) ); ?>% <?php esc_html_e( 'conversion', 'checkflow' ); ?></span>
							<?php if ( ! empty( $row['next_steps'] ) && (int) $row['views'] > 0 && isset( $row['dropoff'] ) ) : ?>
								<span class="checkflow-stat" title="<?php echo esc_attr__( 'Sessions that viewed this step and did not view any next step on its real route, including branch and skipped-step destinations.', 'checkflow' ); ?>"><?php echo esc_html( sprintf( /* translators: 1: sessions lost after this step, 2: percentage of this step's views. */ __( '%1$s drop-off (%2$s%%)', 'checkflow' ), number_format_i18n( $row['dropoff'] ), number_format_i18n( (float) $row['dropoff_rate'], 1 ) ) ); ?></span>
							<?php endif; ?>
							<span class="checkflow-stat"><?php echo wp_kses_post( checkflow_price( $row['revenue'], checkflow_base_currency() ) ); ?></span>
							<?php if ( '' !== $step_revenue_note ) : ?>
								<span class="description"><?php echo esc_html( $step_revenue_note ); ?></span>
							<?php endif; ?>
						</div>
						<div class="checkflow-table-wrap">
						<table class="widefat checkflow-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Variant', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Traffic', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Views', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Drop-off', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Orders', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'CVR', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Uplift', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Confidence', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Chance to be best', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Revenue', 'checkflow' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php
							foreach ( $variants as $variant ) :
								$v           = isset( $row['variants'][ $variant->id ] ) ? $row['variants'][ $variant->id ] : array( 'views' => 0, 'orders' => 0, 'buyers' => 0, 'revenue' => 0 );
								$views       = (int) $v['views'];
								$orders      = (int) $v['orders'];
								$buyers      = (int) $v['buyers'];
								// CVR is buying sessions over viewing sessions, so it cannot pass 100%.
								$cvr         = $views > 0 ? min( 100, ( $buyers / $views ) * 100 ) : 0;
								$control_cvr = $control && $control['views'] > 0 ? min( 100, ( $control['buyers'] / $control['views'] ) * 100 ) : null;
								$uplift      = null !== $control_cvr && $control_cvr > 0 ? ( ( $cvr - $control_cvr ) / $control_cvr ) * 100 : null;
								$p           = $control ? Checkflow_Stats::p_value( (int) $control['buyers'], (int) $control['views'], $buyers, $views ) : 1.0;
								?>
								<tr>
									<td>
										<strong><?php echo esc_html( $variant->label ? $variant->label : __( 'Control', 'checkflow' ) ); ?></strong>
										<a class="checkflow-preview-link" target="_blank" rel="noopener" href="<?php echo esc_url( Checkflow_Variants::preview_url( $step, $variant ) ); ?>"><?php esc_html_e( 'preview', 'checkflow' ); ?></a>
									</td>
									<td>
										<span class="checkflow-bar"><span style="width:<?php echo esc_attr( $max_views > 0 ? round( ( $views / $max_views ) * 100 ) : 0 ); ?>%"></span></span>
										<?php echo esc_html( (string) $variant->weight ); ?>%
									</td>
									<td><?php echo esc_html( number_format_i18n( $views ) ); ?></td>
									<td>
										<?php
										if ( empty( $row['next_steps'] ) ) {
											echo '—';
										} else {
											$v_dropoff = isset( $v['dropoff'] ) ? (int) $v['dropoff'] : 0;
											$v_rate    = isset( $v['dropoff_rate'] ) ? (float) $v['dropoff_rate'] : 0.0;
											echo esc_html( number_format_i18n( $v_dropoff ) . ' (' . number_format_i18n( $v_rate, 1 ) . '%)' );
										}
										?>
									</td>
									<td><?php echo esc_html( number_format_i18n( $orders ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $cvr, 2 ) ); ?>%</td>
									<td><?php echo null === $uplift ? '—' : esc_html( ( $uplift > 0 ? '+' : '' ) . number_format_i18n( $uplift, 1 ) . '%' ); ?></td>
									<td><?php echo esc_html( number_format_i18n( ( 1 - $p ) * 100, 1 ) ); ?>%</td>
									<td>
										<?php
										$chance_row = isset( $chances[ $variant->id ] ) ? $chances[ $variant->id ] : null;
										echo esc_html( number_format_i18n( ( $chance_row ? $chance_row['chance'] : 0 ) * 100, 1 ) );
										?>%
										<?php if ( $chance_row && $chance_row['leader'] && count( $experiment ) > 1 ) : ?>
											<span class="checkflow-pill checkflow-pill--active"><?php esc_html_e( 'Leading', 'checkflow' ); ?></span>
										<?php endif; ?>
										<?php if ( $chance_row && ! $chance_row['enough'] && count( $experiment ) > 1 ) : ?>
											<span class="description"><?php esc_html_e( 'not enough data', 'checkflow' ); ?></span>
										<?php endif; ?>
									</td>
									<td>
										<?php echo wp_kses_post( checkflow_price( (float) $v['revenue'], checkflow_base_currency() ) ); ?>
										<?php $variant_revenue_note = self::unconverted_revenue_note( isset( $v['revenue_unconverted'] ) ? $v['revenue_unconverted'] : array() ); ?>
										<?php if ( '' !== $variant_revenue_note ) : ?>
											<br><span class="description"><?php echo esc_html( $variant_revenue_note ); ?></span>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
						</div>
					</div>
				<?php endforeach; ?>
				<?php endif; ?>

				<?php $sources = Checkflow_Stats::sources( $funnel_id, $days ); ?>
				<?php if ( $sources ) : ?>
					<div class="checkflow-card">
						<div class="checkflow-step__head">
							<strong><?php esc_html_e( 'Revenue by traffic source', 'checkflow' ); ?></strong>
							<span class="checkflow-stat"><?php esc_html_e( 'First touch, 30-day cookie', 'checkflow' ); ?></span>
						</div>
						<div class="checkflow-table-wrap">
						<table class="widefat checkflow-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Source', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Visitors', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Orders', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'CVR', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Revenue', 'checkflow' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $sources as $source_row ) : ?>
								<tr>
									<td><strong><?php echo esc_html( Checkflow_Attribution::label( $source_row['source'] ) ); ?></strong></td>
									<td><?php echo esc_html( number_format_i18n( $source_row['visitors'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $source_row['orders'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $source_row['cvr'], 2 ) ); ?>%</td>
									<td>
										<?php echo wp_kses_post( checkflow_price( $source_row['revenue'], checkflow_base_currency() ) ); ?>
										<?php $source_revenue_note = self::unconverted_revenue_note( isset( $source_row['revenue_unconverted'] ) ? $source_row['revenue_unconverted'] : array() ); ?>
										<?php if ( '' !== $source_revenue_note ) : ?>
											<br><span class="description"><?php echo esc_html( $source_revenue_note ); ?></span>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
						</div>
						<p class="description"><?php esc_html_e( 'utm_source/medium or the external referrer of the first visit. Use “Traffic source (first touch)” in any rule to target these visitors later in the journey.', 'checkflow' ); ?></p>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Settings screen.
	 *
	 * @return void
	 */
	public static function screen_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$settings      = checkflow_settings();
		$saved_secrets = array(
			'sms_api_key' => '' !== (string) $settings['sms_api_key'],
			'sms_secret'  => '' !== (string) $settings['sms_secret'],
			'jwt_secret'  => '' !== (string) $settings['jwt_secret'],
			'ai_api_key'  => '' !== (string) $settings['ai_api_key'],
		);
		self::notice();
		?>
		<div class="wrap checkflow-admin">
			<h1 class="checkflow-title"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span> <?php esc_html_e( 'Checkflow settings', 'checkflow' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Every section is optional. Set up only what your funnels use; a funnel never needs the rest.', 'checkflow' ); ?></p>
			<nav class="checkflow-jump" aria-label="<?php esc_attr_e( 'Settings sections', 'checkflow' ); ?>">
				<a href="#checkflow-set-signin"><?php esc_html_e( 'Sign-in & SMS', 'checkflow' ); ?></a>
				<a href="#checkflow-set-recovery"><?php esc_html_e( 'Cart recovery', 'checkflow' ); ?></a>
				<a href="#checkflow-set-content"><?php esc_html_e( 'Invoices, segments & templates', 'checkflow' ); ?></a>
				<a href="#checkflow-set-currency"><?php esc_html_e( 'Currency conversion', 'checkflow' ); ?></a>
				<a href="#checkflow-set-data"><?php esc_html_e( 'Data', 'checkflow' ); ?></a>
			</nav>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="checkflow-editor">
				<?php wp_nonce_field( 'checkflow_save_settings' ); ?>
				<input type="hidden" name="action" value="checkflow_save_settings">

				<div class="checkflow-card">
					<h2 id="checkflow-set-signin"><span class="dashicons dashicons-smartphone" aria-hidden="true"></span> <?php esc_html_e( 'SMS gateway (phone codes)', 'checkflow' ); ?></h2>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Gateway', 'checkflow' ); ?>
							<select name="settings[sms_gateway]">
								<option value="log" <?php selected( $settings['sms_gateway'], 'log' ); ?>><?php esc_html_e( 'Log only (development)', 'checkflow' ); ?></option>
								<option value="http" <?php selected( $settings['sms_gateway'], 'http' ); ?>><?php esc_html_e( 'HTTP API (any provider)', 'checkflow' ); ?></option>
								<option value="none" <?php selected( $settings['sms_gateway'], 'none' ); ?>><?php esc_html_e( 'Disabled', 'checkflow' ); ?></option>
							</select>
						</label>
						<label><?php esc_html_e( 'Endpoint URL', 'checkflow' ); ?>
							<input type="url" name="settings[sms_endpoint]" value="<?php echo esc_attr( $settings['sms_endpoint'] ); ?>" placeholder="https://api.provider.com/messages">
						</label>
						<label><?php esc_html_e( 'HTTP method', 'checkflow' ); ?>
							<select name="settings[sms_method]">
								<?php foreach ( array( 'POST', 'PUT', 'PATCH', 'GET' ) as $method ) : ?>
									<option value="<?php echo esc_attr( $method ); ?>" <?php selected( $settings['sms_method'], $method ); ?>><?php echo esc_html( $method ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label><?php esc_html_e( 'Default country (E.164)', 'checkflow' ); ?>
							<input type="text" name="settings[default_country]" value="<?php echo esc_attr( $settings['default_country'] ); ?>" placeholder="US" maxlength="2">
						</label>
						<label><?php esc_html_e( 'Provider preset', 'checkflow' ); ?>
							<select name="settings[sms_preset]">
								<?php foreach ( Checkflow_Sms::presets() as $preset_id => $preset ) : ?>
									<option value="<?php echo esc_attr( $preset_id ); ?>" <?php selected( $settings['sms_preset'], $preset_id ); ?>><?php echo esc_html( $preset['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label><?php esc_html_e( 'API key / account SID', 'checkflow' ); ?>
							<input type="text" name="settings[sms_api_key]" value="" placeholder="<?php echo esc_attr( $saved_secrets['sms_api_key'] ? __( 'Saved — leave empty to keep', 'checkflow' ) : '' ); ?>" autocomplete="off">
						</label>
						<?php if ( $saved_secrets['sms_api_key'] ) : ?>
							<label class="checkflow-check"><input type="checkbox" name="settings[remove_sms_api_key]" value="1"> <?php esc_html_e( 'Remove the saved key', 'checkflow' ); ?></label>
						<?php endif; ?>
						<label><?php esc_html_e( 'API secret (Twilio auth token)', 'checkflow' ); ?>
							<input type="password" name="settings[sms_secret]" value="" placeholder="<?php echo esc_attr( $saved_secrets['sms_secret'] ? __( 'Saved — leave empty to keep', 'checkflow' ) : '' ); ?>" autocomplete="new-password">
						</label>
						<?php if ( $saved_secrets['sms_secret'] ) : ?>
							<label class="checkflow-check"><input type="checkbox" name="settings[remove_sms_secret]" value="1"> <?php esc_html_e( 'Remove the saved key', 'checkflow' ); ?></label>
						<?php endif; ?>
						<label><?php esc_html_e( 'Sender / from number', 'checkflow' ); ?>
							<input type="text" name="settings[sms_from]" value="<?php echo esc_attr( $settings['sms_from'] ); ?>" placeholder="+15551234567">
						</label>
					</div>
					<label class="checkflow-textarea"><?php esc_html_e( 'Headers (one per line: Name: Value)', 'checkflow' ); ?>
						<textarea name="settings[sms_headers]" rows="3" class="checkflow-mono" placeholder="Authorization: Bearer YOUR_KEY"><?php echo esc_textarea( $settings['sms_headers'] ); ?></textarea>
					</label>
					<label class="checkflow-textarea"><?php esc_html_e( 'Request body template', 'checkflow' ); ?>
						<textarea name="settings[sms_body]" rows="3" class="checkflow-mono"><?php echo esc_textarea( $settings['sms_body'] ); ?></textarea>
					</label>
					<p class="description"><?php esc_html_e( 'Available tokens: {{phone}}, {{message}}, {{code}}, {{api_key}}, {{secret}}, {{from}}. Choosing a preset fills the endpoint, method and body below; saving applies it. Keep API keys here — they are stored in the WordPress options table, not in code.', 'checkflow' ); ?></p>
				</div>

				<div class="checkflow-card">
					<h2><span class="dashicons dashicons-admin-network" aria-hidden="true"></span> <?php esc_html_e( 'Token / JWT login', 'checkflow' ); ?></h2>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Algorithm', 'checkflow' ); ?>
							<select name="settings[jwt_alg]">
								<?php foreach ( array( 'HS256', 'HS384', 'HS512' ) as $alg ) : ?>
									<option value="<?php echo esc_attr( $alg ); ?>" <?php selected( $settings['jwt_alg'], $alg ); ?>><?php echo esc_html( $alg ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label><?php esc_html_e( 'Shared secret', 'checkflow' ); ?>
							<input type="password" name="settings[jwt_secret]" value="" placeholder="<?php echo esc_attr( $saved_secrets['jwt_secret'] ? __( 'Saved — leave empty to keep', 'checkflow' ) : '' ); ?>" autocomplete="new-password">
						</label>
						<?php if ( $saved_secrets['jwt_secret'] ) : ?>
							<label class="checkflow-check"><input type="checkbox" name="settings[remove_jwt_secret]" value="1"> <?php esc_html_e( 'Remove the saved key', 'checkflow' ); ?></label>
						<?php endif; ?>
						<label><?php esc_html_e( 'Issuer (optional)', 'checkflow' ); ?>
							<input type="text" name="settings[jwt_issuer]" value="<?php echo esc_attr( $settings['jwt_issuer'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Audience (optional)', 'checkflow' ); ?>
							<input type="text" name="settings[jwt_audience]" value="<?php echo esc_attr( $settings['jwt_audience'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Subject claim', 'checkflow' ); ?>
							<input type="text" name="settings[jwt_claim]" value="<?php echo esc_attr( $settings['jwt_claim'] ); ?>" placeholder="sub">
						</label>
					</div>
					<label class="checkflow-switch"><input type="checkbox" name="settings[jwt_provision_users]" value="1" <?php checked( ! empty( $settings['jwt_provision_users'] ) ); ?>><span></span><?php esc_html_e( 'Create a customer account when a token has an unknown phone number', 'checkflow' ); ?></label>
					<label class="checkflow-switch"><input type="checkbox" name="settings[jwt_require_exp]" value="1" <?php checked( ! empty( $settings['jwt_require_exp'] ) ); ?>><span></span><?php esc_html_e( 'Reject tokens without an expiry claim', 'checkflow' ); ?></label>
					<p class="description"><?php esc_html_e( 'For SSO or an external API, hook `checkflow_verify_sso` and return a WP_User for the submitted token.', 'checkflow' ); ?></p>
				</div>

				<div class="checkflow-card">
					<h2 id="checkflow-set-recovery"><span class="dashicons dashicons-undo" aria-hidden="true"></span> <?php esc_html_e( 'Abandoned checkout recovery', 'checkflow' ); ?></h2>
					<label class="checkflow-switch"><input type="checkbox" name="settings[recovery_enabled]" value="1" <?php checked( ! empty( $settings['recovery_enabled'] ) ); ?>><span></span><?php esc_html_e( 'Capture checkout carts and send one reminder', 'checkflow' ); ?></label>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Send after (minutes)', 'checkflow' ); ?>
							<input type="number" min="5" name="settings[recovery_delay]" value="<?php echo esc_attr( (string) $settings['recovery_delay'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Maximum reminders per cart', 'checkflow' ); ?>
							<input type="number" min="1" max="5" name="settings[recovery_max]" value="<?php echo esc_attr( (string) $settings['recovery_max'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Channel', 'checkflow' ); ?>
							<select name="settings[recovery_channel]">
								<?php foreach ( array( 'email' => __( 'Email', 'checkflow' ), 'sms' => __( 'SMS', 'checkflow' ), 'both' => __( 'Email and SMS', 'checkflow' ) ) as $channel => $channel_label ) : ?>
									<option value="<?php echo esc_attr( $channel ); ?>" <?php selected( $settings['recovery_channel'], $channel ); ?>><?php echo esc_html( $channel_label ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label><?php esc_html_e( 'Delete captured carts after (days)', 'checkflow' ); ?>
							<input type="number" min="1" name="settings[recovery_retention_days]" value="<?php echo esc_attr( (string) $settings['recovery_retention_days'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Email subject', 'checkflow' ); ?>
							<input type="text" name="settings[recovery_subject]" value="<?php echo esc_attr( $settings['recovery_subject'] ); ?>">
						</label>
					</div>
					<label class="checkflow-textarea"><?php esc_html_e( 'Email message', 'checkflow' ); ?>
						<textarea name="settings[recovery_message]" rows="5"><?php echo esc_textarea( $settings['recovery_message'] ); ?></textarea>
					</label>
					<label class="checkflow-textarea"><?php esc_html_e( 'SMS message', 'checkflow' ); ?>
						<textarea name="settings[recovery_sms]" rows="2"><?php echo esc_textarea( $settings['recovery_sms'] ); ?></textarea>
					</label>
					<p class="description"><?php esc_html_e( 'Tokens: {{name}}, {{cart}}, {{total}}, {{link}}, {{site}} (and the short form {site}, {cart}, {total}, {link}). The link restores the cart and keeps the shopper on the same A/B variant. Nothing is sent for a cart whose visitor already completed an order.', 'checkflow' ); ?></p>
				</div>

				<div class="checkflow-card">
					<h2 id="checkflow-set-content"><span class="dashicons dashicons-media-text" aria-hidden="true"></span> <?php esc_html_e( 'Invoice designer', 'checkflow' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Place [checkflow_invoice] on a thank-you or order-received step. The shortcode renders this design with the order it belongs to, plus a download / print button; [checkflow_invoice_button] adds only the button.', 'checkflow' ); ?></p>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Invoice heading', 'checkflow' ); ?>
							<input type="text" name="settings[invoice_heading]" value="<?php echo esc_attr( $settings['invoice_heading'] ); ?>" placeholder="<?php esc_attr_e( 'Invoice', 'checkflow' ); ?>">
						</label>
						<label><?php esc_html_e( 'Accent colour', 'checkflow' ); ?>
							<input type="color" name="settings[invoice_accent]" value="<?php echo esc_attr( $settings['invoice_accent'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Footer line', 'checkflow' ); ?>
							<input type="text" name="settings[invoice_footer]" value="<?php echo esc_attr( $settings['invoice_footer'] ); ?>" placeholder="<?php echo esc_attr( sprintf( /* translators: %s store name */ __( 'Thank you for shopping at %s', 'checkflow' ), get_bloginfo( 'name' ) ) ); ?>">
						</label>
					</div>
					<label class="checkflow-textarea"><?php esc_html_e( 'Note under the totals', 'checkflow' ); ?>
						<textarea name="settings[invoice_note]" rows="2" placeholder="<?php esc_attr_e( 'Payment is due on receipt. Keep this invoice for your records.', 'checkflow' ); ?>"><?php echo esc_textarea( $settings['invoice_note'] ); ?></textarea>
					</label>
					<div class="checkflow-grid">
						<label class="checkflow-switch"><input type="checkbox" name="settings[invoice_show_logo]" value="1" <?php checked( ! empty( $settings['invoice_show_logo'] ) ); ?>><span></span><?php esc_html_e( 'Show the site logo (or the store name)', 'checkflow' ); ?></label>
						<label class="checkflow-switch"><input type="checkbox" name="settings[invoice_show_sku]" value="1" <?php checked( ! empty( $settings['invoice_show_sku'] ) ); ?>><span></span><?php esc_html_e( 'Show product SKUs', 'checkflow' ); ?></label>
					</div>
					<p class="description"><?php esc_html_e( 'Shopper safety: the invoice only renders for the order key in the URL, the order’s customer, or a store manager. Add it to the thank-you step content and it appears as soon as the order exists.', 'checkflow' ); ?></p>
				</div>

				<div class="checkflow-card">
					<h2><span class="dashicons dashicons-groups" aria-hidden="true"></span> <?php esc_html_e( 'Audience segments', 'checkflow' ); ?></h2>
					<p class="description"><?php esc_html_e( 'A named rule set saved once for the whole store and reused in any funnel: a step’s Conditions or skip rules, a coupon rule, an offer, a bump or a branch. Pick “Audience segments · Name” as the rule source. A segment keeps its id when you rename it, and a deleted segment matches no one. The same segment is offered in every funnel’s rule picker.', 'checkflow' ); ?></p>
					<?php $missing_segment_refs = Checkflow_Segments::missing_references(); ?>
					<?php if ( $missing_segment_refs ) : ?>
						<div class="notice notice-warning inline checkflow-notice-inline">
							<p><strong><?php esc_html_e( 'Rules naming a missing segment', 'checkflow' ); ?></strong> <?php esc_html_e( 'These “is not” rules name a segment that no longer exists and now match everyone:', 'checkflow' ); ?></p>
							<ul class="checkflow-list">
								<?php foreach ( $missing_segment_refs as $missing_segment_ref ) : ?>
									<li><?php echo esc_html( $missing_segment_ref ); ?></li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endif; ?>
					<div class="checkflow-segments">
						<?php foreach ( Checkflow_Segments::all() as $segment ) : ?>
							<?php echo self::segment_row( $segment, $segment['id'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<?php endforeach; ?>
					</div>
					<div class="checkflow-row-template" hidden>
						<?php echo self::segment_row( null ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>
					<button type="button" class="button checkflow-add-segment"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add segment', 'checkflow' ); ?></button>
				</div>

				<div class="checkflow-card">
					<h2><span class="dashicons dashicons-cloud" aria-hidden="true"></span> <?php esc_html_e( 'Template catalogue', 'checkflow' ); ?></h2>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Catalogue URL', 'checkflow' ); ?>
							<input type="url" name="settings[template_catalogue_url]" value="<?php echo esc_attr( $settings['template_catalogue_url'] ); ?>" placeholder="https://example.com/checkflow-templates.json">
						</label>
					</div>
					<?php $catalogue_status = Checkflow_Portability::catalogue_status(); ?>
					<?php if ( $catalogue_status ) : ?>
						<div class="checkflow-catalogue-actions">
							<p class="checkflow-catalogue-status checkflow-catalogue-status--<?php echo esc_attr( $catalogue_status['state'] ); ?>">
								<?php if ( 'loaded' === $catalogue_status['state'] ) : ?>
									<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s number of templates in the catalogue */
											_n( 'Catalogue loaded: %s template.', 'Catalogue loaded: %s templates.', $catalogue_status['count'], 'checkflow' ),
											number_format_i18n( $catalogue_status['count'] )
										)
									);
									?>
								<?php elseif ( 'error' === $catalogue_status['state'] ) : ?>
									<span class="dashicons dashicons-warning" aria-hidden="true"></span>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s catalogue error message */
											__( 'Catalogue failed: %s', 'checkflow' ),
											'' !== $catalogue_status['error'] ? $catalogue_status['error'] : __( 'The catalogue could not be loaded.', 'checkflow' )
										)
									);
									?>
								<?php else : ?>
									<span class="dashicons dashicons-clock" aria-hidden="true"></span>
									<?php esc_html_e( 'Catalogue not loaded yet.', 'checkflow' ); ?>
								<?php endif; ?>
							</p>
							<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=checkflow_refresh_catalogue' ), 'checkflow_refresh_catalogue' ) ); ?>"><?php esc_html_e( 'Refresh catalogue', 'checkflow' ); ?></a>
						</div>
					<?php endif; ?>
					<p class="description"><?php esc_html_e( 'A template pack is a JSON document shaped like {"format":1,"categories":{"holiday":"Holiday sales"},"templates":{"id":{"label":"…","description":"…","category":"holiday","tags":["gift"],"funnel":{…},"steps":[…]}}}. A template may also have "category" and "tags" for the Templates browser; the optional "categories" map gives pack category keys a readable label. Its valid templates appear under Checkflow → Templates next to the bundled ones and import as drafts; an id that already exists keeps the existing template. The response is cached for 12 hours; use Refresh catalogue to reload the same URL after it changes. Leave empty to use only bundled templates.', 'checkflow' ); ?></p>
				</div>

				<div class="checkflow-card">
					<h2><span class="dashicons dashicons-superhero" aria-hidden="true"></span> <?php esc_html_e( 'AI copy', 'checkflow' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Optional. “Write variants with AI” in a step’s Variants section sends that step’s copy to the endpoint below and adds the answers as A/B variants for you to read and edit. Any OpenAI-compatible chat-completions endpoint works; the key is sent as a Bearer token and is never printed back.', 'checkflow' ); ?></p>
					<div class="checkflow-grid">
						<label class="checkflow-wide"><?php esc_html_e( 'Endpoint', 'checkflow' ); ?>
							<input type="url" name="settings[ai_endpoint]" value="<?php echo esc_attr( $settings['ai_endpoint'] ); ?>" placeholder="https://api.openai.com/v1/chat/completions">
						</label>
						<label><?php esc_html_e( 'Model', 'checkflow' ); ?>
							<input type="text" class="checkflow-mono" name="settings[ai_model]" value="<?php echo esc_attr( $settings['ai_model'] ); ?>" placeholder="gpt-4o-mini">
						</label>
						<label><?php esc_html_e( 'API key', 'checkflow' ); ?>
							<input type="password" class="checkflow-mono" name="settings[ai_api_key]" value="" placeholder="<?php echo esc_attr( $saved_secrets['ai_api_key'] ? __( 'Saved — leave empty to keep', 'checkflow' ) : '' ); ?>" autocomplete="off">
						</label>
						<?php if ( $saved_secrets['ai_api_key'] ) : ?>
							<label class="checkflow-check"><input type="checkbox" name="settings[remove_ai_api_key]" value="1"> <?php esc_html_e( 'Remove the saved key', 'checkflow' ); ?></label>
						<?php endif; ?>
					</div>
					<p class="description"><?php esc_html_e( 'Leave the endpoint or the key empty to turn the feature off; the button in the editor stays disabled until both are set.', 'checkflow' ); ?></p>
				</div>

				<div class="checkflow-card">
					<h2 id="checkflow-set-currency"><span class="dashicons dashicons-money-alt" aria-hidden="true"></span> <?php esc_html_e( 'Currency conversion', 'checkflow' ); ?></h2>
					<label class="checkflow-textarea"><?php esc_html_e( 'Manual exchange rates (one per line)', 'checkflow' ); ?>
						<textarea name="settings[exchange_rates]" rows="3" class="checkflow-mono" placeholder="EUR = 1.10"><?php echo esc_textarea( (string) $settings['exchange_rates'] ); ?></textarea>
					</label>
					<p class="checkflow-hint">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s base currency code */
								__( 'Enter one rate per line: EUR = 1.10 means one euro is worth 1.10 %s.', 'checkflow' ),
								checkflow_base_currency()
							)
						);
						?>
					</p>
					<details class="checkflow-more">
						<summary><?php esc_html_e( 'How Checkflow uses these rates', 'checkflow' ); ?></summary>
						<p><?php esc_html_e( 'Reports convert foreign order totals into the base currency with a manual rate first. When a currency has no manual rate, Checkflow asks WooCommerce Multilingual or Aelia for its rate. Leave empty to use only the currency plugin.', 'checkflow' ); ?></p>
						<p><?php esc_html_e( 'Fixed offer and bump prices use the same rate to convert from the base currency into the shopper currency.', 'checkflow' ); ?></p>
					</details>
				</div>

				<div class="checkflow-card">
					<h2 id="checkflow-set-data"><span class="dashicons dashicons-database" aria-hidden="true"></span> <?php esc_html_e( 'Data', 'checkflow' ); ?></h2>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Guest email domain', 'checkflow' ); ?>
							<input type="text" name="settings[guest_email_domain]" value="<?php echo esc_attr( $settings['guest_email_domain'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Keep analytics for (days)', 'checkflow' ); ?>
							<input type="number" min="7" name="settings[event_retention_days]" value="<?php echo esc_attr( (string) $settings['event_retention_days'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Failed lead emails to keep', 'checkflow' ); ?>
							<input type="number" min="20" max="2000" name="settings[failed_email_limit]" value="<?php echo esc_attr( (string) ( isset( $settings['failed_email_limit'] ) ? $settings['failed_email_limit'] : 200 ) ); ?>">
						</label>
					</div>
					<p class="description"><?php esc_html_e( 'A branch email that could not be sent is kept with its lead data until you resend or remove it. When the list is full the oldest failure is dropped and the drop count is shown in Health; raise this before a long mail outage.', 'checkflow' ); ?></p>
					<label class="checkflow-switch"><input type="checkbox" name="settings[delete_data]" value="1" <?php checked( ! empty( $settings['delete_data'] ) ); ?>><span></span><?php esc_html_e( 'Delete all Checkflow data when the plugin is uninstalled', 'checkflow' ); ?></label>
				</div>

				<p class="checkflow-submit"><button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Save settings', 'checkflow' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Email policy to store for a funnel.
	 *
	 * The control is only shown for a funnel with a Checkout step. When it is
	 * hidden the field is not posted, so the stored policy is kept instead of
	 * falling back to the default and silently resetting it.
	 *
	 * @param int $id Funnel id, 0 for a new funnel.
	 * @return string
	 */
	protected static function parse_email_policy( $id ) {
		if ( isset( $_POST['auth']['email_policy'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_funnel() verifies the nonce.
			$policy = sanitize_key( wp_unslash( $_POST['auth']['email_policy'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_funnel() verifies the nonce.
			return in_array( $policy, array( 'optional', 'discouraged' ), true ) ? $policy : 'optional';
		}

		$funnel = $id ? Checkflow_Repository::get( (int) $id ) : null;
		if ( ! $funnel ) {
			return 'optional';
		}
		$auth = Checkflow_Auth::config( $funnel );
		return isset( $auth['email_policy'] ) && 'discouraged' === $auth['email_policy'] ? 'discouraged' : 'optional';
	}

	/**
	 * A funnel switch that is only rendered for some funnel shapes.
	 *
	 * The takeover switches are hidden for a funnel with no Cart or Checkout
	 * step, and an unticked checkbox posts nothing, so the browser cannot tell
	 * “hidden” from “off” by itself. Each switch posts a "0" beside its box for
	 * that reason: a posted value is the merchant's choice, and no value at all
	 * means the control was not rendered, so the stored value is kept instead
	 * of being silently reset.
	 *
	 * @param int    $id  Funnel id, 0 for a new funnel.
	 * @param string $key Setting key.
	 * @return int
	 */
	protected static function parse_switch( $id, $key ) {
		if ( isset( $_POST['settings'][ $key ] ) && ! is_array( $_POST['settings'][ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_funnel() verifies the nonce.
			return empty( $_POST['settings'][ $key ] ) ? 0 : 1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_funnel() verifies the nonce.
		}

		$funnel = $id ? Checkflow_Repository::get( (int) $id ) : null;
		return $funnel && $funnel->setting( $key, 0 ) ? 1 : 0;
	}

	/**
	 * Save funnel handler.
	 *
	 * @return void
	 */
	public static function save_funnel() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_save_funnel' );

		$id     = isset( $_POST['funnel_id'] ) ? (int) $_POST['funnel_id'] : 0;
		$errors = array();

		// This editor owns a fixed set of keys, but a stored funnel can hold
		// more: a setting written by a newer version, an imported funnel or a
		// template. Start from what is stored and overwrite only the keys this
		// screen renders, so an unrelated save never drops a key it cannot see.
		$stored   = $id ? Checkflow_Repository::get( $id ) : null;
		$settings = $stored && is_array( $stored->settings ) ? $stored->settings : array();
		$auth     = isset( $settings['auth'] ) && is_array( $settings['auth'] ) ? $settings['auth'] : array();

		$settings['override_checkout'] = self::parse_switch( $id, 'override_checkout' );
		$settings['override_cart']     = self::parse_switch( $id, 'override_cart' );
		$settings['progress']          = self::parse_switch( $id, 'progress' );

		// A select, a hidden field or a marked checkbox always posts a value
		// while it is on screen, so a missing field means this screen did not
		// render the control and the stored value must stay.
		$settings['entry_step'] = isset( $_POST['entry_step'] )
			? sanitize_key( wp_unslash( $_POST['entry_step'] ) )
			: ( isset( $settings['entry_step'] ) ? (string) $settings['entry_step'] : '' );

		if ( isset( $_POST['settings']['page_layout'] ) ) {
			$settings['page_layout'] = Checkflow_Portability::page_layout( sanitize_key( wp_unslash( $_POST['settings']['page_layout'] ) ), '' );
		} elseif ( isset( $settings['page_layout'] ) ) {
			$settings['page_layout'] = Checkflow_Portability::page_layout( (string) $settings['page_layout'], '' );
		}

		$auth['mode'] = isset( $_POST['auth']['mode'] )
			? sanitize_key( wp_unslash( $_POST['auth']['mode'] ) )
			: ( isset( $auth['mode'] ) ? (string) $auth['mode'] : 'guest' );

		if ( isset( $_POST['auth']['providers_posted'] ) ) {
			// The group was on screen: no ticked box means the merchant chose none.
			$auth['providers'] = isset( $_POST['auth']['providers'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['auth']['providers'] ) ) : array();
		} elseif ( ! isset( $auth['providers'] ) || ! is_array( $auth['providers'] ) ) {
			$auth['providers'] = array();
		}

		$auth['require_verified_phone'] = isset( $_POST['auth']['require_verified_phone'] )
			? ( empty( $_POST['auth']['require_verified_phone'] ) ? 0 : 1 )
			: ( empty( $auth['require_verified_phone'] ) ? 0 : 1 );

		$auth['email_policy'] = self::parse_email_policy( $id );

		$settings['auth'] = $auth;

		// Taking the checkout or cart takeover from another funnel is a
		// deliberate action, not a side effect of saving: it needs the box in
		// Funnel settings ticked before anything is written.
		if ( ! empty( $settings['override_checkout'] ) ) {
			$owner = Checkflow_Repository::override_funnel();
			if ( $owner && ( ! $id || $owner->id !== $id ) && empty( $_POST['settings']['confirm_takeover'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				self::redirect(
					'error',
					sprintf(
						/* translators: %s funnel name */
						__( 'Checkout is currently replaced by “%s”. Open Funnel settings, tick “Take the checkout takeover away from …”, and save again.', 'checkflow' ),
						$owner->name
					),
					$id
				);
			}
		}
		if ( ! empty( $settings['override_cart'] ) ) {
			$cart_owner = Checkflow_Repository::cart_override_funnel();
			if ( $cart_owner && ( ! $id || $cart_owner->id !== $id ) && empty( $_POST['settings']['confirm_cart_takeover'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				self::redirect(
					'error',
					sprintf(
						/* translators: %s funnel name */
						__( 'The cart is currently replaced by “%s”. Open Funnel settings, tick “Take the cart takeover away from …”, and save again.', 'checkflow' ),
						$cart_owner->name
					),
					$id
				);
			}
		}

		$funnel_id = Checkflow_Repository::save(
			array(
				'id'       => $id,
				'name'     => isset( $_POST['name'] ) ? wp_unslash( $_POST['name'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in Checkflow_Repository::save().
				'slug'     => isset( $_POST['slug'] ) ? wp_unslash( $_POST['slug'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in Checkflow_Repository::save().
				'status'   => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'active',
				'priority' => isset( $_POST['priority'] ) ? (int) $_POST['priority'] : 10,
				'settings' => $settings,
			)
		);

		if ( ! $funnel_id ) {
			self::redirect( 'error', __( 'The funnel could not be saved.', 'checkflow' ) );
		}

		$steps  = array();
		$raw    = isset( $_POST['steps'] ) ? (array) wp_unslash( $_POST['steps'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each step field is sanitized below.

		// A step can hold settings this editor does not render - a key from a
		// newer version, an import or a template. Keep them and overwrite only
		// the keys the step card owns, matched by step key the way save_steps()
		// matches its rows.
		$stored_step_settings = array();
		$stored_funnel        = Checkflow_Repository::get( $funnel_id );
		if ( $stored_funnel ) {
			foreach ( $stored_funnel->steps as $stored_step ) {
				$stored_step_settings[ $stored_step->key ] = is_array( $stored_step->settings ) ? $stored_step->settings : array();
			}
		}

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) || empty( $row['key'] ) ) {
				continue;
			}
			$step_key      = sanitize_key( $row['key'] );
			$stored_step   = isset( $stored_step_settings[ $step_key ] ) ? $stored_step_settings[ $step_key ] : array();
			$step_settings = array(
				'body'            => isset( $row['body'] ) ? checkflow_kses_blocks( $row['body'] ) : '',
				'hide_default'    => ! empty( $row['hide_default'] ) ? 1 : 0,
				'variant_autostop' => ! empty( $row['variant_autostop'] ) ? 1 : 0,
				'next_step'       => isset( $row['next_step'] ) ? sanitize_key( $row['next_step'] ) : '',
				'conditions'      => self::parse_step_conditions( $row, $errors ),
				'skip_conditions' => self::parse_skip_conditions( $row, $errors ),
				'field_rules'     => self::parse_field_rules( $row, $errors ),
				'payment_rules'   => self::parse_gateway_rules( $row, 'payment', $errors ),
				'shipping_rules'  => self::parse_gateway_rules( $row, 'shipping', $errors ),
				'coupon_rules'    => self::parse_coupon_rules( $row ),
				'bumps'           => self::parse_repeater( $row, 'bumps', array( 'product_id', 'title', 'price', 'discount_percent', 'description', 'rules' ) ),
				'offers'          => self::parse_repeater( $row, 'offers', array( 'product_id', 'title', 'price', 'description', 'accept_step', 'decline_step', 'rules', 'charge' ) ),
				'field_map'       => self::parse_field_map( $row ),
				'button'          => self::parse_button( $row ),
				'form_fields'     => self::parse_form_fields( $row ),
				'prefill'         => self::parse_prefill( $row ),
				'branches'        => self::parse_branches( $row, $errors ),
				'custom_css'      => isset( $row['custom_css'] ) ? checkflow_sanitize_css( (string) $row['custom_css'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				'custom_js'       => self::parse_custom_js( $row, $errors ),
			);
			$step_settings = array_merge( $stored_step, $step_settings );

			foreach ( $step_settings['bumps'] as &$bump ) {
				if ( isset( $bump['rules'] ) ) {
					$bump['rules'] = self::parse_json_string( $bump['rules'], $errors );
				}
			}
			unset( $bump );
			foreach ( $step_settings['offers'] as &$offer ) {
				if ( isset( $offer['rules'] ) ) {
					$offer['rules'] = self::parse_json_string( $offer['rules'], $errors );
				}
			}
			unset( $offer );

			$variants = array();
			if ( ! empty( $row['variants'] ) && is_array( $row['variants'] ) ) {
				foreach ( $row['variants'] as $variant ) {
					if ( ! is_array( $variant ) ) {
						continue;
					}
					$variant_body = isset( $variant['body'] ) ? checkflow_kses_blocks( $variant['body'] ) : '';
					$has_body     = '' !== trim( $variant_body );
					$variant_page = isset( $variant['page_id'] ) ? (int) $variant['page_id'] : 0;
					if ( empty( $variant['label'] ) && empty( $variant['id'] ) && ! $has_body && ! $variant_page ) {
						continue;
					}
					$variant_settings = self::parse_json_string( isset( $variant['settings'] ) ? $variant['settings'] : '', $errors );
					if ( ! is_array( $variant_settings ) ) {
						$variant_settings = array();
					}
					if ( $variant_page > 0 ) {
						$variant_settings['page_id'] = $variant_page;
					} else {
						unset( $variant_settings['page_id'] );
					}
					if ( $has_body ) {
						$variant_settings['body'] = $variant_body;
					} else {
						unset( $variant_settings['body'] );
					}
					if ( ! empty( $variant['hide_default'] ) ) {
						$variant_settings['hide_default'] = 1;
					} else {
						unset( $variant_settings['hide_default'] );
					}
					foreach ( array( 'schedule_start', 'schedule_end' ) as $schedule_key ) {
						$raw = isset( $variant[ $schedule_key ] ) ? (string) $variant[ $schedule_key ] : '';
						$ts  = '' !== trim( $raw ) ? Checkflow_Variants::schedule_timestamp( $raw ) : 0;
						if ( $ts ) {
							$variant_settings[ $schedule_key ] = gmdate( 'Y-m-d H:i:s', $ts );
						} else {
							unset( $variant_settings[ $schedule_key ] );
						}
					}
					$variants[] = array(
						'id'       => isset( $variant['id'] ) ? (int) $variant['id'] : 0,
						'label'    => isset( $variant['label'] ) ? sanitize_text_field( $variant['label'] ) : '',
						'weight'   => isset( $variant['weight'] ) ? max( 0, (int) $variant['weight'] ) : 50,
						'settings' => $variant_settings,
					);
				}
			}
			if ( empty( $variants ) ) {
				$variants[] = array( 'label' => __( 'Control', 'checkflow' ), 'weight' => 100, 'settings' => array() );
			}

			$steps[] = array(
				'id'       => isset( $row['id'] ) ? (int) $row['id'] : 0,
				'key'      => sanitize_key( $row['key'] ),
				'type'     => isset( $row['type'] ) ? sanitize_key( $row['type'] ) : 'custom',
				'title'    => isset( $row['title'] ) ? sanitize_text_field( $row['title'] ) : '',
				'page_id'  => isset( $row['page_id'] ) ? (int) $row['page_id'] : 0,
				'settings' => $step_settings,
				'variants' => $variants,
			);
		}

		// Turning a takeover on for a funnel without the matching step would
		// silently take the assignment away from the funnel that is live now
		// and replace nothing, so it is refused instead.
		$has_checkout_step = false;
		$has_cart_step     = false;
		foreach ( $steps as $saved_step ) {
			if ( 'checkout' === $saved_step['type'] ) {
				$has_checkout_step = true;
			} elseif ( 'cart' === $saved_step['type'] ) {
				$has_cart_step = true;
			}
		}
		// Only a takeover asked for in this request is refused: a value kept
		// because its switch was not on screen is not a new assignment, and
		// the funnel cannot turn it off without the switch being rendered.
		if ( ! empty( $_POST['settings']['override_checkout'] ) && ! $has_checkout_step ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_funnel() verifies the nonce.
			$errors[] = __( 'This funnel has no Checkout step, so it cannot replace the WooCommerce checkout. Add a Checkout step, or turn the takeover off.', 'checkflow' );
		}
		if ( ! empty( $_POST['settings']['override_cart'] ) && ! $has_cart_step ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_funnel() verifies the nonce.
			$errors[] = __( 'This funnel has no Cart step, so it cannot replace the WooCommerce cart. Add a Cart step, or turn the takeover off.', 'checkflow' );
		}

		if ( $errors ) {
			set_transient( 'checkflow_admin_errors_' . get_current_user_id(), $errors, 60 );
			self::redirect( 'error', implode( ' ', array_unique( $errors ) ), $funnel_id );
		}

		Checkflow_Repository::save_steps( $funnel_id, $steps );
		if ( ! empty( $settings['override_checkout'] ) ) {
			Checkflow_Repository::set_checkout_override( $funnel_id );
		}
		if ( ! empty( $settings['override_cart'] ) ) {
			Checkflow_Repository::set_cart_override( $funnel_id );
		}
		Checkflow_Repository::flush_cache();
		self::redirect( 'saved', __( 'Funnel saved.', 'checkflow' ), $funnel_id );
	}

	/**
	 * Repair recorded revenue for all tracked orders.
	 *
	 * @return void
	 */
	public static function repair_revenue() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_repair_revenue' );

		$result   = Checkflow_Commerce::repair_order_revenue();
		$funnel_id = isset( $_POST['funnel_id'] ) ? (int) $_POST['funnel_id'] : 0;
		$detail    = sprintf(
			/* translators: 1: synced orders, 2: orders no longer found */
			__( '%1$d order(s) synced, %2$d missing.', 'checkflow' ),
			$result['updated'],
			$result['missing']
		);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'             => 'checkflow-stats',
					'funnel_id'        => $funnel_id,
					'checkflow_msg'    => 'repaired',
					'checkflow_detail' => rawurlencode( $detail ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Mark old manager and preview events as excluded from reports.
	 *
	 * @return void
	 */
	public static function ignore_test_events() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_ignore_test_events' );
		$funnel_id = isset( $_POST['funnel_id'] ) ? (int) $_POST['funnel_id'] : 0;
		$count     = Checkflow_Events::ignore_legacy_test_events( $funnel_id );
		Checkflow_Stats::flush();
		$detail = sprintf(
			/* translators: %d number of events marked as excluded */
			_n( '%d test event was marked as excluded.', '%d test events were marked as excluded.', $count, 'checkflow' ),
			$count
		);
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'             => 'checkflow-stats',
					'funnel_id'        => $funnel_id,
					'checkflow_msg'    => 'ignored',
					'checkflow_detail' => rawurlencode( $detail ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Delete events already marked as excluded for a funnel.
	 *
	 * @return void
	 */
	public static function delete_test_events() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_delete_test_events' );
		$funnel_id = isset( $_POST['funnel_id'] ) ? (int) $_POST['funnel_id'] : 0;
		$count     = Checkflow_Events::delete_internal_events( $funnel_id );
		Checkflow_Stats::flush();
		$detail = sprintf(
			/* translators: %d number of excluded events removed */
			_n( '%d excluded test event was removed.', '%d excluded test events were removed.', $count, 'checkflow' ),
			$count
		);
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'             => 'checkflow-stats',
					'funnel_id'        => $funnel_id,
					'checkflow_msg'    => 'cleared',
					'checkflow_detail' => rawurlencode( $detail ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Exclude or delete every old event before a UTC date.
	 *
	 * @return void
	 */
	public static function old_test_rows() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_old_test_rows' );
		$operation = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
		$date      = isset( $_POST['before'] ) ? sanitize_text_field( wp_unslash( $_POST['before'] ) ) : '';
		$funnel_id = isset( $_POST['funnel_id'] ) ? (int) $_POST['funnel_id'] : 0;
		$scope     = isset( $_POST['scope'] ) && 'all' === sanitize_key( wp_unslash( $_POST['scope'] ) ) ? 'all' : 'funnel';
		$before    = checkflow_utc_cutoff( $date );
		$day       = substr( $before, 0, 10 );
		$msg       = 'error';
		$detail    = __( 'Choose an action and a valid date.', 'checkflow' );
		$args      = array(
			'page'      => 'checkflow-stats',
			'funnel_id' => $funnel_id,
		);
		if ( 'clear' === $operation ) {
			delete_option( 'checkflow_exclude_before' );
			Checkflow_Stats::flush();
			$msg    = 'cleared_old';
			$detail = __( 'Old rows are no longer excluded by date.', 'checkflow' );
		} elseif ( '' !== $before && 'exclude' === $operation ) {
			update_option( 'checkflow_exclude_before', $before, false );
			Checkflow_Stats::flush();
			$msg    = 'excluded_old';
			$detail = sprintf(
				/* translators: %s UTC date */
				__( 'Events before %s UTC are excluded from reports.', 'checkflow' ),
				$day
			);
		} elseif ( '' !== $before && 'delete' === $operation ) {
			if ( 'funnel' === $scope && $funnel_id <= 0 ) {
				$detail = __( 'Select a funnel before deleting rows from one funnel. No rows were deleted.', 'checkflow' );
			} else {
				$scope_id    = 'all' === $scope ? null : $funnel_id;
				$scope_label = 'all' === $scope ? __( 'all funnels', 'checkflow' ) : __( 'this funnel only', 'checkflow' );
				$count       = Checkflow_Events::count_events_before( $before, $scope_id );
				$confirm     = isset( $_POST['confirm'] ) ? strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) ) ) : '';
				$is_confirm  = isset( $_POST['step'] ) && 'confirm' === sanitize_key( wp_unslash( $_POST['step'] ) );
				if ( $count < 1 ) {
					$detail = sprintf(
						/* translators: %s UTC date */
						__( 'No events before %s UTC matched. No rows were deleted.', 'checkflow' ),
						$day
					);
				} elseif ( ! $is_confirm ) {
					$msg    = 'confirm_old';
					$detail = sprintf(
						/* translators: 1: number of events, 2: UTC date, 3: scope */
						_n( '%1$s event before %2$s UTC in %3$s will be permanently deleted.', '%1$s events before %2$s UTC in %3$s will be permanently deleted.', $count, 'checkflow' ),
						number_format_i18n( $count ),
						$day,
						$scope_label
					);
					$args['cf_old_confirm'] = '1';
					$args['old_before']     = $day;
					$args['old_scope']      = $scope;
				} elseif ( 'DELETE' !== $confirm ) {
					$detail = __( 'Type DELETE to confirm the delete. No rows were deleted.', 'checkflow' );
					$args['cf_old_confirm'] = '1';
					$args['old_before']     = $day;
					$args['old_scope']      = $scope;
				} else {
					$deleted = Checkflow_Events::delete_events_before( $before, $scope_id );
					Checkflow_Stats::flush();
					$msg    = 'purged_old';
					$detail = sprintf(
						/* translators: 1: number of events deleted, 2: UTC date, 3: scope */
						_n( '%1$s event before %2$s UTC in %3$s was deleted.', '%1$s events before %2$s UTC in %3$s were deleted.', $deleted, 'checkflow' ),
						number_format_i18n( $deleted ),
						$day,
						$scope_label
					);
				}
			}
		}
		$args['checkflow_msg']    = $msg;
		$args['checkflow_detail'] = rawurlencode( $detail );
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Delete funnel handler.
	 *
	 * @return void
	 */
	public static function delete_funnel() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		check_admin_referer( 'checkflow_delete_funnel_' . $id );
		Checkflow_Repository::delete( $id );
		self::redirect( 'deleted', __( 'Funnel deleted.', 'checkflow' ) );
	}

	/**
	 * Reload the configured catalogue after it changes at the same URL.
	 *
	 * @return void
	 */
	public static function refresh_catalogue() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_refresh_catalogue' );
		Checkflow_Portability::flush_catalogue();
		Checkflow_Portability::catalogue_templates();
		wp_safe_redirect( checkflow_admin_url( array( 'page' => 'checkflow-settings' ) ) );
		exit;
	}

	/**
	 * Forget one of the failed lead emails kept on the Health screen.
	 *
	 * @return void
	 */
	public static function forget_failed_email() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_forget_failed_email' );

		$index  = isset( $_POST['failure'] ) ? (int) $_POST['failure'] : -1;
		$forgot = Checkflow_Branches::forget_failed_email( $index );
		wp_safe_redirect(
			checkflow_admin_url(
				array(
					'page'          => 'checkflow-health',
					'checkflow_msg' => $forgot ? 'removed' : 'error',
				)
			)
		);
		exit;
	}

	/**
	 * Send one of the failed lead emails kept on the Health screen again.
	 *
	 * @return void
	 */
	public static function resend_failed_email() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_resend_failed_email' );

		$index  = isset( $_POST['failure'] ) ? (int) $_POST['failure'] : -1;
		$result = Checkflow_Branches::resend_failed_email( $index );
		$args   = array(
			'page'          => 'checkflow-health',
			'checkflow_msg' => is_wp_error( $result ) ? 'error' : 'resent',
		);
		if ( is_wp_error( $result ) ) {
			$args['checkflow_detail'] = rawurlencode( $result->get_error_message() );
		}
		wp_safe_redirect( checkflow_admin_url( $args ) );
		exit;
	}

	/**
	 * Settle pending offer charges now.
	 *
	 * The sweep that settles a processing or ambiguous charge runs on WP-Cron,
	 * so a store that disables WP-Cron (or one whose events were cleared) would
	 * leave those charges unanswered forever. Health runs the same sweep on
	 * demand, without waiting for the schedule.
	 *
	 * @return void
	 */
	public static function settle_charges() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_settle_charges' );

		$can_stripe      = '' !== Checkflow_Stripe_Charging::secret_key();
		$can_woopayments = Checkflow_WooPayments_Charging::is_available();
		$can_paypal      = Checkflow_PayPal_Charging::is_available();
		$can_square      = Checkflow_Square_Charging::is_available();
		$can_mollie      = Checkflow_Mollie_Charging::is_available();
		if ( ! $can_stripe && ! $can_woopayments && ! $can_paypal && ! $can_square && ! $can_mollie ) {
			wp_safe_redirect(
				checkflow_admin_url(
					array(
						'page'             => 'checkflow-health',
						'checkflow_msg'    => 'error',
						'checkflow_detail' => rawurlencode( __( 'Stripe, WooPayments, PayPal, Square and Mollie are not configured, so pending charges cannot be settled.', 'checkflow' ) ),
					)
				)
			);
			exit;
		}

		$settled = 0;
		if ( $can_stripe ) {
			$settled += Checkflow_Stripe_Charging::reconcile( true );
		}
		if ( $can_woopayments ) {
			$settled += Checkflow_WooPayments_Charging::reconcile( true );
		}
		if ( $can_paypal ) {
			$settled += Checkflow_PayPal_Charging::reconcile( true );
		}
		if ( $can_square ) {
			$settled += Checkflow_Square_Charging::reconcile( true );
		}
		if ( $can_mollie ) {
			$settled += Checkflow_Mollie_Charging::reconcile( true );
		}
		$remaining = Checkflow_Stripe_Charging::pending_count();
		$detail    = $settled
			/* translators: %d: number of settled offer charges. */
			? sprintf( _n( '%d offer charge was settled.', '%d offer charges were settled.', $settled, 'checkflow' ), (int) $settled )
			: __( 'No offer charge needed settling.', 'checkflow' );
		if ( $remaining ) {
			/* translators: %d: number of offer charges still waiting. */
			$detail .= ' ' . sprintf( _n( '%d offer charge is still waiting; run this again in a minute.', '%d offer charges are still waiting; run this again in a minute.', $remaining, 'checkflow' ), (int) $remaining );
		}

		wp_safe_redirect(
			checkflow_admin_url(
				array(
					'page'             => 'checkflow-health',
					'checkflow_msg'    => 'settled',
					'checkflow_detail' => rawurlencode( $detail ),
				)
			)
		);
		exit;
	}

	/**
	 * Save global settings.
	 *
	 * @return void
	 */
	public static function save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_save_settings' );
		$input  = isset( $_POST['settings'] ) ? (array) wp_unslash( $_POST['settings'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each setting is sanitized below.
		$errors = array();

		$catalogue_url = isset( $input['template_catalogue_url'] ) && is_string( $input['template_catalogue_url'] ) ? trim( $input['template_catalogue_url'] ) : '';
		if ( '' !== $catalogue_url && ! preg_match( '#^https?://#i', $catalogue_url ) ) {
			$errors[]      = __( 'The template catalogue URL must start with http:// or https://.', 'checkflow' );
			$catalogue_url = '';
		}
		$previous_catalogue_url = (string) checkflow_setting( 'template_catalogue_url', '' );

		$ai_endpoint = isset( $input['ai_endpoint'] ) && is_string( $input['ai_endpoint'] ) ? trim( $input['ai_endpoint'] ) : '';
		if ( '' !== $ai_endpoint && ! preg_match( '#^https?://#i', $ai_endpoint ) ) {
			$errors[]    = __( 'The AI endpoint must start with http:// or https://.', 'checkflow' );
			$ai_endpoint = '';
		}

		$rates_parsed = checkflow_parse_exchange_rates( isset( $input['exchange_rates'] ) && is_string( $input['exchange_rates'] ) ? sanitize_textarea_field( $input['exchange_rates'] ) : '' );
		if ( ! empty( $rates_parsed['errors'] ) ) {
			$errors[] = sprintf(
				/* translators: %s exchange rate lines that could not be read */
				__( 'These exchange rate lines could not be read: %s. Use one CODE = RATE line per currency, for example EUR = 1.10.', 'checkflow' ),
				implode( ', ', $rates_parsed['errors'] )
			);
		}

		$values = array(
			'segments'             => self::parse_segments( isset( $_POST['segments'] ) ? (array) wp_unslash( $_POST['segments'] ) : array(), $errors ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed and sanitized by parse_segments().
			'sms_gateway'          => isset( $input['sms_gateway'] ) ? sanitize_key( $input['sms_gateway'] ) : 'log',
			'sms_endpoint'         => isset( $input['sms_endpoint'] ) ? esc_url_raw( $input['sms_endpoint'] ) : '',
			'sms_method'           => isset( $input['sms_method'] ) ? sanitize_text_field( $input['sms_method'] ) : 'POST',
			'sms_headers'          => isset( $input['sms_headers'] ) ? sanitize_textarea_field( $input['sms_headers'] ) : '',
			'sms_body'             => isset( $input['sms_body'] ) ? wp_kses_post( $input['sms_body'] ) : '',
			'default_country'      => isset( $input['default_country'] ) ? strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', $input['default_country'] ), 0, 2 ) ) : '',
			'jwt_alg'              => isset( $input['jwt_alg'] ) ? sanitize_text_field( $input['jwt_alg'] ) : 'HS256',
			'jwt_issuer'           => isset( $input['jwt_issuer'] ) ? sanitize_text_field( $input['jwt_issuer'] ) : '',
			'jwt_audience'         => isset( $input['jwt_audience'] ) ? sanitize_text_field( $input['jwt_audience'] ) : '',
			'jwt_claim'            => isset( $input['jwt_claim'] ) ? sanitize_text_field( $input['jwt_claim'] ) : 'sub',
			'jwt_provision_users'  => ! empty( $input['jwt_provision_users'] ) ? 1 : 0,
			'jwt_require_exp'      => ! empty( $input['jwt_require_exp'] ) ? 1 : 0,
			'exchange_rates'       => $rates_parsed['normalized'],
			'guest_email_domain'   => isset( $input['guest_email_domain'] ) ? sanitize_text_field( $input['guest_email_domain'] ) : 'no-email.invalid',
			'sms_preset'           => isset( $input['sms_preset'] ) ? sanitize_key( $input['sms_preset'] ) : '',
			'sms_from'             => isset( $input['sms_from'] ) ? sanitize_text_field( $input['sms_from'] ) : '',
			'recovery_enabled'     => ! empty( $input['recovery_enabled'] ) ? 1 : 0,
			'recovery_delay'       => isset( $input['recovery_delay'] ) ? max( 5, (int) $input['recovery_delay'] ) : 60,
			'recovery_max'         => isset( $input['recovery_max'] ) ? max( 1, min( 5, (int) $input['recovery_max'] ) ) : 1,
			'recovery_channel'     => isset( $input['recovery_channel'] ) && in_array( $input['recovery_channel'], array( 'email', 'sms', 'both' ), true ) ? $input['recovery_channel'] : 'email',
			'recovery_subject'     => isset( $input['recovery_subject'] ) ? sanitize_text_field( $input['recovery_subject'] ) : '',
			'recovery_message'     => isset( $input['recovery_message'] ) ? sanitize_textarea_field( $input['recovery_message'] ) : '',
			'recovery_sms'         => isset( $input['recovery_sms'] ) ? sanitize_textarea_field( $input['recovery_sms'] ) : '',
			'recovery_retention_days' => isset( $input['recovery_retention_days'] ) ? max( 1, (int) $input['recovery_retention_days'] ) : 30,
			'event_retention_days' => isset( $input['event_retention_days'] ) ? max( 7, (int) $input['event_retention_days'] ) : 180,
			'failed_email_limit'   => isset( $input['failed_email_limit'] ) ? max( 20, min( 2000, (int) $input['failed_email_limit'] ) ) : 200,
			'invoice_heading'      => isset( $input['invoice_heading'] ) ? sanitize_text_field( $input['invoice_heading'] ) : __( 'Invoice', 'checkflow' ),
			'invoice_note'         => isset( $input['invoice_note'] ) ? sanitize_textarea_field( $input['invoice_note'] ) : '',
			'invoice_footer'       => isset( $input['invoice_footer'] ) ? sanitize_text_field( $input['invoice_footer'] ) : '',
			'invoice_accent'       => isset( $input['invoice_accent'] ) && preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $input['invoice_accent'] ) ? (string) $input['invoice_accent'] : '#0b5cff',
			'invoice_show_logo'    => ! empty( $input['invoice_show_logo'] ) ? 1 : 0,
			'invoice_show_sku'     => ! empty( $input['invoice_show_sku'] ) ? 1 : 0,
			'delete_data'          => ! empty( $input['delete_data'] ) ? 1 : 0,
			'template_catalogue_url' => esc_url_raw( $catalogue_url ),
			'ai_endpoint'          => esc_url_raw( $ai_endpoint ),
			'ai_model'             => isset( $input['ai_model'] ) ? sanitize_text_field( $input['ai_model'] ) : '',
			);

		// Secret fields are never printed back into the Settings screen. An
		// empty field keeps the stored value; the per-field remove checkbox
		// clears it.
		foreach ( array( 'sms_api_key', 'sms_secret', 'jwt_secret', 'ai_api_key' ) as $secret_key ) {
			$posted_secret = isset( $input[ $secret_key ] ) && is_string( $input[ $secret_key ] ) ? trim( $input[ $secret_key ] ) : '';
			if ( '' !== $posted_secret ) {
				$values[ $secret_key ] = sanitize_text_field( $posted_secret );
			} elseif ( ! empty( $input[ 'remove_' . $secret_key ] ) ) {
				$values[ $secret_key ] = '';
			} else {
				$values[ $secret_key ] = (string) checkflow_setting( $secret_key, '' );
			}
		}

		if ( $errors ) {
			wp_safe_redirect(
				checkflow_admin_url(
					array(
						'page'             => 'checkflow-settings',
						'checkflow_msg'    => 'error',
						'checkflow_detail' => rawurlencode( implode( ' ', $errors ) ),
					)
				)
			);
			exit;
		}

		Checkflow_Settings::update( $values );
		if ( $previous_catalogue_url !== $values['template_catalogue_url'] ) {
			Checkflow_Portability::flush_catalogue( $previous_catalogue_url );
			Checkflow_Portability::flush_catalogue( $values['template_catalogue_url'] );
		}
		if ( ! empty( $values['sms_preset'] ) ) {
			Checkflow_Sms::apply_preset( $values['sms_preset'] );
		}
		Checkflow_Stats::flush();
		wp_safe_redirect( checkflow_admin_url( array( 'page' => 'checkflow-settings', 'checkflow_msg' => 'saved' ) ) );
		exit;
	}

	/**
	 * Parse one condition rule from a repeater row.
	 *
	 * @param array $item Row.
	 * @return array
	 */
	protected static function parse_rule_from_item( $item ) {
		if ( ! is_array( $item ) ) {
			return array();
		}
		$source = isset( $item['source'] ) ? trim( (string) $item['source'] ) : '';
		if ( '__custom' === $source && ! empty( $item['source_custom'] ) ) {
			$source = trim( (string) $item['source_custom'] );
		}
		$source = preg_replace( '/[^A-Za-z0-9_.\-]/', '', $source );
		if ( '' === $source ) {
			return array();
		}
		$operator  = isset( $item['operator'] ) ? sanitize_key( $item['operator'] ) : 'is';
		$operators = Checkflow_Conditions::operators();
		if ( ! isset( $operators[ $operator ] ) ) {
			$operator = 'is';
		}
		$value = isset( $item['value'] ) ? sanitize_text_field( (string) $item['value'] ) : '';
		if ( in_array( $operator, array( 'in', 'not_in', 'between' ), true ) ) {
			$value = array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' ) );
		}
		return array(
			'source'   => $source,
			'operator' => $operator,
			'value'    => $value,
		);
	}

	/**
	 * Parse the audience segment rows from Funnel settings.
	 *
	 * A row with neither a name nor rules is the empty template (or a row
	 * the merchant cleared), so it is not stored. Ids are kept as posted so
	 * the rules that already name a segment keep resolving after a rename,
	 * and duplicates get a suffix instead of overwriting each other.
	 *
	 * A segment's grouped rules (`any`, `none`, a hand-written `all`) have no
	 * repeater row, so the advanced JSON box keeps them the way the step JSON
	 * box does; the two halves merge with duplicates removed.
	 *
	 * @param array $posted Posted segment rows.
	 * @param array $errors Error collector.
	 * @return array[]
	 */
	protected static function parse_segments( $posted, &$errors = array() ) {
		$segments = array();
		$seen     = array();
		foreach ( (array) $posted as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$id    = isset( $item['id'] ) ? sanitize_key( $item['id'] ) : '';
			$name  = isset( $item['name'] ) ? sanitize_text_field( wp_unslash( $item['name'] ) ) : '';
			$label = sprintf(
				/* translators: %s segment name or id */
				__( 'the rules for the segment “%s”', 'checkflow' ),
				'' !== $name ? $name : ( '' !== $id ? $id : __( 'Untitled segment', 'checkflow' ) )
			);
			$rules = self::parse_condition_list( $item, 'rules', 'rules_json', $errors, $label );
			if ( '' === $name && ! $rules ) {
				continue;
			}

			if ( '' === $id ) {
				$id = sanitize_key( $name );
			}
			if ( '' === $id ) {
				$id = 'segment-' . ( count( $segments ) + 1 );
			}
			$base = $id;
			for ( $suffix = 2; isset( $seen[ $id ] ); $suffix++ ) {
				$id = $base . '-' . $suffix;
			}
			$seen[ $id ] = true;

			$segments[] = array(
				'id'    => $id,
				'name'  => '' !== $name ? $name : $id,
				'rules' => $rules,
			);
		}
		return $segments;
	}

	/**
	 * Parse the step visibility conditions (repeater + advanced JSON).
	 *
	 * @param array $row    Step row.
	 * @param array $errors Error collector.
	 * @return array
	 */
	protected static function parse_step_conditions( $row, &$errors ) {
		return self::parse_condition_list( $row, 'step_conditions', 'conditions', $errors );
	}

	/**
	 * Parse the “skip this step when” rules.
	 *
	 * @param array $row    Step row.
	 * @param array $errors Error collector.
	 * @return array
	 */
	protected static function parse_skip_conditions( $row, &$errors ) {
		return self::parse_condition_list( $row, 'skip_condition_rows', 'skip_conditions', $errors );
	}

	/**
	 * Parse a rule repeater into an `all` rule set, keeping any hand-written
	 * JSON that the rows do not already cover.
	 *
	 * @param array  $row      Step row.
	 * @param string $rows_key Repeater key.
	 * @param string $json_key Advanced JSON key.
	 * @param array  $errors   Error collector.
	 * @param string $label    Field name for the invalid-JSON message.
	 * @return array
	 */
	protected static function parse_condition_list( $row, $rows_key, $json_key, &$errors, $label = '' ) {
		$rules = self::parse_json_field( $row, $json_key, $errors, $label );
		$rows  = array();
		if ( ! empty( $row[ $rows_key ] ) && is_array( $row[ $rows_key ] ) ) {
			foreach ( $row[ $rows_key ] as $item ) {
				$rule = self::parse_rule_from_item( $item );
				if ( $rule ) {
					$rows[] = $rule;
				}
			}
		}

		// The JSON box now only carries what the rows do not show, so the two
		// halves are disjoint in normal use. Merging with de-duplication keeps
		// saves idempotent for stores written before this fix, where the box
		// still contains the rows themselves.
		$json_all = array();
		if ( is_array( $rules ) ) {
			if ( isset( $rules['all'] ) && is_array( $rules['all'] ) ) {
				$json_all = $rules['all'];
			} elseif ( isset( $rules['source'] ) ) {
				$json_all = array( $rules );
			}
		}

		$all = self::dedupe_rules( array_merge( $rows, $json_all ) );
		if ( ! $all ) {
			return is_array( $rules ) ? $rules : array();
		}

		$rest = is_array( $rules ) ? $rules : array();
		unset( $rest['all'], $rest['source'] );
		return array( 'all' => $all ) + $rest;
	}

	/**
	 * Parse one custom checkout field row.
	 *
	 * @param mixed $item Posted row.
	 * @return array
	 */
	protected static function parse_custom_field_row( $item ) {
		if ( ! is_array( $item ) ) {
			return array();
		}
		$key = isset( $item['key'] ) && is_scalar( $item['key'] ) ? sanitize_key( (string) $item['key'] ) : '';
		if ( '' === $key ) {
			return array();
		}
		$key = 0 === strpos( $key, 'checkflow_' ) ? $key : 'checkflow_' . $key;
		$allowed = array( 'text', 'textarea', 'select', 'checkbox', 'number', 'tel', 'email', 'date' );
		$type    = isset( $item['type'] ) && is_scalar( $item['type'] ) ? sanitize_key( (string) $item['type'] ) : 'text';
		$type    = in_array( $type, $allowed, true ) ? $type : 'text';
		$label   = isset( $item['label'] ) && is_scalar( $item['label'] ) ? trim( sanitize_text_field( (string) $item['label'] ) ) : '';
		$row     = array(
			'key'         => $key,
			'label'       => '' !== $label ? $label : $key,
			'type'        => $type,
			'required'    => ! empty( $item['required'] ) ? 1 : 0,
			'placeholder' => isset( $item['placeholder'] ) && is_scalar( $item['placeholder'] ) ? sanitize_text_field( (string) $item['placeholder'] ) : '',
		);
		if ( 'select' === $type ) {
			$options = self::parse_custom_options( isset( $item['options'] ) ? $item['options'] : '' );
			if ( $options ) {
				$row['options'] = $options;
			}
		}
		if ( 'date' === $type ) {
			$date = Checkflow_Calendar::resolve_field( $item );
			$row['calendar']   = $date['calendar'];
			$row['picker']     = $date['picker'];
			$row['style']      = $date['style'];
			$row['lang']       = $date['lang'];
			$row['digits']     = $date['digits'];
			$row['week_start'] = $date['week_start'];
			$row['format']     = $date['format'];
		}
		return $row;
	}

	/**
	 * Parse select options typed in a custom field row.
	 *
	 * @param mixed $raw Options text or list.
	 * @return array<int,array{value:string,label:string}>
	 */
	protected static function parse_custom_options( $raw ) {
		$lines = is_array( $raw ) ? $raw : preg_split( '/[\r\n,]+/', (string) $raw );
		$out   = array();
		$seen  = array();
		foreach ( (array) $lines as $line ) {
			if ( is_array( $line ) ) {
				$value = isset( $line['value'] ) && is_scalar( $line['value'] ) ? sanitize_text_field( (string) $line['value'] ) : '';
				$label = isset( $line['label'] ) && is_scalar( $line['label'] ) ? sanitize_text_field( (string) $line['label'] ) : $value;
			} else {
				$line = trim( (string) $line );
				if ( '' === $line ) {
					continue;
				}
				$parts = explode( '|', $line, 2 );
				$label = trim( sanitize_text_field( $parts[0] ) );
				$value = isset( $parts[1] ) ? trim( sanitize_text_field( $parts[1] ) ) : $label;
			}
			if ( '' === $value ) {
				$value = $label;
			}
			if ( '' === $value || isset( $seen[ $value ] ) ) {
				continue;
			}
			$seen[ $value ] = true;
			$out[]          = array(
				'value' => $value,
				'label' => '' !== $label ? $label : $value,
			);
		}
		return $out;
	}

	/**
	 * Parse the checkout field rules table.
	 *
	 * @param array $row    Step row.
	 * @param array $errors Error collector.
	 * @return array
	 */
	protected static function parse_field_rules( $row, &$errors ) {
		$base = self::parse_json_field( $row, 'field_rules_advanced', $errors );
		$in   = isset( $row['field_rules'] ) && is_array( $row['field_rules'] ) ? $row['field_rules'] : array();
		$known = array_keys( Checkflow_Fields::known_fields() );

		// Custom fields come from the repeater rows above and from custom
		// fields written by hand in the advanced JSON box. A row wins when
		// both use the same key.
		$custom_rows = array();
		$customs     = array();
		foreach ( (array) ( isset( $in['custom'] ) ? $in['custom'] : array() ) as $item ) {
			$custom = self::parse_custom_field_row( $item );
			if ( ! $custom ) {
				continue;
			}
			$custom_rows[ $custom['key'] ] = $custom;
			$customs[]                     = $custom['key'];
		}
		$json_customs = array();
		foreach ( (array) ( isset( $base['custom'] ) ? $base['custom'] : array() ) as $custom ) {
			if ( ! is_array( $custom ) ) {
				continue;
			}
			$key = isset( $custom['key'] ) && is_scalar( $custom['key'] ) ? sanitize_key( (string) $custom['key'] ) : '';
			if ( '' === $key ) {
				continue;
			}
			$key = 0 === strpos( $key, 'checkflow_' ) ? $key : 'checkflow_' . $key;
			if ( ! in_array( $key, $customs, true ) ) {
				$customs[] = $key;
			}
			if ( ! isset( $custom_rows[ $key ] ) ) {
				$json_customs[ $key ] = $custom;
			}
		}

		$hide = array();
		foreach ( (array) ( isset( $in['hide'] ) ? $in['hide'] : array() ) as $key ) {
			$key = sanitize_key( $key );
			if ( in_array( $key, $known, true ) && ! in_array( $key, $hide, true ) ) {
				$hide[] = $key;
			}
		}

		$require  = array();
		$optional = array();
		foreach ( (array) ( isset( $in['require_mode'] ) ? $in['require_mode'] : array() ) as $key => $mode ) {
			$key = sanitize_key( $key );
			if ( ! in_array( $key, $known, true ) ) {
				continue;
			}
			if ( 'require' === $mode ) {
				$require[] = $key;
			} elseif ( 'optional' === $mode ) {
				$optional[] = $key;
			}
		}

		$labels       = array();
		$placeholders = array();
		$defaults     = array();
		foreach ( array( 'labels', 'placeholders', 'defaults' ) as $input_key ) {
			foreach ( (array) ( isset( $in[ $input_key ] ) ? $in[ $input_key ] : array() ) as $key => $value ) {
				$key = sanitize_key( $key );
				if ( ! in_array( $key, $known, true ) || ! is_scalar( $value ) ) {
					continue;
				}
				$value = trim( sanitize_text_field( (string) $value ) );
				if ( '' === $value ) {
					continue;
				}
				if ( 'defaults' === $input_key ) {
					$defaults[ $key ] = $value;
				} elseif ( 'labels' === $input_key ) {
					$labels[ $key ] = $value;
				} else {
					$placeholders[ $key ] = $value;
				}
			}
		}

		$conditional = array();
		foreach ( (array) ( isset( $in['conditional'] ) ? $in['conditional'] : array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$field = isset( $item['field'] ) ? sanitize_key( $item['field'] ) : '';
			if ( ! in_array( $field, $known, true ) && in_array( 'checkflow_' . $field, $customs, true ) ) {
				$field = 'checkflow_' . $field;
			}
			if ( ! in_array( $field, $known, true ) && ! in_array( $field, $customs, true ) ) {
				continue;
			}
			$rule = self::parse_rule_from_item( $item );
			if ( ! $rule ) {
				continue;
			}
			$conditional[] = array(
				'field' => $field,
				'rules' => array( 'all' => array( $rule ) ),
			);
		}

		$clean                  = is_array( $base ) ? $base : array();
		$clean['hide']          = $hide;
		$clean['require']       = $require;
		$clean['optional']      = $optional;
		$clean['labels']        = $labels;
		$clean['placeholders']  = $placeholders;
		$clean['defaults']      = $defaults;
		$clean['conditional']   = $conditional;
		$clean['smart_country'] = ! empty( $in['smart_country'] ) ? 1 : 0;
		$clean['custom']        = array_values( array_merge( $json_customs, $custom_rows ) );

		return $clean;
	}

	/**
	 * Parse coupon rule rows.
	 *
	 * Rows are flat — one condition and the coupon to apply when it matches —
	 * so the stored shape and the editor shape are identical and a repeated
	 * save cannot duplicate a rule.
	 *
	 * @param array $row Step row.
	 * @return array
	 */
	protected static function parse_coupon_rules( $row ) {
		$out = array();
		if ( empty( $row['coupon_rows'] ) || ! is_array( $row['coupon_rows'] ) ) {
			return $out;
		}
		foreach ( $row['coupon_rows'] as $item ) {
			$rule = self::parse_rule_from_item( $item );
			$code = isset( $item['code'] ) ? sanitize_text_field( (string) $item['code'] ) : '';
			$code = function_exists( 'wc_format_coupon_code' ) ? wc_format_coupon_code( $code ) : $code;
			if ( ! $rule || '' === $code ) {
				continue;
			}
			$entry = array_merge( $rule, array( 'code' => $code ) );
			$out[ md5( wp_json_encode( $entry ) ) ] = $entry;
		}
		return array_values( $out );
	}

	/**
	 * Parse payment or shipping rules (repeater + advanced JSON).
	 *
	 * @param array  $row    Step row.
	 * @param string $type   payment|shipping.
	 * @param array  $errors Error collector.
	 * @return array
	 */
	protected static function parse_gateway_rules( $row, $type, &$errors ) {
		$json_key = 'payment' === $type ? 'payment_rules' : 'shipping_rules';
		$row_key  = 'payment' === $type ? 'payment_rows' : 'shipping_rows';
		$rules    = self::parse_json_field( $row, $json_key, $errors );
		$out      = array();

		if ( ! empty( $row[ $row_key ] ) && is_array( $row[ $row_key ] ) ) {
			foreach ( $row[ $row_key ] as $item ) {
				$rule = self::parse_rule_from_item( $item );
				if ( ! $rule ) {
					continue;
				}
				$targets = array();
				$raw_targets = isset( $item['targets'] ) ? $item['targets'] : array();
				$raw_targets = is_array( $raw_targets ) ? $raw_targets : explode( ',', (string) $raw_targets );
				foreach ( $raw_targets as $target ) {
					$target = preg_replace( '/[^A-Za-z0-9_:\-\.]/', '', trim( (string) $target ) );
					if ( '' !== $target ) {
						$targets[] = $target;
					}
				}
				$entry = array( 'rules' => array( 'all' => array( $rule ) ) );
				if ( ! $targets ) {
					continue;
				}
				if ( 'allow' === ( isset( $item['action'] ) ? $item['action'] : 'hide' ) ) {
					$entry['allow'] = $targets;
				} else {
					$entry['hide'] = $targets;
				}
				$out[] = $entry;
			}
		}

		$clean = array();
		foreach ( (array) $rules as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$has_targets = ! empty( $entry['hide'] ) || ! empty( $entry['allow'] );
			if ( ! $has_targets || empty( $entry['rules'] ) ) {
				continue;
			}
			$clean[] = $entry;
		}

		return self::dedupe_entries( array_merge( $out, $clean ) );
	}

	/**
	 * Parse a JSON textarea field.
	 *
	 * @param array  $row    Step row.
	 * @param string $key    Field key.
	 * @param array  $errors Error collector.
	 * @param string $label  Field name for the message, defaults to the key.
	 * @return array
	 */
	protected static function parse_json_field( $row, $key, &$errors, $label = '' ) {
		$value = isset( $row[ $key ] ) ? $row[ $key ] : '';
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return array();
		}
		$decoded = json_decode( $value, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			$errors[] = sprintf( /* translators: %s field name */ __( 'Invalid JSON in %s.', 'checkflow' ), '' !== $label ? $label : $key );
			return array();
		}
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Parse a JSON string silently.
	 *
	 * @param mixed $value  Raw value.
	 * @param array $errors Error collector.
	 * @return array
	 */
	protected static function parse_json_string( $value, &$errors ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( '' === trim( (string) $value ) ) {
			return array();
		}
		$decoded = json_decode( (string) $value, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			$errors[] = __( 'Invalid JSON in a bump, offer or variant rule.', 'checkflow' );
			return array();
		}
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Build repeater rows from posted arrays.
	 *
	 * @param array  $row   Step row.
	 * @param string $key   Repeater key.
	 * @param array  $props Row properties.
	 * @return array
	 */
	protected static function parse_repeater( $row, $key, $props ) {
		if ( empty( $row[ $key ] ) || ! is_array( $row[ $key ] ) ) {
			return array();
		}
		$rows = array();
		foreach ( $row[ $key ] as $item ) {
			if ( ! is_array( $item ) || empty( $item['product_id'] ) ) {
				continue;
			}
			$clean            = array();
			$clean['id']      = isset( $item['id'] ) ? sanitize_key( $item['id'] ) : '';
			$clean['product_id'] = (int) $item['product_id'];
			foreach ( $props as $prop ) {
				if ( ! isset( $item[ $prop ] ) ) {
					continue;
				}
				$clean[ $prop ] = in_array( $prop, array( 'price' ), true ) ? $item[ $prop ] : sanitize_text_field( $item[ $prop ] );
			}
			$rows[] = $clean;
		}
		return $rows;
	}

	/**
	 * Parse page-builder field mapping rows.
	 *
	 * @param array $row Step row.
	 * @return array
	 */
	protected static function parse_field_map( $row ) {
		if ( empty( $row['field_map'] ) || ! is_array( $row['field_map'] ) ) {
			return array();
		}
		$allowed = array_keys( self::field_targets() );
		$map     = array();
		foreach ( $row['field_map'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$source = isset( $item['source'] ) ? sanitize_text_field( $item['source'] ) : '';
			$target = isset( $item['target'] ) ? sanitize_key( $item['target'] ) : '';
			$source = trim( preg_replace( '/[;{}<>]/', '', $source ) );
			if ( '' === $source || '' === $target || ! in_array( $target, $allowed, true ) ) {
				continue;
			}
			$map[] = array(
				'source' => $source,
				'target' => $target,
			);
		}
		return $map;
	}

	/**
	 * Parse the step button configuration.
	 *
	 * @param array $row Step row.
	 * @return array
	 */
	protected static function parse_button( $row ) {
		$button = isset( $row['button'] ) && is_array( $row['button'] ) ? $row['button'] : array();
		return array(
			'selector' => isset( $button['selector'] ) ? checkflow_sanitize_selector( $button['selector'] ) : '',
			'label'    => isset( $button['label'] ) ? sanitize_text_field( $button['label'] ) : '',
			'method'   => isset( $button['method'] ) && 'get' === strtolower( (string) $button['method'] ) ? 'get' : 'post',
			'scope'    => isset( $button['scope'] ) ? checkflow_sanitize_selector( $button['scope'] ) : '',
		);
	}

	/**
	 * Parse form-builder fields.
	 *
	 * @param array $row Step row.
	 * @return array
	 */
	protected static function parse_form_fields( $row ) {
		if ( empty( $row['form_fields'] ) || ! is_array( $row['form_fields'] ) ) {
			return array();
		}
		$fields = array();
		$seen   = array();
		foreach ( $row['form_fields'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$name = isset( $item['name'] ) ? sanitize_key( $item['name'] ) : '';
			if ( '' === $name || isset( $seen[ $name ] ) ) {
				continue;
			}
			$type           = isset( $item['type'] ) ? sanitize_key( $item['type'] ) : 'text';
			$type           = in_array( $type, Checkflow_Forms::TYPES, true ) ? $type : 'text';
			$seen[ $name ]  = true;
			$field          = array(
				'name'        => $name,
				'label'       => isset( $item['label'] ) ? sanitize_text_field( $item['label'] ) : '',
				'type'        => $type,
				'required'    => ! empty( $item['required'] ) ? 1 : 0,
				'placeholder' => isset( $item['placeholder'] ) ? sanitize_text_field( $item['placeholder'] ) : '',
				'options'     => isset( $item['options'] ) ? sanitize_textarea_field( $item['options'] ) : '',
				'default'     => isset( $item['default'] ) ? sanitize_text_field( $item['default'] ) : '',
				'show_if'     => Checkflow_Forms::show_if(
					array(
						'source'   => isset( $item['show_if_source'] ) ? $item['show_if_source'] : '',
						'operator' => isset( $item['show_if_operator'] ) ? $item['show_if_operator'] : 'is',
						'value'    => isset( $item['show_if_value'] ) ? $item['show_if_value'] : '',
					)
				),
			);
			if ( 'date' === $type ) {
				$field = array_merge( $field, Checkflow_Calendar::resolve_field( $item ) );
			}
			$fields[] = $field;
		}
		return $fields;
	}

	/**
	 * Parse prefill rules (query / POST / cookie / session → field).
	 *
	 * @param array $row Step row.
	 * @return array
	 */
	protected static function parse_prefill( $row ) {
		if ( empty( $row['prefill'] ) || ! is_array( $row['prefill'] ) ) {
			return array();
		}
		$rules = array();
		foreach ( $row['prefill'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$source = isset( $item['source'] ) ? sanitize_key( $item['source'] ) : 'query';
			$source = in_array( $source, array( 'query', 'post', 'cookie', 'session' ), true ) ? $source : 'query';
			$key    = isset( $item['key'] ) ? substr( sanitize_text_field( $item['key'] ), 0, 64 ) : '';
			$target = isset( $item['target'] ) ? checkflow_sanitize_selector( $item['target'] ) : '';
			if ( '' === $key || '' === $target ) {
				continue;
			}
			$rules[] = array(
				'source' => $source,
				'key'    => $key,
				'target' => $target,
			);
		}
		return $rules;
	}

	/**
	 * Parse branches (conditional redirect + webhook).
	 *
	 * @param array $row    Step row.
	 * @param array $errors Error collector.
	 * @return array
	 */
	protected static function parse_branches( $row, &$errors ) {
		if ( empty( $row['branches'] ) || ! is_array( $row['branches'] ) ) {
			return array();
		}
		$branches = array();
		foreach ( $row['branches'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$url      = isset( $item['webhook_url'] ) && is_scalar( $item['webhook_url'] ) ? esc_url_raw( trim( (string) $item['webhook_url'] ) ) : '';
			$redirect = isset( $item['redirect_step'] ) && is_scalar( $item['redirect_step'] ) ? sanitize_key( (string) $item['redirect_step'] ) : '';
			$email    = isset( $item['notify_email'] ) && is_scalar( $item['notify_email'] ) ? sanitize_email( (string) $item['notify_email'] ) : '';
			if ( '' === $url && '' === $redirect && '' === $email ) {
				continue;
			}
			$branches[] = array(
				'label'          => isset( $item['label'] ) && is_scalar( $item['label'] ) ? sanitize_text_field( (string) $item['label'] ) : '',
				'rules'          => self::parse_json_string( isset( $item['rules'] ) && is_scalar( $item['rules'] ) ? (string) $item['rules'] : '', $errors ),
				'webhook_url'    => $url,
				'webhook_method' => isset( $item['webhook_method'] ) && is_scalar( $item['webhook_method'] ) && 'GET' === strtoupper( (string) $item['webhook_method'] ) ? 'GET' : 'POST',
				'payload'        => self::parse_json_string( isset( $item['payload'] ) && is_scalar( $item['payload'] ) ? (string) $item['payload'] : '', $errors ),
				'notify_email'   => $email,
				'notify_subject' => isset( $item['notify_subject'] ) && is_scalar( $item['notify_subject'] ) ? sanitize_text_field( (string) $item['notify_subject'] ) : '',
				'notify_body'    => isset( $item['notify_body'] ) && is_scalar( $item['notify_body'] ) ? sanitize_textarea_field( (string) $item['notify_body'] ) : '',
				'redirect_step'  => $redirect,
			);
		}
		return $branches;
	}

	/**
	 * Parse per-step custom JavaScript.
	 *
	 * Only users who may publish unfiltered HTML can store script; everyone
	 * else gets a validation error instead of silently losing it.
	 *
	 * @param array $row    Step row.
	 * @param array $errors Error collector.
	 * @return string
	 */
	protected static function parse_custom_js( $row, &$errors ) {
		$js = isset( $row['custom_js'] ) ? trim( (string) $row['custom_js'] ) : '';
		if ( '' === $js ) {
			return '';
		}
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$errors[] = __( 'Custom JavaScript can only be saved by a user allowed to publish unfiltered HTML.', 'checkflow' );
			return '';
		}
		return str_ireplace( array( '</script', '<!--', '-->' ), '', $js );
	}

	/**
	 * Download a funnel as JSON.
	 *
	 * @return void
	 */
	public static function export_funnel() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		check_admin_referer( 'checkflow_export_funnel_' . $id );

		$document = Checkflow_Portability::export_funnel( $id );
		if ( ! $document ) {
			wp_die( esc_html__( 'That funnel does not exist.', 'checkflow' ), '', array( 'response' => 404 ) );
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="checkflow-' . sanitize_file_name( $document['funnel']['slug'] ) . '.json"' );
		echo wp_json_encode( $document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Import a funnel from an uploaded/pasted document or a starter template.
	 *
	 * @return void
	 */
	public static function import_funnel() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_import_funnel' );

		if ( ! empty( $_POST['checkflow_template'] ) ) {
			$result = Checkflow_Portability::create_from_template( sanitize_key( wp_unslash( $_POST['checkflow_template'] ) ) );
		} else {
			$raw = '';
			if ( ! empty( $_FILES['checkflow_file']['tmp_name'] ) && empty( $_FILES['checkflow_file']['error'] ) ) {
				$file = $_FILES['checkflow_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				if ( (int) $file['size'] < 1048576 && is_uploaded_file( $file['tmp_name'] ) ) {
					$raw = (string) file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				}
			}
			if ( '' === trim( $raw ) && ! empty( $_POST['checkflow_json'] ) ) {
				$raw = wp_unslash( $_POST['checkflow_json'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
			$result = '' === trim( $raw )
				? new WP_Error( 'checkflow_import_empty', __( 'Choose a file, paste JSON, or pick a starter template.', 'checkflow' ) )
				: Checkflow_Portability::import_funnel( $raw );
		}

		if ( is_wp_error( $result ) ) {
			self::redirect( 'error', $result->get_error_message() );
		}
		self::redirect( 'imported', '', (int) $result );
	}

	/**
	 * Diagnostics screen.
	 *
	 * @return void
	 */
	public static function screen_health() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::notice();
		$checks = Checkflow_Health::checks();
		$buckets = array(
			'fail' => array(),
			'warn' => array(),
			'pass' => array(),
		);
		foreach ( $checks as $check ) {
			$buckets[ isset( $buckets[ $check['status'] ] ) ? $check['status'] : 'warn' ][] = $check;
		}
		$checks = array_merge( $buckets['fail'], $buckets['warn'], $buckets['pass'] );
		$maps   = Checkflow_Health::field_maps();
		$failed_lead_emails = Checkflow_Branches::failed_emails();
		$failed_lead_drops  = Checkflow_Branches::failed_email_drops();
		$pending_charges    = Checkflow_Stripe_Charging::pending_count();
		$labels = array(
			'pass' => __( 'OK', 'checkflow' ),
			'warn' => __( 'Check', 'checkflow' ),
			'fail' => __( 'Problem', 'checkflow' ),
		);
		?>
		<div class="wrap checkflow-admin">
			<h1 class="checkflow-title"><span class="dashicons dashicons-heart" aria-hidden="true"></span> <?php esc_html_e( 'Checkflow health', 'checkflow' ); ?></h1>
			<p class="description"><?php esc_html_e( 'What Checkflow can see about this store right now. Start here when a funnel does not behave the way the editor says it should.', 'checkflow' ); ?></p>

			<p class="checkflow-health-summary">
				<span class="checkflow-pill checkflow-pill--<?php echo esc_attr( self::health_pill_class( 'fail' ) ); ?>"><?php echo esc_html( sprintf( /* translators: %d number of checks */ _n( '%d problem', '%d problems', count( $buckets['fail'] ), 'checkflow' ), count( $buckets['fail'] ) ) ); ?></span>
				<span class="checkflow-pill checkflow-pill--<?php echo esc_attr( self::health_pill_class( 'warn' ) ); ?>"><?php echo esc_html( sprintf( /* translators: %d number of checks */ _n( '%d to check', '%d to check', count( $buckets['warn'] ), 'checkflow' ), count( $buckets['warn'] ) ) ); ?></span>
				<span class="checkflow-pill checkflow-pill--<?php echo esc_attr( self::health_pill_class( 'pass' ) ); ?>"><?php echo esc_html( sprintf( /* translators: %d number of checks */ _n( '%d OK', '%d OK', count( $buckets['pass'] ), 'checkflow' ), count( $buckets['pass'] ) ) ); ?></span>
			</p>

			<table class="widefat striped checkflow-table">
				<thead><tr><th><?php esc_html_e( 'Check', 'checkflow' ); ?></th><th><?php esc_html_e( 'Status', 'checkflow' ); ?></th><th><?php esc_html_e( 'Detail', 'checkflow' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $checks as $check ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $check['label'] ); ?></strong></td>
							<td><span class="checkflow-pill checkflow-pill--<?php echo esc_attr( self::health_pill_class( $check['status'] ) ); ?>"><?php echo esc_html( isset( $labels[ $check['status'] ] ) ? $labels[ $check['status'] ] : $check['status'] ); ?></span></td>
							<td><?php echo esc_html( $check['detail'] ); ?><?php if ( ! empty( $check['fix'] ) ) : ?><br><em><?php echo esc_html( $check['fix'] ); ?></em><?php endif; ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $failed_lead_emails || $failed_lead_drops['count'] ) : ?>
				<div class="checkflow-card">
					<h2><span class="dashicons dashicons-email-alt" aria-hidden="true"></span> <?php esc_html_e( 'Failed lead emails', 'checkflow' ); ?></h2>
					<p class="description"><?php /* translators: %d: number of failed lead emails kept. */ printf( esc_html__( 'A branch email that could not be sent is kept here with the submitted lead data, so the lead can still be followed up. The newest %d failures are stored.', 'checkflow' ), (int) Checkflow_Branches::failed_email_limit() ); ?></p>
					<?php if ( $failed_lead_drops['count'] ) : ?>
						<p class="checkflow-guidance">
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<span><?php /* translators: %d: number of dropped failed lead emails. */ printf( esc_html( _n( '%d older failed lead email was dropped when the stored list was full. Raise “Failed lead emails to keep” in Settings to keep more during an outage.', '%d older failed lead emails were dropped when the stored list was full. Raise “Failed lead emails to keep” in Settings to keep more during an outage.', $failed_lead_drops['count'], 'checkflow' ) ), (int) $failed_lead_drops['count'] ); ?></span>
						</p>
					<?php endif; ?>
					<?php if ( $failed_lead_emails ) : ?>
					<table class="widefat striped checkflow-table">
						<thead><tr><th><?php esc_html_e( 'When', 'checkflow' ); ?></th><th><?php esc_html_e( 'Funnel / step', 'checkflow' ); ?></th><th><?php esc_html_e( 'To', 'checkflow' ); ?></th><th><?php esc_html_e( 'Error', 'checkflow' ); ?></th><th><?php esc_html_e( 'Lead data', 'checkflow' ); ?></th><th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'checkflow' ); ?></span></th></tr></thead>
						<tbody>
							<?php foreach ( $failed_lead_emails as $index => $failure ) : ?>
								<tr>
									<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( isset( $failure['time'] ) ? $failure['time'] : 0 ) ) ); ?></td>
									<td><?php echo esc_html( trim( ( isset( $failure['funnel'] ) ? $failure['funnel'] : '' ) . ' / ' . ( isset( $failure['step'] ) ? $failure['step'] : '' ), ' /' ) ); ?></td>
									<td><?php echo esc_html( isset( $failure['to'] ) ? $failure['to'] : '' ); ?></td>
									<td><?php echo esc_html( isset( $failure['error'] ) ? $failure['error'] : '' ); ?></td>
									<td><details><summary><?php esc_html_e( 'Show fields', 'checkflow' ); ?></summary><pre class="checkflow-mono"><?php echo esc_html( wp_json_encode( isset( $failure['data'] ) ? $failure['data'] : array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre></details></td>
									<td>
										<div class="checkflow-failure-actions">
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
												<input type="hidden" name="action" value="checkflow_resend_failed_email">
												<input type="hidden" name="failure" value="<?php echo esc_attr( (string) $index ); ?>">
												<?php wp_nonce_field( 'checkflow_resend_failed_email' ); ?>
												<button type="submit" class="button button-small"><?php esc_html_e( 'Resend', 'checkflow' ); ?></button>
											</form>
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
												<input type="hidden" name="action" value="checkflow_forget_failed_email">
												<input type="hidden" name="failure" value="<?php echo esc_attr( (string) $index ); ?>">
												<?php wp_nonce_field( 'checkflow_forget_failed_email' ); ?>
												<button type="submit" class="button button-small" onclick="return confirm('<?php echo esc_js( __( 'Remove this stored lead?', 'checkflow' ) ); ?>');"><?php esc_html_e( 'Remove', 'checkflow' ); ?></button>
											</form>
										</div>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<div class="checkflow-card">
				<h2><span class="dashicons dashicons-update" aria-hidden="true"></span> <?php esc_html_e( 'Offer charges waiting for the payment gateway', 'checkflow' ); ?></h2>
				<p class="description"><?php esc_html_e( 'A charge Stripe, WooPayments, PayPal, Square or Mollie left in processing, or one whose request timed out, is settled by a sweep every fifteen minutes that reads the payment back from the gateway. If WP-Cron is disabled on this store, that sweep never runs: use this button after a checkout, and again a minute later until nothing is waiting.', 'checkflow' ); ?></p>
				<p>
					<?php
					if ( $pending_charges ) {
						/* translators: %d: number of offer charges waiting to be settled. */
						printf( esc_html( _n( '%d offer charge is waiting to be settled.', '%d offer charges are waiting to be settled.', $pending_charges, 'checkflow' ) ), (int) $pending_charges );
					} else {
						esc_html_e( 'No offer charge is waiting to be settled.', 'checkflow' );
					}
					?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="checkflow_settle_charges">
					<?php wp_nonce_field( 'checkflow_settle_charges' ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Settle pending charges now', 'checkflow' ); ?></button>
				</form>
			</div>

			<div class="checkflow-card">
				<h2><span class="dashicons dashicons-editor-code" aria-hidden="true"></span> <?php esc_html_e( 'Field mappings', 'checkflow' ); ?></h2>
				<?php if ( ! $maps ) : ?>
					<p><?php esc_html_e( 'No step maps a builder field onto a checkout field yet.', 'checkflow' ); ?></p>
				<?php else : ?>
					<table class="widefat striped checkflow-table">
						<thead><tr><th><?php esc_html_e( 'Funnel', 'checkflow' ); ?></th><th><?php esc_html_e( 'Step', 'checkflow' ); ?></th><th><?php esc_html_e( 'Source selector', 'checkflow' ); ?></th><th><?php esc_html_e( 'Checkout field', 'checkflow' ); ?></th><th></th></tr></thead>
						<tbody>
							<?php foreach ( $maps as $map ) : ?>
								<tr>
									<td><?php echo esc_html( $map['funnel'] ); ?></td>
									<td><?php echo esc_html( $map['step'] ); ?></td>
									<td class="checkflow-mono"><?php echo esc_html( $map['source'] ); ?></td>
									<td class="checkflow-mono"><?php echo esc_html( $map['target'] ); ?></td>
									<td><a class="button button-small" target="_blank" rel="noopener" href="<?php echo esc_url( $map['url'] ); ?>"><?php esc_html_e( 'Open with debug overlay', 'checkflow' ); ?></a></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<p class="description"><?php esc_html_e( 'The debug overlay lists every mapping, whether the source exists, its current value and the last time it was copied. Append ?cf_debug=1 to any funnel step while signed in as an administrator.', 'checkflow' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Redirect back to a screen with a message.
	 *
	 * @param string $message   Message key.
	 * @param string $detail    Message text.
	 * @param int    $funnel_id Funnel id to open in the editor.
	 * @return void
	 */
	protected static function redirect( $message, $detail = '', $funnel_id = 0 ) {
		$args = array(
			'page'          => 'checkflow',
			'checkflow_msg' => $message,
		);
		if ( $detail ) {
			$args['checkflow_detail'] = rawurlencode( $detail );
		}
		if ( $funnel_id ) {
			$args['view'] = 'edit';
			$args['id']   = $funnel_id;
		}
		wp_safe_redirect( checkflow_admin_url( $args ) );
		exit;
	}

	/**
	 * Render admin notices.
	 *
	 * @return void
	 */
	protected static function notice() {
		if ( empty( $_GET['checkflow_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$msg    = sanitize_key( wp_unslash( $_GET['checkflow_msg'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$detail = isset( $_GET['checkflow_detail'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['checkflow_detail'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Notice text, sanitized with sanitize_text_field().
		$class  = 'error' === $msg ? 'notice-error' : ( 'confirm_old' === $msg ? 'notice-warning' : 'notice-success' );
		$text   = array(
			'saved'     => __( 'Saved.', 'checkflow' ),
			'deleted'   => __( 'Deleted.', 'checkflow' ),
			'error'     => __( 'Something needs attention.', 'checkflow' ),
			'repaired'  => __( 'Revenue repaired.', 'checkflow' ),
			'ignored'   => __( 'Test rows ignored.', 'checkflow' ),
			'cleared'   => __( 'Excluded test rows removed.', 'checkflow' ),
			'excluded_old' => __( 'Old rows excluded.', 'checkflow' ),
			'confirm_old' => __( 'Confirm old-row delete.', 'checkflow' ),
			'purged_old' => __( 'Old rows deleted.', 'checkflow' ),
			'cleared_old' => __( 'Old rows included again.', 'checkflow' ),
			'imported'  => __( 'Imported. Review it, then activate when ready.', 'checkflow' ),
			'removed'   => __( 'Stored failure removed.', 'checkflow' ),
			'resent'    => __( 'Lead email resent.', 'checkflow' ),
			'settled'   => __( 'Pending charges checked.', 'checkflow' ),
		);
		$label = isset( $text[ $msg ] ) ? $text[ $msg ] : $msg;
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p><strong>' . esc_html( $label ) . '</strong> ' . esc_html( $detail ) . '</p></div>';
	}
}
