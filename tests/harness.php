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
		cf_test_eq( 'import does not take the cart override', (int) $imported->setting( 'override_cart', 1 ), 0 );
		cf_test_eq( 'import starts as a draft', $imported->status, 'draft' );
		Checkflow_Repository::delete( $new_id );
	} else {
		cf_test_assert( 'imported funnel is readable', false );
	}
}

$template_id = Checkflow_Portability::create_from_template( 'upsell' );
$template    = is_int( $template_id ) ? Checkflow_Repository::get( $template_id ) : null;
cf_test_assert( 'starter template creates a funnel with its steps', $template && count( $template->steps ) === 4, 'steps=' . ( $template ? count( $template->steps ) : 0 ) );
cf_test_assert( 'a checkout step keeps the secure-checkout footer', $template && Checkflow_Steps::shows_secure_footer( $template, $template->steps['checkout'] ) );
if ( $template ) {
	Checkflow_Repository::delete( $template_id );
}

$library = Checkflow_Portability::templates();
cf_test_assert( 'the template library has more than the three checkout starters', count( $library ) >= 6, 'templates=' . count( $library ) );
$library_ok = true;
foreach ( $library as $library_template ) {
	if ( ! is_array( $library_template ) || empty( $library_template['label'] ) || empty( $library_template['description'] ) || empty( $library_template['funnel'] ) || empty( $library_template['steps'] ) ) {
		$library_ok = false;
		break;
	}
	foreach ( $library_template['steps'] as $library_step ) {
		if ( ! is_array( $library_step ) || empty( $library_step['key'] ) || empty( $library_step['type'] ) ) {
			$library_ok = false;
			break 2;
		}
	}
}
cf_test_assert( 'every template has a label, description, funnel and keyed steps', $library_ok );

$lead_id = Checkflow_Portability::create_from_template( 'lead-capture' );
$lead    = is_int( $lead_id ) ? Checkflow_Repository::get( $lead_id ) : null;
cf_test_assert( 'the lead-capture template creates a landing form and a confirmation', $lead && isset( $lead->steps['landing'], $lead->steps['thankyou'] ) && 'landing' === $lead->steps['landing']->type );
cf_test_eq( 'the lead-capture form collects an email', $lead && isset( $lead->steps['landing']->settings['form_fields'][0]['name'] ) ? $lead->steps['landing']->settings['form_fields'][0]['name'] : '', 'email' );
$lead_branches = $lead ? Checkflow_Branches::branches( $lead->steps['landing'] ) : array();
cf_test_assert(
	'the lead-capture template emails every lead to the store admin',
	! empty( $lead_branches ) && (string) get_option( 'admin_email' ) === $lead_branches[0]['notify_email']
);
if ( $lead && isset( $lead->steps['landing'] ) ) {
	Checkflow_Branches::clear_failed_emails();
	$cf_mail_fail = static function () {
		do_action( 'wp_mail_failed', new WP_Error( 'cf_test_mail', 'SMTP rejected the message.' ) );
		return false;
	};
	add_filter( 'pre_wp_mail', $cf_mail_fail );
	$cf_notify = new ReflectionMethod( 'Checkflow_Branches', 'notify' );
	$cf_notify->setAccessible( true );
	$cf_sent = $cf_notify->invoke(
		null,
		array( 'notify_email' => 'lead-failure@example.com', 'rules' => array() ),
		$lead->steps['landing'],
		array( 'email' => 'lead-failure@example.com', 'name' => 'Failure Test' )
	);
	remove_filter( 'pre_wp_mail', $cf_mail_fail );
	$cf_failures = Checkflow_Branches::failed_emails();
	cf_test_assert( 'a rejected lead email returns unsent', false === $cf_sent );
	cf_test_assert(
		'a failed lead email is recorded with the lead data',
		1 === count( $cf_failures ) && 'lead-failure@example.com' === $cf_failures[0]['to'] && 'lead-failure@example.com' === $cf_failures[0]['data']['email']
	);
	cf_test_assert( 'the failure record explains why the email failed', ! empty( $cf_failures[0]['error'] ) && false !== strpos( $cf_failures[0]['error'], 'SMTP rejected' ) );
	Checkflow_Branches::clear_failed_emails();
}

$lead_thankyou = $lead ? Checkflow_Steps::default_content( $lead->steps['thankyou'], $lead, $lead->steps['thankyou']->settings, null ) : '';
cf_test_assert( 'a lead-capture thank-you does not report a missing order', false === strpos( $lead_thankyou, 'could not find that order' ), 'html=' . $lead_thankyou );
cf_test_assert( 'a lead-capture landing page hides the secure-checkout footer', $lead && ! Checkflow_Steps::shows_secure_footer( $lead, $lead->steps['landing'] ) );
if ( $lead ) {
	Checkflow_Repository::delete( $lead_id );
}

$library_pack = function ( $templates ) {
	$templates['harness-pack'] = array(
		'label'       => 'Harness pack',
		'description' => 'A template registered by a pack.',
		'funnel'      => array( 'name' => 'Harness pack', 'slug' => 'harness-pack', 'settings' => array( 'entry_step' => 'landing' ) ),
		'steps'       => array(
			array( 'key' => 'landing', 'type' => 'landing', 'title' => 'Harness landing', 'settings' => array() ),
		),
	);
	return $templates;
};
add_filter( 'checkflow_funnel_templates', $library_pack );
$pack_id = Checkflow_Portability::create_from_template( 'harness-pack' );
$pack    = is_int( $pack_id ) ? Checkflow_Repository::get( $pack_id ) : null;
cf_test_assert( 'a template registered by a pack imports', $pack && isset( $pack->steps['landing'] ) );
if ( $pack ) {
	Checkflow_Repository::delete( $pack_id );
}
remove_filter( 'checkflow_funnel_templates', $library_pack );

$catalogue_url  = 'https://catalogue.example.test/pack.json';
$catalogue_pack = array(
	'format'    => 1,
	'templates' => array(
		'remote-lead'  => array(
			'label'       => 'Remote lead',
			'category'    => 'lead-capture',
			'tags'        => array( 'webinar', 'email' ),
			'description' => 'A starter served by a catalogue.',
			'funnel'      => array( 'name' => 'Remote lead', 'slug' => 'remote-lead', 'settings' => array( 'entry_step' => 'landing' ) ),
			'steps'       => array(
				array(
					'key'      => 'landing',
					'type'     => 'landing',
					'title'    => 'Remote landing',
					'settings' => array(
						'next_step'   => 'thankyou',
						'form_fields' => array( array( 'name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => 1 ) ),
					),
				),
				array( 'key' => 'thankyou', 'type' => 'thankyou', 'title' => 'Thank you', 'settings' => array() ),
			),
		),
		'nested-rules' => array(
			'label'       => 'Nested rules',
			'description' => 'A catalogue starter with a nested branch rule.',
			'funnel'      => array( 'name' => 'Nested rules', 'slug' => 'nested-rules', 'settings' => array( 'entry_step' => 'landing' ) ),
			'steps'       => array(
				array(
					'key'      => 'landing',
					'type'     => 'landing',
					'title'    => 'Nested landing',
					'settings' => array(
						'next_step' => 'thankyou',
						'branches'  => array(
							array(
								'notify_email' => 'nested@example.com',
								'rules'        => array(
									'all' => array(
										array(
											'any' => array(
												array( 'source' => 'cart.total', 'operator' => 'gte', 'value' => 100 ),
												array( 'source' => 'customer.country', 'operator' => 'is', 'value' => 'US' ),
											),
										),
									),
								),
							),
						),
					),
				),
				array( 'key' => 'thankyou', 'type' => 'thankyou', 'title' => 'Thank you', 'settings' => array() ),
			),
		),
		'broken'       => array( 'label' => 'Broken', 'description' => 'No steps.', 'funnel' => array( 'name' => 'Broken', 'slug' => 'broken' ), 'steps' => array() ),
		'lead-capture' => array(
			'label'       => 'Hijacked',
			'description' => 'Must not replace the bundled starter.',
			'funnel'      => array( 'name' => 'Hijacked', 'slug' => 'hijacked' ),
			'steps'       => array( array( 'key' => 'landing', 'type' => 'landing', 'title' => 'Hijacked', 'settings' => array() ) ),
		),
	),
);
$catalogue_hits = 0;
$catalogue_http = function ( $pre, $args, $url ) use ( &$catalogue_hits, $catalogue_pack ) {
	$catalogue_hits++;
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( $catalogue_pack ),
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
		'filename' => null,
	);
};
$catalogue_settings_before = get_option( 'checkflow_settings', array() );
Checkflow_Settings::update( array( 'template_catalogue_url' => $catalogue_url ) );
Checkflow_Portability::flush_catalogue( $catalogue_url );
add_filter( 'pre_http_request', $catalogue_http, 10, 3 );
$catalogue = Checkflow_Portability::templates();
cf_test_assert( 'a valid catalogue template joins the gallery', isset( $catalogue['remote-lead'] ) && 'catalogue' === $catalogue['remote-lead']['source'] );
cf_test_assert( 'a catalogue template keeps its category and tags', isset( $catalogue['remote-lead']['category'] ) && 'lead-capture' === $catalogue['remote-lead']['category'] && array( 'webinar', 'email' ) === $catalogue['remote-lead']['tags'] );
$browser_categories = Checkflow_Portability::categories( $catalogue );
cf_test_assert( 'the template browser knows the checkout and lead-capture categories', isset( $browser_categories['checkout'], $browser_categories['lead-capture'] ) && 3 === $browser_categories['checkout']['count'] );
cf_test_eq( 'category labels are readable', Checkflow_Portability::category_label( 'checkout' ), 'Checkout' );
cf_test_eq( 'a bundled template is labelled as built in', $catalogue['lead-capture']['source'], 'bundled' );
$browser_search = Checkflow_Portability::filter_templates( $catalogue, 'webinar' );
cf_test_assert( 'search finds bundled and catalogue templates', isset( $browser_search['webinar'], $browser_search['remote-lead'] ) && ! isset( $browser_search['waitlist'] ) );
$browser_category = Checkflow_Portability::filter_templates( $catalogue, '', 'checkout' );
cf_test_assert( 'category filtering keeps only that category', isset( $browser_category['single-product'], $browser_category['upsell'] ) && ! isset( $browser_category['lead-capture'] ) );
$browser_source = Checkflow_Portability::filter_templates( $catalogue, '', '', 'catalogue' );
cf_test_assert( 'source filtering keeps only catalogue templates', isset( $browser_source['remote-lead'], $browser_source['nested-rules'] ) && ! isset( $browser_source['single-product'] ) );
$browser_combined = Checkflow_Portability::filter_templates( $catalogue, 'survey', 'lead-capture' );
cf_test_assert( 'search and category filters combine', isset( $browser_combined['waitlist'] ) && 1 === count( $browser_combined ) );
cf_test_assert( 'a filter with no match returns an empty list', array() === Checkflow_Portability::filter_templates( $catalogue, 'no-such-template-xyz' ) );
cf_test_assert(
	'a catalogue template with a nested branch rule is kept',
	isset( $catalogue['nested-rules']['steps'][0]['settings']['branches'][0]['rules']['all'][0]['any'] )
);
cf_test_assert( 'a malformed catalogue template is skipped', ! isset( $catalogue['broken'] ) );
$catalogue_status = Checkflow_Portability::catalogue_status();
cf_test_assert(
	'the catalogue status reports the loaded template count',
	$catalogue_status && 'loaded' === $catalogue_status['state'] && 3 === $catalogue_status['count']
);
cf_test_assert( 'a catalogue template cannot replace a bundled one', isset( $catalogue['lead-capture']['label'] ) && 'Lead-capture landing page' === $catalogue['lead-capture']['label'] );
$catalogue_hits_before = $catalogue_hits;
Checkflow_Portability::templates();
cf_test_eq( 'the catalogue is cached between reads', $catalogue_hits, $catalogue_hits_before );

$templates_get_before = $_GET;
$_GET['templates_search']   = 'remote';
$_GET['templates_category'] = 'lead-capture';
$_GET['templates_source']   = 'catalogue';
wp_set_current_user( 1 );
ob_start();
Checkflow_Admin::screen_templates();
$templates_screen = ob_get_clean();
wp_set_current_user( 0 );
$_GET = $templates_get_before;
cf_test_assert( 'the Templates screen renders search, category and source filters', false !== strpos( $templates_screen, 'checkflow-template-filters' ) && false !== strpos( $templates_screen, 'name="templates_search"' ) && false !== strpos( $templates_screen, 'name="templates_category"' ) && false !== strpos( $templates_screen, 'name="templates_source"' ) );
cf_test_assert( 'the Templates screen shows the matching catalogue template', false !== strpos( $templates_screen, 'Remote lead' ) && false !== strpos( $templates_screen, 'Use this template' ) );
cf_test_assert( 'the Templates screen hides templates outside the filters', false === strpos( $templates_screen, 'Single-product checkout' ) );
cf_test_assert( 'the Templates screen reports the filtered count', false !== strpos( $templates_screen, 'Showing 1 of' ) );

$remote_id = Checkflow_Portability::create_from_template( 'remote-lead' );
$remote    = is_int( $remote_id ) ? Checkflow_Repository::get( $remote_id ) : null;
cf_test_assert( 'a catalogue template imports as a draft', $remote && 'draft' === $remote->status && isset( $remote->steps['landing'] ) );
if ( $remote ) {
	Checkflow_Repository::delete( $remote_id );
}

remove_filter( 'pre_http_request', $catalogue_http, 10 );
$catalogue_bad_hits = 0;
$catalogue_bad      = function ( $pre, $args, $url ) use ( &$catalogue_bad_hits ) {
	$catalogue_bad_hits++;
	return array(
		'headers'  => array(),
		'body'     => '{oops',
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $catalogue_bad, 10, 3 );
Checkflow_Portability::flush_catalogue( $catalogue_url );
$catalogue_bad_library = Checkflow_Portability::templates();
cf_test_assert( 'an invalid catalogue leaves the bundled library intact', isset( $catalogue_bad_library['lead-capture'] ) && ! isset( $catalogue_bad_library['remote-lead'] ) );
$catalogue_bad_status = Checkflow_Portability::catalogue_status();
cf_test_assert(
	'the catalogue status keeps the fetch error',
	$catalogue_bad_status && 'error' === $catalogue_bad_status['state'] && false !== strpos( $catalogue_bad_status['error'], 'not valid JSON' )
);
$catalogue_bad_before = $catalogue_bad_hits;
Checkflow_Portability::templates();
cf_test_eq( 'a failed catalogue fetch is cached briefly', $catalogue_bad_hits, $catalogue_bad_before );
remove_filter( 'pre_http_request', $catalogue_bad, 10 );

update_option( 'checkflow_settings', is_array( $catalogue_settings_before ) ? $catalogue_settings_before : array() );
checkflow_settings( true );
Checkflow_Portability::flush_catalogue( $catalogue_url );
cf_test_assert( 'the catalogue is off without a URL', ! isset( Checkflow_Portability::templates()['remote-lead'] ) );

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

// ---------------------------------------------------------------------------
// 26c. Audience segments: one store-wide rule set reused by every funnel.
// ---------------------------------------------------------------------------
$cf_segments_before   = checkflow_settings();
$cf_segments_previous = isset( $cf_segments_before['segments'] ) && is_array( $cf_segments_before['segments'] ) ? $cf_segments_before['segments'] : array();
Checkflow_Settings::update(
	array(
		'segments' => array(
			array(
				'id'    => 'vip',
				'name'  => 'VIP customers',
				'rules' => array( 'all' => array( array( 'source' => 'customer.orders_count', 'operator' => 'gte', 'value' => 3 ) ) ),
			),
		),
	)
);
cf_test_eq( 'a segment is listed by its name', Checkflow_Segments::all()[0]['name'], 'VIP customers' );
cf_test_eq( 'a segment is listed by its id', Checkflow_Segments::all()[0]['id'], 'vip' );
cf_test_assert( 'a segment is offered as a rule source', isset( Checkflow_Segments::sources()['segment.vip'] ), 'missing segment.vip' );

$vip_rule        = array( 'all' => array( array( 'source' => 'segment.vip', 'operator' => 'is' ) ) );
$not_vip         = array( 'all' => array( array( 'source' => 'segment.vip', 'operator' => 'is_not' ) ) );
$vip_context     = array( 'customer' => array( 'orders_count' => 4 ), 'segments' => Checkflow_Segments::rules() );
$regular_context = array( 'customer' => array( 'orders_count' => 1 ), 'segments' => Checkflow_Segments::rules() );
cf_test_assert( 'a segment matches when its own rules match', Checkflow_Conditions::evaluate( $vip_rule, $vip_context ), 'orders=4' );
cf_test_assert( 'a segment does not match when its own rules fail', ! Checkflow_Conditions::evaluate( $vip_rule, $regular_context ), 'orders=1' );
cf_test_assert( 'is_not inverts a segment', Checkflow_Conditions::evaluate( $not_vip, $regular_context ), 'orders=1' );
cf_test_assert( 'a removed segment matches nothing', ! Checkflow_Conditions::evaluate( array( 'all' => array( array( 'source' => 'segment.gone', 'operator' => 'is' ) ) ), $vip_context ), 'segment.gone' );

// The same stored segment is referenced from two funnels, so one definition
// drives both instead of a copy in each.
$segment_step_one           = new Checkflow_Step();
$segment_step_one->settings = array( 'conditions' => $vip_rule );
$segment_step_two           = new Checkflow_Step();
$segment_step_two->settings = array( 'conditions' => $vip_rule );
cf_test_assert( 'a step condition can use a segment', Checkflow_Conditions::step_matches( $segment_step_one, $vip_context ), 'first funnel' );
cf_test_assert( 'a second funnel reads the same segment', false === Checkflow_Conditions::step_matches( $segment_step_two, $regular_context ), 'second funnel' );
cf_test_assert( 'an offer rule can use the same segment', Checkflow_Conditions::evaluate( $not_vip, $regular_context ), 'offer rule' );

// A segment whose rules name another segment resolves through the context;
// a cycle stops at the depth guard instead of recursing forever.
$segments_cycle = array(
	'segments' => array(
		'a' => array( 'all' => array( array( 'source' => 'segment.b', 'operator' => 'is' ) ) ),
		'b' => array( 'all' => array( array( 'source' => 'segment.a', 'operator' => 'is' ) ) ),
	),
);
cf_test_assert( 'cyclic segments stop at the depth guard', false === Checkflow_Conditions::evaluate( array( 'all' => array( array( 'source' => 'segment.a', 'operator' => 'is' ) ) ), $segments_cycle ), 'cycle' );

$cf_parse_segments = new ReflectionMethod( 'Checkflow_Admin', 'parse_segments' );
$cf_parse_segments->setAccessible( true );
$cf_parsed = $cf_parse_segments->invoke(
	null,
	array(
		's1' => array( 'id' => 'vip', 'name' => 'VIP customers', 'rules' => array( 'r1' => array( 'source' => 'customer.orders_count', 'operator' => 'gte', 'value' => '3' ) ) ),
		's2' => array( 'id' => '', 'name' => '', 'rules' => array() ),
		's3' => array( 'id' => 'big', 'name' => 'Big spenders', 'rules_json' => '{"any":[{"source":"cart.total","operator":"gte","value":100}]}' ),
	)
);
cf_test_eq( 'segment rows are parsed once', count( $cf_parsed ), 2 );
cf_test_eq( 'a segment keeps its posted id', isset( $cf_parsed[0] ) ? $cf_parsed[0]['id'] : '', 'vip' );
cf_test_eq( 'a segment rule keeps its operator', isset( $cf_parsed[0]['rules']['all'][0] ) ? $cf_parsed[0]['rules']['all'][0]['operator'] : '', 'gte' );
cf_test_assert( 'a grouped segment rule survives the JSON box', isset( $cf_parsed[1]['rules']['any'] ) && ! isset( $cf_parsed[1]['rules']['all'] ), wp_json_encode( isset( $cf_parsed[1] ) ? $cf_parsed[1]['rules'] : null ) );
$cf_parse_errors = array();
$cf_parse_segments->invokeArgs( null, array( array( 's1' => array( 'id' => 'broken', 'name' => 'Broken segment', 'rules_json' => '{oops' ) ), &$cf_parse_errors ) );
cf_test_assert( 'invalid segment JSON names the segment', isset( $cf_parse_errors[0] ) && false !== strpos( $cf_parse_errors[0], 'Broken segment' ), wp_json_encode( $cf_parse_errors ) );

// Import: a free id is added, an identical copy is dropped, and a colliding
// id with different rules becomes vip-2 with the imported rules repointed.
$cf_merge_map = Checkflow_Segments::merge(
	array(
		array( 'id' => 'legacy', 'name' => 'Legacy customers', 'rules' => array( 'all' => array( array( 'source' => 'customer.orders_count', 'operator' => 'gte', 'value' => 5 ) ) ) ),
		array( 'id' => 'vip', 'name' => 'VIP customers', 'rules' => array( 'all' => array( array( 'source' => 'customer.orders_count', 'operator' => 'gte', 'value' => 3 ) ) ) ),
		array( 'id' => 'vip', 'name' => 'VIP customers', 'rules' => array( 'all' => array( array( 'source' => 'customer.orders_count', 'operator' => 'gte', 'value' => 10 ) ) ) )
	)
);
$cf_merged_segments = array();
foreach ( Checkflow_Segments::all() as $cf_segment ) {
	$cf_merged_segments[ $cf_segment['id'] ] = $cf_segment;
}
cf_test_assert( 'an imported segment with a free id is added', isset( $cf_merged_segments['legacy'] ), wp_json_encode( array_keys( $cf_merged_segments ) ) );
cf_test_assert( 'a colliding segment with different rules keeps its own copy', isset( $cf_merged_segments['vip-2'] ), wp_json_encode( array_keys( $cf_merged_segments ) ) );
cf_test_eq( 'the colliding copy keeps its rules', isset( $cf_merged_segments['vip-2'] ) ? $cf_merged_segments['vip-2']['rules']['all'][0]['value'] : null, 10 );
cf_test_eq( 'the store-wide segment keeps its rules', isset( $cf_merged_segments['vip'] ) ? $cf_merged_segments['vip']['rules']['all'][0]['value'] : null, 3 );
cf_test_eq( 'an import reports the changed id', isset( $cf_merge_map['vip'] ) ? $cf_merge_map['vip'] : '', 'vip-2' );

$cf_repointed = array(
	'conditions' => array( 'all' => array( array( 'source' => 'segment.vip', 'operator' => 'is' ) ) ),
	'branches'   => array( array( 'rules' => array( 'all' => array( array( 'source' => 'segment.vip', 'operator' => 'is' ) ) ) ) ),
);
Checkflow_Segments::repoint( $cf_repointed, $cf_merge_map );
cf_test_eq( 'a repointed rule uses the new id', $cf_repointed['conditions']['all'][0]['source'], 'segment.vip-2' );
cf_test_eq( 'a nested repointed rule uses the new id', $cf_repointed['branches'][0]['rules']['all'][0]['source'], 'segment.vip-2' );
Checkflow_Settings::update( array( 'segments' => $cf_segments_previous ) );

// A funnel saved before segments were store-wide is imported once. With an
// empty store-wide list there is no collision, so nothing is repointed and
// restoring the list afterwards cannot leave a funnel pointing at a removed
// segment; a later request imports the real funnels' segments again.
Checkflow_Settings::update( array( 'segments' => array() ) );
$cf_legacy_id = 'cftestlegacy' . wp_rand( 1000, 9999 );
$segment_legacy_funnel_id = Checkflow_Repository::save(
	array(
		'name'     => 'Legacy segment funnel',
		'slug'     => 'legacy-segment-' . wp_rand( 1000, 9999 ),
		'status'   => 'active',
		'settings' => array(
			'conditions' => array( 'all' => array( array( 'source' => 'segment.' . $cf_legacy_id, 'operator' => 'is' ) ) ),
			'segments'   => array(
				array(
					'id'    => $cf_legacy_id,
					'name'  => 'Legacy customers',
					'rules' => array( 'all' => array( array( 'source' => 'customer.orders_count', 'operator' => 'gte', 'value' => 5 ) ) ),
				),
			),
		),
	)
);
delete_option( 'checkflow_segments_migrated' );
Checkflow_Segments::maybe_migrate();
$cf_legacy_segments = array();
foreach ( Checkflow_Segments::all() as $cf_segment ) {
	$cf_legacy_segments[ $cf_segment['id'] ] = $cf_segment;
}
cf_test_assert( 'a funnel segment is imported into the store-wide list', isset( $cf_legacy_segments[ $cf_legacy_id ] ), wp_json_encode( array_keys( $cf_legacy_segments ) ) );
cf_test_assert( 'the segment migration only runs once', false !== get_option( 'checkflow_segments_migrated' ) );
Checkflow_Repository::delete( $segment_legacy_funnel_id );
Checkflow_Settings::update( array( 'segments' => $cf_segments_previous ) );
delete_option( 'checkflow_segments_migrated' );

$wpdb->delete( $events_table, array( 'funnel_id' => $source_funnel ) );

// ---------------------------------------------------------------------------
// 26d. Blast radius: every rule that names a segment is listed.
// ---------------------------------------------------------------------------
$cf_usage_id = 'cftestusage' . wp_rand( 1000, 9999 );
Checkflow_Settings::update(
	array(
		'segments' => array(
			array( 'id' => $cf_usage_id, 'name' => 'Usage customers', 'rules' => array( 'all' => array( array( 'source' => 'customer.logged_in', 'operator' => 'is', 'value' => '1' ) ) ) ),
			array( 'id' => 'cftestself', 'name' => 'Self reference', 'rules' => array( 'all' => array( array( 'source' => 'segment.' . $cf_usage_id, 'operator' => 'is' ) ) ) ),
		),
	)
);
$cf_usage_rule     = array( 'all' => array( array( 'source' => 'segment.' . $cf_usage_id, 'operator' => 'is' ) ) );
$cf_usage_funnel_id = Checkflow_Repository::save(
	array(
		'name'     => 'Usage funnel',
		'slug'     => 'usage-funnel-' . wp_rand( 1000, 9999 ),
		'status'   => 'active',
		'settings' => array(),
	)
);
Checkflow_Repository::save_steps(
	$cf_usage_funnel_id,
	array(
		array(
			'key'      => 'checkout',
			'type'     => 'checkout',
			'title'    => 'Checkout',
			'page_id'  => 0,
			'settings' => array(
				'conditions'      => $cf_usage_rule,
				'skip_conditions' => $cf_usage_rule,
				'coupon_rules'    => $cf_usage_rule,
				'field_rules'     => $cf_usage_rule,
				'offers'          => array( array( 'label' => 'Upsell', 'rules' => $cf_usage_rule ) ),
				'bumps'           => array( array( 'label' => 'Bump', 'rules' => $cf_usage_rule ) ),
				'branches'        => array( array( 'label' => 'Branch', 'rules' => $cf_usage_rule ) ),
			),
			'variants' => array( array( 'label' => 'Short copy', 'weight' => 100, 'settings' => array( 'conditions' => $cf_usage_rule ) ) ),
		),
	)
);

$cf_usage      = Checkflow_Segments::usage_for( $cf_usage_id );
$cf_usage_text = implode( "\n", $cf_usage );
cf_test_eq( 'every rule that names a segment is listed', count( $cf_usage ), 9 );
cf_test_assert( 'step conditions are listed', false !== strpos( $cf_usage_text, 'Checkout · conditions' ), $cf_usage_text );
cf_test_assert( 'skip rules are listed', false !== strpos( $cf_usage_text, 'Checkout · skip rules' ), $cf_usage_text );
cf_test_assert( 'a coupon rule is listed', false !== strpos( $cf_usage_text, 'Checkout · coupon rule' ), $cf_usage_text );
cf_test_assert( 'a field visibility rule is listed', false !== strpos( $cf_usage_text, 'Checkout · field visibility' ), $cf_usage_text );
cf_test_assert( 'an offer is listed by name', false !== strpos( $cf_usage_text, 'Checkout · offer “Upsell”' ), $cf_usage_text );
cf_test_assert( 'a bump is listed by name', false !== strpos( $cf_usage_text, 'Checkout · bump “Bump”' ), $cf_usage_text );
cf_test_assert( 'a branch is listed by name', false !== strpos( $cf_usage_text, 'Checkout · branch “Branch”' ), $cf_usage_text );
cf_test_assert( 'a variant rule is listed', false !== strpos( $cf_usage_text, 'Short copy · conditions' ), $cf_usage_text );
cf_test_assert( 'a segment that names another segment is listed', false !== strpos( $cf_usage_text, 'Audience segments · segment “Self reference”' ), $cf_usage_text );

Checkflow_Repository::delete( $cf_usage_funnel_id );
Checkflow_Settings::update( array( 'segments' => $cf_segments_previous ) );

// ---------------------------------------------------------------------------
// 26e. Branch email destination: the same tokens as the webhook payload.
// ---------------------------------------------------------------------------
$email_funnel         = new Checkflow_Funnel();
$email_funnel->name   = 'Email funnel';
$email_funnel->slug   = 'email-funnel';
$email_step           = new Checkflow_Step();
$email_step->key      = 'lead';
$email_step->funnel   = $email_funnel;
$email_step->settings = array(
	'branches' => array(
		array(
			'label'          => 'CRM',
			'notify_email'   => 'leads@example.com',
			'notify_subject' => 'New {{data.plan}} lead',
			'notify_body'    => "Email: {{data.email}}\nPlan: {{data.plan}}",
		),
		array(
			'label'        => 'Not an address',
			'notify_email' => 'not-an-address',
		),
		array(
			'label' => 'Nothing configured',
		),
	),
);
$email_branches = Checkflow_Branches::branches( $email_step );
cf_test_eq( 'a branch with only an email is kept', count( $email_branches ), 1 );
cf_test_eq( 'the branch keeps its email destination', isset( $email_branches[0]['notify_email'] ) ? $email_branches[0]['notify_email'] : '', 'leads@example.com' );

$captured_mail = array();
$capture_mail  = function ( $return, $atts ) use ( &$captured_mail ) {
	$captured_mail = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $capture_mail, 10, 2 );
$email_sent = Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => 'vip@example.com', 'plan' => 'pro' ) );
remove_filter( 'pre_wp_mail', $capture_mail, 10 );
$mail_to = isset( $captured_mail['to'] ) ? ( is_array( $captured_mail['to'] ) ? implode( ',', $captured_mail['to'] ) : $captured_mail['to'] ) : '';
cf_test_assert( 'a branch email is sent', $email_sent, 'sent=' . wp_json_encode( $email_sent ) . ' mail=' . wp_json_encode( $captured_mail ) );
cf_test_eq( 'the email subject keeps its tokens', isset( $captured_mail['subject'] ) ? $captured_mail['subject'] : '', 'New pro lead' );
cf_test_eq( 'the email body keeps its tokens', isset( $captured_mail['message'] ) ? $captured_mail['message'] : '', "Email: vip@example.com\nPlan: pro" );
cf_test_eq( 'the email goes to the branch address', $mail_to, 'leads@example.com' );

