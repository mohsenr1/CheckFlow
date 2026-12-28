<?php
/**
 * Abandoned checkout recovery.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Checkflow stores its data in custom tables created by Checkflow_Schema.

/**
 * Captures checkout carts that never became orders and sends one reminder with
 * a link that restores the cart and the original A/B assignment.
 */
class Checkflow_Recovery {

	/**
	 * How long a resume link stays valid after its reminder is sent.
	 */
	const LINK_TTL = 7 * DAY_IN_SECONDS;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'checkflow_recovery_scan', array( __CLASS__, 'scan' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_unsubscribe' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_resume' ), 2 );
		add_action( 'wp', array( __CLASS__, 'capture_view' ), 30 );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'capture_from_review' ), 6 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'capture_from_store_api' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( __CLASS__, 'capture_from_store_api_customer' ), 20, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'mark_converted' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'mark_converted' ), 20, 1 );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ) );
		add_action( 'checkflow_daily_maintenance', array( __CLASS__, 'cleanup' ) );
	}

	/**
	 * Make sure the 15-minute scan is scheduled.
	 *
	 * @return void
	 */
	public static function ensure_schedule() {
		if ( ! wp_next_scheduled( 'checkflow_recovery_scan' ) ) {
			wp_schedule_event( time() + ( 15 * MINUTE_IN_SECONDS ), 'checkflow_fifteen_minutes', 'checkflow_recovery_scan' );
		}
	}

	/**
	 * Whether recovery is switched on.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) checkflow_setting( 'recovery_enabled', 0 );
	}

	/**
	 * Store the cart of a shopper sitting on a checkout step.
	 *
	 * @return void
	 */
	public static function capture_view() {
		if ( ! self::enabled() || is_admin() ) {
			return;
		}
		$step        = Checkflow_Bumps::checkout_step();
		$is_checkout = $step && 'checkout' === $step->type;
		if ( ! $is_checkout && function_exists( 'is_checkout' ) && is_checkout() ) {
			$is_checkout = ! ( function_exists( 'is_wc_endpoint_url' ) && ( is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) );
		}
		if ( ! $is_checkout ) {
			return;
		}
		$funnel = Checkflow_Resolver::funnel();
		$args   = array(
			'funnel_id' => $funnel ? (int) $funnel->id : 0,
			'step_id'   => $step ? (int) $step->id : 0,
		);
		if ( ! $args['funnel_id'] && function_exists( 'WC' ) && WC()->session ) {
			$args['funnel_id'] = (int) WC()->session->get( 'checkflow_funnel_id', 0 );
		}
		self::capture( $args );
	}

	/**
	 * Store the details typed into the checkout form.
	 *
	 * @param string $post_data Serialized checkout fields.
	 * @return void
	 */
	public static function capture_from_review( $post_data ) {
		if ( ! self::enabled() ) {
			return;
		}
		parse_str( (string) $post_data, $data );
		$step   = Checkflow_Bumps::checkout_step();
		$funnel = Checkflow_Resolver::funnel();
		self::capture(
			array(
				'funnel_id' => $funnel ? $funnel->id : 0,
				'step_id'   => $step ? $step->id : 0,
				'email'     => isset( $data['billing_email'] ) ? $data['billing_email'] : '',
				'phone'     => isset( $data['billing_phone'] ) ? $data['billing_phone'] : '',
				'name'      => isset( $data['billing_first_name'] ) ? $data['billing_first_name'] : '',
			)
		);
	}

	/**
	 * Store the contact details a Checkout Block guest enters through the
	 * Store API. Classic checkout sends them in the order-review AJAX call;
	 * the block never calls that, so the draft order is the source.
	 *
	 * @param WC_Order        $order   Checkout order.
	 * @param WP_REST_Request $request Store API request.
	 * @return void
	 */
	public static function capture_from_store_api( $order, $request = null ) {
		if ( ! self::enabled() || ! is_object( $order ) || ! method_exists( $order, 'get_billing_email' ) ) {
			return;
		}
		$email = (string) $order->get_billing_email();
		$phone = method_exists( $order, 'get_billing_phone' ) ? (string) $order->get_billing_phone() : '';
		$name  = method_exists( $order, 'get_billing_first_name' ) ? (string) $order->get_billing_first_name() : '';
		if ( $request && method_exists( $request, 'get_param' ) ) {
			$billing = $request->get_param( 'billing_address' );
			if ( is_array( $billing ) ) {
				$email = '' !== $email ? $email : ( isset( $billing['email'] ) ? (string) $billing['email'] : '' );
				$phone = '' !== $phone ? $phone : ( isset( $billing['phone'] ) ? (string) $billing['phone'] : '' );
				$name  = '' !== $name ? $name : ( isset( $billing['first_name'] ) ? (string) $billing['first_name'] : '' );
			}
		}
		$funnel_id = method_exists( $order, 'get_meta' ) ? (int) $order->get_meta( '_checkflow_funnel_id' ) : 0;
		$step_id   = method_exists( $order, 'get_meta' ) ? (int) $order->get_meta( '_checkflow_step_id' ) : 0;
		$step      = Checkflow_Bumps::checkout_step();
		if ( ! $step_id && $step ) {
			$step_id = (int) $step->id;
		}
		if ( ! $funnel_id && $step && isset( $step->funnel_id ) ) {
			$funnel_id = (int) $step->funnel_id;
		}
		if ( ! $funnel_id ) {
			$funnel = Checkflow_Resolver::funnel();
			if ( $funnel ) {
				$funnel_id = (int) $funnel->id;
			}
		}
		if ( ! $funnel_id && function_exists( 'WC' ) && WC()->session ) {
			$funnel_id = (int) WC()->session->get( 'checkflow_funnel_id', 0 );
		}
		self::capture(
			array(
				'funnel_id' => $funnel_id,
				'step_id'   => $step_id,
				'email'     => $email,
				'phone'     => $phone,
				'name'      => $name,
			)
		);
	}

	/**
	 * Store contact details from the Store API customer update.
	 *
	 * @param WC_Customer     $customer Customer object.
	 * @param WP_REST_Request $request  Store API request.
	 * @return void
	 */
	public static function capture_from_store_api_customer( $customer, $request = null ) {
		if ( ! self::enabled() || ! is_object( $customer ) || ! method_exists( $customer, 'get_billing_email' ) ) {
			return;
		}
		$step      = Checkflow_Bumps::checkout_step();
		$funnel    = Checkflow_Resolver::funnel();
		$funnel_id = $funnel ? (int) $funnel->id : 0;
		if ( ! $funnel_id && function_exists( 'WC' ) && WC()->session ) {
			$funnel_id = (int) WC()->session->get( 'checkflow_funnel_id', 0 );
		}
		self::capture(
			array(
				'funnel_id' => $funnel_id,
				'step_id'   => $step ? (int) $step->id : 0,
				'email'     => (string) $customer->get_billing_email(),
				'phone'     => method_exists( $customer, 'get_billing_phone' ) ? (string) $customer->get_billing_phone() : '',
				'name'      => method_exists( $customer, 'get_billing_first_name' ) ? (string) $customer->get_billing_first_name() : '',
			)
		);
	}

	/**
	 * Upsert the recovery row for this visitor session.
	 *
	 * @param array $args Optional funnel_id, step_id, email, phone, name.
	 * @return void
	 */
	public static function capture( $args = array() ) {
		global $wpdb;
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}

		$session = checkflow_sid();
		$table   = Checkflow_Schema::table( 'recoveries' );
		$items        = array();
		$offer_prices = array();
		if ( function_exists( 'WC' ) && WC()->session ) {
			$offer_prices = (array) WC()->session->get( 'checkflow_offer_prices', array() );
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			$product_id  = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
			$offer_price = isset( $item['checkflow_offer_price'] ) ? $item['checkflow_offer_price'] : '';
			if ( '' === $offer_price && isset( $offer_prices[ $product_id ] ) ) {
				$offer_price = $offer_prices[ $product_id ];
			}
			$items[] = array(
				'product_id'   => $product_id,
				'variation_id' => isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0,
				'quantity'     => isset( $item['quantity'] ) ? (float) $item['quantity'] : 1,
				'variation'    => isset( $item['variation'] ) ? (array) $item['variation'] : array(),
				'meta'         => array(
					'checkflow_bump'        => isset( $item['checkflow_bump'] ) ? $item['checkflow_bump'] : '',
					'checkflow_bump_price'  => isset( $item['checkflow_bump_price'] ) ? $item['checkflow_bump_price'] : '',
					'checkflow_offer'       => isset( $item['checkflow_offer'] ) ? $item['checkflow_offer'] : '',
					'checkflow_offer_price' => $offer_price,
				),
			);
		}
		if ( ! $items ) {
			return;
		}

		$email = isset( $args['email'] ) ? sanitize_email( $args['email'] ) : '';
		$phone = isset( $args['phone'] ) ? checkflow_normalize_phone( $args['phone'], checkflow_setting( 'default_country', '' ) ) : '';
		$name  = isset( $args['name'] ) ? sanitize_text_field( $args['name'] ) : '';

		if ( '' === $email && is_user_logged_in() ) {
			$user  = wp_get_current_user();
			$email = sanitize_email( $user->user_email );
			$name  = $name ? $name : sanitize_text_field( $user->display_name );
			$phone = $phone ? $phone : (string) get_user_meta( $user->ID, 'checkflow_phone', true );
		}

		$total     = (float) WC()->cart->get_total( 'edit' );
		$token     = self::token( $session );
		$cart_json = wp_json_encode( array( 'items' => $items ) );

		// One row per visitor session. A row reopens when the same visitor
		// abandons a different cart later, so the status can never silence that
		// shopper for the life of the cookie. Re-capturing the very cart the
		// resume link just restored (the checkout view behind the redirect) is
		// not a new abandonment: keep the resumed status and reminder history.
		$existing     = $wpdb->get_row( $wpdb->prepare( "SELECT status, cart FROM {$table} WHERE session_id = %s", $session ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$keep_resumed = $existing && 'resumed' === $existing->status && (string) $existing->cart === $cart_json;
		$lifecycle    = $keep_resumed
			? 'status = status, attempts = attempts, reminded_at = reminded_at,'
			: "attempts = IF(status IN ('converted', 'resumed'), 0, attempts),
					reminded_at = IF(status IN ('converted', 'resumed'), NULL, reminded_at),
					status = IF(status IN ('converted', 'resumed'), 'open', status),";

		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (session_id, funnel_id, step_id, email, phone, name, cart, total, status, channel, updated_at, token)
				 VALUES (%s, %d, %d, %s, %s, %s, %s, %f, 'open', '', %s, %s)
				 ON DUPLICATE KEY UPDATE
					funnel_id = VALUES(funnel_id),
					step_id = VALUES(step_id),
					email = IF(VALUES(email) <> '', VALUES(email), email),
					phone = IF(VALUES(phone) <> '', VALUES(phone), phone),
					name = IF(VALUES(name) <> '', VALUES(name), name),
					{$lifecycle}
					cart = VALUES(cart),
					total = VALUES(total),
					token = VALUES(token),
					updated_at = VALUES(updated_at)",
				$session,
				isset( $args['funnel_id'] ) ? (int) $args['funnel_id'] : 0,
				isset( $args['step_id'] ) ? (int) $args['step_id'] : 0,
				$email,
				$phone,
				$name,
				$cart_json,
				$total,
				gmdate( 'Y-m-d H:i:s' ),
				$token
			)
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $result ) {
			checkflow_log( 'Abandoned checkout capture failed: ' . $wpdb->last_error, 'error' );
		}
	}

	/**
	 * Per-session token used to authorise a resume link.
	 *
	 * @param string $session Session id.
	 * @return string
	 */
	protected static function token( $session ) {
		return substr( hash_hmac( 'sha256', 'resume|' . $session, wp_salt( 'auth' ) ), 0, 40 );
	}

	/**
	 * Per-session token used to authorise an unsubscribe link.
	 *
	 * @param string $session Session id.
	 * @return string
	 */
	protected static function unsubscribe_token( $session ) {
		return substr( hash_hmac( 'sha256', 'unsubscribe|' . $session, wp_salt( 'auth' ) ), 0, 40 );
	}

	/**
	 * Signed link that stops reminders for one recovery row.
	 *
	 * @param object $row Recovery row with id and session_id.
	 * @return string
	 */
	public static function unsubscribe_url( $row ) {
		return add_query_arg(
			array(
				'cf_unsub' => (int) $row->id,
				't'        => self::unsubscribe_token( (string) $row->session_id ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Whether the reminder carrying a link was sent inside the validity window.
	 *
	 * `reminded_at` is the UTC timestamp written when the reminder goes out, so
	 * it is the link's age: a row captured long ago but reminded today still
	 * works, and one reminded a week ago does not.
	 *
	 * @param string|null $reminded_at UTC timestamp, or null when never sent.
	 * @return bool
	 */
	public static function link_is_fresh( $reminded_at ) {
		$ttl = (int) apply_filters( 'checkflow_resume_link_ttl', self::LINK_TTL );
		if ( $ttl <= 0 || ! $reminded_at || '0000-00-00 00:00:00' === $reminded_at ) {
			return false;
		}
		// UTC datetimes sort lexically, so no date parsing is needed.
		return (string) $reminded_at >= gmdate( 'Y-m-d H:i:s', time() - $ttl );
	}

	/**
	 * Whether a resume link can be used right now.
	 *
	 * The same link can be opened again inside its window (for example after a
	 * closed tab or a cleared cart), but never after the cart converted or the
	 * shopper unsubscribed. Expiry is measured from the reminder, so reuse
	 * does not extend it.
	 *
	 * @param object|null $row   Recovery row.
	 * @param string      $token Submitted token.
	 * @return bool
	 */
	public static function resume_link_is_valid( $row, $token ) {
		$token = (string) $token;
		if ( ! $row || '' === $token || empty( $row->token ) ) {
			return false;
		}
		if ( ! hash_equals( (string) $row->token, $token ) ) {
			return false;
		}
		if ( ! self::link_is_fresh( isset( $row->reminded_at ) ? $row->reminded_at : null ) ) {
			return false;
		}
		$status = isset( $row->status ) ? (string) $row->status : '';
		return ! in_array( $status, array( 'converted', 'unsubscribed' ), true );
	}

	/**
	 * Whether an unsubscribe link is valid for a recovery row.
	 *
	 * Unsubscribe links do not expire with the resume window, so a shopper can
	 * stop reminders from an older message too.
	 *
	 * @param object|null $row   Recovery row.
	 * @param string      $token Submitted token.
	 * @return bool
	 */
	public static function unsubscribe_link_is_valid( $row, $token ) {
		$token = (string) $token;
		if ( ! $row || '' === $token || empty( $row->session_id ) ) {
			return false;
		}
		return hash_equals( self::unsubscribe_token( (string) $row->session_id ), $token );
	}

	/**
	 * Fill the resume token for rows captured before the column was added.
	 *
	 * @return void
	 */
	public static function backfill_tokens() {
		global $wpdb;
		$table = Checkflow_Schema::table( 'recoveries' );
		$rows  = $wpdb->get_results( "SELECT id, session_id FROM {$table} WHERE token = '' LIMIT 1000" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $row ) {
			$wpdb->update(
				$table,
				array( 'token' => self::token( $row->session_id ) ),
				array( 'id' => (int) $row->id ),
				array( '%s' ),
				array( '%d' )
			);
		}
	}

	/**
	 * Delete recovery rows past the retention window.
	 *
	 * Each row holds the billing name, email and phone typed at checkout plus a
	 * cart snapshot, so it is deleted after the configured period instead of
	 * living as long as the store does. `updated_at` is written in UTC, matching
	 * the cutoff.
	 *
	 * @return void
	 */
	public static function cleanup() {
		global $wpdb;
		$days  = max( 1, (int) checkflow_setting( 'recovery_retention_days', 30 ) );
		$table = Checkflow_Schema::table( 'recoveries' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE updated_at < %s", gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Send reminders for carts that have been idle long enough.
	 *
	 * @return void
	 */
	public static function scan() {
		if ( ! self::enabled() ) {
			return;
		}
		global $wpdb;
		$table   = Checkflow_Schema::table( 'recoveries' );
		$delay   = max( 5, (int) checkflow_setting( 'recovery_delay', 60 ) );
		$max     = max( 1, min( 5, (int) checkflow_setting( 'recovery_max', 1 ) ) );
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - ( $delay * MINUTE_IN_SECONDS ) );
		$channel = (string) checkflow_setting( 'recovery_channel', 'email' );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE status = 'open' AND attempts < %d AND updated_at <= %s AND total > 0
				   AND ( email <> '' OR phone <> '' )
				   AND ( reminded_at IS NULL OR reminded_at <= %s )
				 ORDER BY updated_at ASC LIMIT 25",
				$max,
				$cutoff,
				$cutoff
			)
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( (array) $rows as $row ) {
			$sent = self::send( $row, $channel );
			if ( ! $sent ) {
				continue;
			}
			$wpdb->update(
				$table,
				array(
					'attempts'   => (int) $row->attempts + 1,
					'reminded_at' => gmdate( 'Y-m-d H:i:s' ),
					'channel'    => $sent,
				),
				array( 'id' => (int) $row->id ),
				array( '%d', '%s', '%s' ),
				array( '%d' )
			);
		}
	}

	/**
	 * Send one reminder.
	 *
	 * @param object $row     Recovery row.
	 * @param string $channel email|sms|both.
	 * @return string Channel actually used, or '' when nothing was sent.
	 */
	protected static function send( $row, $channel ) {
		$resume = add_query_arg(
			array(
				'cf_resume' => (int) $row->id,
				't'         => $row->token,
			),
			home_url( '/' )
		);

		$cart = checkflow_json_decode( $row->cart );
		$names = array();
		if ( ! empty( $cart['items'] ) ) {
			foreach ( $cart['items'] as $item ) {
				$product = wc_get_product( isset( $item['product_id'] ) ? (int) $item['product_id'] : 0 );
				if ( $product ) {
					$names[] = $product->get_name() . ' × ' . ( isset( $item['quantity'] ) ? (int) $item['quantity'] : 1 );
				}
			}
		}

		$unsubscribe = self::unsubscribe_url( $row );
		$tokens      = array(
			'{{name}}'        => $row->name ? $row->name : __( 'there', 'checkflow' ),
			'{{cart}}'        => implode( ', ', $names ),
			'{{total}}'       => wp_strip_all_tags( checkflow_price( (float) $row->total ) ),
			'{{link}}'        => $resume,
			'{{unsubscribe}}' => $unsubscribe,
			'{{site}}'        => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		);

		$used    = '';
		$want    = 'sms' === $channel ? array( 'sms' ) : ( 'both' === $channel ? array( 'email', 'sms' ) : array( 'email' ) );

		if ( in_array( 'email', $want, true ) && is_email( $row->email ) ) {
			$subject = strtr( (string) checkflow_setting( 'recovery_subject', __( 'Your {site} cart is still here', 'checkflow' ) ), $tokens );
			$subject = str_replace( '{site}', $tokens['{{site}}'], $subject );
			$body    = strtr( (string) checkflow_setting( 'recovery_message', __( "Hi {{name}},\n\nYou left {{cart}} ({{total}}) in your cart at {{site}}.\n\nPick up where you left off: {{link}}", 'checkflow' ) ), $tokens );
			$body    = str_replace( array( '{site}', '{cart}', '{total}', '{link}' ), array( $tokens['{{site}}'], $tokens['{{cart}}'], $tokens['{{total}}'], $tokens['{{link}}'] ), $body );
			if ( false === strpos( $body, $unsubscribe ) ) {
				/* translators: %s: unsubscribe link. */
				$body .= "\n\n" . sprintf( __( 'Unsubscribe from cart reminders: %s', 'checkflow' ), $unsubscribe );
			}

			$sent = wp_mail( $row->email, $subject, $body );
			if ( $sent ) {
				$used = 'email';
				checkflow_log( 'Recovery email sent to ' . $row->email . ' for session ' . $row->session_id, 'info' );
			} else {
				checkflow_log( 'Recovery email failed for ' . $row->email, 'error' );
			}
		}

		if ( in_array( 'sms', $want, true ) && $row->phone && 'log' !== checkflow_setting( 'sms_gateway', 'log' ) ) {
			$message = strtr( (string) checkflow_setting( 'recovery_sms', __( '{{site}}: your cart ({{total}}) is saved. Continue here: {{link}}', 'checkflow' ) ), $tokens );
			$message = str_replace( array( '{site}', '{cart}', '{total}', '{link}' ), array( $tokens['{{site}}'], $tokens['{{cart}}'], $tokens['{{total}}'], $tokens['{{link}}'] ), $message );
			if ( false === strpos( $message, $unsubscribe ) ) {
				/* translators: %s: unsubscribe link. */
				$message .= ' ' . sprintf( __( 'Stop: %s', 'checkflow' ), $unsubscribe );
			}
			$result  = Checkflow_Sms::send( $row->phone, $message, array( 'recovery' => $row->id ) );
			if ( ! is_wp_error( $result ) ) {
				$used = $used ? 'both' : 'sms';
			} else {
				checkflow_log( 'Recovery SMS failed for ' . $row->phone . ': ' . $result->get_error_message(), 'error' );
			}
		}

		return $used;
	}

	/**
	 * Stop reminders when a shopper follows an unsubscribe link.
	 *
	 * @return void
	 */
	public static function maybe_unsubscribe() {
		if ( ! self::enabled() || empty( $_GET['cf_unsub'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Unsubscribe links carry a signed token checked below.
			return;
		}
		$id    = (int) $_GET['cf_unsub']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Unsubscribe links carry a signed token checked below.
		$token = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Unsubscribe links carry a signed token checked below.
		if ( self::process_unsubscribe( $id, $token ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
	}

	/**
	 * Mark a recovery row as unsubscribed.
	 *
	 * @param int    $id    Recovery row id.
	 * @param string $token Unsubscribe token.
	 * @return bool True when the token matched the row.
	 */
	public static function process_unsubscribe( $id, $token ) {
		global $wpdb;
		$table = Checkflow_Schema::table( 'recoveries' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! self::unsubscribe_link_is_valid( $row, $token ) ) {
			return false;
		}
		if ( 'unsubscribed' === (string) $row->status ) {
			return true;
		}
		$wpdb->update(
			$table,
			array( 'status' => 'unsubscribed' ),
			array( 'id' => (int) $row->id ),
			array( '%s' ),
			array( '%d' )
		);
		do_action( 'checkflow_recovery_unsubscribed', (int) $row->id, $row );
		return true;
	}

	/**
	 * Restore the cart snapshot from a recovery row.
	 *
	 * Keep the offer and bump metadata so the cart line still carries its
	 * Checkflow identity, and rebuild the session price map so pre-purchase
	 * offer prices survive the restore.
	 *
	 * @param object $row Recovery row.
	 * @return bool True when at least one line was restored.
	 */
	public static function restore_cart( $row ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || empty( $row->cart ) ) {
			return false;
		}
		$cart = checkflow_json_decode( $row->cart );
		if ( empty( $cart['items'] ) || ! is_array( $cart['items'] ) ) {
			return false;
		}

		$restore = array();
		$prices  = array();
		foreach ( $cart['items'] as $item ) {
			$product_id   = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
			$variation_id = isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
			if ( ! $product_id || ! wc_get_product( $variation_id ? $variation_id : $product_id ) ) {
				continue;
			}
			$saved = isset( $item['meta'] ) && is_array( $item['meta'] ) ? $item['meta'] : array();
			$meta  = array();
			if ( ! empty( $saved['checkflow_bump'] ) ) {
				$meta['checkflow_bump']       = sanitize_key( $saved['checkflow_bump'] );
				$meta['checkflow_bump_price'] = isset( $saved['checkflow_bump_price'] ) ? $saved['checkflow_bump_price'] : '';
			}
			if ( ! empty( $saved['checkflow_offer'] ) ) {
				$meta['checkflow_offer'] = sanitize_key( $saved['checkflow_offer'] );
				if ( isset( $saved['checkflow_offer_price'] ) && '' !== $saved['checkflow_offer_price'] && is_numeric( $saved['checkflow_offer_price'] ) ) {
					$price                         = (float) $saved['checkflow_offer_price'];
					$meta['checkflow_offer_price'] = $price;
					$prices[ $product_id ]        = $price;
				}
			}
			$restore[] = array(
				'product_id'   => $product_id,
				'variation_id' => $variation_id,
				'quantity'     => isset( $item['quantity'] ) ? $item['quantity'] : 1,
				'variation'    => isset( $item['variation'] ) ? (array) $item['variation'] : array(),
				'meta'         => $meta,
			);
		}
		if ( ! $restore ) {
			return false;
		}

		WC()->cart->empty_cart();
		$added = false;
		foreach ( $restore as $line ) {
			$key = WC()->cart->add_to_cart(
				$line['product_id'],
				$line['quantity'],
				$line['variation_id'],
				$line['variation'],
				$line['meta']
			);
			if ( $key ) {
				$added = true;
			}
		}
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'checkflow_offer_prices', $prices );
		}
		WC()->cart->calculate_totals();
		return $added;
	}

	/**
	 * Restore a cart from a resume link.
	 *
	 * @return void
	 */
	public static function maybe_resume() {
		if ( ! self::enabled() || empty( $_GET['cf_resume'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Resume links carry a signed token checked below.
			return;
		}
		global $wpdb;
		$id    = (int) $_GET['cf_resume']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Resume links carry a signed token checked below.
		$token = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Resume links carry a signed token checked below.
		$table = Checkflow_Schema::table( 'recoveries' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! self::resume_link_is_valid( $row, $token ) ) {
			return;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		$already_resumed = 'resumed' === (string) $row->status;
		if ( ! self::restore_cart( $row ) ) {
			return;
		}

		// Keep the visitor on the same A/B variant they saw before.
		checkflow_set_cookie( 'checkflow_sid', $row->session_id, 30 );

		$wpdb->update( $table, array( 'status' => 'resumed' ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
		if ( ! $already_resumed ) {
			Checkflow_Events::record( 'recovery_opened', array( 'funnel_id' => (int) $row->funnel_id, 'step_id' => (int) $row->step_id ) );
		}

		$target = '';
		$funnel = (int) $row->funnel_id ? Checkflow_Repository::get( (int) $row->funnel_id ) : null;
		if ( $funnel ) {
			$step   = (int) $row->step_id ? Checkflow_Repository::get_step( (int) $row->step_id ) : null;
			$target = $step ? $step->url() : $funnel->url( 'checkout' );
		}
		wp_safe_redirect( $target ? $target : ( function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/' ) ) );
		exit;
	}

	/**
	 * Mark the visitor's recovery row as converted.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function mark_converted( $order_id ) {
		if ( ! self::enabled() ) {
			return;
		}
		$session = checkflow_sid();
		if ( ! $session ) {
			return;
		}
		global $wpdb;
		$table = Checkflow_Schema::table( 'recoveries' );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'converted', recovered_order_id = %d WHERE session_id = %s AND status <> 'converted'",
				(int) $order_id,
				$session
			)
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
