<?php
/**
 * Renders funnel steps.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the markup for a funnel step.
 */
class Checkflow_Steps {

	/** @var array<int,bool> */
	protected static $viewed = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'wp', array( __CLASS__, 'track_view' ), 20 );
		add_action( 'template_redirect', array( __CLASS__, 'cache_headers' ), 2 );
	}

	/**
	 * Send cache headers for a funnel response.
	 *
	 * Funnel pages are personalised: the visitor cookie picks the A/B variant,
	 * the gate and the restored cart. `Vary: Cookie` tells shared caches that
	 * the cookie is part of the cache key, and nocache_headers() stops browser
	 * and proxy caches serving a step to the wrong shopper.
	 *
	 * @return void
	 */
	public static function cache_headers() {
		if ( headers_sent() || ! Checkflow_Resolver::step() ) {
			return;
		}
		if ( ! apply_filters( 'checkflow_send_cache_headers', true ) ) {
			return;
		}
		nocache_headers();
		header( 'Vary: Cookie', false );
	}

	/**
	 * Render a step.
	 *
	 * @param Checkflow_Funnel $funnel Funnel.
	 * @param Checkflow_Step   $step   Step.
	 * @return string
	 */
	public static function render( $funnel, $step ) {
		$variant  = Checkflow_Variants::for_step( $step );
		$settings = $step->settings_for( $variant );
		$order    = self::order_for_step( $step );

		// Step copy is authored in the funnel editor, so the translated body
		// (when WPML has one) replaces it before shortcodes run. A variant that
		// keeps the inherited copy shares the step's string rather than needing
		// its own translation.
		$body         = isset( $settings['body'] ) ? (string) $settings['body'] : '';
		$body_variant = $variant && ! empty( $variant->settings['body'] ) ? (int) $variant->id : 0;
		if ( '' !== $body ) {
			$body = checkflow_step_string( $step, $body, 'body', $body_variant );
		}

		$cart_backup = null;
		if ( Checkflow_Resolver::is_template_preview() && in_array( $step->type, array( 'cart', 'checkout', 'thankyou', 'offer' ), true ) ) {
			$cart_backup = Checkflow_Preview_Data::seed_cart();
		}
		try {
			$content = '';
			if ( Checkflow_Auth::step_blocked( $funnel, $step ) ) {
				$content = self::auth_screen( $funnel, $step, __( 'Sign in to continue to checkout.', 'checkflow' ) );
			} elseif ( 'login' === $step->type ) {
				$content = self::auth_screen( $funnel, $step, $body );
			} else {
				if ( '' !== $body ) {
					$content .= '<div class="checkflow-step__body">' . self::render_content( $body ) . '</div>';
				}
				// hide_default only hides WooCommerce components; a landing step's
				// own form or button is its content, not a default component.
				$commerce = Checkflow_Step_Types::uses_commerce( $step->type );
				if ( empty( $settings['hide_default'] ) || ! $commerce ) {
					$content .= self::default_content( $step, $funnel, $settings, $order );
				}
			}

			$show_progress = (bool) $funnel->setting( 'progress', 1 ) && 'thankyou' !== $step->type && 'login' !== $step->type;

			return self::template(
				'shell.php',
				array(
					'funnel'   => $funnel,
					'step'     => $step,
					'variant'  => $variant,
					'settings' => $settings,
					'content'  => $content,
					'order'    => $order,
					'progress' => $show_progress,
				)
			);
		} finally {
			Checkflow_Preview_Data::restore_cart( $cart_backup );
		}
	}

	/**
	 * Whether the step shell should show the secure-checkout footer.
	 *
	 * A landing or custom step never processes a checkout, and a funnel
	 * without a checkout step never creates an order. Both keep the footer
	 * out so a free-guide form does not promise a secure checkout.
	 *
	 * @param Checkflow_Funnel $funnel Funnel.
	 * @param Checkflow_Step   $step   Step.
	 * @return bool
	 */
	public static function shows_secure_footer( $funnel, $step ) {
		if ( ! $funnel || ! $step ) {
			return false;
		}
		return Checkflow_Step_Types::uses_commerce( $step->type ) && (bool) $funnel->step_of_type( 'checkout' );
	}

	/**
	 * Default commerce component for a step type.
	 *
	 * @param Checkflow_Step   $step     Step.
	 * @param Checkflow_Funnel $funnel   Funnel.
	 * @param array            $settings Merged settings.
	 * @param WC_Order|null    $order    Order.
	 * @return string
	 */
	public static function default_content( $step, $funnel, $settings, $order = null ) {
		if ( ! function_exists( 'WC' ) ) {
			return '';
		}

		switch ( $step->type ) {
			case 'cart':
				return '<div class="checkflow-commerce checkflow-cart">' . do_shortcode( '[woocommerce_cart]' ) . '</div>' . ( Checkflow_Resolver::is_template_preview() ? self::preview_continue( $step, $funnel ) : '' );

			case 'checkout':
				if ( ! WC()->cart || WC()->cart->is_empty() ) {
					return '<div class="checkflow-notice checkflow-notice--info"><span class="dashicons dashicons-cart" aria-hidden="true"></span><p>' . esc_html__( 'Your cart is empty.', 'checkflow' ) . '</p><a class="checkflow-btn" href="' . esc_url( wc_get_page_permalink( 'shop' ) ) . '">' . esc_html__( 'Browse products', 'checkflow' ) . '</a></div>';
				}
				return '<div class="checkflow-commerce checkflow-checkout">' . do_shortcode( '[woocommerce_checkout]' ) . '</div>' . self::preview_continue( $step, $funnel );

			case 'thankyou':
				return self::thankyou_content( $step, $funnel, $settings, $order );

			case 'offer':
				return Checkflow_Offers::render( $step, $order );

			case 'login':
				return '';

			case 'landing':
			case 'custom':
				return self::custom_content( $step );
		}

		// A type an add-on registered renders its own content. Routing,
		// conditions, variants and analytics stay Checkflow's job.
		$renderer = Checkflow_Step_Types::renderer( $step->type );
		if ( $renderer ) {
			try {
				$rendered = call_user_func( $renderer, $step, $funnel, $settings, $order );
			} catch ( \Throwable $throwable ) {
				checkflow_log(
					sprintf( 'Step type render callback failed for %s: %s', sanitize_key( (string) $step->type ), $throwable->getMessage() ),
					'error'
				);
				return '';
			}
			return is_scalar( $rendered ) ? (string) $rendered : '';
		}

		return '';
	}

	/**
	 * Content of a step that has no WooCommerce component: the configured
	 * form, or a single button that carries data to the next step.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return string
	 */
	protected static function custom_content( $step ) {
		if ( Checkflow_Forms::fields( $step ) ) {
			return Checkflow_Forms::render( $step );
		}
		$button = Checkflow_Forms::button( $step );
		if ( $button ) {
			return '<div class="checkflow-actions">' . $button . '</div>';
		}
		return '';
	}

	/**
	 * Thank-you content: confirmation, order details and offers.
	 *
	 * @param Checkflow_Step   $step     Step.
	 * @param Checkflow_Funnel $funnel   Funnel.
	 * @param array             $settings Merged settings.
	 * @param WC_Order|null    $order    Order.
	 * @return string
	 */
	protected static function thankyou_content( $step, $funnel, $settings, $order ) {
		// The journey list and diagram always say where the thank-you step
		// goes next, so it keeps that route available instead of ending
		// without a way onward, including when no order could be found
		// (for example while previewing the saved journey). Content that
		// already places [checkflow_continue] owns the route, so the
		// default would put a second control beside it.
		$body     = isset( $settings['body'] ) ? (string) $settings['body'] : '';
		$next     = preg_match( '/\[\s*checkflow_continue\b/', $body ) ? '' : Checkflow_Forms::button( $step );
		$continue = '' === $next ? '' : '<div class="checkflow-actions">' . $next . '</div>';
		if ( ! $order && Checkflow_Resolver::is_template_preview() && $funnel && $funnel->step_of_type( 'checkout' ) ) {
			return self::preview_thankyou_content( $step, $funnel );
		}
		if ( ! $order ) {
			// A funnel without a checkout step never creates an order, so its
			// confirmation is a lead receipt rather than a missing order.
			if ( ! $funnel || ! $funnel->step_of_type( 'checkout' ) ) {
				return $continue;
			}
			return '<div class="checkflow-notice checkflow-notice--warning"><p>' . esc_html__( 'We could not find that order. If you just paid, check your email for the receipt.', 'checkflow' ) . '</p></div>' . $continue;
		}

		ob_start();
		echo '<div class="checkflow-thankyou">';
		// Run the same actions as WooCommerce's thank-you template, so
		// third-party plugin content shows on this step too.
		do_action( 'woocommerce_before_thankyou', $order->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce hook.
		echo '<div class="checkflow-thankyou__badge"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span></div>';
		echo '<h2 class="checkflow-thankyou__title">' . esc_html__( 'Thank you. Your order is confirmed.', 'checkflow' ) . '</h2>';
		echo '<p class="checkflow-thankyou__meta">' . sprintf( /* translators: %s order number */ esc_html__( 'Order #%s', 'checkflow' ), esc_html( $order->get_order_number() ) ) . '</p>';
		wc_print_notices();
		// WooCommerce prints the downloads heading and table headers whenever
		// show_downloads is on, even for an order with nothing to download.
		wc_get_template(
			'order/order-details.php',
			array(
				'order_id'       => $order->get_id(),
				'show_downloads' => (bool) $order->get_downloadable_items(),
			)
		);
		// WooCommerce hooks its own order details table on
		// `woocommerce_thankyou`, but this step already printed the order
		// details above (with downloads only when the order has some), so
		// remove that hook while the thank-you action runs and put it back.
		remove_action( 'woocommerce_thankyou', 'woocommerce_order_details_table', 10 );
		do_action( 'woocommerce_thankyou_' . $order->get_payment_method(), $order->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce hook.
		do_action( 'woocommerce_thankyou', $order->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce hook.
		add_action( 'woocommerce_thankyou', 'woocommerce_order_details_table', 10 );
		echo Checkflow_Offers::render( $step, $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $continue; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
		return ob_get_clean();
	}

	/**
	 * Sample order details for a commerce template preview.
	 *
	 * @param Checkflow_Step   $step   Step.
	 * @param Checkflow_Funnel $funnel Funnel.
	 * @return string
	 */
	protected static function preview_thankyou_content( $step, $funnel ) {
		$items = Checkflow_Preview_Data::items();
		$total = 0.0;
		$html  = '<div class="checkflow-thankyou checkflow-thankyou--preview">';
		$html .= '<div class="checkflow-previewnote" role="status">' . esc_html__( 'Dummy data: this is a sample order for the template preview. No payment was taken and no order was created.', 'checkflow' ) . '</div>';
		$html .= '<div class="checkflow-thankyou__badge"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span></div>';
		$html .= '<h2 class="checkflow-thankyou__title">' . esc_html__( 'Thank you. Your order is confirmed.', 'checkflow' ) . '</h2>';
		$html .= '<p class="checkflow-thankyou__meta">' . esc_html__( 'Sample order #PREVIEW-1001', 'checkflow' ) . '</p>';
		$html .= '<section class="woocommerce-order-details"><h2 class="woocommerce-order-details__title">' . esc_html__( 'Order details', 'checkflow' ) . '</h2>';
		$html .= '<table class="woocommerce-table woocommerce-table--order-details shop_table order_details"><thead><tr><th class="woocommerce-table__product-name product-name">' . esc_html__( 'Product', 'checkflow' ) . '</th><th class="woocommerce-table__product-table product-total">' . esc_html__( 'Total', 'checkflow' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $item ) {
			$line   = (float) $item['price'] * max( 1, (int) $item['quantity'] );
			$total += $line;
			$html  .= '<tr class="woocommerce-table__line-item order_item"><td class="woocommerce-table__product-name product-name">' . esc_html( $item['name'] ) . ' <strong class="product-quantity">' . esc_html( sprintf(
				/* translators: %d item quantity. */
				__( 'Quantity: %d', 'checkflow' ),
				max( 1, (int) $item['quantity'] )
			) ) . '</strong><br><span class="checkflow-preview-dummy">' . esc_html( $item['description'] ) . '</span></td><td class="woocommerce-table__product-total product-total">' . wp_kses_post( checkflow_price( $line ) ) . '</td></tr>';
		}
		$html .= '</tbody><tfoot><tr><th scope="row">' . esc_html__( 'Total', 'checkflow' ) . '</th><td>' . wp_kses_post( checkflow_price( $total ) ) . '</td></tr></tfoot></table></section>';
		$html .= Checkflow_Offers::render( $step, null );
		$html .= self::preview_continue( $step, $funnel );
		$html .= '</div>';
		return $html;
	}

	/**
	 * In preview no order can be placed, so the checkout step offers its
	 * configured next step as a plain link. The journey list and diagram
	 * promise that route, and the saved-journey walk has to be able to
	 * follow it without submitting an order.
	 *
	 * @param Checkflow_Step   $step   Step.
	 * @param Checkflow_Funnel $funnel Funnel.
	 * @return string
	 */
	protected static function preview_continue( $step, $funnel ) {
		$template_preview = Checkflow_Resolver::is_template_preview();
		if ( ! checkflow_is_preview_request() && ! $template_preview ) {
			return '';
		}
		$next = $funnel->next_step( $step );
		if ( ! $next ) {
			return '';
		}
		$label = sprintf(
			/* translators: %s next step title. */
			esc_html__( 'Continue to %s', 'checkflow' ),
			esc_html( checkflow_step_string( $next, $next->title ) )
		);
		$message = $template_preview
			? __( 'Template preview uses dummy data and places no order. Continue to the next preview step instead.', 'checkflow' )
			: __( 'Preview mode places no order. Continue to the next step of the saved journey instead.', 'checkflow' );
		$url = $template_preview ? Checkflow_Resolver::template_preview_step_url( $next->key ) : $next->url();
		return '<div class="checkflow-preview-next"><p>' . esc_html( $message ) . '</p><a class="checkflow-btn" href="' . esc_url( $url ) . '">' . $label . '</a></div>';
	}

	/**
	 * Login / verification screen.
	 *
	 * @param Checkflow_Funnel $funnel  Funnel.
	 * @param Checkflow_Step   $step    Step.
	 * @param string           $message Message.
	 * @return string
	 */
	public static function auth_screen( $funnel, $step, $message = '' ) {
		$redirect = $step->url();
		if ( 'login' === $step->type ) {
			$next = $funnel->next_step( $step );
			$redirect = $next ? $next->url() : $funnel->url();
		}
		return self::template(
			'parts/login.php',
			array(
				'funnel'    => $funnel,
				'step'      => $step,
				'providers' => Checkflow_Auth::enabled_providers( $funnel ),
				'redirect'  => $redirect,
				'message'   => $message,
				'mode'      => Checkflow_Auth::mode( $funnel ),
			)
		);
	}

	/**
	 * Progress indicator.
	 *
	 * @param Checkflow_Funnel $funnel Funnel.
	 * @param Checkflow_Step   $step   Current step.
	 * @return string
	 */
	public static function progress( $funnel, $step ) {
		if ( ! $funnel || ! $step ) {
			return '';
		}
		return self::template(
			'parts/progress.php',
			array(
				'funnel' => $funnel,
				'step'   => $step,
			)
		);
	}

	/**
	 * Record a view for the current step (once per request).
	 *
	 * @return void
	 */
	public static function track_view() {
		// Preview, administrator and bot traffic must not shape A/B
		// reporting or auto-stop decisions.
		if ( checkflow_is_internal_traffic() ) {
			return;
		}
		$step = Checkflow_Resolver::step();
		if ( ! $step ) {
			return;
		}
		$funnel  = Checkflow_Resolver::funnel();
		if ( ! $funnel && ! empty( $step->funnel ) ) {
			$funnel = $step->funnel;
		}
		$variant = Checkflow_Variants::for_step( $step );
		Checkflow_Events::record(
			'view',
			array(
				'funnel_id'  => $funnel ? (int) $funnel->id : (int) $step->funnel_id,
				'step_id'    => (int) $step->id,
				'variant_id' => $variant ? (int) $variant->id : 0,
			)
		);
	}

	/**
	 * Resolve the order shown on a thank-you step.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return WC_Order|null
	 */
	public static function order_for_step( $step ) {
		if ( 'thankyou' !== $step->type || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order_id = isset( $_GET['cf_order'] ) ? absint( $_GET['cf_order'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $order_id ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return null;
		}
		$valid = $key && hash_equals( $order->get_order_key(), $key );
		if ( ! $valid && ! current_user_can( 'manage_woocommerce' ) && (int) $order->get_customer_id() !== get_current_user_id() ) {
			return null;
		}
		return $order;
	}

	/**
	 * Render shortcodes/blocks inside step content.
	 *
	 * @param string $content Raw content.
	 * @return string
	 */
	public static function render_content( $content ) {
		$content = do_blocks( (string) $content );
		return do_shortcode( $content );
	}

	/**
	 * Load a template file with args.
	 *
	 * @param string $name Relative template path.
	 * @param array  $args Args available as $args in the template.
	 * @return string
	 */
	public static function template( $name, $args = array() ) {
		$file = CHECKFLOW_DIR . 'templates/' . ltrim( $name, '/' );
		if ( ! file_exists( $file ) ) {
			return '';
		}
		ob_start();
		include $file;
		return ob_get_clean();
	}

	/**
	 * Render the standalone page for virtual steps.
	 *
	 * @return void
	 */
	public static function render_standalone() {
		$funnel = Checkflow_Resolver::funnel();
		$step   = Checkflow_Resolver::step();
		if ( ! $funnel || ! $step || ! $step->is_virtual() ) {
			return;
		}
		global $wp_query;
		$wp_query->is_404 = false;
		status_header( 200 );
		self::cache_headers();

		$args = array(
			'html'   => self::render( $funnel, $step ),
			'funnel' => $funnel,
			'step'   => $step,
		);
		include CHECKFLOW_DIR . 'templates/standalone.php';
		exit;
	}
}