add_filter( 'pre_wp_mail', $capture_mail, 10, 2 );
Checkflow_Branches::fire( array( 'notify_email' => 'leads@example.com' ), $email_step, array( 'email' => 'vip@example.com', 'plan' => 'pro' ) );
remove_filter( 'pre_wp_mail', $capture_mail, 10 );
cf_test_assert( 'a branch with no body summarises the submission', isset( $captured_mail['message'] ) && false !== strpos( $captured_mail['message'], 'plan: pro' ), 'mail=' . wp_json_encode( $captured_mail ) );
cf_test_eq( 'a branch with no destination does nothing', Checkflow_Branches::fire( array( 'label' => 'Empty' ), $email_step, array() ), false );

// ---------------------------------------------------------------------------
// 26f. Failed lead emails follow the visitor through export and erasure.
// ---------------------------------------------------------------------------
$cf_lead_email = 'lead-privacy@example.com';
$cf_mail_fail  = function () {
	return false;
};
add_filter( 'pre_wp_mail', $cf_mail_fail, 10, 2 );
Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => $cf_lead_email, 'plan' => 'pro' ) );
remove_filter( 'pre_wp_mail', $cf_mail_fail, 10 );
cf_test_assert( 'a failed lead email is kept for inspection', false !== strpos( wp_json_encode( Checkflow_Branches::failed_emails() ), $cf_lead_email ), wp_json_encode( Checkflow_Branches::failed_emails() ) );

$cf_privacy_export = Checkflow_Privacy::export( $cf_lead_email );
$cf_lead_item      = null;
foreach ( $cf_privacy_export['data'] as $cf_item ) {
	if ( 0 === strpos( $cf_item['item_id'], 'checkflow-lead-email-' ) ) {
		$cf_lead_item = $cf_item;
	}
}
$cf_lead_values = array();
if ( $cf_lead_item ) {
	foreach ( $cf_lead_item['data'] as $cf_field ) {
		$cf_lead_values[ $cf_field['name'] ] = $cf_field['value'];
	}
}
cf_test_assert( 'the stored failed lead is exported', null !== $cf_lead_item, wp_json_encode( $cf_privacy_export['data'] ) );
cf_test_eq( 'the export carries the submitted email', isset( $cf_lead_values['email'] ) ? $cf_lead_values['email'] : '', $cf_lead_email );
cf_test_eq( 'the export carries the other submitted values', isset( $cf_lead_values['plan'] ) ? $cf_lead_values['plan'] : '', 'pro' );
cf_test_eq( 'the export names the funnel', isset( $cf_lead_values['Funnel'] ) ? $cf_lead_values['Funnel'] : '', 'Email funnel' );
cf_test_assert( 'the merchant recipient is not exported to the visitor', false === strpos( wp_json_encode( $cf_lead_item ), 'leads@example.com' ), wp_json_encode( $cf_lead_item ) );

$cf_other_export = Checkflow_Privacy::export( 'someone-else@example.com' );
$cf_other_lead   = false;
foreach ( $cf_other_export['data'] as $cf_item ) {
	if ( 0 === strpos( $cf_item['item_id'], 'checkflow-lead-email-' ) ) {
		$cf_other_lead = true;
	}
}
cf_test_assert( 'another address does not receive the stored lead', ! $cf_other_lead );

$cf_privacy_erase = Checkflow_Privacy::erase( $cf_lead_email );
cf_test_assert( 'erasing removes the stored failed lead', false === strpos( wp_json_encode( Checkflow_Branches::failed_emails() ), $cf_lead_email ), wp_json_encode( Checkflow_Branches::failed_emails() ) );
cf_test_assert( 'the erasure reports the stored lead', false !== strpos( implode( ' ', $cf_privacy_erase['messages'] ), 'failed lead' ), implode( ' | ', $cf_privacy_erase['messages'] ) );
cf_test_assert( 'the policy names the stored failed leads', false !== stripos( Checkflow_Privacy::policy_content(), 'failed lead' ), Checkflow_Privacy::policy_content() );

$cf_near_lead = 'lead@example.com';
$cf_near_miss = 'notlead@example.com';
Checkflow_Branches::clear_failed_emails();
add_filter( 'pre_wp_mail', $cf_mail_fail, 10, 2 );
Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => $cf_near_miss, 'plan' => 'pro' ) );
Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => $cf_near_lead, 'plan' => 'pro' ) );
remove_filter( 'pre_wp_mail', $cf_mail_fail, 10 );

$cf_near_export = Checkflow_Privacy::export( $cf_near_lead );
$cf_near_items  = array();
foreach ( $cf_near_export['data'] as $cf_item ) {
	if ( 0 === strpos( $cf_item['item_id'], 'checkflow-lead-email-' ) ) {
		$cf_near_items[] = wp_json_encode( $cf_item );
	}
}
cf_test_assert(
	'a near-miss address is not exported',
	1 === count( $cf_near_items ) && false !== strpos( $cf_near_items[0], $cf_near_lead ) && false === strpos( $cf_near_items[0], $cf_near_miss ),
	wp_json_encode( $cf_near_items )
);

$cf_near_erase = Checkflow_Privacy::erase( $cf_near_lead );
$cf_near_rows  = wp_json_encode( Checkflow_Branches::failed_emails() );
cf_test_assert( 'erasing an address keeps the near-miss lead', false === strpos( $cf_near_rows, '"' . $cf_near_lead . '"' ) && false !== strpos( $cf_near_rows, $cf_near_miss ), $cf_near_rows );
cf_test_assert( 'the erasure reports only the exact lead', $cf_near_erase['items_removed'] && false !== strpos( implode( ' ', $cf_near_erase['messages'] ), '1 stored failed lead' ), implode( ' | ', $cf_near_erase['messages'] ) );
Checkflow_Branches::clear_failed_emails();

$cf_forget_one = 'forget-one@example.com';
$cf_forget_two = 'forget-two@example.com';
add_filter( 'pre_wp_mail', $cf_mail_fail, 10, 2 );
Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => $cf_forget_one ) );
Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => $cf_forget_two ) );
remove_filter( 'pre_wp_mail', $cf_mail_fail, 10 );
cf_test_assert( 'stored failures are newest first', $cf_forget_two === Checkflow_Branches::failed_emails()[0]['data']['email'], wp_json_encode( Checkflow_Branches::failed_emails() ) );
cf_test_assert( 'one stored failure can be forgotten', Checkflow_Branches::forget_failed_email( 0 ) );
$cf_after_forget = wp_json_encode( Checkflow_Branches::failed_emails() );
cf_test_assert( 'forgetting a stored failure keeps the others', false === strpos( $cf_after_forget, $cf_forget_two ) && false !== strpos( $cf_after_forget, $cf_forget_one ), $cf_after_forget );
cf_test_assert( 'forgetting a missing failure changes nothing', ! Checkflow_Branches::forget_failed_email( 99 ) );
Checkflow_Branches::clear_failed_emails();

$cf_resent_mail = array();
$cf_capture_ok  = function ( $return, $atts ) use ( &$cf_resent_mail ) {
	$cf_resent_mail = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $cf_mail_fail, 10, 2 );
Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => 'resend@example.com', 'plan' => 'pro' ) );
remove_filter( 'pre_wp_mail', $cf_mail_fail, 10 );
add_filter( 'pre_wp_mail', $cf_capture_ok, 10, 2 );
$cf_resent = Checkflow_Branches::resend_failed_email( 0 );
remove_filter( 'pre_wp_mail', $cf_capture_ok, 10 );
cf_test_assert( 'a stored failure can be resent', true === $cf_resent, wp_json_encode( $cf_resent ) );
cf_test_eq( 'a resend goes back to the stored recipient', isset( $cf_resent_mail['to'] ) ? $cf_resent_mail['to'] : '', 'leads@example.com' );
cf_test_eq( 'a resend keeps the stored subject', isset( $cf_resent_mail['subject'] ) ? $cf_resent_mail['subject'] : '', 'New pro lead' );
cf_test_assert( 'a resend carries the stored lead data', isset( $cf_resent_mail['message'] ) && false !== strpos( $cf_resent_mail['message'], 'resend@example.com' ), isset( $cf_resent_mail['message'] ) ? $cf_resent_mail['message'] : '' );
cf_test_assert( 'a delivered resend leaves the list', 0 === count( Checkflow_Branches::failed_emails() ), wp_json_encode( Checkflow_Branches::failed_emails() ) );
cf_test_assert( 'resending a missing failure reports it', is_wp_error( Checkflow_Branches::resend_failed_email( 5 ) ) );

add_filter( 'pre_wp_mail', $cf_mail_fail, 10, 2 );
Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => 'retry@example.com' ) );
remove_filter( 'pre_wp_mail', $cf_mail_fail, 10 );
add_filter( 'pre_wp_mail', $cf_mail_fail, 10, 2 );
$cf_retry = Checkflow_Branches::resend_failed_email( 0 );
remove_filter( 'pre_wp_mail', $cf_mail_fail, 10 );
cf_test_assert( 'a resend that fails again reports the mail error', is_wp_error( $cf_retry ), wp_json_encode( $cf_retry ) );
cf_test_assert( 'a failed resend keeps the stored failure', 1 === count( Checkflow_Branches::failed_emails() ) && 'retry@example.com' === Checkflow_Branches::failed_emails()[0]['data']['email'], wp_json_encode( Checkflow_Branches::failed_emails() ) );
Checkflow_Branches::clear_failed_emails();

$cf_saved_funnel_id = Checkflow_Portability::create_from_template( 'lead-capture' );
$cf_saved_funnel    = is_int( $cf_saved_funnel_id ) ? Checkflow_Repository::get( $cf_saved_funnel_id ) : null;
$cf_saved_step      = $cf_saved_funnel && isset( $cf_saved_funnel->steps['landing'] ) ? $cf_saved_funnel->steps['landing'] : null;
if ( $cf_saved_step ) {
	$cf_saved_settings                                  = $cf_saved_step->settings;
	$cf_saved_settings['branches'][0]['notify_email']   = 'rebuild@example.com';
	$cf_saved_settings['branches'][0]['notify_subject'] = 'Saved step: {{data.email}}';
	$cf_saved_settings['branches'][0]['notify_body']    = 'Saved body: {{data.email}}';
	Checkflow_Repository::update_step_settings( $cf_saved_step->id, $cf_saved_settings );
	$cf_saved_step = Checkflow_Repository::get_step( $cf_saved_step->id );
}
cf_test_assert( 'a template step can carry a resend branch', null !== $cf_saved_step );

if ( $cf_saved_step ) {
	add_filter( 'pre_wp_mail', $cf_mail_fail, 10, 2 );
	Checkflow_Branches::fire( array( 'notify_email' => 'rebuild@example.com' ), $cf_saved_step, array( 'email' => 'rebuild-lead@example.com' ) );
	remove_filter( 'pre_wp_mail', $cf_mail_fail, 10 );
	$cf_rebuilt_mail  = array();
	$cf_capture_saved = function ( $return, $atts ) use ( &$cf_rebuilt_mail ) {
		$cf_rebuilt_mail = $atts;
		return true;
	};
	add_filter( 'pre_wp_mail', $cf_capture_saved, 10, 2 );
	$cf_rebuilt = Checkflow_Branches::resend_failed_email( 0 );
	remove_filter( 'pre_wp_mail', $cf_capture_saved, 10 );
	cf_test_assert( 'a resend uses the saved step and branch', true === $cf_rebuilt, wp_json_encode( $cf_rebuilt ) );
	cf_test_eq( 'a resend rebuilds the subject tokens', isset( $cf_rebuilt_mail['subject'] ) ? $cf_rebuilt_mail['subject'] : '', 'Saved step: rebuild-lead@example.com' );
	cf_test_eq( 'a resend rebuilds the body tokens', isset( $cf_rebuilt_mail['message'] ) ? $cf_rebuilt_mail['message'] : '', 'Saved body: rebuild-lead@example.com' );
	cf_test_assert( 'a rebuilt resend leaves the list', 0 === count( Checkflow_Branches::failed_emails() ), wp_json_encode( Checkflow_Branches::failed_emails() ) );
}
Checkflow_Branches::clear_failed_emails();
if ( is_int( $cf_saved_funnel_id ) ) {
	Checkflow_Repository::delete( $cf_saved_funnel_id );
}

$cf_throw_mail = function () {
	throw new RuntimeException( 'Transport exploded.' );
};
add_filter( 'pre_wp_mail', $cf_throw_mail, 10, 2 );
$cf_thrown = Checkflow_Branches::fire( array( 'notify_email' => 'leads@example.com' ), $email_step, array( 'email' => 'throw@example.com' ) );
remove_filter( 'pre_wp_mail', $cf_throw_mail, 10 );
$cf_thrown_rows = Checkflow_Branches::failed_emails();
cf_test_assert( 'a wp_mail exception keeps the lead for inspection', false === $cf_thrown && 1 === count( $cf_thrown_rows ) && false !== strpos( $cf_thrown_rows[0]['error'], 'Transport exploded' ), wp_json_encode( $cf_thrown_rows ) );
Checkflow_Branches::clear_failed_emails();

$cf_invalid = Checkflow_Branches::fire( array( 'notify_email' => 'not-an-address' ), $email_step, array( 'email' => 'invalid@example.com' ) );
$cf_invalid_rows = Checkflow_Branches::failed_emails();
cf_test_assert(
	'a branch with an invalid recipient keeps the lead',
	false === $cf_invalid && 1 === count( $cf_invalid_rows ) && 'invalid@example.com' === $cf_invalid_rows[0]['data']['email'] && false !== strpos( $cf_invalid_rows[0]['error'], 'recipient' ),
	wp_json_encode( $cf_invalid_rows )
);
Checkflow_Branches::clear_failed_emails();

$cf_strip_to = function ( $email ) {
	unset( $email['to'] );
	return $email;
};
add_filter( 'checkflow_branch_email', $cf_strip_to );
$cf_stripped = Checkflow_Branches::fire( array( 'notify_email' => 'leads@example.com' ), $email_step, array( 'email' => 'stripped@example.com' ) );
remove_filter( 'checkflow_branch_email', $cf_strip_to );
$cf_stripped_rows = Checkflow_Branches::failed_emails();
cf_test_assert(
	'a filter that removes the recipient keeps the lead',
	false === $cf_stripped && 1 === count( $cf_stripped_rows ) && 'stripped@example.com' === $cf_stripped_rows[0]['data']['email'],
	wp_json_encode( $cf_stripped_rows )
);
Checkflow_Branches::clear_failed_emails();

