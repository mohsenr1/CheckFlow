<?php
/**
 * Routes funnel requests and serves overridden WooCommerce pages in place.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * URL routing for funnels.
 */
class Checkflow_Router {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'init', array( __CLASS__, 'rewrites' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush_rewrites' ), 99 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render_template_preview' ), 0 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect_funnel_steps' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect_variant_page' ), 3 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ), 20 );
		add_filter( 'redirect_canonical', array( __CLASS__, 'canonical' ) );
		add_action( 'init', array( __CLASS__, 'remember_preview' ), 0 );
		add_action( 'init', array( __CLASS__, 'preview_headers' ), 0 );
		add_action( 'template_redirect', array( __CLASS__, 'preview_headers' ), 0 );
		add_filter( 'wp_robots', array( __CLASS__, 'preview_robots' ) );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'block_preview_order' ), 1 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'block_preview_pay' ), 1, 1 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'block_preview_rest' ), 10, 3 );
		add_filter( 'woocommerce_order_button_html', array( __CLASS__, 'preview_order_button' ) );
	}

	/**
	 * Pretty URLs: /checkflow/{funnel}/{step}/.
	 *
	 * @return void
	 */
	public static function rewrites() {
		add_rewrite_rule( '^checkflow/([^/]+)/?$', 'index.php?cf_funnel=$matches[1]', 'top' );
		add_rewrite_rule( '^checkflow/([^/]+)/([^/]+)/?$', 'index.php?cf_funnel=$matches[1]&cf_step=$matches[2]', 'top' );
	}

	/**
	 * Flush the rewrite rules once on the first request after this plugin
	 * version boots, so the funnel URL rules exist on an upgrade and after
	 * activation (activation flushes before the plugin's rules are added).
	 *
	 * @return bool True when the rules were flushed.
	 */
	public static function maybe_flush_rewrites() {
		if ( get_option( 'checkflow_rewrites_version' ) === CHECKFLOW_VERSION ) {
			return false;
		}
		flush_rewrite_rules( false );
		update_option( 'checkflow_rewrites_version', CHECKFLOW_VERSION );
		return true;
	}

	/**
	 * Public query vars.
	 *
	 * @param array $vars Vars.
	 * @return array
	 */
	public static function query_vars( $vars ) {
		$vars[] = 'cf_funnel';
		$vars[] = 'cf_step';
		return $vars;
	}

	/**
	 * Forward a funnel's cart or checkout step URL to the native page it
	 * replaces, so each overridden page has one address.
	 *
	 * @return void
	 */
	public static function maybe_redirect_funnel_steps() {
		if ( self::is_bypassed_request() || self::is_post() ) {
			return;
		}
		if ( Checkflow_Resolver::is_native_override() || checkflow_is_preview_request() || isset( $_GET['cf_variant'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$step   = Checkflow_Resolver::step();
		$funnel = Checkflow_Resolver::funnel();
		if ( ! $step || ! in_array( $step->type, array( 'cart', 'checkout' ), true ) || ! $step->is_virtual() || ! $funnel || ! $funnel->overrides( $step->type ) ) {
			return;
		}
		$native = checkflow_native_page_url( $step->type );
		if ( $native ) {
			wp_safe_redirect( $native, 301 );
			exit;
		}
	}

	/**
	 * Send the visitor to the page that designs the assigned variant.
	 *
	 * A variant can pick its own builder page. The step page stays the
	 * fallback, and a step with no page falls back to the Checkflow shell.
	 * The redirect is temporary so a new assignment or an edited variant page
	 * takes effect on the next request.
	 *
	 * @return void
	 */
	public static function maybe_redirect_variant_page() {
		if ( self::is_bypassed_request() || self::is_post() || Checkflow_Resolver::is_native_override() || is_preview() ) {
			return;
		}
		$funnel = Checkflow_Resolver::funnel();
		$step   = Checkflow_Resolver::step();
		if ( ! $funnel || ! $step ) {
			return;
		}
		$variant = Checkflow_Variants::for_step( $step );
		$page_id = $step->page_id_for( $variant );
		$current = is_singular() ? (int) get_queried_object_id() : 0;

		if ( $page_id > 0 ) {
			if ( $current === $page_id ) {
				return;
			}
			$target = get_permalink( $page_id );
		} else {
			if ( ! is_singular() ) {
				return;
			}
			$target = $step->url();
		}
		if ( ! $target ) {
			return;
		}

		$args = array();
		foreach ( $_GET as $key => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$key = sanitize_key( (string) $key );
			if ( '' === $key || in_array( $key, array( 'page_id', 'pagename', 'cf_funnel', 'cf_step' ), true ) ) {
				continue;
			}
			$args[ $key ] = sanitize_text_field( wp_unslash( (string) $value ) );
		}
		$args['cf_funnel'] = $funnel->slug;
		$args['cf_step']   = $step->key;

		wp_safe_redirect( add_query_arg( $args, $target ), 302 );
		exit;
	}

	/**
	 * Whether a template preview link is signed for a manager.
	 *
	 * @param string $id    Template id.
	 * @param string $nonce Preview nonce.
	 * @return bool
	 */
	public static function template_preview_allowed( $id, $nonce ) {
		$id    = sanitize_key( (string) $id );
		$nonce = sanitize_text_field( (string) $nonce );
		return '' !== $id && current_user_can( 'manage_woocommerce' ) && (bool) wp_verify_nonce( $nonce, 'checkflow_template_preview_' . $id );
	}

	/**
	 * Render a template preview for a signed-in manager.
	 *
	 * The preview uses in-memory funnel and step models, so it never creates
	 * a funnel or writes to the database. Only GET and HEAD render the page;
	 * any other method is refused before a form or funnel handler can run.
	 *
	 * @return void
	 */
	public static function maybe_render_template_preview() {
		if ( self::is_bypassed_request() ) {
			return;
		}
		$id    = self::template_preview_id();
		$nonce = isset( $_GET['cf_tpl_nonce'] ) && is_scalar( $_GET['cf_tpl_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['cf_tpl_nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! self::template_preview_allowed( $id, $nonce ) ) {
			return;
		}
		self::refuse_template_preview_write();
		$funnel = Checkflow_Portability::preview_funnel( $id );
		if ( ! $funnel ) {
			status_header( 404 );
			wp_die( esc_html__( 'Unknown template.', 'checkflow' ) );
		}
		$step_key = isset( $_GET['template_step'] ) && is_scalar( $_GET['template_step'] ) ? sanitize_key( wp_unslash( $_GET['template_step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$step     = $step_key ? $funnel->step( $step_key ) : null;
		if ( ! $step ) {
			$step = $funnel->entry_step();
		}
		if ( ! $step ) {
			status_header( 404 );
			wp_die( esc_html__( 'That template has no steps.', 'checkflow' ) );
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core caching convention constant.
		}
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
		}
		$requested_layout = isset( $_GET['template_layout'] ) && is_scalar( $_GET['template_layout'] ) ? sanitize_key( wp_unslash( $_GET['template_layout'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$layout           = Checkflow_Portability::page_layout( '' !== $requested_layout ? $requested_layout : $funnel->setting( 'page_layout', 'full' ) );
		$preview_action   = Checkflow_Portability::preview_url( $id, $step->key, $layout );
		Checkflow_Resolver::set_preview( $funnel, $step, $preview_action );
		$links            = array();
		foreach ( $funnel->steps as $item ) {
			$links[] = array(
				'label'   => '' !== $item->title ? $item->title : $item->key,
				'url'     => Checkflow_Portability::preview_url( $id, $item->key, $layout ),
				'current' => $item->key === $step->key,
			);
		}
		$layout_links = array();
		foreach ( Checkflow_Portability::page_layouts() as $layout_key => $layout_label ) {
			$layout_links[] = array(
				'label'   => $layout_label,
				'url'     => Checkflow_Portability::preview_url( $id, $step->key, $layout_key ),
				'current' => $layout_key === $layout,
			);
		}
		add_action(
			'wp_enqueue_scripts',
			function () {
				foreach ( array( 'wc-checkout', 'wc-cart', 'wc-cart-fragments', 'wc-add-to-cart', 'jquery-blockui' ) as $handle ) {
					wp_dequeue_script( $handle );
				}
				$preview_totals = Checkflow_Preview_Data::totals( Checkflow_Preview_Data::cart_contents() );
				$symbol         = function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( (string) get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '';
				$format         = function_exists( 'get_woocommerce_price_format' ) ? (string) get_woocommerce_price_format() : '%1$s%2$s';
				$format         = str_replace( '%1$s', '<span class="woocommerce-Price-currencySymbol">' . esc_html( $symbol ) . '</span>', $format );
				$preview_script = '(function () {' . "\n\tvar config = " . wp_json_encode(
					array(
						'priceFormat'       => $format,
						'decimals'          => function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2,
						'decimalSeparator'  => function_exists( 'wc_get_price_decimal_separator' ) ? (string) wc_get_price_decimal_separator() : '.',
						'thousandSeparator' => function_exists( 'wc_get_price_thousand_separator' ) ? (string) wc_get_price_thousand_separator() : ',',
						'baseTotal'         => (float) $preview_totals['total'],
					)
				) . ';' . <<<'JS'
	if ( ! document.querySelector( '.checkflow-library-preview' ) ) {
		return;
	}
	var total = document.querySelector( '.checkflow .woocommerce-checkout-review-order-table .order-total .woocommerce-Price-amount' );
	if ( ! total ) {
		return;
	}
	var format = String( config.priceFormat || '%2$s' );
	var decimals = Math.max( 0, parseInt( config.decimals, 10 ) || 0 );
	var decimalSeparator = String( config.decimalSeparator === undefined ? '.' : config.decimalSeparator );
	var thousandSeparator = String( config.thousandSeparator === undefined ? ',' : config.thousandSeparator );

	function updateTotal() {
		var added = 0;
		var inputs = document.querySelectorAll( '.checkflow .checkflow-bump input[data-checkflow-bump]' );
		Array.prototype.forEach.call( inputs, function ( input ) {
			if ( input.checked ) {
				added += parseFloat( input.getAttribute( 'data-checkflow-bump-total' ) ) || 0;
			}
		} );
		var fixed = ( Number( config.baseTotal || 0 ) + added ).toFixed( decimals );
		var parts = fixed.split( '.' );
		parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, thousandSeparator );
		var number = decimals > 0 && parts[ 1 ] ? parts[ 0 ] + decimalSeparator + parts[ 1 ] : parts[ 0 ];
		total.innerHTML = '<bdi>' + format.replace( '%2$s', number ) + '</bdi>';
	}

	document.addEventListener( 'change', function ( event ) {
		var input = event.target;
		if ( input && input.matches && input.matches( '.checkflow .checkflow-bump input[data-checkflow-bump]' ) ) {
			updateTotal();
		}
	} );

	updateTotal();
})();
JS;
				$preview_script .= "\ndocument.addEventListener('submit',function(event){if(event.target.closest('.checkflow')){event.preventDefault();}});document.addEventListener('click',function(event){var link=event.target.closest('.checkflow a');if(!link||link.href.indexOf('checkflow_template_preview=')!==-1){return;}event.preventDefault();if(link.classList.contains('checkout-button')){var next=document.querySelector('.checkflow .checkflow-preview-next a');if(next){window.location.href=next.href;}}});";
				wp_add_inline_script( 'checkflow', $preview_script );
			},
			110
		);
		$args = array(
			'html'             => Checkflow_Steps::render( $funnel, $step ),
			'funnel'           => $funnel,
			'step'             => $step,
			'template_preview' => array(
				'library_url'  => checkflow_admin_url( array( 'page' => 'checkflow-templates' ) ) . '#template-' . $id,
				'label'        => $funnel->name,
				'links'        => $links,
				'layout'       => $layout,
				'layout_links' => $layout_links,
			),
		);
		include CHECKFLOW_DIR . 'templates/standalone.php';
		exit;
	}

	/**
	 * Render virtual steps and overridden WooCommerce pages in place.
	 *
	 * @return void
	 */
	public static function maybe_render() {
		if ( ! self::should_render() ) {
			return;
		}
		Checkflow_Steps::render_standalone();
	}

	/**
	 * Whether the request is a funnel step or an overridden WooCommerce page
	 * that Checkflow must render in place.
	 *
	 * @return bool
	 */
	public static function should_render() {
		if ( self::is_bypassed_request() ) {
			return false;
		}
		$step = Checkflow_Resolver::step();
		if ( ! $step ) {
			return false;
		}
		$native = Checkflow_Resolver::is_native_override();
		if ( ! $native && is_singular() && $step->uses_page( get_queried_object_id() ) ) {
			// A builder page that designs the step or a variant renders the
			// step through [checkflow_step], even when the step has no page.
			return false;
		}
		if ( ! $step->is_virtual() && ! $native ) {
			return false;
		}
		// A step button posting forward is the funnel sending a shopper on, so
		// the checkout step renders here. Every other POST to the native
		// checkout is WooCommerce processing the order (or re-rendering
		// validation errors) and must stay on its page. Native cart POSTs
		// (quantity update, coupon) stay in the funnel cart step.
		if ( $native && 'checkout' === $step->type && ! self::is_step_handoff() ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether this request is not a shopper page view: admin, AJAX, cron or
	 * REST requests must never be redirected or rendered by the router.
	 *
	 * @return bool
	 */
	protected static function is_bypassed_request() {
		return self::is_bypassed_flags(
			is_admin(),
			wp_doing_ajax(),
			wp_doing_cron(),
			defined( 'REST_REQUEST' ) && REST_REQUEST
		);
	}

	/**
	 * Whether a request context is not a shopper page view.
	 *
	 * @param bool $admin Admin request.
	 * @param bool $ajax  AJAX request.
	 * @param bool $cron  Cron request.
	 * @param bool $rest  REST request.
	 * @return bool
	 */
	protected static function is_bypassed_flags( $admin, $ajax, $cron, $rest ) {
		return (bool) ( $admin || $ajax || $cron || $rest );
	}

	/**
	 * Whether the request is a POST.
	 *
	 * @return bool
	 */
	protected static function is_post() {
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
	}

	/**
	 * Template id from the preview query var, or an empty string.
	 *
	 * @return string
	 */
	protected static function template_preview_id() {
		if ( ! isset( $_GET['checkflow_template_preview'] ) || ! is_scalar( $_GET['checkflow_template_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return '';
		}
		return sanitize_key( (string) wp_unslash( $_GET['checkflow_template_preview'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Refuse a write request to a template preview. GET and HEAD return.
	 *
	 * @return void
	 */
	protected static function refuse_template_preview_write() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		if ( ! headers_sent() ) {
			header( 'Allow: GET, HEAD', true );
		}
		wp_die(
			esc_html__( 'Template preview forms do not submit. Open the preview from the Templates screen to try it again.', 'checkflow' ),
			'',
			array( 'response' => 405 )
		);
	}

	/**
	 * Refuse a template preview write request before init, wp_loaded or wp
	 * handlers can process its POST data.
	 *
	 * The current user is not ready on plugins_loaded, so this guard does not
	 * check the preview nonce. A request that carries a template preview id and
	 * uses a method other than GET or HEAD is never a valid preview request,
	 * signed or not. Signed GET previews still validate the nonce in
	 * maybe_render_template_preview().
	 *
	 * @return void
	 */
	public static function guard_template_preview_post() {
		if ( self::is_bypassed_request() || '' === self::template_preview_id() ) {
			return;
		}
		self::refuse_template_preview_write();
	}

	/**
	 * Whether this request is a step button sending a shopper to the next
	 * step. The button posts its data forward with cf_from; WooCommerce's
	 * own checkout submissions carry no such marker.
	 *
	 * @return bool
	 */
	protected static function is_step_handoff() {
		if ( ! self::is_post() ) {
			return true;
		}
		if ( isset( $_POST['wc-ajax'] ) || isset( $_POST['woocommerce-process-checkout-nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return false;
		}
		$from   = isset( $_POST['cf_from'] ) ? sanitize_key( wp_unslash( $_POST['cf_from'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$funnel = Checkflow_Resolver::funnel();
		return '' !== $from && $funnel && (bool) $funnel->step( $from );
	}

	/**
	 * Remember a signed preview link in a session cookie so the preview bar
	 * and the order guard follow the funnel journey until the browser session
	 * ends, and forget it on ?cf_preview=0.
	 *
	 * @return void
	 */
	public static function remember_preview() {
		if ( ! isset( $_GET['cf_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( checkflow_is_previewing() ) {
			checkflow_set_cookie( 'checkflow_preview', '1', null );
			return;
		}
		checkflow_set_cookie( 'checkflow_preview', '', -1 );
	}

	/**
	 * Keep preview responses out of page caches and search engine indexes.
	 *
	 * A preview can show a draft funnel or a draft builder page. Page caches
	 * must never store it and search engines must never index it, including
	 * when a preview URL is opened by someone who cannot preview. The guard
	 * runs on init so cache plugins see DONOTCACHEPAGE before they decide to
	 * store the response, and again on template_redirect once the query knows
	 * whether this is a WordPress preview.
	 *
	 * @return void
	 */
	public static function preview_headers() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		if ( ! checkflow_is_preview_response() ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core caching convention constant.
		}
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		header( 'Pragma: no-cache', true );
		header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
	}

	/**
	 * Add no-index directives to the robots meta tag on a preview response.
	 *
	 * @param array $robots Robots directives.
	 * @return array
	 */
	public static function preview_robots( $robots ) {
		if ( is_admin() || ! checkflow_is_preview_response() ) {
			return $robots;
		}
		$robots['noindex']   = true;
		$robots['nofollow']  = true;
		$robots['noarchive'] = true;
		unset( $robots['max-image-preview'] );
		return $robots;
	}

	/**
	 * The preview notice every order guard shows.
	 *
	 * @return string
	 */
	protected static function preview_message() {
		return sprintf(
			/* translators: %s preview off link. */
			__( 'Preview mode is on, so nothing was ordered or paid. <a href="%s">Turn preview off</a> to check out for real.', 'checkflow' ),
			esc_url( checkflow_preview_off_url() )
		);
	}

	/**
	 * Tell a previewing manager why their order was not placed.
	 *
	 * @return void
	 */
	protected static function preview_notice() {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( self::preview_message(), 'error' );
		}
	}

	/**
	 * Replace the Place order button while previewing, so the checkout step
	 * shows its preview state before a click instead of an error after one.
	 * The button cannot submit; the server guard still refuses an order.
	 *
	 * @param string $html Button HTML.
	 * @return string
	 */
	public static function preview_order_button( $html ) {
		if ( ! checkflow_is_preview_request() && ! Checkflow_Resolver::is_template_preview() ) {
			return $html;
		}
		return '<button type="button" class="button alt checkflow-preview-place" disabled aria-disabled="true">' . esc_html__( 'Preview: no order is placed', 'checkflow' ) . '</button>';
	}

	/**
	 * No order can be placed through the classic checkout while previewing,
	 * as the preview bar promises. Only managers can preview, so this
	 * never blocks a real shopper.
	 *
	 * @return void
	 */
	public static function block_preview_order() {
		if ( ! checkflow_is_previewing() ) {
			return;
		}
		self::preview_notice();
	}

	/**
	 * No existing order can be paid through the order-pay page while
	 * previewing: the page posts before the gateway takes a payment, so
	 * send the manager back to it with the reason.
	 *
	 * @param WC_Order $order Order being paid.
	 * @return void
	 */
	public static function block_preview_pay( $order ) {
		if ( ! checkflow_is_previewing() || ! $order instanceof WC_Order ) {
			return;
		}
		self::preview_notice();
		wp_safe_redirect( $order->get_checkout_payment_url() );
		exit;
	}

	/**
	 * No order can be placed or paid through the checkout block/Store API
	 * while previewing: blocking the POST routes before their callbacks
	 * run keeps the block from creating a draft order or calling a
	 * gateway, including express payment buttons.
	 *
	 * @param mixed           $result  Value that short-circuits the request.
	 * @param WP_REST_Server  $server  REST server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function block_preview_rest( $result, $server, $request ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request ) {
			return $result;
		}
		if ( 'POST' !== $request->get_method() || ! checkflow_is_previewing() ) {
			return $result;
		}
		if ( ! preg_match( '#^/wc/store/v\d+/checkout(/|$)#', (string) $request->get_route() ) ) {
			return $result;
		}
		return new WP_Error(
			'checkflow_preview_order',
			wp_strip_all_tags( self::preview_message() ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Avoid canonical redirects stripping funnel query vars.
	 *
	 * @param string $redirect Redirect URL.
	 * @return string|false
	 */
	public static function canonical( $redirect ) {
		$funnel = get_query_var( 'cf_funnel' );
		$step   = get_query_var( 'cf_step' );
		if ( ( is_scalar( $funnel ) && '' !== (string) $funnel ) || ( is_scalar( $step ) && '' !== (string) $step ) ) {
			return false;
		}
		return $redirect;
	}
}
