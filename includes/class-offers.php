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

	const META_SNAPSHOTS = '_checkflow_offer_snapshots';
	const META_ACCEPTED  = '_checkflow_offer_accepted';
	const META_EMAILED   = '_checkflow_offer_emailed';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'template_redirect', array( __CLASS__, 'handle_request' ), 5 );
		add_action( 'checkflow_upsell_charged', array( __CLASS__, 'charge_confirmed' ), 10, 3 );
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
		$preview = Checkflow_Resolver::is_template_preview();
		foreach ( $offers as $index => $offer ) {
			$offer['id'] = isset( $offer['id'] ) && $offer['id'] ? sanitize_key( $offer['id'] ) : 'offer-' . ( $index + 1 );
			if ( $preview ) {
				$title   = '' !== (string) ( isset( $offer['title'] ) ? $offer['title'] : '' ) ? $offer['title'] : __( 'Sample offer', 'checkflow' );
				$price   = '' !== (string) ( isset( $offer['price'] ) ? $offer['price'] : '' ) ? (float) $offer['price'] : 29.00;
				$product = Checkflow_Preview_Data::product( $title, $price );
				if ( ! $product ) {
					continue;
				}
				$offer['product']     = $product;
				$offer['title']       = $title;
				$offer['price']       = $price;
				$offer['description'] = isset( $offer['description'] ) ? (string) $offer['description'] : '';
				$active[]             = $offer;
				continue;
			}
			$product_id = isset( $offer['product_id'] ) ? (int) $offer['product_id'] : 0;
			$product    = $product_id ? wc_get_product( $product_id ) : null;
			if ( ! $product ) {
				continue;
			}
			if ( ! empty( $offer['rules'] ) && ! Checkflow_Conditions::evaluate( $offer['rules'], $context ) ) {
				continue;
			}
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
		if ( $preview && ! $active && 'offer' === $step->type ) {
			$title   = isset( $settings['offer_title'] ) && '' !== $settings['offer_title'] ? $settings['offer_title'] : __( 'Sample offer', 'checkflow' );
			$price   = isset( $settings['offer_price'] ) && '' !== $settings['offer_price'] ? (float) $settings['offer_price'] : 29.00;
			$product = Checkflow_Preview_Data::product( $title, $price );
			if ( $product ) {
				$active[] = array(
					'id'          => 'preview-offer',
					'product_id'  => 0,
					'product'     => $product,
					'title'       => $title,
					'description' => isset( $settings['offer_description'] ) ? (string) $settings['offer_description'] : __( 'This is a sample offer shown in the template preview.', 'checkflow' ),
					'price'       => $price,
					'quantity'    => 1,
					'accept_step' => isset( $settings['accept_step'] ) ? $settings['accept_step'] : '',
					'decline_step' => isset( $settings['decline_step'] ) ? $settings['decline_step'] : '',
				);
			}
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
			$record_acceptance = true;
			if ( $order ) {
				$variant = Checkflow_Variants::for_step( $step );
				$offer['_checkflow_context'] = array(
					'funnel_id'  => (int) $step->funnel_id,
					'step_id'    => (int) $step->id,
					'variant_id' => $variant ? (int) $variant->id : 0,
					'session_id' => checkflow_sid(),
				);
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
					$error_code = $applied->get_error_code();
					if ( in_array( $error_code, array( 'checkflow_offer_charge_failed', 'checkflow_offer_charge_pending' ), true ) ) {
						// The offer was rolled back or held back, so explain the
						// payment state on the step instead of a dead end.
						wp_safe_redirect( self::step_url( $step, $order, 'checkflow_offer_charge_pending' === $error_code ? 'charge_unconfirmed' : 'charge_failed' ) );
						exit;
					}
					wp_die(
						esc_html( $applied->get_error_message() ),
						'',
						array( 'response' => 'checkflow_offer_taken' === $error_code ? 409 : 400 )
					);
				}
				if ( ! empty( $offer['charge'] ) ) {
					// Charge-enabled offers are recorded once the payment is
					// confirmed, not when the shopper clicks the button.
					$record_acceptance = false;
				}
			} else {
				self::add_to_cart( $offer, $step );
			}
			if ( $record_acceptance ) {
				Checkflow_Events::record(
					'offer_accepted',
					array(
						'value'    => (float) $offer['price'],
						'ref'      => $offer['id'],
						'order_id' => $order ? $order->get_id() : 0,
					)
				);
			}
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
			$records = $order->get_meta( '_checkflow_offer_charges' );
			$record_status = is_array( $records ) && isset( $records[ $offer['id'] ]['status'] ) ? (string) $records[ $offer['id'] ]['status'] : '';
			if ( in_array( $record_status, array( 'processing', 'unknown' ), true ) ) {
				return new WP_Error( 'checkflow_offer_charge_pending', __( 'The payment for this offer is still being confirmed.', 'checkflow' ) );
			}
			return new WP_Error( 'checkflow_offer_taken', __( 'This offer was already applied to the order.', 'checkflow' ) );
		}

		$product = wc_get_product( (int) $offer['product_id'] );
		if ( ! $product ) {
			return new WP_Error( 'checkflow_offer_product', __( 'The offer product is unavailable.', 'checkflow' ) );
		}

		$records = $order->get_meta( '_checkflow_offer_charges' );
		$record_status = is_array( $records ) && isset( $records[ $offer['id'] ]['status'] ) ? (string) $records[ $offer['id'] ]['status'] : '';
		if ( in_array( $record_status, array( 'processing', 'unknown' ), true ) ) {
			return new WP_Error( 'checkflow_offer_charge_pending', __( 'The payment for this offer is still being confirmed.', 'checkflow' ) );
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
		self::save_snapshot( $order, $offer, $item_id, $line_total, $product->get_id() );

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
		}
		$order->save();

		Checkflow_Events::update_order_revenue( $order->get_id(), $order->get_total(), $order->get_currency() );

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

		if ( ! $charge ) {
			self::reduce_stock_for_offer( $order, $offer['id'] );
			return true;
		}

		$status = (string) $order->get_meta( '_checkflow_offer_charge' );
		if ( 'charged' === $status ) {
			self::fulfill_charged_offer( $order, $offer );
			return true;
		}

		// An unpaid item is never kept on the order. Pending and unknown
		// charges keep their record and taken marker so the reconciliation
		// sweep can re-add the item only after the payment is confirmed.
		if ( in_array( $status, array( 'processing', 'unknown' ), true ) ) {
			self::rollback( $order, $offer['id'], true );
			return new WP_Error( 'checkflow_offer_charge_pending', __( 'The payment for this offer is still being confirmed.', 'checkflow' ) );
		}

		if ( 'failed' === $status ) {
			return self::revert_failed_charge( $order, $offer, $item_id, $taken );
		}

		self::rollback( $order, $offer['id'] );
		$records = $order->get_meta( '_checkflow_offer_charges' );
		$message = is_array( $records ) && isset( $records[ $offer['id'] ]['message'] ) ? trim( (string) $records[ $offer['id'] ]['message'] ) : '';
		if ( '' === $message ) {
			$message = __( 'The payment for this offer could not be completed.', 'checkflow' );
		}
		return new WP_Error( 'checkflow_offer_charge_failed', $message );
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
	 * Used immediately for declined, unavailable and pending charges and again
	 * later, when a PaymentIntent left in the processing state ends without
	 * success, so the shopper is never left with an item that was not paid for.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $offer_id   Offer id.
	 * @param bool     $keep_taken Keep the taken marker for a pending charge.
	 * @return bool Whether anything was removed.
	 */
	public static function rollback( $order, $offer_id, $keep_taken = false ) {
		if ( ! is_a( $order, 'WC_Order' ) || '' === (string) $offer_id ) {
			return false;
		}
		$offer_id = (string) $offer_id;
		$item_id  = self::offer_item_id( $order, $offer_id );

		$taken = self::taken_ids( $order );
		if ( ! $item_id && ! in_array( $offer_id, $taken, true ) ) {
			return false;
		}

		if ( $item_id ) {
			self::restore_stock_for_item( $order, $item_id );
			$order->remove_item( $item_id );
		}
		if ( ! $keep_taken ) {
			$order->update_meta_data( '_checkflow_offers_taken', array_values( array_diff( $taken, array( $offer_id ) ) ) );
		}
		$order->calculate_totals( false );
		$order->save();

		Checkflow_Events::update_order_revenue( $order->get_id(), $order->get_total(), $order->get_currency() );

		return true;
	}

	/**
	 * Hook: a gateway confirmed that an offer charge succeeded.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $offer Offer.
	 * @param array    $entry Charge record.
	 * @return void
	 */
	public static function charge_confirmed( $order, $offer, $entry = array() ) {
		if ( ! is_a( $order, 'WC_Order' ) || empty( $offer['id'] ) ) {
			return;
		}
		self::fulfill_charged_offer( $order, $offer );
	}

	/**
	 * Keep a confirmed offer on the order, take stock, record it and email the
	 * customer once. Safe to call more than once.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $offer Offer.
	 * @return void
	 */
	protected static function fulfill_charged_offer( $order, $offer ) {
		if ( ! is_a( $order, 'WC_Order' ) || empty( $offer['id'] ) ) {
			return;
		}
		$offer_id = (string) $offer['id'];
		$item_id  = self::ensure_offer_item( $order, $offer );
		if ( ! $item_id ) {
			return;
		}
		self::reduce_stock_for_offer( $order, $offer_id );
		self::record_offer_accepted( $order, $offer );
		self::send_offer_email( $order, $offer );
	}

	/**
	 * Re-add the offer line item after a pending charge settles as charged.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $offer Offer.
	 * @return int Item id, or 0 when it could not be added.
	 */
	protected static function ensure_offer_item( $order, $offer ) {
		$offer_id = (string) $offer['id'];
		$item_id  = self::offer_item_id( $order, $offer_id );
		if ( $item_id ) {
			return $item_id;
		}

		$snapshot   = self::offer_snapshot( $order, $offer_id );
		$product_id = ! empty( $snapshot['product_id'] ) ? (int) $snapshot['product_id'] : ( isset( $offer['product_id'] ) ? (int) $offer['product_id'] : 0 );
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		if ( ! $product ) {
			checkflow_log( sprintf( 'Checkflow could not re-add the paid offer %2$s to order %1$d: the product is missing.', $order->get_id(), $offer_id ), 'error' );
			return 0;
		}

		$qty        = ! empty( $snapshot['quantity'] ) ? max( 1, (int) $snapshot['quantity'] ) : ( isset( $offer['quantity'] ) ? max( 1, (int) $offer['quantity'] ) : 1 );
		$line_total = isset( $snapshot['line_total'] ) && '' !== (string) $snapshot['line_total'] ? (float) $snapshot['line_total'] : ( isset( $offer['price'] ) ? (float) $offer['price'] * $qty : 0.0 );

		$item_id = $order->add_product(
			$product,
			$qty,
			array(
				'subtotal' => $line_total,
				'total'    => $line_total,
			)
		);
		if ( ! $item_id ) {
			return 0;
		}
		$item = $order->get_item( $item_id, false );
		if ( $item ) {
			$item->add_meta_data( '_checkflow_offer', $offer_id, true );
			$item->save();
		}

		$taken = self::taken_ids( $order );
		if ( ! in_array( $offer_id, $taken, true ) ) {
			$taken[] = $offer_id;
			$order->update_meta_data( '_checkflow_offers_taken', $taken );
		}
		$order->calculate_totals( false );
		$order->save();
		Checkflow_Events::update_order_revenue( $order->get_id(), $order->get_total(), $order->get_currency() );

		return (int) $item_id;
	}

	/**
	 * Store what is needed to re-add an offer if its charge settles later.
	 *
	 * @param WC_Order $order      Order.
	 * @param array    $offer      Offer.
	 * @param int      $item_id    Added order item id.
	 * @param float    $line_total Offer line total before tax.
	 * @param int      $product_id Product id actually added.
	 * @return void
	 */
	protected static function save_snapshot( $order, $offer, $item_id, $line_total, $product_id = 0 ) {
		$snapshots = $order->get_meta( self::META_SNAPSHOTS );
		$snapshots = is_array( $snapshots ) ? $snapshots : array();
		$item      = $item_id ? $order->get_item( $item_id, false ) : null;
		$context   = isset( $offer['_checkflow_context'] ) && is_array( $offer['_checkflow_context'] ) ? $offer['_checkflow_context'] : array();

		$snapshots[ (string) $offer['id'] ] = array(
			'id'         => (string) $offer['id'],
			'product_id' => $product_id ? (int) $product_id : ( isset( $offer['product_id'] ) ? (int) $offer['product_id'] : 0 ),
			'title'      => isset( $offer['title'] ) ? (string) $offer['title'] : '',
			'price'      => isset( $offer['price'] ) ? (float) $offer['price'] : 0.0,
			'quantity'   => isset( $offer['quantity'] ) ? max( 1, (int) $offer['quantity'] ) : 1,
			'line_total' => $item ? (float) $item->get_total() : (float) $line_total,
			'line_tax'   => $item ? (float) $item->get_total_tax() : 0.0,
			'funnel_id'  => isset( $context['funnel_id'] ) ? (int) $context['funnel_id'] : (int) $order->get_meta( '_checkflow_funnel_id' ),
			'step_id'    => isset( $context['step_id'] ) ? (int) $context['step_id'] : (int) $order->get_meta( '_checkflow_step_id' ),
			'variant_id' => isset( $context['variant_id'] ) ? (int) $context['variant_id'] : (int) $order->get_meta( '_checkflow_variant_id' ),
			'session_id' => isset( $context['session_id'] ) ? (string) $context['session_id'] : (string) $order->get_meta( '_checkflow_session' ),
		);
		$order->update_meta_data( self::META_SNAPSHOTS, $snapshots );
	}

	/**
	 * Snapshot of a post-purchase offer on an order.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @return array
	 */
	protected static function offer_snapshot( $order, $offer_id ) {
		$snapshots = $order->get_meta( self::META_SNAPSHOTS );
		return is_array( $snapshots ) && isset( $snapshots[ (string) $offer_id ] ) && is_array( $snapshots[ (string) $offer_id ] ) ? $snapshots[ (string) $offer_id ] : array();
	}

	/**
	 * Find an offer line item on an order.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @return int
	 */
	protected static function offer_item_id( $order, $offer_id ) {
		foreach ( $order->get_items() as $id => $item ) {
			if ( (string) $offer_id === (string) $item->get_meta( '_checkflow_offer' ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * Reduce stock for a paid offer item once.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $offer_id Offer id.
	 * @return void
	 */
	protected static function reduce_stock_for_offer( $order, $offer_id ) {
		$item_id = self::offer_item_id( $order, $offer_id );
		if ( ! $item_id ) {
			return;
		}
		$item = $order->get_item( $item_id, false );
		if ( ! $item || (float) $item->get_meta( '_reduced_stock', true ) > 0 ) {
			return;
		}
		$product = $item->get_product();
		if ( ! $product || ! $product->managing_stock() ) {
			return;
		}
		$qty = (float) apply_filters( 'woocommerce_order_item_quantity', $item->get_quantity(), $order, $item );
		if ( $qty <= 0 ) {
			return;
		}
		$new_stock = wc_update_product_stock( $product, $qty, 'decrease' );
		if ( false === $new_stock ) {
			return;
		}
		$item->update_meta_data( '_reduced_stock', $qty );
		$item->save();
	}

	/**
	 * Restore stock for an offer item that was taken off the order.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $item_id Order item id.
	 * @return void
	 */
	protected static function restore_stock_for_item( $order, $item_id ) {
		$item = $order->get_item( $item_id, false );
		if ( ! $item ) {
			return;
		}
		$reduced = (float) $item->get_meta( '_reduced_stock', true );
		if ( $reduced <= 0 ) {
			return;
		}
		$product = $item->get_product();
		if ( ! $product || ! $product->managing_stock() ) {
			return;
		}
		$new_stock = wc_update_product_stock( $product, $reduced, 'increase' );
		if ( false === $new_stock ) {
			return;
		}
		$item->update_meta_data( '_reduced_stock', 0 );
		$item->save();
	}

	/**
	 * Record offer_accepted once for a confirmed charge.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $offer Offer.
	 * @return void
	 */
	protected static function record_offer_accepted( $order, $offer ) {
		$offer_id = (string) $offer['id'];
		$recorded = $order->get_meta( self::META_ACCEPTED );
		$recorded = is_array( $recorded ) ? $recorded : array();
		if ( isset( $recorded[ $offer_id ] ) ) {
			return;
		}

		$snapshot = self::offer_snapshot( $order, $offer_id );
		$args     = array(
			'value'    => isset( $snapshot['price'] ) ? (float) $snapshot['price'] : ( isset( $offer['price'] ) ? (float) $offer['price'] : 0.0 ),
			'ref'      => $offer_id,
			'order_id' => $order->get_id(),
		);
		if ( ! empty( $snapshot['funnel_id'] ) ) {
			$args['funnel_id'] = (int) $snapshot['funnel_id'];
		}
		if ( ! empty( $snapshot['step_id'] ) ) {
			$args['step_id'] = (int) $snapshot['step_id'];
		}
		if ( isset( $snapshot['variant_id'] ) ) {
			$args['variant_id'] = (int) $snapshot['variant_id'];
		}
		if ( ! empty( $snapshot['session_id'] ) ) {
			$args['session_id'] = (string) $snapshot['session_id'];
		}

		$recorded[ $offer_id ] = time();
		$order->update_meta_data( self::META_ACCEPTED, $recorded );
		$order->save();
		Checkflow_Events::record( 'offer_accepted', $args );
	}

	/**
	 * Send the customer the updated order email once after a confirmed charge.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $offer Offer.
	 * @return void
	 */
	protected static function send_offer_email( $order, $offer ) {
		$offer_id = (string) $offer['id'];
		$sent     = $order->get_meta( self::META_EMAILED );
		$sent     = is_array( $sent ) ? $sent : array();
		if ( isset( $sent[ $offer_id ] ) ) {
			return;
		}
		if ( '' === (string) $order->get_billing_email() || ! function_exists( 'WC' ) || ! WC()->mailer() ) {
			return;
		}

		$mailer = WC()->mailer();
		$emails = array();
		if ( is_object( $mailer ) ) {
			if ( isset( $mailer->emails ) && is_array( $mailer->emails ) ) {
				$emails = $mailer->emails;
			} elseif ( method_exists( $mailer, 'get_emails' ) ) {
				$emails = (array) $mailer->get_emails();
			}
		}

		$status    = $order->get_status();
		$preferred = '';
		if ( 'processing' === $status ) {
			$preferred = 'WC_Email_Customer_Processing_Order';
		} elseif ( 'completed' === $status ) {
			$preferred = 'WC_Email_Customer_Completed_Order';
		} elseif ( 'on-hold' === $status ) {
			$preferred = 'WC_Email_Customer_On_Hold_Order';
		}
		$email     = null;
		$email_key = '';
		foreach ( array_filter( array( $preferred, 'WC_Email_Customer_Invoice' ) ) as $key ) {
			if ( empty( $emails[ $key ] ) || ! is_object( $emails[ $key ] ) ) {
				continue;
			}
			if ( method_exists( $emails[ $key ], 'is_enabled' ) && ! $emails[ $key ]->is_enabled() ) {
				continue;
			}
			$email     = $emails[ $key ];
			$email_key = $key;
			break;
		}
		if ( ! $email || ! apply_filters( 'checkflow_offer_send_email', true, $order, $offer, $email_key ) ) {
			return;
		}

		$sent[ $offer_id ] = time();
		$order->update_meta_data( self::META_EMAILED, $sent );
		$order->save();

		try {
			$email->trigger( $order->get_id(), $order );
		} catch ( \Throwable $e ) {
			checkflow_log(
				sprintf(
					/* translators: 1: order id, 2: offer id, 3: email class, 4: error */
					__( 'Checkflow could not email the customer about offer %2$s on order %1$d (%3$s): %4$s', 'checkflow' ),
					$order->get_id(),
					$offer_id,
					$email_key,
					$e->getMessage()
				),
				'error'
			);
		}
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
			$html .= '<p class="checkflow-offers__notice" role="alert">' . esc_html__( 'We could not charge for that offer, so it was not added to the order. Nothing extra was charged.', 'checkflow' ) . '</p>';
		} elseif ( 'charge_unconfirmed' === $notice ) {
			$html .= '<p class="checkflow-offers__notice" role="status">' . esc_html__( 'We could not confirm the payment for that offer. It was removed from your order while we check with the payment provider; if the payment completes, we will add it and email your updated order.', 'checkflow' ) . '</p>';
		}
		$preview = Checkflow_Resolver::is_template_preview();
		foreach ( $offers as $offer ) {
			$product = $offer['product'];
			if ( $preview ) {
				$funnel      = $step->funnel;
				$accept_key  = isset( $offer['accept_step'] ) ? (string) $offer['accept_step'] : '';
				$decline_key = isset( $offer['decline_step'] ) ? (string) $offer['decline_step'] : '';
				$accept      = ( '' !== $accept_key && $funnel && $funnel->step( $accept_key ) ) ? Checkflow_Resolver::template_preview_step_url( $accept_key ) : Checkflow_Resolver::template_preview_url();
				$decline     = ( '' !== $decline_key && $funnel && $funnel->step( $decline_key ) ) ? Checkflow_Resolver::template_preview_step_url( $decline_key ) : Checkflow_Resolver::template_preview_url();
				$accept      = '' !== $accept ? $accept : '#';
				$decline     = '' !== $decline ? $decline : '#';
			} else {
				$args = array(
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
			}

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