// ---------------------------------------------------------------------------
// 26g. A failure stored with several recipients is resent to each of them.
// ---------------------------------------------------------------------------
$cf_multi_to = function ( $email ) {
	$email['to'] = array( 'one@example.com', 'two@example.com' );
	return $email;
};
add_filter( 'checkflow_branch_email', $cf_multi_to );
add_filter( 'pre_wp_mail', $cf_mail_fail, 10, 2 );
Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => 'multi@example.com' ) );
remove_filter( 'pre_wp_mail', $cf_mail_fail, 10 );
remove_filter( 'checkflow_branch_email', $cf_multi_to );
$cf_multi_rows = Checkflow_Branches::failed_emails();
cf_test_eq( 'a multi-recipient failure stores both addresses', isset( $cf_multi_rows[0]['to'] ) ? $cf_multi_rows[0]['to'] : '', 'one@example.com, two@example.com' );

$cf_multi_mail    = array();
$cf_capture_multi = function ( $return, $atts ) use ( &$cf_multi_mail ) {
	$cf_multi_mail[] = is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : $atts['to'];
	return true;
};
add_filter( 'pre_wp_mail', $cf_capture_multi, 10, 2 );
$cf_multi_result = Checkflow_Branches::resend_failed_email( 0 );
remove_filter( 'pre_wp_mail', $cf_capture_multi, 10 );
cf_test_assert( 'a multi-recipient resend sends to each address', true === $cf_multi_result && array( 'one@example.com', 'two@example.com' ) === $cf_multi_mail, wp_json_encode( $cf_multi_mail ) );
cf_test_assert( 'a delivered multi-recipient resend leaves the list', 0 === count( Checkflow_Branches::failed_emails() ), wp_json_encode( Checkflow_Branches::failed_emails() ) );

add_filter( 'checkflow_branch_email', $cf_multi_to );
add_filter( 'pre_wp_mail', $cf_mail_fail, 10, 2 );
Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => 'multi@example.com' ) );
remove_filter( 'pre_wp_mail', $cf_mail_fail, 10 );
remove_filter( 'checkflow_branch_email', $cf_multi_to );

$cf_partial_fail = function ( $return, $atts ) {
	return 'one@example.com' === $atts['to'];
};
add_filter( 'pre_wp_mail', $cf_partial_fail, 10, 2 );
$cf_partial = Checkflow_Branches::resend_failed_email( 0 );
remove_filter( 'pre_wp_mail', $cf_partial_fail, 10 );
$cf_partial_rows = Checkflow_Branches::failed_emails();
cf_test_assert( 'a partially delivered resend reports the failure', is_wp_error( $cf_partial ) && false !== strpos( $cf_partial->get_error_message(), 'two@example.com' ), is_wp_error( $cf_partial ) ? $cf_partial->get_error_message() : 'no error' );
cf_test_assert( 'a partially delivered resend keeps only the failed address', 1 === count( $cf_partial_rows ) && 'two@example.com' === $cf_partial_rows[0]['to'], wp_json_encode( $cf_partial_rows ) );
cf_test_assert( 'a partially delivered resend replaces the old error', isset( $cf_partial_rows[0]['error'] ) && false !== strpos( $cf_partial_rows[0]['error'], 'Resend failed for two@example.com' ) && false === strpos( $cf_partial_rows[0]['error'], 'one@example.com' ), wp_json_encode( $cf_partial_rows ) );

// The Health card must show the narrow row, not the addresses that were
// already delivered in the same resend.
wp_set_current_user( 1 );
ob_start();
Checkflow_Admin::screen_health();
$cf_health_html  = ob_get_clean();
wp_set_current_user( 0 );
$cf_health_start = strpos( $cf_health_html, 'Failed lead emails' );
$cf_health_end   = strpos( $cf_health_html, 'Offer charges waiting for the payment gateway' );
$cf_health_card  = ( false !== $cf_health_start && false !== $cf_health_end && $cf_health_end > $cf_health_start )
	? substr( $cf_health_html, $cf_health_start, $cf_health_end - $cf_health_start )
	: '';
cf_test_assert( 'the Health card lists the failure that is still waiting', '' !== $cf_health_card && false !== strpos( $cf_health_card, 'two@example.com' ), substr( $cf_health_html, 0, 300 ) );
cf_test_assert( 'the Health card does not list the address that was delivered', false === strpos( $cf_health_card, 'one@example.com' ), $cf_health_card );
cf_test_assert( 'the Health card shows the new resend error', false !== strpos( $cf_health_card, 'Resend failed for two@example.com' ), $cf_health_card );

$cf_send_all = function () {
	return true;
};
add_filter( 'pre_wp_mail', $cf_send_all, 10, 2 );
$cf_partial_retry = Checkflow_Branches::resend_failed_email( 0 );
remove_filter( 'pre_wp_mail', $cf_send_all, 10 );
cf_test_assert( 'the failed address can be resent on its own', true === $cf_partial_retry && 0 === count( Checkflow_Branches::failed_emails() ), wp_json_encode( Checkflow_Branches::failed_emails() ) );

// Three recipients with only the middle one failing must narrow to that one
// address, with nothing of the two delivered addresses left in the row.
$cf_three_to = function ( $email ) {
	$email['to'] = array( 'one@example.com', 'two@example.com', 'three@example.com' );
	return $email;
};
add_filter( 'checkflow_branch_email', $cf_three_to );
add_filter( 'pre_wp_mail', $cf_mail_fail, 10, 2 );
Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => 'three@example.com' ) );
remove_filter( 'pre_wp_mail', $cf_mail_fail, 10 );
remove_filter( 'checkflow_branch_email', $cf_three_to );
$cf_three_fail = function ( $return, $atts ) {
	return 'two@example.com' !== $atts['to'];
};
add_filter( 'pre_wp_mail', $cf_three_fail, 10, 2 );
Checkflow_Branches::resend_failed_email( 0 );
remove_filter( 'pre_wp_mail', $cf_three_fail, 10 );
$cf_three_rows = Checkflow_Branches::failed_emails();
cf_test_eq( 'a three-address resend keeps only the middle failure', isset( $cf_three_rows[0]['to'] ) ? $cf_three_rows[0]['to'] : '', 'two@example.com' );
cf_test_assert(
	'a three-address resend names only the failed address in the new error',
	isset( $cf_three_rows[0]['error'] ) && false !== strpos( $cf_three_rows[0]['error'], 'two@example.com' ) && false === strpos( $cf_three_rows[0]['error'], 'one@example.com' ) && false === strpos( $cf_three_rows[0]['error'], 'three@example.com' ),
	wp_json_encode( $cf_three_rows )
);
Checkflow_Branches::clear_failed_emails();

// ---------------------------------------------------------------------------
// 26h. The resend action checks the capability and the nonce before it runs.
// ---------------------------------------------------------------------------
if ( ! class_exists( 'Cf_Test_Die' ) ) {
	/** Turns wp_die() into an exception so the harness can assert on it. */
	class Cf_Test_Die extends Exception {}
}
$cf_die_filter = function () {
	return function ( $message, $title = '', $args = array() ) {
		throw new Cf_Test_Die( is_wp_error( $message ) ? $message->get_error_message() : wp_strip_all_tags( (string) $message ) );
	};
};
add_filter( 'wp_die_handler', $cf_die_filter );
add_filter( 'wp_die_ajax_handler', $cf_die_filter );
add_filter( 'wp_die_json_handler', $cf_die_filter );

wp_set_current_user( 0 );
$_POST['failure']    = '0';
$_REQUEST['failure'] = '0';
$cf_cap_message     = '';
try {
	Checkflow_Admin::resend_failed_email();
} catch ( Cf_Test_Die $cf_die ) {
	$cf_cap_message = $cf_die->getMessage();
}
cf_test_eq( 'resend refuses a user without manage_woocommerce', $cf_cap_message, 'Not allowed.' );

wp_set_current_user( 1 );
Checkflow_Branches::clear_failed_emails();
add_filter( 'pre_wp_mail', $cf_mail_fail, 10, 2 );
Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => 'guard@example.com' ) );
remove_filter( 'pre_wp_mail', $cf_mail_fail, 10 );
$cf_guard_before = count( Checkflow_Branches::failed_emails() );

$cf_guard_mail = 0;
$cf_count_mail = function () use ( &$cf_guard_mail ) {
	$cf_guard_mail++;
	return true;
};
add_filter( 'pre_wp_mail', $cf_count_mail, 10, 2 );
$_POST['failure']     = '0';
$_REQUEST['failure']  = '0';
$_POST['_wpnonce']    = 'not-a-nonce';
$_REQUEST['_wpnonce'] = 'not-a-nonce';
$cf_nonce_message     = '';
try {
	Checkflow_Admin::resend_failed_email();
} catch ( Cf_Test_Die $cf_die ) {
	$cf_nonce_message = $cf_die->getMessage();
}
remove_filter( 'pre_wp_mail', $cf_count_mail, 10 );
cf_test_assert( 'a bad nonce is refused', '' !== $cf_nonce_message && false !== stripos( $cf_nonce_message, 'expired' ), $cf_nonce_message );
cf_test_eq( 'a refused resend sends nothing', $cf_guard_mail, 0 );
cf_test_eq( 'a refused resend keeps the stored failure', count( Checkflow_Branches::failed_emails() ), $cf_guard_before );

remove_filter( 'wp_die_handler', $cf_die_filter );
remove_filter( 'wp_die_ajax_handler', $cf_die_filter );
remove_filter( 'wp_die_json_handler', $cf_die_filter );
unset( $_POST['failure'], $_REQUEST['failure'], $_POST['_wpnonce'], $_REQUEST['_wpnonce'] );
wp_set_current_user( 0 );
Checkflow_Branches::clear_failed_emails();

// ---------------------------------------------------------------------------
// 10. Add-on step types and self-stopping experiments (phase 3 API).
// ---------------------------------------------------------------------------
cf_test_assert( 'the built-in step types are registered', Checkflow_Step_Types::exists( 'checkout' ) && ! Checkflow_Step_Types::uses_commerce( 'landing' ) );
cf_test_assert( 'a built-in step type cannot be replaced', ! Checkflow_Step_Types::register( 'checkout', array( 'label' => 'Hijacked' ) ) );
cf_test_assert(
	'an add-on can register a step type',
	checkflow_register_step_type(
		'cftest_step',
		array(
			'label'    => 'Harness step',
			'render'   => function ( $step ) {
				return '<p class="harness-step">' . esc_html( $step->key ) . '</p>';
			},
		)
	)
);
$harness_types = Checkflow_Step_Types::labels();
cf_test_eq( 'the registered type is listed with its label', isset( $harness_types['cftest_step'] ) ? $harness_types['cftest_step'] : '', 'Harness step' );
cf_test_eq( 'a registered type is not a WooCommerce component', Checkflow_Step_Types::uses_commerce( 'cftest_step' ), false );

$harness_step       = new Checkflow_Step();
$harness_step->key  = 'harness';
$harness_step->type = 'cftest_step';
cf_test_eq( 'Checkflow renders an add-on step type', Checkflow_Steps::default_content( $harness_step, null, array(), null ), '<p class="harness-step">harness</p>' );

$type_document  = array(
	'format' => Checkflow_Portability::FORMAT,
	'funnel' => array( 'name' => 'Harness type import', 'slug' => 'harness-type-import' ),
	'steps'  => array(
		array(
			'key'      => 'harness',
			'type'     => 'cftest_step',
			'title'    => 'Harness',
			'settings' => array(),
			'variants' => array( array( 'label' => 'Control', 'weight' => 100, 'settings' => array() ) ),
		),
	),
);
$type_funnel_id = Checkflow_Portability::import_funnel( $type_document );
$type_funnel    = is_int( $type_funnel_id ) ? Checkflow_Repository::get( $type_funnel_id ) : null;
cf_test_eq( 'an import keeps a registered step type', $type_funnel && isset( $type_funnel->steps['harness'] ) ? $type_funnel->steps['harness']->type : '', 'cftest_step' );
if ( $type_funnel ) {
	Checkflow_Repository::delete( $type_funnel_id );
}

$unknown_document = $type_document;
$unknown_document['funnel']['slug'] = 'harness-unknown-import';
$unknown_document['steps'][0]['type'] = 'cftest_missing_type';
$unknown_funnel_id = Checkflow_Portability::import_funnel( $unknown_document );
$unknown_funnel    = is_int( $unknown_funnel_id ) ? Checkflow_Repository::get( $unknown_funnel_id ) : null;
cf_test_eq( 'an import falls back to custom for an unknown type', $unknown_funnel && isset( $unknown_funnel->steps['harness'] ) ? $unknown_funnel->steps['harness']->type : '', 'custom' );
if ( $unknown_funnel ) {
	Checkflow_Repository::delete( $unknown_funnel_id );
}

cf_test_assert( 'a conversion advantage is at least 95% likely to be best', Checkflow_Stats::probability_to_be_best( 10, 200, 40, 200 ) >= 0.95, 'p=' . Checkflow_Stats::probability_to_be_best( 10, 200, 40, 200 ) );
cf_test_assert( 'equal variants are a coin flip', abs( Checkflow_Stats::probability_to_be_best( 10, 200, 10, 200 ) - 0.5 ) < 0.01, 'p=' . Checkflow_Stats::probability_to_be_best( 10, 200, 10, 200 ) );
cf_test_eq( 'a variant with no views is a coin flip', Checkflow_Stats::probability_to_be_best( 0, 0, 0, 0 ), 0.5 );

$experiment_document = array(
	'format' => Checkflow_Portability::FORMAT,
	'funnel' => array( 'name' => 'Harness experiment', 'slug' => 'harness-experiment' ),
	'steps'  => array(
		array(
			'key'      => 'upsell',
			'type'     => 'checkout',
			'title'    => 'Harness checkout',
			'settings' => array( 'variant_autostop' => 1 ),
			'variants' => array(
				array( 'label' => 'Control', 'weight' => 50, 'settings' => array() ),
				array( 'label' => 'Short copy', 'weight' => 50, 'settings' => array() ),
			),
		),
	),
);
$experiment_id   = Checkflow_Portability::import_funnel( $experiment_document );
$experiment      = is_int( $experiment_id ) ? Checkflow_Repository::get( $experiment_id ) : null;
$experiment_step = $experiment && isset( $experiment->steps['upsell'] ) ? $experiment->steps['upsell'] : null;

if ( $experiment_step ) {
	$control = null;
	$variant = null;
	foreach ( $experiment_step->variants as $candidate ) {
		if ( 'Control' === $candidate->label ) {
			$control = $candidate;
		} else {
			$variant = $candidate;
		}
	}
	cf_test_assert( 'the experiment has a control and a variant', $control && $variant, 'control=' . ( $control ? $control->id : 0 ) . ' variant=' . ( $variant ? $variant->id : 0 ) );

	if ( $control && $variant ) {
		$experiment_args = array(
			'funnel_id'  => $experiment->id,
			'step_id'    => $experiment_step->id,
			'variant_id' => $control->id,
		);
		for ( $i = 0; $i < 200; $i++ ) {
			Checkflow_Events::record( 'view', $experiment_args + array( 'session_id' => 'cf-exp-a-' . $i ) );
			Checkflow_Events::record( 'view', array( 'session_id' => 'cf-exp-b-' . $i, 'variant_id' => $variant->id ) + $experiment_args );
		}
		for ( $i = 0; $i < 10; $i++ ) {
			Checkflow_Events::record( 'order_created', $experiment_args + array( 'session_id' => 'cf-exp-a-' . $i, 'value' => 10 ) );
		}
		for ( $i = 0; $i < 40; $i++ ) {
			Checkflow_Events::record( 'order_created', array( 'session_id' => 'cf-exp-b-' . $i, 'variant_id' => $variant->id, 'value' => 10 ) + $experiment_args );
		}

		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Checkflow_Schema::table( 'events' ) . ' SET created_at = %s WHERE funnel_id = %d AND step_id = %d', gmdate( 'Y-m-d H:i:s', time() - ( 8 * DAY_IN_SECONDS ) ), (int) $experiment->id, (int) $experiment_step->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$winner = Checkflow_Stats::auto_stop( $experiment_step );
		cf_test_eq( 'the experiment stops on its winning variant', $winner ? $winner->id : 0, $variant->id );
		$served = Checkflow_Variants::for_step( $experiment_step );
		cf_test_eq( 'the winner is served to the rest of the traffic', $served ? $served->id : 0, $variant->id );

		$experiment_report = Checkflow_Stats::variants( $experiment_step, 30 );
		$by_label          = array();
		foreach ( $experiment_report as $report_row ) {
			$by_label[ $report_row['variant']->label ] = $report_row;
		}
		cf_test_assert(
			'every variant in the report has enough views',
			count( $experiment_report ) === 2 && ! empty( $by_label['Control']['enough'] ) && ! empty( $by_label['Short copy']['enough'] ),
			count( $experiment_report ) . ' rows, report=' . wp_json_encode( $experiment_report )
		);
		cf_test_eq( 'the leading variant is the winner', isset( $by_label['Short copy'] ) ? $by_label['Short copy']['leader'] : null, true );
		cf_test_eq( 'the control is not the leader', isset( $by_label['Control'] ) ? $by_label['Control']['leader'] : null, false );

		// The Statistics screen builds its chance column and its auto-stop
		// pill from the report it already loaded, without a second query.
		$counts_report   = Checkflow_Stats::variant_report(
			array(
				$control->id => array( 'views' => 200, 'orders' => 10 ),
				$variant->id => array( 'views' => 200, 'orders' => 40 ),
			),
			$experiment_step->variants()
		);
		$counts_by_label = array();
		foreach ( $counts_report as $counts_row ) {
			$counts_by_label[ $counts_row['variant']->label ] = $counts_row;
		}
		cf_test_eq( 'a report from loaded counts marks the leader', isset( $counts_by_label['Short copy'] ) ? $counts_by_label['Short copy']['leader'] : null, true );
		cf_test_eq( 'a report from loaded counts does not lead the control', isset( $counts_by_label['Control'] ) ? $counts_by_label['Control']['leader'] : null, false );
		cf_test_assert(
			'a report from loaded counts reaches auto-stop confidence',
			isset( $counts_by_label['Short copy'] ) && $counts_by_label['Short copy']['chance'] >= Checkflow_Stats::AUTOSTOP_CONFIDENCE,
			'chance=' . ( isset( $counts_by_label['Short copy'] ) ? $counts_by_label['Short copy']['chance'] : -1 )
		);
		cf_test_eq(
			'a loaded report stops the experiment without another query',
			( $no_query_winner = Checkflow_Stats::auto_stop( $experiment_step, 30, $counts_report ) ) ? $no_query_winner->id : 0,
			$variant->id
		);

		// A returning shopper keeps what they saw: the winner only goes to
		// a visitor with no stored assignment yet.
		$assignments_prop = new ReflectionProperty( 'Checkflow_Variants', 'assignments' );
		$assignments_prop->setAccessible( true );
		$resolved_prop = new ReflectionProperty( 'Checkflow_Variants', 'resolved' );
		$resolved_prop->setAccessible( true );

		$resolved_prop->setValue( null, array() );
		$assignments_prop->setValue( null, array( $experiment_step->id => $control->id ) );
		$sticky = Checkflow_Variants::for_step( $experiment_step );
		cf_test_eq( 'a returning shopper keeps the control they saw', $sticky ? $sticky->id : 0, $control->id );

		$resolved_prop->setValue( null, array() );
		$assignments_prop->setValue( null, array() );
		$fresh = Checkflow_Variants::for_step( $experiment_step );
		cf_test_eq( 'a visitor with no assignment gets the winner', $fresh ? $fresh->id : 0, $variant->id );
		cf_test_eq( 'the served winner becomes the stored assignment', Checkflow_Variants::assignments(), array( $experiment_step->id => $variant->id ) );

		// No data or a tie means no badge: a leader pill must name the
		// variant that is actually ahead.
		$empty_report = Checkflow_Stats::variant_report( array(), $experiment_step->variants() );
		$empty_leader = false;
		foreach ( $empty_report as $empty_row ) {
			if ( ! empty( $empty_row['leader'] ) ) {
				$empty_leader = true;
			}
		}
		cf_test_eq( 'an experiment with no data has no leading variant', $empty_leader, false );

		$assignments_prop->setValue( null, null );
		$resolved_prop->setValue( null, array() );

		// The switch and the winner's own window are both respected by the
		// runtime path that serves a winner.
		$auto_stop_winner = new ReflectionMethod( 'Checkflow_Variants', 'auto_stop_winner' );
		$auto_stop_winner->setAccessible( true );
		$experiment_step->settings['variant_autostop'] = 0;
		cf_test_eq( 'the switch off means no auto-stop winner', $auto_stop_winner->invoke( null, $experiment_step ), null );
		$experiment_step->settings['variant_autostop'] = 1;
		$variant->settings['schedule_end'] = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		cf_test_eq( 'a winner whose window closed is not served', $auto_stop_winner->invoke( null, $experiment_step ), null );
		unset( $variant->settings['schedule_end'] );
	}

	$wpdb->delete( $events_table, array( 'funnel_id' => (int) $experiment->id ) );
	Checkflow_Repository::delete( $experiment->id );
} else {
	cf_test_assert( 'the experiment funnel is readable', false );
}

