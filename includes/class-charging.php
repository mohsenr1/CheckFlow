<?php
/**
 * Fallback state for offer charges no gateway listener can handle.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Marks an offer charge as “unavailable” when the order's gateway has no
 * listener yet.
 *
 * The bundled Stripe, WooPayments, PayPal, Square and Mollie listeners all
 * run at priority 10 on `checkflow_charge_upsell`. This class runs last
 * (priority 99): if the order is still waiting for a charge, no listener took
 * it, so the offer keeps its line item and the order note tells the store why
 * the charge must be done by hand.
 */
class Checkflow_Charging {

	/**
	 * Register the fallback listener.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'checkflow_charge_upsell', array( __CLASS__, 'fallback' ), 99, 3 );
	}

	/**
	 * Gateways with a bundled listener.
	 *
	 * @return array[] Each: id, label, configured.
	 */
	public static function listeners() {
		$listeners = array(
			array(
				'id'         => 'stripe',
				'label'      => __( 'Stripe', 'checkflow' ),
				'configured' => '' !== Checkflow_Stripe_Charging::secret_key(),
				'gateways'   => (array) apply_filters( 'checkflow_stripe_gateway_ids', array( 'stripe' ) ),
			),
			array(
				'id'         => 'woopayments',
				'label'      => __( 'WooPayments', 'checkflow' ),
				'configured' => Checkflow_WooPayments_Charging::is_available(),
				'gateways'   => array( 'woocommerce_payments' ),
			),
			array(
				'id'         => 'paypal',
				'label'      => __( 'PayPal', 'checkflow' ),
				'configured' => Checkflow_PayPal_Charging::is_available(),
				'gateways'   => (array) apply_filters( 'checkflow_paypal_gateway_ids', array( 'ppcp-gateway', 'ppcp-credit-card-gateway', 'ppcp-card-button-gateway' ) ),
			),
			array(
				'id'         => 'square',
				'label'      => __( 'Square', 'checkflow' ),
				'configured' => Checkflow_Square_Charging::is_available(),
				'gateways'   => (array) apply_filters( 'checkflow_square_gateway_ids', array( 'square_credit_card' ) ),
			),
			array(
				'id'         => 'mollie',
				'label'      => __( 'Mollie', 'checkflow' ),
				'configured' => Checkflow_Mollie_Charging::is_available(),
				'gateways'   => (array) apply_filters( 'checkflow_mollie_gateway_ids', array( 'mollie_wc_gateway' ) ),
			),
		);

		/**
		 * Filters the gateways with a bundled one-click charge listener.
		 *
		 * @param array[] $listeners Listener rows.
		 */
		return (array) apply_filters( 'checkflow_charge_listeners', $listeners );
	}

	/**
	 * Whether a payment method id matches a bundled listener.
	 *
	 * @param string $method Payment method id.
	 * @return bool
	 */
	public static function has_listener( $method ) {
		$method = (string) $method;
		if ( '' === $method ) {
			return false;
		}
		foreach ( self::listeners() as $listener ) {
			foreach ( (array) ( isset( $listener['gateways'] ) ? $listener['gateways'] : array() ) as $gateway ) {
				$gateway = (string) $gateway;
				if ( '' !== $gateway && ( $method === $gateway || 0 === strpos( $method, $gateway . '_' ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Mark an offer charge as unavailable when no listener took it.
	 *
	 * @param bool     $charge Whether the offer asked for a charge.
	 * @param WC_Order $order  Order.
	 * @param array    $offer  Offer.
	 * @return void
	 */
	public static function fallback( $charge, $order, $offer ) {
		if ( ! $charge || ! is_a( $order, 'WC_Order' ) || empty( $offer['id'] ) ) {
			return;
		}
		if ( 'requested' !== (string) $order->get_meta( Checkflow_Stripe_Charging::META ) ) {
			// A listener already recorded the outcome.
			return;
		}

		$offer_id = (string) $offer['id'];
		$records  = $order->get_meta( Checkflow_Stripe_Charging::RECORDS );
		$records  = is_array( $records ) ? $records : array();
		if ( isset( $records[ $offer_id ] ) ) {
			return;
		}

		$method = (string) $order->get_payment_method();
		if ( '' === $method ) {
			/* translators: %s: payment method id */
			$reason = __( 'the order has no payment method id, so no automatic charge listener can handle it.', 'checkflow' );
		} elseif ( self::has_listener( $method ) ) {
			/* translators: %s: payment method id */
			$reason = sprintf( __( 'the %s listener is not configured or is turned off.', 'checkflow' ), $method );
		} else {
			$reason = sprintf(
				/* translators: %s: payment method id */
				__( 'the order was paid with %s, which has no automatic charge listener yet.', 'checkflow' ),
				$method
			);
		}

		$entry = array(
			'status'   => 'unavailable',
			'amount'   => Checkflow_Stripe_Charging::amount( $order, $offer ),
			'currency' => $order->get_currency(),
			'message'  => $reason,
			'intent'   => '',
			'charge'   => '',
			'gateway'  => '' !== $method ? $method : 'none',
			'test'     => false,
			'time'     => time(),
		);

		$records[ $offer_id ] = $entry;
		$order->update_meta_data( Checkflow_Stripe_Charging::RECORDS, $records );
		$order->update_meta_data( Checkflow_Stripe_Charging::META, 'unavailable' );
		$order->add_order_note(
			sprintf(
				/* translators: 1: offer title, 2: reason */
				__( 'Offer "%1$s" was not charged automatically: %2$s The offer stays on the order; charge the extra amount by hand.', 'checkflow' ),
				isset( $offer['title'] ) && '' !== (string) $offer['title'] ? $offer['title'] : $offer_id,
				$reason
			)
		);
		$order->save();
	}
}
