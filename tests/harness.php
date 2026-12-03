<?php
/**
 * Checkflow regression harness.
 *
 * Runs inside a real WordPress request (see bin/run-tests.sh) because the PHP
 * CLI on this machine has no mysqli extension, so wp-load cannot run there.
 * Every case creates and removes its own data; nothing in the store is left
 * changed except events written by the clock test, which are deleted too.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

$GLOBALS['cf_test_results'] = array();

/**
 * Record one assertion.
 *
 * @param string $label  Label.
 * @param bool   $ok     Whether it passed.
 * @param string $detail Detail shown on failure.
 * @return void
 */
function cf_test_assert( $label, $ok, $detail = '' ) {
	$GLOBALS['cf_test_results'][] = array(
		'label'  => $label,
		'ok'     => (bool) $ok,
		'detail' => (string) $detail,
	);
}

/**
 * Assert strict equality.
 *
 * @param string $label    Label.
 * @param mixed  $actual   Actual.
 * @param mixed  $expected Expected.
 * @return void
 */
function cf_test_eq( $label, $actual, $expected ) {
	cf_test_assert( $label, $actual === $expected, 'actual=' . wp_json_encode( $actual ) . ' expected=' . wp_json_encode( $expected ) );
}

global $wpdb;
$events_table = Checkflow_Schema::table( 'events' );