// ---------------------------------------------------------------------------
// 28. Checkout block: the plugin's fields register through the Additional
//     Fields API, with conditional visibility and requirement.
// ---------------------------------------------------------------------------
$cf_block_config = array(
	'custom'      => array(
		array( 'key' => 'harness_custom_note', 'label' => 'Harness note', 'type' => 'text', 'required' => 1 ),
		array(
			'key'     => 'harness_custom_size',
			'label'   => 'Harness size',
			'type'    => 'select',
			'options' => array(
				array( 'value' => 's', 'label' => 'Small' ),
				array( 'value' => 'm', 'label' => 'Medium' ),
			),
		),
		array( 'key' => 'harness_custom_vat', 'label' => 'Harness VAT', 'type' => 'text', 'required' => 1 ),
		array( 'key' => 'harness_custom_spend', 'label' => 'Harness spend', 'type' => 'textarea', 'required' => 1 ),
		array( 'key' => 'harness_custom_items', 'label' => 'Harness items', 'type' => 'text', 'required' => 1 ),
		array( 'key' => 'harness_custom_total', 'label' => 'Harness total', 'type' => 'text', 'required' => 1 ),
	),
	'conditional' => array(
		array( 'field' => 'checkflow_harness_custom_vat', 'rules' => array( 'all' => array( array( 'source' => 'geo.country', 'operator' => 'is', 'value' => 'US' ) ) ) ),
		array( 'field' => 'checkflow_harness_custom_spend', 'rules' => array( 'all' => array( array( 'source' => 'customer.orders_count', 'operator' => 'gt', 'value' => 5 ) ) ) ),
		array( 'field' => 'checkflow_harness_custom_items', 'rules' => array( 'all' => array( array( 'source' => 'cart.items_count', 'operator' => 'gte', 'value' => 2 ) ) ) ),
		array( 'field' => 'checkflow_harness_custom_total', 'rules' => array( 'all' => array( array( 'source' => 'cart.total', 'operator' => 'gt', 'value' => 50 ) ) ) ),
	),
);
$cf_block_fields = Checkflow_Fields::block_fields( $cf_block_config );
cf_test_eq( 'custom fields register for the block', array_keys( $cf_block_fields ), array( 'checkflow/harness_custom_note', 'checkflow/harness_custom_size', 'checkflow/harness_custom_vat', 'checkflow/harness_custom_spend', 'checkflow/harness_custom_items', 'checkflow/harness_custom_total' ) );
cf_test_eq( 'a custom field uses the order location', isset( $cf_block_fields['checkflow/harness_custom_note']['location'] ) ? $cf_block_fields['checkflow/harness_custom_note']['location'] : '', 'order' );
cf_test_eq( 'a required custom field registers as required', isset( $cf_block_fields['checkflow/harness_custom_note']['required'] ) ? $cf_block_fields['checkflow/harness_custom_note']['required'] : null, true );
cf_test_eq( 'a textarea registers as a text field', isset( $cf_block_fields['checkflow/harness_custom_spend']['type'] ) ? $cf_block_fields['checkflow/harness_custom_spend']['type'] : '', 'text' );
cf_test_eq(
	'a select keeps its options',
	isset( $cf_block_fields['checkflow/harness_custom_size']['options'] ) ? $cf_block_fields['checkflow/harness_custom_size']['options'] : array(),
	array( array( 'value' => 's', 'label' => 'Small' ), array( 'value' => 'm', 'label' => 'Medium' ) )
);
$cf_block_vat_required = isset( $cf_block_fields['checkflow/harness_custom_vat']['required'] ) ? $cf_block_fields['checkflow/harness_custom_vat']['required'] : array();
$cf_block_vat_hidden   = isset( $cf_block_fields['checkflow/harness_custom_vat']['hidden'] ) ? $cf_block_fields['checkflow/harness_custom_vat']['hidden'] : array();
cf_test_eq(
	'a country rule follows the shipping address the cart uses',
	isset( $cf_block_vat_required['anyOf'][1] ) ? $cf_block_vat_required['anyOf'][1] : null,
	array( 'properties' => array(
		'cart'     => array( 'properties' => array( 'needs_shipping' => array( 'const' => true ) ) ),
		'customer' => array( 'properties' => array( 'shipping_address' => array( 'properties' => array( 'country' => array( 'const' => 'US' ) ) ) ) ),
	) )
);
cf_test_eq(
	'a country rule follows the billing address otherwise',
	isset( $cf_block_vat_required['anyOf'][0] ) ? $cf_block_vat_required['anyOf'][0] : null,
	array( 'properties' => array(
		'cart'     => array( 'properties' => array( 'needs_shipping' => array( 'const' => false ) ) ),
		'customer' => array( 'properties' => array( 'billing_address' => array( 'properties' => array( 'country' => array( 'const' => 'US' ) ) ) ) ),
	) )
);
cf_test_eq(
	'a country rule falls back to billing while the shipping address is empty',
	isset( $cf_block_vat_required['anyOf'][2] ) ? $cf_block_vat_required['anyOf'][2] : null,
	array( 'properties' => array(
		'cart'     => array( 'properties' => array( 'needs_shipping' => array( 'const' => true ) ) ),
		'customer' => array(
			'properties' => array(
				'shipping_address' => array( 'properties' => array( 'country' => array( 'const' => '' ) ) ),
				'billing_address'  => array( 'properties' => array( 'country' => array( 'const' => 'US' ) ) ),
			),
		),
	) )
);
cf_test_eq( 'a country rule hides on every address', isset( $cf_block_vat_hidden['anyOf'] ) ? count( $cf_block_vat_hidden['anyOf'] ) : 0, 3 );
cf_test_eq(
	'a country rule hides for the shipping address it follows',
	isset( $cf_block_vat_hidden['anyOf'][1] ) ? $cf_block_vat_hidden['anyOf'][1] : null,
	array( 'properties' => array(
		'cart'     => array( 'properties' => array( 'needs_shipping' => array( 'const' => true ) ) ),
		'customer' => array( 'properties' => array( 'shipping_address' => array( 'properties' => array( 'country' => array( 'not' => array( 'const' => 'US' ) ) ) ) ) ),
	) )
);
cf_test_eq(
	'a cart item count rule requires the field',
	isset( $cf_block_fields['checkflow/harness_custom_items']['required'] ) ? $cf_block_fields['checkflow/harness_custom_items']['required'] : null,
	array( 'cart' => array( 'properties' => array( 'items_count' => array( 'minimum' => 2 ) ) ) )
);
cf_test_eq(
	'a cart item count rule hides the field when it fails',
	isset( $cf_block_fields['checkflow/harness_custom_items']['hidden'] ) ? $cf_block_fields['checkflow/harness_custom_items']['hidden'] : null,
	array( 'cart' => array( 'properties' => array( 'items_count' => array( 'exclusiveMaximum' => 2 ) ) ) )
);
cf_test_eq(
	'a cart total rule compares in minor units',
	isset( $cf_block_fields['checkflow/harness_custom_total']['required'] ) ? $cf_block_fields['checkflow/harness_custom_total']['required'] : null,
	array( 'cart' => array( 'properties' => array( 'totals' => array( 'properties' => array( 'total_price' => array( 'exclusiveMinimum' => (int) round( 50 * pow( 10, wc_get_price_decimals() ) ) ) ) ) ) ) )
);
cf_test_eq(
	'a rule the block cannot describe is not required',
	isset( $cf_block_fields['checkflow/harness_custom_spend']['required'] ) ? $cf_block_fields['checkflow/harness_custom_spend']['required'] : null,
	false
);
cf_test_assert(
	'the field condition picker lists the custom fields',
	isset( Checkflow_Fields::conditional_fields( $cf_block_config )['checkflow_harness_custom_note'] )
);
$cf_posted_geo = array(
	'billing_state'    => 'THR',
	'billing_postcode' => '10001',
	'billing_city'     => 'Tehran',
	'shipping_state'   => 'ESF',
	'shipping_postcode' => '90210',
	'shipping_city'    => 'Isfahan',
);
$cf_geo_shipping = Checkflow_Fields::geo_from_posted_data( $cf_posted_geo, true );
cf_test_eq( 'classic geo reads the posted shipping state', $cf_geo_shipping['state'], 'ESF' );
cf_test_eq( 'classic geo reads the posted shipping postcode', $cf_geo_shipping['postcode'], '90210' );
cf_test_eq( 'classic geo reads the posted shipping city', $cf_geo_shipping['city'], 'Isfahan' );
$cf_geo_billing = Checkflow_Fields::geo_from_posted_data( $cf_posted_geo, false );
cf_test_eq( 'classic geo reads billing when the cart does not ship', $cf_geo_billing['state'], 'THR' );
$cf_posted_empty_shipping                  = $cf_posted_geo;
$cf_posted_empty_shipping['shipping_city'] = '';
$cf_geo_fallback                           = Checkflow_Fields::geo_from_posted_data( $cf_posted_empty_shipping, true );
cf_test_eq( 'classic geo falls back to billing for an empty shipping field', $cf_geo_fallback['city'], 'Tehran' );

if ( function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
	$cf_block_registered = woocommerce_register_additional_checkout_field( $cf_block_fields['checkflow/harness_custom_note'] );
	cf_test_assert( 'WooCommerce accepts the custom field', ! is_wp_error( $cf_block_registered ), is_wp_error( $cf_block_registered ) ? $cf_block_registered->get_error_message() : '' );
}

$cf_block_order = function_exists( 'wc_create_order' ) ? wc_create_order() : null;
if ( $cf_block_order && ! is_wp_error( $cf_block_order ) ) {
	Checkflow_Fields::mirror_block_value( 'checkflow/harness_custom_note', 'Harness value', 'other', $cf_block_order );
	cf_test_eq( 'a block value is saved under the classic meta key', $cf_block_order->get_meta( '_checkflow_harness_custom_note' ), 'Harness value' );
	Checkflow_Fields::mirror_block_value( 'harness/another-field', 'Other', 'other', $cf_block_order );
	cf_test_eq( 'another plugin field is not mirrored', $cf_block_order->get_meta( '_checkflow_another-field' ), '' );
	$cf_block_order->delete( true );
} else {
	cf_test_assert( 'the block value test order is creatable', false );
}

// ---------------------------------------------------------------------------
// Server-side invoice PDF.
// ---------------------------------------------------------------------------
$cf_pdf_order = function_exists( 'wc_create_order' ) ? wc_create_order() : null;
if ( $cf_pdf_order && ! is_wp_error( $cf_pdf_order ) && $product ) {
	$cf_pdf_order->add_product( $product, 1 );
	$cf_pdf_order->set_address(
		array(
			'first_name' => 'PDF',
			'last_name'  => 'Tester',
			'address_1'  => '1 Invoice Way',
			'city'       => 'Tehran',
			'country'    => 'IR',
		),
		'billing'
	);
	$cf_pdf_order->calculate_totals();
	$cf_pdf_order->save();
	$cf_pdf = Checkflow_Invoice::pdf( $cf_pdf_order );
	cf_test_assert( 'the invoice PDF is generated', is_string( $cf_pdf ) && 0 === strpos( $cf_pdf, '%PDF' ), is_wp_error( $cf_pdf ) ? $cf_pdf->get_error_message() : 'not a PDF' );
	cf_test_assert( 'the invoice PDF has content', is_string( $cf_pdf ) && strlen( $cf_pdf ) > 1000, 'bytes=' . ( is_string( $cf_pdf ) ? strlen( $cf_pdf ) : 0 ) );
	$cf_pdf_url = Checkflow_Invoice::pdf_url( $cf_pdf_order );
	cf_test_assert( 'the PDF link carries the order and its key', false !== strpos( $cf_pdf_url, 'checkflow_invoice_pdf' ) && false !== strpos( $cf_pdf_url, $cf_pdf_order->get_order_key() ) );
	$cf_pdf_order->set_address(
		array(
			'first_name' => 'محسن',
			'last_name'  => 'احمدی',
			'address_1'  => 'خیابان ولیعصر، پلاک ۱۲',
			'city'       => 'تهران',
			'country'    => 'IR',
			'phone'      => '۰۹۱۲۳۴۵۶۷۸۹',
		),
		'billing'
	);
	$cf_pdf_order->save();
	$cf_pdf_fa = Checkflow_Invoice::pdf( $cf_pdf_order );
	cf_test_assert( 'the invoice PDF renders a Persian address', is_string( $cf_pdf_fa ) && 0 === strpos( $cf_pdf_fa, '%PDF' ), is_wp_error( $cf_pdf_fa ) ? $cf_pdf_fa->get_error_message() : 'not a PDF' );
	$cf_pdf_order->set_address(
		array(
			'first_name' => "می\u{200C}خواهم",
			'last_name'  => 'آزمایش',
			'address_1'  => "خیابان\u{200F} ولیعصر",
			'city'       => 'تهران',
			'country'    => 'IR',
		),
		'billing'
	);
	$cf_pdf_order->save();
	$cf_pdf_stress = Checkflow_Invoice::pdf( $cf_pdf_order );
	cf_test_assert( 'the invoice PDF survives direction marks and joiners', is_string( $cf_pdf_stress ) && 0 === strpos( $cf_pdf_stress, '%PDF' ), is_wp_error( $cf_pdf_stress ) ? $cf_pdf_stress->get_error_message() : 'not a PDF' );
	$cf_pdf_order->delete( true );
} else {
	cf_test_assert( 'the invoice PDF test order is creatable', false );
}

// ---------------------------------------------------------------------------
// Post-purchase offer charging request.
// ---------------------------------------------------------------------------
$cf_charge_order = function_exists( 'wc_create_order' ) ? wc_create_order() : null;
if ( $cf_charge_order && ! is_wp_error( $cf_charge_order ) && $product ) {
	$cf_charge_order->add_product( $product, 1 );
	$cf_charge_order->calculate_totals();
	$cf_charge_order->save();
	$cf_charge_args = null;
	$cf_charge_capture = function ( $charge, $order, $offer ) use ( &$cf_charge_args ) {
		$cf_charge_args = array( $charge, $offer['id'] );
	};
	add_action( 'checkflow_charge_upsell', $cf_charge_capture, 10, 3 );
	$cf_apply_offer = new ReflectionMethod( 'Checkflow_Offers', 'apply_to_order' );
	$cf_apply_offer->setAccessible( true );
	$cf_applied = $cf_apply_offer->invoke(
		null,
		$cf_charge_order,
		array( 'id' => 'cftest-charge', 'product_id' => $product->get_id(), 'price' => 5, 'quantity' => 1, 'title' => 'Charge test', 'charge' => '1' )
	);
	remove_action( 'checkflow_charge_upsell', $cf_charge_capture, 10 );
	cf_test_assert( 'an offer with charging enabled is added to the order', true === $cf_applied, is_wp_error( $cf_applied ) ? $cf_applied->get_error_message() : '' );
	cf_test_assert( 'the gateway action receives the charge request', array( true, 'cftest-charge' ) === $cf_charge_args, wp_json_encode( $cf_charge_args ) );
	cf_test_eq( 'an order Checkflow cannot charge is marked unavailable', $cf_charge_order->get_meta( '_checkflow_offer_charge' ), 'unavailable' );
	cf_test_eq( 'the offer stays on an order Checkflow cannot charge', count( $cf_charge_order->get_items() ), 2 );
	$cf_charge_order->delete( true );
} else {
	cf_test_assert( 'the offer charge test order is creatable', false );
}

// ---------------------------------------------------------------------------
// Persian and Arabic PDF text.
// ---------------------------------------------------------------------------
cf_test_eq( 'Arabic text is right-to-left', Checkflow_PDF_Text::direction( 'سلام' ), 'rtl' );
cf_test_eq( 'Latin text is left-to-right', Checkflow_PDF_Text::direction( 'Hello' ), 'ltr' );
cf_test_eq( 'a leading number does not set the direction', Checkflow_PDF_Text::direction( '123 سلام' ), 'rtl' );
cf_test_eq( 'two joined behs take the initial then final form', Checkflow_PDF_Text::shape( 'بب' ), "\u{FE91}\u{FE90}" );
cf_test_eq( 'a right-joining alef breaks the join', Checkflow_PDF_Text::shape( 'ابا' ), "\u{FE8D}\u{FE91}\u{FE8E}" );
cf_test_eq( 'lam and alef become one ligature', Checkflow_PDF_Text::shape( 'لا' ), "\u{FEFB}" );
cf_test_eq( 'a lam-alef after a joining letter takes the final ligature', Checkflow_PDF_Text::shape( 'بلا' ), "\u{FE91}\u{FEFC}" );
cf_test_eq( 'a zero-width non-joiner stops the join', Checkflow_PDF_Text::shape( "ب\u{200C}ب" ), "\u{FE8F}\u{200C}\u{FE8F}" );
cf_test_eq( 'visual order reverses shaped Arabic', Checkflow_PDF_Text::display( 'ابا' ), "\u{FE8E}\u{FE91}\u{FE8D}" );
cf_test_eq( 'brackets mirror in right-to-left text', Checkflow_PDF_Text::visual( '(ب', 'rtl' ), 'ب)' );
cf_test_eq( 'invisible direction marks are dropped', Checkflow_PDF_Text::clean( "تهران\u{200F}", null ), 'تهران' );
cf_test_assert( 'a zero-width non-joiner never reaches the PDF', false === strpos( Checkflow_PDF_Text::display( "می\u{200C}خواهم" ), "\u{200C}" ), rawurlencode( Checkflow_PDF_Text::display( "می\u{200C}خواهم" ) ) );
$cf_glyphs = function ( $code ) {
	return $code < 0x1F000;
};
cf_test_assert( 'a glyph the font lacks becomes a question mark', false !== strpos( Checkflow_PDF_Text::display( 'احمد 😀 رضایی', $cf_glyphs ), '?' ) );
cf_test_assert( 'the unsupported glyph is replaced, not drawn', false === strpos( Checkflow_PDF_Text::display( 'احمد 😀 رضایی', $cf_glyphs ), "\u{1F600}" ) );
$cf_no_marks   = function ( $code ) {
	return $code < 0x064B || $code > 0x065F;
};
$cf_diacritics = Checkflow_PDF_Text::display( 'مُحَمَّد', $cf_no_marks );
cf_test_assert( 'a diacritic the font lacks is dropped, not boxed', false === strpos( $cf_diacritics, '?' ) && false === strpos( $cf_diacritics, "\u{064F}" ), rawurlencode( $cf_diacritics ) );
cf_test_eq( 'pre-shaped letters are shaped again', Checkflow_PDF_Text::shape( "\u{FEB3}\u{FEE0}\u{FE8E}" ), Checkflow_PDF_Text::shape( 'سلا' ) );
cf_test_assert( 'wrapping measures text without invisible marks', false === strpos( implode( ' ', Checkflow_PDF_Text::wrap( "تهران\u{200F} مرکزی", 'strlen', 100 ) ), "\u{200F}" ), rawurlencode( implode( ' ', Checkflow_PDF_Text::wrap( "تهران\u{200F} مرکزی", 'strlen', 100 ) ) ) );
cf_test_assert( 'numbers keep their order inside Persian text', 0 === strpos( Checkflow_PDF_Text::display( 'سلام 123' ), '123' ), Checkflow_PDF_Text::display( 'سلام 123' ) );
cf_test_eq( 'Persian digits keep their order', Checkflow_PDF_Text::display( '۰۹۱۲۳۴۵۶۷۸۹' ), '۰۹۱۲۳۴۵۶۷۸۹' );
cf_test_assert( 'a phone number inside Persian text keeps its order', 0 === strpos( Checkflow_PDF_Text::display( 'تماس ۰۹۱۲۳۴۵۶۷۸۹' ), '۰۹۱۲۳۴۵۶۷۸۹' ), Checkflow_PDF_Text::display( 'تماس ۰۹۱۲۳۴۵۶۷۸۹' ) );
$cf_invoice_text = new ReflectionMethod( 'Checkflow_Invoice', 'pdf_text' );
$cf_invoice_text->setAccessible( true );
cf_test_eq( 'an address keeps its line breaks', $cf_invoice_text->invoke( null, 'a<br/>b' ), "a\nb" );
cf_test_eq( 'long text wraps at the measured width', Checkflow_PDF_Text::wrap( 'aa bb cc', 'strlen', 5 ), array( 'aa bb', 'cc' ) );

// ---------------------------------------------------------------------------
// Stripe off-session charging.
// ---------------------------------------------------------------------------
$cf_stripe_settings_before = get_option( 'woocommerce_stripe_settings', null );
update_option(
	'woocommerce_stripe_settings',
	array(
		'enabled'         => 'yes',
		'testmode'        => 'yes',
		'test_secret_key' => 'sk_test_harness',
		'secret_key'      => 'sk_live_harness',
	)
);

$cf_http_calls    = array();
$cf_http_response = null;
$cf_http_stub     = function ( $pre, $args, $url ) use ( &$cf_http_calls, &$cf_http_response ) {
	$cf_http_calls[] = array( 'url' => $url, 'args' => $args );
	if ( null === $cf_http_response ) {
		return new WP_Error( 'cf_http_offline', 'The harness has no response queued.' );
	}
	return $cf_http_response;
};
add_filter( 'pre_http_request', $cf_http_stub, 10, 3 );

$cf_apply_offer = new ReflectionMethod( 'Checkflow_Offers', 'apply_to_order' );
$cf_apply_offer->setAccessible( true );

$cf_make_stripe_order = function ( $product, $method = 'stripe', $source = 'pm_test_card', $paid = true ) {
	$order = wc_create_order();
	if ( ! $order || is_wp_error( $order ) ) {
		return null;
	}
	$order->add_product( $product, 1 );
	$order->set_payment_method( $method );
	$order->set_currency( 'USD' );
	$order->update_meta_data( '_stripe_customer_id', 'cus_test' );
	if ( $source ) {
		$order->update_meta_data( '_stripe_source_id', $source );
	}
	$order->calculate_totals();
	if ( $paid ) {
		$order->set_status( 'processing' );
	}
	$order->save();
	return $order;
};

$cf_http_response = array(
	'headers'  => array(),
	'body'     => wp_json_encode(
		array(
			'id'            => 'pi_test_123',
			'status'        => 'succeeded',
			'amount'        => 500,
			'currency'      => 'usd',
			'latest_charge' => 'ch_test_123',
		)
	),
	'response' => array(
		'code'    => 200,
		'message' => 'OK',
	),
	'cookies'  => array(),
);
$cf_stripe_order = $product ? $cf_make_stripe_order( $product ) : null;
if ( $cf_stripe_order ) {
	$cf_stripe_offer = array(
		'id'         => 'cfstripe-ok',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'Stripe upsell',
		'charge'     => '1',
	);
	$cf_stripe_result = $cf_apply_offer->invoke( null, $cf_stripe_order, $cf_stripe_offer );
	cf_test_assert( 'a charged Stripe offer stays on the order', true === $cf_stripe_result, is_wp_error( $cf_stripe_result ) ? $cf_stripe_result->get_error_message() : '' );
	cf_test_eq( 'the Stripe charge is recorded on the order', $cf_stripe_order->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_stripe_records = $cf_stripe_order->get_meta( '_checkflow_offer_charges' );
	cf_test_eq( 'the PaymentIntent is stored with the offer', isset( $cf_stripe_records['cfstripe-ok']['intent'] ) ? $cf_stripe_records['cfstripe-ok']['intent'] : '', 'pi_test_123' );
	cf_test_eq( 'the charged offer keeps its line item', count( $cf_stripe_order->get_items() ), 2 );
	cf_test_eq( 'one Stripe request is made', count( $cf_http_calls ), 1 );

	$cf_stripe_args = $cf_http_calls ? $cf_http_calls[0]['args'] : array();
	$cf_stripe_body = array();
	if ( isset( $cf_stripe_args['body'] ) ) {
		parse_str( $cf_stripe_args['body'], $cf_stripe_body );
	}
	cf_test_eq( 'the offer amount is sent in cents', isset( $cf_stripe_body['amount'] ) ? $cf_stripe_body['amount'] : '', '500' );
	cf_test_eq( 'the charge is off-session', isset( $cf_stripe_body['off_session'] ) ? $cf_stripe_body['off_session'] : '', 'true' );
	cf_test_eq( 'the charge uses the saved payment method', isset( $cf_stripe_body['payment_method'] ) ? $cf_stripe_body['payment_method'] : '', 'pm_test_card' );
	cf_test_eq( 'the charge carries the Stripe customer', isset( $cf_stripe_body['customer'] ) ? $cf_stripe_body['customer'] : '', 'cus_test' );
	cf_test_eq( 'the charge names the Checkflow offer', isset( $cf_stripe_body['metadata']['checkflow_offer'] ) ? $cf_stripe_body['metadata']['checkflow_offer'] : '', 'cfstripe-ok' );
	cf_test_assert( 'the request is idempotent per order and offer', isset( $cf_stripe_args['headers']['Idempotency-Key'] ) && false !== strpos( $cf_stripe_args['headers']['Idempotency-Key'], 'cfstripe-ok' ), wp_json_encode( isset( $cf_stripe_args['headers'] ) ? $cf_stripe_args['headers'] : array() ) );
	cf_test_eq( 'the test key is used, never the live key', isset( $cf_stripe_args['headers']['Authorization'] ) ? $cf_stripe_args['headers']['Authorization'] : '', 'Bearer sk_test_harness' );

	$cf_stripe_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_stripe_order->get_id() ) ) as $cf_note ) {
		$cf_stripe_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the order note records the Stripe charge', false !== strpos( $cf_stripe_notes, 'Stripe charged' ) && false !== strpos( $cf_stripe_notes, 'ch_test_123' ), $cf_stripe_notes );

	Checkflow_Stripe_Charging::charge( true, $cf_stripe_order, $cf_stripe_offer );
	cf_test_eq( 'a second charge request for the same offer is ignored', count( $cf_http_calls ), 1 );
	$cf_stripe_order->delete( true );
} else {
	cf_test_assert( 'the Stripe test order is creatable', false );
}

