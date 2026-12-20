<?php
/**
 * Post-purchase and pre-purchase offers.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders offers and applies accept/decline actions.
 */
class Checkflow_Offers {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'template_redirect', array( __CLASS__, 'handle_request' ), 5 );
	}

	/**
	 * Offers configured for a step.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array
	 */
	public static function for_step( $step ) {
		$variant  = Checkflow_Variants::for_step( $step );
		$settings = $step->settings_for( $variant );
		$offers   = array();

		if ( ! empty( $settings['offers'] ) && is_array( $settings['offers'] ) ) {
			$offers = $settings['offers'];
		}
		if ( 'offer' === $step->type && ! empty( $settings['product_id'] ) ) {
			$offers[] = array(
				'product_id'  => $settings['product_id'],
				'title'       => isset( $settings['offer_title'] ) ? $settings['offer_title'] : '',
				'description' => isset( $settings['offer_description'] ) ? $settings['offer_description'] : '',
				'price'       => isset( $settings['offer_price'] ) ? $settings['offer_price'] : '',
				'quantity'    => 1,
				'accept_step' => isset( $settings['accept_step'] ) ? $settings['accept_step'] : '',
				'decline_step' => isset( $settings['decline_step'] ) ? $settings['decline_step'] : '',
			);
		}

		$context = Checkflow_Conditions::context();
		$active  = array();
		foreach ( $offers as $index => $offer ) {
			$product_id = isset( $offer['product_id'] ) ? (int) $offer['product_id'] : 0;
			$product    = $product_id ? wc_get_product( $product_id ) : null;
			if ( ! $product ) {
				continue;
			}
			if ( ! empty( $offer['rules'] ) && ! Checkflow_Conditions::evaluate( $offer['rules'], $context ) ) {
				continue;
			}
			$offer['id']      = isset( $offer['id'] ) && $offer['id'] ? sanitize_key( $offer['id'] ) : 'offer-' . ( $index + 1 );
			$offer['product'] = $product;
			$offer['title']   = '' !== (string) ( isset( $offer['title'] ) ? $offer['title'] : '' ) ? $offer['title'] : $product->get_name();
			$fixed            = '' !== (string) ( isset( $offer['price'] ) ? $offer['price'] : '' );
			if ( $fixed ) {
				$converted = checkflow_convert_amount( (float) $offer['price'], 'offer' );
				if ( null !== $converted ) {
					$offer['price'] = checkflow_round_price( $converted );
				} else {
					// Never charge a base-currency override in another currency.
					checkflow_log( 'Offer ' . $offer['id'] . ' has a fixed price but no currency conversion is available; using the catalogue price.', 'warning' );
					$offer['price'] = (float) $product->get_price();
				}
			} else {
				$offer['price'] = (float) $product->get_price();
			}
			$active[]         = $offer;
		}
		return $active;
	}

	/**
	 * Handle accept/decline requests.
	 *
	 * @return void
	 */
	public static function handle_request() {
		if ( ! isset( $_GET['cf_offer'], $_GET['cf_do'] ) ) {
			return;
		}
		$step = Checkflow_Resolver::step();
		if ( ! $step ) {
			return;
		}
		$offer_id = sanitize_key( wp_unslash( $_GET['cf_offer'] ) );
		$action   = sanitize_key( wp_unslash( $_GET['cf_do'] ) );
		if ( ! in_array( $action, array( 'accept', 'decline' ), true ) ) {
			return;
		}
		check_admin_referer( 'checkflow_offer_' . $offer_id );

		$offers = self::for_step( $step );
		$offer  = null;
		foreach ( $offers as $candidate ) {
			if ( $candidate['id'] === $offer_id ) {
				$offer = $candidate;
				break;
			}
		}
		if ( ! $offer ) {
			wp_die( esc_html__( 'This offer is no longer available.', 'checkflow' ), '', array( 'response' => 404 ) );
		}

		$order = null;
		if ( ! empty( $_GET['cf_order'] ) ) {
			$order = self::resolve_order( (int) $_GET['cf_order'], isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '' );
		}

		$funnel = $step->funnel;
		$notice = '';

		if ( 'accept' === $action ) {
			if ( $order ) {
				// add_option() is atomic on the unique option_name index, so
				// concurrent accepts cannot both pass the taken-offer check.
				$lock = self::acquire_lock( $order->get_id(), $offer['id'] );
				if ( ! $lock ) {
					wp_die(
						esc_html__( 'This offer is already being applied. Please reload the page.', 'checkflow' ),
						'',
						array( 'response' => 409 )
					);
				}
				try {
					$applied = self::apply_to_order( $order, $offer );
				} finally {
					delete_option( $lock );
				}
				if ( is_wp_error( $applied ) ) {
					if ( 'checkflow_offer_charge_failed' === $applied->get_error_code() ) {
						// The offer was rolled back, so the shopper can pick another
						// one; explain it on the step instead of a dead end.
						wp_safe_redirect( self::step_url( $step, $order, 'charge_failed' ) );
						exit;
					}
					wp_die(
						esc_html( $applied->get_error_message() ),
						'',
						array( 'response' => 'checkflow_offer_taken' === $applied->get_error_code() ? 409 : 400 )
					);
				}
				if ( 'unknown' === $order->get_meta( '_checkflow_offer_charge' ) ) {
					// The card may have been charged; the offer stays on the order
					// and the reconciliation sweep settles it, so the shopper is
					// told the payment is being confirmed instead of retrying.
					$notice = 'charge_unconfirmed';
				}
			} else {
				self::add_to_cart( $offer, $step );
			}
			Checkflow_Events::record(
				'offer_accepted',
				array(
					'value' => (float) $offer['price'],
					'ref'   => $offer['id'],
					'order_id' => $order ? $order->get_id() : 0,
				)
			);
		} else {
			Checkflow_Events::record(
				'offer_declined',
				array(
					'ref'      => $offer['id'],
					'order_id' => $order ? $order->get_id() : 0,
				)
			);
		}

		$target_step_key = 'accept' === $action ? ( isset( $offer['accept_step'] ) ? $offer['accept_step'] : '' ) : ( isset( $offer['decline_step'] ) ? $offer['decline_step'] : '' );
		$target_step     = $target_step_key ? $funnel->step( $target_step_key ) : null;
		if ( ! $target_step ) {
			// Post-purchase offers stay on the current step (the thank-you page).
			$target_step = $order ? $step : $funnel->next_step( $step );
		}
		$redirect = $target_step ? $target_step->url() : home_url( '/' );
		if ( $notice ) {
			$redirect = add_query_arg( 'cf_notice', $notice, $redirect );
		}
		if ( $order ) {
			$redirect = add_query_arg(
				array(
					'cf_order' => $order->get_id(),
					'key'      => $order->get_order_key(),
				),
				$redirect
			);
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * URL of a step, carrying the order and an optional notice.
	 *
	 * @param Checkflow_Step $step   Step.
	 * @param WC_Order|null  $order  Order.
	 * @param string         $notice Notice key.
	 * @return string
	 */
	protected static function step_url( $step, $order, $notice = '' ) {
		$url = $notice ? add_query_arg( 'cf_notice', $notice, $step->url() ) : $step->url();
		if ( $order ) {
			$url = add_query_arg(
				array(
					'cf_order' => $order->get_id(),
					'key'      => $order->get_order_key(),
				),
				$url
			);
		}
		return $url;
	}

	/**
	 * Add an offer product to the cart (pre-purchase offers).
	 *
	 * @param array          $offer Offer.
	 * @param Checkflow_Step $step  Step.
	 * @return void
	 */
	protected static function add_to_cart( $offer, $step ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		$prices = (array) WC()->session->get( 'checkflow_offer_prices', array() );
		$prices[ (int) $offer['product_id'] ] = (float) $offer['price'];
		WC()->session->set( 'checkflow_offer_prices', $prices );

		WC()->cart->add_to_cart(
			(int) $offer['product_id'],
			isset( $offer['quantity'] ) ? max( 1, (int) $offer['quantity'] ) : 1,
			0,
			array(),
			array(
				'checkflow_offer'       => $offer['id'],
				'checkflow_offer_price' => (float) $offer['price'],
			)
		);
	}

	/**
	 * Add an offer product to an existing order (post-purchase upsell).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $offer Offer.
	 * @return true|WP_Error
	 */
	protected static function apply_to_order( $order, $offer ) {
		$taken = self::taken_ids( $order );
		if ( in_array( $offer['id'], $taken, true ) ) {
			return new WP_Error( 'checkflow_offer_taken', __( 'This offer was already applied to the order.', 'checkflow' ) );
		}

		$product = wc_get_product( (int) $offer['product_id'] );
		if ( ! $product ) {
			return new WP_Error( 'checkflow_offer_product', __( 'The offer product is unavailable.', 'checkflow' ) );
		}

		$qty        = isset( $offer['quantity'] ) ? max( 1, (int) $offer['quantity'] ) : 1;
		$line_total = (float) $offer['price'] * $qty;

		// Pass the price into add_product() so the item starts at the offer
		// price; repricing it afterwards leaves a stale value in the order's
		// cached items and makes calculate_totals() return the catalog total.
		$item_id = $order->add_product(
			$product,
			$qty,
			array(
				'subtotal' => $line_total,
				'total'    => $line_total,
			)
		);

		if ( $item_id ) {
			$item = $order->get_item( $item_id, false );
			if ( $item ) {
				$item->add_meta_data( '_checkflow_offer', $offer['id'], true );
				$item->save();
			}
		}

		$taken[] = $offer['id'];
		$order->update_meta_data( '_checkflow_offers_taken', $taken );
		$order->calculate_totals( false );
		$order->save();

		Checkflow_Events::update_order_revenue( $order->get_id(), $order->get_total() );

		$charge = ! empty( $offer['charge'] );
		if ( $charge ) {
			$order->update_meta_data( '_checkflow_offer_charge', 'requested' );
			$order->add_order_note(
				sprintf(
					/* translators: %s: offer title */
					__( 'Checkflow offer "%s" was accepted after purchase; a gateway charge was requested.', 'checkflow' ),
					isset( $offer['title'] ) ? $offer['title'] : $offer['id']
				)
			);
			$order->save();
		}

		/**
		 * Charge the additional amount (gateway dependent).
		 *
		 * The bundled Checkflow_Stripe_Charging, Checkflow_WooPayments_Charging,
		 * Checkflow_PayPal_Charging, Checkflow_Square_Charging and
		 * Checkflow_Mollie_Charging listeners charge a Stripe, WooPayments, PayPal,
		 * Square or Mollie order off-session and set _checkflow_offer_charge to
		 * charged, processing, failed or unavailable.
		 * Checkflow_Charging::fallback() marks the offer unavailable when no
		 * listener has taken the order yet. A store with its own gateway
		 * integration can replace them.
		 *
		 * @param bool     $charge Whether to charge the customer again.
		 * @param WC_Order $order  Order.
		 * @param array    $offer  Offer.
		 */
		do_action( 'checkflow_charge_upsell', $charge, $order, $offer );

		// Only a definite refusal is rolled back. "unknown" means the request
		// may have charged the card, so the item stays until the reconciliation
		// sweep has looked the payment up.
		if ( $charge && 'failed' === $order->get_meta( '_checkflow_offer_charge' ) ) {
			return self::revert_failed_charge( $order, $offer, $item_id, $taken );
		}

		return true;
	}

	/**
	 * Undo an offer whose charge was declined.
	 *
	 * A shopper who never paid for the extra item must not keep it, so the line
	 * item and the taken marker go back to how the order was before the click,
	 * and the caller turns the error into a notice on the step.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $offer   Offer.
	 * @param int      $item_id Added order item id.
	 * @param string[] $taken   Offer ids taken so far.
	 * @return WP_Error
	 */
	protected static function revert_failed_charge( $order, $offer, $item_id, $taken ) {
		self::rollback( $order, $offer['id'] );

		$records = $order->get_meta( '_checkflow_offer_charges' );
		$message = is_array( $records ) && isset( $records[ $offer['id'] ]['message'] ) ? (string) $records[ $offer['id'] ]['message'] : '';
		if ( '' === $message ) {
			$message = __( 'The payment for this offer could not be completed.', 'checkflow' );
		}

		return new WP_Error( 'checkflow_offer_charge_failed', $message );
	}

	/**
	 * Remove an offer that was never paid for from an order.
	 *
	 * Used when a charge is declined during checkout and again later, when a
	 * PaymentIntent left in the processing state ends without success, so the
	 * shopper is never left with an item that was not paid for.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @return bool Whether anything was removed.
	 */
	public static function rollback( $order, $offer_id ) {
		if ( ! is_a( $order, 'WC_Order' ) || '' === (string) $offer_id ) {
			return false;
		}
		$offer_id = (string) $offer_id;
		$item_id  = 0;
		foreach ( $order->get_items() as $id => $item ) {
			if ( $offer_id === (string) $item->get_meta( '_checkflow_offer' ) ) {
				$item_id = (int) $id;
				break;
			}
		}

		$taken = self::taken_ids( $order );
		if ( ! $item_id && ! in_array( $offer_id, $taken, true ) ) {
			return false;
		}

		if ( $item_id ) {
			$order->remove_item( $item_id );
		}
		$order->update_meta_data( '_checkflow_offers_taken', array_values( array_diff( $taken, array( $offer_id ) ) ) );
		$order->calculate_totals( false );
		$order->save();

		Checkflow_Events::update_order_revenue( $order->get_id(), $order->get_total() );

		return true;
	}

	/**
	 * Acquire a short-lived per-order/offer lock.
	 *
	 * @param int    $order_id Order id.
	 * @param string $offer_id Offer id.
	 * @return string Lock option name, or '' when another request holds it.
	 */
	protected static function acquire_lock( $order_id, $offer_id ) {
		$key = 'checkflow_offer_lock_' . (int) $order_id . '_' . substr( sanitize_key( $offer_id ), 0, 100 );
		if ( add_option( $key, time(), '', 'no' ) ) {
			return $key;
		}
		$started = (int) get_option( $key );
		if ( $started && $started < time() - MINUTE_IN_SECONDS ) {
			delete_option( $key );
			if ( add_option( $key, time(), '', 'no' ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * Offer ids already applied to an order.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	protected static function taken_ids( $order ) {
		return array_map( 'strval', array_filter( (array) $order->get_meta( '_checkflow_offers_taken' ) ) );
	}

	/**
	 * Load an order for a thank-you offer, validating ownership.
	 *
	 * @param int    $order_id Order id.
	 * @param string $key      Order key.
	 * @return WC_Order|null
	 */
	protected static function resolve_order( $order_id, $key ) {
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
	 * Render offers for a step.
	 *
	 * @param Checkflow_Step $step    Step.
	 * @param WC_Order|null  $order   Order (thank-you).
	 * @return string
	 */
	public static function render( $step, $order = null ) {
		$offers = self::for_step( $step );
		if ( $order ) {
			$taken  = self::taken_ids( $order );
			$offers = array_filter(
				$offers,
				function ( $offer ) use ( $taken ) {
					return ! in_array( (string) $offer['id'], $taken, true );
				}
			);
		}
		if ( ! $offers ) {
			return '';
		}

		$notice = isset( $_GET['cf_notice'] ) ? sanitize_key( wp_unslash( $_GET['cf_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$html   = '<div class="checkflow-offers">';
		if ( 'charge_failed' === $notice ) {
			$html .= '<p class="checkflow-offers__notice" role="alert">' . esc_html__( 'Your saved card could not be charged, so that offer was not added to the order. Nothing extra was charged.', 'checkflow' ) . '</p>';
		} elseif ( 'charge_unconfirmed' === $notice ) {
			$html .= '<p class="checkflow-offers__notice" role="status">' . esc_html__( 'We could not confirm the payment for that offer. It was added to your order and we are checking it with the payment provider; your order email will follow.', 'checkflow' ) . '</p>';
		}
		foreach ( $offers as $offer ) {
			$product = $offer['product'];
			$args    = array(
				'cf_offer' => $offer['id'],
				'cf_do'    => 'accept',
			);
			if ( $order ) {
				$args['cf_order'] = $order->get_id();
				$args['key']      = $order->get_order_key();
			}
			$accept  = wp_nonce_url( add_query_arg( $args, $step->url() ), 'checkflow_offer_' . $offer['id'] );
			$decline = wp_nonce_url(
				add_query_arg(
					array_merge(
						$args,
						array( 'cf_do' => 'decline' )
					),
					$step->url()
				),
				'checkflow_offer_' . $offer['id']
			);

			$html .= '<div class="checkflow-offer">';
			$html .= '<div class="checkflow-offer__media">' . wp_kses_post( $product->get_image( 'medium' ) ) . '</div>';
			$html .= '<div class="checkflow-offer__body">';
			$html .= '<h3 class="checkflow-offer__title">' . esc_html( $offer['title'] ) . '</h3>';
			if ( ! empty( $offer['description'] ) ) {
				$html .= '<p class="checkflow-offer__desc">' . esc_html( $offer['description'] ) . '</p>';
			}
			$html .= '<div class="checkflow-offer__price">' . wp_kses_post( checkflow_price( $offer['price'] ) ) . '</div>';
			$html .= '<div class="checkflow-offer__actions">';
			$html .= '<a class="checkflow-btn checkflow-btn--primary" href="' . esc_url( $accept ) . '"><span class="dashicons dashicons-yes" aria-hidden="true"></span> ' . esc_html__( 'Yes, add this', 'checkflow' ) . '</a>';
			$html .= '<a class="checkflow-btn checkflow-btn--ghost" href="' . esc_url( $decline ) . '">' . esc_html__( 'No thanks', 'checkflow' ) . '</a>';
			$html .= '</div></div></div>';
		}
		$html .= '</div>';

		return $html;
	}
}