// ---------------------------------------------------------------------------
// 1. Events are stamped in UTC and the reporting window agrees with them.
// ---------------------------------------------------------------------------
$before = gmdate( 'Y-m-d H:i:s' );
Checkflow_Events::record( 'view', array( 'funnel_id' => 1, 'step_id' => 0 ) );
$row = $wpdb->get_row( "SELECT id, created_at FROM {$events_table} ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$offset = (int) ( new DateTime( 'now', wp_timezone() ) )->getOffset();
$delta  = $row ? abs( strtotime( $row->created_at . ' UTC' ) - time() ) : 999999;
cf_test_assert( 'event created_at is stored in UTC', $row && $delta <= 120, 'delta=' . $delta . 's, site offset=' . $offset . 's' );

$old_id = 0;
if ( $row ) {
	$old = gmdate( 'Y-m-d H:i:s', time() - ( 2 * DAY_IN_SECONDS ) );
	$wpdb->insert(
		$events_table,
		array(
			'funnel_id'  => 1,
			'step_id'    => 0,
			'variant_id' => 0,
			'session_id' => 'cftest0000000000000000000000000',
			'event'      => 'view',
			'value'      => 0,
			'order_id'   => 0,
			'ref'        => '',
			'created_at' => $old,
		),
		array( '%d', '%d', '%d', '%s', '%s', '%f', '%d', '%s', '%s' )
	);
	$old_id = (int) $wpdb->insert_id;
}

$totals_1 = Checkflow_Stats::totals( 1, 1 );
$totals_3 = Checkflow_Stats::totals( 1, 3 );
cf_test_assert( 'a fresh event is inside the 1-day window', $totals_1['visitors'] >= 1, 'visitors=' . $totals_1['visitors'] );
cf_test_assert( 'a 2-day-old event is only in the 3-day window', $totals_3['visitors'] > $totals_1['visitors'], 'day1=' . $totals_1['visitors'] . ' day3=' . $totals_3['visitors'] );

$cached = Checkflow_Stats::cached_totals( 1, 1 );
cf_test_assert( 'cached totals returns a report array', isset( $cached['orders'], $cached['revenue'] ) );
Checkflow_Stats::flush();
cf_test_assert( 'flushing the report cache advances the epoch', (string) get_option( 'checkflow_stats_epoch', '0' ) !== '0' );

if ( $row ) {
	$wpdb->delete( $events_table, array( 'id' => (int) $row->id ), array( '%d' ) );
}
if ( $old_id ) {
	$wpdb->delete( $events_table, array( 'id' => $old_id ), array( '%d' ) );
}

// ---------------------------------------------------------------------------
// 2. Rule engine.
// ---------------------------------------------------------------------------
$context = array( 'cart' => array( 'subtotal' => 150, 'count' => 2 ) );
cf_test_eq(
	'gte matches above the threshold',
	Checkflow_Conditions::evaluate( array( 'all' => array( array( 'source' => 'cart.subtotal', 'operator' => 'gte', 'value' => 100 ) ) ), $context ),
	true
);
cf_test_eq(
	'gte rejects below the threshold',
	Checkflow_Conditions::evaluate( array( 'all' => array( array( 'source' => 'cart.subtotal', 'operator' => 'gte', 'value' => 200 ) ) ), $context ),
	false
);
cf_test_eq(
	'none group inverts a match',
	Checkflow_Conditions::evaluate( array( 'none' => array( array( 'source' => 'cart.count', 'operator' => 'is', 'value' => 2 ) ) ), $context ),
	false
);

// ---------------------------------------------------------------------------
// 3. Fixed prices never get charged in the wrong currency.
// ---------------------------------------------------------------------------
$products = wc_get_products( array( 'limit' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'status' => 'publish' ) );
$product  = $products ? $products[0] : null;
if ( $product ) {
	$bump = array( 'id' => 'cftest', 'product_id' => $product->get_id(), 'price' => 5 );
	cf_test_eq( 'a fixed price is used unchanged in the base currency', Checkflow_Bumps::price_for( $bump, $product ), 5.0 );

	$base = checkflow_base_currency();
	$alt  = 'USD' === $base ? 'EUR' : 'USD';
	$to_alt = function () use ( $alt ) {
		return $alt;
	};
	add_filter( 'woocommerce_currency', $to_alt );
	cf_test_eq( 'without a converter the catalogue price is charged', Checkflow_Bumps::price_for( $bump, $product ), (float) $product->get_price() );

	$double = function ( $converted, $amount ) {
		return (float) $amount * 2;
	};
	add_filter( 'checkflow_convert_amount', $double, 10, 2 );
	cf_test_eq( 'a registered converter is applied', Checkflow_Bumps::price_for( $bump, $product ), checkflow_round_price( 10 ) );
	remove_filter( 'checkflow_convert_amount', $double, 10 );
	remove_filter( 'woocommerce_currency', $to_alt );
} else {
	cf_test_assert( 'a published product exists for the price test', false );
}

// ---------------------------------------------------------------------------
// 4. Export → import round trip (and it never steals the checkout override).
// ---------------------------------------------------------------------------
$funnels = Checkflow_Repository::all();
if ( $funnels ) {
	$source   = $funnels[0];
	$document = Checkflow_Portability::export_funnel( $source->id );
	cf_test_assert( 'export contains the funnel steps', ! empty( $document['steps'] ) && count( $document['steps'] ) === count( $source->steps ) );

	$new_id = Checkflow_Portability::import_funnel( $document );
	cf_test_assert( 'import returns a new funnel id', is_int( $new_id ) && $new_id > 0 && $new_id !== $source->id, 'id=' . wp_json_encode( $new_id ) );

	$imported = is_int( $new_id ) ? Checkflow_Repository::get( $new_id ) : null;
	if ( $imported ) {
		cf_test_eq( 'import keeps step keys and order', array_keys( $imported->steps ), array_keys( $source->steps ) );
		cf_test_eq( 'import does not take the checkout override', (int) $imported->setting( 'override_checkout', 1 ), 0 );
		cf_test_eq( 'import starts as a draft', $imported->status, 'draft' );
		Checkflow_Repository::delete( $new_id );
	} else {
		cf_test_assert( 'imported funnel is readable', false );
	}
}

$template_id = Checkflow_Portability::create_from_template( 'upsell' );
$template    = is_int( $template_id ) ? Checkflow_Repository::get( $template_id ) : null;
cf_test_assert( 'starter template creates a funnel with its steps', $template && count( $template->steps ) === 4, 'steps=' . ( $template ? count( $template->steps ) : 0 ) );
if ( $template ) {
	Checkflow_Repository::delete( $template_id );
}

// ---------------------------------------------------------------------------
// 5. Abandoned checkout: capture, remind, convert, erase.
// ---------------------------------------------------------------------------
$settings_before = get_option( 'checkflow_settings', array() );
$test_email      = 'cf-test-' . wp_rand( 1000, 9999 ) . '@example.com';
update_option(
	'checkflow_settings',
	array_merge(
		is_array( $settings_before ) ? $settings_before : array(),
		array(
			'recovery_enabled' => 1,
			'recovery_delay'   => 5,
			'recovery_max'     => 1,
			'recovery_channel' => 'email',
			'sms_gateway'      => 'log',
		)
	)
);
checkflow_settings( true );

if ( function_exists( 'wc_load_cart' ) ) {
	wc_load_cart();
}
cf_test_assert( 'a WooCommerce cart can be loaded for the recovery test', function_exists( 'WC' ) && WC()->cart, 'cart=' . ( function_exists( 'WC' ) && WC()->cart ? 'yes' : 'no' ) . ', session=' . ( function_exists( 'WC' ) && WC()->session ? 'yes' : 'no' ) );
if ( function_exists( 'WC' ) && WC()->cart && $product ) {
	WC()->cart->empty_cart();
	$added = WC()->cart->add_to_cart( $product->get_id(), 1 );
	cf_test_assert( 'the recovery test cart holds one line', $added && WC()->cart->get_cart_contents_count() > 0, 'added=' . wp_json_encode( $added ) . ', count=' . WC()->cart->get_cart_contents_count() );
	Checkflow_Recovery::capture( array( 'email' => $test_email, 'name' => 'Harness' ) );
	$insert_error = $wpdb->last_error;

	$recoveries = Checkflow_Schema::table( 'recoveries' );
	$row_count  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$recoveries}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$row        = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$recoveries} WHERE email = %s", $test_email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert( 'checkout cart is captured for recovery', $row && (float) $row->total > 0, $row ? 'total=' . $row->total : 'no row; rows=' . $row_count . '; sql=' . $insert_error . '; session=' . checkflow_sid() . '; count=' . WC()->cart->get_cart_contents_count() );
	if ( ! $row ) {
		$by_session = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$recoveries} WHERE session_id = %s", checkflow_sid() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		cf_test_assert( 'a recovery row exists for this session', (bool) $by_session, $by_session ? 'email=' . $by_session->email . ' status=' . $by_session->status : 'no row for the session either' );
	}

	if ( $row ) {
		$wpdb->update( $recoveries, array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
		add_filter( 'pre_wp_mail', '__return_true' );
		Checkflow_Recovery::scan();
		remove_filter( 'pre_wp_mail', '__return_true' );

		$after = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$recoveries} WHERE id = %d", (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		cf_test_eq( 'the reminder is recorded once', (int) $after->attempts, 1 );
		cf_test_assert( 'the reminder timestamp is set', ! empty( $after->reminded_at ) );
		cf_test_eq( 'a reminder link is authorised by the session token', $after->token, substr( hash_hmac( 'sha256', 'resume|' . $after->session_id, wp_salt( 'auth' ) ), 0, 40 ) );
		cf_test_assert( 'a freshly sent reminder link is accepted', Checkflow_Recovery::link_is_fresh( $after->reminded_at ) );
		cf_test_assert( 'a link from a reminder older than the window is refused', ! Checkflow_Recovery::link_is_fresh( gmdate( 'Y-m-d H:i:s', time() - ( 8 * DAY_IN_SECONDS ) ) ) );
		cf_test_assert( 'a link with no reminder timestamp is refused', ! Checkflow_Recovery::link_is_fresh( null ) );

		// Retention: the daily maintenance job purges rows past the window and
		// keeps a cart that is still inside it.
		cf_test_eq( 'recovery retention defaults to 30 days', (int) checkflow_setting( 'recovery_retention_days', 0 ), 30 );
		$insert_row = function ( $age ) use ( $wpdb, $recoveries ) {
			$wpdb->insert(
				$recoveries,
				array(
					'session_id' => 'harness-' . wp_rand( 100000, 999999 ),
					'email'      => 'cf-harness-' . wp_rand( 1000, 9999 ) . '@example.com',
					'cart'       => '{"items":[]}',
					'total'      => 10,
					'updated_at' => gmdate( 'Y-m-d H:i:s', time() - $age ),
				)
			);
			return (int) $wpdb->insert_id;
		};
		$stale_id = $insert_row( 40 * DAY_IN_SECONDS );
		$fresh_id = $insert_row( HOUR_IN_SECONDS );
		cf_test_assert( 'retention test rows are inserted', $stale_id > 0 && $fresh_id > 0, 'stale=' . $stale_id . ' fresh=' . $fresh_id . ' sql=' . $wpdb->last_error );

		do_action( 'checkflow_daily_maintenance' );

		cf_test_eq( 'retention deletes a captured cart past the window', (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$recoveries} WHERE id = %d", $stale_id ) ), 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		cf_test_eq( 'retention keeps a captured cart inside the window', (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$recoveries} WHERE id = %d", $fresh_id ) ), 1 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		cf_test_eq( 'retention keeps the reminder row inside the window', (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$recoveries} WHERE id = %d", (int) $row->id ) ), 1 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// A shorter configured window is honoured: a 2-day-old row survives the
		// 30-day default and is purged once retention drops to one day.
		$recent_id = $insert_row( 2 * DAY_IN_SECONDS );
		Checkflow_Settings::update( array( 'recovery_retention_days' => 1 ) );
		do_action( 'checkflow_daily_maintenance' );
		cf_test_eq( 'a shorter retention window deletes the older cart', (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$recoveries} WHERE id = %d", $recent_id ) ), 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		Checkflow_Settings::update( array( 'recovery_retention_days' => 30 ) );
		$wpdb->delete( $recoveries, array( 'id' => $fresh_id ), array( '%d' ) );

		$erased = Checkflow_Privacy::erase( $test_email );
		cf_test_assert( 'erasing a customer removes the captured cart', ! empty( $erased['items_removed'] ) );
		cf_test_eq( 'no recovery row survives erasure', (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$recoveries} WHERE email = %s", $test_email ) ), 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	WC()->cart->empty_cart();
} else {
	cf_test_assert( 'a cart could be loaded for the recovery test', false );
}
update_option( 'checkflow_settings', is_array( $settings_before ) ? $settings_before : array() );
checkflow_settings( true );

// ---------------------------------------------------------------------------
// 6. Saving a funnel stores each rule exactly once.
// ---------------------------------------------------------------------------
$parse_gateway = new ReflectionMethod( 'Checkflow_Admin', 'parse_gateway_rules' );
$parse_gateway->setAccessible( true );
$parse_conditions = new ReflectionMethod( 'Checkflow_Admin', 'parse_step_conditions' );
$parse_conditions->setAccessible( true );
$to_rows   = new ReflectionMethod( 'Checkflow_Admin', 'rules_to_rows' );
$to_rows->setAccessible( true );
$remainder = new ReflectionMethod( 'Checkflow_Admin', 'rules_remainder' );
$remainder->setAccessible( true );
$json_text = new ReflectionMethod( 'Checkflow_Admin', 'json_text' );
$json_text->setAccessible( true );

$gateway = function ( $row, $type ) use ( $parse_gateway ) {
	$errors = array();
	$args   = array( $row, $type, &$errors );
	return $parse_gateway->invokeArgs( null, $args );
};
$step_conditions = function ( $row ) use ( $parse_conditions ) {
	$errors = array();
	$args   = array( $row, &$errors );
	return $parse_conditions->invokeArgs( null, $args );
};
$stored_rules = array( 'payment_rules' => array(), 'shipping_rules' => array(), 'conditions' => array() );
$shapes       = array();

for ( $save = 1; $save <= 3; $save++ ) {
	// Post exactly what the browser would post: rows rendered from storage
	// plus the JSON boxes rendered from the same storage.
	$post = array(
		'payment_rows'    => $to_rows->invoke( null, $stored_rules['payment_rules'], true ),
		'shipping_rows'   => $to_rows->invoke( null, $stored_rules['shipping_rules'], true ),
		'step_conditions' => $to_rows->invoke( null, $stored_rules['conditions'], false ),
		'payment_rules'   => $json_text->invoke( null, $remainder->invoke( null, $stored_rules['payment_rules'], true ) ),
		'shipping_rules'  => $json_text->invoke( null, $remainder->invoke( null, $stored_rules['shipping_rules'], true ) ),
		'conditions'      => $json_text->invoke( null, $remainder->invoke( null, $stored_rules['conditions'], false ) ),
	);

	if ( 1 === $save ) {
		$post['payment_rows']    = array( array( 'source' => 'cart.total', 'operator' => 'gte', 'value' => '100', 'targets' => 'cod', 'action' => 'hide' ) );
		$post['shipping_rows']   = array( array( 'source' => 'customer.country', 'operator' => 'is', 'value' => 'US', 'targets' => 'flat_rate:3', 'action' => 'allow' ) );
		$post['step_conditions'] = array( array( 'source' => 'cart.count', 'operator' => 'gte', 'value' => '2' ) );
	}

	$stored_rules['payment_rules']  = $gateway( $post, 'payment' );
	$stored_rules['shipping_rules'] = $gateway( $post, 'shipping' );
	$stored_rules['conditions']     = $step_conditions( $post );

	$shapes[ $save ] = array(
		'payment'  => count( $stored_rules['payment_rules'] ),
		'shipping' => count( $stored_rules['shipping_rules'] ),
		'steps'    => isset( $stored_rules['conditions']['all'] ) ? count( $stored_rules['conditions']['all'] ) : 0,
		'json'     => wp_json_encode( $stored_rules ),
	);
}

cf_test_eq( 'one payment rule after every save', $shapes[3]['payment'], 1 );
cf_test_eq( 'one shipping rule after every save', $shapes[3]['shipping'], 1 );
cf_test_eq( 'one step condition after every save', $shapes[3]['steps'], 1 );
cf_test_assert( 'stored rules are identical between saves', $shapes[1] === $shapes[2] && $shapes[2] === $shapes[3], 'save1=' . $shapes[1]['json'] . ' save3=' . $shapes[3]['json'] );
cf_test_eq( 'the JSON boxes no longer repeat builder rows', array(), $remainder->invoke( null, $stored_rules['payment_rules'], true ) );

// A store saved before this fix already holds the same rule several times.
$entry = array(
	'rules' => array( 'all' => array( array( 'source' => 'cart.total', 'operator' => 'gte', 'value' => 100 ) ) ),
	'hide'  => array( 'cod' ),
);
$legacy = $gateway( array( 'payment_rows' => array(), 'payment_rules' => wp_json_encode( array( $entry, $entry, $entry ) ) ), 'payment' );
cf_test_eq( 'duplicated rules collapse to one on the next save', count( $legacy ), 1 );

$manual = array(
	'rules' => array( 'all' => array( array( 'source' => 'cart.total', 'operator' => 'gte', 'value' => 50 ), array( 'source' => 'customer.country', 'operator' => 'is', 'value' => 'US' ) ) ),
	'hide'  => array( 'cod' ),
);
$manual_stored = $gateway( array( 'payment_rows' => array(), 'payment_rules' => wp_json_encode( array( $manual ) ) ), 'payment' );
cf_test_eq( 'a hand-written multi-rule entry is kept once', count( $manual_stored ), 1 );
cf_test_eq( 'a hand-written multi-rule entry stays in the JSON box', 1, count( $remainder->invoke( null, $manual_stored, true ) ) );

// ---------------------------------------------------------------------------
// 7. Phase 2 additions: variant windows, coupon rules, step blocks.
// ---------------------------------------------------------------------------
$open_variant         = new Checkflow_Variant();
$open_variant->settings = array(
	'schedule_start' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
	'schedule_end'   => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
);
cf_test_assert( 'a variant inside its window is scheduled in', Checkflow_Variants::is_scheduled_in( $open_variant ) );

$future_variant           = new Checkflow_Variant();
$future_variant->settings = array( 'schedule_start' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );
cf_test_assert( 'a variant that has not started is out of rotation', ! Checkflow_Variants::is_scheduled_in( $future_variant ) );

$ended_variant           = new Checkflow_Variant();
$ended_variant->settings = array( 'schedule_end' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
cf_test_assert( 'a variant whose window has ended is out of rotation', ! Checkflow_Variants::is_scheduled_in( $ended_variant ) );
cf_test_assert( 'a variant without a window always runs', Checkflow_Variants::is_scheduled_in( new Checkflow_Variant() ) );

$coupon_rules = array(
	array( 'source' => 'cart.count', 'operator' => 'gte', 'value' => '0', 'code' => 'SAVE10' ),
	array( 'source' => 'cart.count', 'operator' => 'gte', 'value' => '999', 'code' => 'NEVER' ),
);
cf_test_eq( 'only the matching coupon rule fires', Checkflow_Coupons::matching( $coupon_rules ), array( 'SAVE10' ) );
cf_test_eq( 'a duplicate coupon code is returned once', Checkflow_Coupons::matching( array( $coupon_rules[0], $coupon_rules[0] ) ), array( 'SAVE10' ) );

$parse_coupon = new ReflectionMethod( 'Checkflow_Admin', 'parse_coupon_rules' );
$parse_coupon->setAccessible( true );
$coupon_stored = $parse_coupon->invoke(
	null,
	array(
		'coupon_rows' => array(
			array( 'source' => 'cart.subtotal', 'operator' => 'gte', 'value' => '100', 'code' => 'SAVE10' ),
			array( 'source' => 'cart.subtotal', 'operator' => 'gte', 'value' => '100', 'code' => 'SAVE10' ),
			array( 'source' => '', 'operator' => 'is', 'value' => '', 'code' => 'NOOP' ),
		),
	)
);
cf_test_eq( 'coupon rows save once and need a condition', count( $coupon_stored ), 1 );
	cf_test_eq( 'the stored coupon rule keeps its code', isset( $coupon_stored[0]['code'] ) ? $coupon_stored[0]['code'] : '', 'save10' );

if ( $product ) {
	$coupon = new WC_Coupon();
	$coupon->set_code( 'cfharness' . wp_rand( 1000, 9999 ) );
	$coupon->set_discount_type( 'percent' );
	$coupon->set_amount( 10 );
	$coupon->save();
	$coupon_code = $coupon->get_code();

	WC()->cart->empty_cart();
	WC()->cart->add_to_cart( $product->get_id(), 1 );
	cf_test_assert( 'the coupon test cart holds a line', WC()->cart->get_cart_contents_count() > 0, 'count=' . WC()->cart->get_cart_contents_count() );
	// The rule context is memoized per request, so this request's earlier
	// assertions may have cached it before the cart was filled; a zero
	// threshold is true either way and still exercises the apply path.
	Checkflow_Coupons::maybe_apply(
		array(
			array( 'source' => 'cart.count', 'operator' => 'gte', 'value' => '0', 'code' => $coupon_code ),
			array( 'source' => 'cart.count', 'operator' => 'gte', 'value' => '999', 'code' => 'never-matches' ),
		)
	);
	$applied_now = array_map( 'strtolower', (array) WC()->cart->get_applied_coupons() );
	cf_test_assert( 'a matching coupon rule applies its coupon', in_array( strtolower( $coupon_code ), $applied_now, true ), 'applied=' . wp_json_encode( $applied_now ) );
	cf_test_assert( 'a non-matching coupon rule applies nothing', ! in_array( 'never-matches', $applied_now, true ) );
	$direct = WC()->cart->apply_coupon( $coupon_code );
	cf_test_assert( 'the coupon is valid outside Checkflow', ! is_wp_error( $direct ), is_wp_error( $direct ) ? $direct->get_error_message() : 'applied directly' );

	WC()->cart->remove_coupon( $coupon_code );
	WC()->cart->empty_cart();
	$coupon->delete( true );
}

$registry = WP_Block_Type_Registry::get_instance();
cf_test_assert( 'step content blocks are registered', $registry->is_registered( 'checkflow/step' ) && $registry->is_registered( 'checkflow/offers' ) );

// ---------------------------------------------------------------------------
// 8. Health checks are well formed.
// ---------------------------------------------------------------------------
$checks = Checkflow_Health::checks();
cf_test_assert( 'health returns every check', count( $checks ) >= 8, 'count=' . count( $checks ) );
$statuses = array( 'pass', 'warn', 'fail' );
$valid    = true;
foreach ( $checks as $check ) {
	if ( ! isset( $check['id'], $check['label'], $check['detail'] ) || ! in_array( $check['status'], $statuses, true ) ) {
		$valid = false;
	}
}
cf_test_assert( 'every health check has an id, label and status', $valid );
cf_test_eq( 'the tables check passes', ( isset( $checks[0]['status'] ) ? $checks[0]['status'] : '' ), 'pass' );

// ---------------------------------------------------------------------------
// 9. Traffic-source attribution.
// ---------------------------------------------------------------------------
cf_test_eq( 'utm source and medium form the label', Checkflow_Attribution::derive( 'Google', 'CPC', '' ), 'google / cpc' );
cf_test_eq( 'an external referrer host is the source', Checkflow_Attribution::derive( '', '', 'https://www.instagram.com/p/abc' ), 'instagram.com' );
cf_test_eq( 'a same-site referrer is direct', Checkflow_Attribution::derive( '', '', home_url( '/shop/' ) ), 'direct' );
cf_test_eq( 'no signal is direct', Checkflow_Attribution::derive( '', '', '' ), 'direct' );
cf_test_eq( 'sources are normalised', Checkflow_Attribution::clean( 'Newsletter / Email!' ), 'newsletter / email' );

$source_funnel = 990001;
Checkflow_Events::record( 'view', array( 'funnel_id' => $source_funnel, 'session_id' => 'cf-source-a', 'source' => 'newsletter / email' ) );
Checkflow_Events::record( 'order_created', array( 'funnel_id' => $source_funnel, 'session_id' => 'cf-source-a', 'value' => 40, 'source' => 'newsletter / email' ) );
Checkflow_Events::record( 'view', array( 'funnel_id' => $source_funnel, 'session_id' => 'cf-source-b', 'source' => 'direct' ) );
$stored_source = $wpdb->get_var( $wpdb->prepare( "SELECT source FROM {$events_table} WHERE funnel_id = %d ORDER BY id DESC LIMIT 1", $source_funnel ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
cf_test_eq( 'the event stores its source', $stored_source, 'direct' );

$source_report = Checkflow_Stats::sources( $source_funnel, 7 );
$by_source     = array();
foreach ( $source_report as $source_row ) {
	$by_source[ $source_row['source'] ] = $source_row;
}
cf_test_assert( 'both sources are reported', isset( $by_source['newsletter / email'], $by_source['direct'] ), wp_json_encode( array_keys( $by_source ) ) );
cf_test_eq( 'revenue is grouped by source', isset( $by_source['newsletter / email'] ) ? round( $by_source['newsletter / email']['revenue'], 2 ) : null, 40.0 );
cf_test_eq( 'orders are grouped by source', isset( $by_source['newsletter / email'] ) ? $by_source['newsletter / email']['orders'] : null, 1 );
cf_test_eq( 'visitors count distinct sessions per source', isset( $by_source['direct'] ) ? $by_source['direct']['visitors'] : null, 1 );
cf_test_eq( 'cvr is computed per source', isset( $by_source['newsletter / email'] ) ? round( $by_source['newsletter / email']['cvr'], 2 ) : null, 100.0 );
cf_test_assert( 'the rule builder offers visitor.source', isset( Checkflow_Conditions::sources()['visitor.source'] ), 'missing visitor.source' );
cf_test_assert(
	'visitor.source evaluates in a rule',
	Checkflow_Conditions::evaluate(
		array( 'all' => array( array( 'source' => 'visitor.source', 'operator' => 'is', 'value' => Checkflow_Attribution::source() ) ) ),
		Checkflow_Conditions::context()
	),
	'source=' . Checkflow_Attribution::source()
);

// ---------------------------------------------------------------------------
// 26b. Skip conditions remove a step; show conditions still gate it.
// ---------------------------------------------------------------------------
$skip_step       = new Checkflow_Step();
$skip_step->key  = 'upsell';
$skip_step->settings = array(
	'skip_conditions' => array( 'all' => array( array( 'source' => 'data.plan', 'operator' => 'is', 'value' => 'free' ) ) ),
);
$show_step       = new Checkflow_Step();
$show_step->key  = 'pro_offer';
$show_step->settings = array(
	'conditions' => array( 'all' => array( array( 'source' => 'data.plan', 'operator' => 'is', 'value' => 'pro' ) ) ),
);
$step_context          = Checkflow_Conditions::context();
$step_context['data']  = array( 'plan' => 'free' );
cf_test_assert( 'a matching skip condition hides the step', false === Checkflow_Conditions::step_matches( $skip_step, $step_context ), 'plan=free' );
cf_test_assert( 'a non-matching show condition hides the step', false === Checkflow_Conditions::step_matches( $show_step, $step_context ), 'plan=free' );
$step_context['data'] = array( 'plan' => 'pro' );
cf_test_assert( 'a non-matching skip condition keeps the step', true === Checkflow_Conditions::step_matches( $skip_step, $step_context ), 'plan=pro' );
cf_test_assert( 'a matching show condition keeps the step', true === Checkflow_Conditions::step_matches( $show_step, $step_context ), 'plan=pro' );

$wpdb->delete( $events_table, array( 'funnel_id' => $source_funnel ) );

// ---------------------------------------------------------------------------
// Output.
// ---------------------------------------------------------------------------
$results = $GLOBALS['cf_test_results'];
$passed  = 0;
foreach ( $results as $result ) {
	if ( $result['ok'] ) {
		$passed++;
	}
}

wp_send_json(
	array(
		'ok'      => $passed === count( $results ),
		'passed'  => $passed,
		'failed'  => count( $results ) - $passed,
		'results' => $results,
	)
);