$cf_http_calls    = array();
$cf_http_response = array(
	'headers'  => array(),
	'body'     => wp_json_encode(
		array(
			'error' => array(
				'message'     => 'Your card was declined.',
				'code'        => 'card_declined',
				'decline_code' => 'insufficient_funds',
			),
		)
	),
	'response' => array(
		'code'    => 402,
		'message' => 'Payment Required',
	),
	'cookies'  => array(),
);
$cf_decline_order = $product ? $cf_make_stripe_order( $product ) : null;
if ( $cf_decline_order ) {
	$cf_decline_total  = $cf_decline_order->get_total();
	$cf_decline_offer  = array(
		'id'         => 'cfstripe-decline',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'Declined upsell',
		'charge'     => '1',
	);
	$cf_decline_result = $cf_apply_offer->invoke( null, $cf_decline_order, $cf_decline_offer );
	cf_test_assert( 'a declined charge returns an error', is_wp_error( $cf_decline_result ) && 'checkflow_offer_charge_failed' === $cf_decline_result->get_error_code(), is_wp_error( $cf_decline_result ) ? $cf_decline_result->get_error_code() : 'no error' );
	cf_test_eq( 'the declined charge is recorded as failed', $cf_decline_order->get_meta( '_checkflow_offer_charge' ), 'failed' );
	cf_test_eq( 'the declined offer is removed from the order', count( $cf_decline_order->get_items() ), 1 );
	cf_test_eq( 'the total goes back to what the shopper paid', $cf_decline_order->get_total(), $cf_decline_total );
	cf_test_eq( 'the declined offer can be shown again', array(), array_values( array_filter( (array) $cf_decline_order->get_meta( '_checkflow_offers_taken' ) ) ) );
	$cf_decline_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_decline_order->get_id() ) ) as $cf_note ) {
		$cf_decline_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the order note explains the decline', false !== strpos( $cf_decline_notes, 'Your card was declined.' ), $cf_decline_notes );

	$cf_http_calls    = array();
	$cf_http_response = array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'id' => 'pi_test_retry', 'status' => 'succeeded', 'amount' => 500, 'currency' => 'usd' ) ),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
	);
	$cf_retry_result = $cf_apply_offer->invoke( null, $cf_decline_order, $cf_decline_offer );
	cf_test_assert( 'the shopper can accept the same offer again', true === $cf_retry_result, is_wp_error( $cf_retry_result ) ? $cf_retry_result->get_error_message() : '' );
	cf_test_eq( 'the retry is charged', $cf_decline_order->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_retry_key = $cf_http_calls ? $cf_http_calls[0]['args']['headers']['Idempotency-Key'] : '';
	cf_test_assert( 'a retry uses a fresh idempotency key', '-2' === substr( $cf_retry_key, -2 ), $cf_retry_key );
	$cf_decline_order->delete( true );
} else {
	cf_test_assert( 'the declined charge test order is creatable', false );
}

$cf_http_calls  = array();
$cf_cod_order   = $product ? $cf_make_stripe_order( $product, 'cod', '' ) : null;
if ( $cf_cod_order ) {
	$cf_cod_result = $cf_apply_offer->invoke(
		null,
		$cf_cod_order,
		array(
			'id'         => 'cfstripe-cod',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Cash on delivery upsell',
			'charge'     => '1',
		)
	);
	cf_test_assert( 'an order paid with another gateway is not charged', true === $cf_cod_result, is_wp_error( $cf_cod_result ) ? $cf_cod_result->get_error_message() : '' );
	cf_test_eq( 'the unsupported gateway is recorded', $cf_cod_order->get_meta( '_checkflow_offer_charge' ), 'unavailable' );
	cf_test_eq( 'no Stripe request is sent for another gateway', count( $cf_http_calls ), 0 );
	cf_test_eq( 'the offer stays on the other gateway order', count( $cf_cod_order->get_items() ), 2 );
	$cf_cod_order->delete( true );
} else {
	cf_test_assert( 'the other gateway test order is creatable', false );
}

$cf_http_calls   = array();
$cf_nocard_order = $product ? $cf_make_stripe_order( $product, 'stripe', '' ) : null;
if ( $cf_nocard_order ) {
	$cf_nocard_result = $cf_apply_offer->invoke(
		null,
		$cf_nocard_order,
		array(
			'id'         => 'cfstripe-nocard',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'No card upsell',
			'charge'     => '1',
		)
	);
	cf_test_assert( 'a Stripe order without a saved card fails', is_wp_error( $cf_nocard_result ) && 'checkflow_offer_charge_failed' === $cf_nocard_result->get_error_code(), is_wp_error( $cf_nocard_result ) ? $cf_nocard_result->get_error_code() : 'no error' );
	cf_test_eq( 'the missing card is recorded', $cf_nocard_order->get_meta( '_checkflow_offer_charge' ), 'failed' );
	cf_test_eq( 'nothing is sent without a card', count( $cf_http_calls ), 0 );
	cf_test_eq( 'the offer is removed when nothing could be charged', count( $cf_nocard_order->get_items() ), 1 );
	$cf_nocard_order->delete( true );
} else {
	cf_test_assert( 'the missing card test order is creatable', false );
}

$cf_http_calls   = array();
$cf_unpaid_order = $product ? $cf_make_stripe_order( $product, 'stripe', 'pm_test_card', false ) : null;
if ( $cf_unpaid_order ) {
	$cf_unpaid_result = $cf_apply_offer->invoke(
		null,
		$cf_unpaid_order,
		array(
			'id'         => 'cfstripe-unpaid',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Unpaid upsell',
			'charge'     => '1',
		)
	);
	cf_test_assert( 'an unpaid order does not fail the offer', true === $cf_unpaid_result, is_wp_error( $cf_unpaid_result ) ? $cf_unpaid_result->get_error_message() : '' );
	cf_test_eq( 'an unpaid order is left uncharged', $cf_unpaid_order->get_meta( '_checkflow_offer_charge' ), 'unavailable' );
	cf_test_eq( 'no card is charged before the order is paid', count( $cf_http_calls ), 0 );
	cf_test_eq( 'the offer stays on the unpaid order', count( $cf_unpaid_order->get_items() ), 2 );
	$cf_unpaid_order->delete( true );
} else {
	cf_test_assert( 'the unpaid test order is creatable', false );
}

// ---------------------------------------------------------------------------
// 27b. A processing charge is settled later, not left pending forever.
// ---------------------------------------------------------------------------
Checkflow_Stripe_Charging::ensure_schedule();
cf_test_assert( 'the pending charge sweep is scheduled', false !== wp_next_scheduled( 'checkflow_reconcile_offer_charges' ) );

$cf_http_calls    = array();
$cf_http_response = array(
	'headers'  => array(),
	'body'     => wp_json_encode( array( 'id' => 'pi_pending_1', 'status' => 'processing', 'amount' => 500, 'currency' => 'usd' ) ),
	'response' => array(
		'code'    => 200,
		'message' => 'OK',
	),
	'cookies'  => array(),
);
$cf_pending_order = $product ? $cf_make_stripe_order( $product ) : null;
if ( $cf_pending_order ) {
	$cf_pending_result = $cf_apply_offer->invoke(
		null,
		$cf_pending_order,
		array(
			'id'         => 'cfstripe-pending',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Pending upsell',
			'charge'     => '1',
		)
	);
	cf_test_assert( 'a processing charge keeps the offer', true === $cf_pending_result, is_wp_error( $cf_pending_result ) ? $cf_pending_result->get_error_message() : '' );
	cf_test_eq( 'a processing charge is recorded as pending', $cf_pending_order->get_meta( '_checkflow_offer_charge' ), 'processing' );
	$cf_pending_id = $cf_pending_order->get_id();

	$cf_http_calls    = array();
	$cf_http_response = array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'id' => 'pi_pending_1', 'status' => 'succeeded', 'latest_charge' => 'ch_pending_1' ) ),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
	);
	delete_transient( 'checkflow_offer_reconcile_lock' );
	Checkflow_Stripe_Charging::reconcile();
	$cf_pending_calls = array_values(
		array_filter(
			$cf_http_calls,
			function ( $call ) {
				return isset( $call['url'] ) && false !== strpos( $call['url'], 'pi_pending_1' );
			}
		)
	);
	cf_test_assert( 'reconcile reads the stored PaymentIntent', 1 === count( $cf_pending_calls ), wp_json_encode( $cf_http_calls ) );
	cf_test_eq( 'the lookup uses the Stripe secret key', isset( $cf_pending_calls[0]['args']['headers']['Authorization'] ) ? $cf_pending_calls[0]['args']['headers']['Authorization'] : '', 'Bearer sk_test_harness' );
	$cf_pending_reloaded = wc_get_order( $cf_pending_id );
	cf_test_eq( 'a succeeded intent settles as charged', $cf_pending_reloaded->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_pending_records = $cf_pending_reloaded->get_meta( '_checkflow_offer_charges' );
	cf_test_eq( 'the settled record stores the charge id', isset( $cf_pending_records['cfstripe-pending']['charge'] ) ? $cf_pending_records['cfstripe-pending']['charge'] : '', 'ch_pending_1' );
	cf_test_eq( 'the settled offer keeps its line item', count( $cf_pending_reloaded->get_items() ), 2 );
	$cf_pending_order->delete( true );
} else {
	cf_test_assert( 'the pending charge test order is creatable', false );
}

$cf_http_calls    = array();
$cf_http_response = array(
	'headers'  => array(),
	'body'     => wp_json_encode( array( 'id' => 'pi_pending_2', 'status' => 'processing', 'amount' => 500, 'currency' => 'usd' ) ),
	'response' => array(
		'code'    => 200,
		'message' => 'OK',
	),
	'cookies'  => array(),
);
$cf_cancel_order = $product ? $cf_make_stripe_order( $product ) : null;
if ( $cf_cancel_order ) {
	$cf_cancel_total = $cf_cancel_order->get_total();
	$cf_cancel_result = $cf_apply_offer->invoke(
		null,
		$cf_cancel_order,
		array(
			'id'         => 'cfstripe-cancel',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Canceled upsell',
			'charge'     => '1',
		)
	);
	cf_test_assert( 'the second processing charge keeps its offer', true === $cf_cancel_result, is_wp_error( $cf_cancel_result ) ? $cf_cancel_result->get_error_message() : '' );
	$cf_cancel_id = $cf_cancel_order->get_id();

	$cf_http_calls    = array();
	$cf_http_response = array(
		'headers'  => array(),
		'body'     => wp_json_encode(
			array(
				'id'                => 'pi_pending_2',
				'status'            => 'canceled',
				'last_payment_error' => array( 'message' => 'The payment was canceled.' ),
			)
		),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
	);
	delete_transient( 'checkflow_offer_reconcile_lock' );
	Checkflow_Stripe_Charging::reconcile();
	$cf_cancel_reloaded = wc_get_order( $cf_cancel_id );
	cf_test_eq( 'a canceled intent is recorded as failed', $cf_cancel_reloaded->get_meta( '_checkflow_offer_charge' ), 'failed' );
	cf_test_eq( 'the canceled offer is removed from the order', count( $cf_cancel_reloaded->get_items() ), 1 );
	cf_test_eq( 'the order total goes back to what the shopper paid', $cf_cancel_reloaded->get_total(), $cf_cancel_total );
	$cf_cancel_records = $cf_cancel_reloaded->get_meta( '_checkflow_offer_charges' );
	cf_test_assert(
		'the failure keeps the Stripe reason',
		isset( $cf_cancel_records['cfstripe-cancel']['message'] ) && false !== strpos( $cf_cancel_records['cfstripe-cancel']['message'], 'was canceled' ),
		wp_json_encode( $cf_cancel_records )
	);
	$cf_cancel_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_cancel_id ) ) as $cf_note ) {
		$cf_cancel_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the order note says the offer was removed', false !== strpos( $cf_cancel_notes, 'removed from the order' ), $cf_cancel_notes );
	$cf_cancel_order->delete( true );
} else {
	cf_test_assert( 'the canceled charge test order is creatable', false );
}

// ---------------------------------------------------------------------------
// 27b-2. An ambiguous Stripe answer keeps the offer until it is looked up.
// ---------------------------------------------------------------------------
$cf_http_calls    = array();
$cf_http_response = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30001 milliseconds' );
$cf_ambiguous_order = $product ? $cf_make_stripe_order( $product ) : null;
if ( $cf_ambiguous_order ) {
	$cf_ambiguous_offer = array(
		'id'         => 'cfstripe-timeout',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'Timed out upsell',
		'charge'     => '1',
	);
	$cf_ambiguous_id     = $cf_ambiguous_order->get_id();
	$cf_ambiguous_result = $cf_apply_offer->invoke( null, $cf_ambiguous_order, $cf_ambiguous_offer );
	cf_test_assert( 'a timed out Stripe request does not remove the offer', true === $cf_ambiguous_result, is_wp_error( $cf_ambiguous_result ) ? $cf_ambiguous_result->get_error_message() : '' );
	cf_test_eq( 'a timed out charge is recorded as unknown, not failed', $cf_ambiguous_order->get_meta( '_checkflow_offer_charge' ), 'unknown' );
	cf_test_eq( 'the offer stays on the order while the charge is unknown', count( $cf_ambiguous_order->get_items() ), 2 );
	$cf_ambiguous_records = $cf_ambiguous_order->get_meta( '_checkflow_offer_charges' );
	$cf_ambiguous_key     = 'checkflow-upsell-' . $cf_ambiguous_id . '-cfstripe-timeout';
	cf_test_eq( 'the unknown attempt keeps its idempotency key', isset( $cf_ambiguous_records['cfstripe-timeout']['idempotency'] ) ? $cf_ambiguous_records['cfstripe-timeout']['idempotency'] : '', $cf_ambiguous_key );
	cf_test_eq( 'the unknown attempt stores no PaymentIntent yet', isset( $cf_ambiguous_records['cfstripe-timeout']['intent'] ) ? $cf_ambiguous_records['cfstripe-timeout']['intent'] : 'missing', '' );
	$cf_ambiguous_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_ambiguous_id ) ) as $cf_note ) {
		$cf_ambiguous_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the order note says the card may have been charged', false !== strpos( $cf_ambiguous_notes, 'may or may not have been charged' ), $cf_ambiguous_notes );
	cf_test_assert( 'the order note does not claim the offer was removed', false === strpos( $cf_ambiguous_notes, 'The offer was removed' ), $cf_ambiguous_notes );

	$cf_ambiguous_calls = count( $cf_http_calls );
	Checkflow_Stripe_Charging::charge( true, $cf_ambiguous_order, $cf_ambiguous_offer );
	cf_test_eq( 'an unknown charge is never sent a second time', count( $cf_http_calls ), $cf_ambiguous_calls );

	$cf_http_calls    = array();
	$cf_http_response = array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'id' => 'pi_test_timeout', 'status' => 'succeeded', 'latest_charge' => 'ch_test_timeout' ) ),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
	);
	delete_transient( 'checkflow_offer_reconcile_lock' );
	Checkflow_Stripe_Charging::reconcile();
	$cf_ambiguous_lookup = array_values(
		array_filter(
			$cf_http_calls,
			function ( $call ) {
				return isset( $call['args']['body'] ) && false !== strpos( (string) $call['args']['body'], 'cfstripe-timeout' );
			}
		)
	);
	cf_test_eq( 'the unknown charge is replayed once, not looked up', count( $cf_ambiguous_lookup ), 1 );
	cf_test_eq( 'the replay reuses the stored idempotency key', isset( $cf_ambiguous_lookup[0]['args']['headers']['Idempotency-Key'] ) ? $cf_ambiguous_lookup[0]['args']['headers']['Idempotency-Key'] : '', $cf_ambiguous_key );
	cf_test_eq( 'the replay repeats the original amount', isset( $cf_ambiguous_lookup[0]['args']['body'] ) && false !== strpos( (string) $cf_ambiguous_lookup[0]['args']['body'], 'amount=500' ) ? 'yes' : 'no', 'yes' );
	$cf_ambiguous_reloaded = wc_get_order( $cf_ambiguous_id );
	cf_test_eq( 'the settled unknown charge becomes charged', $cf_ambiguous_reloaded->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_ambiguous_settled = $cf_ambiguous_reloaded->get_meta( '_checkflow_offer_charges' );
	cf_test_eq( 'the settled unknown charge stores the PaymentIntent', isset( $cf_ambiguous_settled['cfstripe-timeout']['intent'] ) ? $cf_ambiguous_settled['cfstripe-timeout']['intent'] : '', 'pi_test_timeout' );
	cf_test_eq( 'the settled offer keeps its line item', count( $cf_ambiguous_reloaded->get_items() ), 2 );

	$cf_http_calls = array();
	delete_transient( 'checkflow_offer_reconcile_lock' );
	Checkflow_Stripe_Charging::reconcile();
	$cf_settled_again = array_filter(
		$cf_http_calls,
		function ( $call ) {
			return isset( $call['args']['body'] ) && false !== strpos( (string) $call['args']['body'], 'cfstripe-timeout' );
		}
	);
	cf_test_eq( 'a settled unknown charge is never replayed again', count( $cf_settled_again ), 0 );

	// A stored intent settles from Stripe's own state, so an ambiguous attempt
	// that really did fail is still rolled back exactly once.
	$cf_http_calls    = array();
	$cf_http_response = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30001 milliseconds' );
	$cf_ambiguous_fail_order = $cf_make_stripe_order( $product );
	if ( $cf_ambiguous_fail_order ) {
		$cf_ambiguous_fail_id = $cf_ambiguous_fail_order->get_id();
		$cf_apply_offer->invoke(
			null,
			$cf_ambiguous_fail_order,
			array(
				'id'         => 'cfstripe-timeout-fail',
				'product_id' => $product->get_id(),
				'price'      => 5,
				'quantity'   => 1,
				'title'      => 'Timed out then declined',
				'charge'     => '1',
			)
		);
		$cf_ambiguous_fail_records                    = $cf_ambiguous_fail_order->get_meta( '_checkflow_offer_charges' );
		$cf_ambiguous_fail_records['cfstripe-timeout-fail']['intent'] = 'pi_timeout_fail';
		$cf_ambiguous_fail_order->update_meta_data( '_checkflow_offer_charges', $cf_ambiguous_fail_records );
		$cf_ambiguous_fail_order->save();

		$cf_http_calls    = array();
		$cf_http_response = array(
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'id' => 'pi_timeout_fail', 'status' => 'requires_payment_method', 'last_payment_error' => array( 'message' => 'Your card was declined.' ) ) ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
		delete_transient( 'checkflow_offer_reconcile_lock' );
		Checkflow_Stripe_Charging::reconcile();
		$cf_ambiguous_fail = wc_get_order( $cf_ambiguous_fail_id );
		cf_test_eq( 'an ambiguous charge Stripe left declined becomes failed', $cf_ambiguous_fail->get_meta( '_checkflow_offer_charge' ), 'failed' );
		cf_test_eq( 'the offer is removed only once Stripe confirms the failure', count( $cf_ambiguous_fail->get_items() ), 1 );
		$cf_ambiguous_fail_order->delete( true );
	}

	$cf_ambiguous_order->delete( true );
} else {
	cf_test_assert( 'the ambiguous charge test order is creatable', false );
}

$cf_http_calls    = array();
$cf_http_response = array(
	'headers'  => array(),
	'body'     => '<html><body><h1>Service Unavailable</h1></body></html>',
	'response' => array(
		'code'    => 503,
		'message' => 'Service Unavailable',
	),
	'cookies'  => array(),
);
$cf_unreadable_order = $product ? $cf_make_stripe_order( $product ) : null;
if ( $cf_unreadable_order ) {
	$cf_unreadable_result = $cf_apply_offer->invoke(
		null,
		$cf_unreadable_order,
		array(
			'id'         => 'cfstripe-503',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Unreadable upsell',
			'charge'     => '1',
		)
	);
	cf_test_assert( 'an unreadable 5xx response does not remove the offer', true === $cf_unreadable_result, is_wp_error( $cf_unreadable_result ) ? $cf_unreadable_result->get_error_message() : '' );
	cf_test_eq( 'a 5xx without a Stripe error body is recorded as unknown', $cf_unreadable_order->get_meta( '_checkflow_offer_charge' ), 'unknown' );
	cf_test_eq( 'the offer stays after an unreadable 5xx', count( $cf_unreadable_order->get_items() ), 2 );
	cf_test_eq( 'the unknown 5xx attempt is kept for the sweep', count( $cf_unreadable_order->get_meta( '_checkflow_offer_charges' ) ), 1 );
	$cf_unreadable_order->delete( true );
} else {
	cf_test_assert( 'the 5xx test order is creatable', false );
}

// ---------------------------------------------------------------------------
// 27b-3. Pending charges can be settled by hand when WP-Cron never runs.
// ---------------------------------------------------------------------------
// The health card counts what a sweep would pick up.
cf_test_eq( 'no offer charge is waiting on a fresh store', Checkflow_Stripe_Charging::pending_count(), 0 );

wp_set_current_user( 1 );
$cf_http_calls    = array();
$cf_http_response = array(
	'headers'  => array(),
	'body'     => wp_json_encode( array( 'id' => 'pi_manual_1', 'status' => 'processing', 'amount' => 500, 'currency' => 'usd' ) ),
	'response' => array(
		'code'    => 200,
		'message' => 'OK',
	),
	'cookies'  => array(),
);
$cf_manual_order = $product ? $cf_make_stripe_order( $product ) : null;
if ( $cf_manual_order ) {
	$cf_manual_id = $cf_manual_order->get_id();
	$cf_apply_offer->invoke(
		null,
		$cf_manual_order,
		array(
			'id'         => 'cfstripe-manual',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Manual upsell',
			'charge'     => '1',
		)
	);
	cf_test_eq( 'a processing charge is counted as waiting', Checkflow_Stripe_Charging::pending_count(), 1 );

	// The scheduled sweep keeps its lock, so a second run in the same window
	// does nothing; the manual run is what a store without WP-Cron has, and it
	// must not be swallowed by that lock.
	set_transient( 'checkflow_offer_reconcile_lock', 1, 5 * MINUTE_IN_SECONDS );
	$cf_http_calls    = array();
	$cf_http_response = array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'id' => 'pi_manual_1', 'status' => 'succeeded', 'latest_charge' => 'ch_manual_1' ) ),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
	);
	cf_test_eq( 'a locked sweep settles nothing', Checkflow_Stripe_Charging::reconcile(), 0 );
	cf_test_eq( 'a locked sweep sends no request', count( $cf_http_calls ), 0 );
	cf_test_eq( 'a forced run ignores the lock', Checkflow_Stripe_Charging::reconcile( true ), 1 );
	cf_test_eq( 'the manual run settles the pending charge', wc_get_order( $cf_manual_id )->get_meta( '_checkflow_offer_charge' ), 'charged' );
	cf_test_eq( 'the settled charge is no longer waiting', Checkflow_Stripe_Charging::pending_count(), 0 );
	cf_test_assert( 'the forced run releases the lock', false === get_transient( 'checkflow_offer_reconcile_lock' ) );
	delete_transient( 'checkflow_offer_reconcile_lock' );

	// The Health button runs the same sweep, behind the capability and nonce.
	cf_test_assert( 'the manual settle handler is a real action', method_exists( 'Checkflow_Admin', 'settle_charges' ) );

	$cf_die_filter = function () {
		return function ( $message ) {
			throw new Cf_Test_Die( wp_strip_all_tags( (string) $message ) );
		};
	};
	add_filter( 'wp_die_handler', $cf_die_filter );
	add_filter( 'wp_die_ajax_handler', $cf_die_filter );

	wp_set_current_user( 0 );
	$cf_settle_cap = '';
	try {
		Checkflow_Admin::settle_charges();
	} catch ( Cf_Test_Die $cf_die ) {
		$cf_settle_cap = $cf_die->getMessage();
	}
	cf_test_eq( 'settling by hand refuses a user without manage_woocommerce', $cf_settle_cap, 'Not allowed.' );

	wp_set_current_user( 1 );
	$cf_http_calls        = array();
	$_POST['_wpnonce']    = 'not-a-nonce';
	$_REQUEST['_wpnonce'] = 'not-a-nonce';
	$cf_settle_nonce      = '';
	try {
		Checkflow_Admin::settle_charges();
	} catch ( Cf_Test_Die $cf_die ) {
		$cf_settle_nonce = $cf_die->getMessage();
	}
	cf_test_assert( 'settling by hand refuses a bad nonce', '' !== $cf_settle_nonce && false !== stripos( $cf_settle_nonce, 'expired' ), $cf_settle_nonce );
	cf_test_eq( 'a refused manual run sends no request', count( $cf_http_calls ), 0 );

	// A valid click redirects back to Health with what it did. The redirect is
	// turned into an exception so the harness can read it before exit.
	$cf_http_calls    = array();
	$cf_http_response = array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'id' => 'pi_manual_2', 'status' => 'processing', 'amount' => 500, 'currency' => 'usd' ) ),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
	);
	$cf_apply_offer->invoke(
		null,
		wc_get_order( $cf_manual_id ),
		array(
			'id'         => 'cfstripe-manual-2',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Second manual upsell',
			'charge'     => '1',
		)
	);
	$cf_http_response = array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'id' => 'pi_manual_2', 'status' => 'succeeded', 'latest_charge' => 'ch_manual_2' ) ),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
	);
	// Only the manual run's own requests count from here.
	$cf_http_calls        = array();
	$_POST['_wpnonce']    = wp_create_nonce( 'checkflow_settle_charges' );
	$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
	$cf_redirect_capture  = function ( $location ) {
		throw new Cf_Test_Die( (string) $location );
	};
	add_filter( 'wp_redirect', $cf_redirect_capture, 10, 1 );
	$cf_settle_redirect = '';
	try {
		Checkflow_Admin::settle_charges();
	} catch ( Cf_Test_Die $cf_die ) {
		$cf_settle_redirect = $cf_die->getMessage();
	}
	remove_filter( 'wp_redirect', $cf_redirect_capture, 10 );
	$cf_settle_query = array();
	parse_str( (string) parse_url( $cf_settle_redirect, PHP_URL_QUERY ), $cf_settle_query );
	cf_test_eq( 'a manual run redirects back to Health', isset( $cf_settle_query['page'] ) ? $cf_settle_query['page'] : '', 'checkflow-health' );
	cf_test_eq( 'a manual run reports that charges were checked', isset( $cf_settle_query['checkflow_msg'] ) ? $cf_settle_query['checkflow_msg'] : '', 'settled' );
	cf_test_assert(
		'a manual run reports how many charges it settled',
		isset( $cf_settle_query['checkflow_detail'] ) && false !== strpos( rawurldecode( $cf_settle_query['checkflow_detail'] ), '1 offer charge was settled' ),
		isset( $cf_settle_query['checkflow_detail'] ) ? rawurldecode( $cf_settle_query['checkflow_detail'] ) : 'missing'
	);
	cf_test_eq( 'the manual run needed one Stripe request', count( $cf_http_calls ), 1 );
	cf_test_eq( 'the second charge is settled too', wc_get_order( $cf_manual_id )->get_meta( '_checkflow_offer_charge' ), 'charged' );

	remove_filter( 'wp_die_handler', $cf_die_filter );
	remove_filter( 'wp_die_ajax_handler', $cf_die_filter );
	unset( $_POST['_wpnonce'], $_REQUEST['_wpnonce'] );

	// Health renders the card and the button that posts the action.
	$cf_health = new ReflectionMethod( 'Checkflow_Admin', 'screen_health' );
	$cf_health->setAccessible( true );
	ob_start();
	$cf_health->invoke( null );
	$cf_health_html = (string) ob_get_clean();
	cf_test_assert( 'the health screen renders the manual settle button', false !== strpos( $cf_health_html, 'Settle pending charges now' ) && false !== strpos( $cf_health_html, 'value="checkflow_settle_charges"' ), substr( $cf_health_html, 0, 200 ) );
	cf_test_assert( 'the health screen explains the WP-Cron case', false !== strpos( $cf_health_html, 'WP-Cron' ), substr( $cf_health_html, 0, 200 ) );

	wc_get_order( $cf_manual_id )->delete( true );
} else {
	cf_test_assert( 'the manual settle test order is creatable', false );
}
wp_set_current_user( 0 );

// ---------------------------------------------------------------------------
// 27c. The offer editor's charge switch is what starts the gateway charge.
// ---------------------------------------------------------------------------
$cf_parse_repeater = new ReflectionMethod( 'Checkflow_Admin', 'parse_repeater' );
$cf_parse_repeater->setAccessible( true );
$cf_switch_rows = $cf_parse_repeater->invoke(
	null,
	array(
		'offers' => array(
			array( 'id' => 'switch-on', 'product_id' => (string) $product->get_id(), 'title' => 'Switch upsell', 'price' => '5', 'charge' => '1' ),
			array( 'id' => 'switch-off', 'product_id' => (string) $product->get_id(), 'title' => 'No switch', 'price' => '5' ),
		),
	),
	'offers',
	array( 'product_id', 'title', 'price', 'description', 'accept_step', 'decline_step', 'rules', 'charge' )
);
cf_test_eq( 'the editor keeps the charge switch when saving', isset( $cf_switch_rows[0]['charge'] ) ? $cf_switch_rows[0]['charge'] : '', '1' );
cf_test_assert( 'an offer without the switch saves no charge', ! isset( $cf_switch_rows[1]['charge'] ) );

$cf_switch_step          = new Checkflow_Step();
$cf_switch_step->key     = 'thankyou';
$cf_switch_step->funnel  = $email_funnel;
$cf_switch_step->settings = array( 'offers' => $cf_switch_rows );
$cf_switch_offers        = Checkflow_Offers::for_step( $cf_switch_step );
cf_test_assert(
	'the saved switch reaches the offer the gateway sees',
	! empty( $cf_switch_offers[0]['charge'] ) && empty( $cf_switch_offers[1]['charge'] ),
	wp_json_encode( $cf_switch_offers )
);

$cf_http_calls    = array();
$cf_http_response = array(
	'headers'  => array(),
	'body'     => wp_json_encode( array( 'id' => 'pi_switch_1', 'status' => 'succeeded', 'latest_charge' => 'ch_switch_1' ) ),
	'response' => array(
		'code'    => 200,
		'message' => 'OK',
	),
	'cookies'  => array(),
);
$cf_switch_order = $product ? $cf_make_stripe_order( $product ) : null;
if ( $cf_switch_order ) {
	$cf_switch_result = $cf_apply_offer->invoke( null, $cf_switch_order, $cf_switch_offers[0] );
	cf_test_assert( 'the saved switch charges the card', true === $cf_switch_result, is_wp_error( $cf_switch_result ) ? $cf_switch_result->get_error_message() : '' );
	cf_test_eq( 'the switch sends one Stripe request', count( $cf_http_calls ), 1 );
	cf_test_eq( 'the switched offer is marked charged', $cf_switch_order->get_meta( '_checkflow_offer_charge' ), 'charged' );
	cf_test_eq( 'the charged switch offer stays on the order', count( $cf_switch_order->get_items() ), 2 );
	$cf_switch_order->delete( true );
} else {
	cf_test_assert( 'the switch test order is creatable', false );
}

$cf_http_calls    = array();
$cf_http_response = null;
$cf_nocharge_order = $product ? $cf_make_stripe_order( $product ) : null;
if ( $cf_nocharge_order ) {
	$cf_nocharge_result = $cf_apply_offer->invoke( null, $cf_nocharge_order, $cf_switch_offers[1] );
	cf_test_assert( 'an offer without the switch stays on the order', true === $cf_nocharge_result, is_wp_error( $cf_nocharge_result ) ? $cf_nocharge_result->get_error_message() : '' );
	cf_test_eq( 'an offer without the switch sends no Stripe request', count( $cf_http_calls ), 0 );
	cf_test_eq( 'an offer without the switch records no charge', (string) $cf_nocharge_order->get_meta( '_checkflow_offer_charge' ), '' );
	$cf_nocharge_order->delete( true );
} else {
	cf_test_assert( 'the unswitched test order is creatable', false );
}

cf_test_eq( 'yen has no minor unit', Checkflow_Stripe_Charging::minor_units( 1500, 'JPY' ), 1500 );
cf_test_eq( 'dinar is charged in thousandths', Checkflow_Stripe_Charging::minor_units( 1.5, 'KWD' ), 1500 );
cf_test_eq( 'dollars are charged in cents', Checkflow_Stripe_Charging::minor_units( 12.34, 'USD' ), 1234 );

// ---------------------------------------------------------------------------
// 27d. WooPayments off-session charging shares the Stripe flow.
// ---------------------------------------------------------------------------
$cf_make_woopayments_order = function ( $product, $method = 'woocommerce_payments', $pm = 'pm_wcpay_card', $customer = 'cus_wcpay', $paid = true ) {
	$order = wc_create_order();
	if ( ! $order || is_wp_error( $order ) ) {
		return null;
	}
	$order->add_product( $product, 1 );
	$order->set_payment_method( $method );
	$order->set_currency( 'USD' );
	if ( $customer ) {
		$order->update_meta_data( '_stripe_customer_id', $customer );
	}
	if ( $pm ) {
		$order->update_meta_data( '_payment_method_id', $pm );
	}
	$order->update_meta_data( '_wcpay_mode', 'test' );
	$order->calculate_totals();
	if ( $paid ) {
		$order->set_status( 'processing' );
	}
	$order->save();
	return $order;
};

$cf_woopay_calls     = array();
$cf_woopay_response  = null;
$cf_woopay_retrieve  = null;
$cf_woopay_create_filter = function ( $result, $params, $idempotency, $order, $offer ) use ( &$cf_woopay_calls, &$cf_woopay_response ) {
	$cf_woopay_calls[] = array(
		'params'      => $params,
		'idempotency' => $idempotency,
		'offer'       => $offer['id'],
	);
	return $cf_woopay_response;
};
$cf_woopay_retrieve_filter = function ( $result, $intent_id ) use ( &$cf_woopay_retrieve ) {
	return $cf_woopay_retrieve;
};
add_filter( 'checkflow_woopayments_create_intent', $cf_woopay_create_filter, 10, 5 );
add_filter( 'checkflow_woopayments_retrieve_intent', $cf_woopay_retrieve_filter, 10, 2 );

$cf_woopay_calls    = array();
$cf_woopay_response = array(
	'id'     => 'pi_wcpay_123',
	'status' => 'succeeded',
	'charge' => 'ch_wcpay_123',
);
$cf_woopay_order = $product ? $cf_make_woopayments_order( $product ) : null;
if ( $cf_woopay_order ) {
	$cf_woopay_offer = array(
		'id'         => 'cfwcpay-ok',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'WooPayments upsell',
		'charge'     => '1',
	);
	$cf_woopay_result = $cf_apply_offer->invoke( null, $cf_woopay_order, $cf_woopay_offer );
	cf_test_assert( 'a charged WooPayments offer stays on the order', true === $cf_woopay_result, is_wp_error( $cf_woopay_result ) ? $cf_woopay_result->get_error_message() : '' );
	cf_test_eq( 'the WooPayments charge is recorded on the order', $cf_woopay_order->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_woopay_records = $cf_woopay_order->get_meta( '_checkflow_offer_charges' );
	cf_test_eq( 'the WooPayments PaymentIntent is stored with the offer', isset( $cf_woopay_records['cfwcpay-ok']['intent'] ) ? $cf_woopay_records['cfwcpay-ok']['intent'] : '', 'pi_wcpay_123' );
	cf_test_eq( 'the WooPayments record names its gateway', isset( $cf_woopay_records['cfwcpay-ok']['gateway'] ) ? $cf_woopay_records['cfwcpay-ok']['gateway'] : '', 'woopayments' );
	cf_test_eq( 'the charged WooPayments offer keeps its line item', count( $cf_woopay_order->get_items() ), 2 );
	cf_test_eq( 'one WooPayments request is made', count( $cf_woopay_calls ), 1 );
	$cf_woopay_sent = $cf_woopay_calls ? $cf_woopay_calls[0]['params'] : array();
	cf_test_eq( 'the WooPayments amount is sent in cents', isset( $cf_woopay_sent['amount'] ) ? $cf_woopay_sent['amount'] : '', 500 );
	cf_test_eq( 'the WooPayments charge is off-session', ! empty( $cf_woopay_sent['off_session'] ) ? 'yes' : 'no', 'yes' );
	cf_test_eq( 'the WooPayments charge uses the saved payment method', isset( $cf_woopay_sent['payment_method'] ) ? $cf_woopay_sent['payment_method'] : '', 'pm_wcpay_card' );
	cf_test_eq( 'the WooPayments charge carries the customer', isset( $cf_woopay_sent['customer'] ) ? $cf_woopay_sent['customer'] : '', 'cus_wcpay' );
	cf_test_eq( 'the WooPayments metadata names the Checkflow offer', isset( $cf_woopay_sent['metadata']['checkflow_offer'] ) ? $cf_woopay_sent['metadata']['checkflow_offer'] : '', 'cfwcpay-ok' );
	cf_test_assert( 'the WooPayments request is idempotent per order and offer', isset( $cf_woopay_calls[0]['idempotency'] ) && false !== strpos( $cf_woopay_calls[0]['idempotency'], 'cfwcpay-ok' ), wp_json_encode( $cf_woopay_calls ) );
	$cf_woopay_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_woopay_order->get_id() ) ) as $cf_note ) {
		$cf_woopay_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the order note records the WooPayments charge', false !== strpos( $cf_woopay_notes, 'WooPayments charged' ) && false !== strpos( $cf_woopay_notes, 'ch_wcpay_123' ) && false !== strpos( $cf_woopay_notes, 'test mode' ), $cf_woopay_notes );

	$cf_before_repeat = count( $cf_woopay_calls );
	Checkflow_WooPayments_Charging::charge( true, $cf_woopay_order, $cf_woopay_offer );
	cf_test_eq( 'a second WooPayments charge request for the same offer is ignored', count( $cf_woopay_calls ), $cf_before_repeat );
	$cf_woopay_order->delete( true );
} else {
	cf_test_assert( 'the WooPayments test order is creatable', false );
}

$cf_woopay_calls    = array();
$cf_woopay_response = new WP_Error( 'checkflow_woopayments_declined', 'Your card was declined.' );
$cf_woopay_decline_order = $product ? $cf_make_woopayments_order( $product ) : null;
if ( $cf_woopay_decline_order ) {
	$cf_woopay_total = $cf_woopay_decline_order->get_total();
	$cf_woopay_offer = array(
		'id'         => 'cfwcpay-decline',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'Declined WooPayments upsell',
		'charge'     => '1',
	);
	$cf_woopay_decline = $cf_apply_offer->invoke( null, $cf_woopay_decline_order, $cf_woopay_offer );
	cf_test_assert( 'a declined WooPayments charge returns an error', is_wp_error( $cf_woopay_decline ) && 'checkflow_offer_charge_failed' === $cf_woopay_decline->get_error_code(), is_wp_error( $cf_woopay_decline ) ? $cf_woopay_decline->get_error_code() : 'no error' );
	cf_test_eq( 'the declined WooPayments charge is recorded as failed', $cf_woopay_decline_order->get_meta( '_checkflow_offer_charge' ), 'failed' );
	cf_test_eq( 'the declined WooPayments offer is removed from the order', count( $cf_woopay_decline_order->get_items() ), 1 );
	cf_test_eq( 'the WooPayments decline restores the order total', $cf_woopay_decline_order->get_total(), $cf_woopay_total );
	$cf_woopay_decline_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_woopay_decline_order->get_id() ) ) as $cf_note ) {
		$cf_woopay_decline_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the WooPayments decline note explains the failure and rollback', false !== strpos( $cf_woopay_decline_notes, 'WooPayments could not charge' ) && false !== strpos( $cf_woopay_decline_notes, 'Your card was declined.' ) && false !== strpos( $cf_woopay_decline_notes, 'removed from the order' ), $cf_woopay_decline_notes );

	$cf_woopay_calls    = array();
	$cf_woopay_response = array(
		'id'     => 'pi_wcpay_retry',
		'status' => 'succeeded',
		'charge' => 'ch_wcpay_retry',
	);
	$cf_woopay_retry = $cf_apply_offer->invoke( null, $cf_woopay_decline_order, $cf_woopay_offer );
	cf_test_assert( 'the shopper can accept the same WooPayments offer again', true === $cf_woopay_retry, is_wp_error( $cf_woopay_retry ) ? $cf_woopay_retry->get_error_message() : '' );
	cf_test_eq( 'the WooPayments retry is charged', $cf_woopay_decline_order->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_woopay_retry_key = $cf_woopay_calls ? $cf_woopay_calls[0]['idempotency'] : '';
	cf_test_assert( 'a WooPayments retry uses a fresh idempotency key', '-2' === substr( $cf_woopay_retry_key, -2 ), $cf_woopay_retry_key );
	$cf_woopay_decline_order->delete( true );
} else {
	cf_test_assert( 'the WooPayments decline test order is creatable', false );
}

$cf_woopay_calls    = array();
$cf_woopay_response = null;
$cf_woopay_nocard  = $product ? $cf_make_woopayments_order( $product, 'woocommerce_payments', '' ) : null;
if ( $cf_woopay_nocard ) {
	$cf_woopay_nocard_result = $cf_apply_offer->invoke(
		null,
		$cf_woopay_nocard,
		array(
			'id'         => 'cfwcpay-nocard',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'No card WooPayments upsell',
			'charge'     => '1',
		)
	);
	cf_test_assert( 'a WooPayments order without a saved card fails', is_wp_error( $cf_woopay_nocard_result ) && 'checkflow_offer_charge_failed' === $cf_woopay_nocard_result->get_error_code(), is_wp_error( $cf_woopay_nocard_result ) ? $cf_woopay_nocard_result->get_error_code() : 'no error' );
	cf_test_eq( 'the missing WooPayments card is recorded as failed', $cf_woopay_nocard->get_meta( '_checkflow_offer_charge' ), 'failed' );
	cf_test_eq( 'no WooPayments request is sent without a card', count( $cf_woopay_calls ), 0 );
	cf_test_eq( 'the uncharged WooPayments offer is removed from the order', count( $cf_woopay_nocard->get_items() ), 1 );
	$cf_woopay_nocard->delete( true );
} else {
	cf_test_assert( 'the missing WooPayments card test order is creatable', false );
}

$cf_woopay_calls    = array();
$cf_woopay_response = array(
	'id'     => 'pi_wcpay_pending',
	'status' => 'processing',
);
$cf_woopay_retrieve  = null;
$cf_woopay_pending   = $product ? $cf_make_woopayments_order( $product ) : null;
if ( $cf_woopay_pending ) {
	$cf_woopay_pending_id = $cf_woopay_pending->get_id();
	$cf_woopay_pending_result = $cf_apply_offer->invoke(
		null,
		$cf_woopay_pending,
		array(
			'id'         => 'cfwcpay-pending',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Pending WooPayments upsell',
			'charge'     => '1',
		)
	);
	cf_test_assert( 'a processing WooPayments charge keeps the offer', true === $cf_woopay_pending_result, is_wp_error( $cf_woopay_pending_result ) ? $cf_woopay_pending_result->get_error_message() : '' );
	cf_test_eq( 'a processing WooPayments charge is recorded as pending', $cf_woopay_pending->get_meta( '_checkflow_offer_charge' ), 'processing' );

	$cf_woopay_retrieve = array(
		'id'     => 'pi_wcpay_pending',
		'status' => 'succeeded',
		'charge' => 'ch_wcpay_pending',
	);
	delete_transient( 'checkflow_woopayments_reconcile_lock' );
	Checkflow_WooPayments_Charging::reconcile();
	$cf_woopay_pending_reloaded = wc_get_order( $cf_woopay_pending_id );
	cf_test_eq( 'a succeeded WooPayments intent settles as charged', $cf_woopay_pending_reloaded->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_woopay_pending_records = $cf_woopay_pending_reloaded->get_meta( '_checkflow_offer_charges' );
	cf_test_eq( 'the settled WooPayments record stores the charge id', isset( $cf_woopay_pending_records['cfwcpay-pending']['charge'] ) ? $cf_woopay_pending_records['cfwcpay-pending']['charge'] : '', 'ch_wcpay_pending' );
	cf_test_eq( 'the settled WooPayments offer keeps its line item', count( $cf_woopay_pending_reloaded->get_items() ), 2 );
	$cf_woopay_pending->delete( true );
} else {
	cf_test_assert( 'the pending WooPayments charge test order is creatable', false );
}

$cf_woopay_calls    = array();
$cf_woopay_response = array(
	'id'     => 'pi_wcpay_cancel',
	'status' => 'processing',
);
$cf_woopay_retrieve  = null;
$cf_woopay_cancel    = $product ? $cf_make_woopayments_order( $product ) : null;
if ( $cf_woopay_cancel ) {
	$cf_woopay_cancel_id    = $cf_woopay_cancel->get_id();
	$cf_woopay_cancel_total = $cf_woopay_cancel->get_total();
	$cf_apply_offer->invoke(
		null,
		$cf_woopay_cancel,
		array(
			'id'         => 'cfwcpay-cancel',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Canceled WooPayments upsell',
			'charge'     => '1',
		)
	);
	$cf_woopay_retrieve = array(
		'id'                 => 'pi_wcpay_cancel',
		'status'             => 'canceled',
		'last_payment_error' => array( 'message' => 'The payment was canceled.' ),
	);
	delete_transient( 'checkflow_woopayments_reconcile_lock' );
	Checkflow_WooPayments_Charging::reconcile();
	$cf_woopay_cancel_reloaded = wc_get_order( $cf_woopay_cancel_id );
	cf_test_eq( 'a canceled WooPayments intent is recorded as failed', $cf_woopay_cancel_reloaded->get_meta( '_checkflow_offer_charge' ), 'failed' );
	cf_test_eq( 'the canceled WooPayments offer is removed from the order', count( $cf_woopay_cancel_reloaded->get_items() ), 1 );
	cf_test_eq( 'the canceled WooPayments order total is restored', $cf_woopay_cancel_reloaded->get_total(), $cf_woopay_cancel_total );
	$cf_woopay_cancel_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_woopay_cancel_id ) ) as $cf_note ) {
		$cf_woopay_cancel_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the WooPayments canceled note keeps the reason and rollback wording', false !== strpos( $cf_woopay_cancel_notes, 'The payment was canceled.' ) && false !== strpos( $cf_woopay_cancel_notes, 'removed from the order' ), $cf_woopay_cancel_notes );
	$cf_woopay_cancel->delete( true );
} else {
	cf_test_assert( 'the canceled WooPayments charge test order is creatable', false );
}

$cf_woopay_calls    = array();
$cf_woopay_response = new WP_Error( 'checkflow_woopayments_error', 'WooPayments could not be reached: timeout' );
$cf_woopay_unknown = $product ? $cf_make_woopayments_order( $product ) : null;
if ( $cf_woopay_unknown ) {
	$cf_woopay_unknown_id = $cf_woopay_unknown->get_id();
	$cf_woopay_unknown_offer = array(
		'id'         => 'cfwcpay-timeout',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'Timed out WooPayments upsell',
		'charge'     => '1',
	);
	$cf_woopay_unknown_result = $cf_apply_offer->invoke( null, $cf_woopay_unknown, $cf_woopay_unknown_offer );
	cf_test_assert( 'a timed out WooPayments request does not remove the offer', true === $cf_woopay_unknown_result, is_wp_error( $cf_woopay_unknown_result ) ? $cf_woopay_unknown_result->get_error_message() : '' );
	cf_test_eq( 'a timed out WooPayments charge is recorded as unknown', $cf_woopay_unknown->get_meta( '_checkflow_offer_charge' ), 'unknown' );
	$cf_woopay_unknown_records = $cf_woopay_unknown->get_meta( '_checkflow_offer_charges' );
	$cf_woopay_unknown_key     = 'checkflow-upsell-' . $cf_woopay_unknown_id . '-cfwcpay-timeout';
	cf_test_eq( 'the unknown WooPayments attempt keeps its idempotency key', isset( $cf_woopay_unknown_records['cfwcpay-timeout']['idempotency'] ) ? $cf_woopay_unknown_records['cfwcpay-timeout']['idempotency'] : '', $cf_woopay_unknown_key );
	$cf_woopay_unknown_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_woopay_unknown_id ) ) as $cf_note ) {
		$cf_woopay_unknown_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the WooPayments unknown note says the card may have been charged', false !== strpos( $cf_woopay_unknown_notes, 'may or may not have been charged' ), $cf_woopay_unknown_notes );

	$cf_woopay_calls    = array();
	$cf_woopay_response = array(
		'id'     => 'pi_wcpay_replayed',
		'status' => 'succeeded',
		'charge' => 'ch_wcpay_replayed',
	);
	$cf_woopay_cancel    = null;
	delete_transient( 'checkflow_woopayments_reconcile_lock' );
	Checkflow_WooPayments_Charging::reconcile();
	cf_test_eq( 'the unknown WooPayments charge is replayed once', count( $cf_woopay_calls ), 1 );
	cf_test_eq( 'the WooPayments replay reuses the stored idempotency key', isset( $cf_woopay_calls[0]['idempotency'] ) ? $cf_woopay_calls[0]['idempotency'] : '', $cf_woopay_unknown_key );
	$cf_woopay_unknown_reloaded = wc_get_order( $cf_woopay_unknown_id );
	cf_test_eq( 'the settled unknown WooPayments charge becomes charged', $cf_woopay_unknown_reloaded->get_meta( '_checkflow_offer_charge' ), 'charged' );
	cf_test_eq( 'the settled unknown WooPayments offer keeps its line item', count( $cf_woopay_unknown_reloaded->get_items() ), 2 );
	$cf_woopay_unknown->delete( true );
} else {
	cf_test_assert( 'the unknown WooPayments test order is creatable', false );
}

remove_filter( 'checkflow_woopayments_create_intent', $cf_woopay_create_filter, 10 );
remove_filter( 'checkflow_woopayments_retrieve_intent', $cf_woopay_retrieve_filter, 10 );

remove_filter( 'pre_http_request', $cf_http_stub, 10 );
if ( null === $cf_stripe_settings_before ) {
	delete_option( 'woocommerce_stripe_settings' );
} else {
	update_option( 'woocommerce_stripe_settings', $cf_stripe_settings_before );
}

// ---------------------------------------------------------------------------
// 28. A cart step alone neither offers the checkout takeover nor hides the
// saved email policy.
// ---------------------------------------------------------------------------
$cf_editor = new ReflectionMethod( 'Checkflow_Admin', 'screen_editor' );
$cf_editor->setAccessible( true );
$cf_policy = new ReflectionMethod( 'Checkflow_Admin', 'parse_email_policy' );
$cf_policy->setAccessible( true );
$cf_render_editor = function ( $funnel_id ) use ( $cf_editor ) {
	$previous   = isset( $_GET['id'] ) ? $_GET['id'] : null;
	$_GET['id'] = (string) $funnel_id;
	ob_start();
	try {
		$cf_editor->invoke( null );
	} catch ( \Throwable $throwable ) {
		ob_end_clean();
		$html = 'ERROR: ' . $throwable->getMessage();
	}
	if ( ! isset( $html ) ) {
		$html = (string) ob_get_clean();
	}
	if ( null === $previous ) {
		unset( $_GET['id'] );
	} else {
		$_GET['id'] = $previous;
	}
	return $html;
};

$cf_cart_funnel_id = Checkflow_Repository::save(
	array(
		'name'     => 'Cart only funnel',
		'slug'     => 'cart-only-' . wp_rand( 1000, 9999 ),
		'status'   => 'draft',
		'settings' => array(
			'auth'              => array( 'mode' => 'guest', 'providers' => array(), 'require_verified_phone' => 0, 'email_policy' => 'discouraged' ),
			'override_checkout' => 1,
		),
	)
);
Checkflow_Repository::save_steps( $cf_cart_funnel_id, array( array( 'key' => 'cart', 'type' => 'cart', 'title' => 'Cart', 'settings' => array() ) ) );
$cf_checkout_funnel_id = Checkflow_Repository::save(
	array(
		'name'     => 'Checkout funnel',
		'slug'     => 'checkout-' . wp_rand( 1000, 9999 ),
		'status'   => 'draft',
		'settings' => array( 'auth' => array( 'mode' => 'guest', 'providers' => array(), 'require_verified_phone' => 0, 'email_policy' => 'optional' ) ),
	)
);
Checkflow_Repository::save_steps( $cf_checkout_funnel_id, array( array( 'key' => 'pay', 'type' => 'checkout', 'title' => 'Checkout', 'settings' => array() ) ) );

$cf_cart_html = $cf_render_editor( $cf_cart_funnel_id );
cf_test_assert( 'a cart step alone hides the checkout takeover switch', false === strpos( $cf_cart_html, 'settings[override_checkout]' ), substr( $cf_cart_html, 0, 300 ) );
cf_test_assert( 'a cart step alone hides the checkout pill', false === strpos( $cf_cart_html, 'Controls WooCommerce checkout' ), substr( $cf_cart_html, 0, 300 ) );
cf_test_assert( 'a cart step alone hides the checkout email policy', false === strpos( $cf_cart_html, 'auth[email_policy]' ), substr( $cf_cart_html, 0, 300 ) );
cf_test_assert( 'a cart step alone keeps the cart takeover switch', false !== strpos( $cf_cart_html, 'settings[override_cart]' ), substr( $cf_cart_html, 0, 300 ) );
cf_test_assert( 'a cart step alone shows the cart card, not the checkout card', false !== strpos( $cf_cart_html, '> WooCommerce cart</h2>' ) && false === strpos( $cf_cart_html, '> WooCommerce checkout</h2>' ) && false !== strpos( $cf_cart_html, 'checkflow-takeoverstate' ), substr( $cf_cart_html, 0, 300 ) );
cf_test_assert( 'the cart takeover switch is marked for the confirmation script', false !== strpos( $cf_cart_html, 'data-cart-takeover' ), 'markup' );

$cf_checkout_html = $cf_render_editor( $cf_checkout_funnel_id );
cf_test_assert( 'a checkout step offers the takeover switch', false !== strpos( $cf_checkout_html, 'settings[override_checkout]' ), substr( $cf_checkout_html, 0, 300 ) );
cf_test_assert( 'a checkout step offers the email policy', false !== strpos( $cf_checkout_html, 'auth[email_policy]' ), substr( $cf_checkout_html, 0, 300 ) );
cf_test_assert( 'a checkout step shows the checkout pill', false !== strpos( $cf_checkout_html, 'WooCommerce checkout unchanged' ), substr( $cf_checkout_html, 0, 300 ) );
cf_test_assert( 'a checkout step alone shows the checkout card and no cart switch', false !== strpos( $cf_checkout_html, 'WooCommerce checkout' ) && false !== strpos( $cf_checkout_html, 'checkflow-takeoverstate' ) && false === strpos( $cf_checkout_html, 'settings[override_cart]' ), substr( $cf_checkout_html, 0, 300 ) );

$cf_both_funnel_id = Checkflow_Repository::save(
	array(
		'name'     => 'Cart and checkout funnel',
		'slug'     => 'cart-checkout-' . wp_rand( 1000, 9999 ),
		'status'   => 'draft',
		'settings' => array( 'auth' => array( 'mode' => 'guest', 'providers' => array(), 'require_verified_phone' => 0, 'email_policy' => 'optional' ) ),
	)
);
Checkflow_Repository::save_steps(
	$cf_both_funnel_id,
	array(
		array( 'key' => 'cart', 'type' => 'cart', 'title' => 'Cart', 'settings' => array() ),
		array( 'key' => 'pay', 'type' => 'checkout', 'title' => 'Checkout', 'settings' => array() ),
	)
);
$cf_both_html = $cf_render_editor( $cf_both_funnel_id );
cf_test_assert( 'a cart and checkout funnel shows both cards', false !== strpos( $cf_both_html, '> WooCommerce checkout</h2>' ) && false !== strpos( $cf_both_html, '> WooCommerce cart</h2>' ), substr( $cf_both_html, 0, 300 ) );
cf_test_assert( 'a cart and checkout funnel keeps both takeover switches', false !== strpos( $cf_both_html, 'settings[override_checkout]' ) && false !== strpos( $cf_both_html, 'settings[override_cart]' ), substr( $cf_both_html, 0, 300 ) );
Checkflow_Repository::delete( $cf_both_funnel_id );

// A switch whose control is not rendered must not post "off", so the save
// keeps the stored value instead of resetting it.
$cf_switch = new ReflectionMethod( 'Checkflow_Admin', 'parse_switch' );
$cf_switch->setAccessible( true );
cf_test_assert( 'a rendered takeover switch posts a zero when unticked', false !== strpos( $cf_cart_html, 'name="settings[override_cart]" value="0"' ), 'markup' );
cf_test_assert( 'a rendered checkout switch posts a zero when unticked', false !== strpos( $cf_checkout_html, 'name="settings[override_checkout]" value="0"' ), 'markup' );
cf_test_assert( 'the progress switch is posted even when unticked', false !== strpos( $cf_checkout_html, 'name="settings[progress]" value="0"' ), 'markup' );

$cf_plain_funnel_id = Checkflow_Repository::save(
	array(
		'name'     => 'No cart or checkout step',
		'slug'     => 'plain-' . wp_rand( 1000, 9999 ),
		'status'   => 'draft',
		'settings' => array(
			'auth'              => array( 'mode' => 'guest', 'providers' => array(), 'require_verified_phone' => 0, 'email_policy' => 'optional' ),
			'override_cart'     => 1,
			'progress'          => 1,
		),
	)
);
Checkflow_Repository::save_steps( $cf_plain_funnel_id, array( array( 'key' => 'hello', 'type' => 'custom', 'title' => 'Hello', 'settings' => array() ) ) );
$cf_plain_html = $cf_render_editor( $cf_plain_funnel_id );
cf_test_assert( 'a funnel with no cart or checkout step hides both takeover switches', false === strpos( $cf_plain_html, 'settings[override_cart]' ) && false === strpos( $cf_plain_html, 'settings[override_checkout]' ), substr( $cf_plain_html, 0, 300 ) );
cf_test_assert( 'a funnel with no cart or checkout step still shows the progress switch', false !== strpos( $cf_plain_html, 'settings[progress]' ), substr( $cf_plain_html, 0, 300 ) );

unset( $_POST['settings'] );
cf_test_eq( 'a hidden takeover switch keeps its stored value', $cf_switch->invoke( null, $cf_plain_funnel_id, 'override_cart' ), 1 );
$_POST['settings'] = array( 'override_cart' => '0', 'progress' => '0' );
cf_test_eq( 'an unticked takeover switch is stored off', $cf_switch->invoke( null, $cf_plain_funnel_id, 'override_cart' ), 0 );
cf_test_eq( 'an unticked progress switch is stored off', $cf_switch->invoke( null, $cf_plain_funnel_id, 'progress' ), 0 );
$_POST['settings'] = array( 'override_cart' => '1', 'progress' => '1' );
cf_test_eq( 'a ticked takeover switch is stored on', $cf_switch->invoke( null, $cf_plain_funnel_id, 'override_cart' ), 1 );
unset( $_POST['settings'] );
cf_test_eq( 'a new funnel defaults a hidden switch to off', $cf_switch->invoke( null, 0, 'override_cart' ), 0 );

unset( $_POST['auth'] );
cf_test_eq( 'a hidden email policy keeps its saved value', $cf_policy->invoke( null, $cf_cart_funnel_id ), 'discouraged' );
$_POST['auth'] = array( 'email_policy' => 'optional' );
cf_test_eq( 'a posted email policy is stored', $cf_policy->invoke( null, $cf_cart_funnel_id ), 'optional' );
$_POST['auth'] = array( 'email_policy' => 'nonsense' );
cf_test_eq( 'an unknown email policy falls back to optional', $cf_policy->invoke( null, $cf_cart_funnel_id ), 'optional' );
unset( $_POST['auth'] );
cf_test_eq( 'a new funnel defaults the email policy', $cf_policy->invoke( null, 0 ), 'optional' );

Checkflow_Repository::delete( $cf_cart_funnel_id );
Checkflow_Repository::delete( $cf_checkout_funnel_id );
Checkflow_Repository::delete( $cf_plain_funnel_id );

// ---------------------------------------------------------------------------
// 28b. A real save keeps a value whose control was not rendered.
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$cf_save_funnel = function ( $funnel_id, $post ) {
	$cf_previous_post    = $_POST;
	$cf_previous_request = $_REQUEST;
	$_POST               = array_merge(
		array(
			'action'    => 'checkflow_save_funnel',
			'funnel_id' => (string) $funnel_id,
			'_wpnonce'  => wp_create_nonce( 'checkflow_save_funnel' ),
			'name'      => 'Saved by the harness',
			'slug'      => 'harness-saved-' . $funnel_id,
			'status'    => 'draft',
			'priority'  => '10',
		),
		$post
	);
	$_REQUEST            = $_POST;
	$cf_capture_redirect = function ( $location ) {
		throw new Cf_Test_Die( (string) $location );
	};
	add_filter( 'wp_redirect', $cf_capture_redirect, 10, 1 );
	$cf_location = '';
	try {
		Checkflow_Admin::save_funnel();
	} catch ( Cf_Test_Die $cf_die ) {
		$cf_location = $cf_die->getMessage();
	}
	remove_filter( 'wp_redirect', $cf_capture_redirect, 10 );
	$_POST    = $cf_previous_post;
	$_REQUEST = $cf_previous_request;
	return $cf_location;
};

$cf_save_policy_id = Checkflow_Repository::save(
	array(
		'name'     => 'Policy funnel',
		'slug'     => 'policy-' . wp_rand( 1000, 9999 ),
		'status'   => 'draft',
		'settings' => array(
			'auth' => array( 'mode' => 'optional', 'providers' => array(), 'require_verified_phone' => 0, 'email_policy' => 'discouraged' ),
		),
	)
);
Checkflow_Repository::save_steps( $cf_save_policy_id, array( array( 'key' => 'hello', 'type' => 'custom', 'title' => 'Hello', 'settings' => array() ) ) );
$cf_save_policy_url = $cf_save_funnel(
	$cf_save_policy_id,
	array(
		'settings' => array( 'progress' => '1', 'override_checkout' => '0', 'override_cart' => '0' ),
		'steps'    => array( 'hello' => array( 'key' => 'hello', 'type' => 'custom', 'title' => 'Hello', 'body' => '', 'variants' => array() ) ),
	)
);
cf_test_assert( 'a real save redirects to the editor', false !== strpos( $cf_save_policy_url, 'checkflow_msg=saved' ), $cf_save_policy_url );
$cf_saved_policy = Checkflow_Repository::get( $cf_save_policy_id );
$cf_saved_auth   = $cf_saved_policy ? $cf_saved_policy->setting( 'auth', array() ) : array();
cf_test_eq( 'a save without a checkout step keeps the stored email policy', isset( $cf_saved_auth['email_policy'] ) ? $cf_saved_auth['email_policy'] : 'missing', 'discouraged' );

$cf_save_checkout_id = Checkflow_Repository::save(
	array(
		'name'     => 'Checkout policy funnel',
		'slug'     => 'checkout-policy-' . wp_rand( 1000, 9999 ),
		'status'   => 'draft',
		'settings' => array(
			'auth' => array( 'mode' => 'guest', 'providers' => array(), 'require_verified_phone' => 0, 'email_policy' => 'optional' ),
		),
	)
);
Checkflow_Repository::save_steps( $cf_save_checkout_id, array( array( 'key' => 'pay', 'type' => 'checkout', 'title' => 'Pay', 'settings' => array() ) ) );
$cf_save_funnel(
	$cf_save_checkout_id,
	array(
		'settings' => array( 'progress' => '1', 'override_checkout' => '0', 'override_cart' => '0' ),
		'auth'     => array( 'mode' => 'guest', 'providers' => array(), 'require_verified_phone' => '0', 'email_policy' => 'discouraged' ),
		'steps'    => array( 'pay' => array( 'key' => 'pay', 'type' => 'checkout', 'title' => 'Pay', 'variants' => array() ) ),
	)
);
$cf_checkout_saved = Checkflow_Repository::get( $cf_save_checkout_id );
$cf_checkout_auth  = $cf_checkout_saved ? $cf_checkout_saved->setting( 'auth', array() ) : array();
cf_test_eq( 'a rendered email policy is saved', isset( $cf_checkout_auth['email_policy'] ) ? $cf_checkout_auth['email_policy'] : 'missing', 'discouraged' );

// The checkout step is removed in this save, so the policy control is gone
// with it; the value chosen a moment ago must survive.
$cf_save_funnel(
	$cf_save_checkout_id,
	array(
		'settings' => array( 'progress' => '1', 'override_checkout' => '0', 'override_cart' => '0' ),
		'steps'    => array( 'pay' => array( 'key' => 'pay', 'type' => 'custom', 'title' => 'Pay', 'variants' => array() ) ),
	)
);
$cf_checkout_reloaded = Checkflow_Repository::get( $cf_save_checkout_id );
$cf_checkout_auth     = $cf_checkout_reloaded ? $cf_checkout_reloaded->setting( 'auth', array() ) : array();
cf_test_eq( 'removing the checkout step keeps the saved email policy', isset( $cf_checkout_auth['email_policy'] ) ? $cf_checkout_auth['email_policy'] : 'missing', 'discouraged' );

// A key this editor does not render - written by a newer version, an import
// or a template - must survive a save that cannot see it, while the keys the
// editor does render are still overwritten.
$cf_future_id = Checkflow_Repository::save(
	array(
		'name'     => 'Future settings funnel',
		'slug'     => 'future-' . wp_rand( 1000, 9999 ),
		'status'   => 'draft',
		'settings' => array(
			'progress'            => 1,
			'entry_step'          => 'home',
			'override_cart'       => 0,
			'future_loyalty_mode' => 'points',
			'future_schedule'     => array( 'from' => '2027-01-01', 'to' => '2027-02-01' ),
			'auth'                => array(
				'mode'                   => 'guest',
				'providers'              => array(),
				'require_verified_phone' => 0,
				'email_policy'           => 'optional',
				'future_sso_realm'       => 'store-1',
			),
		),
	)
);
Checkflow_Repository::save_steps( $cf_future_id, array( array( 'key' => 'home', 'type' => 'custom', 'title' => 'Home', 'settings' => array() ) ) );
$cf_save_funnel(
	$cf_future_id,
	array(
		'settings'   => array( 'progress' => '0', 'override_checkout' => '0', 'override_cart' => '0' ),
		'entry_step' => 'home',
		'auth'       => array( 'providers_posted' => '1', 'mode' => 'optional', 'providers' => array( 'password' ), 'require_verified_phone' => '1', 'email_policy' => 'optional' ),
		'steps'      => array( 'home' => array( 'key' => 'home', 'type' => 'custom', 'title' => 'Home', 'variants' => array() ) ),
	)
);
$cf_future          = Checkflow_Repository::get( $cf_future_id );
$cf_future_settings = $cf_future && is_array( $cf_future->settings ) ? $cf_future->settings : array();
$cf_future_auth     = isset( $cf_future_settings['auth'] ) && is_array( $cf_future_settings['auth'] ) ? $cf_future_settings['auth'] : array();
cf_test_eq( 'a real save keeps a setting the editor does not render', isset( $cf_future_settings['future_loyalty_mode'] ) ? (string) $cf_future_settings['future_loyalty_mode'] : 'missing', 'points' );
cf_test_eq( 'a real save keeps a nested setting the editor does not render', isset( $cf_future_settings['future_schedule']['from'] ) ? (string) $cf_future_settings['future_schedule']['from'] : 'missing', '2027-01-01' );
cf_test_eq( 'a real save keeps a sign-in setting the editor does not render', isset( $cf_future_auth['future_sso_realm'] ) ? (string) $cf_future_auth['future_sso_realm'] : 'missing', 'store-1' );
cf_test_eq( 'a real save still overwrites a rendered switch', isset( $cf_future_settings['progress'] ) ? (string) $cf_future_settings['progress'] : 'missing', '0' );
cf_test_eq( 'a real save still overwrites the rendered sign-in mode', isset( $cf_future_auth['mode'] ) ? (string) $cf_future_auth['mode'] : 'missing', 'optional' );
cf_test_eq( 'a real save still overwrites the rendered sign-in providers', isset( $cf_future_auth['providers'] ) ? implode( ',', (array) $cf_future_auth['providers'] ) : 'missing', 'password' );
cf_test_eq( 'a real save keeps the entry step it was given', isset( $cf_future_settings['entry_step'] ) ? (string) $cf_future_settings['entry_step'] : 'missing', 'home' );
Checkflow_Repository::delete( $cf_future_id );

// A control the screen renders always posts a value, so a field that is
// missing from the save means it was not on screen and the stored value must
// stay. The provider group needs its own marker, because “none ticked” posts
// exactly what “group not rendered” posts: nothing.
$cf_keep_id = Checkflow_Repository::save(
	array(
		'name'     => 'Kept fields funnel',
		'slug'     => 'kept-' . wp_rand( 1000, 9999 ),
		'status'   => 'draft',
		'settings' => array(
			'progress'    => 1,
			'entry_step'  => 'home',
			'flow_layout' => array( 'home' => array( 'x' => 40, 'y' => 60 ) ),
			'auth'        => array(
				'mode'                   => 'required',
				'providers'              => array( 'jwt', 'password' ),
				'require_verified_phone' => 1,
				'email_policy'           => 'optional',
			),
		),
	)
);
Checkflow_Repository::save_steps( $cf_keep_id, array( array( 'key' => 'home', 'type' => 'custom', 'title' => 'Home', 'settings' => array() ) ) );
$cf_keep_html = $cf_render_editor( $cf_keep_id );
cf_test_assert( 'the sign-in provider group is marked as rendered', false !== strpos( $cf_keep_html, 'auth[providers_posted]' ), '' );
cf_test_assert( 'the verified-phone switch posts its off state', false !== strpos( $cf_keep_html, '<input type="hidden" name="auth[require_verified_phone]" value="0">' ), '' );

$cf_save_funnel(
	$cf_keep_id,
	array(
		'settings' => array( 'progress' => '1', 'override_checkout' => '0', 'override_cart' => '0' ),
		'steps'    => array( 'home' => array( 'key' => 'home', 'type' => 'custom', 'title' => 'Home', 'variants' => array() ) ),
	)
);
$cf_keep          = Checkflow_Repository::get( $cf_keep_id );
$cf_keep_settings = $cf_keep && is_array( $cf_keep->settings ) ? $cf_keep->settings : array();
$cf_keep_auth     = isset( $cf_keep_settings['auth'] ) && is_array( $cf_keep_settings['auth'] ) ? $cf_keep_settings['auth'] : array();
cf_test_eq( 'a save with no entry step keeps the stored one', isset( $cf_keep_settings['entry_step'] ) ? (string) $cf_keep_settings['entry_step'] : 'missing', 'home' );
cf_test_eq( 'a save with no flow layout keeps the stored one', isset( $cf_keep_settings['flow_layout']['home']['x'] ) ? (string) $cf_keep_settings['flow_layout']['home']['x'] : 'missing', '40' );
cf_test_eq( 'a save with no sign-in mode keeps the stored one', isset( $cf_keep_auth['mode'] ) ? (string) $cf_keep_auth['mode'] : 'missing', 'required' );
cf_test_eq( 'a save with no provider group keeps the stored providers', isset( $cf_keep_auth['providers'] ) ? implode( ',', (array) $cf_keep_auth['providers'] ) : 'missing', 'jwt,password' );
cf_test_eq( 'a save with no verified-phone field keeps the stored flag', isset( $cf_keep_auth['require_verified_phone'] ) ? (string) $cf_keep_auth['require_verified_phone'] : 'missing', '1' );

$cf_save_funnel(
	$cf_keep_id,
	array(
		'settings'   => array( 'progress' => '1', 'override_checkout' => '0', 'override_cart' => '0' ),
		'entry_step' => '',
		'auth'       => array( 'providers_posted' => '1', 'require_verified_phone' => '0' ),
		'steps'      => array( 'home' => array( 'key' => 'home', 'type' => 'custom', 'title' => 'Home', 'variants' => array() ) ),
	)
);
$cf_cleared          = Checkflow_Repository::get( $cf_keep_id );
$cf_cleared_settings = $cf_cleared && is_array( $cf_cleared->settings ) ? $cf_cleared->settings : array();
$cf_cleared_auth     = isset( $cf_cleared_settings['auth'] ) && is_array( $cf_cleared_settings['auth'] ) ? $cf_cleared_settings['auth'] : array();
cf_test_eq( 'an empty entry step still clears the stored one', isset( $cf_cleared_settings['entry_step'] ) ? (string) $cf_cleared_settings['entry_step'] : 'missing', '' );
cf_test_eq( 'a rendered provider group with nothing ticked stores none', isset( $cf_cleared_auth['providers'] ) && is_array( $cf_cleared_auth['providers'] ) ? count( $cf_cleared_auth['providers'] ) : 'missing', 0 );
cf_test_eq( 'the verified-phone switch stores off when unticked', isset( $cf_cleared_auth['require_verified_phone'] ) ? (string) $cf_cleared_auth['require_verified_phone'] : 'missing', '0' );
Checkflow_Repository::delete( $cf_keep_id );

// The same rule for a step: a key the step card does not render survives the
// save, and the keys it does render are overwritten from the form.
$cf_step_id = Checkflow_Repository::save(
	array(
		'name'     => 'Step settings funnel',
		'slug'     => 'step-settings-' . wp_rand( 1000, 9999 ),
		'status'   => 'draft',
		'settings' => array( 'progress' => 1 ),
	)
);
Checkflow_Repository::save_steps(
	$cf_step_id,
	array(
		array(
			'key'      => 'checkout',
			'type'     => 'checkout',
			'title'    => 'Checkout',
			'settings' => array(
				'body'                   => 'Old body',
				'hide_default'           => 1,
				'next_step'              => 'thanks',
				'future_abandon_minutes' => 45,
				'future_block'           => array( 'mode' => 'compact' ),
			),
		),
	)
);
$cf_save_funnel(
	$cf_step_id,
	array(
		'settings' => array( 'progress' => '1', 'override_checkout' => '0', 'override_cart' => '0' ),
		'auth'     => array( 'providers_posted' => '1', 'mode' => 'guest', 'require_verified_phone' => '0' ),
		'steps'    => array(
			'checkout' => array(
				'key'      => 'checkout',
				'type'     => 'checkout',
				'title'    => 'Checkout',
				'body'     => 'New body',
				'variants' => array(),
			),
		),
	)
);
$cf_step_saved    = Checkflow_Repository::get( $cf_step_id );
$cf_step_settings = $cf_step_saved && isset( $cf_step_saved->steps['checkout'] ) ? $cf_step_saved->steps['checkout']->settings : array();
cf_test_eq( 'a real save keeps a step setting the editor does not render', isset( $cf_step_settings['future_abandon_minutes'] ) ? (string) $cf_step_settings['future_abandon_minutes'] : 'missing', '45' );
cf_test_eq( 'a real save keeps a nested step setting the editor does not render', isset( $cf_step_settings['future_block']['mode'] ) ? (string) $cf_step_settings['future_block']['mode'] : 'missing', 'compact' );
cf_test_eq( 'a real save still overwrites the rendered step body', isset( $cf_step_settings['body'] ) ? (string) $cf_step_settings['body'] : 'missing', 'New body' );
cf_test_eq( 'a real save still clears the unticked step switch', isset( $cf_step_settings['hide_default'] ) ? (string) $cf_step_settings['hide_default'] : 'missing', '0' );
cf_test_eq( 'a real save still overwrites the rendered step routing', isset( $cf_step_settings['next_step'] ) ? (string) $cf_step_settings['next_step'] : 'missing', '' );
Checkflow_Repository::delete( $cf_step_id );

Checkflow_Repository::delete( $cf_save_policy_id );
Checkflow_Repository::delete( $cf_save_checkout_id );
wp_set_current_user( 0 );

// ---------------------------------------------------------------------------
// 29. Failed lead emails survive a long outage and never drop silently.
// ---------------------------------------------------------------------------
$cf_limit_previous = (int) checkflow_setting( 'failed_email_limit', 200 );
cf_test_eq( 'the default failure limit covers a long outage', Checkflow_Branches::failed_email_limit(), 200 );

$cf_limit_filter = function () {
	return 3;
};
add_filter( 'checkflow_failed_email_limit', $cf_limit_filter );
Checkflow_Branches::clear_failed_emails();
add_filter( 'pre_wp_mail', $cf_mail_fail, 10, 2 );
for ( $cf_i = 1; $cf_i <= 5; $cf_i++ ) {
	Checkflow_Branches::fire( $email_branches[0], $email_step, array( 'email' => 'limit' . $cf_i . '@example.com' ) );
}
remove_filter( 'pre_wp_mail', $cf_mail_fail, 10 );
remove_filter( 'checkflow_failed_email_limit', $cf_limit_filter );
$cf_limited_rows = Checkflow_Branches::failed_emails();
cf_test_eq( 'a lowered limit keeps only the newest failures', count( $cf_limited_rows ), 3 );
cf_test_assert( 'the newest failure survives the cap', isset( $cf_limited_rows[0]['data']['email'] ) && 'limit5@example.com' === $cf_limited_rows[0]['data']['email'], wp_json_encode( $cf_limited_rows ) );
cf_test_assert( 'the oldest failure is the one dropped', false === strpos( wp_json_encode( $cf_limited_rows ), 'limit1@example.com' ) );
$cf_limit_drops = Checkflow_Branches::failed_email_drops();
cf_test_eq( 'dropped failures are counted', $cf_limit_drops['count'], 2 );
Checkflow_Branches::clear_failed_emails();
cf_test_eq( 'clearing failures resets the drop count', Checkflow_Branches::failed_email_drops()['count'], 0 );

Checkflow_Settings::update( array( 'failed_email_limit' => 50 ) );
cf_test_eq( 'the settings limit is used', Checkflow_Branches::failed_email_limit(), 50 );
Checkflow_Settings::update( array( 'failed_email_limit' => $cf_limit_previous ) );
cf_test_eq( 'the stored limit is restored', Checkflow_Branches::failed_email_limit(), $cf_limit_previous );

// ---------------------------------------------------------------------------
// 30. AI copy variants: the request, the answer shapes and the failures.
// ---------------------------------------------------------------------------
$cf_ai_before = get_option( 'checkflow_settings', array() );
Checkflow_Settings::update(
	array(
		'ai_endpoint' => 'https://ai.example.test/v1/chat/completions',
		'ai_model'    => 'test-model',
		'ai_api_key'  => 'sk-test',
	)
);

$cf_ai_seen = array();
$cf_ai_ok   = function ( $pre, $args, $url ) use ( &$cf_ai_seen ) {
	$cf_ai_seen[] = array(
		'url'  => $url,
		'body' => json_decode( (string) $args['body'], true ),
		'auth' => isset( $args['headers']['Authorization'] ) ? $args['headers']['Authorization'] : '',
	);
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode(
			array(
				'choices' => array(
					array(
						'message' => array(
							'content' => "```json\n[\"A calm first line.\",\"A bolder second line.\",{\"body\":\"A third shape.\"}]\n```",
						),
					),
				),
			)
		),
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $cf_ai_ok, 10, 3 );
$cf_ai = Checkflow_Copy::variants( 'Checkout', 'Pay securely below.', 'checkout', 2 );
cf_test_assert( 'AI copy returns the number of variants asked for', is_array( $cf_ai ) && 2 === count( $cf_ai ) && 'A calm first line.' === $cf_ai[0], wp_json_encode( $cf_ai ) );
cf_test_assert( 'AI copy reads a fenced JSON array', is_array( $cf_ai ) && 'A bolder second line.' === $cf_ai[1] );
cf_test_eq( 'the AI request carries the configured model', isset( $cf_ai_seen[0]['body']['model'] ) ? $cf_ai_seen[0]['body']['model'] : '', 'test-model' );
cf_test_eq( 'the AI key is sent as a bearer token', isset( $cf_ai_seen[0]['auth'] ) ? $cf_ai_seen[0]['auth'] : '', 'Bearer sk-test' );
cf_test_eq( 'the AI request goes to the configured endpoint', isset( $cf_ai_seen[0]['url'] ) ? $cf_ai_seen[0]['url'] : '', 'https://ai.example.test/v1/chat/completions' );
cf_test_assert(
	'the AI prompt names the step and its copy',
	isset( $cf_ai_seen[0]['body']['messages'][1]['content'] )
		&& false !== strpos( $cf_ai_seen[0]['body']['messages'][1]['content'], 'Checkout' )
		&& false !== strpos( $cf_ai_seen[0]['body']['messages'][1]['content'], 'Pay securely below.' )
);
remove_filter( 'pre_http_request', $cf_ai_ok, 10 );

$cf_ai_plain = function () {
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => "Here you go:\n\n1. First plain line.\n2. Second plain line." ) ) ) ) ),
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $cf_ai_plain, 10, 3 );
$cf_ai_plain_out = Checkflow_Copy::variants( 'Checkout', 'Pay now', 'checkout', 3 );
cf_test_assert( 'a plain numbered answer is read as variants', is_array( $cf_ai_plain_out ) && in_array( 'Second plain line.', $cf_ai_plain_out, true ), wp_json_encode( $cf_ai_plain_out ) );
remove_filter( 'pre_http_request', $cf_ai_plain, 10 );

$cf_ai_many = function () {
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => '["One.","Two.","Three.","Four.","Five."]' ) ) ) ) ),
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $cf_ai_many, 10, 3 );
$cf_ai_capped = Checkflow_Copy::variants( 'Checkout', 'Pay now', 'checkout', 9 );
cf_test_assert( 'AI copy asks for at most three variants', is_array( $cf_ai_capped ) && 3 === count( $cf_ai_capped ), wp_json_encode( $cf_ai_capped ) );
remove_filter( 'pre_http_request', $cf_ai_many, 10 );

$cf_ai_bad = function () {
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'error' => array( 'message' => 'Invalid API key' ) ) ),
		'response' => array( 'code' => 401, 'message' => 'Unauthorized' ),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $cf_ai_bad, 10, 3 );
$cf_ai_error = Checkflow_Copy::variants( 'Checkout', 'Pay now', 'checkout', 2 );
cf_test_assert(
	'an AI error reports the status and the service message',
	is_wp_error( $cf_ai_error ) && false !== strpos( $cf_ai_error->get_error_message(), '401' ) && false !== strpos( $cf_ai_error->get_error_message(), 'Invalid API key' )
);
remove_filter( 'pre_http_request', $cf_ai_bad, 10 );

$cf_ai_down = function () {
	return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
};
add_filter( 'pre_http_request', $cf_ai_down, 10, 3 );
$cf_ai_offline = Checkflow_Copy::variants( 'Checkout', 'Pay now', 'checkout', 2 );
cf_test_assert( 'an unreachable AI service is reported, not thrown', is_wp_error( $cf_ai_offline ) && 'checkflow_ai_http' === $cf_ai_offline->get_error_code() );
remove_filter( 'pre_http_request', $cf_ai_down, 10 );

$cf_ai_empty = Checkflow_Copy::variants( '', '', 'checkout', 2 );
cf_test_assert( 'AI copy asks for some copy first', is_wp_error( $cf_ai_empty ) && 'checkflow_ai_empty' === $cf_ai_empty->get_error_code() );

Checkflow_Settings::update( array( 'ai_api_key' => '' ) );
cf_test_assert( 'AI copy is off without a key', ! Checkflow_Copy::configured() );
$cf_ai_unset = Checkflow_Copy::variants( 'Checkout', 'Pay now', 'checkout', 2 );
cf_test_assert( 'AI copy explains what is missing', is_wp_error( $cf_ai_unset ) && 'checkflow_ai_config' === $cf_ai_unset->get_error_code() );

update_option( 'checkflow_settings', $cf_ai_before );
checkflow_settings( true );
cf_test_assert( 'the AI settings are restored', ! Checkflow_Copy::configured() );

// ---------------------------------------------------------------------------
// Ending a journey on a step that is not last.
// ---------------------------------------------------------------------------
$cf_end_funnel = new Checkflow_Funnel();
$cf_end_defs   = array(
	'cart'     => array( 'type' => 'cart', 'next' => 'checkout' ),
	'checkout' => array( 'type' => 'checkout', 'next' => 'thankyou' ),
	'thankyou' => array( 'type' => 'thankyou', 'next' => Checkflow_Funnel::END_ROUTE ),
	'blank'    => array( 'type' => 'custom', 'next' => '' ),
	'extra'    => array( 'type' => 'custom', 'next' => '' ),
);
foreach ( $cf_end_defs as $cf_end_key => $cf_end_def ) {
	$cf_end_step           = new Checkflow_Step();
	$cf_end_step->key      = $cf_end_key;
	$cf_end_step->type     = $cf_end_def['type'];
	$cf_end_step->title    = $cf_end_key;
	$cf_end_step->settings = '' === $cf_end_def['next'] ? array() : array( 'next_step' => $cf_end_def['next'] );
	$cf_end_step->funnel   = $cf_end_funnel;
	$cf_end_funnel->steps[ $cf_end_key ] = $cf_end_step;
}

$cf_end_after = $cf_end_funnel->configured_next_step( $cf_end_funnel->steps['thankyou'] );
cf_test_assert( 'a step set to end the journey has no step after it', null === $cf_end_after, 'next=' . ( $cf_end_after ? $cf_end_after->key : 'null' ) );
cf_test_assert( 'the journey ends on a step that is not last', null === $cf_end_funnel->next_step( $cf_end_funnel->steps['thankyou'] ) );

$cf_end_before = $cf_end_funnel->next_step( $cf_end_funnel->steps['checkout'] );
cf_test_eq( 'the step before it still reaches it', $cf_end_before ? $cf_end_before->key : '', 'thankyou' );

$cf_end_blank = $cf_end_funnel->next_step( $cf_end_funnel->steps['blank'] );
cf_test_eq( 'a step with no next step still follows the list', $cf_end_blank ? $cf_end_blank->key : '', 'extra' );
cf_test_assert( 'the last step still ends the journey', null === $cf_end_funnel->next_step( $cf_end_funnel->steps['extra'] ) );

// ---------------------------------------------------------------------------
// The cart override has one owner, like the checkout override.
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$cf_cart_owner_before = Checkflow_Repository::cart_override_funnel();
$cf_cart_owner_data   = $cf_cart_owner_before ? $cf_cart_owner_before : null;

$cf_cart_a = Checkflow_Repository::save(
	array(
		'name'     => 'Cart owner A',
		'slug'     => 'cart-owner-a-' . wp_rand( 1000, 9999 ),
		'status'   => 'active',
		'settings' => array( 'override_cart' => 1 ),
	)
);
Checkflow_Repository::save_steps( $cf_cart_a, array( array( 'key' => 'cart', 'type' => 'cart', 'title' => 'Cart', 'settings' => array() ) ) );
Checkflow_Repository::set_cart_override( $cf_cart_a );
Checkflow_Repository::flush_cache();

$cf_cart_b = Checkflow_Repository::save(
	array(
		'name'     => 'Cart owner B',
		'slug'     => 'cart-owner-b-' . wp_rand( 1000, 9999 ),
		'status'   => 'draft',
		'settings' => array( 'auth' => array( 'mode' => 'guest', 'providers' => array(), 'require_verified_phone' => 0, 'email_policy' => 'optional' ) ),
	)
);
Checkflow_Repository::save_steps( $cf_cart_b, array( array( 'key' => 'cart', 'type' => 'cart', 'title' => 'Cart', 'settings' => array() ) ) );

$cf_cart_b_steps = array( 'cart' => array( 'key' => 'cart', 'type' => 'cart', 'title' => 'Cart', 'variants' => array() ) );
$cf_cart_b_deny  = $cf_save_funnel(
	$cf_cart_b,
	array(
		'status'   => 'draft',
		'settings' => array( 'progress' => '0', 'override_checkout' => '0', 'override_cart' => '1' ),
		'steps'    => $cf_cart_b_steps,
	)
);
cf_test_assert( 'taking the cart over without the confirmation is refused', false !== strpos( $cf_cart_b_deny, 'checkflow_msg=error' ) && false !== strpos( rawurldecode( $cf_cart_b_deny ), 'Cart owner A' ), $cf_cart_b_deny );
cf_test_eq( 'a refused cart takeover keeps the flag off', (int) Checkflow_Repository::get( $cf_cart_b )->setting( 'override_cart', 0 ), 0 );

$cf_cart_b_allow = $cf_save_funnel(
	$cf_cart_b,
	array(
		'status'   => 'draft',
		'settings' => array( 'progress' => '0', 'override_checkout' => '0', 'override_cart' => '1', 'confirm_cart_takeover' => '1' ),
		'steps'    => $cf_cart_b_steps,
	)
);
cf_test_assert( 'taking the cart over with the confirmation saves', false !== strpos( $cf_cart_b_allow, 'checkflow_msg=saved' ), $cf_cart_b_allow );
cf_test_eq( 'the confirmed cart takeover turns the flag on', (int) Checkflow_Repository::get( $cf_cart_b )->setting( 'override_cart', 0 ), 1 );
cf_test_eq( 'the cart takeover clears the flag on the previous owner', (int) Checkflow_Repository::get( $cf_cart_a )->setting( 'override_cart', 1 ), 0 );

// Restore the owner this site had before the test.
Checkflow_Repository::delete( $cf_cart_a );
Checkflow_Repository::delete( $cf_cart_b );
if ( $cf_cart_owner_data ) {
	$cf_cart_restore_settings                      = is_array( $cf_cart_owner_data->settings ) ? $cf_cart_owner_data->settings : array();
	$cf_cart_restore_settings['override_cart']     = 1;
	Checkflow_Repository::save(
		array(
			'id'       => $cf_cart_owner_data->id,
			'name'     => $cf_cart_owner_data->name,
			'slug'     => $cf_cart_owner_data->slug,
			'status'   => $cf_cart_owner_data->status,
			'priority' => $cf_cart_owner_data->priority,
			'settings' => $cf_cart_restore_settings,
		)
	);
	Checkflow_Repository::set_cart_override( $cf_cart_owner_data->id );
	Checkflow_Repository::flush_cache();
	$cf_restored_owner = Checkflow_Repository::cart_override_funnel();
			cf_test_assert( 'the cart override owner is restored after the test', $cf_restored_owner && $cf_restored_owner->id === $cf_cart_owner_data->id, $cf_restored_owner ? $cf_restored_owner->name : 'none' );
	}
wp_set_current_user( 0 );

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
