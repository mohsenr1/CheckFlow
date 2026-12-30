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

// phpcs:disable -- Test harness, not shipped with the plugin.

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

$template_id = Checkflow_Portability::create_from_template( 'creator-course-checkout' );
$template    = is_int( $template_id ) ? Checkflow_Repository::get( $template_id ) : null;
cf_test_assert( 'starter template creates a funnel with its steps', $template && count( $template->steps ) === 5, 'steps=' . ( $template ? count( $template->steps ) : 0 ) );
cf_test_assert( 'a checkout step keeps the secure-checkout footer', $template && Checkflow_Steps::shows_secure_footer( $template, $template->steps['checkout'] ) );
if ( $template ) {
	Checkflow_Repository::delete( $template_id );
}

$library = Checkflow_Portability::templates();
cf_test_assert( 'the template library has the five new starters', count( $library ) >= 5, 'templates=' . count( $library ) );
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

$lead_id = Checkflow_Portability::create_from_template( 'brand-kit-landing' );
$lead    = is_int( $lead_id ) ? Checkflow_Repository::get( $lead_id ) : null;
cf_test_assert( 'the lead-capture template creates a landing form and a confirmation', $lead && isset( $lead->steps['landing'], $lead->steps['thankyou'] ) && 'landing' === $lead->steps['landing']->type );
$lead_fields = $lead && isset( $lead->steps['landing']->settings['form_fields'] ) ? (array) $lead->steps['landing']->settings['form_fields'] : array();
$lead_field_names = array();
foreach ( $lead_fields as $lead_field ) {
	$lead_field_names[] = isset( $lead_field['name'] ) ? (string) $lead_field['name'] : '';
}
cf_test_assert( 'the lead-capture form collects an email', in_array( 'email', $lead_field_names, true ), wp_json_encode( $lead_field_names ) );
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
		'brand-kit-landing' => array(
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
cf_test_assert( 'the template browser knows the checkout and lead-capture categories', isset( $browser_categories['checkout'], $browser_categories['lead-capture'] ) && 1 === $browser_categories['checkout']['count'] );
cf_test_eq( 'category labels are readable', Checkflow_Portability::category_label( 'checkout' ), 'Checkout' );
cf_test_eq( 'a bundled template is labelled as built in', $catalogue['brand-kit-landing']['source'], 'bundled' );
$browser_search  = Checkflow_Portability::filter_templates( $catalogue, 'webinar' );
$browser_bundled = Checkflow_Portability::filter_templates( $catalogue, 'brand kit' );
cf_test_assert( 'search finds bundled and catalogue templates', isset( $browser_bundled['brand-kit-landing'] ) && isset( $browser_search['remote-lead'] ) && ! isset( $browser_search['nested-rules'] ) );
$browser_category = Checkflow_Portability::filter_templates( $catalogue, '', 'checkout' );
cf_test_assert( 'category filtering keeps only that category', isset( $browser_category['creator-course-checkout'] ) && ! isset( $browser_category['brand-kit-landing'] ) );
$browser_source = Checkflow_Portability::filter_templates( $catalogue, '', '', 'catalogue' );
cf_test_assert( 'source filtering keeps only catalogue templates', isset( $browser_source['remote-lead'], $browser_source['nested-rules'] ) && ! isset( $browser_source['creator-course-checkout'] ) );
$browser_combined = Checkflow_Portability::filter_templates( $catalogue, 'brand kit', 'lead-capture' );
cf_test_assert( 'search and category filters combine', isset( $browser_combined['brand-kit-landing'] ) && 1 === count( $browser_combined ) );
cf_test_assert( 'a filter with no match returns an empty list', array() === Checkflow_Portability::filter_templates( $catalogue, 'no-such-template-xyz' ) );
$builder_all = Checkflow_Portability::filter_templates( $catalogue, '', '', '', 'block-editor' );
cf_test_assert( 'page builder filtering keeps templates that work with that builder', isset( $builder_all['remote-lead'], $builder_all['creator-course-checkout'] ) && array() === Checkflow_Portability::filter_templates( $catalogue, '', '', '', 'elementor' ) && array( 'block-editor' ) === Checkflow_Portability::template_builders( $catalogue['creator-course-checkout'] ) );
$builder_subset = array( 'one' => array( 'label' => 'One', 'builders' => array( 'elementor' ) ), 'two' => array( 'label' => 'Two', 'builders' => 'divi, gutenberg' ) );
cf_test_assert(
	'page builder filtering drops templates that do not list the builder',
	isset( Checkflow_Portability::filter_templates( $builder_subset, '', '', '', 'elementor' )['one'] )
		&& ! isset( Checkflow_Portability::filter_templates( $builder_subset, '', '', '', 'elementor' )['two'] )
		&& isset( Checkflow_Portability::filter_templates( $builder_subset, '', '', '', 'divi' )['two'] )
		&& isset( Checkflow_Portability::filter_templates( $builder_subset, '', '', '', 'block-editor' )['two'] )
);
cf_test_eq( 'page builder keys have readable labels', Checkflow_Portability::builder_label( 'elementor' ), 'Elementor' );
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
cf_test_assert( 'a catalogue template cannot replace a bundled one', isset( $catalogue['brand-kit-landing']['label'] ) && 'Brand kit landing page' === $catalogue['brand-kit-landing']['label'] );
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
cf_test_assert( 'the Templates screen renders search, category, source and builder filters', false !== strpos( $templates_screen, 'checkflow-template-filters' ) && false !== strpos( $templates_screen, 'name="templates_search"' ) && false !== strpos( $templates_screen, 'name="templates_category"' ) && false !== strpos( $templates_screen, 'name="templates_source"' ) && false !== strpos( $templates_screen, 'name="templates_builder"' ) );
cf_test_assert(
	'the Templates screen shows page builder badges with icons',
	false !== strpos( $templates_screen, 'checkflow-template-builders' )
		&& false !== strpos( $templates_screen, 'checkflow-builder-badge--block-editor' )
		&& false === strpos( $templates_screen, 'checkflow-builder-badge--elementor' )
		&& false === strpos( $templates_screen, 'checkflow-builder-badge--divi' )
		&& false !== strpos( $templates_screen, 'title="Block editor"' )
		&& false !== strpos( $templates_screen, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"' )
);
cf_test_assert( 'the Templates screen shows the matching catalogue template', false !== strpos( $templates_screen, 'Remote lead' ) && false !== strpos( $templates_screen, 'Use this template' ) );
cf_test_assert( 'the Templates screen hides templates outside the filters', false === strpos( $templates_screen, 'Creator course checkout' ) );
cf_test_assert( 'the Templates screen reports the filtered count', false !== strpos( $templates_screen, 'Showing 1 of' ) );

// Wireframe thumbnails for steps and templates.
$wireframes_method = new ReflectionMethod( 'Checkflow_Admin', 'wireframes' );
$wireframes_method->setAccessible( true );
$wireframe_symbols = $wireframes_method->invoke( null );
$wireframe_keys    = array( 'cart', 'checkout', 'thankyou', 'offer', 'upsell', 'downsell', 'crosssell', 'bump', 'login', 'landing', 'custom' );
$wireframe_missing = array_values( array_diff( $wireframe_keys, array_keys( $wireframe_symbols ) ) );
cf_test_eq( 'the wireframe icon set covers every step and commerce piece', array(), $wireframe_missing );
$wireframe_hex = array();
foreach ( $wireframe_symbols as $wire_key => $wire_markup ) {
	if ( preg_match( '/#[0-9a-f]{3,8}\b/i', $wire_markup ) ) {
		$wireframe_hex[] = $wire_key;
	}
}
cf_test_eq( 'each wireframe icon uses no hard-coded colour', array(), $wireframe_hex );
$wire_key_method = new ReflectionMethod( 'Checkflow_Admin', 'wireframe_key' );
$wire_key_method->setAccessible( true );
cf_test_assert( 'step types and aliases map to their wireframe icons', 'cart' === $wire_key_method->invoke( null, 'cart' ) && 'thankyou' === $wire_key_method->invoke( null, 'thank-you' ) && 'bump' === $wire_key_method->invoke( null, 'order_bump' ) && 'crosssell' === $wire_key_method->invoke( null, 'cross-sell' ) );
cf_test_assert( 'unknown add-on step types fall back to the custom page wireframe', 'custom' === $wire_key_method->invoke( null, 'addon-survey' ) );
$wire_svg_method = new ReflectionMethod( 'Checkflow_Admin', 'wireframe_svg' );
$wire_svg_method->setAccessible( true );
$wire_cart_svg = $wire_svg_method->invoke( null, 'cart' );
cf_test_assert( 'a wireframe icon is one-colour inline SVG that scales from a viewBox', false !== strpos( $wire_cart_svg, 'viewBox="0 0 24 24"' ) && false !== strpos( $wire_cart_svg, 'stroke="currentColor"' ) && false !== strpos( $wire_cart_svg, 'stroke-width="1.8"' ) && false !== strpos( $wire_cart_svg, 'fill="none"' ) && false !== strpos( $wire_cart_svg, '#checkflow-wire-cart' ) && false === strpos( $wire_cart_svg, 'style=' ) );
$builder_icons_method = new ReflectionMethod( 'Checkflow_Admin', 'builder_icons' );
$builder_icons_method->setAccessible( true );
$builder_icons = $builder_icons_method->invoke( null );
cf_test_eq( 'every supported page builder has an icon', array_keys( Checkflow_Portability::builders() ), array_keys( $builder_icons ) );
$builder_icon_method = new ReflectionMethod( 'Checkflow_Admin', 'builder_icon' );
$builder_icon_method->setAccessible( true );
$builder_icon_svg = $builder_icon_method->invoke( null, 'elementor' );
cf_test_assert(
	'a page builder badge icon is inline SVG drawn with currentColor',
	false !== strpos( $builder_icon_svg, 'viewBox="0 0 24 24"' )
		&& false !== strpos( $builder_icon_svg, 'fill="currentColor"' )
		&& false !== strpos( $builder_icon_svg, 'aria-hidden="true"' )
		&& false === strpos( $builder_icon_svg, 'style=' )
);
$editor_icons_method = new ReflectionMethod( 'Checkflow_Admin', 'step_icon_map' );
$editor_icons_method->setAccessible( true );
$editor_icons = $editor_icons_method->invoke( null );
cf_test_assert( 'every step type has an editor icon mapping', isset( $editor_icons['cart'], $editor_icons['checkout'], $editor_icons['thankyou'], $editor_icons['offer'], $editor_icons['login'], $editor_icons['custom'], $editor_icons['landing'] ) && 'custom' === $editor_icons['custom'] );
$thumb_method = new ReflectionMethod( 'Checkflow_Admin', 'template_thumbnail' );
$thumb_method->setAccessible( true );
$thumb_html = $thumb_method->invoke(
	null,
	array(
		'steps' => array(
			array( 'type' => 'cart', 'settings' => array( 'bumps' => array( array( 'product_id' => 1 ) ) ) ),
			array(
				'type'     => 'checkout',
				'settings' => array(
					'offers' => array(
						array( 'type' => 'upsell' ),
						array( 'type' => 'down sell' ),
						array( 'type' => 'cross-sell' ),
					),
				),
			),
			array( 'type' => 'thankyou', 'settings' => array() ),
		),
	)
);
cf_test_assert(
	'the flow lists three pages and nests the order bump and offers within them',
	false !== strpos( $thumb_html, 'class="checkflow-template-thumb"' )
	&& false !== strpos( $thumb_html, 'class="checkflow-wireframe-tile__label">Cart<' )
	&& 3 === substr_count( $thumb_html, '<li ' )
	&& 4 === substr_count( $thumb_html, '<small>' )
	&& false !== strpos( $thumb_html, '#checkflow-wire-cart' )
	&& false !== strpos( $thumb_html, '#checkflow-wire-bump' )
	&& false !== strpos( $thumb_html, '#checkflow-wire-checkout' )
	&& false !== strpos( $thumb_html, '#checkflow-wire-upsell' )
	&& false !== strpos( $thumb_html, '#checkflow-wire-downsell' )
	&& false !== strpos( $thumb_html, '#checkflow-wire-crosssell' )
	&& false !== strpos( $thumb_html, '#checkflow-wire-thankyou' )
);
cf_test_assert(
	'the Templates screen renders the wireframe sprite and template thumbnails',
	false !== strpos( $templates_screen, 'class="checkflow-wireframes"' )
	&& false !== strpos( $templates_screen, 'id="checkflow-wire-cart"' )
	&& false !== strpos( $templates_screen, 'class="checkflow-template-thumb"' )
	&& false !== strpos( $templates_screen, '#checkflow-wire-landing' )
);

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
cf_test_assert( 'an invalid catalogue leaves the bundled library intact', isset( $catalogue_bad_library['brand-kit-landing'] ) && ! isset( $catalogue_bad_library['remote-lead'] ) );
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

// The public catalogue pack shipped with the plugin uses the documented format.
$official_pack_file = dirname( __DIR__ ) . '/catalogue/checkflow-templates.json';
$official_body      = is_readable( $official_pack_file ) ? (string) file_get_contents( $official_pack_file ) : '';
$official_pack      = json_decode( $official_body, true );
cf_test_assert(
	'the shipped catalogue pack is valid format 1 JSON',
	is_array( $official_pack ) && isset( $official_pack['format'], $official_pack['templates'] ) && 1 === (int) $official_pack['format'] && is_array( $official_pack['templates'] ) && count( $official_pack['templates'] ) >= 4
);
$official_url  = 'https://catalogue.example.test/official.json';
$official_http = function ( $pre, $args, $url ) use ( $official_body ) {
	return array(
		'headers'  => array(),
		'body'     => $official_body,
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
		'filename' => null,
	);
};
$official_settings_before = get_option( 'checkflow_settings', array() );
Checkflow_Settings::update( array( 'template_catalogue_url' => $official_url ) );
Checkflow_Portability::flush_catalogue( $official_url );
add_filter( 'pre_http_request', $official_http, 10, 3 );
$official_library = Checkflow_Portability::templates();
cf_test_assert(
	'the shipped catalogue pack adds remote templates with the catalogue source',
	isset( $official_library['holiday-gift-checkout'], $official_library['wholesale-order-form'] ) && 'catalogue' === $official_library['holiday-gift-checkout']['source']
);
$official_categories = Checkflow_Portability::categories( $official_library );
cf_test_assert(
	'a pack category label is used for its remote templates',
	isset( $official_categories['holiday'] ) && 'Holiday sales' === $official_categories['holiday']['label'] && 1 === $official_categories['holiday']['count']
);
cf_test_assert(
	'a pack category label resolves for one remote template',
	'Holiday sales' === Checkflow_Portability::template_category_label( $official_library['holiday-gift-checkout'] )
);
$official_category = Checkflow_Portability::filter_templates( $official_library, '', 'holiday' );
cf_test_assert(
	'the category filter shows only the remote templates from that pack category',
	isset( $official_category['holiday-gift-checkout'] ) && ! isset( $official_category['wholesale-order-form'], $official_category['creator-course-checkout'] )
);
$official_source = Checkflow_Portability::filter_templates( $official_library, '', '', 'catalogue' );
cf_test_assert(
	'the source filter shows the remote templates',
	isset( $official_source['holiday-gift-checkout'], $official_source['wholesale-order-form'] ) && ! isset( $official_source['creator-course-checkout'] )
);
$official_search = Checkflow_Portability::filter_templates( $official_library, 'Holiday sales' );
cf_test_assert( 'search finds a remote template by its pack category label', isset( $official_search['holiday-gift-checkout'] ) && ! isset( $official_search['brand-kit-landing'] ) );
$official_get_before = $_GET;
$_GET['templates_category'] = 'holiday';
$_GET['templates_source']   = 'catalogue';
wp_set_current_user( 1 );
ob_start();
Checkflow_Admin::screen_templates();
$official_screen = ob_get_clean();
wp_set_current_user( 0 );
$_GET = $official_get_before;
cf_test_assert(
	'the Templates screen lists a remote template under its pack category',
	false !== strpos( $official_screen, 'Holiday gift checkout' ) && false !== strpos( $official_screen, 'Holiday sales' ) && false === strpos( $official_screen, 'Creator course checkout' )
);
$official_id = Checkflow_Portability::create_from_template( 'wholesale-order-form' );
$official    = is_int( $official_id ) ? Checkflow_Repository::get( $official_id ) : null;
cf_test_assert( 'a shipped pack template imports as a draft', $official && 'draft' === $official->status && isset( $official->steps['landing'] ) );
if ( $official ) {
	Checkflow_Repository::delete( $official_id );
}
remove_filter( 'pre_http_request', $official_http, 10 );
update_option( 'checkflow_settings', is_array( $official_settings_before ) ? $official_settings_before : array() );
checkflow_settings( true );
Checkflow_Portability::flush_catalogue( $official_url );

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
		$cf_recovery_mails = array();
		$cf_capture_mail   = function ( $return, $atts ) use ( &$cf_recovery_mails ) {
			$cf_recovery_mails[] = $atts;
			return true;
		};
		add_filter( 'pre_wp_mail', $cf_capture_mail, 10, 2 );
		Checkflow_Recovery::scan();
		remove_filter( 'pre_wp_mail', $cf_capture_mail, 10 );

		$after = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$recoveries} WHERE id = %d", (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		cf_test_eq( 'the reminder is recorded once', (int) $after->attempts, 1 );
		cf_test_assert( 'the reminder email carries a resume link', ! empty( $cf_recovery_mails[0]['message'] ) && false !== strpos( $cf_recovery_mails[0]['message'], 'cf_resume=' ) );
		cf_test_assert( 'the reminder email carries an unsubscribe link', ! empty( $cf_recovery_mails[0]['message'] ) && false !== strpos( $cf_recovery_mails[0]['message'], 'cf_unsub=' ) );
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

		// Block checkout guests: contact details come from the Store API order
		// update, not from the classic order-review AJAX call.
		cf_test_assert( 'recovery listens to the Store API order update', false !== has_action( 'woocommerce_store_api_checkout_update_order_from_request', array( 'Checkflow_Recovery', 'capture_from_store_api' ) ) );
		$cf_block_email = 'cf-block-' . wp_rand( 1000, 9999 ) . '@example.com';
		$cf_block_order = function_exists( 'wc_create_order' ) ? wc_create_order() : null;
		if ( $cf_block_order ) {
			$cf_block_order->set_billing_email( $cf_block_email );
			$cf_block_order->set_billing_phone( '+15550100199' );
			$cf_block_order->set_billing_first_name( 'Block' );
			$cf_block_order->save();
			Checkflow_Recovery::capture_from_store_api( $cf_block_order );
			$block_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$recoveries} WHERE id = %d", (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			cf_test_eq( 'a Checkout Block guest email is captured for recovery', $block_row ? $block_row->email : '', $cf_block_email );
			cf_test_eq( 'a Checkout Block guest phone is captured for recovery', $block_row ? $block_row->phone : '', '+15550100199' );
			cf_test_eq( 'a Checkout Block guest name is captured for recovery', $block_row ? $block_row->name : '', 'Block' );
			$wpdb->update( $recoveries, array( 'email' => $test_email, 'phone' => '', 'name' => 'Harness' ), array( 'id' => (int) $row->id ), array( '%s', '%s', '%s' ), array( '%d' ) );
			$cf_block_order->delete( true );
		}

		// Unsubscribe stops reminders and refuses later resume links.
		$unsub_url = Checkflow_Recovery::unsubscribe_url( $after );
		parse_str( (string) wp_parse_url( $unsub_url, PHP_URL_QUERY ), $unsub_args );
		cf_test_assert( 'the unsubscribe link carries a row id and token', ! empty( $unsub_args['cf_unsub'] ) && ! empty( $unsub_args['t'] ) );
		cf_test_assert( 'a bad unsubscribe token is refused', ! Checkflow_Recovery::process_unsubscribe( (int) $after->id, 'bad-token' ) );
		cf_test_assert( 'a valid unsubscribe token stops reminders', Checkflow_Recovery::process_unsubscribe( (int) $after->id, $unsub_args['t'] ) );
		$unsub_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$recoveries} WHERE id = %d", (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		cf_test_eq( 'the recovery row is marked unsubscribed', $unsub_row ? $unsub_row->status : '', 'unsubscribed' );
		cf_test_assert( 'an unsubscribed row cannot resume its cart', ! Checkflow_Recovery::resume_link_is_valid( $unsub_row, $after->token ) );
		Checkflow_Recovery::capture( array( 'email' => $test_email, 'name' => 'Harness' ) );
		$unsub_after_capture = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$recoveries} WHERE id = %d", (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		cf_test_eq( 'a later capture does not reopen an unsubscribed row', $unsub_after_capture ? $unsub_after_capture->status : '', 'unsubscribed' );

		// Reusable resume links: valid again in the window, refused when stale,
		// converted or signed with another token.
		$wpdb->update( $recoveries, array( 'status' => 'open' ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
		$open_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$recoveries} WHERE id = %d", (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		cf_test_assert( 'a fresh signed resume link is valid', Checkflow_Recovery::resume_link_is_valid( $open_row, $after->token ) );
		cf_test_assert( 'a resume link with a wrong token is refused', ! Checkflow_Recovery::resume_link_is_valid( $open_row, 'bad-token' ) );
		$resumed_row           = clone $open_row;
		$resumed_row->status   = 'resumed';
		cf_test_assert( 'a resume link can be reused inside its window', Checkflow_Recovery::resume_link_is_valid( $resumed_row, $after->token ) );
		$converted_row         = clone $open_row;
		$converted_row->status = 'converted';
		cf_test_assert( 'a resume link is refused after conversion', ! Checkflow_Recovery::resume_link_is_valid( $converted_row, $after->token ) );
		$stale_row              = clone $open_row;
		$stale_row->reminded_at = gmdate( 'Y-m-d H:i:s', time() - ( 8 * DAY_IN_SECONDS ) );
		cf_test_assert( 'a reused resume link still expires from the reminder date', ! Checkflow_Recovery::resume_link_is_valid( $stale_row, $after->token ) );

		// Restoring a pre-purchase offer line keeps its offer metadata and price.
		WC()->cart->empty_cart();
		$cf_offer_price = 3.25;
		$cf_offer_id    = 'offer-harness';
		WC()->session->set( 'checkflow_offer_prices', array( $product->get_id() => $cf_offer_price ) );
		WC()->cart->add_to_cart( $product->get_id(), 1, 0, array(), array( 'checkflow_offer' => $cf_offer_id, 'checkflow_offer_price' => $cf_offer_price ) );
		WC()->cart->calculate_totals();
		Checkflow_Recovery::capture( array( 'email' => $test_email, 'name' => 'Harness' ) );
		$offer_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$recoveries} WHERE id = %d", (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		WC()->cart->empty_cart();
		WC()->session->set( 'checkflow_offer_prices', array() );
		cf_test_assert( 'restoring the recovery cart succeeds', $offer_row && Checkflow_Recovery::restore_cart( $offer_row ) );
		$restored_items = WC()->cart->get_cart();
		$restored_item  = $restored_items ? reset( $restored_items ) : array();
		cf_test_eq( 'the restored line keeps its offer id', isset( $restored_item['checkflow_offer'] ) ? $restored_item['checkflow_offer'] : '', $cf_offer_id );
		cf_test_assert( 'the restored line keeps its offer price metadata', isset( $restored_item['checkflow_offer_price'] ) && abs( (float) $restored_item['checkflow_offer_price'] - $cf_offer_price ) < 0.001 );
		cf_test_assert( 'the restored line is priced at the offer price', isset( $restored_item['data'] ) && abs( (float) $restored_item['data']->get_price() - $cf_offer_price ) < 0.001, isset( $restored_item['data'] ) ? 'price=' . $restored_item['data']->get_price() : 'no data' );
		$restored_prices = (array) WC()->session->get( 'checkflow_offer_prices', array() );
		cf_test_assert( 'the restored session keeps the offer price map', isset( $restored_prices[ $product->get_id() ] ) && abs( (float) $restored_prices[ $product->get_id() ] - $cf_offer_price ) < 0.001 );
		WC()->cart->empty_cart();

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

$cf_saved_funnel_id = Checkflow_Portability::create_from_template( 'brand-kit-landing' );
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
	$cf_charge_total = $cf_charge_order->get_total();
	$cf_applied = $cf_apply_offer->invoke(
		null,
		$cf_charge_order,
		array( 'id' => 'cftest-charge', 'product_id' => $product->get_id(), 'price' => 5, 'quantity' => 1, 'title' => 'Charge test', 'charge' => '1' )
	);
	remove_action( 'checkflow_charge_upsell', $cf_charge_capture, 10 );
	cf_test_assert( 'an offer Checkflow cannot charge is rejected', is_wp_error( $cf_applied ) && 'checkflow_offer_charge_failed' === $cf_applied->get_error_code(), is_wp_error( $cf_applied ) ? $cf_applied->get_error_code() : 'no error' );
	cf_test_assert( 'the gateway action receives the charge request', array( true, 'cftest-charge' ) === $cf_charge_args, wp_json_encode( $cf_charge_args ) );
	cf_test_eq( 'an order Checkflow cannot charge is marked unavailable', $cf_charge_order->get_meta( '_checkflow_offer_charge' ), 'unavailable' );
	cf_test_eq( 'the offer is removed from an order Checkflow cannot charge', count( $cf_charge_order->get_items() ), 1 );
	cf_test_eq( 'the unavailable offer restores the order total', $cf_charge_order->get_total(), $cf_charge_total );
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
	cf_test_assert( 'an order paid with another gateway cannot keep an unpaid offer', is_wp_error( $cf_cod_result ) && 'checkflow_offer_charge_failed' === $cf_cod_result->get_error_code(), is_wp_error( $cf_cod_result ) ? $cf_cod_result->get_error_code() : 'no error' );
	cf_test_eq( 'the unsupported gateway is recorded', $cf_cod_order->get_meta( '_checkflow_offer_charge' ), 'unavailable' );
	cf_test_eq( 'no Stripe request is sent for another gateway', count( $cf_http_calls ), 0 );
	cf_test_eq( 'the offer is removed from the other gateway order', count( $cf_cod_order->get_items() ), 1 );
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
	cf_test_assert( 'an unpaid order does not keep a free offer', is_wp_error( $cf_unpaid_result ) && 'checkflow_offer_charge_failed' === $cf_unpaid_result->get_error_code(), is_wp_error( $cf_unpaid_result ) ? $cf_unpaid_result->get_error_code() : 'no error' );
	cf_test_eq( 'an unpaid order is left uncharged', $cf_unpaid_order->get_meta( '_checkflow_offer_charge' ), 'unavailable' );
	cf_test_eq( 'no card is charged before the order is paid', count( $cf_http_calls ), 0 );
	cf_test_eq( 'the offer is removed from the unpaid order', count( $cf_unpaid_order->get_items() ), 1 );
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
	cf_test_assert( 'a processing charge does not keep an unpaid offer', is_wp_error( $cf_pending_result ) && 'checkflow_offer_charge_pending' === $cf_pending_result->get_error_code(), is_wp_error( $cf_pending_result ) ? $cf_pending_result->get_error_code() : 'no error' );
	cf_test_eq( 'a processing charge is recorded as pending', $cf_pending_order->get_meta( '_checkflow_offer_charge' ), 'processing' );
	cf_test_eq( 'a processing charge removes the offer from the order', count( $cf_pending_order->get_items() ), 1 );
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
	cf_test_assert( 'the second processing charge does not keep an unpaid offer', is_wp_error( $cf_cancel_result ) && 'checkflow_offer_charge_pending' === $cf_cancel_result->get_error_code(), is_wp_error( $cf_cancel_result ) ? $cf_cancel_result->get_error_code() : 'no error' );
	cf_test_eq( 'the second processing charge is recorded as pending', $cf_cancel_order->get_meta( '_checkflow_offer_charge' ), 'processing' );
	cf_test_eq( 'the second processing charge removes the offer from the order', count( $cf_cancel_order->get_items() ), 1 );
	cf_test_eq( 'the second processing charge restores the order total', $cf_cancel_order->get_total(), $cf_cancel_total );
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
	cf_test_assert( 'a timed out Stripe request holds back the unpaid offer', is_wp_error( $cf_ambiguous_result ) && 'checkflow_offer_charge_pending' === $cf_ambiguous_result->get_error_code(), is_wp_error( $cf_ambiguous_result ) ? $cf_ambiguous_result->get_error_code() : 'no error' );
	cf_test_eq( 'a timed out charge is recorded as unknown, not failed', $cf_ambiguous_order->get_meta( '_checkflow_offer_charge' ), 'unknown' );
	cf_test_eq( 'the offer is removed from the order while the charge is unknown', count( $cf_ambiguous_order->get_items() ), 1 );
	$cf_ambiguous_records = $cf_ambiguous_order->get_meta( '_checkflow_offer_charges' );
	$cf_ambiguous_key     = 'checkflow-upsell-' . $cf_ambiguous_id . '-cfstripe-timeout';
	cf_test_eq( 'the unknown attempt keeps its idempotency key', isset( $cf_ambiguous_records['cfstripe-timeout']['idempotency'] ) ? $cf_ambiguous_records['cfstripe-timeout']['idempotency'] : '', $cf_ambiguous_key );
	cf_test_eq( 'the unknown attempt stores no PaymentIntent yet', isset( $cf_ambiguous_records['cfstripe-timeout']['intent'] ) ? $cf_ambiguous_records['cfstripe-timeout']['intent'] : 'missing', '' );
	$cf_ambiguous_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_ambiguous_id ) ) as $cf_note ) {
		$cf_ambiguous_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the order note says the card may have been charged', false !== strpos( $cf_ambiguous_notes, 'may or may not have been charged' ), $cf_ambiguous_notes );
	cf_test_assert( 'the order note says the offer was removed while the charge is checked', false !== strpos( $cf_ambiguous_notes, 'The offer was removed from the order while Checkflow looks the payment up' ), $cf_ambiguous_notes );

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
	cf_test_assert( 'an unreadable 5xx response holds back the unpaid offer', is_wp_error( $cf_unreadable_result ) && 'checkflow_offer_charge_pending' === $cf_unreadable_result->get_error_code(), is_wp_error( $cf_unreadable_result ) ? $cf_unreadable_result->get_error_code() : 'no error' );
	cf_test_eq( 'a 5xx without a Stripe error body is recorded as unknown', $cf_unreadable_order->get_meta( '_checkflow_offer_charge' ), 'unknown' );
	cf_test_eq( 'the offer is removed after an unreadable 5xx', count( $cf_unreadable_order->get_items() ), 1 );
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
	cf_test_assert( 'a processing WooPayments charge does not keep an unpaid offer', is_wp_error( $cf_woopay_pending_result ) && 'checkflow_offer_charge_pending' === $cf_woopay_pending_result->get_error_code(), is_wp_error( $cf_woopay_pending_result ) ? $cf_woopay_pending_result->get_error_code() : 'no error' );
	cf_test_eq( 'a processing WooPayments charge is recorded as pending', $cf_woopay_pending->get_meta( '_checkflow_offer_charge' ), 'processing' );
	cf_test_eq( 'a processing WooPayments charge removes the offer from the order', count( $cf_woopay_pending->get_items() ), 1 );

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
	cf_test_assert( 'a timed out WooPayments request holds back the unpaid offer', is_wp_error( $cf_woopay_unknown_result ) && 'checkflow_offer_charge_pending' === $cf_woopay_unknown_result->get_error_code(), is_wp_error( $cf_woopay_unknown_result ) ? $cf_woopay_unknown_result->get_error_code() : 'no error' );
	cf_test_eq( 'a timed out WooPayments charge is recorded as unknown', $cf_woopay_unknown->get_meta( '_checkflow_offer_charge' ), 'unknown' );
	cf_test_eq( 'the unknown WooPayments offer is removed from the order', count( $cf_woopay_unknown->get_items() ), 1 );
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

// ---------------------------------------------------------------------------
// 27e. Square off-session charging shares the flow.
// ---------------------------------------------------------------------------
$cf_square_credentials = function () {
	return array(
		'access_token' => 'sq_test_token',
		'sandbox'      => true,
		'location_id'  => 'LOC_TEST',
	);
};
add_filter( 'checkflow_square_credentials', $cf_square_credentials, 10, 1 );

$cf_make_square_order = function ( $product, $method = 'square_credit_card', $card = 'sq_card_1', $customer = 'sq_cust_1', $paid = true ) {
	$order = wc_create_order();
	if ( ! $order || is_wp_error( $order ) ) {
		return null;
	}
	$order->add_product( $product, 1 );
	$order->set_payment_method( $method );
	$order->set_currency( 'USD' );
	if ( $customer ) {
		$order->update_meta_data( '_wc_square_credit_card_customer_id', $customer );
	}
	if ( $card ) {
		$order->update_meta_data( '_wc_square_credit_card_payment_token', $card );
	}
	$order->calculate_totals();
	if ( $paid ) {
		$order->set_status( 'processing' );
	}
	$order->save();
	return $order;
};

$cf_square_calls    = array();
$cf_square_response = null;
$cf_square_retrieve = null;
$cf_square_create_filter = function ( $result, $params, $idempotency, $order, $offer ) use ( &$cf_square_calls, &$cf_square_response ) {
	$cf_square_calls[] = array(
		'params'      => $params,
		'idempotency' => $idempotency,
		'offer'       => $offer['id'],
	);
	return $cf_square_response;
};
$cf_square_retrieve_filter = function ( $result, $payment_id ) use ( &$cf_square_retrieve ) {
	return $cf_square_retrieve;
};
add_filter( 'checkflow_square_create_payment', $cf_square_create_filter, 10, 5 );
add_filter( 'checkflow_square_retrieve_payment', $cf_square_retrieve_filter, 10, 2 );

$cf_square_calls    = array();
$cf_square_response = array(
	'payment' => array(
		'id'     => 'sq_pay_123',
		'status' => 'COMPLETED',
	),
);
$cf_square_order = $product ? $cf_make_square_order( $product ) : null;
if ( $cf_square_order ) {
	$cf_square_offer = array(
		'id'         => 'cfsquare-ok',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'Square upsell',
		'charge'     => '1',
	);
	$cf_square_result = $cf_apply_offer->invoke( null, $cf_square_order, $cf_square_offer );
	cf_test_assert( 'a charged Square offer stays on the order', true === $cf_square_result, is_wp_error( $cf_square_result ) ? $cf_square_result->get_error_message() : '' );
	cf_test_eq( 'the Square charge is recorded on the order', $cf_square_order->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_square_records = $cf_square_order->get_meta( '_checkflow_offer_charges' );
	cf_test_eq( 'the Square payment is stored with the offer', isset( $cf_square_records['cfsquare-ok']['intent'] ) ? $cf_square_records['cfsquare-ok']['intent'] : '', 'sq_pay_123' );
	cf_test_eq( 'the Square record names its gateway', isset( $cf_square_records['cfsquare-ok']['gateway'] ) ? $cf_square_records['cfsquare-ok']['gateway'] : '', 'square' );
	cf_test_eq( 'the charged Square offer keeps its line item', count( $cf_square_order->get_items() ), 2 );
	cf_test_eq( 'one Square request is made', count( $cf_square_calls ), 1 );
	$cf_square_sent = $cf_square_calls ? $cf_square_calls[0]['params'] : array();
	cf_test_eq( 'the Square amount is sent in cents', isset( $cf_square_sent['amount_money']['amount'] ) ? $cf_square_sent['amount_money']['amount'] : '', 500 );
	cf_test_eq( 'the Square currency is sent in upper case', isset( $cf_square_sent['amount_money']['currency'] ) ? $cf_square_sent['amount_money']['currency'] : '', 'USD' );
	cf_test_eq( 'the Square charge uses the saved card on file', isset( $cf_square_sent['source_id'] ) ? $cf_square_sent['source_id'] : '', 'sq_card_1' );
	cf_test_eq( 'the Square charge carries the customer', isset( $cf_square_sent['customer_id'] ) ? $cf_square_sent['customer_id'] : '', 'sq_cust_1' );
	cf_test_eq( 'the Square charge captures without a redirect', ! empty( $cf_square_sent['autocomplete'] ) ? 'yes' : 'no', 'yes' );
	cf_test_eq( 'the Square charge sends the location', isset( $cf_square_sent['location_id'] ) ? $cf_square_sent['location_id'] : '', 'LOC_TEST' );
	cf_test_assert( 'the Square request is idempotent per order and offer', ! empty( $cf_square_calls[0]['idempotency'] ) && 0 === strpos( $cf_square_calls[0]['idempotency'], 'cf-' ), isset( $cf_square_calls[0]['idempotency'] ) ? $cf_square_calls[0]['idempotency'] : '' );
	cf_test_assert( 'the Square idempotency key fits the API limit', isset( $cf_square_calls[0]['idempotency'] ) && strlen( $cf_square_calls[0]['idempotency'] ) <= 45, isset( $cf_square_calls[0]['idempotency'] ) ? (string) strlen( $cf_square_calls[0]['idempotency'] ) : '' );
	$cf_square_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_square_order->get_id() ) ) as $cf_note ) {
		$cf_square_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the order note records the Square charge', false !== strpos( $cf_square_notes, 'Square charged' ) && false !== strpos( $cf_square_notes, 'sq_pay_123' ) && false !== strpos( $cf_square_notes, 'sandbox mode' ), $cf_square_notes );

	$cf_before_repeat = count( $cf_square_calls );
	Checkflow_Square_Charging::charge( true, $cf_square_order, $cf_square_offer );
	cf_test_eq( 'a second Square charge request for the same offer is ignored', count( $cf_square_calls ), $cf_before_repeat );
	$cf_square_order->delete( true );
} else {
	cf_test_assert( 'the Square test order is creatable', false );
}

$cf_square_calls    = array();
$cf_square_response = new WP_Error( 'checkflow_square_declined', 'Your card was declined.' );
$cf_square_decline = $product ? $cf_make_square_order( $product ) : null;
if ( $cf_square_decline ) {
	$cf_square_total = $cf_square_decline->get_total();
	$cf_square_offer = array(
		'id'         => 'cfsquare-decline',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'Declined Square upsell',
		'charge'     => '1',
	);
	$cf_square_declined = $cf_apply_offer->invoke( null, $cf_square_decline, $cf_square_offer );
	cf_test_assert( 'a declined Square charge returns an error', is_wp_error( $cf_square_declined ) && 'checkflow_offer_charge_failed' === $cf_square_declined->get_error_code(), is_wp_error( $cf_square_declined ) ? $cf_square_declined->get_error_code() : 'no error' );
	cf_test_eq( 'the declined Square charge is recorded as failed', $cf_square_decline->get_meta( '_checkflow_offer_charge' ), 'failed' );
	cf_test_eq( 'the declined Square offer is removed from the order', count( $cf_square_decline->get_items() ), 1 );
	cf_test_eq( 'the Square decline restores the order total', $cf_square_decline->get_total(), $cf_square_total );
	$cf_square_decline_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_square_decline->get_id() ) ) as $cf_note ) {
		$cf_square_decline_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the Square decline note explains the failure and rollback', false !== strpos( $cf_square_decline_notes, 'Square could not charge' ) && false !== strpos( $cf_square_decline_notes, 'Your card was declined.' ) && false !== strpos( $cf_square_decline_notes, 'removed from the order' ), $cf_square_decline_notes );

	$cf_square_calls    = array();
	$cf_square_response = array( 'payment' => array( 'id' => 'sq_pay_retry', 'status' => 'COMPLETED' ) );
	$cf_square_retry = $cf_apply_offer->invoke( null, $cf_square_decline, $cf_square_offer );
	cf_test_assert( 'the shopper can accept the same Square offer again', true === $cf_square_retry, is_wp_error( $cf_square_retry ) ? $cf_square_retry->get_error_message() : '' );
	cf_test_eq( 'the Square retry is charged', $cf_square_decline->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_square_retry_key = $cf_square_calls ? $cf_square_calls[0]['idempotency'] : '';
	cf_test_assert( 'a Square retry uses a fresh idempotency key', '-2' === substr( $cf_square_retry_key, -2 ), $cf_square_retry_key );
	$cf_square_decline->delete( true );
} else {
	cf_test_assert( 'the Square decline test order is creatable', false );
}

$cf_square_calls    = array();
$cf_square_response = null;
$cf_square_nocard   = $product ? $cf_make_square_order( $product, 'square_credit_card', '' ) : null;
if ( $cf_square_nocard ) {
	$cf_square_nocard_result = $cf_apply_offer->invoke(
		null,
		$cf_square_nocard,
		array(
			'id'         => 'cfsquare-nocard',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'No card Square upsell',
			'charge'     => '1',
		)
	);
	cf_test_assert( 'a Square order without a saved card fails', is_wp_error( $cf_square_nocard_result ) && 'checkflow_offer_charge_failed' === $cf_square_nocard_result->get_error_code(), is_wp_error( $cf_square_nocard_result ) ? $cf_square_nocard_result->get_error_code() : 'no error' );
	cf_test_eq( 'the missing Square card is recorded as failed', $cf_square_nocard->get_meta( '_checkflow_offer_charge' ), 'failed' );
	cf_test_eq( 'no Square request is sent without a card', count( $cf_square_calls ), 0 );
	cf_test_eq( 'the uncharged Square offer is removed from the order', count( $cf_square_nocard->get_items() ), 1 );
	$cf_square_nocard->delete( true );
} else {
	cf_test_assert( 'the missing Square card test order is creatable', false );
}

$cf_square_calls    = array();
$cf_square_response = array( 'payment' => array( 'id' => 'sq_pay_pending', 'status' => 'APPROVED' ) );
$cf_square_retrieve = null;
$cf_square_pending  = $product ? $cf_make_square_order( $product ) : null;
if ( $cf_square_pending ) {
	$cf_square_pending_id = $cf_square_pending->get_id();
	$cf_square_pending_result = $cf_apply_offer->invoke(
		null,
		$cf_square_pending,
		array(
			'id'         => 'cfsquare-pending',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Pending Square upsell',
			'charge'     => '1',
		)
	);
	cf_test_assert( 'a pending Square charge does not keep an unpaid offer', is_wp_error( $cf_square_pending_result ) && 'checkflow_offer_charge_pending' === $cf_square_pending_result->get_error_code(), is_wp_error( $cf_square_pending_result ) ? $cf_square_pending_result->get_error_code() : 'no error' );
	cf_test_eq( 'a pending Square charge is recorded as processing', $cf_square_pending->get_meta( '_checkflow_offer_charge' ), 'processing' );
	cf_test_eq( 'a pending Square charge removes the offer from the order', count( $cf_square_pending->get_items() ), 1 );

	$cf_square_retrieve = array( 'payment' => array( 'id' => 'sq_pay_pending', 'status' => 'COMPLETED' ) );
	delete_transient( 'checkflow_square_reconcile_lock' );
	Checkflow_Square_Charging::reconcile();
	$cf_square_pending_reloaded = wc_get_order( $cf_square_pending_id );
	cf_test_eq( 'a completed Square payment settles as charged', $cf_square_pending_reloaded->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_square_pending_records = $cf_square_pending_reloaded->get_meta( '_checkflow_offer_charges' );
	cf_test_eq( 'the settled Square record stores the payment id', isset( $cf_square_pending_records['cfsquare-pending']['charge'] ) ? $cf_square_pending_records['cfsquare-pending']['charge'] : '', 'sq_pay_pending' );
	cf_test_eq( 'the settled Square offer keeps its line item', count( $cf_square_pending_reloaded->get_items() ), 2 );
	$cf_square_pending->delete( true );
} else {
	cf_test_assert( 'the pending Square charge test order is creatable', false );
}

$cf_square_calls    = array();
$cf_square_response = array( 'payment' => array( 'id' => 'sq_pay_cancel', 'status' => 'APPROVED' ) );
$cf_square_retrieve = array( 'payment' => array( 'id' => 'sq_pay_cancel', 'status' => 'FAILED', 'message' => 'The payment failed.' ) );
$cf_square_cancel   = $product ? $cf_make_square_order( $product ) : null;
if ( $cf_square_cancel ) {
	$cf_square_cancel_id    = $cf_square_cancel->get_id();
	$cf_square_cancel_total = $cf_square_cancel->get_total();
	$cf_apply_offer->invoke(
		null,
		$cf_square_cancel,
		array(
			'id'         => 'cfsquare-cancel',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Canceled Square upsell',
			'charge'     => '1',
		)
	);
	delete_transient( 'checkflow_square_reconcile_lock' );
	Checkflow_Square_Charging::reconcile();
	$cf_square_cancel_reloaded = wc_get_order( $cf_square_cancel_id );
	cf_test_eq( 'a failed Square payment is recorded as failed', $cf_square_cancel_reloaded->get_meta( '_checkflow_offer_charge' ), 'failed' );
	cf_test_eq( 'the failed Square offer is removed from the order', count( $cf_square_cancel_reloaded->get_items() ), 1 );
	cf_test_eq( 'the failed Square order total is restored', $cf_square_cancel_reloaded->get_total(), $cf_square_cancel_total );
	$cf_square_cancel_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_square_cancel_id ) ) as $cf_note ) {
		$cf_square_cancel_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the Square failed note keeps the reason and rollback wording', false !== strpos( $cf_square_cancel_notes, 'The payment failed.' ) && false !== strpos( $cf_square_cancel_notes, 'removed from the order' ), $cf_square_cancel_notes );
	$cf_square_cancel->delete( true );
} else {
	cf_test_assert( 'the failed Square charge test order is creatable', false );
}

$cf_square_calls    = array();
$cf_square_response = new WP_Error( 'checkflow_square_error', 'Square could not be reached: timeout' );
$cf_square_unknown  = $product ? $cf_make_square_order( $product ) : null;
if ( $cf_square_unknown ) {
	$cf_square_unknown_id    = $cf_square_unknown->get_id();
	$cf_square_unknown_offer = array(
		'id'         => 'cfsquare-timeout',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'Timed out Square upsell',
		'charge'     => '1',
	);
	$cf_square_unknown_result = $cf_apply_offer->invoke( null, $cf_square_unknown, $cf_square_unknown_offer );
	cf_test_assert( 'a timed out Square request holds back the unpaid offer', is_wp_error( $cf_square_unknown_result ) && 'checkflow_offer_charge_pending' === $cf_square_unknown_result->get_error_code(), is_wp_error( $cf_square_unknown_result ) ? $cf_square_unknown_result->get_error_code() : 'no error' );
	cf_test_eq( 'a timed out Square charge is recorded as unknown', $cf_square_unknown->get_meta( '_checkflow_offer_charge' ), 'unknown' );
	cf_test_eq( 'the unknown Square offer is removed from the order', count( $cf_square_unknown->get_items() ), 1 );
	$cf_square_unknown_records = $cf_square_unknown->get_meta( '_checkflow_offer_charges' );
	$cf_square_unknown_key     = isset( $cf_square_unknown_records['cfsquare-timeout']['idempotency'] ) ? $cf_square_unknown_records['cfsquare-timeout']['idempotency'] : '';
	cf_test_assert( 'the unknown Square attempt keeps its idempotency key', '' !== $cf_square_unknown_key, wp_json_encode( $cf_square_unknown_records ) );
	$cf_square_unknown_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_square_unknown_id ) ) as $cf_note ) {
		$cf_square_unknown_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the Square unknown note says the card may have been charged', false !== strpos( $cf_square_unknown_notes, 'may or may not have been charged' ), $cf_square_unknown_notes );

	$cf_square_calls    = array();
	$cf_square_response = array( 'payment' => array( 'id' => 'sq_pay_replayed', 'status' => 'COMPLETED' ) );
	delete_transient( 'checkflow_square_reconcile_lock' );
	Checkflow_Square_Charging::reconcile();
	cf_test_eq( 'the unknown Square charge is replayed once', count( $cf_square_calls ), 1 );
	cf_test_eq( 'the Square replay reuses the stored idempotency key', isset( $cf_square_calls[0]['idempotency'] ) ? $cf_square_calls[0]['idempotency'] : '', $cf_square_unknown_key );
	$cf_square_unknown_reloaded = wc_get_order( $cf_square_unknown_id );
	cf_test_eq( 'the settled unknown Square charge becomes charged', $cf_square_unknown_reloaded->get_meta( '_checkflow_offer_charge' ), 'charged' );
	cf_test_eq( 'the settled unknown Square offer keeps its line item', count( $cf_square_unknown_reloaded->get_items() ), 2 );
	$cf_square_unknown->delete( true );
} else {
	cf_test_assert( 'the unknown Square test order is creatable', false );
}

remove_filter( 'checkflow_square_create_payment', $cf_square_create_filter, 10 );
remove_filter( 'checkflow_square_retrieve_payment', $cf_square_retrieve_filter, 10 );
remove_filter( 'checkflow_square_credentials', $cf_square_credentials, 10 );

// ---------------------------------------------------------------------------
// 27g. Mollie off-session charging shares the flow.
// ---------------------------------------------------------------------------
$cf_mollie_credentials = function () {
	return array(
		'api_key' => 'test_mollie_api_key_1234567890',
		'sandbox' => true,
	);
};
add_filter( 'checkflow_mollie_credentials', $cf_mollie_credentials, 10, 1 );

$cf_make_mollie_order = function ( $product, $method = 'mollie_wc_gateway_creditcard', $customer = 'cst_mollie_1', $mandate = 'mdt_mollie_1', $paid = true ) {
	$order = wc_create_order();
	if ( ! $order || is_wp_error( $order ) ) {
		return null;
	}
	$order->add_product( $product, 1 );
	$order->set_payment_method( $method );
	$order->set_currency( 'USD' );
	if ( $customer ) {
		$order->update_meta_data( '_mollie_customer_id', $customer );
	}
	if ( $mandate ) {
		$order->update_meta_data( '_mollie_mandate_id', $mandate );
	}
	$order->calculate_totals();
	if ( $paid ) {
		$order->set_status( 'processing' );
	}
	$order->save();
	return $order;
};

$cf_mollie_calls    = array();
$cf_mollie_response = null;
$cf_mollie_retrieve = null;
$cf_mollie_create_filter = function ( $result, $params, $idempotency, $order, $offer ) use ( &$cf_mollie_calls, &$cf_mollie_response ) {
	$cf_mollie_calls[] = array(
		'params'      => $params,
		'idempotency' => $idempotency,
		'offer'       => $offer['id'],
	);
	return $cf_mollie_response;
};
$cf_mollie_retrieve_filter = function ( $result, $payment_id ) use ( &$cf_mollie_retrieve ) {
	return $cf_mollie_retrieve;
};
add_filter( 'checkflow_mollie_create_payment', $cf_mollie_create_filter, 10, 5 );
add_filter( 'checkflow_mollie_retrieve_payment', $cf_mollie_retrieve_filter, 10, 2 );

$cf_mollie_calls    = array();
$cf_mollie_response = array(
	'id'     => 'tr_mollie_123',
	'status' => 'paid',
);
$cf_mollie_order = $product ? $cf_make_mollie_order( $product ) : null;
if ( $cf_mollie_order ) {
	$cf_mollie_offer = array(
		'id'         => 'cfmollie-ok',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'Mollie upsell',
		'charge'     => '1',
	);
	$cf_mollie_result = $cf_apply_offer->invoke( null, $cf_mollie_order, $cf_mollie_offer );
	cf_test_assert( 'a charged Mollie offer stays on the order', true === $cf_mollie_result, is_wp_error( $cf_mollie_result ) ? $cf_mollie_result->get_error_message() : '' );
	cf_test_eq( 'the Mollie charge is recorded on the order', $cf_mollie_order->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_mollie_records = $cf_mollie_order->get_meta( '_checkflow_offer_charges' );
	cf_test_eq( 'the Mollie payment is stored with the offer', isset( $cf_mollie_records['cfmollie-ok']['intent'] ) ? $cf_mollie_records['cfmollie-ok']['intent'] : '', 'tr_mollie_123' );
	cf_test_eq( 'the Mollie record names its gateway', isset( $cf_mollie_records['cfmollie-ok']['gateway'] ) ? $cf_mollie_records['cfmollie-ok']['gateway'] : '', 'mollie' );
	cf_test_eq( 'the charged Mollie offer keeps its line item', count( $cf_mollie_order->get_items() ), 2 );
	cf_test_eq( 'one Mollie request is made', count( $cf_mollie_calls ), 1 );
	$cf_mollie_sent = $cf_mollie_calls ? $cf_mollie_calls[0]['params'] : array();
	cf_test_eq( 'the Mollie amount is sent as a decimal string', isset( $cf_mollie_sent['amount']['value'] ) ? $cf_mollie_sent['amount']['value'] : '', '5.00' );
	cf_test_eq( 'the Mollie currency is sent in upper case', isset( $cf_mollie_sent['amount']['currency'] ) ? $cf_mollie_sent['amount']['currency'] : '', 'USD' );
	cf_test_eq( 'the Mollie charge uses the saved customer', isset( $cf_mollie_sent['customerId'] ) ? $cf_mollie_sent['customerId'] : '', 'cst_mollie_1' );
	cf_test_eq( 'the Mollie charge uses the saved mandate', isset( $cf_mollie_sent['mandateId'] ) ? $cf_mollie_sent['mandateId'] : '', 'mdt_mollie_1' );
	cf_test_eq( 'the Mollie charge is a recurring payment', isset( $cf_mollie_sent['sequenceType'] ) ? $cf_mollie_sent['sequenceType'] : '', 'recurring' );
	cf_test_eq( 'the Mollie charge carries the offer id', isset( $cf_mollie_sent['metadata']['checkflow_offer'] ) ? $cf_mollie_sent['metadata']['checkflow_offer'] : '', 'cfmollie-ok' );
	$cf_mollie_key = isset( $cf_mollie_calls[0]['idempotency'] ) ? $cf_mollie_calls[0]['idempotency'] : '';
	cf_test_assert( 'the Mollie request is idempotent per order and offer', '' !== $cf_mollie_key && 0 === strpos( $cf_mollie_key, 'checkflow-upsell-' ) && false !== strpos( $cf_mollie_key, 'cfmollie-ok' ), $cf_mollie_key );
	$cf_mollie_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_mollie_order->get_id() ) ) as $cf_note ) {
		$cf_mollie_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the order note records the Mollie payment', false !== strpos( $cf_mollie_notes, 'Mollie charged' ) && false !== strpos( $cf_mollie_notes, 'tr_mollie_123' ) && false !== strpos( $cf_mollie_notes, 'test mode' ), $cf_mollie_notes );

	$cf_mollie_before_repeat = count( $cf_mollie_calls );
	Checkflow_Mollie_Charging::charge( true, $cf_mollie_order, $cf_mollie_offer );
	cf_test_eq( 'a second Mollie charge request for the same offer is ignored', count( $cf_mollie_calls ), $cf_mollie_before_repeat );
	$cf_mollie_order->delete( true );
} else {
	cf_test_assert( 'the Mollie test order is creatable', false );
}

$cf_mollie_calls    = array();
$cf_mollie_response = new WP_Error( 'checkflow_mollie_declined', 'Your card was declined.' );
$cf_mollie_decline  = $product ? $cf_make_mollie_order( $product ) : null;
if ( $cf_mollie_decline ) {
	$cf_mollie_total  = $cf_mollie_decline->get_total();
	$cf_mollie_offer  = array(
		'id'         => 'cfmollie-decline',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'Declined Mollie upsell',
		'charge'     => '1',
	);
	$cf_mollie_declined = $cf_apply_offer->invoke( null, $cf_mollie_decline, $cf_mollie_offer );
	cf_test_assert( 'a declined Mollie charge returns an error', is_wp_error( $cf_mollie_declined ) && 'checkflow_offer_charge_failed' === $cf_mollie_declined->get_error_code(), is_wp_error( $cf_mollie_declined ) ? $cf_mollie_declined->get_error_code() : 'no error' );
	cf_test_eq( 'the declined Mollie charge is recorded as failed', $cf_mollie_decline->get_meta( '_checkflow_offer_charge' ), 'failed' );
	cf_test_eq( 'the declined Mollie offer is removed from the order', count( $cf_mollie_decline->get_items() ), 1 );
	cf_test_eq( 'the Mollie decline restores the order total', $cf_mollie_decline->get_total(), $cf_mollie_total );
	$cf_mollie_decline_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_mollie_decline->get_id() ) ) as $cf_note ) {
		$cf_mollie_decline_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the Mollie decline note explains the failure and rollback', false !== strpos( $cf_mollie_decline_notes, 'Mollie could not charge' ) && false !== strpos( $cf_mollie_decline_notes, 'Your card was declined.' ) && false !== strpos( $cf_mollie_decline_notes, 'removed from the order' ), $cf_mollie_decline_notes );

	$cf_mollie_calls    = array();
	$cf_mollie_response = array( 'id' => 'tr_mollie_retry', 'status' => 'paid' );
	$cf_mollie_retry    = $cf_apply_offer->invoke( null, $cf_mollie_decline, $cf_mollie_offer );
	cf_test_assert( 'the shopper can accept the same Mollie offer again', true === $cf_mollie_retry, is_wp_error( $cf_mollie_retry ) ? $cf_mollie_retry->get_error_message() : '' );
	cf_test_eq( 'the Mollie retry is charged', $cf_mollie_decline->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_mollie_retry_key = $cf_mollie_calls ? $cf_mollie_calls[0]['idempotency'] : '';
	cf_test_assert( 'a Mollie retry uses a fresh idempotency key', '-2' === substr( $cf_mollie_retry_key, -2 ), $cf_mollie_retry_key );
	$cf_mollie_decline->delete( true );
} else {
	cf_test_assert( 'the Mollie decline test order is creatable', false );
}

$cf_mollie_calls    = array();
$cf_mollie_response = null;
$cf_mollie_nocard   = $product ? $cf_make_mollie_order( $product, 'mollie_wc_gateway_creditcard', '', '' ) : null;
if ( $cf_mollie_nocard ) {
	$cf_mollie_nocard_result = $cf_apply_offer->invoke(
		null,
		$cf_mollie_nocard,
		array(
			'id'         => 'cfmollie-nocard',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'No customer Mollie upsell',
			'charge'     => '1',
		)
	);
	cf_test_assert( 'a Mollie order without a saved customer fails', is_wp_error( $cf_mollie_nocard_result ) && 'checkflow_offer_charge_failed' === $cf_mollie_nocard_result->get_error_code(), is_wp_error( $cf_mollie_nocard_result ) ? $cf_mollie_nocard_result->get_error_code() : 'no error' );
	cf_test_eq( 'the missing Mollie customer is recorded as failed', $cf_mollie_nocard->get_meta( '_checkflow_offer_charge' ), 'failed' );
	cf_test_eq( 'no Mollie request is sent without a customer', count( $cf_mollie_calls ), 0 );
	cf_test_eq( 'the uncharged Mollie offer is removed from the order', count( $cf_mollie_nocard->get_items() ), 1 );
	$cf_mollie_nocard->delete( true );
} else {
	cf_test_assert( 'the missing Mollie customer test order is creatable', false );
}

$cf_mollie_calls    = array();
$cf_mollie_response = array( 'id' => 'tr_mollie_pending', 'status' => 'pending' );
$cf_mollie_retrieve = null;
$cf_mollie_pending  = $product ? $cf_make_mollie_order( $product ) : null;
if ( $cf_mollie_pending ) {
	$cf_mollie_pending_id     = $cf_mollie_pending->get_id();
	$cf_mollie_pending_result = $cf_apply_offer->invoke(
		null,
		$cf_mollie_pending,
		array(
			'id'         => 'cfmollie-pending',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Pending Mollie upsell',
			'charge'     => '1',
		)
	);
	cf_test_assert( 'a pending Mollie charge does not keep an unpaid offer', is_wp_error( $cf_mollie_pending_result ) && 'checkflow_offer_charge_pending' === $cf_mollie_pending_result->get_error_code(), is_wp_error( $cf_mollie_pending_result ) ? $cf_mollie_pending_result->get_error_code() : 'no error' );
	cf_test_eq( 'a pending Mollie charge is recorded as processing', $cf_mollie_pending->get_meta( '_checkflow_offer_charge' ), 'processing' );
	cf_test_eq( 'a pending Mollie charge removes the offer from the order', count( $cf_mollie_pending->get_items() ), 1 );

	$cf_mollie_retrieve = array( 'id' => 'tr_mollie_pending', 'status' => 'paid' );
	delete_transient( 'checkflow_mollie_reconcile_lock' );
	Checkflow_Mollie_Charging::reconcile();
	$cf_mollie_pending_reloaded = wc_get_order( $cf_mollie_pending_id );
	cf_test_eq( 'a paid Mollie payment settles as charged', $cf_mollie_pending_reloaded->get_meta( '_checkflow_offer_charge' ), 'charged' );
	$cf_mollie_pending_records = $cf_mollie_pending_reloaded->get_meta( '_checkflow_offer_charges' );
	cf_test_eq( 'the settled Mollie record stores the payment id', isset( $cf_mollie_pending_records['cfmollie-pending']['charge'] ) ? $cf_mollie_pending_records['cfmollie-pending']['charge'] : '', 'tr_mollie_pending' );
	cf_test_eq( 'the settled Mollie offer keeps its line item', count( $cf_mollie_pending_reloaded->get_items() ), 2 );
	$cf_mollie_pending->delete( true );
} else {
	cf_test_assert( 'the pending Mollie charge test order is creatable', false );
}

$cf_mollie_calls    = array();
$cf_mollie_response = array( 'id' => 'tr_mollie_cancel', 'status' => 'open' );
$cf_mollie_retrieve = array( 'id' => 'tr_mollie_cancel', 'status' => 'canceled', 'message' => 'The payment was canceled.' );
$cf_mollie_cancel   = $product ? $cf_make_mollie_order( $product ) : null;
if ( $cf_mollie_cancel ) {
	$cf_mollie_cancel_id    = $cf_mollie_cancel->get_id();
	$cf_mollie_cancel_total = $cf_mollie_cancel->get_total();
	$cf_apply_offer->invoke(
		null,
		$cf_mollie_cancel,
		array(
			'id'         => 'cfmollie-cancel',
			'product_id' => $product->get_id(),
			'price'      => 5,
			'quantity'   => 1,
			'title'      => 'Canceled Mollie upsell',
			'charge'     => '1',
		)
	);
	delete_transient( 'checkflow_mollie_reconcile_lock' );
	Checkflow_Mollie_Charging::reconcile();
	$cf_mollie_cancel_reloaded = wc_get_order( $cf_mollie_cancel_id );
	cf_test_eq( 'a canceled Mollie payment is recorded as failed', $cf_mollie_cancel_reloaded->get_meta( '_checkflow_offer_charge' ), 'failed' );
	cf_test_eq( 'the canceled Mollie offer is removed from the order', count( $cf_mollie_cancel_reloaded->get_items() ), 1 );
	cf_test_eq( 'the canceled Mollie order total is restored', $cf_mollie_cancel_reloaded->get_total(), $cf_mollie_cancel_total );
	$cf_mollie_cancel_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_mollie_cancel_id ) ) as $cf_note ) {
		$cf_mollie_cancel_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the Mollie canceled note keeps the reason and rollback wording', false !== strpos( $cf_mollie_cancel_notes, 'The payment was canceled.' ) && false !== strpos( $cf_mollie_cancel_notes, 'removed from the order' ), $cf_mollie_cancel_notes );
	$cf_mollie_cancel->delete( true );
} else {
	cf_test_assert( 'the canceled Mollie charge test order is creatable', false );
}

$cf_mollie_calls    = array();
$cf_mollie_response = new WP_Error( 'checkflow_mollie_error', 'Mollie could not be reached: timeout' );
$cf_mollie_unknown  = $product ? $cf_make_mollie_order( $product ) : null;
if ( $cf_mollie_unknown ) {
	$cf_mollie_unknown_id    = $cf_mollie_unknown->get_id();
	$cf_mollie_unknown_offer = array(
		'id'         => 'cfmollie-timeout',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'Timed out Mollie upsell',
		'charge'     => '1',
	);
	$cf_mollie_unknown_result = $cf_apply_offer->invoke( null, $cf_mollie_unknown, $cf_mollie_unknown_offer );
	cf_test_assert( 'a timed out Mollie request holds back the unpaid offer', is_wp_error( $cf_mollie_unknown_result ) && 'checkflow_offer_charge_pending' === $cf_mollie_unknown_result->get_error_code(), is_wp_error( $cf_mollie_unknown_result ) ? $cf_mollie_unknown_result->get_error_code() : 'no error' );
	cf_test_eq( 'a timed out Mollie charge is recorded as unknown', $cf_mollie_unknown->get_meta( '_checkflow_offer_charge' ), 'unknown' );
	cf_test_eq( 'the unknown Mollie offer is removed from the order', count( $cf_mollie_unknown->get_items() ), 1 );
	$cf_mollie_unknown_records = $cf_mollie_unknown->get_meta( '_checkflow_offer_charges' );
	$cf_mollie_unknown_key     = isset( $cf_mollie_unknown_records['cfmollie-timeout']['idempotency'] ) ? $cf_mollie_unknown_records['cfmollie-timeout']['idempotency'] : '';
	cf_test_assert( 'the unknown Mollie attempt keeps its idempotency key', '' !== $cf_mollie_unknown_key, wp_json_encode( $cf_mollie_unknown_records ) );
	$cf_mollie_unknown_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_mollie_unknown_id ) ) as $cf_note ) {
		$cf_mollie_unknown_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the Mollie unknown note says the payment may have been charged', false !== strpos( $cf_mollie_unknown_notes, 'may or may not have been charged' ), $cf_mollie_unknown_notes );

	$cf_mollie_calls    = array();
	$cf_mollie_response = array( 'id' => 'tr_mollie_replayed', 'status' => 'paid' );
	delete_transient( 'checkflow_mollie_reconcile_lock' );
	Checkflow_Mollie_Charging::reconcile();
	cf_test_eq( 'the unknown Mollie charge is replayed once', count( $cf_mollie_calls ), 1 );
	cf_test_eq( 'the Mollie replay reuses the stored idempotency key', isset( $cf_mollie_calls[0]['idempotency'] ) ? $cf_mollie_calls[0]['idempotency'] : '', $cf_mollie_unknown_key );
	$cf_mollie_unknown_reloaded = wc_get_order( $cf_mollie_unknown_id );
	cf_test_eq( 'the settled unknown Mollie charge becomes charged', $cf_mollie_unknown_reloaded->get_meta( '_checkflow_offer_charge' ), 'charged' );
	cf_test_eq( 'the settled unknown Mollie offer keeps its line item', count( $cf_mollie_unknown_reloaded->get_items() ), 2 );
	$cf_mollie_unknown->delete( true );
} else {
	cf_test_assert( 'the unknown Mollie test order is creatable', false );
}

remove_filter( 'checkflow_mollie_create_payment', $cf_mollie_create_filter, 10 );
remove_filter( 'checkflow_mollie_retrieve_payment', $cf_mollie_retrieve_filter, 10 );
remove_filter( 'checkflow_mollie_credentials', $cf_mollie_credentials, 10 );

// ---------------------------------------------------------------------------
// 27f. A gateway with no listener leaves a clear fallback state.
// ---------------------------------------------------------------------------
$cf_fallback_order = $product ? $cf_make_stripe_order( $product, 'authorizenet_cc_authorizenet', '' ) : null;
if ( $cf_fallback_order ) {
	$cf_fallback_offer = array(
		'id'         => 'cffallback-unknown',
		'product_id' => $product->get_id(),
		'price'      => 5,
		'quantity'   => 1,
		'title'      => 'Unsupported gateway upsell',
		'charge'     => '1',
	);
	$cf_fallback_result = $cf_apply_offer->invoke( null, $cf_fallback_order, $cf_fallback_offer );
	cf_test_assert( 'an order with no charge listener cannot keep an unpaid offer', is_wp_error( $cf_fallback_result ) && 'checkflow_offer_charge_failed' === $cf_fallback_result->get_error_code(), is_wp_error( $cf_fallback_result ) ? $cf_fallback_result->get_error_code() : 'no error' );
	cf_test_eq( 'the fallback records the charge as unavailable', $cf_fallback_order->get_meta( '_checkflow_offer_charge' ), 'unavailable' );
	cf_test_eq( 'the fallback removes the offer line item', count( $cf_fallback_order->get_items() ), 1 );
	$cf_fallback_records = $cf_fallback_order->get_meta( '_checkflow_offer_charges' );
	cf_test_eq( 'the fallback record names the payment method', isset( $cf_fallback_records['cffallback-unknown']['gateway'] ) ? $cf_fallback_records['cffallback-unknown']['gateway'] : '', 'authorizenet_cc_authorizenet' );
	$cf_fallback_notes = '';
	foreach ( wc_get_order_notes( array( 'order_id' => $cf_fallback_order->get_id() ) ) as $cf_note ) {
		$cf_fallback_notes .= ' ' . $cf_note->content;
	}
	cf_test_assert( 'the fallback order note names the gateway and says the offer was removed', false !== strpos( $cf_fallback_notes, 'authorizenet_cc_authorizenet' ) && false !== strpos( $cf_fallback_notes, 'no automatic charge listener yet' ) && false !== strpos( $cf_fallback_notes, 'removed from the order' ), $cf_fallback_notes );
	$cf_fallback_order->delete( true );
} else {
	cf_test_assert( 'the fallback test order is creatable', false );
}
cf_test_assert( 'the Square listener is registered in the charge registry', Checkflow_Charging::has_listener( 'square_credit_card' ) );
cf_test_assert( 'the Mollie listener is registered in the charge registry', Checkflow_Charging::has_listener( 'mollie_wc_gateway_creditcard' ) );
cf_test_assert( 'an unknown gateway is not in the charge registry', ! Checkflow_Charging::has_listener( 'authorizenet_cc_authorizenet' ) );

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

// The step page selector lists draft pages, carries the builder URL and offers
// the create-draft-page action.
$cf_editor_page_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Harness builder draft ' . wp_rand( 100, 999 ),
		'post_content' => '[checkflow_step]',
	)
);
if ( $cf_editor_page_id && ! is_wp_error( $cf_editor_page_id ) ) {
	$cf_editor_variant_page_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_title'   => 'Harness variant builder draft ' . wp_rand( 100, 999 ),
			'post_content' => '[checkflow_step]',
		)
	);
	$cf_editor_builder_funnel = Checkflow_Repository::save(
		array(
			'name'     => 'Builder page funnel',
			'slug'     => 'builder-page-' . wp_rand( 1000, 9999 ),
			'status'   => 'draft',
			'settings' => array(),
		)
	);
	Checkflow_Repository::save_steps(
		$cf_editor_builder_funnel,
		array(
			array(
				'key'      => 'landing',
				'type'     => 'landing',
				'title'    => 'Landing page',
				'page_id'  => $cf_editor_page_id,
				'settings' => array(),
				'variants' => array(
					array( 'label' => 'Variant page test', 'weight' => 100, 'settings' => array( 'page_id' => $cf_editor_variant_page_id ) ),
				),
			),
		)
	);
	$cf_builder_html  = $cf_render_editor( $cf_editor_builder_funnel );
	$cf_builder_title = get_the_title( $cf_editor_page_id );
	cf_test_assert(
		'the step page selector lists a draft page and its builder URL',
		false !== strpos( $cf_builder_html, 'data-builder-page-select' )
		&& false !== strpos( $cf_builder_html, $cf_builder_title )
		&& false !== strpos( $cf_builder_html, 'data-builder-url="' )
	);
	cf_test_assert(
		'the step offers Open in builder and Create draft page actions',
		false !== strpos( $cf_builder_html, 'Open in builder' )
		&& false !== strpos( $cf_builder_html, 'Create draft page' )
		&& false !== strpos( $cf_builder_html, 'data-open-builder' )
		&& false !== strpos( $cf_builder_html, 'data-create-page' )
	);
	$cf_variant_selector_at = strpos( $cf_builder_html, 'name="steps[0][variants][0][page_id]"' );
	$cf_variant_selector    = false !== $cf_variant_selector_at ? substr( $cf_builder_html, $cf_variant_selector_at, 20000 ) : '';
	$cf_variant_title       = $cf_editor_variant_page_id && ! is_wp_error( $cf_editor_variant_page_id ) ? get_the_title( $cf_editor_variant_page_id ) : '';
	cf_test_assert(
		'the variant page selector lists drafts, carries the builder URL and offers builder actions',
		'' !== $cf_variant_selector
		&& false !== strpos( $cf_variant_selector, 'data-builder-page-select' )
		&& false !== strpos( $cf_variant_selector, 'data-builder-url="' )
		&& false !== strpos( $cf_variant_selector, 'data-builder-state="draft"' )
		&& '' !== $cf_variant_title && false !== strpos( $cf_variant_selector, $cf_variant_title )
		&& false !== strpos( $cf_variant_selector, 'Open in builder' )
		&& false !== strpos( $cf_variant_selector, 'Create draft page' )
		&& false !== strpos( $cf_variant_selector, 'Publish page' )
		&& false !== strpos( $cf_variant_selector, 'data-open-builder' )
		&& false !== strpos( $cf_variant_selector, 'data-create-page' )
		&& false !== strpos( $cf_variant_selector, 'data-publish-page' )
		&& false !== strpos( $cf_variant_selector, 'checkflow-page-state--draft' )
		&& false !== strpos( $cf_variant_selector, '>Draft<' )
	);
	wp_update_post( array( 'ID' => $cf_editor_variant_page_id, 'post_status' => 'publish' ) );
	$cf_builder_published_html = $cf_render_editor( $cf_editor_builder_funnel );
	$cf_published_selector_at  = strpos( $cf_builder_published_html, 'name="steps[0][variants][0][page_id]"' );
	$cf_published_selector     = false !== $cf_published_selector_at ? substr( $cf_builder_published_html, $cf_published_selector_at, 20000 ) : '';
	cf_test_assert(
		'a published variant page shows Published and hides the Publish action',
		'' !== $cf_published_selector
		&& false !== strpos( $cf_published_selector, 'data-builder-state="published"' )
		&& false !== strpos( $cf_published_selector, 'checkflow-page-state--published' )
		&& false !== strpos( $cf_published_selector, '>Published<' )
		&& 1 === preg_match( '/class="[^"]*checkflow-publish-page[^"]*"[^>]*data-publish-page[^>]*hidden/', $cf_published_selector )
	);
	$cf_builder_method = new ReflectionMethod( 'Checkflow_Admin', 'builder_url' );
	$cf_builder_method->setAccessible( true );
	$cf_builder_filter = function ( $url, $page_id ) use ( $cf_editor_page_id ) {
		return 'https://example.test/builder/' . (int) $page_id;
	};
	add_filter( 'checkflow_page_builder_url', $cf_builder_filter, 10, 2 );
	$cf_builder_expected = 'https://example.test/builder/' . (int) $cf_editor_page_id;
	cf_test_assert( 'the page builder URL filter changes the Open in builder link', $cf_builder_expected === $cf_builder_method->invoke( null, $cf_editor_page_id ) );
	remove_filter( 'checkflow_page_builder_url', $cf_builder_filter, 10 );
	$cf_builder_bad_filter = function () {
		return 'javascript:alert(1)';
	};
	add_filter( 'checkflow_page_builder_url', $cf_builder_bad_filter, 10, 2 );
	cf_test_assert( 'an unsafe page builder URL is discarded', '' === $cf_builder_method->invoke( null, $cf_editor_page_id ) );
	remove_filter( 'checkflow_page_builder_url', $cf_builder_bad_filter, 10 );
	update_post_meta( $cf_editor_page_id, '_checkflow_builder_page', 1 );
	if ( class_exists( '\Elementor\Plugin' ) ) {
		$cf_builder_reloaded = (string) $cf_builder_method->invoke( null, $cf_editor_page_id );
		cf_test_assert( 'a Checkflow-created page keeps its Elementor URL after a reload', false !== strpos( $cf_builder_reloaded, 'action=elementor' ), $cf_builder_reloaded );
	}
	delete_post_meta( $cf_editor_page_id, '_checkflow_builder_page' );
	Checkflow_Repository::delete( $cf_editor_builder_funnel );
	wp_delete_post( $cf_editor_page_id, true );
	if ( $cf_editor_variant_page_id && ! is_wp_error( $cf_editor_variant_page_id ) ) {
		wp_delete_post( $cf_editor_variant_page_id, true );
	}
} else {
	cf_test_assert( 'a draft page could be created for the editor page actions', false, 'wp_insert_post failed' );
}

// Create draft page for a variant can copy a source page design.
$cf_copy_content = '<p>Copied "design" and \\ path</p>[checkflow_step]';
$cf_copy_source  = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Harness copy source page',
			'post_content' => $cf_copy_content,
			'post_excerpt' => 'Copy excerpt',
		)
	)
);
if ( $cf_copy_source && ! is_wp_error( $cf_copy_source ) ) {
	$cf_copy_json = wp_json_encode( array( array( 'widgetType' => 'shortcode', 'settings' => array( 'shortcode' => '[checkflow_step]' ) ) ) );
	update_post_meta( $cf_copy_source, '_elementor_data', wp_slash( $cf_copy_json ) );
	update_post_meta( $cf_copy_source, '_elementor_edit_mode', 'builder' );
	update_post_meta( $cf_copy_source, '_checkflow_copy_test', 'value' );
	$cf_copy_method = new ReflectionMethod( 'Checkflow_Admin', 'insert_step_page' );
	$cf_copy_method->setAccessible( true );
	$cf_copy_id   = $cf_copy_method->invoke( null, 'Copied variant page', $cf_copy_source );
	$cf_copy_post = ! is_wp_error( $cf_copy_id ) && $cf_copy_id ? get_post( $cf_copy_id ) : null;
	cf_test_assert(
		'Create draft page copies the selected page content and builder meta',
		$cf_copy_post && 'draft' === $cf_copy_post->post_status
		&& 'Copied variant page' === $cf_copy_post->post_title
		&& $cf_copy_content === $cf_copy_post->post_content
		&& 'Copy excerpt' === $cf_copy_post->post_excerpt
		&& $cf_copy_json === get_post_meta( $cf_copy_id, '_elementor_data', true )
		&& 'builder' === get_post_meta( $cf_copy_id, '_elementor_edit_mode', true )
		&& 'value' === get_post_meta( $cf_copy_id, '_checkflow_copy_test', true )
		&& 1 === (int) get_post_meta( $cf_copy_id, '_checkflow_builder_page', true )
		&& 'step' === Checkflow_Step::page_render_mode( $cf_copy_id ),
		$cf_copy_post ? 'content=' . $cf_copy_post->post_content : 'no page'
	);
	$cf_blank_id   = $cf_copy_method->invoke( null, 'Blank variant page', 0 );
	$cf_blank_post = ! is_wp_error( $cf_blank_id ) && $cf_blank_id ? get_post( $cf_blank_id ) : null;
	cf_test_assert(
		'Create draft page still creates a blank [checkflow_step] page when no source is chosen',
		$cf_blank_post && 'draft' === $cf_blank_post->post_status && '[checkflow_step]' === $cf_blank_post->post_content
		&& 1 === (int) get_post_meta( $cf_blank_id, '_checkflow_builder_page', true ),
		$cf_blank_post ? 'content=' . $cf_blank_post->post_content : 'no page'
	);
	if ( ! is_wp_error( $cf_copy_id ) && $cf_copy_id ) {
		wp_delete_post( (int) $cf_copy_id, true );
	}
	if ( ! is_wp_error( $cf_blank_id ) && $cf_blank_id ) {
		wp_delete_post( (int) $cf_blank_id, true );
	}
	wp_delete_post( $cf_copy_source, true );
} else {
	cf_test_assert( 'a source page could be created for the draft copy test', false, 'wp_insert_post failed' );
}

// A builder page must have [checkflow_step], or the checkout form on a checkout
// step, or the editor and Health warn that the step cannot render on it.
$cf_render_bad_page      = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness missing step shortcode', 'post_content' => '<p>No step renderer</p>' ) );
$cf_render_checkout_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness checkout form page', 'post_content' => '[woocommerce_checkout]' ) );
$cf_render_block_page    = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness checkout block page', 'post_content' => '<!-- wp:woocommerce/checkout /-->' ) );
$cf_render_elementor_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness Elementor step page', 'post_content' => '<p>Elementor</p>' ) );
if ( $cf_render_bad_page && ! is_wp_error( $cf_render_bad_page ) && $cf_render_checkout_page && $cf_render_block_page && $cf_render_elementor_page ) {
	update_post_meta( $cf_render_elementor_page, '_elementor_data', wp_json_encode( array( array( 'widgetType' => 'shortcode', 'settings' => array( 'shortcode' => '[checkflow_step]' ) ) ) ) );
	cf_test_assert(
		'a page render check finds [checkflow_step], builder meta, and the checkout form',
		'none' === Checkflow_Step::page_render_mode( $cf_render_bad_page )
		&& 'checkout' === Checkflow_Step::page_render_mode( $cf_render_checkout_page )
		&& 'checkout' === Checkflow_Step::page_render_mode( $cf_render_block_page )
		&& 'step' === Checkflow_Step::page_render_mode( $cf_render_elementor_page )
		&& ! Checkflow_Step::page_renders_step( $cf_render_bad_page, 'landing' )
		&& ! Checkflow_Step::page_renders_step( $cf_render_checkout_page, 'landing' )
		&& Checkflow_Step::page_renders_step( $cf_render_checkout_page, 'checkout' )
		&& Checkflow_Step::page_renders_step( $cf_render_elementor_page, 'landing' )
	);
	$cf_render_funnel = Checkflow_Repository::save(
		array(
			'name'     => 'Harness render check funnel',
			'slug'     => 'render-check-' . wp_rand( 1000, 9999 ),
			'status'   => 'draft',
			'settings' => array(),
		)
	);
	Checkflow_Repository::save_steps(
		$cf_render_funnel,
		array(
			array(
				'key'      => 'landing',
				'type'     => 'landing',
				'title'    => 'Landing',
				'settings' => array(),
				'variants' => array(
					array( 'label' => 'Missing shortcode variant', 'weight' => 100, 'settings' => array( 'page_id' => $cf_render_bad_page ) ),
				),
			),
			array(
				'key'      => 'pay',
				'type'     => 'checkout',
				'title'    => 'Checkout',
				'page_id'  => $cf_render_checkout_page,
				'settings' => array(),
				'variants' => array(
					array( 'label' => 'Checkout block variant', 'weight' => 100, 'settings' => array( 'page_id' => $cf_render_block_page ) ),
				),
			),
		)
	);
	$cf_render_html = $cf_render_editor( $cf_render_funnel );
	$cf_bad_at      = strpos( $cf_render_html, 'name="steps[0][variants][0][page_id]"' );
	$cf_bad_chunk   = false !== $cf_bad_at ? substr( $cf_render_html, $cf_bad_at, 20000 ) : '';
	$cf_good_at     = strpos( $cf_render_html, 'name="steps[1][variants][0][page_id]"' );
	$cf_good_chunk  = false !== $cf_good_at ? substr( $cf_render_html, $cf_good_at, 20000 ) : '';
	cf_test_assert(
		'the variant editor warns when the selected page lacks [checkflow_step]',
		'' !== $cf_bad_chunk
		&& false !== strpos( $cf_bad_chunk, 'data-builder-render="none"' )
		&& false !== strpos( $cf_bad_chunk, 'data-page-warning' )
		&& 1 === preg_match( '/class="checkflow-page-warning" data-page-warning>/', $cf_bad_chunk )
		&& false !== strpos( $cf_bad_chunk, 'does not contain [checkflow_step]' ),
		substr( $cf_bad_chunk, 0, 500 )
	);
	cf_test_assert(
		'the variant editor accepts the checkout form on a checkout step',
		'' !== $cf_good_chunk
		&& false !== strpos( $cf_good_chunk, 'data-builder-render="checkout"' )
		&& false === strpos( $cf_good_chunk, 'contains neither [checkflow_step]' )
		&& false === strpos( $cf_good_chunk, 'does not contain [checkflow_step]' ),
		substr( $cf_good_chunk, 0, 500 )
	);
	$cf_health_pages = new ReflectionMethod( 'Checkflow_Health', 'pages' );
	$cf_health_pages->setAccessible( true );
	$cf_pages_result = $cf_health_pages->invoke( null );
	$cf_pages_detail = isset( $cf_pages_result['detail'] ) ? (string) $cf_pages_result['detail'] : '';
	$cf_pages_affected = isset( $cf_pages_result['affected'] ) && is_array( $cf_pages_result['affected'] ) ? $cf_pages_result['affected'] : array();
	$cf_pages_missing = '';
	$cf_pages_checkout_listed = false;
	foreach ( $cf_pages_affected as $cf_pages_row ) {
		$cf_pages_name = isset( $cf_pages_row['name'] ) ? (string) $cf_pages_row['name'] : '';
		$cf_pages_text = isset( $cf_pages_row['detail'] ) ? (string) $cf_pages_row['detail'] : '';
		if ( false !== strpos( $cf_pages_text, 'Harness missing step shortcode' ) ) {
			$cf_pages_missing = $cf_pages_text;
		}
		if ( false !== strpos( $cf_pages_text, 'Harness checkout form page' ) || false !== strpos( $cf_pages_text, 'Harness checkout block page' ) ) {
			$cf_pages_checkout_listed = true;
		}
	}
	cf_test_assert(
		'Health warns about a page that lacks [checkflow_step]',
		'fail' === $cf_pages_result['status']
			&& '' !== $cf_pages_missing
			&& false !== strpos( $cf_pages_missing, '[checkflow_step]' ),
		$cf_pages_detail
	);
	cf_test_assert(
		'Health accepts the checkout form on a checkout step page',
		! $cf_pages_checkout_listed,
		$cf_pages_detail
	);
	// The editor asks for fresh page states when its tab regains focus.
	$cf_state_draft_id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Harness focus refresh draft', 'post_content' => '[checkflow_step]' ) );
	$cf_state_prev_user = get_current_user_id();
	$cf_state_call      = function ( $page_ids, $nonce ) {
		$previous_post   = $_POST;
		$previous_req    = $_REQUEST;
		$previous_method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = array(
			'action'   => 'checkflow_page_states',
			'nonce'    => $nonce,
			'page_ids' => $page_ids,
		);
		$_REQUEST = $_POST;
		add_filter( 'wp_doing_ajax', '__return_true' );
		$throw_handler = function () {
			return function ( $message = '', $title = '', $args = array() ) {
				throw new Cf_Test_Die( is_wp_error( $message ) ? $message->get_error_message() : wp_strip_all_tags( (string) $message ) );
			};
		};
		add_filter( 'wp_die_ajax_handler', $throw_handler );
		add_filter( 'wp_die_handler', $throw_handler );
		ob_start();
		try {
			Checkflow_Admin::page_states();
		} catch ( Cf_Test_Die $die ) {
			$die->getMessage();
		}
		$output = (string) ob_get_clean();
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $throw_handler );
		remove_filter( 'wp_die_handler', $throw_handler );
		$_POST = $previous_post;
		$_REQUEST = $previous_req;
		$_SERVER['REQUEST_METHOD'] = $previous_method;
		status_header( 200 );
		return json_decode( $output, true );
	};
	wp_set_current_user( 1 );
	$cf_state_nonce  = wp_create_nonce( 'checkflow_page_states' );
	$cf_state_result = $cf_state_call( $cf_state_draft_id . ',' . $cf_render_checkout_page . ',' . $cf_render_bad_page . ',' . $cf_state_draft_id, $cf_state_nonce );
	$cf_state_map    = array();
	if ( is_array( $cf_state_result ) && ! empty( $cf_state_result['success'] ) && isset( $cf_state_result['data']['pages'] ) ) {
		foreach ( $cf_state_result['data']['pages'] as $cf_state_row ) {
			$cf_state_map[ (int) $cf_state_row['id'] ] = $cf_state_row;
		}
	}
	cf_test_assert(
		'the page state refresh returns status and render mode for each unique page',
		3 === count( $cf_state_map )
		&& isset( $cf_state_map[ $cf_state_draft_id ] ) && 'draft' === $cf_state_map[ $cf_state_draft_id ]['state'] && 'step' === $cf_state_map[ $cf_state_draft_id ]['render']
		&& isset( $cf_state_map[ $cf_render_checkout_page ] ) && 'published' === $cf_state_map[ $cf_render_checkout_page ]['state'] && 'checkout' === $cf_state_map[ $cf_render_checkout_page ]['render']
		&& isset( $cf_state_map[ $cf_render_bad_page ] ) && 'published' === $cf_state_map[ $cf_render_bad_page ]['state'] && 'none' === $cf_state_map[ $cf_render_bad_page ]['render'],
		wp_json_encode( $cf_state_result )
	);
	$cf_state_bad_nonce = $cf_state_call( (string) $cf_state_draft_id, 'not-a-nonce' );
	cf_test_assert( 'the page state refresh rejects a bad nonce', is_array( $cf_state_bad_nonce ) && empty( $cf_state_bad_nonce['success'] ) && false !== strpos( (string) $cf_state_bad_nonce['data']['message'], 'expired' ), wp_json_encode( $cf_state_bad_nonce ) );
	wp_set_current_user( $cf_state_prev_user );
	if ( 1 !== get_current_user_id() ) {
		wp_set_current_user( 0 );
		$cf_state_denied = $cf_state_call( (string) $cf_state_draft_id, $cf_state_nonce );
		cf_test_assert( 'the page state refresh refuses a user without manage_woocommerce', is_array( $cf_state_denied ) && empty( $cf_state_denied['success'] ) && false !== strpos( (string) $cf_state_denied['data']['message'], 'not allowed' ), wp_json_encode( $cf_state_denied ) );
		wp_set_current_user( $cf_state_prev_user );
	}
	if ( $cf_state_draft_id && ! is_wp_error( $cf_state_draft_id ) ) {
		wp_delete_post( $cf_state_draft_id, true );
	}
	Checkflow_Repository::delete( $cf_render_funnel );
	wp_delete_post( $cf_render_bad_page, true );
	wp_delete_post( $cf_render_checkout_page, true );
	wp_delete_post( $cf_render_block_page, true );
	wp_delete_post( $cf_render_elementor_page, true );
} else {
	cf_test_assert( 'pages could be created for the page render check', false, 'wp_insert_post failed' );
}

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
$cf_layout_editor = $cf_render_editor( $cf_save_policy_id );
cf_test_assert(
	'the funnel editor has a page layout select with the three full-width layouts',
	false !== strpos( $cf_layout_editor, 'name="settings[page_layout]"' )
		&& false !== strpos( $cf_layout_editor, 'Full width without header' )
		&& false !== strpos( $cf_layout_editor, 'Full width without header and footer' ),
	substr( $cf_layout_editor, 0, 600 )
);
$cf_save_funnel(
	$cf_save_policy_id,
	array(
		'settings' => array( 'progress' => '1', 'override_checkout' => '0', 'override_cart' => '0', 'page_layout' => 'full-no-header-footer' ),
		'steps'    => array( 'hello' => array( 'key' => 'hello', 'type' => 'custom', 'title' => 'Hello', 'body' => '', 'variants' => array() ) ),
	)
);
$cf_saved_layout = Checkflow_Repository::get( $cf_save_policy_id );
cf_test_eq( 'a page layout chosen in the editor is saved', $cf_saved_layout ? (string) $cf_saved_layout->setting( 'page_layout', '' ) : 'missing', 'full-no-header-footer' );
$cf_save_funnel(
	$cf_save_policy_id,
	array(
		'settings' => array( 'progress' => '1', 'override_checkout' => '0', 'override_cart' => '0', 'page_layout' => 'bogus' ),
		'steps'    => array( 'hello' => array( 'key' => 'hello', 'type' => 'custom', 'title' => 'Hello', 'body' => '', 'variants' => array() ) ),
	)
);
$cf_saved_layout = Checkflow_Repository::get( $cf_save_policy_id );
cf_test_eq( 'an unknown page layout falls back to the default', $cf_saved_layout ? (string) $cf_saved_layout->setting( 'page_layout', '' ) : 'missing', '' );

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
// 78. Privacy erasure removes the phone sign-in data and reports only real work.
// ---------------------------------------------------------------------------
if ( ! function_exists( 'wp_delete_user' ) ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
}
$cf_erase_phone = '+1555' . wp_rand( 1000000, 9999999 );
$cf_erase_id    = wp_insert_user(
	array(
		'user_login' => 'cf_erase_' . wp_rand( 100000, 999999 ),
		'user_pass'  => wp_generate_password( 24, true, true ),
		'user_email' => 'cf-erase-' . wp_rand( 100000, 999999 ) . '@example.com',
		'role'       => 'customer',
	)
);
if ( ! is_wp_error( $cf_erase_id ) ) {
	update_user_meta( $cf_erase_id, 'checkflow_phone', $cf_erase_phone );
	update_user_meta( $cf_erase_id, 'checkflow_phone_verified', time() );
	set_transient( 'checkflow_otp_' . md5( $cf_erase_phone ), array( 'hash' => 'x', 'attempts' => 0, 'created' => time() ), 600 );
	$cf_erase_email = get_userdata( $cf_erase_id )->user_email;
	$cf_erase_out   = Checkflow_Privacy::erase( $cf_erase_email );
	cf_test_assert( 'privacy erasure removes the stored phone', '' === (string) get_user_meta( $cf_erase_id, 'checkflow_phone', true ) );
	cf_test_assert( 'privacy erasure removes the verification flag', '' === (string) get_user_meta( $cf_erase_id, 'checkflow_phone_verified', true ) );
	cf_test_assert( 'privacy erasure removes the pending one-time code', false === get_transient( 'checkflow_otp_' . md5( $cf_erase_phone ) ) );
	cf_test_assert( 'privacy erasure reports the stored phone', ! empty( $cf_erase_out['items_removed'] ) );
	wp_delete_user( $cf_erase_id );
}

$cf_erase_empty_id = wp_insert_user(
	array(
		'user_login' => 'cf_erase_empty_' . wp_rand( 100000, 999999 ),
		'user_pass'  => wp_generate_password( 24, true, true ),
		'user_email' => 'cf-erase-empty-' . wp_rand( 100000, 999999 ) . '@example.com',
		'role'       => 'customer',
	)
);
if ( ! is_wp_error( $cf_erase_empty_id ) ) {
	$cf_erase_empty_out = Checkflow_Privacy::erase( get_userdata( $cf_erase_empty_id )->user_email );
	cf_test_assert( 'privacy erasure reports nothing removed for an empty account', empty( $cf_erase_empty_out['items_removed'] ) );
	wp_delete_user( $cf_erase_empty_id );
}

// ---------------------------------------------------------------------------
// 79. D5: saved secrets are not printed back, an empty field keeps them and
// the remove checkbox clears them.
// ---------------------------------------------------------------------------
wp_set_current_user( 1 );
$cf_secret_settings_before = get_option( 'checkflow_settings', array() );
$cf_secret_values          = array(
	'sms_api_key' => 'harness-sms-key-' . wp_rand( 100000, 999999 ),
	'sms_secret'  => 'harness-sms-secret-' . wp_rand( 100000, 999999 ),
	'jwt_secret'  => 'harness-jwt-secret-' . wp_rand( 100000, 999999 ),
	'ai_api_key'  => 'harness-ai-key-' . wp_rand( 100000, 999999 ),
);
Checkflow_Settings::update( $cf_secret_values );

ob_start();
Checkflow_Admin::screen_settings();
$cf_settings_html = ob_get_clean();
foreach ( $cf_secret_values as $cf_secret_key => $cf_secret_value ) {
	cf_test_assert( 'settings html does not print the saved ' . $cf_secret_key, false === strpos( $cf_settings_html, $cf_secret_value ), $cf_secret_key );
	cf_test_assert( 'the saved ' . $cf_secret_key . ' field is rendered empty', false !== strpos( $cf_settings_html, 'name="settings[' . $cf_secret_key . ']" value=""' ), $cf_secret_key );
	cf_test_assert( 'the ' . $cf_secret_key . ' has a remove checkbox', false !== strpos( $cf_settings_html, 'name="settings[remove_' . $cf_secret_key . ']"' ), $cf_secret_key );
}
cf_test_assert( 'the remove checkbox has a label', false !== strpos( $cf_settings_html, 'Remove the saved key' ), 'label' );

$cf_save_settings_post = function ( $settings_post ) {
	$cf_previous_post    = $_POST;
	$cf_previous_request = $_REQUEST;
	$_POST               = array(
		'action'   => 'checkflow_save_settings',
		'_wpnonce' => wp_create_nonce( 'checkflow_save_settings' ),
		'settings' => $settings_post,
	);
	$_REQUEST            = $_POST;
	$cf_capture_redirect = function ( $location ) {
		throw new Cf_Test_Die( (string) $location );
	};
	add_filter( 'wp_redirect', $cf_capture_redirect, 10, 1 );
	$cf_location = '';
	try {
		Checkflow_Admin::save_settings();
	} catch ( Cf_Test_Die $cf_die ) {
		$cf_location = $cf_die->getMessage();
	}
	remove_filter( 'wp_redirect', $cf_capture_redirect, 10 );
	$_POST    = $cf_previous_post;
	$_REQUEST = $cf_previous_request;
	return $cf_location;
};

// Empty secret fields keep the stored values.
$cf_secret_save = $cf_save_settings_post(
	array(
		'sms_api_key' => '',
		'sms_secret'  => '',
		'jwt_secret'  => '',
		'ai_api_key'  => '',
	)
);
cf_test_assert( 'a settings save with empty secrets succeeds', false !== strpos( $cf_secret_save, 'checkflow_msg=saved' ), $cf_secret_save );
foreach ( $cf_secret_values as $cf_secret_key => $cf_secret_value ) {
	cf_test_eq( 'an empty ' . $cf_secret_key . ' field keeps the saved value', (string) checkflow_setting( $cf_secret_key, '' ), $cf_secret_value );
}

// A new value replaces only its own secret.
$cf_new_ai_key  = 'harness-ai-new-' . wp_rand( 100000, 999999 );
$cf_secret_save = $cf_save_settings_post(
	array(
		'sms_api_key' => '',
		'sms_secret'  => '',
		'jwt_secret'  => '',
		'ai_api_key'  => $cf_new_ai_key,
	)
);
cf_test_assert( 'a settings save with one new secret succeeds', false !== strpos( $cf_secret_save, 'checkflow_msg=saved' ), $cf_secret_save );
cf_test_eq( 'a new ai key replaces the stored one', (string) checkflow_setting( 'ai_api_key', '' ), $cf_new_ai_key );
cf_test_eq( 'a new ai key keeps the sms key', (string) checkflow_setting( 'sms_api_key', '' ), $cf_secret_values['sms_api_key'] );

// The remove checkbox clears only the ticked secret.
$cf_secret_save = $cf_save_settings_post(
	array(
		'sms_api_key'    => '',
		'sms_secret'     => '',
		'jwt_secret'     => '',
		'ai_api_key'     => '',
		'remove_jwt_secret' => '1',
	)
);
cf_test_assert( 'a settings save with a remove checkbox succeeds', false !== strpos( $cf_secret_save, 'checkflow_msg=saved' ), $cf_secret_save );
cf_test_eq( 'the remove checkbox clears the jwt secret', (string) checkflow_setting( 'jwt_secret', '' ), '' );
cf_test_eq( 'the remove checkbox keeps the other secrets', (string) checkflow_setting( 'sms_secret', '' ), $cf_secret_values['sms_secret'] );

ob_start();
Checkflow_Admin::screen_settings();
$cf_settings_html = ob_get_clean();
cf_test_assert( 'a cleared secret shows no remove checkbox', false === strpos( $cf_settings_html, 'name="settings[remove_jwt_secret]"' ), 'jwt' );
cf_test_assert( 'the remaining saved secrets still show their remove checkbox', false !== strpos( $cf_settings_html, 'name="settings[remove_sms_secret]"' ), 'sms' );

update_option( 'checkflow_settings', is_array( $cf_secret_settings_before ) ? $cf_secret_settings_before : array() );
checkflow_settings( true );
wp_set_current_user( 0 );

// ---------------------------------------------------------------------------
// 80. P1.1 Schema: activation, upgrades from every old version, missing
// table repair and uninstall cleanup.
// ---------------------------------------------------------------------------
$cf_schema_required = Checkflow_Schema::required_tables();
cf_test_eq( 'the schema needs six tables', count( $cf_schema_required ), 6 );
cf_test_eq( 'the schema table helper uses the site prefix', Checkflow_Schema::table( 'events' ), $wpdb->prefix . 'checkflow_events' );
cf_test_eq( 'a healthy install has no missing table', Checkflow_Schema::missing_tables(), array() );

foreach ( array( '1.0', '1.1', '1.2' ) as $cf_old_version ) {
	update_option( 'checkflow_db_version', $cf_old_version );
	Checkflow_Schema::maybe_upgrade();
	cf_test_eq( 'maybe_upgrade from ' . $cf_old_version . ' sets the current schema version', get_option( 'checkflow_db_version' ), CHECKFLOW_DB_VERSION );
	cf_test_eq( 'maybe_upgrade from ' . $cf_old_version . ' leaves no table missing', Checkflow_Schema::missing_tables(), array() );
}

// A missing table is repaired even when the stored version is already current.
$cf_recoveries_table = Checkflow_Schema::table( 'recoveries' );
$cf_recoveries_bak   = $cf_recoveries_table . '_cf_bak';
$wpdb->query( "DROP TABLE IF EXISTS {$cf_recoveries_bak}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$cf_schema_renamed = $wpdb->query( "RENAME TABLE {$cf_recoveries_table} TO {$cf_recoveries_bak}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
cf_test_assert( 'the recoveries table can be moved aside for the repair test', false !== $cf_schema_renamed, (string) $wpdb->last_error );
if ( false !== $cf_schema_renamed ) {
	cf_test_eq( 'missing_tables reports a dropped table at the current version', Checkflow_Schema::missing_tables(), array( 'recoveries' ) );
	Checkflow_Schema::maybe_upgrade();
	cf_test_eq( 'maybe_upgrade recreates a missing table at the current version', Checkflow_Schema::missing_tables(), array() );
	$cf_new_recoveries = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $cf_recoveries_table ) );
	$wpdb->query( "DROP TABLE IF EXISTS {$cf_recoveries_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "RENAME TABLE {$cf_recoveries_bak} TO {$cf_recoveries_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert( 'the original recoveries table is restored after the repair test', $cf_recoveries_table === $cf_new_recoveries && empty( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $cf_recoveries_bak ) ) ), (string) $wpdb->last_error );
}

// Activation is idempotent: it never seeds a second funnel or duplicate cron.
$cf_schema_funnels_before = count( Checkflow_Repository::all() );
Checkflow_Schema::activate();
Checkflow_Schema::activate();
cf_test_eq( 'calling activate twice keeps the current schema version', get_option( 'checkflow_db_version' ), CHECKFLOW_DB_VERSION );
cf_test_eq( 'calling activate twice does not seed a second funnel', count( Checkflow_Repository::all() ), $cf_schema_funnels_before );
cf_test_assert( 'activation schedules daily maintenance', false !== wp_next_scheduled( 'checkflow_daily_maintenance' ) );
cf_test_assert( 'activation schedules recovery scan', false !== wp_next_scheduled( 'checkflow_recovery_scan' ) );
cf_test_assert( 'activation schedules charge reconciliation', false !== wp_next_scheduled( 'checkflow_reconcile_offer_charges' ) );

// Uninstall cleanup is checked from the file so the test never drops real tables.
$cf_uninstall_source = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
cf_test_assert( 'uninstall refuses to drop data without the opt-in', false !== strpos( $cf_uninstall_source, "empty( \$checkflow_settings['delete_data'] )" ) );
foreach ( $cf_schema_required as $cf_schema_table ) {
	cf_test_assert( 'uninstall drops checkflow_' . $cf_schema_table, false !== strpos( $cf_uninstall_source, "'{$cf_schema_table}'" ) );
}
cf_test_assert( 'uninstall deletes the schema version option', false !== strpos( $cf_uninstall_source, "delete_option( 'checkflow_db_version' )" ) );
cf_test_assert( 'uninstall clears the scheduled hooks', false !== strpos( $cf_uninstall_source, "wp_clear_scheduled_hook( 'checkflow_daily_maintenance' )" ) );
wp_set_current_user( 0 );

// ---------------------------------------------------------------------------
// 81. P1.2 Models and Repository: hydrate, save, delete, slug uniqueness,
// settings merge, step key rename keeps keys and variants, overrides.
// ---------------------------------------------------------------------------
$cf_repo_restore = array();
foreach ( Checkflow_Repository::all() as $cf_repo_existing ) {
	$cf_repo_restore[ $cf_repo_existing->id ] = $cf_repo_existing->settings;
}
$cf_repo_slug = 'harness-repo-' . wp_rand( 10000, 99999 );
$cf_repo_id   = Checkflow_Repository::save(
	array(
		'name'     => 'Harness repo ' . wp_rand( 100, 999 ),
		'slug'     => $cf_repo_slug,
		'status'   => 'draft',
		'priority' => 50,
		'settings' => array(
			'known'        => 'a',
			'unknown_key'  => 'keep',
			'nested'       => array( 'mode' => 'x', 'future' => 1 ),
			'list'         => array( 1, 2, 3 ),
		),
	)
);
cf_test_assert( 'a funnel saves and returns an id', $cf_repo_id > 0 );
$cf_repo_funnel = Checkflow_Repository::get( $cf_repo_id );
cf_test_assert( 'a saved funnel hydrates by id', $cf_repo_funnel && (int) $cf_repo_funnel->id === $cf_repo_id && $cf_repo_funnel->status === 'draft' );
cf_test_assert( 'hydrated settings keep unknown keys', $cf_repo_funnel && 'keep' === $cf_repo_funnel->setting( 'unknown_key' ) && 1 === $cf_repo_funnel->setting( 'nested' )['future'] );
cf_test_assert( 'get by slug returns the same funnel', Checkflow_Repository::get_by_slug( $cf_repo_slug ) && (int) Checkflow_Repository::get_by_slug( $cf_repo_slug )->id === $cf_repo_id );

// Slug uniqueness: a second funnel with the same slug gets a suffix; updating
// the same funnel keeps its slug.
$cf_repo_second = Checkflow_Repository::save( array( 'name' => 'Harness repo copy', 'slug' => $cf_repo_slug ) );
$cf_repo_second_funnel = Checkflow_Repository::get( $cf_repo_second );
cf_test_assert( 'a second funnel with the same slug gets a unique slug', $cf_repo_second > 0 && $cf_repo_second_funnel && $cf_repo_second_funnel->slug !== $cf_repo_slug && 0 === strpos( $cf_repo_second_funnel->slug, $cf_repo_slug . '-' ), wp_json_encode( array( 'first' => $cf_repo_slug, 'second_id' => $cf_repo_second, 'second_slug' => $cf_repo_second_funnel ? $cf_repo_second_funnel->slug : null ) ) );
cf_test_eq( 'a save without a status uses active', $cf_repo_second_funnel ? $cf_repo_second_funnel->status : '', 'active' );
$cf_repo_bad_status = Checkflow_Repository::save( array( 'name' => 'Harness bad status', 'slug' => $cf_repo_slug . '-bad', 'status' => 'nonsense' ) );
$cf_repo_bad_funnel = Checkflow_Repository::get( $cf_repo_bad_status );
cf_test_eq( 'an unknown status falls back to active', $cf_repo_bad_funnel ? $cf_repo_bad_funnel->status : '', 'active' );
Checkflow_Repository::delete( $cf_repo_bad_status );
Checkflow_Repository::save( array( 'id' => $cf_repo_id, 'name' => 'Harness repo renamed', 'slug' => $cf_repo_slug, 'status' => 'draft', 'settings' => $cf_repo_funnel->settings ) );
$cf_repo_funnel = Checkflow_Repository::get( $cf_repo_id );
cf_test_assert( 'updating a funnel keeps its own slug', $cf_repo_funnel && $cf_repo_funnel->slug === $cf_repo_slug && $cf_repo_funnel->name === 'Harness repo renamed' );

// update_settings merges nested keys and replaces lists as a whole.
Checkflow_Repository::update_settings( $cf_repo_id, array( 'known' => 'b', 'nested' => array( 'mode' => 'y' ), 'list' => array( 9 ) ) );
$cf_repo_funnel = Checkflow_Repository::get( $cf_repo_id );
cf_test_assert( 'update_settings changes the sent keys', $cf_repo_funnel && 'b' === $cf_repo_funnel->setting( 'known' ) && 'y' === $cf_repo_funnel->setting( 'nested' )['mode'] );
cf_test_assert( 'update_settings keeps unknown top-level keys', $cf_repo_funnel && 'keep' === $cf_repo_funnel->setting( 'unknown_key' ) );
cf_test_assert( 'update_settings keeps unknown nested keys', $cf_repo_funnel && ( $cf_repo_funnel->setting( 'nested' )['future'] ?? null ) === 1 );
cf_test_eq( 'update_settings replaces a list as a whole', $cf_repo_funnel ? $cf_repo_funnel->setting( 'list' ) : null, array( 9 ) );

// Steps: save, merge unknown settings, keep step id and variants on rename.
Checkflow_Repository::save_steps(
	$cf_repo_id,
	array(
		array(
			'key'      => 'alpha',
			'type'     => 'custom',
			'title'    => 'Alpha',
			'settings' => array( 'body' => 'A', 'extra_step' => 'keep', 'nested' => array( 'old' => 1 ) ),
			'variants' => array( array( 'label' => 'Control', 'weight' => 100, 'settings' => array( 'v_extra' => 'v' ) ) ),
		),
		array(
			'key'      => 'beta',
			'type'     => 'custom',
			'title'    => 'Beta',
			'settings' => array( 'body' => 'B', 'beta_extra' => 'keep' ),
			'variants' => array( array( 'label' => 'Control', 'weight' => 100 ) ),
		),
	)
);
$cf_repo_funnel = Checkflow_Repository::get( $cf_repo_id );
$cf_repo_alpha  = $cf_repo_funnel ? $cf_repo_funnel->step( 'alpha' ) : null;
$cf_repo_beta   = $cf_repo_funnel ? $cf_repo_funnel->step( 'beta' ) : null;
cf_test_assert( 'save_steps stores both steps', $cf_repo_alpha && $cf_repo_beta && $cf_repo_alpha->id > 0 && $cf_repo_beta->id > 0 );
cf_test_eq( 'save_steps stores variants', $cf_repo_alpha ? count( $cf_repo_alpha->variants ) : 0, 1 );
$cf_alpha_id   = $cf_repo_alpha ? $cf_repo_alpha->id : 0;
$cf_beta_id    = $cf_repo_beta ? $cf_repo_beta->id : 0;
$cf_variant_id = $cf_repo_alpha && $cf_repo_alpha->variants ? $cf_repo_alpha->variants[0]->id : 0;

Checkflow_Repository::save_steps(
	$cf_repo_id,
	array(
		array( 'id' => $cf_alpha_id, 'key' => 'alpha', 'type' => 'custom', 'title' => 'Alpha', 'settings' => array( 'body' => 'A2' ), 'variants' => array( array( 'id' => $cf_variant_id, 'label' => 'Control', 'weight' => 100, 'settings' => array() ) ) ),
		array( 'id' => $cf_beta_id, 'key' => 'beta', 'type' => 'custom', 'title' => 'Beta', 'settings' => array( 'body' => 'B2' ), 'variants' => array() ),
	)
);
$cf_repo_funnel = Checkflow_Repository::get( $cf_repo_id );
$cf_repo_alpha  = $cf_repo_funnel ? $cf_repo_funnel->step( 'alpha' ) : null;
$cf_repo_beta   = $cf_repo_funnel ? $cf_repo_funnel->step( 'beta' ) : null;
cf_test_assert( 'save_steps keeps unknown step settings', $cf_repo_alpha && 'A2' === $cf_repo_alpha->setting( 'body' ) && 'keep' === $cf_repo_alpha->setting( 'extra_step' ) && 1 === ( $cf_repo_alpha->settings['nested']['old'] ?? null ) );
cf_test_assert( 'save_steps keeps unknown settings on the other step too', $cf_repo_beta && 'keep' === $cf_repo_beta->setting( 'beta_extra' ) );
cf_test_eq( 'save_steps keeps the step id on update', $cf_repo_alpha ? $cf_repo_alpha->id : 0, $cf_alpha_id );

// Renaming a step key keeps the step id, unknown settings and variants.
Checkflow_Repository::save_steps(
	$cf_repo_id,
	array(
		array( 'id' => $cf_alpha_id, 'key' => 'alpha-renamed', 'type' => 'custom', 'title' => 'Alpha', 'settings' => array( 'body' => 'A3' ), 'variants' => array( array( 'id' => $cf_variant_id, 'label' => 'Control', 'weight' => 100, 'settings' => array( 'v_extra' => 'v' ) ) ) ),
	)
);
$cf_repo_funnel = Checkflow_Repository::get( $cf_repo_id );
$cf_repo_alpha  = $cf_repo_funnel ? $cf_repo_funnel->step( 'alpha-renamed' ) : null;
cf_test_assert( 'a renamed step key replaces the old key', $cf_repo_funnel && $cf_repo_alpha && ! $cf_repo_funnel->step( 'alpha' ) && ! $cf_repo_funnel->step( 'beta' ) );
cf_test_eq( 'a renamed step keeps its id', $cf_repo_alpha ? $cf_repo_alpha->id : 0, $cf_alpha_id );
cf_test_assert( 'a renamed step keeps unknown settings', $cf_repo_alpha && 'keep' === $cf_repo_alpha->setting( 'extra_step' ) && 1 === ( $cf_repo_alpha->settings['nested']['old'] ?? null ) );
cf_test_eq( 'a renamed step keeps its variant id', $cf_repo_alpha && $cf_repo_alpha->variants ? $cf_repo_alpha->variants[0]->id : 0, $cf_variant_id );

// Duplicate keys in one save get unique keys instead of failing.
Checkflow_Repository::save_steps(
	$cf_repo_id,
	array(
		array( 'key' => 'dup', 'type' => 'custom', 'title' => 'One', 'settings' => array(), 'variants' => array() ),
		array( 'key' => 'dup', 'type' => 'custom', 'title' => 'Two', 'settings' => array(), 'variants' => array() ),
	)
);
$cf_repo_funnel = Checkflow_Repository::get( $cf_repo_id );
cf_test_eq( 'two steps with the same key both save under unique keys', $cf_repo_funnel ? count( $cf_repo_funnel->steps ) : 0, 2 );

// Delete removes the funnel, its steps and its variants, and clears the cache.
$cf_repo_deleted_step_ids = array();
foreach ( $cf_repo_funnel ? $cf_repo_funnel->steps : array() as $cf_repo_step ) {
	$cf_repo_deleted_step_ids[] = (int) $cf_repo_step->id;
}
Checkflow_Repository::delete( $cf_repo_id );
Checkflow_Repository::delete( $cf_repo_second );
$cf_variants_table = Checkflow_Schema::table( 'variants' );
$cf_left_variants  = $cf_repo_deleted_step_ids ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $cf_variants_table . ' WHERE step_id IN (' . implode( ',', array_map( 'intval', $cf_repo_deleted_step_ids ) ) . ')' ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
cf_test_assert( 'delete removes the funnel from the repository and the cache', ! Checkflow_Repository::get( $cf_repo_id ) && ! Checkflow_Repository::get( $cf_repo_second ) );
cf_test_eq( 'delete removes the variants of the funnel steps', $cf_left_variants, 0 );

// Overrides stay single-owner per type and keep other flags and settings.
$cf_ov_a = Checkflow_Repository::save( array( 'name' => 'Harness override A', 'slug' => 'harness-ov-a-' . wp_rand( 1000, 9999 ), 'status' => 'draft', 'settings' => array( 'override_checkout' => 1, 'override_cart' => 1, 'ov_extra' => 'a' ) ) );
$cf_ov_b = Checkflow_Repository::save( array( 'name' => 'Harness override B', 'slug' => 'harness-ov-b-' . wp_rand( 1000, 9999 ), 'status' => 'draft', 'settings' => array( 'override_checkout' => 1, 'override_cart' => 1, 'ov_extra' => 'b' ) ) );
Checkflow_Repository::flush_cache();
Checkflow_Repository::set_checkout_override( $cf_ov_a );
$cf_ov_b_after = Checkflow_Repository::get( $cf_ov_b );
cf_test_assert( 'checkout override clears the flag on another funnel only for checkout', $cf_ov_b_after && ! $cf_ov_b_after->overrides( 'checkout' ) && $cf_ov_b_after->overrides( 'cart' ) && 'b' === $cf_ov_b_after->setting( 'ov_extra' ) );
Checkflow_Repository::set_cart_override( $cf_ov_b );
$cf_ov_a_after = Checkflow_Repository::get( $cf_ov_a );
$cf_ov_b_after = Checkflow_Repository::get( $cf_ov_b );
cf_test_assert( 'cart override clears the flag on another funnel only for cart', $cf_ov_a_after && $cf_ov_a_after->overrides( 'checkout' ) && ! $cf_ov_a_after->overrides( 'cart' ) && $cf_ov_b_after && $cf_ov_b_after->overrides( 'cart' ) );
Checkflow_Repository::delete( $cf_ov_a );
Checkflow_Repository::delete( $cf_ov_b );

// Restore the override flags and settings of every real funnel.
foreach ( $cf_repo_restore as $cf_restore_id => $cf_restore_settings ) {
	Checkflow_Repository::update_settings( $cf_restore_id, $cf_restore_settings );
}
Checkflow_Repository::flush_cache();
wp_set_current_user( 0 );

// ---------------------------------------------------------------------------
// 82. P1.3 Resolver: entry step, step by key and page, missing step, draft
// visibility, preview mode, cart/checkout overrides, priority tie-break.
// ---------------------------------------------------------------------------
$cf_reset_resolver = function () {
	foreach ( array( 'resolved' => false, 'funnel' => null, 'step' => null, 'resolving' => false, 'native_checkout' => false, 'native_cart' => false, 'template_preview' => false, 'template_preview_url' => '' ) as $cf_prop => $cf_value ) {
		$cf_reflection = new ReflectionProperty( 'Checkflow_Resolver', $cf_prop );
		$cf_reflection->setAccessible( true );
		$cf_reflection->setValue( null, $cf_value );
	}
};
$cf_old_query_vars = isset( $GLOBALS['wp_query'] ) && is_object( $GLOBALS['wp_query'] ) ? $GLOBALS['wp_query']->query_vars : array();
$cf_res_slug = 'harness-res-' . wp_rand( 10000, 99999 );
$cf_res_id   = Checkflow_Repository::save( array( 'name' => 'Harness resolver', 'slug' => $cf_res_slug, 'status' => 'active', 'priority' => 50, 'settings' => array( 'entry_step' => 'second' ) ) );
Checkflow_Repository::save_steps( $cf_res_id, array(
	array( 'key' => 'first', 'type' => 'custom', 'title' => 'First', 'settings' => array(), 'variants' => array() ),
	array( 'key' => 'second', 'type' => 'custom', 'title' => 'Second', 'settings' => array( 'next_step' => 'end-here' ), 'variants' => array() ),
) );

// Entry step from settings, then step by key and a missing step.
$cf_reset_resolver();
set_query_var( 'cf_funnel', $cf_res_slug );
set_query_var( 'cf_step', '' );
Checkflow_Resolver::resolve();
cf_test_assert( 'the resolver picks the configured entry step', Checkflow_Resolver::step() && 'second' === Checkflow_Resolver::step()->key && Checkflow_Resolver::funnel() && (int) Checkflow_Resolver::funnel()->id === $cf_res_id );

$cf_reset_resolver();
set_query_var( 'cf_funnel', $cf_res_slug );
set_query_var( 'cf_step', 'first' );
Checkflow_Resolver::resolve();
cf_test_assert( 'the resolver finds a step by key', Checkflow_Resolver::step() && 'first' === Checkflow_Resolver::step()->key );

$cf_reset_resolver();
set_query_var( 'cf_funnel', $cf_res_slug );
set_query_var( 'cf_step', 'missing-step' );
Checkflow_Resolver::resolve();
cf_test_assert( 'a missing step key leaves the funnel without a step', Checkflow_Resolver::funnel() && (int) Checkflow_Resolver::funnel()->id === $cf_res_id && null === Checkflow_Resolver::step() );
set_query_var( 'cf_funnel', '' );
set_query_var( 'cf_step', '' );

// Step lookup by page, through a singular query.
$cf_res_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness resolver page ' . wp_rand( 100, 999 ) ) );
if ( $cf_res_page && ! is_wp_error( $cf_res_page ) ) {
	Checkflow_Repository::save_steps( $cf_res_id, array(
		array( 'key' => 'onpage', 'type' => 'custom', 'title' => 'On page', 'page_id' => $cf_res_page, 'settings' => array(), 'variants' => array() ),
	) );
	$cf_old_query   = $GLOBALS['wp_query'];
	$GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $cf_res_page ) );
	$cf_reset_resolver();
	Checkflow_Resolver::resolve();
	cf_test_assert( 'the resolver finds a step by page id', Checkflow_Resolver::step() && 'onpage' === Checkflow_Resolver::step()->key && Checkflow_Resolver::funnel() && (int) Checkflow_Resolver::funnel()->id === $cf_res_id, get_queried_object_id() . '' );
	$GLOBALS['wp_query'] = $cf_old_query;

	// A variant page maps to the step, and the step page is its fallback.
	$cf_var_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness variant resolver page ' . wp_rand( 100, 999 ) ) );
	if ( $cf_var_page && ! is_wp_error( $cf_var_page ) ) {
		Checkflow_Repository::save_steps( $cf_res_id, array(
			array(
				'key'      => 'onpage',
				'type'     => 'custom',
				'title'    => 'On page',
				'page_id'  => $cf_res_page,
				'settings' => array(),
				'variants' => array(
					array( 'label' => 'Step page (control)', 'weight' => 50, 'settings' => array() ),
					array( 'label' => 'Variant page', 'weight' => 50, 'settings' => array( 'page_id' => $cf_var_page ) ),
				),
			),
		) );
		$cf_var_step = Checkflow_Repository::step_for_page( $cf_var_page );
		cf_test_assert( 'a variant page resolves to its step', $cf_var_step && 'onpage' === $cf_var_step->key && (int) $cf_var_step->id > 0 );
		$GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $cf_var_page ) );
		$cf_reset_resolver();
		Checkflow_Resolver::resolve();
		cf_test_assert( 'a singular variant page resolves its step', Checkflow_Resolver::step() && 'onpage' === Checkflow_Resolver::step()->key && Checkflow_Resolver::funnel() && (int) Checkflow_Resolver::funnel()->id === $cf_res_id );
		$GLOBALS['wp_query'] = $cf_old_query;
		$cf_var_model = null;
		$cf_var_other = null;
		if ( $cf_var_step ) {
			foreach ( $cf_var_step->variants() as $cf_res_candidate ) {
				if ( 'Variant page' === $cf_res_candidate->label ) {
					$cf_var_model = $cf_res_candidate;
				} elseif ( 'Step page (control)' === $cf_res_candidate->label ) {
					$cf_var_other = $cf_res_candidate;
				}
			}
		}
		cf_test_assert(
			'a variant page is its variant design and the step page is the fallback',
			$cf_var_step && $cf_var_model && $cf_var_other
			&& (int) $cf_var_page === $cf_var_step->page_id_for( $cf_var_model )
			&& (int) $cf_res_page === $cf_var_step->page_id_for( $cf_var_other )
			&& (int) $cf_res_page === $cf_var_step->page_id_for( null )
		);
		wp_delete_post( $cf_var_page, true );
		cf_test_assert(
			'a deleted variant page falls back to the step page and stops mapping',
			$cf_var_step && $cf_var_model && (int) $cf_res_page === $cf_var_step->page_id_for( $cf_var_model )
			&& null === Checkflow_Repository::step_for_page( $cf_var_page )
		);
	} else {
		cf_test_assert( 'a variant test page could be created for the resolver lookup', false, 'wp_insert_post failed' );
	}
	wp_delete_post( $cf_res_page, true );
} else {
	cf_test_assert( 'a test page could be created for the resolver page lookup', false, 'wp_insert_post failed' );
}

// A draft funnel is hidden from visitors and visible to a previewing manager.
$cf_draft_slug = 'harness-draft-' . wp_rand( 10000, 99999 );
$cf_draft_id   = Checkflow_Repository::save( array( 'name' => 'Harness draft', 'slug' => $cf_draft_slug, 'status' => 'draft', 'priority' => 50, 'settings' => array() ) );
Checkflow_Repository::save_steps( $cf_draft_id, array( array( 'key' => 'start', 'type' => 'custom', 'title' => 'Start', 'settings' => array(), 'variants' => array() ) ) );
wp_set_current_user( 0 );
unset( $_GET['cf_preview'], $_COOKIE['checkflow_funnel'], $_COOKIE['checkflow_step'], $_COOKIE['checkflow_preview'] );
$cf_reset_resolver();
set_query_var( 'cf_funnel', $cf_draft_slug );
set_query_var( 'cf_step', '' );
Checkflow_Resolver::resolve();
cf_test_assert( 'a draft funnel does not resolve for a visitor', null === Checkflow_Resolver::funnel() && null === Checkflow_Resolver::step() );

wp_set_current_user( 1 );
$_GET['cf_preview'] = '1';
$cf_reset_resolver();
set_query_var( 'cf_funnel', $cf_draft_slug );
Checkflow_Resolver::resolve();
cf_test_assert( 'a bare cf_preview=1 does not let a manager preview a draft funnel', null === Checkflow_Resolver::funnel() && null === Checkflow_Resolver::step() );
$_GET['cf_preview'] = wp_create_nonce( 'checkflow_preview' );
$cf_reset_resolver();
Checkflow_Resolver::resolve();
cf_test_assert( 'a draft funnel resolves for a previewing manager with a signed link', Checkflow_Resolver::funnel() && (int) Checkflow_Resolver::funnel()->id === $cf_draft_id && Checkflow_Resolver::step() && 'start' === Checkflow_Resolver::step()->key );
unset( $_GET['cf_preview'] );
set_query_var( 'cf_funnel', '' );
set_query_var( 'cf_step', '' );
Checkflow_Repository::delete( $cf_draft_id );

// Step page lookup wins over a variant page, and an unassigned page takes
// only the two direct queries without loading every active funnel.
$cf_lookup_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness lookup page ' . wp_rand( 100, 999 ) ) );
if ( $cf_lookup_page && ! is_wp_error( $cf_lookup_page ) ) {
	$cf_lookup_a = Checkflow_Repository::save( array( 'name' => 'Harness lookup step page', 'slug' => 'harness-lookup-a-' . wp_rand( 1000, 9999 ), 'status' => 'active', 'priority' => 20, 'settings' => array() ) );
	$cf_lookup_b = Checkflow_Repository::save( array( 'name' => 'Harness lookup variant page', 'slug' => 'harness-lookup-b-' . wp_rand( 1000, 9999 ), 'status' => 'active', 'priority' => 5, 'settings' => array() ) );
	Checkflow_Repository::save_steps( $cf_lookup_a, array( array( 'key' => 'step-page', 'type' => 'custom', 'title' => 'Step page', 'page_id' => $cf_lookup_page, 'settings' => array(), 'variants' => array() ) ) );
	Checkflow_Repository::save_steps(
		$cf_lookup_b,
		array(
			array(
				'key'      => 'variant-page',
				'type'     => 'custom',
				'title'    => 'Variant page',
				'page_id'  => 0,
				'settings' => array(),
				'variants' => array(
					array( 'label' => 'Control', 'weight' => 50, 'settings' => array() ),
					array( 'label' => 'Page', 'weight' => 50, 'settings' => array( 'page_id' => $cf_lookup_page ) ),
				),
			),
		)
	);
	$cf_lookup_found = Checkflow_Repository::step_for_page( $cf_lookup_page );
	cf_test_assert( 'a step page wins over a variant page even from a lower-priority funnel', $cf_lookup_found && 'step-page' === $cf_lookup_found->key && (int) $cf_lookup_found->funnel_id === (int) $cf_lookup_a );
	global $wpdb;
	$cf_lookup_before = (int) $wpdb->num_queries;
	$cf_lookup_none   = Checkflow_Repository::step_for_page( 999999999 );
	$cf_lookup_queries = (int) $wpdb->num_queries - $cf_lookup_before;
	cf_test_assert( 'an unassigned page lookup runs only the two direct queries', null === $cf_lookup_none && $cf_lookup_queries <= 2, 'queries=' . $cf_lookup_queries );
	Checkflow_Repository::delete( $cf_lookup_a );
	Checkflow_Repository::delete( $cf_lookup_b );
	wp_delete_post( $cf_lookup_page, true );
} else {
	cf_test_assert( 'a page could be created for the lookup precedence test', false, 'wp_insert_post failed' );
}

// Draft pages are not live designs: a draft variant falls back to the step
// page, and a draft step page falls back to Checkflow rendering until the
// page is published.
$cf_draft_step_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness draft fallback step ' . wp_rand( 100, 999 ) ) );
$cf_draft_variant_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Harness draft fallback variant ' . wp_rand( 100, 999 ) ) );
if ( $cf_draft_step_page && ! is_wp_error( $cf_draft_step_page ) && $cf_draft_variant_page && ! is_wp_error( $cf_draft_variant_page ) ) {
	$cf_draft_funnel = Checkflow_Repository::save(
		array(
			'name'     => 'Harness draft fallback',
			'slug'     => 'harness-draft-fallback-' . wp_rand( 1000, 9999 ),
			'status'   => 'active',
			'priority' => 20,
			'settings' => array(),
		)
	);
	Checkflow_Repository::save_steps(
		$cf_draft_funnel,
		array(
			array(
				'key'      => 'drafting',
				'type'     => 'custom',
				'title'    => 'Drafting',
				'page_id'  => $cf_draft_step_page,
				'settings' => array(),
				'variants' => array(
					array( 'label' => 'Control', 'weight' => 50, 'settings' => array() ),
					array( 'label' => 'Draft page', 'weight' => 50, 'settings' => array( 'page_id' => $cf_draft_variant_page ) ),
				),
			),
		)
	);
	$cf_draft_load = function () use ( $cf_draft_funnel ) {
		Checkflow_Repository::flush_cache();
		$step = Checkflow_Repository::get( $cf_draft_funnel )->step( 'drafting' );
		$variant = null;
		foreach ( $step->variants as $candidate ) {
			if ( 'Draft page' === $candidate->label ) {
				$variant = $candidate;
			}
		}
		return array( $step, $variant );
	};
	list( $cf_draft_step, $cf_draft_variant ) = $cf_draft_load();
	cf_test_assert(
		'a draft variant page falls back to the published step page',
		$cf_draft_variant && (int) $cf_draft_step_page === $cf_draft_step->page_id_for( $cf_draft_variant )
		&& ! $cf_draft_step->variant_uses_page( $cf_draft_variant_page )
		&& ! $cf_draft_step->is_virtual()
		&& null === Checkflow_Repository::step_for_page( $cf_draft_variant_page )
	);
	wp_update_post( array( 'ID' => $cf_draft_variant_page, 'post_status' => 'publish' ) );
	list( $cf_draft_step, $cf_draft_variant ) = $cf_draft_load();
	cf_test_assert(
		'a published variant page becomes the variant design',
		$cf_draft_variant && (int) $cf_draft_variant_page === $cf_draft_step->page_id_for( $cf_draft_variant )
		&& $cf_draft_step->variant_uses_page( $cf_draft_variant_page )
	);
	wp_update_post( array( 'ID' => $cf_draft_variant_page, 'post_status' => 'draft' ) );
	wp_update_post( array( 'ID' => $cf_draft_step_page, 'post_status' => 'draft' ) );
	list( $cf_draft_step, $cf_draft_variant ) = $cf_draft_load();
	cf_test_assert(
		'a draft step page falls back to Checkflow rendering until it is published',
		$cf_draft_step->is_virtual() && 0 === $cf_draft_step->page_id_for( null )
		&& 0 === $cf_draft_step->page_id_for( $cf_draft_variant )
		&& ! $cf_draft_step->uses_page( $cf_draft_step_page )
		&& ! $cf_draft_step->uses_page( $cf_draft_variant_page )
	);
	wp_update_post( array( 'ID' => $cf_draft_step_page, 'post_status' => 'publish' ) );
	list( $cf_draft_step, $cf_draft_variant ) = $cf_draft_load();
	cf_test_assert(
		'a published step page is used again while a draft variant falls back to it',
		! $cf_draft_step->is_virtual() && (int) $cf_draft_step_page === $cf_draft_step->page_id_for( $cf_draft_variant )
		&& $cf_draft_step->uses_page( $cf_draft_step_page )
	);
	$cf_draft_old_query   = $GLOBALS['wp_query'];
	$GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $cf_draft_variant_page, 'preview' => true ) );
	list( $cf_draft_step, $cf_draft_variant ) = $cf_draft_load();
	$cf_draft_preview_variant = $cf_draft_step ? Checkflow_Variants::for_step( $cf_draft_step ) : null;
	cf_test_assert(
		'a draft variant page preview maps to its step and shows its own variant without becoming the live design',
		$cf_draft_step && $cf_draft_variant && $cf_draft_preview_variant
		&& 'Draft page' === $cf_draft_preview_variant->label
		&& (int) $cf_draft_step_page === $cf_draft_step->page_id_for( $cf_draft_variant )
		&& Checkflow_Repository::step_for_page( $cf_draft_variant_page )
		&& $cf_draft_step->variant_uses_page( $cf_draft_variant_page )
		&& $cf_draft_step->uses_page( $cf_draft_variant_page )
	);
	$cf_draft_control = null;
	foreach ( $cf_draft_step->variants as $cf_draft_candidate ) {
		if ( 'Control' === $cf_draft_candidate->label ) {
			$cf_draft_control = $cf_draft_candidate;
		}
	}
	$cf_draft_preview_url = Checkflow_Variants::preview_url( $cf_draft_step, $cf_draft_variant );
	cf_test_assert(
		'a draft variant page preview link opens the WordPress preview of that page',
		$cf_draft_preview_url && false !== strpos( $cf_draft_preview_url, 'preview=true' )
		&& false !== strpos( $cf_draft_preview_url, 'cf_preview=' ) && false === strpos( $cf_draft_preview_url, 'cf_preview=1' )
		&& false !== strpos( $cf_draft_preview_url, 'preview_nonce=' )
		&& false !== strpos( $cf_draft_preview_url, 'cf_variant=' . $cf_draft_variant->id )
		&& false !== strpos( $cf_draft_preview_url, (string) $cf_draft_variant_page )
		&& false === strpos( $cf_draft_preview_url, '/checkflow/' ),
		$cf_draft_preview_url
	);
	$_GET['cf_preview'] = wp_create_nonce( 'checkflow_preview' );
	$_GET['cf_variant'] = (string) $cf_draft_variant->id;
	cf_test_assert( 'a draft variant page preview shows no fallback note', '' === Checkflow_Variants::preview_fallback_note( $cf_draft_step ) );
	$GLOBALS['wp_query'] = $cf_draft_old_query;
	$_GET['cf_variant'] = $cf_draft_control ? (string) $cf_draft_control->id : '';
	$cf_draft_note = $cf_draft_control ? Checkflow_Variants::preview_fallback_note( $cf_draft_step ) : '';
	cf_test_assert( 'a preview with no variant page notes the step page fallback', false !== strpos( $cf_draft_note, 'step page' ) && false !== strpos( $cf_draft_note, 'no builder page' ), $cf_draft_note );
	wp_update_post( array( 'ID' => $cf_draft_step_page, 'post_status' => 'draft' ) );
	list( $cf_draft_step, $cf_draft_variant ) = $cf_draft_load();
	$cf_draft_virtual_note = $cf_draft_control ? Checkflow_Variants::preview_fallback_note( $cf_draft_step ) : '';
	cf_test_assert( 'a preview with no step page notes the Checkflow layout fallback', false !== strpos( $cf_draft_virtual_note, 'Checkflow layout' ), $cf_draft_virtual_note );
	unset( $_GET['cf_preview'], $_GET['cf_variant'] );
	Checkflow_Repository::delete( $cf_draft_funnel );
	wp_delete_post( $cf_draft_step_page, true );
	wp_delete_post( $cf_draft_variant_page, true );
} else {
	cf_test_assert( 'pages could be created for the draft fallback test', false, 'wp_insert_post failed' );
}

// Preview responses never accept a bare preview flag, and caches and search
// engines are told to leave them alone.
wp_set_current_user( 1 );
$cf_pv_saved_get    = $_GET;
$cf_pv_saved_cookie = $_COOKIE;
unset( $_GET['cf_variant'], $cf_pv_saved_cookie['checkflow_preview'] );
$_GET    = array( 'cf_preview' => '1' );
$_COOKIE = $cf_pv_saved_cookie;
cf_test_assert( 'a bare preview flag does not turn preview on', ! checkflow_is_previewing() );
$cf_pv_args = checkflow_preview_args();
cf_test_assert( 'preview arguments carry a nonce for the current manager', isset( $cf_pv_args['cf_preview'] ) && wp_verify_nonce( $cf_pv_args['cf_preview'], 'checkflow_preview' ) );
$_GET = array( 'cf_preview' => $cf_pv_args['cf_preview'], 'cf_funnel' => 'x', 'cf_step' => 'y' );
cf_test_assert( 'a signed preview link turns preview on for a manager', checkflow_is_previewing() && checkflow_is_preview_request() && checkflow_is_preview_response() );
$cf_pv_robots = apply_filters( 'wp_robots', array( 'max-image-preview' => 'large' ) );
cf_test_assert( 'preview responses tell search engines not to index them', ! empty( $cf_pv_robots['noindex'] ) && ! empty( $cf_pv_robots['nofollow'] ) && ! empty( $cf_pv_robots['noarchive'] ) && ! isset( $cf_pv_robots['max-image-preview'] ) );
$_GET = array( 'cf_preview' => '0' );
cf_test_assert( 'turning preview off is not a preview response', ! checkflow_is_previewing() && ! checkflow_is_preview_response() );
$_GET = array( 'cf_preview' => '1' );
cf_test_assert( 'a preview URL is never a cacheable response', checkflow_is_preview_response() );
$_GET = array();
$cf_pv_robots_plain = apply_filters( 'wp_robots', array( 'max-image-preview' => 'large' ) );
cf_test_assert( 'a normal response keeps its robots directives', ! isset( $cf_pv_robots_plain['noindex'] ) && isset( $cf_pv_robots_plain['max-image-preview'] ) );
wp_set_current_user( 0 );
$_GET = array( 'cf_preview' => $cf_pv_args['cf_preview'] );
cf_test_assert( 'a signed preview link does not turn preview on for a visitor', ! checkflow_is_previewing() && checkflow_is_preview_response() );
$_GET    = $cf_pv_saved_get;
$_COOKIE = $cf_pv_saved_cookie;
wp_set_current_user( 1 );

// Native cart and checkout override lookup.
$cf_ov_slug  = 'harness-res-ov-' . wp_rand( 10000, 99999 );
$cf_ov_id    = Checkflow_Repository::save( array( 'name' => 'Harness resolver override', 'slug' => $cf_ov_slug, 'status' => 'active', 'priority' => 1, 'settings' => array( 'override_checkout' => 1, 'override_cart' => 1 ) ) );
Checkflow_Repository::save_steps( $cf_ov_id, array(
	array( 'key' => 'cart', 'type' => 'cart', 'title' => 'Cart', 'settings' => array(), 'variants' => array() ),
	array( 'key' => 'checkout', 'type' => 'checkout', 'title' => 'Checkout', 'settings' => array(), 'variants' => array() ),
) );
$cf_ov_checkout_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness override checkout ' . wp_rand( 100, 999 ) ) );
$cf_ov_cart_page     = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness override cart ' . wp_rand( 100, 999 ) ) );
if ( $cf_ov_checkout_page && ! is_wp_error( $cf_ov_checkout_page ) && $cf_ov_cart_page && ! is_wp_error( $cf_ov_cart_page ) ) {
	$cf_old_checkout_page = get_option( 'woocommerce_checkout_page_id' );
	$cf_old_cart_page     = get_option( 'woocommerce_cart_page_id' );
	update_option( 'woocommerce_checkout_page_id', $cf_ov_checkout_page );
	update_option( 'woocommerce_cart_page_id', $cf_ov_cart_page );
	$cf_old_query = $GLOBALS['wp_query'];

	$GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $cf_ov_checkout_page ) );
	$cf_reset_resolver();
	Checkflow_Resolver::resolve();
	cf_test_assert( 'the checkout override resolves its checkout step on the native page', Checkflow_Resolver::is_native_override() && Checkflow_Resolver::step() && 'checkout' === Checkflow_Resolver::step()->type && Checkflow_Resolver::funnel() && (int) Checkflow_Resolver::funnel()->id === $cf_ov_id );

	$GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $cf_ov_cart_page ) );
	$cf_reset_resolver();
	Checkflow_Resolver::resolve();
	cf_test_assert( 'the cart override resolves its cart step on the native page', Checkflow_Resolver::is_native_override() && Checkflow_Resolver::step() && 'cart' === Checkflow_Resolver::step()->type && Checkflow_Resolver::funnel() && (int) Checkflow_Resolver::funnel()->id === $cf_ov_id );

	$GLOBALS['wp_query'] = $cf_old_query;
	update_option( 'woocommerce_checkout_page_id', $cf_old_checkout_page );
	update_option( 'woocommerce_cart_page_id', $cf_old_cart_page );
} else {
	cf_test_assert( 'test pages could be created for the override lookup', false, 'wp_insert_post failed' );
}
if ( $cf_ov_checkout_page && ! is_wp_error( $cf_ov_checkout_page ) ) {
	wp_delete_post( $cf_ov_checkout_page, true );
}
if ( $cf_ov_cart_page && ! is_wp_error( $cf_ov_cart_page ) ) {
	wp_delete_post( $cf_ov_cart_page, true );
}

// Priority tie-break: lower priority number wins, then lower id. Other
// funnels that replace checkout are paused for this test and restored after.
$cf_pri_restore = array();
foreach ( Checkflow_Repository::all() as $cf_pri_existing ) {
	$cf_pri_restore[ $cf_pri_existing->id ] = $cf_pri_existing;
	$cf_pri_settings = $cf_pri_existing->settings;
	$cf_pri_settings['override_checkout'] = 0;
	Checkflow_Repository::save( array( 'id' => $cf_pri_existing->id, 'name' => $cf_pri_existing->name, 'slug' => $cf_pri_existing->slug, 'status' => $cf_pri_existing->status, 'priority' => $cf_pri_existing->priority, 'settings' => $cf_pri_settings ) );
}
$cf_pri_a_slug = 'harness-res-pri-a-' . wp_rand( 10000, 99999 );
$cf_pri_b_slug = 'harness-res-pri-b-' . wp_rand( 10000, 99999 );
$cf_pri_a = Checkflow_Repository::save( array( 'name' => 'Harness priority A', 'slug' => $cf_pri_a_slug, 'status' => 'active', 'priority' => 2, 'settings' => array( 'override_checkout' => 1 ) ) );
$cf_pri_b = Checkflow_Repository::save( array( 'name' => 'Harness priority B', 'slug' => $cf_pri_b_slug, 'status' => 'active', 'priority' => 2, 'settings' => array( 'override_checkout' => 1 ) ) );
foreach ( array( $cf_pri_a, $cf_pri_b ) as $cf_pri_id ) {
	Checkflow_Repository::save_steps( $cf_pri_id, array( array( 'key' => 'checkout', 'type' => 'checkout', 'title' => 'Checkout', 'settings' => array(), 'variants' => array() ) ) );
}
Checkflow_Repository::flush_cache();
$cf_pri_winner = Checkflow_Repository::override_funnel();
cf_test_assert( 'equal priority picks the lowest funnel id', $cf_pri_winner && (int) $cf_pri_winner->id === min( $cf_pri_a, $cf_pri_b ) );
$cf_pri_b_funnel = Checkflow_Repository::get( $cf_pri_b );
Checkflow_Repository::save( array( 'id' => $cf_pri_b, 'name' => $cf_pri_b_funnel->name, 'slug' => $cf_pri_b_funnel->slug, 'status' => 'active', 'priority' => 1, 'settings' => $cf_pri_b_funnel->settings ) );
$cf_pri_winner = Checkflow_Repository::override_funnel();
cf_test_assert( 'a lower priority number wins over an earlier funnel', $cf_pri_winner && (int) $cf_pri_winner->id === $cf_pri_b );

Checkflow_Repository::delete( $cf_pri_a );
Checkflow_Repository::delete( $cf_pri_b );
Checkflow_Repository::delete( $cf_ov_id );
Checkflow_Repository::delete( $cf_res_id );
foreach ( $cf_pri_restore as $cf_pri_id => $cf_pri_existing ) {
	Checkflow_Repository::save( array( 'id' => $cf_pri_id, 'name' => $cf_pri_existing->name, 'slug' => $cf_pri_existing->slug, 'status' => $cf_pri_existing->status, 'priority' => $cf_pri_existing->priority, 'settings' => $cf_pri_existing->settings ) );
}
Checkflow_Repository::flush_cache();
if ( isset( $GLOBALS['wp_query'] ) && is_object( $GLOBALS['wp_query'] ) ) {
	$GLOBALS['wp_query']->query_vars = $cf_old_query_vars;
}
$cf_reset_resolver();
wp_set_current_user( 0 );

// ---------------------------------------------------------------------------
// 83. D6–D9 close-out: recovery rows erased by captured phone, order meta
// kept on uninstall, unused manage_checkflow capability removed, settings
// save keeps an unknown key.
// ---------------------------------------------------------------------------
$cf_d6_table = Checkflow_Schema::table( 'recoveries' );
$cf_d6_email = 'cf-d6-' . wp_rand( 100000, 999999 ) . '@example.com';
$cf_d6_id    = wp_insert_user(
	array(
		'user_login' => 'cf_d6_' . wp_rand( 100000, 999999 ),
		'user_pass'  => wp_generate_password( 24, true, true ),
		'user_email' => $cf_d6_email,
		'role'       => 'customer',
	)
);
if ( ! is_wp_error( $cf_d6_id ) ) {
	$cf_d6_phone  = '+1555' . wp_rand( 1000000, 9999999 );
	$cf_d6_other  = '+1555' . wp_rand( 1000000, 9999999 );
	update_user_meta( $cf_d6_id, 'checkflow_phone', $cf_d6_phone );
	$cf_d6_insert = function ( $email, $phone ) use ( $wpdb, $cf_d6_table ) {
		$wpdb->insert(
			$cf_d6_table,
			array(
				'session_id' => 'cf-d6-' . wp_rand( 100000, 9999999 ),
				'email'      => $email,
				'phone'      => $phone,
				'name'       => 'Harness D6',
				'cart'       => '[]',
				'total'      => 12,
				'status'     => 'open',
				'updated_at' => current_time( 'mysql' ),
				'token'      => wp_generate_password( 24, false ),
			)
		);
		return (int) $wpdb->insert_id;
	};
	$cf_d6_phone_only = $cf_d6_insert( '', $cf_d6_phone );
	$cf_d6_other_row  = $cf_d6_insert( '', $cf_d6_other );

	$cf_d6_export = Checkflow_Privacy::export( $cf_d6_email );
	$cf_d6_ids    = array();
	$cf_d6_fields = array();
	foreach ( $cf_d6_export['data'] as $cf_d6_item ) {
		if ( 0 === strpos( $cf_d6_item['item_id'], 'checkflow-recovery-' ) ) {
			$cf_d6_ids[] = (int) substr( $cf_d6_item['item_id'], strlen( 'checkflow-recovery-' ) );
			if ( (int) substr( $cf_d6_item['item_id'], strlen( 'checkflow-recovery-' ) ) === $cf_d6_phone_only ) {
				foreach ( $cf_d6_item['data'] as $cf_d6_field ) {
					$cf_d6_fields[ $cf_d6_field['name'] ] = $cf_d6_field['value'];
				}
			}
		}
	}
	cf_test_assert( 'export includes a recovery row found by the account phone', in_array( $cf_d6_phone_only, $cf_d6_ids, true ) );
	cf_test_assert( 'export does not include a recovery row with another phone', ! in_array( $cf_d6_other_row, $cf_d6_ids, true ) );
	cf_test_eq( 'export shows the captured phone of that recovery row', isset( $cf_d6_fields[ __( 'Phone number', 'checkflow' ) ] ) ? $cf_d6_fields[ __( 'Phone number', 'checkflow' ) ] : '', $cf_d6_phone );

	$cf_d6_erase = Checkflow_Privacy::erase( $cf_d6_email );
	cf_test_assert( 'erasure removes the recovery row found by phone', empty( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$cf_d6_table} WHERE id = %d", $cf_d6_phone_only ) ) ) );
	cf_test_assert( 'erasure keeps a recovery row with another phone', ! empty( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$cf_d6_table} WHERE id = %d", $cf_d6_other_row ) ) ) );
	cf_test_assert( 'erasure reports the removed recovery row', ! empty( $cf_d6_erase['items_removed'] ) );

	// Without an account phone, a phone captured on an email row still finds
	// the row whose email was empty.
	delete_user_meta( $cf_d6_id, 'checkflow_phone' );
	$cf_d6_phone2 = '+1555' . wp_rand( 1000000, 9999999 );
	$cf_d6_with_email = $cf_d6_insert( $cf_d6_email, $cf_d6_phone2 );
	$cf_d6_phone_only2 = $cf_d6_insert( '', $cf_d6_phone2 );
	$cf_d6_export2 = Checkflow_Privacy::export( $cf_d6_email );
	$cf_d6_ids2    = array();
	foreach ( $cf_d6_export2['data'] as $cf_d6_item ) {
		if ( 0 === strpos( $cf_d6_item['item_id'], 'checkflow-recovery-' ) ) {
			$cf_d6_ids2[] = (int) substr( $cf_d6_item['item_id'], strlen( 'checkflow-recovery-' ) );
		}
	}
	cf_test_assert( 'export includes both the email row and the phone-only row', in_array( $cf_d6_with_email, $cf_d6_ids2, true ) && in_array( $cf_d6_phone_only2, $cf_d6_ids2, true ) );
	Checkflow_Privacy::erase( $cf_d6_email );
	cf_test_assert( 'erasure removes both the email row and the phone-only row', empty( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$cf_d6_table} WHERE id IN (%d,%d)", $cf_d6_with_email, $cf_d6_phone_only2 ) ) ) );
	$wpdb->delete( $cf_d6_table, array( 'id' => $cf_d6_other_row ), array( '%d' ) );
	wp_delete_user( $cf_d6_id );
} else {
	cf_test_assert( 'a test user could be created for phone recovery erasure', false, 'wp_insert_user failed' );
}

// D7: uninstall keeps order charge meta.
cf_test_assert( 'uninstall keeps order charge meta for order history', false === strpos( $cf_uninstall_source, "meta_key = '_checkflow_offer_charge" ) && false === strpos( $cf_uninstall_source, "meta_key = '_checkflow_offer_charges" ) );
cf_test_assert( 'uninstall removes the old capability cleanup option', false !== strpos( $cf_uninstall_source, "delete_option( 'checkflow_capability_cleanup' )" ) );

// D8: the unused manage_checkflow capability is removed.
$cf_d8_role = get_role( 'administrator' );
if ( $cf_d8_role ) {
	$cf_d8_role->add_cap( 'manage_checkflow' );
	update_option( 'checkflow_capability_cleanup', '0', false );
	Checkflow_Schema::remove_unused_capability();
	$cf_d8_role = get_role( 'administrator' );
	cf_test_assert( 'the unused manage_checkflow capability is removed from administrators', $cf_d8_role && ! $cf_d8_role->has_cap( 'manage_checkflow' ) );
	cf_test_assert( 'administrators keep manage_woocommerce', $cf_d8_role && $cf_d8_role->has_cap( 'manage_woocommerce' ) );
	cf_test_eq( 'the capability cleanup is marked done', get_option( 'checkflow_capability_cleanup' ), '1' );
} else {
	cf_test_assert( 'the administrator role exists for the capability test', false, 'no administrator role' );
}

// D9: saving settings keeps a key the screen does not render.
wp_set_current_user( 1 );
$cf_d9_before = get_option( 'checkflow_settings', array() );
$cf_d9_key    = 'future_setting_' . wp_rand( 1000, 9999 );
$cf_d9_value  = 'keep-' . wp_rand( 1000, 9999 );
Checkflow_Settings::update( array( $cf_d9_key => $cf_d9_value ) );
$cf_d9_save = $cf_save_settings_post(
	array(
		'default_country' => 'US',
		'sms_gateway'     => 'log',
		'ai_endpoint'     => '',
		'invoice_heading' => 'Invoice',
	)
);
cf_test_assert( 'a settings save succeeds with an unknown stored key', false !== strpos( $cf_d9_save, 'checkflow_msg=saved' ), $cf_d9_save );
cf_test_eq( 'saving settings keeps a key the screen does not render', (string) checkflow_setting( $cf_d9_key, '' ), $cf_d9_value );
update_option( 'checkflow_settings', is_array( $cf_d9_before ) ? $cf_d9_before : array() );
checkflow_settings( true );
wp_set_current_user( 0 );

// ---------------------------------------------------------------------------
// 84. P1.4 Router: query vars, rewrites and version flush, canonical
// redirects, 301 forwards, native takeover decisions, preview guards and
// REST/AJAX bypass.
// ---------------------------------------------------------------------------
$cf_r_get_before     = $_GET;
$cf_r_post_before    = $_POST;
$cf_r_cookie_before  = $_COOKIE;
$cf_r_method_before  = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$cf_r_query_snapshot = isset( $GLOBALS['wp_query'] ) && is_object( $GLOBALS['wp_query'] ) ? $GLOBALS['wp_query']->query_vars : array();
$cf_r_wp_query       = isset( $GLOBALS['wp_query'] ) ? $GLOBALS['wp_query'] : null;

$cf_r_query_vars = Checkflow_Router::query_vars( array( 'p' ) );
cf_test_assert( 'the router registers the funnel and step query vars and keeps existing ones', in_array( 'p', $cf_r_query_vars, true ) && in_array( 'cf_funnel', $cf_r_query_vars, true ) && in_array( 'cf_step', $cf_r_query_vars, true ) );

global $wp_rewrite;
Checkflow_Router::rewrites();
cf_test_assert(
	'the router adds a pretty rule for a funnel slug',
	$wp_rewrite && isset( $wp_rewrite->extra_rules_top['^checkflow/([^/]+)/?$'] ) && false !== strpos( (string) $wp_rewrite->extra_rules_top['^checkflow/([^/]+)/?$'], 'cf_funnel=$matches[1]' )
);
cf_test_assert(
	'the router adds a pretty rule for a funnel step',
	$wp_rewrite && isset( $wp_rewrite->extra_rules_top['^checkflow/([^/]+)/([^/]+)/?$'] ) && false !== strpos( (string) $wp_rewrite->extra_rules_top['^checkflow/([^/]+)/([^/]+)/?$'], 'cf_funnel=$matches[1]' ) && false !== strpos( (string) $wp_rewrite->extra_rules_top['^checkflow/([^/]+)/([^/]+)/?$'], 'cf_step=$matches[2]' )
);
$cf_r_slug_match = array();
cf_test_assert( 'the funnel rule pattern matches a slug path', (bool) preg_match( '~^checkflow/([^/]+)/?$~', 'checkflow/demo/', $cf_r_slug_match ) && 'demo' === $cf_r_slug_match[1] );
$cf_r_step_match = array();
cf_test_assert( 'the step rule pattern matches a step path', (bool) preg_match( '~^checkflow/([^/]+)/([^/]+)/?$~', 'checkflow/demo/step-a/', $cf_r_step_match ) && 'demo' === $cf_r_step_match[1] && 'step-a' === $cf_r_step_match[2] );
cf_test_assert( 'the step rule pattern rejects a deeper path', ! preg_match( '~^checkflow/([^/]+)/([^/]+)/?$~', 'checkflow/demo/step-a/extra/' ) );

// The rewrite rules flush once per version, not on every request.
update_option( 'checkflow_rewrites_version', '0.0.0' );
cf_test_assert( 'the router flushes rewrites once after a version change', true === Checkflow_Router::maybe_flush_rewrites() );
cf_test_eq( 'the flush stores the current plugin version', get_option( 'checkflow_rewrites_version' ), CHECKFLOW_VERSION );
cf_test_assert( 'the router does not flush again at the same version', false === Checkflow_Router::maybe_flush_rewrites() );

// Canonical redirects must not strip the funnel query vars.
$cf_r_canonical = home_url( '/sample-page/' );
set_query_var( 'cf_funnel', 'sample-funnel' );
set_query_var( 'cf_step', '' );
cf_test_assert( 'a funnel query var blocks the canonical redirect', false === Checkflow_Router::canonical( $cf_r_canonical ) );
set_query_var( 'cf_funnel', '' );
set_query_var( 'cf_step', 'sample-step' );
cf_test_assert( 'a funnel step query var blocks the canonical redirect', false === Checkflow_Router::canonical( $cf_r_canonical ) );
set_query_var( 'cf_step', '' );
cf_test_eq( 'a request with no funnel query var keeps its canonical redirect', Checkflow_Router::canonical( $cf_r_canonical ), $cf_r_canonical );
set_query_var( 'cf_funnel', '0' );
cf_test_assert( 'a zero funnel query var still blocks the canonical redirect', false === Checkflow_Router::canonical( $cf_r_canonical ) );
set_query_var( 'cf_funnel', '' );
set_query_var( 'cf_step', '0' );
cf_test_assert( 'a zero step query var still blocks the canonical redirect', false === Checkflow_Router::canonical( $cf_r_canonical ) );
set_query_var( 'cf_step', '' );

// Pause every existing override so the test funnels own the takeover during
// this section; the original settings are restored at the end.
$cf_r_snapshot = array();
foreach ( Checkflow_Repository::all() as $cf_r_existing ) {
	$cf_r_snapshot[ $cf_r_existing->id ] = $cf_r_existing;
	$cf_r_settings                        = $cf_r_existing->settings;
	$cf_r_settings['override_checkout']   = 0;
	$cf_r_settings['override_cart']       = 0;
	Checkflow_Repository::save( array( 'id' => $cf_r_existing->id, 'name' => $cf_r_existing->name, 'slug' => $cf_r_existing->slug, 'status' => $cf_r_existing->status, 'priority' => $cf_r_existing->priority, 'settings' => $cf_r_settings ) );
}
Checkflow_Repository::flush_cache();

$cf_r_a_slug = 'harness-router-a-' . wp_rand( 10000, 99999 );
$cf_r_a_id   = Checkflow_Repository::save( array( 'name' => 'Harness router A', 'slug' => $cf_r_a_slug, 'status' => 'active', 'priority' => 1, 'settings' => array( 'override_checkout' => 1, 'override_cart' => 1 ) ) );
Checkflow_Repository::save_steps( $cf_r_a_id, array(
	array( 'key' => 'checkout', 'type' => 'checkout', 'title' => 'Checkout', 'settings' => array(), 'variants' => array() ),
	array( 'key' => 'cart', 'type' => 'cart', 'title' => 'Cart', 'settings' => array(), 'variants' => array() ),
	array( 'key' => 'landing', 'type' => 'custom', 'title' => 'Landing', 'settings' => array(), 'variants' => array() ),
) );

$cf_r_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness router page ' . wp_rand( 100, 999 ) ) );
$cf_r_b_slug = 'harness-router-b-' . wp_rand( 10000, 99999 );
$cf_r_b_id   = Checkflow_Repository::save( array( 'name' => 'Harness router B', 'slug' => $cf_r_b_slug, 'status' => 'active', 'priority' => 2, 'settings' => array() ) );
$cf_r_b_steps = array(
	array( 'key' => 'checkout', 'type' => 'checkout', 'title' => 'Checkout', 'settings' => array(), 'variants' => array() ),
);
if ( $cf_r_page && ! is_wp_error( $cf_r_page ) ) {
	$cf_r_b_steps[] = array( 'key' => 'page-checkout', 'type' => 'checkout', 'title' => 'Page checkout', 'page_id' => $cf_r_page, 'settings' => array(), 'variants' => array() );
}
Checkflow_Repository::save_steps( $cf_r_b_id, $cf_r_b_steps );
Checkflow_Repository::flush_cache();

$cf_r_set = function ( $slug, $step = '' ) use ( $cf_reset_resolver ) {
	$cf_reset_resolver();
	set_query_var( 'cf_funnel', $slug );
	set_query_var( 'cf_step', $step );
	Checkflow_Resolver::resolve();
};
$cf_r_forward = function () {
	$state   = array( 'url' => '', 'status' => 0 );
	$capture = function ( $location, $status = 302 ) use ( &$state ) {
		$state['url']    = (string) $location;
		$state['status'] = (int) $status;
		throw new Cf_Test_Die( (string) $location );
	};
	add_filter( 'wp_redirect', $capture, 10, 2 );
	try {
		Checkflow_Router::maybe_redirect_funnel_steps();
	} catch ( Cf_Test_Die $die ) {
		$state['url'] = $die->getMessage();
	}
	remove_filter( 'wp_redirect', $capture, 10 );
	return $state;
};

$_GET = array();
$cf_r_set( $cf_r_a_slug, 'checkout' );
$cf_r_checkout_forward = $cf_r_forward();
cf_test_eq( 'an override funnel checkout step forwards to the native checkout URL', untrailingslashit( $cf_r_checkout_forward['url'] ), untrailingslashit( checkflow_native_page_url( 'checkout' ) ) );
cf_test_eq( 'the funnel checkout forward is a 301 redirect', $cf_r_checkout_forward['status'], 301 );

$cf_r_set( $cf_r_a_slug, 'cart' );
$cf_r_cart_forward = $cf_r_forward();
cf_test_eq( 'an override funnel cart step forwards to the native cart URL', untrailingslashit( $cf_r_cart_forward['url'] ), untrailingslashit( checkflow_native_page_url( 'cart' ) ) );
cf_test_eq( 'the funnel cart forward is a 301 redirect', $cf_r_cart_forward['status'], 301 );

$cf_r_set( $cf_r_a_slug, 'landing' );
cf_test_eq( 'a non-commerce step does not forward even when the funnel overrides pages', $cf_r_forward()['url'], '' );
$cf_r_set( $cf_r_a_slug, 'checkout' );
$_GET['cf_variant'] = '1';
cf_test_eq( 'a variant URL does not forward the checkout step', $cf_r_forward()['url'], '' );
unset( $_GET['cf_variant'] );

// Failure paths: no override flag, preview, POST, AJAX and cron alike.
$cf_r_set( $cf_r_b_slug, 'checkout' );
$cf_r_no_override = $cf_r_forward();
cf_test_eq( 'a funnel without the override flag does not forward its checkout step', $cf_r_no_override['url'], '' );
Checkflow_Repository::save( array( 'id' => $cf_r_b_id, 'name' => 'Harness router B', 'slug' => $cf_r_b_slug, 'status' => 'active', 'priority' => 2, 'settings' => array( 'override_checkout' => 1 ) ) );
Checkflow_Repository::flush_cache();
if ( $cf_r_page && ! is_wp_error( $cf_r_page ) ) {
	$cf_r_set( $cf_r_b_slug, 'page-checkout' );
	cf_test_eq( 'a page-assigned override step does not forward from its own page', $cf_r_forward()['url'], '' );
}

wp_set_current_user( 1 );
$_GET['cf_preview'] = wp_create_nonce( 'checkflow_preview' );
$cf_r_set( $cf_r_a_slug, 'checkout' );
$cf_r_preview = $cf_r_forward();
cf_test_eq( 'a preview request does not forward the checkout step', $cf_r_preview['url'], '' );
unset( $_GET['cf_preview'] );
wp_set_current_user( 0 );

$_SERVER['REQUEST_METHOD'] = 'POST';
$cf_r_set( $cf_r_a_slug, 'checkout' );
$cf_r_post = $cf_r_forward();
cf_test_eq( 'a POST to a funnel checkout step is not forwarded', $cf_r_post['url'], '' );
$_SERVER['REQUEST_METHOD'] = $cf_r_method_before;

$cf_r_ajax = function () {
	return true;
};
add_filter( 'wp_doing_ajax', $cf_r_ajax );
$cf_r_set( $cf_r_a_slug, 'checkout' );
$cf_r_ajax_forward = $cf_r_forward();
cf_test_eq( 'an AJAX request is not forwarded', $cf_r_ajax_forward['url'], '' );
cf_test_assert( 'an AJAX request is not rendered by the router', false === Checkflow_Router::should_render() );
remove_filter( 'wp_doing_ajax', $cf_r_ajax );

add_filter( 'wp_doing_cron', '__return_true' );
$cf_r_set( $cf_r_a_slug, 'checkout' );
$cf_r_cron_forward = $cf_r_forward();
cf_test_eq( 'a cron request is not forwarded', $cf_r_cron_forward['url'], '' );
cf_test_assert( 'a cron request is not rendered by the router', false === Checkflow_Router::should_render() );
remove_filter( 'wp_doing_cron', '__return_true' );

$cf_r_bypass = new ReflectionMethod( 'Checkflow_Router', 'is_bypassed_flags' );
$cf_r_bypass->setAccessible( true );
cf_test_assert( 'an admin request is bypassed by the router', true === $cf_r_bypass->invoke( null, true, false, false, false ) );
cf_test_assert( 'an AJAX request is bypassed by the router', true === $cf_r_bypass->invoke( null, false, true, false, false ) );
cf_test_assert( 'a cron request is bypassed by the router', true === $cf_r_bypass->invoke( null, false, false, true, false ) );
cf_test_assert( 'a REST request is bypassed by the router', true === $cf_r_bypass->invoke( null, false, false, false, true ) );
cf_test_assert( 'a normal shopper request is not bypassed by the router', false === $cf_r_bypass->invoke( null, false, false, false, false ) );

// Render decisions: a virtual step renders; a missing step and a page step
// on its own page do not.
$cf_r_set( $cf_r_a_slug, 'checkout' );
cf_test_assert( 'the router renders a virtual funnel step', true === Checkflow_Router::should_render() );
$cf_r_set( $cf_r_a_slug, 'missing-step' );
cf_test_assert( 'the router renders nothing when the step is missing', false === Checkflow_Router::should_render() );
if ( $cf_r_page && ! is_wp_error( $cf_r_page ) ) {
	$cf_r_set( $cf_r_b_slug, 'page-checkout' );
	cf_test_assert( 'the router leaves a page-assigned step to its page', false === Checkflow_Router::should_render() );
}

// Native checkout takeover: render the override on GET and on a step
// handoff, but leave WooCommerce order POSTs on their own page.
$cf_r_checkout_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness router checkout ' . wp_rand( 100, 999 ) ) );
if ( $cf_r_checkout_page && ! is_wp_error( $cf_r_checkout_page ) ) {
	$cf_r_old_checkout_id = get_option( 'woocommerce_checkout_page_id' );
	update_option( 'woocommerce_checkout_page_id', $cf_r_checkout_page );
	set_query_var( 'cf_funnel', '' );
	set_query_var( 'cf_step', '' );
	$cf_reset_resolver();
	$GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $cf_r_checkout_page ) );
	Checkflow_Resolver::resolve();
	cf_test_assert( 'the router renders the native checkout page when a funnel overrides it', Checkflow_Resolver::is_native_override() && true === Checkflow_Router::should_render() );
	$cf_r_native_forward = $cf_r_forward();
	cf_test_eq( 'the native checkout page does not forward to itself', $cf_r_native_forward['url'], '' );

	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST['woocommerce-process-checkout-nonce'] = 'harness';
	cf_test_assert( 'the router leaves a native checkout order POST on its page', false === Checkflow_Router::should_render() );
	unset( $_POST['woocommerce-process-checkout-nonce'] );
	$_POST['wc-ajax'] = 'checkout';
	cf_test_assert( 'the router leaves a WooCommerce AJAX checkout POST on its page', false === Checkflow_Router::should_render() );
	unset( $_POST['wc-ajax'] );
	$_POST['cf_from'] = 'not-a-step';
	cf_test_assert( 'the router leaves an unknown step handoff POST on its page', false === Checkflow_Router::should_render() );
	$_POST['cf_from'] = 'checkout';
	cf_test_assert( 'the router renders a checkout step handoff POST', true === Checkflow_Router::should_render() );
	unset( $_POST['cf_from'] );
	$_SERVER['REQUEST_METHOD'] = $cf_r_method_before;

	$GLOBALS['wp_query'] = $cf_r_wp_query;
	update_option( 'woocommerce_checkout_page_id', $cf_r_old_checkout_id );
	wp_delete_post( $cf_r_checkout_page, true );
} else {
	cf_test_assert( 'a test checkout page could be created for the router takeover test', false, 'wp_insert_post failed' );
}

// Native cart takeover renders the override in place, keeps cart update POSTs
// there, and does not loop through the 301 forward.
$cf_r_cart_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Harness router cart ' . wp_rand( 100, 999 ) ) );
if ( $cf_r_cart_page && ! is_wp_error( $cf_r_cart_page ) ) {
	$cf_r_old_cart_id = get_option( 'woocommerce_cart_page_id' );
	update_option( 'woocommerce_cart_page_id', $cf_r_cart_page );
	set_query_var( 'cf_funnel', '' );
	set_query_var( 'cf_step', '' );
	$cf_reset_resolver();
	$GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $cf_r_cart_page ) );
	Checkflow_Resolver::resolve();
	cf_test_assert( 'the router renders the native cart page when a funnel overrides it', Checkflow_Resolver::is_native_override() && true === Checkflow_Router::should_render() );
	$cf_r_native_cart_forward = $cf_r_forward();
	cf_test_eq( 'the native cart page does not forward to itself', $cf_r_native_cart_forward['url'], '' );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = array( 'update_cart' => '1' );
	cf_test_assert( 'the router keeps a native cart update POST in the funnel cart step', true === Checkflow_Router::should_render() );
	$_POST = array();
	$_SERVER['REQUEST_METHOD'] = $cf_r_method_before;
	$GLOBALS['wp_query'] = $cf_r_wp_query;
	update_option( 'woocommerce_cart_page_id', $cf_r_old_cart_id );
	wp_delete_post( $cf_r_cart_page, true );
} else {
	cf_test_assert( 'a test cart page could be created for the router takeover test', false, 'wp_insert_post failed' );
}

// Preview guards: the button, the Store API checkout route and other routes.
$cf_r_plain_button = '<button>Place order</button>';
wp_set_current_user( 1 );
$_GET['cf_preview'] = wp_create_nonce( 'checkflow_preview' );
$cf_r_preview_button = Checkflow_Router::preview_order_button( $cf_r_plain_button );
cf_test_assert( 'preview replaces the place order button with a disabled one', false !== strpos( $cf_r_preview_button, 'disabled' ) && false !== strpos( $cf_r_preview_button, 'Preview: no order is placed' ) );
$cf_r_rest_post = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
$cf_r_rest_error = Checkflow_Router::block_preview_rest( null, null, $cf_r_rest_post );
$cf_r_rest_status = $cf_r_rest_error instanceof WP_Error && is_array( $cf_r_rest_error->get_error_data() ) && isset( $cf_r_rest_error->get_error_data()['status'] ) ? (int) $cf_r_rest_error->get_error_data()['status'] : 0;
cf_test_eq( 'preview blocks the Store API checkout POST with a 403 error', $cf_r_rest_status, 403 );
$cf_r_rest_get   = new WP_REST_Request( 'GET', '/wc/store/v1/checkout' );
$cf_r_rest_cart  = new WP_REST_Request( 'POST', '/wc/store/v1/cart' );
cf_test_assert( 'preview leaves a GET REST request alone', null === Checkflow_Router::block_preview_rest( null, null, $cf_r_rest_get ) );
cf_test_assert( 'preview leaves a non-checkout REST route alone', null === Checkflow_Router::block_preview_rest( null, null, $cf_r_rest_cart ) );
unset( $_GET['cf_preview'] );
wp_set_current_user( 0 );
cf_test_eq( 'without preview the place order button is unchanged', Checkflow_Router::preview_order_button( $cf_r_plain_button ), $cf_r_plain_button );
$cf_r_rest_public = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
cf_test_assert( 'without preview the Store API checkout route is not blocked', null === Checkflow_Router::block_preview_rest( null, null, $cf_r_rest_public ) );

// A plain page request is neither redirected nor rendered.
unset( $_COOKIE['checkflow_funnel'], $_COOKIE['checkflow_step'], $_COOKIE['checkflow_preview'] );
set_query_var( 'cf_funnel', '' );
set_query_var( 'cf_step', '' );
$cf_reset_resolver();
Checkflow_Resolver::resolve();
$cf_r_set_plain = $cf_r_forward();
Checkflow_Router::maybe_render();
cf_test_assert( 'the router leaves a plain page request alone', '' === $cf_r_set_plain['url'] );

// Cleanup: remove the test funnels and restore every real funnel override.
Checkflow_Repository::delete( $cf_r_a_id );
Checkflow_Repository::delete( $cf_r_b_id );
foreach ( $cf_r_snapshot as $cf_r_restore_id => $cf_r_restore_funnel ) {
	Checkflow_Repository::save( array( 'id' => $cf_r_restore_id, 'name' => $cf_r_restore_funnel->name, 'slug' => $cf_r_restore_funnel->slug, 'status' => $cf_r_restore_funnel->status, 'priority' => $cf_r_restore_funnel->priority, 'settings' => $cf_r_restore_funnel->settings ) );
}
Checkflow_Repository::flush_cache();
if ( $cf_r_page && ! is_wp_error( $cf_r_page ) ) {
	wp_delete_post( $cf_r_page, true );
}
if ( $cf_r_wp_query ) {
	$GLOBALS['wp_query'] = $cf_r_wp_query;
	$GLOBALS['wp_query']->query_vars = $cf_r_query_snapshot;
}
$_GET                 = $cf_r_get_before;
$_POST                = $cf_r_post_before;
$_COOKIE              = $cf_r_cookie_before;
$_SERVER['REQUEST_METHOD'] = $cf_r_method_before;
$cf_reset_resolver();
wp_set_current_user( 0 );

// ---------------------------------------------------------------------------
// 85. P1.5 Conditions: every source and operator, nested groups, depth guard,
// missing data, type coercion, invalid JSON, deleted segments and evaluator
// parity between the editor tester and the runtime.
// ---------------------------------------------------------------------------
$cf_c_ctx = Checkflow_Conditions::context();
cf_test_assert(
	'the runtime customer context is a rule array, not the WooCommerce customer object',
	isset( $cf_c_ctx['customer'] ) && is_array( $cf_c_ctx['customer'] ) && array_key_exists( 'logged_in', $cf_c_ctx['customer'] ) && array_key_exists( 'orders_count', $cf_c_ctx['customer'] ) && array_key_exists( 'email_domain', $cf_c_ctx['customer'] ) && array_key_exists( 'role', $cf_c_ctx['customer'] ) && array_key_exists( 'phone_verified', $cf_c_ctx['customer'] )
);
cf_test_eq( 'customer.logged_in matches the visitor session', Checkflow_Conditions::value( 'customer.logged_in', $cf_c_ctx ), is_user_logged_in() );
cf_test_assert( 'the runtime context carries the captured data array', isset( $cf_c_ctx['data'] ) && is_array( $cf_c_ctx['data'] ) );
$cf_c_unresolved = array();
foreach ( Checkflow_Conditions::sources() as $cf_c_source => $cf_c_meta ) {
	if ( 0 === strpos( $cf_c_source, 'data.' ) || 0 === strpos( $cf_c_source, 'segment.' ) ) {
		continue;
	}
	if ( null === Checkflow_Conditions::value( $cf_c_source, $cf_c_ctx ) ) {
		$cf_c_unresolved[] = $cf_c_source;
	}
}
cf_test_assert( 'every static rule source resolves in the runtime context', array() === $cf_c_unresolved, wp_json_encode( $cf_c_unresolved ) );
$cf_c_source_misses = array();
foreach ( Checkflow_Conditions::sources() as $cf_c_source => $cf_c_meta ) {
	if ( 0 === strpos( $cf_c_source, 'data.' ) || 0 === strpos( $cf_c_source, 'segment.' ) ) {
		continue;
	}
	$cf_c_actual = Checkflow_Conditions::value( $cf_c_source, $cf_c_ctx );
	if ( '0' === $cf_c_actual ) {
		$cf_c_ok = true === Checkflow_Conditions::evaluate( array( 'all' => array( array( 'source' => $cf_c_source, 'operator' => 'is', 'value' => '0' ) ) ), $cf_c_ctx );
	} else {
		$cf_c_ok = Checkflow_Conditions::evaluate( array( 'all' => array( array( 'source' => $cf_c_source, 'operator' => 'empty' ) ) ), $cf_c_ctx ) === empty( $cf_c_actual );
	}
	if ( ! $cf_c_ok ) {
		$cf_c_source_misses[] = $cf_c_source;
	}
}
cf_test_assert( 'every static rule source evaluates to its value', array() === $cf_c_source_misses, wp_json_encode( $cf_c_source_misses ) );

$cf_c_ops = array_keys( Checkflow_Conditions::operators() );
sort( $cf_c_ops );
$cf_c_expected_ops = array( 'between', 'contains', 'empty', 'ends_with', 'exists', 'gt', 'gte', 'in', 'is', 'is_not', 'lt', 'lte', 'not_contains', 'not_in', 'starts_with' );
sort( $cf_c_expected_ops );
cf_test_eq( 'the operator list names every supported operator', $cf_c_ops, $cf_c_expected_ops );

$cf_c_ctx_test = array(
	'cart'     => array(
		'subtotal'       => 150,
		'total'          => 120.5,
		'items_count'    => 2,
		'products'       => array( 10, 20 ),
		'categories'     => array( 'shirts', 'sale' ),
		'coupons'        => array( 'save10' ),
		'needs_shipping' => true,
	),
	'customer' => array(
		'logged_in'      => true,
		'role'           => array( 'customer', 'vip' ),
		'email_domain'   => 'example.com',
		'orders_count'   => 3,
		'phone_verified' => false,
	),
	'geo'      => array( 'country' => 'US', 'state' => 'CA', 'postcode' => '90001', 'city' => 'Los Angeles' ),
	'request'  => array( 'device' => 'mobile', 'utm_source' => 'newsletter', 'referrer_host' => 'google.com' ),
	'time'     => array( 'hour' => 14, 'day' => 3 ),
	'step'     => array( 'key' => 'offer', 'type' => 'offer' ),
	'order'    => array( 'total' => 99.5, 'status' => 'processing', 'payment' => 'stripe' ),
	'data'     => array( 'plan' => 'pro', 'seats' => '5', 'blank' => '', 'zero' => 0, 'zero_str' => '0' ),
	'segments' => array(
		'vip' => array( 'all' => array( array( 'source' => 'customer.orders_count', 'operator' => 'gte', 'value' => 3 ) ) ),
	),
);
$cf_c_rule = function ( $source, $operator, $value = null ) {
	$rule = array( 'source' => $source, 'operator' => $operator );
	if ( null !== $value ) {
		$rule['value'] = $value;
	}
	return $rule;
};
$cf_c_eval = function ( $source, $operator, $value = null ) use ( $cf_c_rule, $cf_c_ctx_test ) {
	return Checkflow_Conditions::evaluate( array( 'all' => array( $cf_c_rule( $source, $operator, $value ) ) ), $cf_c_ctx_test );
};

// Every operator: one matching rule and one non-matching rule.
cf_test_assert( 'is matches equal values', true === $cf_c_eval( 'cart.items_count', 'is', '2' ) && false === $cf_c_eval( 'cart.items_count', 'is', '3' ) );
cf_test_assert( 'is_not matches different values', true === $cf_c_eval( 'cart.items_count', 'is_not', '3' ) && false === $cf_c_eval( 'cart.items_count', 'is_not', '2' ) );
cf_test_assert( 'is matches a value inside a list source', true === $cf_c_eval( 'cart.categories', 'is', 'sale' ) );
cf_test_assert( 'in matches a listed value', true === $cf_c_eval( 'geo.country', 'in', array( 'US', 'CA' ) ) && false === $cf_c_eval( 'geo.country', 'in', array( 'GB' ) ) );
cf_test_assert( 'not_in rejects a listed value', true === $cf_c_eval( 'geo.country', 'not_in', array( 'GB' ) ) && false === $cf_c_eval( 'geo.country', 'not_in', array( 'US' ) ) );
cf_test_assert( 'contains is case-insensitive', true === $cf_c_eval( 'geo.city', 'contains', 'angeles' ) && false === $cf_c_eval( 'geo.city', 'contains', 'New York' ) );
cf_test_assert( 'contains checks every list item', true === $cf_c_eval( 'cart.products', 'contains', '2' ) && false === $cf_c_eval( 'cart.products', 'contains', '99' ) );
cf_test_assert( 'not_contains inverts contains', true === $cf_c_eval( 'geo.city', 'not_contains', 'New York' ) && false === $cf_c_eval( 'geo.city', 'not_contains', 'angeles' ) );
cf_test_assert( 'starts_with matches a prefix', true === $cf_c_eval( 'request.utm_source', 'starts_with', 'news' ) && false === $cf_c_eval( 'request.utm_source', 'starts_with', 'xyz' ) );
cf_test_assert( 'ends_with matches a suffix', true === $cf_c_eval( 'request.referrer_host', 'ends_with', '.com' ) && false === $cf_c_eval( 'request.referrer_host', 'ends_with', '.org' ) );
cf_test_assert( 'gt compares greater than', true === $cf_c_eval( 'cart.subtotal', 'gt', 100 ) && false === $cf_c_eval( 'cart.subtotal', 'gt', 150 ) );
cf_test_assert( 'gte compares greater or equal', true === $cf_c_eval( 'cart.subtotal', 'gte', 150 ) && false === $cf_c_eval( 'cart.subtotal', 'gte', 151 ) );
cf_test_assert( 'lt compares less than', true === $cf_c_eval( 'cart.subtotal', 'lt', 200 ) && false === $cf_c_eval( 'cart.subtotal', 'lt', 150 ) );
cf_test_assert( 'lte compares less or equal', true === $cf_c_eval( 'cart.subtotal', 'lte', 150 ) && false === $cf_c_eval( 'cart.subtotal', 'lte', 149 ) );
cf_test_assert( 'between matches inside a list of bounds', true === $cf_c_eval( 'cart.subtotal', 'between', array( 100, 200 ) ) && false === $cf_c_eval( 'cart.subtotal', 'between', array( 151, 200 ) ) );
cf_test_assert( 'between accepts a comma-separated string of bounds', true === $cf_c_eval( 'cart.subtotal', 'between', '100, 200' ) && false === $cf_c_eval( 'cart.subtotal', 'between', '200, 300' ) );
cf_test_assert( 'exists is true for a present value', true === $cf_c_eval( 'cart.products', 'exists' ) && false === $cf_c_eval( 'data.missing', 'exists' ) );
cf_test_assert( 'empty is true for a missing or blank value', true === $cf_c_eval( 'data.missing', 'empty' ) && true === $cf_c_eval( 'data.blank', 'empty' ) && false === $cf_c_eval( 'data.plan', 'empty' ) );
cf_test_assert( 'an unknown operator does not match', false === $cf_c_eval( 'cart.subtotal', 'bogus', 100 ) );
cf_test_assert( 'is_not on a list source rejects a present item and matches a missing item', false === $cf_c_eval( 'cart.categories', 'is_not', 'sale' ) && true === $cf_c_eval( 'cart.categories', 'is_not', 'toys' ) );
cf_test_assert( 'in and not_in also work on a list source', true === $cf_c_eval( 'cart.categories', 'in', array( 'toys', 'sale' ) ) && false === $cf_c_eval( 'cart.categories', 'not_in', array( 'sale' ) ) && true === $cf_c_eval( 'cart.categories', 'not_in', array( 'toys' ) ) );
cf_test_assert( 'not_contains checks every list item', true === $cf_c_eval( 'cart.products', 'not_contains', '9' ) && false === $cf_c_eval( 'cart.products', 'not_contains', '2' ) );
cf_test_assert( 'starts_with and ends_with accept an empty needle', true === $cf_c_eval( 'request.utm_source', 'starts_with', '' ) && true === $cf_c_eval( 'request.utm_source', 'ends_with', '' ) );
cf_test_assert( 'between includes both bounds and rejects reversed bounds', true === $cf_c_eval( 'cart.subtotal', 'between', array( 150, 150 ) ) && false === $cf_c_eval( 'cart.subtotal', 'between', array( 90, 100 ) ) && false === $cf_c_eval( 'cart.subtotal', 'between', array( 200, 100 ) ) );
cf_test_assert( 'empty handles an empty array and null text checks safely', true === Checkflow_Conditions::compare( array(), 'empty', '' ) && false === Checkflow_Conditions::compare( null, 'contains', 'a' ) && true === Checkflow_Conditions::compare( null, 'not_contains', 'a' ) );

// Type coercion: zero, the string "0", empty strings, null and booleans.
cf_test_assert( 'number 0 and string "0" compare equal with is', true === Checkflow_Conditions::compare( 0, 'is', '0' ) && true === Checkflow_Conditions::compare( '0', 'is', 0 ) );
cf_test_assert( 'zero is not equal to an empty string with is', false === Checkflow_Conditions::compare( 0, 'is', '' ) );
cf_test_assert( 'a missing value compares equal to an empty string with is', true === Checkflow_Conditions::compare( null, 'is', '' ) );
cf_test_assert( 'booleans coerce to 1 and 0 for is', true === Checkflow_Conditions::compare( false, 'is', '0' ) && true === Checkflow_Conditions::compare( true, 'is', 1 ) );
cf_test_assert( 'numeric strings compare as numbers', true === Checkflow_Conditions::compare( '10', 'gte', 10 ) && false === Checkflow_Conditions::compare( 'abc', 'gt', 0 ) );
cf_test_assert( 'empty treats 0 and an empty string as empty but keeps string "0"', true === Checkflow_Conditions::compare( 0, 'empty', '' ) && true === Checkflow_Conditions::compare( '', 'empty', '' ) && false === Checkflow_Conditions::compare( '0', 'empty', '' ) );
cf_test_assert( 'exists accepts zero and string "0" but not null or an empty array', true === Checkflow_Conditions::compare( 0, 'exists', '' ) && true === Checkflow_Conditions::compare( '0', 'exists', '' ) && false === Checkflow_Conditions::compare( null, 'exists', '' ) && false === Checkflow_Conditions::compare( array(), 'exists', '' ) );
cf_test_assert( 'array sources do not raise conversions in text or number operators', false === Checkflow_Conditions::compare( array( 'a' ), 'starts_with', 'a' ) && false === Checkflow_Conditions::compare( array( 'a' ), 'ends_with', 'a' ) && false === Checkflow_Conditions::compare( array( 1 ), 'gt', 0 ) );
cf_test_assert( 'false exists as a value but counts as empty like zero', true === Checkflow_Conditions::compare( false, 'exists', '' ) && true === Checkflow_Conditions::compare( false, 'empty', '' ) && false === Checkflow_Conditions::compare( true, 'empty', '' ) );
cf_test_assert( 'a float zero counts as empty', true === Checkflow_Conditions::compare( 0.0, 'empty', '' ) && false === Checkflow_Conditions::compare( 0.5, 'empty', '' ) );

// Nested groups, combined groups, empty groups and malformed shapes.
$cf_c_true  = $cf_c_rule( 'cart.items_count', 'is', 2 );
$cf_c_false = $cf_c_rule( 'cart.items_count', 'is', 9 );
cf_test_assert( 'all requires every rule', true === Checkflow_Conditions::evaluate( array( 'all' => array( $cf_c_true, $cf_c_true ) ), $cf_c_ctx_test ) && false === Checkflow_Conditions::evaluate( array( 'all' => array( $cf_c_true, $cf_c_false ) ), $cf_c_ctx_test ) );
cf_test_assert( 'any needs one matching rule', true === Checkflow_Conditions::evaluate( array( 'any' => array( $cf_c_false, $cf_c_true ) ), $cf_c_ctx_test ) && false === Checkflow_Conditions::evaluate( array( 'any' => array( $cf_c_false ) ), $cf_c_ctx_test ) );
cf_test_assert( 'none rejects a matching rule', true === Checkflow_Conditions::evaluate( array( 'none' => array( $cf_c_false ) ), $cf_c_ctx_test ) && false === Checkflow_Conditions::evaluate( array( 'none' => array( $cf_c_true ) ), $cf_c_ctx_test ) );
cf_test_assert( 'all, any and none nest inside each other', true === Checkflow_Conditions::evaluate( array( 'all' => array( array( 'any' => array( $cf_c_false, $cf_c_true ) ), array( 'none' => array( $cf_c_false ) ) ) ), $cf_c_ctx_test ) );
cf_test_assert( 'every group present must pass', false === Checkflow_Conditions::evaluate( array( 'all' => array( $cf_c_true ), 'any' => array( $cf_c_false ) ), $cf_c_ctx_test ) && true === Checkflow_Conditions::evaluate( array( 'all' => array( $cf_c_true ), 'any' => array( $cf_c_true ) ), $cf_c_ctx_test ) );
cf_test_assert( 'empty rule sets match and an empty any group does not', true === Checkflow_Conditions::evaluate( array(), $cf_c_ctx_test ) && true === Checkflow_Conditions::evaluate( null, $cf_c_ctx_test ) && true === Checkflow_Conditions::evaluate( '', $cf_c_ctx_test ) && true === Checkflow_Conditions::evaluate( array( 'all' => array() ), $cf_c_ctx_test ) && false === Checkflow_Conditions::evaluate( array( 'any' => array() ), $cf_c_ctx_test ) && true === Checkflow_Conditions::evaluate( array( 'none' => array() ), $cf_c_ctx_test ) );
cf_test_assert( 'a list of rules is matched with all semantics', true === Checkflow_Conditions::evaluate( array( $cf_c_true, $cf_c_true ), $cf_c_ctx_test ) && false === Checkflow_Conditions::evaluate( array( $cf_c_true, $cf_c_false ), $cf_c_ctx_test ) );
cf_test_assert( 'malformed rules do not match everyone', false === Checkflow_Conditions::evaluate( '{oops', $cf_c_ctx_test ) && false === Checkflow_Conditions::evaluate( array( 'all' => 'bad' ), $cf_c_ctx_test ) && false === Checkflow_Conditions::evaluate( array( 'all' => array( 'bad' ) ), $cf_c_ctx_test ) );
cf_test_assert( 'a malformed child in any or none also fails', false === Checkflow_Conditions::evaluate( array( 'any' => array( 'bad', $cf_c_true ) ), $cf_c_ctx_test ) && false === Checkflow_Conditions::evaluate( array( 'none' => array( 'bad' ) ), $cf_c_ctx_test ) );

// Depth guard: six nested groups match, a seventh stops at the guard.
$cf_c_nested = function ( $levels ) use ( $cf_c_true ) {
	$rules = $cf_c_true;
	for ( $i = 0; $i < $levels; $i++ ) {
		$rules = array( 'all' => array( $rules ) );
	}
	return $rules;
};
cf_test_assert( 'six nested rule groups still evaluate', true === Checkflow_Conditions::evaluate( $cf_c_nested( 6 ), $cf_c_ctx_test ) );
cf_test_assert( 'a seventh nested rule group stops at the depth guard', false === Checkflow_Conditions::evaluate( $cf_c_nested( 7 ), $cf_c_ctx_test ) );
cf_test_eq( 'the depth guard is six levels', Checkflow_Conditions::MAX_DEPTH, 6 );
$cf_c_cycle_ctx = array(
	'segments' => array(
		'a'    => array( 'all' => array( array( 'source' => 'segment.b', 'operator' => 'is' ) ) ),
		'b'    => array( 'all' => array( array( 'source' => 'segment.a', 'operator' => 'is' ) ) ),
		'self' => array( 'all' => array( array( 'source' => 'segment.self', 'operator' => 'is' ) ) ),
	),
);
cf_test_assert( 'a segment cycle stops at the depth guard instead of looping', false === Checkflow_Conditions::evaluate( array( 'all' => array( array( 'source' => 'segment.a', 'operator' => 'is' ) ) ), $cf_c_cycle_ctx ) && false === Checkflow_Conditions::evaluate( array( 'all' => array( array( 'source' => 'segment.self', 'operator' => 'is' ) ) ), $cf_c_cycle_ctx ) );

// Missing data and path lookup.
cf_test_assert( 'a missing source exists is false and empty is true', false === $cf_c_eval( 'cart.missing', 'exists' ) && true === $cf_c_eval( 'cart.missing', 'empty' ) && true === $cf_c_eval( 'cart.missing', 'is_not', 'x' ) );
cf_test_assert( 'a missing nested path is null', null === Checkflow_Conditions::value( 'geo.missing.deep', $cf_c_ctx_test ) && null === Checkflow_Conditions::value( '', $cf_c_ctx_test ) );
cf_test_assert( 'a literal dotted key wins over a nested path', 'direct' === Checkflow_Conditions::value( 'a.b', array( 'a.b' => 'direct', 'a' => array( 'b' => 'nested' ) ) ) && 'nested' === Checkflow_Conditions::value( 'a.b', array( 'a' => array( 'b' => 'nested' ) ) ) );

// Segments: existing match, missing segment is false for is and true for
// is_not (deleting a segment makes is_not match everyone, flagged by the editor).
cf_test_assert( 'a segment rule matches when its rules match', true === $cf_c_eval( 'segment.vip', 'is' ) && false === $cf_c_eval( 'segment.vip', 'is_not' ) );
cf_test_assert( 'is on a deleted segment matches nothing', false === $cf_c_eval( 'segment.gone', 'is' ) && false === $cf_c_eval( 'segment.gone', 'in', array( 'yes' ) ) );
cf_test_assert( 'is_not on a deleted segment matches everyone', true === $cf_c_eval( 'segment.gone', 'is_not' ) );
cf_test_assert( 'a deleted segment misses not_in and contains too', false === $cf_c_eval( 'segment.gone', 'not_in', array( 'yes' ) ) && false === $cf_c_eval( 'segment.gone', 'contains', 'yes' ) );
cf_test_assert( 'a deleted segment does not match directly', false === Checkflow_Segments::matches( 'gone', $cf_c_ctx_test ) && false === Checkflow_Segments::matches( '', $cf_c_ctx_test ) && false === Checkflow_Segments::matches( 'vip', array() ) );
$cf_c_scan = new ReflectionMethod( 'Checkflow_Segments', 'scan_is_not_references' );
$cf_c_scan->setAccessible( true );
$cf_c_usage = array();
$cf_c_scan->invokeArgs( null, array( &$cf_c_usage, array( 'all' => array( array( 'source' => 'segment.gone', 'operator' => 'is_not' ) ) ), 'Funnel · Step', 'conditions', array( 'vip' => true ), null, '' ) );
$cf_c_flagged = array_keys( $cf_c_usage );
cf_test_assert( 'an is_not rule naming a missing segment is flagged', 1 === count( $cf_c_flagged ) && false !== strpos( $cf_c_flagged[0], 'segment.gone' ) && false !== strpos( $cf_c_flagged[0], 'Funnel · Step' ), wp_json_encode( $cf_c_flagged ) );

// Validation and builder parsing.
cf_test_assert( 'validate accepts a normal rule set', true === Checkflow_Conditions::validate( array( 'all' => array( array( 'source' => 'cart.subtotal', 'operator' => 'gte', 'value' => 100 ) ) ) ) );
cf_test_assert( 'validate accepts an empty rule set', true === Checkflow_Conditions::validate( array() ) );
cf_test_assert( 'validate rejects rules that are not an array', is_wp_error( Checkflow_Conditions::validate( 'oops' ) ) );
cf_test_assert( 'validate rejects a group that is not a list', is_wp_error( Checkflow_Conditions::validate( array( 'all' => 'bad' ) ) ) );
cf_test_assert( 'validate rejects a scalar rule in a group', is_wp_error( Checkflow_Conditions::validate( array( 'all' => array( 'bad' ) ) ) ) );
cf_test_assert( 'validate rejects a rule without an operator', is_wp_error( Checkflow_Conditions::validate( array( array( 'source' => 'cart.total' ) ) ) ) );
cf_test_assert( 'validate rejects a rule with an operator and no source', is_wp_error( Checkflow_Conditions::validate( array( 'all' => array( array( 'operator' => 'is', 'value' => 'x' ) ) ) ) ) );
cf_test_assert( 'validate rejects a top-level value without a source', is_wp_error( Checkflow_Conditions::validate( array( 'value' => 'x' ) ) ) );
cf_test_assert( 'validate rejects an unknown operator', is_wp_error( Checkflow_Conditions::validate( array( 'all' => array( array( 'source' => 'cart.total', 'operator' => 'bogus' ) ) ) ) ) );
cf_test_assert( 'validate accepts between with two comma values', true === Checkflow_Conditions::validate( array( 'all' => array( array( 'source' => 'cart.total', 'operator' => 'between', 'value' => '10, 20' ) ) ) ) );
cf_test_assert( 'validate rejects between with one value', is_wp_error( Checkflow_Conditions::validate( array( 'all' => array( array( 'source' => 'cart.total', 'operator' => 'between', 'value' => '10' ) ) ) ) ) );
cf_test_assert( 'validate accepts an in list value', true === Checkflow_Conditions::validate( array( 'all' => array( array( 'source' => 'geo.country', 'operator' => 'in', 'value' => array( 'US', 'CA' ) ) ) ) ) );

$cf_c_parse_item = new ReflectionMethod( 'Checkflow_Admin', 'parse_rule_from_item' );
$cf_c_parse_item->setAccessible( true );
$cf_c_between_row = $cf_c_parse_item->invoke( null, array( 'source' => 'cart.subtotal', 'operator' => 'between', 'value' => '100, 200' ) );
cf_test_assert( 'a between builder row stores both bounds as a list', isset( $cf_c_between_row['value'] ) && array( '100', '200' ) === $cf_c_between_row['value'], wp_json_encode( $cf_c_between_row ) );
cf_test_assert( 'a saved between builder rule matches inside and outside its bounds', true === Checkflow_Conditions::evaluate( array( 'all' => array( $cf_c_between_row ) ), $cf_c_ctx_test ) && false === Checkflow_Conditions::evaluate( array( 'all' => array( $cf_c_parse_item->invoke( null, array( 'source' => 'cart.subtotal', 'operator' => 'between', 'value' => '200, 300' ) ) ) ), $cf_c_ctx_test ) );

$cf_c_parse_step = new ReflectionMethod( 'Checkflow_Admin', 'parse_step_conditions' );
$cf_c_parse_step->setAccessible( true );
$cf_c_parse_errors = array();
$cf_c_parse_step->invokeArgs( null, array( array( 'conditions' => '{oops' ), &$cf_c_parse_errors ) );
cf_test_assert( 'invalid JSON in the step conditions box is reported', 1 === count( $cf_c_parse_errors ) && false !== strpos( $cf_c_parse_errors[0], 'Invalid JSON in conditions.' ), wp_json_encode( $cf_c_parse_errors ) );

// Editor rule tester and runtime evaluator parity through the AJAX handler.
$cf_c_call_test_rule = function ( $rules_json, $nonce ) {
	$previous_post   = $_POST;
	$previous_req    = $_REQUEST;
	$previous_method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = array(
		'action' => 'checkflow_test_rule',
		'nonce'  => $nonce,
		'rules'  => $rules_json,
	);
	$_REQUEST = $_POST;
	add_filter( 'wp_doing_ajax', '__return_true' );
	$throw_handler = function () {
		return function ( $message = '', $title = '', $args = array() ) {
			throw new Cf_Test_Die( is_wp_error( $message ) ? $message->get_error_message() : wp_strip_all_tags( (string) $message ) );
		};
	};
	add_filter( 'wp_die_ajax_handler', $throw_handler );
	add_filter( 'wp_die_handler', $throw_handler );
	ob_start();
	try {
		Checkflow_Admin::test_rule();
	} catch ( Cf_Test_Die $die ) {
		$die->getMessage();
	}
	$output = (string) ob_get_clean();
	remove_filter( 'wp_doing_ajax', '__return_true' );
	remove_filter( 'wp_die_ajax_handler', $throw_handler );
	remove_filter( 'wp_die_handler', $throw_handler );
	$_POST = $previous_post;
	$_REQUEST = $previous_req;
	$_SERVER['REQUEST_METHOD'] = $previous_method;
	status_header( 200 );
	return json_decode( $output, true );
};
wp_set_current_user( 0 );
$cf_c_nonce0 = wp_create_nonce( 'checkflow_test_rule' );
$cf_c_denied = $cf_c_call_test_rule( wp_json_encode( array( 'all' => array( $cf_c_true ) ) ), $cf_c_nonce0 );
cf_test_assert( 'the rule tester refuses a user without manage_woocommerce', is_array( $cf_c_denied ) && empty( $cf_c_denied['success'] ) && false !== strpos( (string) $cf_c_denied['data']['message'], 'not allowed' ), wp_json_encode( $cf_c_denied ) );
wp_set_current_user( 1 );
$cf_c_nonce = wp_create_nonce( 'checkflow_test_rule' );
$cf_c_bad_nonce = $cf_c_call_test_rule( wp_json_encode( array( 'all' => array( $cf_c_true ) ) ), 'not-a-nonce' );
cf_test_assert( 'the rule tester rejects a bad nonce', is_array( $cf_c_bad_nonce ) && empty( $cf_c_bad_nonce['success'] ) && false !== strpos( (string) $cf_c_bad_nonce['data']['message'], 'expired' ), wp_json_encode( $cf_c_bad_nonce ) );
$cf_c_empty_rules = $cf_c_call_test_rule( '', $cf_c_nonce );
cf_test_assert( 'the rule tester asks for a rule first', is_array( $cf_c_empty_rules ) && empty( $cf_c_empty_rules['success'] ) && false !== strpos( (string) $cf_c_empty_rules['data']['message'], 'Add a rule first' ), wp_json_encode( $cf_c_empty_rules ) );
$cf_c_bad_json = $cf_c_call_test_rule( '{oops', $cf_c_nonce );
cf_test_assert( 'the rule tester reports invalid JSON', is_array( $cf_c_bad_json ) && empty( $cf_c_bad_json['success'] ) && false !== strpos( (string) $cf_c_bad_json['data']['message'], 'not valid JSON' ), wp_json_encode( $cf_c_bad_json ) );
$cf_c_bad_op = $cf_c_call_test_rule( wp_json_encode( array( 'all' => array( array( 'source' => 'cart.items_count', 'operator' => 'bogus', 'value' => '1' ) ) ) ), $cf_c_nonce );
cf_test_assert( 'the rule tester rejects an unknown operator', is_array( $cf_c_bad_op ) && empty( $cf_c_bad_op['success'] ) && false !== strpos( (string) $cf_c_bad_op['data']['message'], 'Unknown rule operator' ), wp_json_encode( $cf_c_bad_op ) );
$cf_c_bad_between = $cf_c_call_test_rule( wp_json_encode( array( 'all' => array( array( 'source' => 'cart.subtotal', 'operator' => 'between', 'value' => '10' ) ) ) ), $cf_c_nonce );
cf_test_assert( 'the rule tester rejects between with one value', is_array( $cf_c_bad_between ) && empty( $cf_c_bad_between['success'] ) && false !== strpos( (string) $cf_c_bad_between['data']['message'], 'two values' ), wp_json_encode( $cf_c_bad_between ) );

$cf_c_device    = (string) $cf_c_ctx['request']['device'];
$cf_c_match     = array( 'all' => array( array( 'source' => 'request.device', 'operator' => 'is', 'value' => $cf_c_device ) ) );
$cf_c_miss      = array( 'all' => array( array( 'source' => 'request.device', 'operator' => 'is', 'value' => 'device-that-never-exists' ) ) );
$cf_c_match_out = $cf_c_call_test_rule( wp_json_encode( $cf_c_match ), $cf_c_nonce );
$cf_c_miss_out  = $cf_c_call_test_rule( wp_json_encode( $cf_c_miss ), $cf_c_nonce );
cf_test_assert( 'the rule tester accepts the nonce field the editor sends and reports a match', is_array( $cf_c_match_out ) && ! empty( $cf_c_match_out['success'] ) && true === $cf_c_match_out['data']['matched'], wp_json_encode( $cf_c_match_out ) );
cf_test_assert( 'the rule tester reports a non-match', is_array( $cf_c_miss_out ) && ! empty( $cf_c_miss_out['success'] ) && false === $cf_c_miss_out['data']['matched'], wp_json_encode( $cf_c_miss_out ) );
cf_test_eq( 'the rule tester returns the runtime value of the source', isset( $cf_c_match_out['data']['values']['request.device'] ) ? $cf_c_match_out['data']['values']['request.device'] : null, $cf_c_device );
cf_test_assert( 'the rule tester and runtime evaluator agree on the same rules', Checkflow_Conditions::evaluate( $cf_c_match, $cf_c_ctx ) === $cf_c_match_out['data']['matched'] && Checkflow_Conditions::evaluate( $cf_c_miss, $cf_c_ctx ) === $cf_c_miss_out['data']['matched'] );
$cf_c_too_large = $cf_c_call_test_rule( str_repeat( 'a', 20001 ), $cf_c_nonce );
cf_test_assert( 'the rule tester refuses oversized rules', is_array( $cf_c_too_large ) && empty( $cf_c_too_large['success'] ) && false !== strpos( (string) $cf_c_too_large['data']['message'], 'too large' ), wp_json_encode( $cf_c_too_large ) );
$cf_c_nested_rule = array( 'any' => array( $cf_c_miss['all'][0], array( 'none' => array( array( 'source' => 'request.device', 'operator' => 'is', 'value' => 'device-that-never-exists' ) ) ) ) );
$cf_c_nested_out  = $cf_c_call_test_rule( wp_json_encode( $cf_c_nested_rule ), $cf_c_nonce );
cf_test_assert( 'the rule tester and runtime agree on nested any and none groups', is_array( $cf_c_nested_out ) && ! empty( $cf_c_nested_out['success'] ) && true === $cf_c_nested_out['data']['matched'] && Checkflow_Conditions::evaluate( $cf_c_nested_rule, $cf_c_ctx ) === $cf_c_nested_out['data']['matched'], wp_json_encode( $cf_c_nested_out ) );
wp_set_current_user( 0 );

// ---------------------------------------------------------------------------
// 86. P1.6 Capture: sanitization, GET/POST carry-over, session buckets and
// expiry, prefill rules, values and tokens.
// ---------------------------------------------------------------------------
$cf_cap_get_before    = $_GET;
$cf_cap_post_before   = $_POST;
$cf_cap_cookie_before = $_COOKIE;
$cf_cap_method_before = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$cf_cap_session       = function_exists( 'WC' ) && WC()->session ? WC()->session : null;
$cf_cap_session_before = $cf_cap_session ? $cf_cap_session->get( 'checkflow_data', null ) : null;
$cf_cap_times_before   = $cf_cap_session ? $cf_cap_session->get( Checkflow_Capture::TIME_KEY, null ) : null;

$cf_cap_in = array(
	'name'     => '<b>Alice</b>',
	'note'     => "line1\nline2",
	'flag_on'  => true,
	'flag_off' => false,
	'number'   => 42,
	'bad!key'  => 'keep',
	'empty'    => '',
	'skip_obj' => new stdClass(),
	'nested'   => array( 'a' => 'b', 'deep' => array( 'x' => array( 'too' => array( 'deep' => 1 ) ) ) ),
);
$cf_cap_clean = Checkflow_Capture::sanitize( $cf_cap_in );
cf_test_eq( 'sanitize strips HTML tags from a value', isset( $cf_cap_clean['name'] ) ? $cf_cap_clean['name'] : null, 'Alice' );
cf_test_eq( 'sanitize keeps newlines in a textarea value', isset( $cf_cap_clean['note'] ) ? $cf_cap_clean['note'] : null, "line1\nline2" );
cf_test_eq( 'sanitize turns a true boolean into 1', isset( $cf_cap_clean['flag_on'] ) ? $cf_cap_clean['flag_on'] : null, '1' );
cf_test_eq( 'sanitize turns a false boolean into 0', isset( $cf_cap_clean['flag_off'] ) ? $cf_cap_clean['flag_off'] : null, '0' );
cf_test_eq( 'sanitize casts a number to a string', isset( $cf_cap_clean['number'] ) ? $cf_cap_clean['number'] : null, '42' );
cf_test_eq( 'sanitize cleans a key to allowed characters', isset( $cf_cap_clean['badkey'] ) ? $cf_cap_clean['badkey'] : null, 'keep' );
cf_test_assert( 'sanitize keeps an empty submitted value', array_key_exists( 'empty', $cf_cap_clean ) && '' === $cf_cap_clean['empty'] );
cf_test_assert( 'sanitize skips an object value', ! isset( $cf_cap_clean['skip_obj'] ) );
cf_test_eq( 'sanitize keeps two levels of nesting', isset( $cf_cap_clean['nested']['a'] ) ? $cf_cap_clean['nested']['a'] : null, 'b' );
cf_test_assert( 'sanitize drops a value deeper than two levels', isset( $cf_cap_clean['nested']['deep']['x'] ) && array() === $cf_cap_clean['nested']['deep']['x'], wp_json_encode( $cf_cap_clean['nested'] ) );
$cf_cap_long = Checkflow_Capture::sanitize( array( 'long' => str_repeat( 'a', 1500 ) ) );
cf_test_eq( 'sanitize truncates a long value to 1000 characters', strlen( $cf_cap_long['long'] ), 1000 );
$cf_cap_many_input = array();
for ( $i = 0; $i < 70; $i++ ) {
	$cf_cap_many_input[ 'k' . $i ] = 'v' . $i;
}
$cf_cap_many = Checkflow_Capture::sanitize( $cf_cap_many_input );
cf_test_eq( 'sanitize caps the number of keys at 60', count( $cf_cap_many ), 60 );
cf_test_assert( 'sanitize returns an empty array for non-array input or an over-deep call', array() === Checkflow_Capture::sanitize( 'not-array' ) && array() === Checkflow_Capture::sanitize( array(), 99 ) );
$cf_cap_slash = Checkflow_Capture::sanitize( array( 'path' => wp_slash( 'a\\b' ) ) );
cf_test_eq( 'sanitize removes WordPress slashes once and keeps a literal backslash', isset( $cf_cap_slash['path'] ) ? $cf_cap_slash['path'] : null, 'a\\b' );

$_GET = array(
	'cf_funnel'        => 'slug',
	'cf_step'          => 'lead',
	'cf_from'          => 'landing',
	'cf_method'        => 'get',
	'cf_preview'       => '1',
	'cf_debug'         => '1',
	'cf_skip'          => '2',
	'cf_variant'       => '3',
	'cf_notice'        => 'ok',
	'cf_offer'         => '9',
	'cf_do'            => 'accept',
	'cf_order'         => '12',
	'cf_resume'        => '4',
	'cf_refresh'       => '1',
	'_wpnonce'         => 'n',
	'_wp_http_referer' => 'r',
	'action'           => 'a',
	'name'             => '<b>Bob</b>',
	'plan'             => 'pro',
	'empty'            => '',
	'cf_user_field'    => 'keep me',
);
$_POST = array( 'other' => 'post-only' );
$_SERVER['REQUEST_METHOD'] = 'GET';
$cf_cap_get_data = Checkflow_Capture::request_data();
cf_test_assert( 'request_data reads GET and cleans the value', isset( $cf_cap_get_data['name'], $cf_cap_get_data['plan'] ) && 'Bob' === $cf_cap_get_data['name'] && 'pro' === $cf_cap_get_data['plan'], wp_json_encode( $cf_cap_get_data ) );
cf_test_assert( 'request_data drops Checkflow and WordPress control parameters', ! isset( $cf_cap_get_data['cf_funnel'], $cf_cap_get_data['cf_step'], $cf_cap_get_data['cf_from'], $cf_cap_get_data['cf_method'], $cf_cap_get_data['cf_preview'], $cf_cap_get_data['cf_debug'], $cf_cap_get_data['cf_skip'], $cf_cap_get_data['cf_variant'], $cf_cap_get_data['cf_notice'], $cf_cap_get_data['cf_offer'], $cf_cap_get_data['cf_do'], $cf_cap_get_data['cf_order'], $cf_cap_get_data['cf_resume'], $cf_cap_get_data['cf_refresh'], $cf_cap_get_data['_wpnonce'], $cf_cap_get_data['_wp_http_referer'], $cf_cap_get_data['action'], $cf_cap_get_data['other'] ) );
cf_test_eq( 'request_data keeps a user field that starts with cf_', isset( $cf_cap_get_data['cf_user_field'] ) ? $cf_cap_get_data['cf_user_field'] : null, 'keep me' );
cf_test_assert( 'request_data keeps an empty field', array_key_exists( 'empty', $cf_cap_get_data ) && '' === $cf_cap_get_data['empty'] );
$_POST = array( 'cf_from' => 'lead', 'cf_debug' => '1', '_cf_token' => 'tok', '_cf_nonce' => 'n', '_cf_hp' => 'x', 'company' => 'Acme <i>Inc</i>', 'plan' => 'team' );
$_SERVER['REQUEST_METHOD'] = 'POST';
$cf_cap_post_data = Checkflow_Capture::request_data();
cf_test_assert( 'request_data reads POST on a POST request', isset( $cf_cap_post_data['company'], $cf_cap_post_data['plan'] ) && 'Acme Inc' === $cf_cap_post_data['company'] && 'team' === $cf_cap_post_data['plan'], wp_json_encode( $cf_cap_post_data ) );
cf_test_assert( 'request_data drops POST control and form guard fields', ! isset( $cf_cap_post_data['name'], $cf_cap_post_data['cf_from'], $cf_cap_post_data['cf_debug'], $cf_cap_post_data['_cf_token'], $cf_cap_post_data['_cf_nonce'], $cf_cap_post_data['_cf_hp'] ) );
$_SERVER['REQUEST_METHOD'] = 'GET';

if ( $cf_cap_session ) {
	$cf_cap_session->set( 'checkflow_data', array() );
	$cf_cap_session->set( Checkflow_Capture::TIME_KEY, array() );
	Checkflow_Capture::remember( 'step-empty-key', array() );
	Checkflow_Capture::remember( '', array( 'a' => 'b' ) );
	cf_test_assert( 'remember ignores an empty step key and empty data', array() === Checkflow_Capture::session_data() );
	for ( $i = 1; $i <= 13; $i++ ) {
		Checkflow_Capture::remember( 'step-' . $i, array( 'field' => 'value-' . $i ) );
	}
	$cf_cap_stored = Checkflow_Capture::session_data();
	cf_test_eq( 'the session keeps at most 12 step buckets', count( $cf_cap_stored ), 12 );
	cf_test_assert( 'the oldest step bucket is dropped at the limit', ! isset( $cf_cap_stored['step-1'] ) && isset( $cf_cap_stored['step-2'], $cf_cap_stored['step-13'] ), wp_json_encode( array_keys( $cf_cap_stored ) ) );
	$cf_cap_stored_at = (array) $cf_cap_session->get( Checkflow_Capture::TIME_KEY, array() );
	cf_test_assert( 'the session timestamp map drops trimmed buckets with them', ! isset( $cf_cap_stored_at['step-1'] ) && isset( $cf_cap_stored_at['step-2'], $cf_cap_stored_at['step-13'] ), wp_json_encode( array_keys( $cf_cap_stored_at ) ) );
	Checkflow_Capture::remember( 'step-5', array( 'field' => 'updated' ) );
	$cf_cap_stored = Checkflow_Capture::session_data();
	cf_test_eq( 'updating a step bucket makes it the newest', array_key_last( $cf_cap_stored ), 'step-5' );
	cf_test_eq( 'remembered returns the updated bucket', Checkflow_Capture::remembered( 'step-5' ), array( 'field' => 'updated' ) );
	cf_test_eq( 'remembered returns an empty array for an unknown step', Checkflow_Capture::remembered( 'step-unknown' ), array() );
	Checkflow_Capture::remember( 'Step Key!', array( 'field' => 'keyed' ) );
	cf_test_eq( 'remember and remembered clean the step key the same way', Checkflow_Capture::remembered( 'Step Key!' ), array( 'field' => 'keyed' ) );
	$cf_cap_session->set( 'checkflow_data', array( 'bad' => 'not-an-array', 'good' => array( 'plan' => 'pro' ) ) );
	$cf_cap_mixed = Checkflow_Capture::session_data();
	cf_test_assert( 'session_data skips a non-array bucket', array( 'good' ) === array_keys( $cf_cap_mixed ) && array( 'plan' => 'pro' ) === $cf_cap_mixed['good'], wp_json_encode( $cf_cap_mixed ) );

	$cf_cap_session->set( 'checkflow_data', array() );
	$cf_cap_session->set( Checkflow_Capture::TIME_KEY, array() );
	Checkflow_Capture::remember( 'step-fresh', array( 'field' => 'fresh' ) );
	Checkflow_Capture::remember( 'step-stale', array( 'field' => 'stale' ) );
	$cf_cap_at = (array) $cf_cap_session->get( Checkflow_Capture::TIME_KEY, array() );
	$cf_cap_at['step-stale'] = time() - Checkflow_Capture::DATA_TTL - 1;
	$cf_cap_session->set( Checkflow_Capture::TIME_KEY, $cf_cap_at );
	$cf_cap_live = Checkflow_Capture::session_data();
	cf_test_assert( 'session_data drops an expired step bucket', isset( $cf_cap_live['step-fresh'] ) && ! isset( $cf_cap_live['step-stale'] ), wp_json_encode( array_keys( $cf_cap_live ) ) );
	cf_test_eq( 'remembered drops an expired step bucket', array(), Checkflow_Capture::remembered( 'step-stale' ) );
	$cf_cap_expiry_step           = new Checkflow_Step();
	$cf_cap_expiry_step->key      = 'capture-expiry';
	$cf_cap_expiry_step->settings = array( 'prefill' => array( array( 'source' => 'session', 'key' => 'field', 'target' => '#expiry' ) ) );
	$cf_cap_expiry_rows = Checkflow_Capture::prefill_rows( $cf_cap_expiry_step );
	cf_test_eq( 'prefill skips an expired bucket and reads a live one', isset( $cf_cap_expiry_rows[0]['value'] ) ? $cf_cap_expiry_rows[0]['value'] : null, 'fresh' );
	Checkflow_Capture::remember( 'step-after', array( 'field' => 'after' ) );
	$cf_cap_raw    = (array) $cf_cap_session->get( 'checkflow_data', array() );
	$cf_cap_raw_at = (array) $cf_cap_session->get( Checkflow_Capture::TIME_KEY, array() );
	cf_test_assert( 'remember removes an expired bucket and its timestamp from storage', ! isset( $cf_cap_raw['step-stale'] ) && ! isset( $cf_cap_raw_at['step-stale'] ) && isset( $cf_cap_raw['step-fresh'], $cf_cap_raw['step-after'] ), wp_json_encode( array_keys( $cf_cap_raw ) ) );
	$cf_cap_session->set( 'checkflow_data', array( 'legacy' => array( 'field' => 'legacy' ) ) );
	$cf_cap_session->set( Checkflow_Capture::TIME_KEY, array() );
	cf_test_eq( 'a bucket without a timestamp stays readable', array( 'field' => 'legacy' ), Checkflow_Capture::remembered( 'legacy' ) );

	$cf_cap_session->set( 'checkflow_data', array() );
	$cf_cap_session->set( Checkflow_Capture::TIME_KEY, array() );
	Checkflow_Capture::remember( 'step-old', array( 'plan' => 'old', 'shared' => 'from-old', 'path' => 'a\\b' ) );
	Checkflow_Capture::remember( 'step-new', array( 'plan' => 'new', 'shared' => 'from-new' ) );
	Checkflow_Capture::remember( 'lead', array( 'plan' => 'current', 'company' => 'Session Co' ) );

	$cf_cap_step             = new Checkflow_Step();
	$cf_cap_step->key        = 'capture-step';
	$cf_cap_step->settings   = array(
		'prefill' => array(
			array( 'source' => 'query', 'key' => 'cf_name', 'target' => 'email' ),
			array( 'source' => 'query', 'key' => 'cf_name', 'target' => 'email' ),
			array( 'source' => 'post', 'key' => 'company', 'target' => 'input[name="company"]' ),
			array( 'source' => 'cookie', 'key' => 'ref_code', 'target' => '#referral' ),
			array( 'source' => 'session', 'key' => 'plan', 'target' => '[name="plan"]' ),
			array( 'source' => 'session', 'key' => 'shared', 'target' => '#shared' ),
			array( 'source' => 'session', 'key' => 'path', 'target' => '#path' ),
			array( 'source' => 'query', 'key' => 'empty_value', 'target' => '#empty' ),
			array( 'source' => 'query', 'key' => 'missing_value', 'target' => '#missing' ),
			array( 'source' => 'evil', 'key' => 'cf_name', 'target' => '#fallback' ),
			array( 'source' => 'query', 'key' => 'no_target' ),
			array( 'source' => 'query', 'target' => '#no_key' ),
			array( 'source' => 'query', 'key' => 'cf_path_q', 'target' => '#pathq' ),
			array( 'source' => 'post', 'key' => 'cf_path_p', 'target' => '#pathp' ),
			array( 'source' => 'cookie', 'key' => 'cf_path_c', 'target' => '#pathc' ),
		),
	);
	$_GET    = array( 'cf_name' => '  <b>Alice</b>  ', 'empty_value' => '', 'cf_path_q' => wp_slash( 'a\\b' ) );
	$_POST   = array( 'company' => 'Acme <i>Inc</i>', 'cf_path_p' => wp_slash( 'a\\b' ) );
	$_COOKIE = array( 'ref_code' => 'FRIEND10', 'cf_path_c' => wp_slash( 'a\\b' ) );
	$cf_cap_rules = Checkflow_Capture::rules( $cf_cap_step );
	cf_test_eq( 'rules keeps valid prefill rows and skips incomplete ones', count( $cf_cap_rules ), 13 );
	cf_test_eq( 'an unknown prefill source falls back to query', isset( $cf_cap_rules[9]['source'] ) ? $cf_cap_rules[9]['source'] : null, 'query' );
	$cf_cap_rows = Checkflow_Capture::prefill_rows( $cf_cap_step );
	$cf_cap_by_target = array();
	$cf_cap_email_rows = 0;
	foreach ( $cf_cap_rows as $cf_cap_row ) {
		$cf_cap_by_target[ $cf_cap_row['target'] ] = $cf_cap_row['value'];
		if ( 'email' === $cf_cap_row['target'] ) {
			$cf_cap_email_rows++;
		}
	}
	cf_test_eq( 'prefill resolves a query value and strips its tags', isset( $cf_cap_by_target['email'] ) ? $cf_cap_by_target['email'] : null, 'Alice' );
	cf_test_eq( 'prefill resolves a POST value into its selector', isset( $cf_cap_by_target['input[name="company"]'] ) ? $cf_cap_by_target['input[name="company"]'] : null, 'Acme Inc' );
	cf_test_eq( 'prefill resolves a cookie value', isset( $cf_cap_by_target['#referral'] ) ? $cf_cap_by_target['#referral'] : null, 'FRIEND10' );
	cf_test_eq( 'prefill reads the current step session value', isset( $cf_cap_by_target['[name="plan"]'] ) ? $cf_cap_by_target['[name="plan"]'] : null, 'current' );
	cf_test_eq( 'prefill reads a key shared by two steps from the newest bucket', isset( $cf_cap_by_target['#shared'] ) ? $cf_cap_by_target['#shared'] : null, 'from-new' );
	cf_test_eq( 'prefill keeps a literal backslash in a session value', isset( $cf_cap_by_target['#path'] ) ? $cf_cap_by_target['#path'] : null, 'a\\b' );
	cf_test_eq( 'prefill keeps a literal backslash in a query value', isset( $cf_cap_by_target['#pathq'] ) ? $cf_cap_by_target['#pathq'] : null, 'a\\b' );
	cf_test_eq( 'prefill keeps a literal backslash in a POST value', isset( $cf_cap_by_target['#pathp'] ) ? $cf_cap_by_target['#pathp'] : null, 'a\\b' );
	cf_test_eq( 'prefill keeps a literal backslash in a cookie value', isset( $cf_cap_by_target['#pathc'] ) ? $cf_cap_by_target['#pathc'] : null, 'a\\b' );
	cf_test_eq( 'prefill falls back to query for an unknown source', isset( $cf_cap_by_target['#fallback'] ) ? $cf_cap_by_target['#fallback'] : null, 'Alice' );
	cf_test_assert( 'prefill skips empty and missing values and incomplete rules', ! isset( $cf_cap_by_target['#empty'], $cf_cap_by_target['#missing'], $cf_cap_by_target['#no_key'] ) );
	cf_test_eq( 'a duplicated prefill target is filled once', $cf_cap_email_rows, 1 );
	cf_test_eq( 'value_for matches a field name', Checkflow_Capture::value_for( $cf_cap_rows, 'email' ), 'Alice' );
	cf_test_eq( 'value_for matches an input selector', Checkflow_Capture::value_for( $cf_cap_rows, 'company' ), 'Acme Inc' );
	cf_test_eq( 'value_for matches a hash selector', Checkflow_Capture::value_for( $cf_cap_rows, 'referral' ), 'FRIEND10' );
	cf_test_eq( 'value_for returns empty for an unknown field', Checkflow_Capture::value_for( $cf_cap_rows, 'unknown' ), '' );
	$cf_cap_shape_rows = array(
		array( 'target' => 'textarea[name="bio"]', 'value' => 'Bio text' ),
		array( 'target' => 'select[name="plan"]', 'value' => 'Pro' ),
		array( 'target' => '[name="choice"]', 'value' => 'A' ),
		array( 'target' => '#checkflow-field-note', 'value' => 'Note' ),
		array( 'target' => 'input[name="broken"]' ),
	);
	cf_test_eq( 'value_for matches a textarea selector', Checkflow_Capture::value_for( $cf_cap_shape_rows, 'bio' ), 'Bio text' );
	cf_test_eq( 'value_for matches a select selector', Checkflow_Capture::value_for( $cf_cap_shape_rows, 'plan' ), 'Pro' );
	cf_test_eq( 'value_for matches a generic name selector', Checkflow_Capture::value_for( $cf_cap_shape_rows, 'choice' ), 'A' );
	cf_test_eq( 'value_for matches a generated field id', Checkflow_Capture::value_for( $cf_cap_shape_rows, 'note' ), 'Note' );

	Checkflow_Capture::remember( 'capture-blank', array( 'shared' => '' ) );
	$cf_cap_blank_step           = new Checkflow_Step();
	$cf_cap_blank_step->key      = 'capture-blank';
	$cf_cap_blank_step->settings = array( 'prefill' => array( array( 'source' => 'session', 'key' => 'shared', 'target' => '#shared' ) ) );
	cf_test_assert( 'an empty answer on the current step overrides an older step value', array() === Checkflow_Capture::prefill_rows( $cf_cap_blank_step ) );
	$cf_cap_dup_step           = new Checkflow_Step();
	$cf_cap_dup_step->key      = 'capture-dup';
	$cf_cap_dup_step->settings = array(
		'prefill' => array(
			array( 'source' => 'query', 'key' => 'empty_value', 'target' => '#email2' ),
			array( 'source' => 'query', 'key' => 'cf_name', 'target' => '#email2' ),
		),
	);
	$_GET = array( 'empty_value' => '', 'cf_name' => 'Fallback <b>Name</b>' );
	$cf_cap_dup_rows = Checkflow_Capture::prefill_rows( $cf_cap_dup_step );
	cf_test_assert( 'a duplicate target falls through to the next rule when the first is empty', 1 === count( $cf_cap_dup_rows ) && 'Fallback Name' === $cf_cap_dup_rows[0]['value'], wp_json_encode( $cf_cap_dup_rows ) );
	$cf_cap_bad_rules_step           = new Checkflow_Step();
	$cf_cap_bad_rules_step->key      = 'capture-bad-rules';
	$cf_cap_bad_rules_step->settings = array(
		'prefill' => array(
			array( 'source' => array( 'bad' ), 'key' => 'x', 'target' => '#x' ),
			array( 'source' => 'query', 'key' => array( 'bad' ), 'target' => '#y' ),
			array( 'source' => 'query', 'key' => 'x', 'target' => array( 'bad' ) ),
			array( 'source' => 'query', 'key' => 'cf_name', 'target' => '#good' ),
		),
	);
	$cf_cap_bad_rules_rows = Checkflow_Capture::rules( $cf_cap_bad_rules_step );
	cf_test_eq( 'rules skips a malformed source, key or target without an error', 1, count( $cf_cap_bad_rules_rows ) );
	$cf_cap_bad_rows = Checkflow_Capture::prefill_rows( $cf_cap_bad_rules_step );
	cf_test_eq( 'prefill still fills the valid rule beside malformed ones', isset( $cf_cap_bad_rows[0]['value'] ) ? $cf_cap_bad_rows[0]['value'] : null, 'Fallback Name' );

	$cf_cap_xss_step           = new Checkflow_Step();
	$cf_cap_xss_step->key      = 'capture-xss';
	$cf_cap_xss_step->settings = array( 'prefill' => array( array( 'source' => 'query', 'key' => 'xss', 'target' => '#x' ) ) );
	$_GET = array( 'xss' => 'Hello <img src=x onerror=alert(1)>' );
	$cf_cap_xss_rows = Checkflow_Capture::prefill_rows( $cf_cap_xss_step );
	$cf_cap_xss_value = isset( $cf_cap_xss_rows[0]['value'] ) ? $cf_cap_xss_rows[0]['value'] : '';
	cf_test_assert( 'a prefill value never contains an HTML tag', false === strpos( $cf_cap_xss_value, '<' ) && false !== strpos( $cf_cap_xss_value, 'Hello' ), $cf_cap_xss_value );

	$cf_cap_fallback_step           = new Checkflow_Step();
	$cf_cap_fallback_step->key      = 'capture-q';
	$cf_cap_fallback_step->settings = array( 'prefill' => array( array( 'source' => 'query', 'key' => 'tags', 'target' => '#tags' ) ) );
	$_GET = array( 'tags' => array( 'a', 'b', '<b>c</b>' ) );
	$cf_cap_tag_rows = Checkflow_Capture::prefill_rows( $cf_cap_fallback_step );
	cf_test_eq( 'prefill joins an array value and cleans each entry', isset( $cf_cap_tag_rows[0]['value'] ) ? $cf_cap_tag_rows[0]['value'] : null, 'a, b, c' );

	$cf_cap_many_step           = new Checkflow_Step();
	$cf_cap_many_step->key      = 'capture-many';
	$cf_cap_many_rules          = array();
	$_GET                       = array();
	for ( $i = 0; $i < 45; $i++ ) {
		$cf_cap_many_rules[] = array( 'source' => 'query', 'key' => 'f' . $i, 'target' => '#t' . $i );
		$_GET[ 'f' . $i ]    = 'v' . $i;
	}
	$cf_cap_many_step->settings = array( 'prefill' => $cf_cap_many_rules );
	cf_test_eq( 'prefill returns at most 40 rows', count( Checkflow_Capture::prefill_rows( $cf_cap_many_step ) ), 40 );
} else {
	cf_test_assert( 'a WooCommerce session is available for the capture tests', false );
}

$cf_cap_token_data = array(
	'order'  => array( 'id' => 123 ),
	'tags'   => array( 'a', 'b' ),
	'nested' => array( 'deep' => array( 'value' => 'yes' ) ),
	'obj'    => new stdClass(),
	'zero'   => 0,
	'flag'   => false,
	'blank'  => '',
	'a.b'    => 'direct',
	'a'      => array( 'b' => 'nested' ),
);
cf_test_eq( 'string_for_token reads a dot path', Checkflow_Capture::string_for_token( $cf_cap_token_data, 'order.id' ), '123' );
cf_test_eq( 'string_for_token joins an array value', Checkflow_Capture::string_for_token( $cf_cap_token_data, 'tags' ), 'a, b' );
cf_test_eq( 'string_for_token reads a deep dot path', Checkflow_Capture::string_for_token( $cf_cap_token_data, 'nested.deep.value' ), 'yes' );
cf_test_eq( 'string_for_token prefers a literal dotted key', Checkflow_Capture::string_for_token( $cf_cap_token_data, 'a.b' ), 'direct' );
cf_test_eq( 'string_for_token returns empty for a missing and an object value', Checkflow_Capture::string_for_token( $cf_cap_token_data, 'missing' ), '' );
cf_test_eq( 'string_for_token returns empty for an object value too', Checkflow_Capture::string_for_token( $cf_cap_token_data, 'obj' ), '' );
cf_test_eq( 'string_for_token keeps a zero value', Checkflow_Capture::string_for_token( $cf_cap_token_data, 'zero' ), '0' );
cf_test_eq( 'string_for_token returns empty for false and an empty string', '', Checkflow_Capture::string_for_token( $cf_cap_token_data, 'flag' ) . Checkflow_Capture::string_for_token( $cf_cap_token_data, 'blank' ) );

if ( $cf_cap_session ) {
	$cf_cap_session->set( 'checkflow_data', is_array( $cf_cap_session_before ) ? $cf_cap_session_before : array() );
	$cf_cap_session->set( Checkflow_Capture::TIME_KEY, is_array( $cf_cap_times_before ) ? $cf_cap_times_before : array() );
}
$_GET    = $cf_cap_get_before;
$_POST   = $cf_cap_post_before;
$_COOKIE = $cf_cap_cookie_before;
$_SERVER['REQUEST_METHOD'] = $cf_cap_method_before;

// ---------------------------------------------------------------------------
// 87. P1.7 Forms: render, required fields, nonce, submit target, buttons,
// error states, spam and duplicate guards.
// ---------------------------------------------------------------------------
$cf_forms_get_before    = $_GET;
$cf_forms_post_before   = $_POST;
$cf_forms_cookie_before = $_COOKIE;
$cf_forms_method_before = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$cf_forms_session       = function_exists( 'WC' ) && WC()->session ? WC()->session : null;
$cf_forms_data_before   = $cf_forms_session ? $cf_forms_session->get( 'checkflow_data', null ) : null;
$cf_forms_flash_before  = $cf_forms_session ? $cf_forms_session->get( 'checkflow_form_flash', null ) : null;
$cf_forms_seen_before   = $cf_forms_session ? $cf_forms_session->get( 'checkflow_form_seen', null ) : null;
if ( $cf_forms_session ) {
	$cf_forms_session->set( 'checkflow_data', array() );
	$cf_forms_session->set( 'checkflow_form_flash', array() );
	$cf_forms_session->set( 'checkflow_form_seen', array() );
}
$_GET    = array();
$_POST   = array();
$_COOKIE = array();
$_SERVER['REQUEST_METHOD'] = 'GET';

$cf_forms_slug = 'harness-forms-' . wp_rand( 10000, 99999 );
$cf_forms_id   = Checkflow_Repository::save(
	array(
		'name'     => 'Harness forms ' . wp_rand( 100, 999 ),
		'slug'     => $cf_forms_slug,
		'status'   => 'active',
		'priority' => 5,
		'settings' => array(),
	)
);
$cf_forms_page = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_title'  => 'Harness form receipt ' . wp_rand( 100, 999 ),
	)
);
$cf_forms_fields = array(
	array( 'name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => 1 ),
	array( 'name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => 1, 'default' => 'Guest' ),
	array( 'name' => 'plan', 'label' => 'Plan', 'type' => 'select', 'options' => 'Basic, Pro', 'required' => 1 ),
	array( 'name' => 'agree', 'label' => 'I agree', 'type' => 'checkbox', 'required' => 1 ),
	array( 'name' => 'website', 'label' => 'Website', 'type' => 'url' ),
	array( 'name' => 'age', 'label' => 'Age', 'type' => 'number' ),
	array( 'name' => 'start', 'label' => 'Start', 'type' => 'date' ),
	array( 'name' => 'bio', 'label' => 'Bio', 'type' => 'textarea', 'placeholder' => 'Tell "us"' ),
	array( 'name' => 'secret', 'label' => 'Secret', 'type' => 'hidden', 'default' => 'hidden-default' ),
	array( 'name' => 'choices', 'label' => 'Choices', 'type' => 'radio', 'options' => array( array( 'value' => 'a', 'label' => 'Alpha' ), array( 'value' => 'b', 'label' => 'Beta' ) ), 'required' => 1 ),
	array( 'name' => 'notes', 'label' => 'Notes', 'type' => 'text', 'required' => 1, 'show_if' => array( 'source' => 'field.plan', 'operator' => 'is', 'value' => 'Pro' ) ),
	array( 'name' => 'bad!name', 'label' => 'Bad key', 'type' => 'text' ),
	array( 'name' => 'email', 'label' => 'Duplicate', 'type' => 'text' ),
	array( 'label' => 'No name', 'type' => 'text' ),
	array( 'name' => 'weird', 'label' => 'Weird', 'type' => 'unknown' ),
	array( 'name' => 'nick', 'type' => 'text' ),
);
$cf_forms_steps = array(
	array(
		'key'      => 'lead',
		'type'     => 'landing',
		'title'    => 'Lead',
		'settings' => array(
			'form_fields' => $cf_forms_fields,
			'prefill'     => array( array( 'source' => 'query', 'key' => 'lead_email', 'target' => 'email' ) ),
			'button'      => array( 'label' => 'Send me the guide', 'method' => 'post' ),
			'branches'    => array(
				array(
					'label'          => 'Pro lead',
					'rules'          => array( array( 'source' => 'data.plan', 'operator' => 'is', 'value' => 'Pro' ) ),
					'notify_email'   => 'leads@example.com',
					'notify_subject' => 'Lead {{data.name}}',
					'notify_body'    => 'Email: {{data.email}}',
					'redirect_step'  => 'final',
				),
			),
		),
		'variants' => array(),
	),
	array( 'key' => 'thanks', 'type' => 'custom', 'title' => 'Thanks', 'page_id' => $cf_forms_page && ! is_wp_error( $cf_forms_page ) ? $cf_forms_page : 0, 'settings' => array(), 'variants' => array() ),
	array( 'key' => 'final', 'type' => 'custom', 'title' => 'Final', 'settings' => array(), 'variants' => array() ),
);
Checkflow_Repository::save_steps( $cf_forms_id, $cf_forms_steps );
Checkflow_Repository::flush_cache();
$cf_forms_funnel = Checkflow_Repository::get_by_slug( $cf_forms_slug );
$cf_forms_lead   = $cf_forms_funnel ? $cf_forms_funnel->step( 'lead' ) : null;
$cf_forms_thanks = $cf_forms_funnel ? $cf_forms_funnel->step( 'thanks' ) : null;
$cf_forms_final  = $cf_forms_funnel ? $cf_forms_funnel->step( 'final' ) : null;
cf_test_assert( 'the form test funnel has a lead, thanks and final step', $cf_forms_lead && $cf_forms_thanks && $cf_forms_final );

$cf_forms_set = function ( $slug, $step ) use ( $cf_reset_resolver ) {
	$cf_reset_resolver();
	set_query_var( 'cf_funnel', $slug );
	set_query_var( 'cf_step', $step );
	Checkflow_Resolver::resolve();
};

$cf_forms_fields_norm = Checkflow_Forms::fields( $cf_forms_lead );
cf_test_eq( 'fields keeps the valid unique form fields', count( $cf_forms_fields_norm ), 14 );
$cf_forms_names = wp_list_pluck( $cf_forms_fields_norm, 'name' );
cf_test_assert( 'fields skips a duplicate name and a nameless row', 1 === count( array_keys( $cf_forms_names, 'email', true ) ) && ! in_array( '', $cf_forms_names, true ), wp_json_encode( $cf_forms_names ) );
cf_test_assert( 'fields cleans the key and defaults an unknown type to text', in_array( 'badname', $cf_forms_names, true ) && 'text' === $cf_forms_fields_norm[12]['type'] && 'weird' === $cf_forms_fields_norm[12]['name'], wp_json_encode( $cf_forms_fields_norm[12] ) );
cf_test_eq( 'a field without a label uses its name', isset( $cf_forms_fields_norm[13]['label'] ) ? $cf_forms_fields_norm[13]['label'] : '', 'nick' );
cf_test_eq( 'options cap a long list at 40', count( Checkflow_Forms::options( implode( "\n", array_map( function ( $i ) { return 'opt' . $i; }, range( 1, 50 ) ) ) ) ), 40 );
$cf_forms_pipe_options = Checkflow_Forms::options( "Alpha|a\nBeta|b\nPlain" );
cf_test_assert( 'options accepts Label|value pairs and plain labels', array( array( 'value' => 'a', 'label' => 'Alpha' ), array( 'value' => 'b', 'label' => 'Beta' ), array( 'value' => 'Plain', 'label' => 'Plain' ) ) === $cf_forms_pipe_options, wp_json_encode( $cf_forms_pipe_options ) );
$cf_forms_field_row = new ReflectionMethod( 'Checkflow_Admin', 'form_field_row' );
$cf_forms_field_row->setAccessible( true );
ob_start();
$cf_forms_field_row->invoke( null, 0, array( 'name' => 'choices', 'type' => 'radio', 'options' => array( array( 'value' => 'a', 'label' => 'Alpha' ), array( 'value' => 'b', 'label' => 'Beta' ) ) ) );
$cf_forms_field_html = (string) ob_get_clean();
$cf_forms_rendered_value = '';
if ( preg_match( '/name="[^"]*\[options\]" value="([^"]*)"/', $cf_forms_field_html, $cf_forms_options_match ) ) {
	$cf_forms_rendered_value = html_entity_decode( $cf_forms_options_match[1], ENT_QUOTES, 'UTF-8' );
}
cf_test_assert( 'the admin field row renders array options as comma-separated Label|value pairs', 'Alpha|a, Beta|b' === $cf_forms_rendered_value, $cf_forms_field_html );
$cf_forms_comma_options = Checkflow_Forms::options( $cf_forms_rendered_value );
cf_test_assert(
	'the rendered comma-separated options parse back to the same values and labels',
	array( array( 'value' => 'a', 'label' => 'Alpha' ), array( 'value' => 'b', 'label' => 'Beta' ) ) === $cf_forms_comma_options,
	wp_json_encode( $cf_forms_comma_options )
);
cf_test_assert(
	'options still accepts Label|value pairs and plain labels in a comma list',
	array( array( 'value' => 'a', 'label' => 'Alpha' ), array( 'value' => 'b', 'label' => 'Beta' ), array( 'value' => 'Plain', 'label' => 'Plain' ) ) === Checkflow_Forms::options( 'Alpha|a, Beta|b, Plain' )
);
cf_test_assert( 'show_if refuses an unknown operator', array() === Checkflow_Forms::show_if( array( 'source' => 'field.plan', 'operator' => 'bogus' ) ) );
$cf_forms_conditions = Checkflow_Forms::conditions( $cf_forms_lead );
cf_test_assert( 'conditions returns only fields with a show_if rule', array( 'notes' ) === array_keys( $cf_forms_conditions ) && 'field.plan' === $cf_forms_conditions['notes']['source'], wp_json_encode( $cf_forms_conditions ) );

$_GET = array( 'lead_email' => '  <b>prefilled@example.com</b>  ', 'plan' => 'Pro' );
$cf_forms_html = Checkflow_Forms::render( $cf_forms_lead );
$cf_forms_next = $cf_forms_thanks ? $cf_forms_thanks->url() : '';
cf_test_assert( 'the form posts to the next step', false !== strpos( $cf_forms_html, 'method="post"' ) && false !== strpos( $cf_forms_html, 'action="' . esc_url( $cf_forms_next ) . '"' ) && false !== strpos( $cf_forms_html, 'data-checkflow-form' ), substr( $cf_forms_html, 0, 300 ) );
cf_test_assert( 'the form marks its source step', false !== strpos( $cf_forms_html, 'name="cf_from" value="lead"' ) );
cf_test_assert( 'the form renders the honeypot field for bots', false !== strpos( $cf_forms_html, 'name="_cf_hp"' ) && false !== strpos( $cf_forms_html, 'checkflow-form__hp' ) && false !== strpos( $cf_forms_html, 'Leave this field empty' ) );
$cf_forms_token_match = array();
$cf_forms_nonce_match = array();
preg_match( '/name="_cf_token" value="([^"]+)"/', $cf_forms_html, $cf_forms_token_match );
preg_match( '/name="_cf_nonce" value="([^"]+)"/', $cf_forms_html, $cf_forms_nonce_match );
$cf_forms_render_token = isset( $cf_forms_token_match[1] ) ? $cf_forms_token_match[1] : '';
$cf_forms_render_nonce = isset( $cf_forms_nonce_match[1] ) ? $cf_forms_nonce_match[1] : '';
cf_test_assert( 'the form renders a handoff token and nonce', 20 === strlen( $cf_forms_render_token ) && '' !== $cf_forms_render_nonce );
cf_test_assert( 'the rendered token and nonce verify for the step', Checkflow_Forms::verify( $cf_forms_lead, $cf_forms_render_token, $cf_forms_render_nonce ) );
cf_test_assert( 'the nonce does not verify for another step or token', ! Checkflow_Forms::verify( $cf_forms_thanks, $cf_forms_render_token, $cf_forms_render_nonce ) && ! Checkflow_Forms::verify( $cf_forms_lead, 'othertoken', $cf_forms_render_nonce ) && ! Checkflow_Forms::verify( $cf_forms_lead, '', '' ) );
cf_test_assert( 'required fields render the required attribute', false !== strpos( $cf_forms_html, 'id="checkflow-field-email"' ) && preg_match( '/<input type="email"[^>]*required[^>]*>/', $cf_forms_html ), substr( $cf_forms_html, 0, 500 ) );
cf_test_assert( 'a required checkbox renders the required attribute', (bool) preg_match( '/<input type="checkbox"[^>]*name="agree"[^>]*required[^>]*>/', $cf_forms_html ) );
cf_test_assert( 'a select starts with an empty choice even when required', false !== strpos( $cf_forms_html, '<option value="">— Select —</option>' ) );
cf_test_assert( 'the form escapes a placeholder with quotes', false !== strpos( $cf_forms_html, 'placeholder="Tell &quot;us&quot;"' ) );
cf_test_assert( 'the form fills a sanitized query prefill value', false !== strpos( $cf_forms_html, 'value="prefilled@example.com"' ) );
cf_test_assert( 'the form fills a field default', false !== strpos( $cf_forms_html, 'value="hidden-default"' ) );
$cf_forms_notes_tag = '';
if ( preg_match( '/<p class="checkflow-form__row checkflow-form__row--text" data-cf-show-if=[^>]*>/', $cf_forms_html, $cf_forms_notes_match ) ) {
	$cf_forms_notes_tag = $cf_forms_notes_match[0];
}
cf_test_assert( 'a show_if field is visible when its rule matches', '' !== $cf_forms_notes_tag && false === strpos( $cf_forms_notes_tag, ' hidden' ), $cf_forms_notes_tag );
$_GET = array( 'plan' => 'Basic' );
$cf_forms_basic_html = Checkflow_Forms::render( $cf_forms_lead );
$cf_forms_basic_notes = '';
if ( preg_match( '/<p class="checkflow-form__row checkflow-form__row--text" data-cf-show-if=[^>]*>/', $cf_forms_basic_html, $cf_forms_notes_match ) ) {
	$cf_forms_basic_notes = $cf_forms_notes_match[0];
}
cf_test_assert( 'a show_if field is hidden when its rule does not match', '' !== $cf_forms_basic_notes && false !== strpos( $cf_forms_basic_notes, ' hidden' ), $cf_forms_basic_notes );
$cf_forms_custom_html = Checkflow_Forms::render( $cf_forms_lead, array( 'label' => 'Custom <b>Go</b>' ) );
cf_test_assert( 'a label override is escaped', false !== strpos( $cf_forms_custom_html, 'Custom &lt;b&gt;Go&lt;/b&gt;' ) );
$_GET = array();

$cf_forms_get_step = clone $cf_forms_lead;
$cf_forms_get_step->settings['button']['method'] = 'get';
$cf_forms_get_html = Checkflow_Forms::render( $cf_forms_get_step );
cf_test_assert( 'a GET form keeps the next step route query args', false !== strpos( $cf_forms_get_html, 'method="get"' ) && false !== strpos( $cf_forms_get_html, 'name="cf_step" value="thanks"' ) && false !== strpos( $cf_forms_get_html, 'name="cf_funnel" value="' . esc_attr( $cf_forms_slug ) . '"' ), $cf_forms_next );
$cf_forms_config = Checkflow_Forms::button_config( $cf_forms_lead );
cf_test_assert( 'button_config carries the step, next URL, token and nonce', 'lead' === $cf_forms_config['from'] && $cf_forms_next === $cf_forms_config['next'] && 'post' === $cf_forms_config['method'] && ! empty( $cf_forms_config['token'] ) && Checkflow_Forms::verify( $cf_forms_lead, $cf_forms_config['token'], $cf_forms_config['nonce'] ), wp_json_encode( $cf_forms_config ) );
cf_test_eq( 'method reads the configured GET method', Checkflow_Forms::method( $cf_forms_get_step ), 'get' );
$cf_forms_button_post = Checkflow_Forms::button( $cf_forms_lead );
cf_test_assert( 'a POST button renders the JS handoff attributes', false !== strpos( $cf_forms_button_post, 'data-checkflow-next' ) && false !== strpos( $cf_forms_button_post, 'data-method="post"' ) && false !== strpos( $cf_forms_button_post, 'data-target="' . esc_url( $cf_forms_next ) . '"' ) && false !== strpos( $cf_forms_button_post, 'data-from="lead"' ) && false !== strpos( $cf_forms_button_post, 'Send me the guide' ), $cf_forms_button_post );
$cf_forms_button_get = Checkflow_Forms::button( $cf_forms_get_step );
cf_test_assert( 'a GET button renders a link that carries the source step', false !== strpos( $cf_forms_button_get, 'href="' . esc_url( $cf_forms_next ) . '"' ) && false !== strpos( $cf_forms_button_get, 'data-method="get"' ) && false !== strpos( $cf_forms_button_get, 'data-from="lead"' ), $cf_forms_button_get );
cf_test_eq( 'a step with no next step renders no button', Checkflow_Forms::button( $cf_forms_final ), '' );
$cf_forms_shortcut = Checkflow_Forms::button( $cf_forms_final, 'Jump', $cf_forms_final->url(), $cf_forms_lead );
cf_test_assert( 'an explicit-target button marks the current step as its data source', false !== strpos( $cf_forms_shortcut, 'data-from="lead"' ) && false !== strpos( $cf_forms_shortcut, 'data-target="' . esc_url( $cf_forms_final->url() ) . '"' ), $cf_forms_shortcut );

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = array( '_cf_token' => 'tok', '_cf_nonce' => 'non', '_cf_hp' => 'spam', 'email' => 'a@example.com' );
$cf_forms_clean = Checkflow_Capture::request_data();
cf_test_assert( 'request_data drops the handoff control fields', array( 'email' ) === array_keys( $cf_forms_clean ), wp_json_encode( $cf_forms_clean ) );
$_POST = array();
$_SERVER['REQUEST_METHOD'] = 'GET';

$cf_forms_mail_count = 0;
$cf_forms_last_mail  = array();
$cf_forms_mail_stub  = function ( $return, $atts ) use ( &$cf_forms_mail_count, &$cf_forms_last_mail ) {
	$cf_forms_mail_count++;
	$cf_forms_last_mail = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $cf_forms_mail_stub, 10, 2 );
$cf_forms_submit = function ( $from, $fields, $token, $nonce, $extra = array() ) use ( $cf_forms_set, $cf_forms_slug ) {
	$cf_forms_set( $cf_forms_slug, 'thanks' );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_GET  = array();
	$_POST = array_merge( $fields, array( 'cf_from' => $from, '_cf_token' => $token, '_cf_nonce' => $nonce ), $extra );
	$state   = array( 'url' => '', 'status' => 0 );
	$capture = function ( $location, $status = 302 ) use ( &$state ) {
		$state['url']    = (string) $location;
		$state['status'] = (int) $status;
		throw new Cf_Test_Die( (string) $location );
	};
	add_filter( 'wp_redirect', $capture, 10, 2 );
	try {
		Checkflow_Branches::handle_incoming();
	} catch ( Cf_Test_Die $die ) {
		$state['url'] = $die->getMessage();
	}
	remove_filter( 'wp_redirect', $capture, 10 );
	$_GET  = array();
	$_POST = array();
	$_SERVER['REQUEST_METHOD'] = 'GET';
	return $state;
};
$cf_forms_token = Checkflow_Forms::token();
$cf_forms_nonce = Checkflow_Forms::nonce( $cf_forms_lead, $cf_forms_token );
$cf_forms_pro_fields = array(
	'email'   => 'buyer@example.com',
	'name'    => 'Alice',
	'plan'    => 'Pro',
	'agree'   => '1',
	'choices' => 'a',
	'notes'   => 'Hello',
);
$cf_forms_pro_result = $cf_forms_submit( 'lead', $cf_forms_pro_fields, $cf_forms_token, $cf_forms_nonce );
cf_test_assert( 'a valid form handoff redirects to the branch target', '' !== $cf_forms_pro_result['url'] && untrailingslashit( $cf_forms_pro_result['url'] ) === untrailingslashit( $cf_forms_final->url() ) && 302 === $cf_forms_pro_result['status'], wp_json_encode( $cf_forms_pro_result ) );
cf_test_eq( 'a valid form handoff fires the branch email once', $cf_forms_mail_count, 1 );
cf_test_assert( 'the branch email uses the submitted values', isset( $cf_forms_last_mail['subject'], $cf_forms_last_mail['message'] ) && 'Lead Alice' === $cf_forms_last_mail['subject'] && 'Email: buyer@example.com' === $cf_forms_last_mail['message'], wp_json_encode( $cf_forms_last_mail ) );
$cf_forms_saved = Checkflow_Capture::remembered( 'lead' );
cf_test_assert( 'a valid form handoff captures the submitted values', isset( $cf_forms_saved['email'], $cf_forms_saved['plan'], $cf_forms_saved['notes'] ) && 'buyer@example.com' === $cf_forms_saved['email'] && 'Pro' === $cf_forms_saved['plan'] && 'Hello' === $cf_forms_saved['notes'] && ! isset( $cf_forms_saved['_cf_token'], $cf_forms_saved['_cf_nonce'], $cf_forms_saved['_cf_hp'] ), wp_json_encode( $cf_forms_saved ) );

$cf_forms_dup_result = $cf_forms_submit( 'lead', $cf_forms_pro_fields, $cf_forms_token, $cf_forms_nonce );
cf_test_assert( 'the same handoff sent again is ignored as a duplicate', '' === $cf_forms_dup_result['url'] && 1 === $cf_forms_mail_count, wp_json_encode( $cf_forms_dup_result ) );
$cf_forms_spam_result = $cf_forms_submit( 'lead', $cf_forms_pro_fields, Checkflow_Forms::token(), Checkflow_Forms::nonce( $cf_forms_lead, 'placeholder' ), array( '_cf_hp' => 'http://spam.example' ) );
cf_test_assert( 'a handoff made with a mismatched nonce is refused before any mail', '' !== $cf_forms_spam_result['url'] && 303 === $cf_forms_spam_result['status'] && 1 === $cf_forms_mail_count, wp_json_encode( $cf_forms_spam_result ) );
$cf_forms_hp_token = '';
$cf_forms_hp_nonce = '';
$cf_forms_hp_token = Checkflow_Forms::token();
$cf_forms_hp_nonce = Checkflow_Forms::nonce( $cf_forms_lead, $cf_forms_hp_token );
$cf_forms_spam_fields = $cf_forms_pro_fields;
$cf_forms_spam_fields['name'] = 'Spammer';
$cf_forms_spam_ok = $cf_forms_submit( 'lead', $cf_forms_spam_fields, $cf_forms_hp_token, $cf_forms_hp_nonce, array( '_cf_hp' => 'http://spam.example' ) );
$cf_forms_after_spam = Checkflow_Capture::remembered( 'lead' );
cf_test_assert( 'a filled honeypot drops the handoff without mail or capture', '' === $cf_forms_spam_ok['url'] && 1 === $cf_forms_mail_count && isset( $cf_forms_after_spam['name'] ) && 'Alice' === $cf_forms_after_spam['name'], wp_json_encode( $cf_forms_after_spam ) );

$cf_forms_bad_token = Checkflow_Forms::token();
$cf_forms_bad_fields = array(
	'email'   => 'buyer@example.com',
	'name'    => 'Bad & Name',
	'plan'    => 'Basic',
	'agree'   => '1',
	'choices' => 'a',
);
$cf_forms_bad_result = $cf_forms_submit( 'lead', $cf_forms_bad_fields, $cf_forms_bad_token, 'not-a-nonce' );
cf_test_assert( 'a bad nonce redirects back to the source step', '' !== $cf_forms_bad_result['url'] && untrailingslashit( $cf_forms_bad_result['url'] ) === untrailingslashit( $cf_forms_lead->url() ) && 303 === $cf_forms_bad_result['status'], wp_json_encode( $cf_forms_bad_result ) );
cf_test_eq( 'a bad nonce sends no mail', $cf_forms_mail_count, 1 );
$cf_forms_error_html = Checkflow_Forms::render( $cf_forms_lead );
cf_test_assert( 'the error state shows a summary and an expired message', false !== strpos( $cf_forms_error_html, 'Please check the form and try again.' ) && false !== strpos( $cf_forms_error_html, 'This form has expired. Please submit the form again.' ) && false !== strpos( $cf_forms_error_html, 'role="alert"' ), substr( $cf_forms_error_html, 0, 800 ) );
cf_test_assert( 'the error state keeps the submitted values escaped', false !== strpos( $cf_forms_error_html, 'value="Bad &amp; Name"' ) );
$cf_forms_error_again = Checkflow_Forms::render( $cf_forms_lead );
cf_test_assert( 'the error state is shown once', false === strpos( $cf_forms_error_again, 'Please check the form and try again.' ) );

$cf_forms_missing_token = Checkflow_Forms::token();
$cf_forms_missing_fields = array(
	'email'   => 'bad@',
	'plan'    => 'Nope',
	'website' => 'ftp://example.com',
	'age'     => 'abc',
	'start'   => '2026-02-31',
);
$cf_forms_missing_result = $cf_forms_submit( 'lead', $cf_forms_missing_fields, $cf_forms_missing_token, Checkflow_Forms::nonce( $cf_forms_lead, $cf_forms_missing_token ) );
cf_test_assert( 'an invalid form redirects back to the source step', '' !== $cf_forms_missing_result['url'] && untrailingslashit( $cf_forms_missing_result['url'] ) === untrailingslashit( $cf_forms_lead->url() ), wp_json_encode( $cf_forms_missing_result ) );
$cf_forms_invalid_html = Checkflow_Forms::render( $cf_forms_lead );
foreach ( array( 'Name is required.', 'Email must be a valid email address.', 'Choose one of the available options for Plan.', 'I agree is required.', 'Choices is required.', 'Website must be a valid web address.', 'Age must be a number.', 'Start must be a valid date.' ) as $cf_forms_message ) {
	cf_test_assert( 'the form reports: ' . $cf_forms_message, false !== strpos( $cf_forms_invalid_html, $cf_forms_message ), substr( $cf_forms_invalid_html, 0, 1200 ) );
}
cf_test_assert( 'a hidden required field is not reported', false === strpos( $cf_forms_invalid_html, 'Notes is required.' ) );
cf_test_assert( 'field errors mark the field and show its message', false !== strpos( $cf_forms_invalid_html, 'aria-invalid="true"' ) && false !== strpos( $cf_forms_invalid_html, 'checkflow-form__error-text' ) && false !== strpos( $cf_forms_invalid_html, 'value="bad@"' ) );

$cf_forms_note_token = Checkflow_Forms::token();
$cf_forms_note_result = $cf_forms_submit( 'lead', $cf_forms_pro_fields, $cf_forms_note_token, Checkflow_Forms::nonce( $cf_forms_lead, $cf_forms_note_token ) );
cf_test_assert( 'a new token with the same valid values runs the branch again', '' !== $cf_forms_note_result['url'] && 2 === $cf_forms_mail_count, wp_json_encode( $cf_forms_note_result ) );
$cf_forms_no_notes = $cf_forms_pro_fields;
unset( $cf_forms_no_notes['notes'] );
$cf_forms_note_token2 = Checkflow_Forms::token();
$cf_forms_no_notes_result = $cf_forms_submit( 'lead', $cf_forms_no_notes, $cf_forms_note_token2, Checkflow_Forms::nonce( $cf_forms_lead, $cf_forms_note_token2 ) );
$cf_forms_note_html = Checkflow_Forms::render( $cf_forms_lead );
cf_test_assert( 'a visible required show_if field is required', '' !== $cf_forms_no_notes_result['url'] && false !== strpos( $cf_forms_note_html, 'Notes is required.' ), substr( $cf_forms_note_html, 0, 800 ) );

$cf_forms_basic_fields = array(
	'email'   => 'basic@example.com',
	'name'    => 'Bob',
	'plan'    => 'Basic',
	'agree'   => '1',
	'choices' => 'b',
);
$cf_forms_basic_result = $cf_forms_submit( 'lead', $cf_forms_basic_fields, $cf_forms_token, $cf_forms_nonce );
$cf_forms_basic_saved = Checkflow_Capture::remembered( 'lead' );
cf_test_assert( 'changed data with the same token is not a duplicate and skips the hidden required field', '' === $cf_forms_basic_result['url'] && 2 === $cf_forms_mail_count && isset( $cf_forms_basic_saved['name'], $cf_forms_basic_saved['plan'] ) && 'Bob' === $cf_forms_basic_saved['name'] && 'Basic' === $cf_forms_basic_saved['plan'], wp_json_encode( $cf_forms_basic_saved ) );

remove_filter( 'pre_wp_mail', $cf_forms_mail_stub, 10 );
if ( $cf_forms_session ) {
	$cf_forms_session->set( 'checkflow_data', is_array( $cf_forms_data_before ) ? $cf_forms_data_before : array() );
	$cf_forms_session->set( 'checkflow_form_flash', is_array( $cf_forms_flash_before ) ? $cf_forms_flash_before : array() );
	$cf_forms_session->set( 'checkflow_form_seen', is_array( $cf_forms_seen_before ) ? $cf_forms_seen_before : array() );
}
$cf_reset_resolver();
set_query_var( 'cf_funnel', '' );
set_query_var( 'cf_step', '' );
if ( $cf_forms_page && ! is_wp_error( $cf_forms_page ) ) {
	wp_delete_post( $cf_forms_page, true );
	$cf_page_report = array_column( Checkflow_Health::checks(), null, 'id' );
	cf_test_assert(
		'Health identifies the affected funnel for a missing assigned page',
		isset( $cf_page_report['pages']['affected'][ $cf_forms_id ] )
			&& false !== strpos( $cf_page_report['pages']['affected'][ $cf_forms_id ]['detail'], '#' . $cf_forms_page )
	);
}
Checkflow_Repository::delete( $cf_forms_id );
Checkflow_Repository::flush_cache();
$_GET    = $cf_forms_get_before;
$_POST   = $cf_forms_post_before;
$_COOKIE = $cf_forms_cookie_before;
$_SERVER['REQUEST_METHOD'] = $cf_forms_method_before;

// ---------------------------------------------------------------------------
// 88. P1.8 Branches: selection order, webhook and email payloads, preview and
// admin suppression, the email filter and failed-email actions.
// ---------------------------------------------------------------------------
if ( ! class_exists( 'Cf_Test_Die' ) ) {
	/** Turns wp_die() and wp_redirect() into exceptions so the harness can assert on them. */
	class Cf_Test_Die extends Exception {}
}
$cf_b_get_before     = $_GET;
$cf_b_post_before    = $_POST;
$cf_b_request_before = $_REQUEST;
$cf_b_cookie_before  = $_COOKIE;
$cf_b_method_before  = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$cf_b_screen_before  = array_key_exists( 'current_screen', $GLOBALS ) ? $GLOBALS['current_screen'] : null;
$cf_b_session        = function_exists( 'WC' ) && WC() && WC()->session ? WC()->session : null;
$cf_b_data_before    = $cf_b_session ? $cf_b_session->get( 'checkflow_data', null ) : null;
$cf_b_flash_before   = $cf_b_session ? $cf_b_session->get( 'checkflow_form_flash', null ) : null;
$cf_b_seen_before    = $cf_b_session ? $cf_b_session->get( 'checkflow_form_seen', null ) : null;
if ( $cf_b_session ) {
	$cf_b_session->set( 'checkflow_data', array() );
	$cf_b_session->set( 'checkflow_form_flash', array() );
	$cf_b_session->set( 'checkflow_form_seen', array() );
}
Checkflow_Branches::clear_failed_emails();

$cf_b_slug = 'harness-branch-' . wp_rand( 10000, 99999 );
$cf_b_id   = Checkflow_Repository::save(
	array(
		'name'     => 'Harness branch funnel',
		'slug'     => $cf_b_slug,
		'status'   => 'active',
		'priority' => 95,
		'settings' => array(),
	)
);
Checkflow_Repository::save_steps(
	$cf_b_id,
	array(
		array(
			'key'      => 'lead',
			'type'     => 'landing',
			'title'    => 'Lead step',
			'settings' => array(
				'form_fields' => array( array( 'name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => 1 ) ),
				'button'      => array( 'label' => 'Go', 'method' => 'post' ),
				'branches'    => array(
					array(
						'label'          => 'First match',
						'rules'          => array( array( 'source' => 'data.email', 'operator' => 'contains', 'value' => 'first' ) ),
						'webhook_url'    => 'https://hooks.example.test/first?token=abc',
						'webhook_method' => 'post',
						'payload'        => array(
							'source' => 'site',
							'nested' => array( 'lead' => '{{data.email}}', 'missing' => '{{data.missing}}' ),
							'data'   => array( 'custom' => 'yes' ),
						),
						'notify_email'   => 'first@example.com',
						'notify_subject' => 'Hi {{data.email}}',
						'notify_body'    => 'Lead {{data.email}}',
						'redirect_step'  => 'done',
					),
					array(
						'label'          => 'Fallback all',
						'rules'          => array(),
						'webhook_url'    => 'https://hooks.example.test/fallback?token=xyz',
						'webhook_method' => 'get',
						'notify_email'   => 'fallback@example.com',
						'redirect_step'  => 'done',
					),
					array(
						'label'       => 'Bad scheme only',
						'rules'       => array(),
						'webhook_url' => 'ftp://hooks.example.test/bad',
					),
					array(
						'label' => 'No destination',
						'rules' => array(),
					),
					array(
						'label'          => array( 'bad' ),
						'rules'          => array(),
						'webhook_url'    => array( 'https://hooks.example.test/array' ),
						'webhook_method' => array( 'GET' ),
						'notify_email'   => array( 'array@example.com' ),
						'notify_subject' => array( 'Bad subject' ),
						'notify_body'    => array( 'Bad body' ),
						'redirect_step'  => array( 'done' ),
						'payload'        => array( 'bad' ),
					),
					array(
						'label'          => 'Uppercase method',
						'rules'          => array(),
						'webhook_url'    => 'https://hooks.example.test/upper',
						'webhook_method' => 'get',
						'redirect_step'  => 'done',
					),
				),
			),
			'variants' => array(),
		),
		array( 'key' => 'target', 'type' => 'custom', 'title' => 'Target step', 'settings' => array(), 'variants' => array() ),
		array( 'key' => 'done', 'type' => 'custom', 'title' => 'Done step', 'settings' => array(), 'variants' => array() ),
	)
);
Checkflow_Repository::flush_cache();
$cf_b_funnel = Checkflow_Repository::get_by_slug( $cf_b_slug );
$cf_b_lead   = $cf_b_funnel ? $cf_b_funnel->step( 'lead' ) : null;
$cf_b_target = $cf_b_funnel ? $cf_b_funnel->step( 'target' ) : null;
$cf_b_done   = $cf_b_funnel ? $cf_b_funnel->step( 'done' ) : null;
cf_test_assert( 'the branch test funnel has lead, target and done steps', $cf_b_lead && $cf_b_target && $cf_b_done );

$cf_b_norm = Checkflow_Branches::branches( $cf_b_lead );
cf_test_eq( 'branches keeps valid rows and skips unsafe, empty and malformed rows', count( $cf_b_norm ), 3 );
cf_test_eq( 'branches preserves the configured row order', implode( '|', wp_list_pluck( $cf_b_norm, 'label' ) ), 'First match|Fallback all|Uppercase method' );
cf_test_eq( 'the webhook method is normalized to POST or GET', $cf_b_norm[0]['webhook_method'] . '|' . $cf_b_norm[1]['webhook_method'] . '|' . $cf_b_norm[2]['webhook_method'], 'POST|GET|GET' );
$cf_b_parse_method = new ReflectionMethod( 'Checkflow_Admin', 'parse_branches' );
$cf_b_parse_method->setAccessible( true );
$cf_b_parse_errors = array();
$cf_b_parse_args   = array(
	array(
		'branches' => array(
			array(
				'webhook_url'    => array( 'https://hooks.example.test/bad' ),
				'redirect_step'  => array( 'done' ),
				'notify_email'   => array( 'bad@example.com' ),
				'notify_subject' => array( 'Bad subject' ),
				'notify_body'    => array( 'Bad body' ),
				'webhook_method' => array( 'GET' ),
				'label'          => array( 'Bad' ),
			),
			array(
				'label'          => 'Saved',
				'rules'          => '[{"source":"data.email","operator":"is","value":"saved@example.com"}]',
				'webhook_url'    => 'https://hooks.example.test/saved',
				'webhook_method' => 'post',
				'payload'        => '{"nested":{"key":"value"}}',
				'notify_email'   => 'saved@example.com',
				'notify_subject' => 'Saved subject',
				'notify_body'    => 'Saved body',
				'redirect_step'  => 'done',
			),
		),
	),
	&$cf_b_parse_errors,
);
$cf_b_parsed = $cf_b_parse_method->invokeArgs( null, $cf_b_parse_args );
cf_test_assert(
	'the admin branch parser skips malformed array rows and keeps valid rows',
	1 === count( $cf_b_parsed ) && 'Saved' === $cf_b_parsed[0]['label'] && array() === $cf_b_parse_errors
		&& array( 'nested' => array( 'key' => 'value' ) ) === $cf_b_parsed[0]['payload'],
	wp_json_encode( $cf_b_parsed ) . ' ' . wp_json_encode( $cf_b_parse_errors )
);

$cf_b_first = Checkflow_Branches::match( $cf_b_norm, array( 'email' => 'first@example.com' ), $cf_b_lead );
cf_test_assert( 'the first matching branch wins over a later unconditional branch', $cf_b_first && 'First match' === $cf_b_first['label'], wp_json_encode( $cf_b_first ) );
$cf_b_fallback = Checkflow_Branches::match( $cf_b_norm, array( 'email' => 'other@example.com' ), $cf_b_lead );
cf_test_assert( 'an unsafe webhook scheme is dropped and an empty-rules branch matches the submission', $cf_b_fallback && 'Fallback all' === $cf_b_fallback['label'], wp_json_encode( $cf_b_fallback ) );
cf_test_assert( 'no branch matches the submission when no rule matches', null === Checkflow_Branches::match( array( $cf_b_norm[0] ), array( 'email' => 'other@example.com' ), $cf_b_lead ) );
$cf_b_step_branch = array(
	'label' => 'Step context',
	'rules' => array(
		array( 'source' => 'step.key', 'operator' => 'is', 'value' => 'lead' ),
		array( 'source' => 'step.type', 'operator' => 'is', 'value' => 'landing' ),
	),
);
$cf_b_step_match = Checkflow_Branches::match( array( $cf_b_step_branch ), array( 'email' => 'context@example.com' ), $cf_b_lead );
cf_test_assert( 'branch rules can read the source step key and type', $cf_b_step_match && 'Step context' === $cf_b_step_match['label'], wp_json_encode( $cf_b_step_match ) );
cf_test_assert( 'malformed branch rules do not match', null === Checkflow_Branches::match( array( array( 'rules' => 'not-an-array' ) ), array( 'email' => 'bad@example.com' ), $cf_b_lead ) );

$cf_b_mail     = array();
$cf_b_mail_ok  = true;
$cf_b_mail_stub = function ( $return, $atts ) use ( &$cf_b_mail, &$cf_b_mail_ok ) {
	$cf_b_mail[] = $atts;
	return $cf_b_mail_ok;
};
$cf_b_http      = array();
$cf_b_http_fail = false;
$cf_b_http_stub = function ( $pre, $args, $url ) use ( &$cf_b_http, &$cf_b_http_fail ) {
	$cf_b_http[] = array( 'url' => $url, 'args' => $args );
	if ( $cf_b_http_fail ) {
		return new WP_Error( 'http_down', 'Webhook host is down.' );
	}
	return array(
		'headers'  => array(),
		'body'     => '{"ok":true}',
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_wp_mail', $cf_b_mail_stub, 10, 2 );
add_filter( 'pre_http_request', $cf_b_http_stub, 10, 3 );

$cf_b_payload_seen = array();
$cf_b_payload_stub = function ( $payload, $branch, $step ) use ( &$cf_b_payload_seen ) {
	$cf_b_payload_seen = array( 'branch' => $branch['label'], 'step' => $step->key, 'has_data' => isset( $payload['data'] ) );
	$payload['filtered']    = 'yes';
	$payload['branch_seen'] = $branch['label'];
	return $payload;
};
$cf_b_action_seen = array();
$cf_b_action_stub = function ( $branch, $step, $data, $response ) use ( &$cf_b_action_seen ) {
	$cf_b_action_seen = array( 'branch' => $branch['label'], 'step' => $step->key, 'data' => $data, 'response' => $response );
};
add_filter( 'checkflow_webhook_payload', $cf_b_payload_stub, 10, 3 );
add_action( 'checkflow_step_webhook', $cf_b_action_stub, 10, 4 );
$cf_b_submitted = array( 'email' => 'first@example.com', 'plan' => 'Pro' );
$cf_b_post_ok   = Checkflow_Branches::fire( $cf_b_norm[0], $cf_b_lead, $cf_b_submitted );
remove_filter( 'checkflow_webhook_payload', $cf_b_payload_stub, 10 );
remove_action( 'checkflow_step_webhook', $cf_b_action_stub, 10 );
cf_test_assert( 'a branch with email and webhook succeeds when both accept', true === $cf_b_post_ok, wp_json_encode( $cf_b_post_ok ) );
cf_test_eq( 'a branch email goes to its configured recipient', isset( $cf_b_mail[0]['to'] ) ? $cf_b_mail[0]['to'] : '', 'first@example.com' );
cf_test_eq( 'a POST webhook keeps its URL query string', isset( $cf_b_http[0]['url'] ) ? $cf_b_http[0]['url'] : '', 'https://hooks.example.test/first?token=abc' );
cf_test_eq( 'a POST webhook uses the POST method', isset( $cf_b_http[0]['args']['method'] ) ? $cf_b_http[0]['args']['method'] : '', 'POST' );
$cf_b_post_json = isset( $cf_b_http[0]['args']['body'] ) ? json_decode( $cf_b_http[0]['args']['body'], true ) : null;
cf_test_assert(
	'the POST webhook payload has the event, funnel, step, branch and submitted data',
	is_array( $cf_b_post_json )
		&& 'checkflow.step_submitted' === ( isset( $cf_b_post_json['event'] ) ? $cf_b_post_json['event'] : '' )
		&& $cf_b_slug === ( isset( $cf_b_post_json['funnel'] ) ? $cf_b_post_json['funnel'] : '' )
		&& (int) $cf_b_funnel->id === ( isset( $cf_b_post_json['funnel_id'] ) ? (int) $cf_b_post_json['funnel_id'] : 0 )
		&& 'lead' === ( isset( $cf_b_post_json['step'] ) ? $cf_b_post_json['step'] : '' )
		&& (int) $cf_b_lead->id === ( isset( $cf_b_post_json['step_id'] ) ? (int) $cf_b_post_json['step_id'] : 0 )
		&& 'First match' === ( isset( $cf_b_post_json['branch'] ) ? $cf_b_post_json['branch'] : '' )
		&& 'first@example.com' === ( isset( $cf_b_post_json['data']['email'] ) ? $cf_b_post_json['data']['email'] : '' )
		&& 'Pro' === ( isset( $cf_b_post_json['data']['plan'] ) ? $cf_b_post_json['data']['plan'] : '' )
		&& isset( $cf_b_post_json['submitted_at'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', (string) $cf_b_post_json['submitted_at'] ),
	wp_json_encode( $cf_b_post_json )
);
cf_test_assert(
	'the payload filter and custom payload merge without losing the core fields',
	'First match' === ( isset( $cf_b_payload_seen['branch'] ) ? $cf_b_payload_seen['branch'] : '' )
		&& 'lead' === ( isset( $cf_b_payload_seen['step'] ) ? $cf_b_payload_seen['step'] : '' )
		&& ! empty( $cf_b_payload_seen['has_data'] )
		&& 'yes' === ( isset( $cf_b_post_json['filtered'] ) ? $cf_b_post_json['filtered'] : '' )
		&& 'site' === ( isset( $cf_b_post_json['source'] ) ? $cf_b_post_json['source'] : '' )
		&& 'first@example.com' === ( isset( $cf_b_post_json['nested']['lead'] ) ? $cf_b_post_json['nested']['lead'] : '' )
		&& '' === ( isset( $cf_b_post_json['nested']['missing'] ) ? $cf_b_post_json['nested']['missing'] : null )
		&& 'yes' === ( isset( $cf_b_post_json['data']['custom'] ) ? $cf_b_post_json['data']['custom'] : '' )
		&& 'first@example.com' === ( isset( $cf_b_post_json['data']['email'] ) ? $cf_b_post_json['data']['email'] : '' ),
	wp_json_encode( $cf_b_post_json )
);
cf_test_assert(
	'the webhook action receives the branch, step, data and HTTP response',
	'First match' === ( isset( $cf_b_action_seen['branch'] ) ? $cf_b_action_seen['branch'] : '' )
		&& 'lead' === ( isset( $cf_b_action_seen['step'] ) ? $cf_b_action_seen['step'] : '' )
		&& $cf_b_submitted === ( isset( $cf_b_action_seen['data'] ) ? $cf_b_action_seen['data'] : null )
		&& is_array( $cf_b_action_seen['response'] ) && 200 === (int) $cf_b_action_seen['response']['response']['code'],
	wp_json_encode( $cf_b_action_seen )
);

$cf_b_mail     = array();
$cf_b_http     = array();
$cf_b_get_ok   = Checkflow_Branches::fire( $cf_b_norm[1], $cf_b_lead, array( 'email' => 'fallback@example.com' ) );
cf_test_assert( 'a GET webhook branch succeeds', true === $cf_b_get_ok, wp_json_encode( $cf_b_get_ok ) );
$cf_b_get_url  = isset( $cf_b_http[0]['url'] ) ? $cf_b_http[0]['url'] : '';
$cf_b_get_parts = wp_parse_url( $cf_b_get_url );
$cf_b_get_query = array();
if ( isset( $cf_b_get_parts['query'] ) ) {
	parse_str( $cf_b_get_parts['query'], $cf_b_get_query );
}
$cf_b_get_body = isset( $cf_b_http[0]['args']['body'] ) ? (string) $cf_b_http[0]['args']['body'] : '';
$cf_b_get_json = json_decode( $cf_b_get_body, true );
cf_test_eq( 'a GET webhook uses the GET method', isset( $cf_b_http[0]['args']['method'] ) ? $cf_b_http[0]['args']['method'] : '', 'GET' );
cf_test_assert(
	'a GET webhook keeps existing query arguments and sends one encoded JSON payload',
	'xyz' === ( isset( $cf_b_get_query['token'] ) ? $cf_b_get_query['token'] : '' )
		&& isset( $cf_b_get_query['checkflow_payload'] ) && $cf_b_get_body === $cf_b_get_query['checkflow_payload']
		&& is_array( $cf_b_get_json ) && 'fallback@example.com' === ( isset( $cf_b_get_json['data']['email'] ) ? $cf_b_get_json['data']['email'] : '' ),
	$cf_b_get_url
);

$cf_b_http_fail = true;
$cf_b_http      = array();
$cf_b_down      = Checkflow_Branches::fire(
	array( 'webhook_url' => 'https://hooks.example.test/down' ),
	$cf_b_lead,
	array( 'email' => 'down@example.com' )
);
cf_test_assert( 'a failed webhook with no email returns false and defaults to POST', false === $cf_b_down && 'POST' === ( isset( $cf_b_http[0]['args']['method'] ) ? $cf_b_http[0]['args']['method'] : '' ), wp_json_encode( $cf_b_down ) );
$cf_b_mail     = array();
$cf_b_http     = array();
$cf_b_mixed_ok = Checkflow_Branches::fire( $cf_b_norm[0], $cf_b_lead, array( 'email' => 'first@example.com' ) );
cf_test_assert( 'a failed webhook still reports success when the branch email was accepted', true === $cf_b_mixed_ok, wp_json_encode( $cf_b_mixed_ok ) );
$cf_b_http_fail = false;

$cf_b_email_branch = array(
	'label'          => 'Email filter',
	'notify_email'   => 'orig@example.com',
	'notify_subject' => 'Original subject',
	'notify_body'    => 'Original body',
);
$cf_b_mail        = array();
$cf_b_filter_seen = array();
$cf_b_email_stub = function ( $email, $branch, $step, $data ) use ( &$cf_b_filter_seen ) {
	$cf_b_filter_seen = array( 'email' => $email, 'branch' => $branch['label'], 'step' => $step->key, 'data' => $data );
	$email['to']      = 'filtered@example.com';
	$email['subject'] = 'Changed subject';
	$email['message'] = 'Changed body';
	return $email;
};
add_filter( 'checkflow_branch_email', $cf_b_email_stub, 10, 4 );
Checkflow_Branches::fire( $cf_b_email_branch, $cf_b_lead, array( 'email' => 'filter@example.com' ) );
remove_filter( 'checkflow_branch_email', $cf_b_email_stub, 10 );
cf_test_assert(
	'the email filter receives the email, branch, step and data and can change all fields',
	'Email filter' === ( isset( $cf_b_filter_seen['branch'] ) ? $cf_b_filter_seen['branch'] : '' )
		&& 'lead' === ( isset( $cf_b_filter_seen['step'] ) ? $cf_b_filter_seen['step'] : '' )
		&& 'filter@example.com' === ( isset( $cf_b_filter_seen['data']['email'] ) ? $cf_b_filter_seen['data']['email'] : '' )
		&& 'orig@example.com' === ( isset( $cf_b_filter_seen['email']['to'] ) ? $cf_b_filter_seen['email']['to'] : '' )
		&& 'filtered@example.com' === ( isset( $cf_b_mail[0]['to'] ) ? $cf_b_mail[0]['to'] : '' )
		&& 'Changed subject' === ( isset( $cf_b_mail[0]['subject'] ) ? $cf_b_mail[0]['subject'] : '' )
		&& 'Changed body' === ( isset( $cf_b_mail[0]['message'] ) ? $cf_b_mail[0]['message'] : '' ),
	wp_json_encode( $cf_b_filter_seen )
);

$cf_b_token_branch = array(
	'notify_email'   => 'tokens@example.com',
	'notify_subject' => '{{step}} in {{funnel}} ({{data.email}}) {{data.missing}}',
	'notify_body'    => 'Funnel={{funnel}}; Step={{step}}; Missing={{data.none}}; Email={{data.email}}',
);
$cf_b_mail = array();
Checkflow_Branches::fire( $cf_b_token_branch, $cf_b_lead, array( 'email' => 'tokens@example.com' ) );
cf_test_eq( 'email subject tokens replace step, funnel, data and missing values', isset( $cf_b_mail[0]['subject'] ) ? $cf_b_mail[0]['subject'] : '', 'lead in ' . $cf_b_slug . ' (tokens@example.com)' );
cf_test_eq( 'email body tokens replace step, funnel, data and missing values', isset( $cf_b_mail[0]['message'] ) ? $cf_b_mail[0]['message'] : '', 'Funnel=' . $cf_b_slug . '; Step=lead; Missing=; Email=tokens@example.com' );
$cf_b_mail = array();
Checkflow_Branches::fire( array( 'notify_email' => 'default@example.com' ), $cf_b_lead, array( 'email' => 'default@example.com' ) );
cf_test_eq( 'an empty branch subject uses the default subject', isset( $cf_b_mail[0]['subject'] ) ? $cf_b_mail[0]['subject'] : '', 'New lead: Lead step in Harness branch funnel' );
cf_test_assert( 'an empty branch body uses the data summary', isset( $cf_b_mail[0]['message'] ) && false !== strpos( $cf_b_mail[0]['message'], 'Funnel: Harness branch funnel' ) && false !== strpos( $cf_b_mail[0]['message'], 'Step: Lead step' ) && false !== strpos( $cf_b_mail[0]['message'], 'email: default@example.com' ), isset( $cf_b_mail[0]['message'] ) ? $cf_b_mail[0]['message'] : '' );

$cf_b_mail        = array();
$cf_b_bad_filter  = function () {
	return 'not-an-array';
};
add_filter( 'checkflow_branch_email', $cf_b_bad_filter, 10, 4 );
Checkflow_Branches::clear_failed_emails();
$cf_b_bad_result = Checkflow_Branches::fire( $cf_b_email_branch, $cf_b_lead, array( 'email' => 'badfilter@example.com' ) );
remove_filter( 'checkflow_branch_email', $cf_b_bad_filter, 10 );
$cf_b_bad_rows = Checkflow_Branches::failed_emails();
cf_test_assert(
	'an email filter that returns a non-array records a failure without sending',
	false === $cf_b_bad_result && 0 === count( $cf_b_mail ) && 1 === count( $cf_b_bad_rows )
		&& false !== strpos( isset( $cf_b_bad_rows[0]['error'] ) ? $cf_b_bad_rows[0]['error'] : '', 'removed the recipient' )
		&& 'orig@example.com' === ( isset( $cf_b_bad_rows[0]['to'] ) ? $cf_b_bad_rows[0]['to'] : '' ),
	wp_json_encode( $cf_b_bad_rows )
);

$cf_b_set = function ( $slug, $step ) use ( $cf_reset_resolver ) {
	$cf_reset_resolver();
	set_query_var( 'cf_funnel', $slug );
	set_query_var( 'cf_step', $step );
	Checkflow_Resolver::resolve();
};
$cf_b_redirect = array( 'url' => '', 'status' => 0 );
$cf_b_redirect_stub = function ( $location, $status = 302 ) use ( &$cf_b_redirect ) {
	$cf_b_redirect = array( 'url' => (string) $location, 'status' => (int) $status );
	throw new Cf_Test_Die( (string) $location );
};
add_filter( 'wp_redirect', $cf_b_redirect_stub, 10, 2 );
$cf_b_call_handle = function () use ( &$cf_b_redirect ) {
	$cf_b_redirect = array( 'url' => '', 'status' => 0 );
	try {
		Checkflow_Branches::handle_incoming();
	} catch ( Cf_Test_Die $cf_b_die ) {
		// The redirect filter captured the location and status.
	}
	return $cf_b_redirect;
};
$cf_b_handle_post = function ( $email, $source = 'lead', $extra = array() ) use ( $cf_b_lead ) {
	$token = Checkflow_Forms::token();
	$_POST = array_merge(
		array(
			'cf_from'   => $source,
			'_cf_token' => $token,
			'_cf_nonce' => Checkflow_Forms::nonce( $cf_b_lead, $token ),
			'email'     => $email,
		),
		$extra
	);
	$_GET = array();
	$_REQUEST = $_POST;
	$_SERVER['REQUEST_METHOD'] = 'POST';
};

$cf_b_mail = array();
$cf_b_http = array();
wp_set_current_user( 1 );
$cf_b_set( $cf_b_slug, 'target' );
$cf_b_handle_post( 'first@example.com' );
$_GET = array( 'cf_preview' => wp_create_nonce( 'checkflow_preview' ) );
$cf_b_preview = $cf_b_call_handle();
$_GET = array();
wp_set_current_user( 0 );
cf_test_assert( 'a preview request sends no branch email or webhook and does not redirect', '' === $cf_b_preview['url'] && 0 === count( $cf_b_mail ) && 0 === count( $cf_b_http ), wp_json_encode( $cf_b_preview ) );

$cf_b_admin_screen = new class() {
	public function in_admin() {
		return true;
	}
};
$GLOBALS['current_screen'] = $cf_b_admin_screen;
$cf_b_is_admin            = is_admin();
$cf_b_set( $cf_b_slug, 'target' );
$cf_b_handle_post( 'first@example.com' );
$cf_b_admin = $cf_b_call_handle();
if ( $cf_b_screen_before ) {
	$GLOBALS['current_screen'] = $cf_b_screen_before;
} else {
	unset( $GLOBALS['current_screen'] );
}
cf_test_assert( 'an admin request sends no branch email or webhook and does not redirect', $cf_b_is_admin && '' === $cf_b_admin['url'] && 0 === count( $cf_b_mail ) && 0 === count( $cf_b_http ), wp_json_encode( $cf_b_admin ) . ' admin=' . ( $cf_b_is_admin ? '1' : '0' ) );

$cf_b_ajax_filter = function () {
	return true;
};
add_filter( 'wp_doing_ajax', $cf_b_ajax_filter );
$cf_b_set( $cf_b_slug, 'target' );
$cf_b_handle_post( 'first@example.com' );
$cf_b_ajax = $cf_b_call_handle();
remove_filter( 'wp_doing_ajax', $cf_b_ajax_filter );
cf_test_assert( 'an AJAX request sends no branch email or webhook and does not redirect', wp_doing_ajax() === false && '' === $cf_b_ajax['url'] && 0 === count( $cf_b_mail ) && 0 === count( $cf_b_http ), wp_json_encode( $cf_b_ajax ) );

$cf_b_set( $cf_b_slug, 'target' );
$cf_b_handle_post( 'first@example.com', 'missing-step' );
$cf_b_missing_source = $cf_b_call_handle();
cf_test_assert( 'an unknown source step sends nothing and does not redirect', '' === $cf_b_missing_source['url'] && 0 === count( $cf_b_mail ) && 0 === count( $cf_b_http ), wp_json_encode( $cf_b_missing_source ) );

$cf_b_set( $cf_b_slug, 'target' );
$_POST    = array( 'cf_from' => array( 'lead' ), 'email' => 'first@example.com' );
$_GET     = array();
$_REQUEST = $_POST;
$_SERVER['REQUEST_METHOD'] = 'POST';
$cf_b_malformed = $cf_b_call_handle();
cf_test_assert( 'a malformed cf_from value is ignored without a send', '' === $cf_b_malformed['url'] && 0 === count( $cf_b_mail ) && 0 === count( $cf_b_http ), wp_json_encode( $cf_b_malformed ) );

$cf_b_set( $cf_b_slug, 'target' );
$cf_b_handle_post( 'badnonce@example.com', 'lead', array( '_cf_nonce' => 'bad-nonce' ) );
$cf_b_bad_nonce = $cf_b_call_handle();
cf_test_assert(
	'an invalid branch handoff nonce redirects back with an error and sends nothing',
	303 === $cf_b_bad_nonce['status'] && false !== strpos( $cf_b_bad_nonce['url'], $cf_b_slug ) && 0 === count( $cf_b_mail ) && 0 === count( $cf_b_http ),
	wp_json_encode( $cf_b_bad_nonce )
);

$cf_b_mail = array();
$cf_b_http = array();
$cf_b_set( $cf_b_slug, 'target' );
$cf_b_handle_post( 'first@example.com' );
$cf_b_normal = $cf_b_call_handle();
cf_test_assert(
	'a normal handoff matches the first branch, sends both destinations and redirects to the branch step',
	302 === $cf_b_normal['status'] && $cf_b_done && $cf_b_normal['url'] === $cf_b_done->url()
		&& 1 === count( $cf_b_mail ) && 'first@example.com' === $cf_b_mail[0]['to']
		&& 1 === count( $cf_b_http ) && 'https://hooks.example.test/first?token=abc' === $cf_b_http[0]['url'],
	wp_json_encode( $cf_b_normal )
);

remove_filter( 'pre_wp_mail', $cf_b_mail_stub, 10 );
remove_filter( 'pre_http_request', $cf_b_http_stub, 10 );
remove_filter( 'wp_redirect', $cf_b_redirect_stub, 10 );

$cf_b_die_stub = function () {
	return function ( $message, $title = '', $args = array() ) {
		throw new Cf_Test_Die( is_wp_error( $message ) ? $message->get_error_message() : wp_strip_all_tags( (string) $message ) );
	};
};
add_filter( 'wp_die_handler', $cf_b_die_stub );
add_filter( 'wp_die_ajax_handler', $cf_b_die_stub );
add_filter( 'wp_die_json_handler', $cf_b_die_stub );
add_filter( 'wp_redirect', $cf_b_redirect_stub, 10, 2 );
$cf_b_failure_row = array(
	'time'      => time(),
	'to'        => 'forget@example.com',
	'subject'   => 'Stored subject',
	'error'     => 'Old error',
	'funnel'    => 'Old funnel',
	'funnel_id' => 0,
	'step'      => 'Old step',
	'step_id'   => 0,
	'data'      => array( 'email' => 'forget@example.com' ),
);
update_option( Checkflow_Branches::FAILED_EMAILS_OPTION, array( $cf_b_failure_row ), false );
wp_set_current_user( 0 );
$_POST['failure']     = '0';
$_REQUEST['failure']  = '0';
$cf_b_forget_denied = '';
try {
	Checkflow_Admin::forget_failed_email();
} catch ( Cf_Test_Die $cf_b_die ) {
	$cf_b_forget_denied = $cf_b_die->getMessage();
}
cf_test_assert( 'forgetting a failed email refuses a user without manage_woocommerce', 'Not allowed.' === $cf_b_forget_denied && 1 === count( Checkflow_Branches::failed_emails() ), $cf_b_forget_denied );
wp_set_current_user( 1 );
$_POST['_wpnonce']    = 'bad-nonce';
$_REQUEST['_wpnonce'] = 'bad-nonce';
$cf_b_forget_nonce = '';
try {
	Checkflow_Admin::forget_failed_email();
} catch ( Cf_Test_Die $cf_b_die ) {
	$cf_b_forget_nonce = $cf_b_die->getMessage();
}
cf_test_assert( 'forgetting a failed email refuses a bad nonce', false !== stripos( $cf_b_forget_nonce, 'expired' ) && 1 === count( Checkflow_Branches::failed_emails() ), $cf_b_forget_nonce );
$_POST['_wpnonce']    = wp_create_nonce( 'checkflow_forget_failed_email' );
$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
$cf_b_redirect = array( 'url' => '', 'status' => 0 );
try {
	Checkflow_Admin::forget_failed_email();
} catch ( Cf_Test_Die $cf_b_die ) {
	// Redirect captured by the filter.
}
cf_test_assert(
	'a valid forget action removes the stored failure and redirects to the Health screen',
	false !== strpos( $cf_b_redirect['url'], 'page=checkflow-health' ) && false !== strpos( $cf_b_redirect['url'], 'checkflow_msg=removed' )
		&& 0 === count( Checkflow_Branches::failed_emails() ),
	$cf_b_redirect['url']
);
update_option( Checkflow_Branches::FAILED_EMAILS_OPTION, array( $cf_b_failure_row ), false );
$_POST['failure']     = '9';
$_REQUEST['failure']  = '9';
$cf_b_redirect = array( 'url' => '', 'status' => 0 );
try {
	Checkflow_Admin::forget_failed_email();
} catch ( Cf_Test_Die $cf_b_die ) {
	// Redirect captured by the filter.
}
cf_test_assert(
	'forgetting a missing failure reports an error and keeps the stored row',
	false !== strpos( $cf_b_redirect['url'], 'checkflow_msg=error' ) && 1 === count( Checkflow_Branches::failed_emails() ),
	$cf_b_redirect['url']
);
remove_filter( 'wp_die_handler', $cf_b_die_stub );
remove_filter( 'wp_die_ajax_handler', $cf_b_die_stub );
remove_filter( 'wp_die_json_handler', $cf_b_die_stub );
remove_filter( 'wp_redirect', $cf_b_redirect_stub, 10 );
unset( $_POST['failure'], $_REQUEST['failure'], $_POST['_wpnonce'], $_REQUEST['_wpnonce'] );
wp_set_current_user( 0 );

Checkflow_Branches::clear_failed_emails();
update_option(
	Checkflow_Branches::FAILED_EMAILS_OPTION,
	array(
		array(
			'time'      => time(),
			'to'        => 'not-an-email',
			'subject'   => 'Stored subject',
			'error'     => 'Old error',
			'funnel'    => 'Old funnel',
			'funnel_id' => 999999,
			'step'      => 'Old step',
			'step_id'   => 999999,
			'data'      => array( 'email' => 'old@example.com' ),
		),
	),
	false
);
$cf_b_bad_resend = Checkflow_Branches::resend_failed_email( 0 );
cf_test_assert(
	'resending a stored failure with only an invalid recipient fails and keeps the row',
	is_wp_error( $cf_b_bad_resend ) && 'checkflow_failure_recipient' === $cf_b_bad_resend->get_error_code() && 1 === count( Checkflow_Branches::failed_emails() )
);
Checkflow_Branches::clear_failed_emails();
update_option(
	Checkflow_Branches::FAILED_EMAILS_OPTION,
	array(
		array(
			'time'      => time(),
			'to'        => 'old@example.com',
			'subject'   => 'Stored subject',
			'error'     => 'Old error',
			'funnel'    => 'Old funnel',
			'funnel_id' => 999999,
			'step'      => 'Old step',
			'step_id'   => 999999,
			'data'      => array( 'email' => 'old@example.com', 'plan' => 'pro' ),
		),
	),
	false
);
$cf_b_resend_mail = array();
$cf_b_resend_stub = function ( $return, $atts ) use ( &$cf_b_resend_mail ) {
	$cf_b_resend_mail[] = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $cf_b_resend_stub, 10, 2 );
$cf_b_fallback_resend = Checkflow_Branches::resend_failed_email( 0 );
remove_filter( 'pre_wp_mail', $cf_b_resend_stub, 10 );
cf_test_assert(
	'a resend without a saved step uses the stored subject and summary',
	true === $cf_b_fallback_resend && 1 === count( $cf_b_resend_mail )
		&& 'Stored subject' === ( isset( $cf_b_resend_mail[0]['subject'] ) ? $cf_b_resend_mail[0]['subject'] : '' )
		&& false !== strpos( isset( $cf_b_resend_mail[0]['message'] ) ? $cf_b_resend_mail[0]['message'] : '', 'Funnel: Old funnel' )
		&& false !== strpos( $cf_b_resend_mail[0]['message'], 'Step: Old step' )
		&& false !== strpos( $cf_b_resend_mail[0]['message'], 'email: old@example.com' )
		&& 0 === count( Checkflow_Branches::failed_emails() ),
	wp_json_encode( $cf_b_resend_mail )
);
$cf_b_limit_low  = function () {
	return 0;
};
$cf_b_limit_high = function () {
	return 999999;
};
add_filter( 'checkflow_failed_email_limit', $cf_b_limit_low );
cf_test_eq( 'the failed email limit clamps a low value to one', Checkflow_Branches::failed_email_limit(), 1 );
remove_filter( 'checkflow_failed_email_limit', $cf_b_limit_low );
add_filter( 'checkflow_failed_email_limit', $cf_b_limit_high );
cf_test_eq( 'the failed email limit clamps a high value to 5000', Checkflow_Branches::failed_email_limit(), 5000 );
remove_filter( 'checkflow_failed_email_limit', $cf_b_limit_high );

Checkflow_Branches::clear_failed_emails();
if ( $cf_b_session ) {
	$cf_b_session->set( 'checkflow_data', is_array( $cf_b_data_before ) ? $cf_b_data_before : array() );
	$cf_b_session->set( 'checkflow_form_flash', is_array( $cf_b_flash_before ) ? $cf_b_flash_before : array() );
	$cf_b_session->set( 'checkflow_form_seen', is_array( $cf_b_seen_before ) ? $cf_b_seen_before : array() );
}
Checkflow_Repository::delete( $cf_b_id );
Checkflow_Repository::flush_cache();
$cf_reset_resolver();
set_query_var( 'cf_funnel', '' );
set_query_var( 'cf_step', '' );
$_GET     = $cf_b_get_before;
$_POST    = $cf_b_post_before;
$_REQUEST = $cf_b_request_before;
$_COOKIE  = $cf_b_cookie_before;
$_SERVER['REQUEST_METHOD'] = $cf_b_method_before;
if ( $cf_b_screen_before ) {
	$GLOBALS['current_screen'] = $cf_b_screen_before;
} else {
	unset( $GLOBALS['current_screen'] );
}
wp_set_current_user( 0 );

// ---------------------------------------------------------------------------
// 89. P1.9 Step types: registration, filter, duplicate keys, render callback
// and shared routing, conditions, variants and analytics.
// ---------------------------------------------------------------------------
$cf_st_get_before     = $_GET;
$cf_st_post_before    = $_POST;
$cf_st_request_before = $_REQUEST;
$cf_st_cookie_before  = $_COOKIE;
$cf_st_method_before  = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$cf_st_session        = function_exists( 'WC' ) && WC() && WC()->session ? WC()->session : null;
$cf_st_session_keys   = array( 'checkflow_funnel_id', 'checkflow_funnel', 'checkflow_step_id', 'checkflow_step_key', 'checkflow_variant_id' );
$cf_st_session_before = array();
if ( $cf_st_session ) {
	foreach ( $cf_st_session_keys as $cf_st_session_key ) {
		$cf_st_session_before[ $cf_st_session_key ] = $cf_st_session->get( $cf_st_session_key, null );
	}
}

$cf_st_builtin = Checkflow_Step_Types::built_in();
cf_test_assert(
	'the step type registry lists all seven built-in types',
	7 === count( $cf_st_builtin ) && isset( $cf_st_builtin['cart'], $cf_st_builtin['checkout'], $cf_st_builtin['thankyou'], $cf_st_builtin['offer'], $cf_st_builtin['login'], $cf_st_builtin['custom'], $cf_st_builtin['landing'] ),
	wp_json_encode( array_keys( $cf_st_builtin ) )
);
cf_test_assert(
	'only the five built-in commerce types use a WooCommerce component',
	Checkflow_Step_Types::uses_commerce( 'cart' ) && Checkflow_Step_Types::uses_commerce( 'checkout' ) && Checkflow_Step_Types::uses_commerce( 'thankyou' ) && Checkflow_Step_Types::uses_commerce( 'offer' ) && Checkflow_Step_Types::uses_commerce( 'login' )
		&& ! Checkflow_Step_Types::uses_commerce( 'custom' ) && ! Checkflow_Step_Types::uses_commerce( 'landing' )
);
cf_test_assert( 'Type keys are cleaned for lookup and malformed keys do not exist', Checkflow_Step_Types::exists( 'Checkout' ) && ! Checkflow_Step_Types::exists( 'missing_type' ) && ! Checkflow_Step_Types::exists( array( 'checkout' ) ) && ! Checkflow_Step_Types::uses_commerce( array( 'checkout' ) ) && null === Checkflow_Step_Types::renderer( array( 'checkout' ) ) );

$cf_st_render_args = array();
$cf_st_render_cb  = function ( $step, $funnel, $settings, $order ) use ( &$cf_st_render_args ) {
	$cf_st_render_args[] = array(
		'step'   => $step->key,
		'type'   => $step->type,
		'funnel' => $funnel ? (int) $funnel->id : 0,
		'tag'    => isset( $settings['tag'] ) ? $settings['tag'] : '',
		'order'  => $order,
	);
	return '<p class="cf-p19">' . esc_html( $step->key ) . ':' . esc_html( isset( $settings['tag'] ) ? $settings['tag'] : '' ) . '</p>';
};
$cf_st_registered = checkflow_register_step_type(
	' CF P19 Addon! ',
	array(
		'label'  => '<b>P19 Addon</b> Label',
		'render' => $cf_st_render_cb,
	)
);
cf_test_assert(
	'registration cleans the key, strips label tags and keeps the render callback',
	true === $cf_st_registered && Checkflow_Step_Types::exists( 'cfp19addon' ) && 'P19 Addon Label' === Checkflow_Step_Types::labels()['cfp19addon'] && Checkflow_Step_Types::renderer( 'cfp19addon' ) === $cf_st_render_cb,
	wp_json_encode( Checkflow_Step_Types::labels() )
);
cf_test_assert( 'a registered step type does not use a WooCommerce component', ! Checkflow_Step_Types::uses_commerce( 'cfp19addon' ) );

cf_test_assert(
	'empty, non-scalar and built-in keys are refused',
	! checkflow_register_step_type( '', array( 'label' => 'Empty' ) )
		&& ! checkflow_register_step_type( array( 'bad' ), array( 'label' => 'Array key' ) )
		&& ! checkflow_register_step_type( 'checkout', array( 'label' => 'Hijacked' ) )
		&& ! checkflow_register_step_type( 'Checkout', array( 'label' => 'Hijacked' ) )
);

cf_test_assert( 'a missing label falls back to the type key', checkflow_register_step_type( 'cf_p19_plain', array( 'render' => 'not-a-callable' ) ) && 'cf_p19_plain' === Checkflow_Step_Types::labels()['cf_p19_plain'] && null === Checkflow_Step_Types::renderer( 'cf_p19_plain' ) );
cf_test_assert(
	'malformed label and render arguments fall back safely',
	checkflow_register_step_type( 'cf_p19_badargs', array( 'label' => array( 'bad' ), 'render' => array( 'bad' ) ) )
		&& 'cf_p19_badargs' === Checkflow_Step_Types::labels()['cf_p19_badargs'] && null === Checkflow_Step_Types::renderer( 'cf_p19_badargs' )
);

$cf_st_first_cb = function () {
	return 'first-render';
};
$cf_st_second_cb = function () {
	return 'second-render';
};
$cf_st_dup_first = checkflow_register_step_type( 'cf_p19_dup', array( 'label' => 'First type', 'render' => $cf_st_first_cb ) );
$cf_st_dup_next  = checkflow_register_step_type( 'cf_p19_dup', array( 'label' => 'Second type', 'render' => $cf_st_second_cb ) );
$cf_st_dup_step  = new Checkflow_Step();
$cf_st_dup_step->key  = 'dup';
$cf_st_dup_step->type = 'cf_p19_dup';
cf_test_assert(
	'a duplicate add-on type is refused and the first registration stays',
	true === $cf_st_dup_first && false === $cf_st_dup_next && 'First type' === Checkflow_Step_Types::labels()['cf_p19_dup']
		&& Checkflow_Step_Types::renderer( 'cf_p19_dup' ) === $cf_st_first_cb
		&& 'first-render' === Checkflow_Steps::default_content( $cf_st_dup_step, null, array(), null ),
	wp_json_encode( Checkflow_Step_Types::labels() )
);

$cf_st_filter = function ( $types ) {
	$types[' cf_p19_filter! '] = array(
		'label'  => 'Filter Label',
		'render' => function ( $step ) {
			return 'filter:' . $step->key;
		},
	);
	$types['cf_p19_badfilter'] = array( 'label' => array( 'bad' ) );
	$types['']                 = array( 'label' => 'Empty key' );
	return $types;
};
add_filter( 'checkflow_step_types', $cf_st_filter, 10, 1 );
$cf_st_all_after_filter = Checkflow_Step_Types::all();
cf_test_assert(
	'the step types filter adds a type, strips its label and skips an empty key',
	isset( $cf_st_all_after_filter['cf_p19_filter'] ) && 'Filter Label' === $cf_st_all_after_filter['cf_p19_filter']['label']
		&& is_callable( $cf_st_all_after_filter['cf_p19_filter']['render'] ) && 'cf_p19_badfilter' === $cf_st_all_after_filter['cf_p19_badfilter']['label']
		&& ! isset( $cf_st_all_after_filter[''] ) && 'Checkout' === $cf_st_all_after_filter['checkout']['label'],
	wp_json_encode( array_keys( $cf_st_all_after_filter ) )
);
$cf_st_filter_step = new Checkflow_Step();
$cf_st_filter_step->key  = 'filtered';
$cf_st_filter_step->type = 'cf_p19_filter';
cf_test_eq( 'a filtered step type renders its callback', Checkflow_Steps::default_content( $cf_st_filter_step, null, array(), null ), 'filter:filtered' );
remove_filter( 'checkflow_step_types', $cf_st_filter, 10 );
$cf_st_bad_filter = function () {
	return 'not-an-array';
};
add_filter( 'checkflow_step_types', $cf_st_bad_filter, 10, 1 );
$cf_st_all_after_bad_filter = Checkflow_Step_Types::all();
cf_test_assert(
	'a filter that returns a non-array leaves the registry unchanged',
	isset( $cf_st_all_after_bad_filter['checkout'] ) && isset( $cf_st_all_after_bad_filter['cfp19addon'] ) && ! isset( $cf_st_all_after_bad_filter['0'] ) && ! isset( $cf_st_all_after_bad_filter['cf_p19_filter'] ),
	wp_json_encode( array_keys( $cf_st_all_after_bad_filter ) )
);
remove_filter( 'checkflow_step_types', $cf_st_bad_filter, 10 );

checkflow_register_step_type( 'cf_p19_render', array( 'label' => 'P19 Render', 'render' => $cf_st_render_cb ) );
checkflow_register_step_type( 'cf_p19_array', array( 'label' => 'Array Render', 'render' => function () { return array( 'not', 'a', 'string' ); } ) );
checkflow_register_step_type( 'cf_p19_boom', array( 'label' => 'Boom Render', 'render' => function () { throw new RuntimeException( 'render exploded' ); } ) );
$cf_st_slug = 'harness-types-' . wp_rand( 10000, 99999 );
$cf_st_id   = Checkflow_Repository::save(
	array(
		'name'     => 'Harness step types',
		'slug'     => $cf_st_slug,
		'status'   => 'active',
		'priority' => 95,
		'settings' => array(),
	)
);
Checkflow_Repository::save_steps(
	$cf_st_id,
	array(
		array(
			'key'      => 'bonus',
			'type'     => 'cf_p19_render',
			'title'    => 'Bonus step',
			'settings' => array(
				'body'            => 'Intro copy',
				'hide_default'    => 1,
				'tag'             => 'step-default',
				'conditions'      => array( array( 'source' => 'data.plan', 'operator' => 'is', 'value' => 'pro' ) ),
				'skip_conditions' => array( array( 'source' => 'data.blocked', 'operator' => 'is', 'value' => '1' ) ),
			),
			'variants' => array(
				array( 'label' => 'Control', 'weight' => 100, 'settings' => array( 'tag' => 'control' ) ),
				array( 'label' => 'Alt', 'weight' => 0, 'settings' => array( 'tag' => 'alt' ) ),
			),
		),
		array( 'key' => 'finish', 'type' => 'custom', 'title' => 'Finish', 'settings' => array(), 'variants' => array() ),
	)
);
Checkflow_Repository::flush_cache();
$cf_st_funnel = Checkflow_Repository::get_by_slug( $cf_st_slug );
$cf_st_bonus  = $cf_st_funnel ? $cf_st_funnel->step( 'bonus' ) : null;
$cf_st_finish = $cf_st_funnel ? $cf_st_funnel->step( 'finish' ) : null;
cf_test_assert( 'the add-on test funnel has its registered step and finish step', $cf_st_funnel && $cf_st_bonus && $cf_st_finish && 'cf_p19_render' === $cf_st_bonus->type );
$cf_st_variants = $cf_st_bonus ? $cf_st_bonus->variants() : array();
$cf_st_control  = isset( $cf_st_variants[0] ) ? $cf_st_variants[0] : null;
$cf_st_alt      = isset( $cf_st_variants[1] ) ? $cf_st_variants[1] : null;
cf_test_assert( 'the add-on step keeps its two variants', $cf_st_control && $cf_st_alt && $cf_st_control->label === 'Control' && $cf_st_alt->label === 'Alt' );

$cf_reset_resolver();
set_query_var( 'cf_funnel', $cf_st_slug );
set_query_var( 'cf_step', 'bonus' );
Checkflow_Resolver::resolve();
$cf_st_resolved = Checkflow_Resolver::step();
$cf_st_next     = $cf_st_funnel ? $cf_st_funnel->next_step( $cf_st_bonus ) : null;
cf_test_assert(
	'the shared resolver and journey route to an add-on step and its next step',
	$cf_st_resolved && 'bonus' === $cf_st_resolved->key && 'cf_p19_render' === $cf_st_resolved->type
		&& Checkflow_Resolver::funnel() && (int) Checkflow_Resolver::funnel()->id === $cf_st_id
		&& false !== strpos( $cf_st_bonus->url(), $cf_st_slug ) && false !== strpos( $cf_st_bonus->url(), 'bonus' )
		&& $cf_st_next && 'finish' === $cf_st_next->key,
	wp_json_encode( array( 'key' => $cf_st_resolved ? $cf_st_resolved->key : '', 'next' => $cf_st_next ? $cf_st_next->key : '' ) )
);

$_GET = array();
$_POST = array();
wp_set_current_user( 0 );
$cf_st_bonus_pick = clone $cf_st_bonus;
$cf_st_pick_variant = Checkflow_Variants::for_step( $cf_st_bonus_pick );
cf_test_assert( 'the shared variant picker serves a variant of an add-on step', $cf_st_pick_variant && $cf_st_pick_variant->id === $cf_st_control->id && 'Control' === $cf_st_pick_variant->label, wp_json_encode( $cf_st_pick_variant ) );
$cf_st_render_args = array();
$cf_st_html = Checkflow_Steps::render( $cf_st_funnel, $cf_st_bonus_pick );
$cf_st_last_args = $cf_st_render_args ? end( $cf_st_render_args ) : array();
cf_test_assert(
	'the editor renderer runs the add-on callback with the merged variant settings',
	false !== strpos( $cf_st_html, 'Intro copy' ) && false !== strpos( $cf_st_html, '<p class="cf-p19">bonus:control</p>' )
		&& false !== strpos( $cf_st_html, 'checkflow--cf_p19_render' )
		&& 'bonus' === ( isset( $cf_st_last_args['step'] ) ? $cf_st_last_args['step'] : '' )
		&& 'cf_p19_render' === ( isset( $cf_st_last_args['type'] ) ? $cf_st_last_args['type'] : '' )
		&& $cf_st_id === ( isset( $cf_st_last_args['funnel'] ) ? $cf_st_last_args['funnel'] : 0 )
		&& 'control' === ( isset( $cf_st_last_args['tag'] ) ? $cf_st_last_args['tag'] : '' )
		&& null === ( isset( $cf_st_last_args['order'] ) ? $cf_st_last_args['order'] : null ),
	$cf_st_html
);
cf_test_assert( 'hide_default does not hide an add-on step and it shows no secure-checkout footer', false !== strpos( $cf_st_html, '<p class="cf-p19">bonus:control</p>' ) && false === Checkflow_Steps::shows_secure_footer( $cf_st_funnel, $cf_st_bonus ) );

wp_set_current_user( 1 );
$_GET = array( 'cf_preview' => wp_create_nonce( 'checkflow_preview' ), 'cf_variant' => (string) $cf_st_alt->id );
$cf_st_bonus_alt = clone $cf_st_bonus;
$cf_st_alt_variant = Checkflow_Variants::for_step( $cf_st_bonus_alt );
$cf_st_html_alt = Checkflow_Steps::render( $cf_st_funnel, $cf_st_bonus_alt );
$cf_st_last_alt = $cf_st_render_args ? end( $cf_st_render_args ) : array();
cf_test_assert(
	'a preview variant overrides the add-on step and reaches the render callback',
	$cf_st_alt_variant && $cf_st_alt_variant->id === $cf_st_alt->id && 'Alt' === $cf_st_alt_variant->label
		&& false !== strpos( $cf_st_html_alt, '<p class="cf-p19">bonus:alt</p>' ) && 'alt' === ( isset( $cf_st_last_alt['tag'] ) ? $cf_st_last_alt['tag'] : '' ),
	$cf_st_html_alt
);
$_GET = array();
wp_set_current_user( 0 );

$cf_st_plain_step = new Checkflow_Step();
$cf_st_plain_step->key  = 'plain';
$cf_st_plain_step->type = 'cf_p19_plain';
$cf_st_array_step = new Checkflow_Step();
$cf_st_array_step->key  = 'array';
$cf_st_array_step->type = 'cf_p19_array';
$cf_st_boom_step = new Checkflow_Step();
$cf_st_boom_step->key  = 'boom';
$cf_st_boom_step->type = 'cf_p19_boom';
cf_test_eq( 'a type without a render callback has empty default content', Checkflow_Steps::default_content( $cf_st_plain_step, null, array(), null ), '' );
cf_test_eq( 'a non-scalar render callback result becomes empty content', Checkflow_Steps::default_content( $cf_st_array_step, null, array(), null ), '' );
cf_test_eq( 'a throwing render callback falls back to empty content', Checkflow_Steps::default_content( $cf_st_boom_step, null, array(), null ), '' );

$cf_st_cond = clone $cf_st_bonus;
cf_test_assert(
	'shared conditions gate an add-on step by its show and skip rules',
	true === Checkflow_Conditions::step_matches( $cf_st_cond, array( 'data' => array( 'plan' => 'pro', 'blocked' => '0' ) ) )
		&& false === Checkflow_Conditions::step_matches( $cf_st_cond, array( 'data' => array( 'plan' => 'basic', 'blocked' => '0' ) ) )
		&& false === Checkflow_Conditions::step_matches( $cf_st_cond, array( 'data' => array( 'plan' => 'pro', 'blocked' => '1' ) ) )
);

global $wpdb;
$cf_st_events_table = Checkflow_Schema::table( 'events' );
$cf_st_events_before = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$cf_st_events_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
Checkflow_Commerce::persist_context();
Checkflow_Steps::track_view();
$cf_st_event = $wpdb->get_row( $wpdb->prepare( "SELECT id, funnel_id, step_id, variant_id, event FROM {$cf_st_events_table} WHERE id > %d AND funnel_id = %d ORDER BY id DESC LIMIT 1", $cf_st_events_before, $cf_st_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
cf_test_assert(
	'shared analytics record a view for the add-on step with its variant',
	$cf_st_event && 'view' === $cf_st_event->event && (int) $cf_st_event->funnel_id === $cf_st_id
		&& (int) $cf_st_event->step_id === (int) $cf_st_bonus->id && (int) $cf_st_event->variant_id > 0,
	wp_json_encode( $cf_st_event )
);
if ( $cf_st_event ) {
	$wpdb->delete( $cf_st_events_table, array( 'id' => (int) $cf_st_event->id ), array( '%d' ) );
}

// Preview, administrator and bot requests do not create A/B view events.
$cf_st_excluded_before = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$cf_st_events_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
wp_set_current_user( 1 );
Checkflow_Steps::track_view();
wp_set_current_user( 0 );
$cf_st_excluded_after = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$cf_st_events_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
cf_test_eq( 'administrator traffic is not tracked as a view', $cf_st_excluded_after, $cf_st_excluded_before );

$cf_st_saved_ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : null;
$_SERVER['HTTP_USER_AGENT'] = 'Googlebot/2.1 (+http://www.google.com/bot.html)';
$cf_st_excluded_before = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$cf_st_events_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
Checkflow_Steps::track_view();
if ( null === $cf_st_saved_ua ) {
	unset( $_SERVER['HTTP_USER_AGENT'] );
} else {
	$_SERVER['HTTP_USER_AGENT'] = $cf_st_saved_ua;
}
$cf_st_excluded_after = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$cf_st_events_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
cf_test_eq( 'bot traffic is not tracked as a view', $cf_st_excluded_after, $cf_st_excluded_before );

$cf_st_saved_get = $_GET;
$_GET = array( 'cf_preview' => '1' );
$cf_st_excluded_before = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$cf_st_events_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
Checkflow_Steps::track_view();
$_GET = $cf_st_saved_get;
$cf_st_excluded_after = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$cf_st_events_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
cf_test_eq( 'preview traffic is not tracked as a view', $cf_st_excluded_after, $cf_st_excluded_before );

Checkflow_Repository::delete( $cf_st_id );
Checkflow_Repository::flush_cache();
$cf_reset_resolver();
set_query_var( 'cf_funnel', '' );
set_query_var( 'cf_step', '' );
if ( $cf_st_session ) {
	foreach ( $cf_st_session_before as $cf_st_session_key => $cf_st_session_value ) {
		$cf_st_session->set( $cf_st_session_key, $cf_st_session_value );
	}
}
$_GET     = $cf_st_get_before;
$_POST    = $cf_st_post_before;
$_REQUEST = $cf_st_request_before;
$_COOKIE  = $cf_st_cookie_before;
$_SERVER['REQUEST_METHOD'] = $cf_st_method_before;
wp_set_current_user( 0 );

// ---------------------------------------------------------------------------
// 90. P1.10 Variants: sticky assignment, weights, UTC schedules, auto-stop
// winner for new visitors, closed winner schedule and preview.
// ---------------------------------------------------------------------------
$cf_v_get_before     = $_GET;
$cf_v_post_before    = $_POST;
$cf_v_request_before = $_REQUEST;
$cf_v_cookie_before  = $_COOKIE;
$cf_v_method_before  = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$cf_v_user_before    = get_current_user_id();
$cf_v_assign_prop    = new ReflectionProperty( 'Checkflow_Variants', 'assignments' );
$cf_v_assign_prop->setAccessible( true );
$cf_v_resolved_prop  = new ReflectionProperty( 'Checkflow_Variants', 'resolved' );
$cf_v_resolved_prop->setAccessible( true );
$cf_v_assign_before   = $cf_v_assign_prop->getValue();
$cf_v_resolved_before = $cf_v_resolved_prop->getValue();
$cf_v_reset = function ( $assignments = null, $resolved = array() ) use ( $cf_v_assign_prop, $cf_v_resolved_prop ) {
	$cf_v_assign_prop->setValue( null, $assignments );
	$cf_v_resolved_prop->setValue( null, $resolved );
};
global $wpdb;
$cf_v_visitors_table = Checkflow_Schema::table( 'visitors' );
$cf_v_events_table   = Checkflow_Schema::table( 'events' );
$cf_v_sid            = checkflow_sid();
$cf_v_visitor_before = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$cf_v_visitors_table} WHERE session_id = %s", $cf_v_sid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

$cf_v_make = function ( $label, $weight, $id = 0 ) {
	$variant = new Checkflow_Variant();
	$variant->id     = $id;
	$variant->label  = $label;
	$variant->weight = $weight;
	return $variant;
};
$cf_v_zero = $cf_v_make( 'Zero', 0, 1 );
$cf_v_full = $cf_v_make( 'Full', 100, 2 );
$cf_v_zero_ok = true;
for ( $i = 0; $i < 30; $i++ ) {
	$cf_v_pick_one = Checkflow_Variants::pick( array( $cf_v_zero, $cf_v_full ) );
	if ( ! $cf_v_pick_one || 'Full' !== $cf_v_pick_one->label ) {
		$cf_v_zero_ok = false;
	}
}
cf_test_assert( 'a weight-0 variant is never picked while another variant has positive weight', $cf_v_zero_ok );
$cf_v_negative_ok = true;
for ( $i = 0; $i < 10; $i++ ) {
	$cf_v_pick_neg = Checkflow_Variants::pick( array( $cf_v_make( 'Negative', -10, 3 ), $cf_v_full ) );
	if ( ! $cf_v_pick_neg || 'Full' !== $cf_v_pick_neg->label ) {
		$cf_v_negative_ok = false;
	}
}
cf_test_assert( 'a negative weight is treated as zero', $cf_v_negative_ok );
$cf_v_all_zero = Checkflow_Variants::pick( array( $cf_v_zero, $cf_v_make( 'Zero two', 0, 4 ) ) );
cf_test_assert( 'when every weight is zero a configured variant is still returned', $cf_v_all_zero && in_array( $cf_v_all_zero->label, array( 'Zero', 'Zero two' ), true ), wp_json_encode( $cf_v_all_zero ) );
cf_test_assert( 'pick returns null for an empty list', null === Checkflow_Variants::pick( array() ) );

$cf_v_one   = $cf_v_make( 'One', 1, 5 );
$cf_v_three = $cf_v_make( 'Three', 3, 6 );
$cf_v_seen  = array( 'One' => 0, 'Three' => 0 );
$cf_v_sum_ok = true;
for ( $i = 0; $i < 100; $i++ ) {
	$cf_v_pick_sum = Checkflow_Variants::pick( array( $cf_v_one, $cf_v_three ) );
	if ( ! $cf_v_pick_sum || ! isset( $cf_v_seen[ $cf_v_pick_sum->label ] ) ) {
		$cf_v_sum_ok = false;
		break;
	}
	$cf_v_seen[ $cf_v_pick_sum->label ]++;
}
cf_test_assert( 'weights that do not sum to 100 both take part in the rotation', $cf_v_sum_ok && $cf_v_seen['One'] > 0 && $cf_v_seen['Three'] > 0, wp_json_encode( $cf_v_seen ) );

cf_test_eq( 'schedule_timestamp parses a UTC datetime-local value', Checkflow_Variants::schedule_timestamp( '2000-01-01T00:00' ), 946684800 );
cf_test_eq( 'schedule_timestamp parses a stored UTC datetime', Checkflow_Variants::schedule_timestamp( '2000-01-01 00:00:00' ), 946684800 );
cf_test_eq( 'schedule_timestamp keeps an explicit UTC offset', Checkflow_Variants::schedule_timestamp( '2000-01-01T02:00:00+02:00' ), 946684800 );
cf_test_eq( 'schedule_timestamp returns zero for an empty value', Checkflow_Variants::schedule_timestamp( '' ), 0 );
cf_test_eq( 'schedule_timestamp returns zero for unreadable text', Checkflow_Variants::schedule_timestamp( 'not-a-date' ), 0 );
cf_test_eq( 'schedule_timestamp returns zero for a non-scalar value', Checkflow_Variants::schedule_timestamp( array( '2000-01-01' ) ), 0 );
$cf_v_bad_schedule = new Checkflow_Variant();
$cf_v_bad_schedule->settings = array( 'schedule_start' => array( 'bad' ), 'schedule_end' => array( 'bad' ) );
cf_test_assert( 'a malformed schedule value is ignored without a PHP error', Checkflow_Variants::is_scheduled_in( $cf_v_bad_schedule ) );

$cf_v_slug = 'harness-variants-' . wp_rand( 10000, 99999 );
$cf_v_id   = Checkflow_Repository::save(
	array(
		'name'     => 'Harness variants',
		'slug'     => $cf_v_slug,
		'status'   => 'active',
		'priority' => 95,
		'settings' => array(),
	)
);
Checkflow_Repository::save_steps(
	$cf_v_id,
	array(
		array(
			'key'      => 'pick',
			'type'     => 'custom',
			'title'    => 'Pick',
			'settings' => array(),
			'variants' => array(
				array( 'label' => 'Control', 'weight' => 50, 'settings' => array( 'tag' => 'control' ) ),
				array( 'label' => 'Alt', 'weight' => 50, 'settings' => array( 'tag' => 'alt' ) ),
			),
		),
		array(
			'key'      => 'auto',
			'type'     => 'custom',
			'title'    => 'Auto',
			'settings' => array( 'variant_autostop' => 1 ),
			'variants' => array(
				array( 'label' => 'Control', 'weight' => 50, 'settings' => array() ),
				array( 'label' => 'Winner', 'weight' => 50, 'settings' => array() ),
			),
		),
	)
);
Checkflow_Repository::flush_cache();
$cf_v_funnel = Checkflow_Repository::get_by_slug( $cf_v_slug );
$cf_v_pick_step = $cf_v_funnel ? $cf_v_funnel->step( 'pick' ) : null;
$cf_v_auto_step = $cf_v_funnel ? $cf_v_funnel->step( 'auto' ) : null;
$cf_v_pick_variants = $cf_v_pick_step ? $cf_v_pick_step->variants() : array();
$cf_v_auto_variants = $cf_v_auto_step ? $cf_v_auto_step->variants() : array();
$cf_v_pick_control  = isset( $cf_v_pick_variants[0] ) ? $cf_v_pick_variants[0] : null;
$cf_v_pick_alt      = isset( $cf_v_pick_variants[1] ) ? $cf_v_pick_variants[1] : null;
$cf_v_auto_control  = isset( $cf_v_auto_variants[0] ) ? $cf_v_auto_variants[0] : null;
$cf_v_auto_winner   = isset( $cf_v_auto_variants[1] ) ? $cf_v_auto_variants[1] : null;
cf_test_assert( 'the variants test funnel has both steps and their variants', $cf_v_pick_step && $cf_v_auto_step && $cf_v_pick_control && $cf_v_pick_alt && $cf_v_auto_control && $cf_v_auto_winner );

$_GET = array();
$_POST = array();
wp_set_current_user( 0 );
$cf_v_reset( array(), array() );
$cf_v_first = Checkflow_Variants::for_step( clone $cf_v_pick_step );
$cf_v_first_assign = Checkflow_Variants::assignments();
cf_test_assert(
	'a new visitor gets a variant and the pick is stored',
	$cf_v_first && in_array( $cf_v_first->id, array( $cf_v_pick_control->id, $cf_v_pick_alt->id ), true )
		&& isset( $cf_v_first_assign[ $cf_v_pick_step->id ] ) && (int) $cf_v_first_assign[ $cf_v_pick_step->id ] === (int) $cf_v_first->id,
	wp_json_encode( $cf_v_first_assign )
);
$cf_v_reset( null, array() );
$cf_v_again = Checkflow_Variants::for_step( clone $cf_v_pick_step );
cf_test_assert( 'a returning visitor keeps the stored variant from the database', $cf_v_again && (int) $cf_v_again->id === (int) $cf_v_first->id, wp_json_encode( $cf_v_again ) );

$cf_v_pick_alt->weight = 0;
$cf_v_pick_control->weight = 100;
$cf_v_reset( array( $cf_v_pick_step->id => $cf_v_pick_alt->id ), array() );
$cf_v_sticky_zero = Checkflow_Variants::for_step( clone $cf_v_pick_step );
cf_test_assert( 'a stored assignment keeps its variant after its weight becomes 0', $cf_v_sticky_zero && (int) $cf_v_sticky_zero->id === (int) $cf_v_pick_alt->id, wp_json_encode( $cf_v_sticky_zero ) );
$cf_v_new_only_control = true;
for ( $i = 0; $i < 15; $i++ ) {
	$cf_v_reset( array(), array() );
	$cf_v_new_pick = Checkflow_Variants::for_step( clone $cf_v_pick_step );
	if ( ! $cf_v_new_pick || (int) $cf_v_new_pick->id !== (int) $cf_v_pick_control->id ) {
		$cf_v_new_only_control = false;
	}
}
cf_test_assert( 'a new visitor never gets a weight-0 variant while another variant is open', $cf_v_new_only_control );
$cf_v_pick_alt->weight = 50;
$cf_v_pick_control->weight = 50;

$cf_v_pick_alt->settings['schedule_end'] = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
$cf_v_reset( array( $cf_v_pick_step->id => $cf_v_pick_alt->id ), array() );
$cf_v_expired = Checkflow_Variants::for_step( clone $cf_v_pick_step );
$cf_v_expired_assign = Checkflow_Variants::assignments();
cf_test_assert(
	'an assignment outside its schedule falls back and stores the open variant',
	$cf_v_expired && (int) $cf_v_expired->id === (int) $cf_v_pick_control->id
		&& isset( $cf_v_expired_assign[ $cf_v_pick_step->id ] ) && (int) $cf_v_expired_assign[ $cf_v_pick_step->id ] === (int) $cf_v_pick_control->id,
	wp_json_encode( $cf_v_expired_assign )
);
unset( $cf_v_pick_alt->settings['schedule_end'] );

$cf_v_pick_alt->settings['schedule_start'] = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
$cf_v_future_only_control = true;
for ( $i = 0; $i < 8; $i++ ) {
	$cf_v_reset( array(), array() );
	$cf_v_sched_pick = Checkflow_Variants::for_step( clone $cf_v_pick_step );
	if ( ! $cf_v_sched_pick || (int) $cf_v_sched_pick->id !== (int) $cf_v_pick_control->id ) {
		$cf_v_future_only_control = false;
	}
}
cf_test_assert( 'a future-scheduled variant takes no new visitors', $cf_v_future_only_control );
unset( $cf_v_pick_alt->settings['schedule_start'] );

$cf_v_pick_control->settings['schedule_end']   = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
$cf_v_pick_alt->settings['schedule_start']     = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
$cf_v_reset( array(), array() );
$cf_v_all_closed = Checkflow_Variants::for_step( clone $cf_v_pick_step );
$cf_v_closed_assign = Checkflow_Variants::assignments();
cf_test_assert( 'when every variant is closed the step returns no variant and stores nothing', null === $cf_v_all_closed && ! isset( $cf_v_closed_assign[ $cf_v_pick_step->id ] ), wp_json_encode( $cf_v_closed_assign ) );

wp_set_current_user( 1 );
$cf_v_reset( array(), array() );
$_GET = array( 'cf_preview' => wp_create_nonce( 'checkflow_preview' ), 'cf_variant' => (string) $cf_v_pick_alt->id );
$cf_v_preview_alt = Checkflow_Variants::for_step( clone $cf_v_pick_step );
$cf_v_preview_assign = Checkflow_Variants::assignments();
cf_test_assert( 'a preview variant ignores its schedule and does not store an assignment', $cf_v_preview_alt && (int) $cf_v_preview_alt->id === (int) $cf_v_pick_alt->id && ! isset( $cf_v_preview_assign[ $cf_v_pick_step->id ] ), wp_json_encode( $cf_v_preview_alt ) );
$cf_v_reset( array(), array() );
$_GET['cf_variant'] = (string) $cf_v_pick_control->id;
$cf_v_preview_control = Checkflow_Variants::for_step( clone $cf_v_pick_step );
cf_test_assert( 'a preview variant whose window ended still opens', $cf_v_preview_control && (int) $cf_v_preview_control->id === (int) $cf_v_pick_control->id, wp_json_encode( $cf_v_preview_control ) );
$cf_v_reset( array(), array() );
$_GET['cf_variant'] = '999999';
$cf_v_preview_missing = Checkflow_Variants::for_step( clone $cf_v_pick_step );
cf_test_assert( 'an unknown preview variant falls back to the normal closed-variant result', null === $cf_v_preview_missing, wp_json_encode( $cf_v_preview_missing ) );
$cf_v_reset( array(), array() );
$_GET['cf_variant'] = array( 'bad' );
$cf_v_preview_array = Checkflow_Variants::for_step( clone $cf_v_pick_step );
cf_test_assert( 'a malformed preview variant value is ignored without a PHP error', null === $cf_v_preview_array, wp_json_encode( $cf_v_preview_array ) );
$cf_v_reset( array(), array() );
$_GET = array( 'cf_preview' => array( '1' ), 'cf_variant' => (string) $cf_v_pick_alt->id );
$cf_v_preview_param = Checkflow_Variants::for_step( clone $cf_v_pick_step );
cf_test_assert( 'a malformed preview flag is ignored without a PHP error', null === $cf_v_preview_param, wp_json_encode( $cf_v_preview_param ) );
$_GET = array();
wp_set_current_user( 0 );
unset( $cf_v_pick_control->settings['schedule_end'], $cf_v_pick_alt->settings['schedule_start'] );

$cf_v_notify_filter = '__return_false';
add_filter( 'checkflow_autostop_notify', $cf_v_notify_filter );
$cf_v_args_control = array( 'funnel_id' => $cf_v_id, 'step_id' => $cf_v_auto_step->id, 'variant_id' => $cf_v_auto_control->id );
$cf_v_args_winner  = array( 'funnel_id' => $cf_v_id, 'step_id' => $cf_v_auto_step->id, 'variant_id' => $cf_v_auto_winner->id );
for ( $i = 0; $i < 200; $i++ ) {
	Checkflow_Events::record( 'view', $cf_v_args_control + array( 'session_id' => 'cf-v-a-' . $i ) );
	Checkflow_Events::record( 'view', $cf_v_args_winner + array( 'session_id' => 'cf-v-b-' . $i ) );
}
for ( $i = 0; $i < 10; $i++ ) {
	Checkflow_Events::record( 'order_created', $cf_v_args_control + array( 'session_id' => 'cf-v-a-' . $i, 'value' => 10 ) );
}
for ( $i = 0; $i < 40; $i++ ) {
	Checkflow_Events::record( 'order_created', $cf_v_args_winner + array( 'session_id' => 'cf-v-b-' . $i, 'value' => 10 ) );
}
$wpdb->query( $wpdb->prepare( 'UPDATE ' . $cf_v_events_table . ' SET created_at = %s WHERE funnel_id = %d AND step_id = %d', gmdate( 'Y-m-d H:i:s', time() - ( 8 * DAY_IN_SECONDS ) ), (int) $cf_v_id, (int) $cf_v_auto_step->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

$cf_v_reset( array( $cf_v_auto_step->id => $cf_v_auto_control->id ), array() );
$cf_v_returning = Checkflow_Variants::for_step( clone $cf_v_auto_step );
cf_test_assert( 'a returning visitor keeps the control before auto-stop is declared', $cf_v_returning && (int) $cf_v_returning->id === (int) $cf_v_auto_control->id, wp_json_encode( $cf_v_returning ) );
$cf_v_auto_before = Checkflow_Repository::get_step( $cf_v_auto_step->id );
cf_test_assert( 'no winner record exists before a new visitor asks for the step', null === Checkflow_Stats::auto_stop_winner_record( $cf_v_auto_before ) );

$cf_v_reset( array(), array() );
$cf_v_new_auto_step = clone $cf_v_auto_step;
$cf_v_new_auto = Checkflow_Variants::for_step( $cf_v_new_auto_step );
$cf_v_new_assign = Checkflow_Variants::assignments();
cf_test_assert(
	'a new visitor gets the auto-stop winner and it becomes their stored assignment',
	$cf_v_new_auto && (int) $cf_v_new_auto->id === (int) $cf_v_auto_winner->id
		&& isset( $cf_v_new_assign[ $cf_v_auto_step->id ] ) && (int) $cf_v_new_assign[ $cf_v_auto_step->id ] === (int) $cf_v_auto_winner->id,
	wp_json_encode( $cf_v_new_auto ) . ' ' . wp_json_encode( $cf_v_new_assign )
);
Checkflow_Repository::flush_cache();
$cf_v_auto_db = Checkflow_Repository::get_step( $cf_v_auto_step->id );
$cf_v_winner_record = Checkflow_Stats::auto_stop_winner_record( $cf_v_auto_db );
cf_test_assert( 'the declared winner is stored on the step', $cf_v_winner_record && (int) $cf_v_winner_record['variant_id'] === (int) $cf_v_auto_winner->id && (float) $cf_v_winner_record['chance'] >= 0.99, wp_json_encode( $cf_v_winner_record ) );

$cf_v_reset( null, array() );
$cf_v_winner_again = Checkflow_Variants::for_step( clone $cf_v_auto_db );
cf_test_assert( 'a fresh visitor request serves the stored winner', $cf_v_winner_again && (int) $cf_v_winner_again->id === (int) $cf_v_auto_winner->id, wp_json_encode( $cf_v_winner_again ) );

$cf_v_closed_winner_step = Checkflow_Repository::get_step( $cf_v_auto_step->id );
foreach ( $cf_v_closed_winner_step->variants() as $cf_v_closed_variant ) {
	if ( (int) $cf_v_closed_variant->id === (int) $cf_v_auto_winner->id ) {
		$cf_v_closed_variant->settings['schedule_end'] = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
	}
}
$cf_v_reset( array(), array() );
$cf_v_closed_fallback = Checkflow_Variants::for_step( $cf_v_closed_winner_step );
$cf_v_closed_fallback_assign = Checkflow_Variants::assignments();
cf_test_assert(
	'a winner whose schedule closed is not served and the open weighted variant runs instead',
	$cf_v_closed_fallback && (int) $cf_v_closed_fallback->id === (int) $cf_v_auto_control->id
		&& isset( $cf_v_closed_fallback_assign[ $cf_v_auto_step->id ] ) && (int) $cf_v_closed_fallback_assign[ $cf_v_auto_step->id ] === (int) $cf_v_auto_control->id,
	wp_json_encode( $cf_v_closed_fallback ) . ' ' . wp_json_encode( $cf_v_closed_fallback_assign )
);

for ( $i = 0; $i < 250; $i++ ) {
	Checkflow_Events::record( 'view', $cf_v_args_control + array( 'session_id' => 'cf-v-c-' . $i ) );
	Checkflow_Events::record( 'order_created', $cf_v_args_control + array( 'session_id' => 'cf-v-c-' . $i, 'value' => 10 ) );
}
Checkflow_Repository::flush_cache();
$cf_v_swing_step = Checkflow_Repository::get_step( $cf_v_auto_step->id );
$cf_v_swing_report = Checkflow_Stats::variants( $cf_v_swing_step, 30 );
$cf_v_swing_leader = '';
foreach ( $cf_v_swing_report as $cf_v_swing_row ) {
	if ( ! empty( $cf_v_swing_row['leader'] ) ) {
		$cf_v_swing_leader = $cf_v_swing_row['variant']->label;
	}
}
cf_test_eq( 'a later traffic swing makes the control the report leader', $cf_v_swing_leader, 'Control' );
$cf_v_reset( array(), array() );
$cf_v_swing_pick = Checkflow_Variants::for_step( clone $cf_v_swing_step );
cf_test_assert( 'the stored winner stays authoritative after a later traffic swing', $cf_v_swing_pick && (int) $cf_v_swing_pick->id === (int) $cf_v_auto_winner->id, wp_json_encode( $cf_v_swing_pick ) );

remove_filter( 'checkflow_autostop_notify', $cf_v_notify_filter );
$wpdb->delete( $cf_v_events_table, array( 'funnel_id' => (int) $cf_v_id ), array( '%d' ) );
Checkflow_Repository::delete( $cf_v_id );
Checkflow_Repository::flush_cache();
$wpdb->delete( $cf_v_visitors_table, array( 'session_id' => $cf_v_sid ), array( '%s' ) );
if ( is_array( $cf_v_visitor_before ) ) {
	$wpdb->insert( $cf_v_visitors_table, $cf_v_visitor_before );
}
$cf_v_assign_prop->setValue( null, $cf_v_assign_before );
$cf_v_resolved_prop->setValue( null, $cf_v_resolved_before );
$_GET     = $cf_v_get_before;
$_POST    = $cf_v_post_before;
$_REQUEST = $cf_v_request_before;
$_COOKIE  = $cf_v_cookie_before;
$_SERVER['REQUEST_METHOD'] = $cf_v_method_before;
wp_set_current_user( $cf_v_user_before );

// ---------------------------------------------------------------------------
// 91. P1.11 Auth: password, OTP, JWT, SSO, login gate, redirects and nonce.
// ---------------------------------------------------------------------------
if ( ! function_exists( 'wp_delete_user' ) ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
}
$cf_auth_settings_before = get_option( 'checkflow_settings', array() );
$cf_auth_user_before     = get_current_user_id();
$cf_auth_remote_before   = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : null;
$cf_auth_users           = array();
$cf_auth_phones          = array();
$cf_auth_secret          = 'harness-auth-secret-' . wp_rand( 100000, 999999 );
$cf_auth_ip1             = '203.0.113.' . wp_rand( 10, 240 );
$cf_auth_ip2             = '198.51.100.' . wp_rand( 10, 240 );
Checkflow_Settings::update(
	array(
		'default_country'      => '',
		'otp_length'           => 6,
		'otp_ttl'              => 10,
		'jwt_secret'           => $cf_auth_secret,
		'jwt_alg'              => 'HS256',
		'jwt_issuer'           => '',
		'jwt_audience'         => '',
		'jwt_claim'            => 'sub',
		'jwt_provision_users'  => 0,
		'jwt_require_exp'      => 1,
		'guest_email_domain'   => 'no-email.invalid',
	)
);

$cf_auth_make_funnel = function ( $auth ) {
	$funnel           = new Checkflow_Funnel();
	$funnel->id       = 0;
	$funnel->slug     = 'harness-auth-' . wp_rand( 10000, 99999 );
	$funnel->name     = 'Harness auth';
	$funnel->status   = 'active';
	$funnel->settings = array( 'auth' => $auth );
	return $funnel;
};
$cf_auth_attach_step = function ( $funnel, $key, $type ) {
	$step             = new Checkflow_Step();
	$step->key        = $key;
	$step->type       = $type;
	$step->title      = ucfirst( $key );
	$step->funnel     = $funnel;
	$step->settings   = array();
	$funnel->steps[ $key ] = $step;
	return $step;
};
$cf_auth_make_user = function ( $role = 'customer', $phone = '' ) use ( &$cf_auth_users ) {
	$login    = 'cf_auth_' . wp_rand( 100000, 999999 );
	$password = 'HarnessPass!234';
	$email    = 'cf-auth-' . wp_rand( 100000, 999999 ) . '@example.com';
	$id       = wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => $password,
			'user_email' => $email,
			'role'       => $role,
		)
	);
	if ( is_wp_error( $id ) ) {
		return null;
	}
	$cf_auth_users[] = (int) $id;
	if ( $phone ) {
		update_user_meta( $id, 'checkflow_phone', $phone );
	}
	return array( 'id' => (int) $id, 'login' => $login, 'email' => $email, 'password' => $password );
};

$cf_auth_guest_funnel    = $cf_auth_make_funnel( array( 'mode' => 'guest', 'providers' => array( 'phone_otp', 'password' ), 'require_verified_phone' => 0 ) );
$cf_auth_optional_funnel = $cf_auth_make_funnel( array( 'mode' => 'optional', 'providers' => array( 'phone_otp', 'password' ), 'require_verified_phone' => 0 ) );
$cf_auth_required_funnel = $cf_auth_make_funnel( array( 'mode' => 'required', 'providers' => array( 'phone_otp', 'password', 'jwt' ), 'require_verified_phone' => 0 ) );
$cf_auth_verify_funnel   = $cf_auth_make_funnel( array( 'mode' => 'required', 'providers' => array( 'phone_otp' ), 'require_verified_phone' => 1 ) );
$cf_auth_weird_funnel    = $cf_auth_make_funnel( array( 'mode' => 'weird', 'providers' => array( 'jwt', 'unknown' ) ) );
$cf_auth_empty_providers = $cf_auth_make_funnel( array( 'providers' => array() ) );
$cf_auth_nested_funnel   = $cf_auth_make_funnel( array( 'providers' => array( 'jwt', array( 'bad' ), 'password' ) ) );

cf_test_eq( 'guest mode allows a guest without sign-in', Checkflow_Auth::required( $cf_auth_guest_funnel ), false );
cf_test_eq( 'optional mode allows guest access', Checkflow_Auth::required( $cf_auth_optional_funnel ), false );
cf_test_eq( 'required mode blocks a guest', Checkflow_Auth::required( $cf_auth_required_funnel ), true );
cf_test_eq( 'an unknown auth mode behaves as guest', Checkflow_Auth::mode( $cf_auth_weird_funnel ), Checkflow_Auth::MODE_GUEST );
cf_test_eq( 'an unknown auth mode does not block', Checkflow_Auth::required( $cf_auth_weird_funnel ), false );
cf_test_assert( 'a guest is not satisfied even in guest mode', ! Checkflow_Auth::satisfied( $cf_auth_guest_funnel ) );
cf_test_eq( 'enabled providers drop unknown names', Checkflow_Auth::enabled_providers( $cf_auth_weird_funnel ), array( 'jwt' ) );
cf_test_eq( 'an empty provider list falls back to password', Checkflow_Auth::enabled_providers( $cf_auth_empty_providers ), array( 'password' ) );
cf_test_eq( 'malformed provider values are ignored', Checkflow_Auth::enabled_providers( $cf_auth_nested_funnel ), array( 'jwt', 'password' ) );

$cf_auth_bad_provider_filter = function () {
	return 'not-an-array';
};
add_filter( 'checkflow_auth_providers', $cf_auth_bad_provider_filter, 10, 1 );
cf_test_eq( 'a non-array provider filter is ignored', Checkflow_Auth::providers(), array() );
cf_test_eq( 'the provider fallback still offers password when the filter breaks', Checkflow_Auth::enabled_providers( $cf_auth_weird_funnel ), array( 'password' ) );
remove_filter( 'checkflow_auth_providers', $cf_auth_bad_provider_filter, 10 );
$cf_auth_add_provider_filter = function ( $providers ) {
	$providers['custom'] = array( 'label' => 'Custom', 'icon' => '', 'desc' => '' );
	return $providers;
};
add_filter( 'checkflow_auth_providers', $cf_auth_add_provider_filter, 10, 1 );
cf_test_assert( 'the provider filter can add a provider', isset( Checkflow_Auth::providers()['custom'] ) );
cf_test_eq( 'an added provider can be enabled', Checkflow_Auth::enabled_providers( $cf_auth_make_funnel( array( 'providers' => array( 'custom' ) ) ) ), array( 'custom' ) );
remove_filter( 'checkflow_auth_providers', $cf_auth_add_provider_filter, 10 );

$cf_auth_customer    = $cf_auth_make_user( 'customer' );
$cf_auth_admin       = $cf_auth_make_user( 'administrator' );
$cf_auth_pass_phone  = '+1555' . wp_rand( 1000000, 9999999 );
$cf_auth_pass_user   = $cf_auth_make_user( 'customer', $cf_auth_pass_phone );
cf_test_assert( 'the auth test users were created', $cf_auth_customer && $cf_auth_admin && $cf_auth_pass_user );

wp_set_current_user( 0 );
cf_test_eq( 'a guest is blocked by the required wall', Checkflow_Auth::required( $cf_auth_required_funnel ), true );
wp_set_current_user( $cf_auth_customer['id'] );
cf_test_assert( 'a logged-in customer bypasses the wall without a phone check', ! Checkflow_Auth::required( $cf_auth_required_funnel ) && Checkflow_Auth::satisfied( $cf_auth_required_funnel ) );
cf_test_assert( 'a logged-in customer without a verified phone is blocked', Checkflow_Auth::required( $cf_auth_verify_funnel ) && ! Checkflow_Auth::satisfied( $cf_auth_verify_funnel ) );
cf_test_assert( 'phone_verified is false without verification meta', ! Checkflow_Auth::phone_verified( $cf_auth_customer['id'] ) );
update_user_meta( $cf_auth_customer['id'], 'checkflow_phone_verified', time() );
cf_test_assert( 'a verified phone passes the verified-phone gate', Checkflow_Auth::phone_verified( $cf_auth_customer['id'] ) && ! Checkflow_Auth::required( $cf_auth_verify_funnel ) && Checkflow_Auth::satisfied( $cf_auth_verify_funnel ) );
cf_test_assert( 'phone_verified with no user id checks the current user', Checkflow_Auth::phone_verified( 0 ) );
delete_user_meta( $cf_auth_customer['id'], 'checkflow_phone_verified' );
wp_set_current_user( $cf_auth_admin['id'] );
cf_test_assert( 'an administrator bypasses the verified-phone gate', ! Checkflow_Auth::phone_verified( $cf_auth_admin['id'] ) && ! Checkflow_Auth::required( $cf_auth_verify_funnel ) && Checkflow_Auth::satisfied( $cf_auth_verify_funnel ) );
wp_set_current_user( 0 );

$cf_auth_page_funnel = $cf_auth_make_funnel( array( 'mode' => 'required', 'providers' => array( 'phone_otp', 'password', 'jwt' ), 'require_verified_phone' => 0 ) );
$cf_auth_login_step  = $cf_auth_attach_step( $cf_auth_page_funnel, 'login', 'login' );
$cf_auth_cart_step   = $cf_auth_attach_step( $cf_auth_page_funnel, 'cart', 'cart' );
ob_start();
echo Checkflow_Steps::auth_screen( $cf_auth_page_funnel, $cf_auth_login_step, 'Sign in to continue' );
$cf_auth_login_html_required = ob_get_clean();
cf_test_assert( 'the login screen renders the enabled provider panels', false !== strpos( $cf_auth_login_html_required, 'data-cf-provider="phone_otp"' ) && false !== strpos( $cf_auth_login_html_required, 'data-cf-provider="password"' ) && false !== strpos( $cf_auth_login_html_required, 'data-cf-provider="jwt"' ) );
cf_test_assert( 'the required login screen has no guest link', false === strpos( $cf_auth_login_html_required, 'Continue as guest' ) );
$cf_auth_page_funnel->settings['auth']['mode'] = 'optional';
ob_start();
echo Checkflow_Steps::auth_screen( $cf_auth_page_funnel, $cf_auth_login_step, 'Sign in to continue' );
$cf_auth_login_html_optional = ob_get_clean();
cf_test_assert( 'optional mode offers guest access on the login screen', false !== strpos( $cf_auth_login_html_optional, 'Continue as guest' ) && ! Checkflow_Auth::required( $cf_auth_page_funnel ) );
$cf_auth_page_funnel->settings['auth']['mode'] = 'guest';
ob_start();
echo Checkflow_Steps::auth_screen( $cf_auth_page_funnel, $cf_auth_login_step, 'Sign in to continue' );
$cf_auth_login_html_guest = ob_get_clean();
cf_test_assert( 'guest mode offers guest access on the login screen', false !== strpos( $cf_auth_login_html_guest, 'Continue as guest' ) && ! Checkflow_Auth::required( $cf_auth_page_funnel ) );
$cf_auth_page_funnel->settings['auth']['mode'] = 'required';

wp_set_current_user( 0 );
$cf_auth_wrong = Checkflow_Auth::password_login( $cf_auth_pass_user['login'], 'wrong-password' );
cf_test_assert( 'a wrong password is rejected', is_wp_error( $cf_auth_wrong ) && 'checkflow_login' === $cf_auth_wrong->get_error_code() && 401 === (int) $cf_auth_wrong->get_error_data()['status'] );
$cf_auth_pass_login = Checkflow_Auth::password_login( $cf_auth_pass_user['login'], $cf_auth_pass_user['password'] );
cf_test_assert( 'the correct username and password sign the customer in', $cf_auth_pass_login instanceof WP_User && (int) $cf_auth_pass_login->ID === $cf_auth_pass_user['id'] && get_current_user_id() === $cf_auth_pass_user['id'], wp_json_encode( array( 'error' => is_wp_error( $cf_auth_pass_login ) ? $cf_auth_pass_login->get_error_code() . ':' . $cf_auth_pass_login->get_error_message() : '', 'id' => $cf_auth_pass_login instanceof WP_User ? $cf_auth_pass_login->ID : 0, 'current' => get_current_user_id(), 'user' => $cf_auth_pass_user['id'], 'login' => $cf_auth_pass_user['login'] ) ) );
wp_set_current_user( 0 );
$cf_auth_phone_login = Checkflow_Auth::password_login( $cf_auth_pass_phone, $cf_auth_pass_user['password'] );
cf_test_assert( 'a customer can sign in with their phone and password', $cf_auth_phone_login instanceof WP_User && (int) $cf_auth_phone_login->ID === $cf_auth_pass_user['id'] );
wp_set_current_user( 0 );
$cf_auth_email_login = Checkflow_Auth::password_login( $cf_auth_pass_user['email'], $cf_auth_pass_user['password'] );
cf_test_assert( 'a customer can sign in with their email and password', $cf_auth_email_login instanceof WP_User && (int) $cf_auth_email_login->ID === $cf_auth_pass_user['id'] );
wp_set_current_user( 0 );
$cf_auth_bad_login = Checkflow_Auth::password_login( array( 'bad' ), array( 'bad' ) );
cf_test_assert( 'malformed password credentials are rejected without a PHP error', is_wp_error( $cf_auth_bad_login ) && 'checkflow_login' === $cf_auth_bad_login->get_error_code() );

$_SERVER['REMOTE_ADDR'] = $cf_auth_ip1;
$cf_auth_sms_calls = array();
$cf_auth_sms_fail  = false;
$cf_auth_sms_filter = function ( $handled, $phone, $message, $context ) use ( &$cf_auth_sms_calls, &$cf_auth_sms_fail ) {
	if ( $cf_auth_sms_fail ) {
		return new WP_Error( 'checkflow_sms_down', 'SMS is down' );
	}
	$cf_auth_sms_calls[] = array( 'phone' => $phone, 'message' => $message, 'context' => $context );
	return true;
};
add_filter( 'checkflow_sms_send', $cf_auth_sms_filter, 10, 4 );
$cf_auth_bad_phone = Checkflow_Auth::send_otp( '123' );
cf_test_assert( 'an invalid phone number is rejected before sending', is_wp_error( $cf_auth_bad_phone ) && 'checkflow_phone' === $cf_auth_bad_phone->get_error_code() );
$cf_auth_array_phone = Checkflow_Auth::send_otp( array( 'phone' ) );
cf_test_assert( 'a non-scalar phone number is rejected without a PHP error', is_wp_error( $cf_auth_array_phone ) && 'checkflow_phone' === $cf_auth_array_phone->get_error_code() );

$cf_auth_p1 = '+1555' . wp_rand( 1000000, 9999999 );
$cf_auth_phones[] = $cf_auth_p1;
$cf_auth_sent = Checkflow_Auth::send_otp( $cf_auth_p1, 'harness-auth' );
$cf_auth_last = end( $cf_auth_sms_calls );
$cf_auth_code1 = isset( $cf_auth_last['context']['code'] ) ? $cf_auth_last['context']['code'] : '';
cf_test_assert( 'a valid phone receives an OTP response', is_array( $cf_auth_sent ) && ! empty( $cf_auth_sent['sent'] ) && $cf_auth_p1 === $cf_auth_sent['phone'] && 600 === (int) $cf_auth_sent['expires_in'], wp_json_encode( $cf_auth_sent ) );
cf_test_assert( 'the generated OTP code has the configured length', (bool) preg_match( '/^\d{6}$/', $cf_auth_code1 ), $cf_auth_code1 );
$cf_auth_otp_data1 = get_transient( 'checkflow_otp_' . md5( $cf_auth_p1 ) );
cf_test_assert( 'the OTP is stored hashed, not in plain text', is_array( $cf_auth_otp_data1 ) && ! empty( $cf_auth_otp_data1['hash'] ) && $cf_auth_otp_data1['hash'] !== $cf_auth_code1 && wp_check_password( $cf_auth_code1, $cf_auth_otp_data1['hash'] ) && 0 === (int) $cf_auth_otp_data1['attempts'] && 600 === (int) $cf_auth_otp_data1['ttl'] );
$cf_auth_verified = Checkflow_Auth::verify_otp( $cf_auth_p1, $cf_auth_code1 );
cf_test_assert( 'a correct OTP signs in and creates the customer', $cf_auth_verified instanceof WP_User && (int) get_user_meta( $cf_auth_verified->ID, 'checkflow_phone_verified', true ) > 0 && $cf_auth_p1 === (string) get_user_meta( $cf_auth_verified->ID, 'checkflow_phone', true ) );
if ( $cf_auth_verified instanceof WP_User ) {
	$cf_auth_users[] = (int) $cf_auth_verified->ID;
}
$cf_auth_replay = Checkflow_Auth::verify_otp( $cf_auth_p1, $cf_auth_code1 );
cf_test_assert( 'the same OTP cannot be replayed', is_wp_error( $cf_auth_replay ) && 'checkflow_otp_expired' === $cf_auth_replay->get_error_code() && false === get_transient( 'checkflow_otp_' . md5( $cf_auth_p1 ) ) );

$cf_auth_p2 = '+1555' . wp_rand( 1000000, 9999999 );
$cf_auth_phones[] = $cf_auth_p2;
Checkflow_Auth::send_otp( $cf_auth_p2, '' );
$cf_auth_last2 = end( $cf_auth_sms_calls );
$cf_auth_code2 = isset( $cf_auth_last2['context']['code'] ) ? $cf_auth_last2['context']['code'] : '';
$cf_auth_wrong_ok = true;
for ( $i = 0; $i < 5; $i++ ) {
	$cf_auth_wrong_try = Checkflow_Auth::verify_otp( $cf_auth_p2, '000000' );
	if ( ! is_wp_error( $cf_auth_wrong_try ) || 'checkflow_otp_invalid' !== $cf_auth_wrong_try->get_error_code() ) {
		$cf_auth_wrong_ok = false;
	}
}
$cf_auth_otp_data2 = get_transient( 'checkflow_otp_' . md5( $cf_auth_p2 ) );
cf_test_assert( 'five wrong OTP attempts are counted', $cf_auth_wrong_ok && is_array( $cf_auth_otp_data2 ) && 5 === (int) $cf_auth_otp_data2['attempts'] );
$cf_auth_locked = Checkflow_Auth::verify_otp( $cf_auth_p2, $cf_auth_code2 );
cf_test_assert( 'a sixth attempt is blocked even with the correct code', is_wp_error( $cf_auth_locked ) && 'checkflow_otp_attempts' === $cf_auth_locked->get_error_code() && 429 === (int) $cf_auth_locked->get_error_data()['status'] && false === get_transient( 'checkflow_otp_' . md5( $cf_auth_p2 ) ) );
$cf_auth_p2_user = Checkflow_Auth::user_for_phone( $cf_auth_p2, false );
cf_test_assert( 'a locked OTP does not create an account', is_wp_error( $cf_auth_p2_user ) && 'checkflow_user_missing' === $cf_auth_p2_user->get_error_code() );

$cf_auth_p3 = '+1555' . wp_rand( 1000000, 9999999 );
$cf_auth_phones[] = $cf_auth_p3;
Checkflow_Auth::send_otp( $cf_auth_p3, '' );
$cf_auth_last3 = end( $cf_auth_sms_calls );
$cf_auth_code3 = isset( $cf_auth_last3['context']['code'] ) ? $cf_auth_last3['context']['code'] : '';
$cf_auth_key3  = 'checkflow_otp_' . md5( $cf_auth_p3 );
$cf_auth_data3 = get_transient( $cf_auth_key3 );
$cf_auth_data3['created'] = time() - 700;
set_transient( $cf_auth_key3, $cf_auth_data3, 30 );
$cf_auth_expired = Checkflow_Auth::verify_otp( $cf_auth_p3, $cf_auth_code3 );
cf_test_assert( 'an OTP past its time limit is expired even when still cached', is_wp_error( $cf_auth_expired ) && 'checkflow_otp_expired' === $cf_auth_expired->get_error_code() && false === get_transient( $cf_auth_key3 ) );
$cf_auth_p3_user = Checkflow_Auth::user_for_phone( $cf_auth_p3, false );
cf_test_assert( 'an expired OTP does not create an account', is_wp_error( $cf_auth_p3_user ) && 'checkflow_user_missing' === $cf_auth_p3_user->get_error_code() );

$cf_auth_p4 = '+1555' . wp_rand( 1000000, 9999999 );
$cf_auth_phones[] = $cf_auth_p4;
$cf_auth_sms_fail = true;
$cf_auth_sms_error = Checkflow_Auth::send_otp( $cf_auth_p4, '' );
$cf_auth_sms_fail = false;
cf_test_assert( 'a failed SMS returns its error and stores no pending code', is_wp_error( $cf_auth_sms_error ) && 'checkflow_sms_down' === $cf_auth_sms_error->get_error_code() && false === get_transient( 'checkflow_otp_' . md5( $cf_auth_p4 ) ) );

$cf_auth_p5 = '+1555' . wp_rand( 1000000, 9999999 );
$cf_auth_phones[] = $cf_auth_p5;
$cf_auth_count_before = count( $cf_auth_sms_calls );
$cf_auth_five_ok = true;
for ( $i = 0; $i < 5; $i++ ) {
	$cf_auth_sent5 = Checkflow_Auth::send_otp( $cf_auth_p5, '' );
	if ( is_wp_error( $cf_auth_sent5 ) ) {
		$cf_auth_five_ok = false;
	}
}
$cf_auth_count_after = count( $cf_auth_sms_calls );
cf_test_assert( 'five OTP requests for one phone are allowed', $cf_auth_five_ok && 5 === ( $cf_auth_count_after - $cf_auth_count_before ) );
$cf_auth_phone_throttled = Checkflow_Auth::send_otp( $cf_auth_p5, '' );
cf_test_assert( 'a sixth OTP request for the same phone is rate limited', is_wp_error( $cf_auth_phone_throttled ) && 'checkflow_throttled' === $cf_auth_phone_throttled->get_error_code() && 429 === (int) $cf_auth_phone_throttled->get_error_data()['status'] && count( $cf_auth_sms_calls ) === $cf_auth_count_after );

$cf_auth_perm_req = new WP_REST_Request( 'POST', '/checkflow/v1/auth/otp' );
$cf_auth_perm_none = Checkflow_Rest::public_permission( $cf_auth_perm_req );
cf_test_assert( 'the OTP REST route refuses a missing nonce', is_wp_error( $cf_auth_perm_none ) && 'checkflow_nonce' === $cf_auth_perm_none->get_error_code() && 403 === (int) $cf_auth_perm_none->get_error_data()['status'] );
$cf_auth_perm_req->set_header( 'X-WP-Nonce', 'not-a-nonce' );
$cf_auth_perm_bad = Checkflow_Rest::public_permission( $cf_auth_perm_req );
cf_test_assert( 'the OTP REST route refuses a bad nonce', is_wp_error( $cf_auth_perm_bad ) && 'checkflow_nonce' === $cf_auth_perm_bad->get_error_code() );
$cf_auth_perm_req->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
cf_test_assert( 'the OTP REST route accepts a valid REST nonce', true === Checkflow_Rest::public_permission( $cf_auth_perm_req ) );
$cf_auth_p6 = '+1555' . wp_rand( 1000000, 9999999 );
$cf_auth_phones[] = $cf_auth_p6;
$cf_auth_perm_req->set_param( 'phone', $cf_auth_p6 );
$cf_auth_perm_req->set_param( 'funnel', 'harness-auth' );
$cf_auth_otp_response = Checkflow_Rest::otp( $cf_auth_perm_req );
cf_test_assert( 'the OTP REST callback sends a code', $cf_auth_otp_response instanceof WP_REST_Response && 200 === $cf_auth_otp_response->get_status() && ! empty( $cf_auth_otp_response->get_data()['sent'] ) && is_array( get_transient( 'checkflow_otp_' . md5( $cf_auth_p6 ) ) ) );

$_SERVER['REMOTE_ADDR'] = $cf_auth_ip2;
$cf_auth_ip_base = wp_rand( 100000, 800000 );
$cf_auth_ip_ok = true;
for ( $i = 0; $i < 20; $i++ ) {
	$cf_auth_ip_phone = '+1999' . str_pad( (string) ( $cf_auth_ip_base + $i ), 7, '0', STR_PAD_LEFT );
	$cf_auth_phones[] = $cf_auth_ip_phone;
	$cf_auth_ip_sent = Checkflow_Auth::send_otp( $cf_auth_ip_phone, '' );
	if ( is_wp_error( $cf_auth_ip_sent ) ) {
		$cf_auth_ip_ok = false;
	}
}
cf_test_assert( 'twenty OTP requests from one IP address are allowed', $cf_auth_ip_ok );
$cf_auth_ip_phone21 = '+1999' . str_pad( (string) ( $cf_auth_ip_base + 20 ), 7, '0', STR_PAD_LEFT );
$cf_auth_phones[] = $cf_auth_ip_phone21;
$cf_auth_ip_throttled = Checkflow_Auth::send_otp( $cf_auth_ip_phone21, '' );
cf_test_assert( 'a twenty-first OTP request from one IP address is rate limited', is_wp_error( $cf_auth_ip_throttled ) && 'checkflow_throttled' === $cf_auth_ip_throttled->get_error_code() && 429 === (int) $cf_auth_ip_throttled->get_error_data()['status'] );
remove_filter( 'checkflow_sms_send', $cf_auth_sms_filter, 10 );
$_SERVER['REMOTE_ADDR'] = $cf_auth_ip1;

$cf_auth_b64u = function ( $data ) {
	return rtrim( strtr( base64_encode( (string) $data ), '+/', '-_' ), '=' );
};
$cf_auth_sign = function ( $claims, $secret, $alg = 'HS256' ) use ( $cf_auth_b64u ) {
	$map    = array( 'HS256' => 'sha256', 'HS384' => 'sha384', 'HS512' => 'sha512' );
	$header = $cf_auth_b64u( wp_json_encode( array( 'typ' => 'JWT', 'alg' => $alg ) ) );
	$body   = $cf_auth_b64u( wp_json_encode( $claims ) );
	$sig    = isset( $map[ $alg ] ) ? hash_hmac( $map[ $alg ], $header . '.' . $body, $secret, true ) : '';
	return $header . '.' . $body . '.' . $cf_auth_b64u( $sig );
};
$cf_auth_jwt_code = function ( $token ) {
	$result = Checkflow_Auth::verify_jwt( $token );
	return is_wp_error( $result ) ? $result->get_error_code() : 'ok';
};
$cf_auth_uid = (string) $cf_auth_pass_user['id'];
$cf_auth_jwt_ok = $cf_auth_sign( array( 'sub' => $cf_auth_uid, 'exp' => time() + 300 ), $cf_auth_secret );
$cf_auth_jwt_user = Checkflow_Auth::verify_jwt( $cf_auth_jwt_ok );
cf_test_assert( 'a valid JWT signs in the matching user by id', $cf_auth_jwt_user instanceof WP_User && (int) $cf_auth_jwt_user->ID === $cf_auth_pass_user['id'] );
cf_test_eq( 'a malformed JWT is rejected', $cf_auth_jwt_code( 'abc.def' ), 'checkflow_jwt_format' );
cf_test_eq( 'a JWT with a non-object payload is rejected', $cf_auth_jwt_code( $cf_auth_b64u( 'not-json' ) . '.' . $cf_auth_b64u( '{}' ) . '.x' ), 'checkflow_jwt_format' );
cf_test_eq( 'a non-scalar JWT is rejected without a PHP error', $cf_auth_jwt_code( array( 'token' ) ), 'checkflow_jwt_format' );
$cf_auth_alg_array = $cf_auth_b64u( '{"alg":["HS256"],"typ":"JWT"}' ) . '.' . $cf_auth_b64u( wp_json_encode( array( 'sub' => $cf_auth_uid, 'exp' => time() + 300 ) ) ) . '.' . $cf_auth_b64u( 'x' );
cf_test_eq( 'a non-string JWT algorithm header is rejected without a PHP error', $cf_auth_jwt_code( $cf_auth_alg_array ), 'checkflow_jwt_alg' );
$cf_auth_none = $cf_auth_b64u( '{"alg":"none"}' ) . '.' . $cf_auth_b64u( wp_json_encode( array( 'sub' => $cf_auth_uid, 'exp' => time() + 300 ) ) ) . '.';
cf_test_eq( 'an unsigned none-algorithm JWT is rejected', $cf_auth_jwt_code( $cf_auth_none ), 'checkflow_jwt_alg' );
cf_test_eq( 'a JWT with the wrong signature is rejected', $cf_auth_jwt_code( $cf_auth_sign( array( 'sub' => $cf_auth_uid, 'exp' => time() + 300 ), $cf_auth_secret . '-wrong' ) ), 'checkflow_jwt_signature' );
Checkflow_Settings::update( array( 'jwt_secret' => '' ) );
cf_test_eq( 'JWT login reports a missing secret', $cf_auth_jwt_code( $cf_auth_jwt_ok ), 'checkflow_jwt_unconfigured' );
Checkflow_Settings::update( array( 'jwt_secret' => $cf_auth_secret ) );
cf_test_eq( 'an expired JWT is rejected', $cf_auth_jwt_code( $cf_auth_sign( array( 'sub' => $cf_auth_uid, 'exp' => time() - 10 ), $cf_auth_secret ) ), 'checkflow_jwt_exp' );
$cf_auth_no_exp = $cf_auth_sign( array( 'sub' => $cf_auth_uid ), $cf_auth_secret );
cf_test_eq( 'a JWT without an expiry is rejected when expiry is required', $cf_auth_jwt_code( $cf_auth_no_exp ), 'checkflow_jwt_exp' );
Checkflow_Settings::update( array( 'jwt_require_exp' => 0 ) );
$cf_auth_exp_off = Checkflow_Auth::verify_jwt( $cf_auth_no_exp );
cf_test_assert( 'a JWT without an expiry works when expiry is not required', $cf_auth_exp_off instanceof WP_User && (int) $cf_auth_exp_off->ID === $cf_auth_pass_user['id'] );
Checkflow_Settings::update( array( 'jwt_require_exp' => 1 ) );
cf_test_eq( 'a JWT before its not-before time is rejected', $cf_auth_jwt_code( $cf_auth_sign( array( 'sub' => $cf_auth_uid, 'exp' => time() + 300, 'nbf' => time() + 300 ), $cf_auth_secret ) ), 'checkflow_jwt_nbf' );
cf_test_eq( 'a JWT with a non-numeric not-before claim is rejected', $cf_auth_jwt_code( $cf_auth_sign( array( 'sub' => $cf_auth_uid, 'exp' => time() + 300, 'nbf' => 'soon' ), $cf_auth_secret ) ), 'checkflow_jwt_nbf' );
$cf_auth_384 = $cf_auth_sign( array( 'sub' => $cf_auth_uid, 'exp' => time() + 300 ), $cf_auth_secret, 'HS384' );
cf_test_eq( 'a JWT signed with another algorithm than configured is rejected', $cf_auth_jwt_code( $cf_auth_384 ), 'checkflow_jwt_alg' );
Checkflow_Settings::update( array( 'jwt_alg' => 'HS384' ) );
$cf_auth_384_ok = Checkflow_Auth::verify_jwt( $cf_auth_384 );
cf_test_assert( 'the configured HS384 algorithm is accepted', $cf_auth_384_ok instanceof WP_User && (int) $cf_auth_384_ok->ID === $cf_auth_pass_user['id'] );
Checkflow_Settings::update( array( 'jwt_alg' => 'HS256' ) );
Checkflow_Settings::update( array( 'jwt_issuer' => 'issuer-a' ) );
cf_test_eq( 'a JWT with another issuer is rejected', $cf_auth_jwt_code( $cf_auth_sign( array( 'sub' => $cf_auth_uid, 'exp' => time() + 300, 'iss' => 'issuer-b' ), $cf_auth_secret ) ), 'checkflow_jwt_issuer' );
$cf_auth_issuer_ok = Checkflow_Auth::verify_jwt( $cf_auth_sign( array( 'sub' => $cf_auth_uid, 'exp' => time() + 300, 'iss' => 'issuer-a' ), $cf_auth_secret ) );
cf_test_assert( 'the configured JWT issuer is accepted', $cf_auth_issuer_ok instanceof WP_User && (int) $cf_auth_issuer_ok->ID === $cf_auth_pass_user['id'] );
Checkflow_Settings::update( array( 'jwt_issuer' => '' ) );
Checkflow_Settings::update( array( 'jwt_audience' => 'aud-a' ) );
cf_test_eq( 'a JWT with another audience is rejected', $cf_auth_jwt_code( $cf_auth_sign( array( 'sub' => $cf_auth_uid, 'exp' => time() + 300, 'aud' => 'aud-b' ), $cf_auth_secret ) ), 'checkflow_jwt_audience' );
$cf_auth_aud_ok = Checkflow_Auth::verify_jwt( $cf_auth_sign( array( 'sub' => $cf_auth_uid, 'exp' => time() + 300, 'aud' => array( 'aud-a', 'aud-b' ) ), $cf_auth_secret ) );
cf_test_assert( 'an audience array containing the configured audience is accepted', $cf_auth_aud_ok instanceof WP_User && (int) $cf_auth_aud_ok->ID === $cf_auth_pass_user['id'] );
Checkflow_Settings::update( array( 'jwt_audience' => '' ) );
$cf_auth_email_ok = Checkflow_Auth::verify_jwt( $cf_auth_sign( array( 'sub' => $cf_auth_pass_user['email'], 'exp' => time() + 300 ), $cf_auth_secret ) );
cf_test_assert( 'a JWT subject can be an email address', $cf_auth_email_ok instanceof WP_User && (int) $cf_auth_email_ok->ID === $cf_auth_pass_user['id'] );
$cf_auth_phone_ok = Checkflow_Auth::verify_jwt( $cf_auth_sign( array( 'sub' => $cf_auth_pass_phone, 'exp' => time() + 300 ), $cf_auth_secret ) );
cf_test_assert( 'a JWT subject can be a phone number', $cf_auth_phone_ok instanceof WP_User && (int) $cf_auth_phone_ok->ID === $cf_auth_pass_user['id'] );
cf_test_eq( 'a JWT with an unknown user id is rejected', $cf_auth_jwt_code( $cf_auth_sign( array( 'sub' => '9999999', 'exp' => time() + 300 ), $cf_auth_secret ) ), 'checkflow_jwt_user' );
cf_test_eq( 'a JWT with an unknown email is rejected', $cf_auth_jwt_code( $cf_auth_sign( array( 'sub' => 'missing-' . wp_rand( 1000, 9999 ) . '@example.com', 'exp' => time() + 300 ), $cf_auth_secret ) ), 'checkflow_jwt_user' );
Checkflow_Settings::update( array( 'jwt_claim' => 'customer_id' ) );
$cf_auth_claim_ok = Checkflow_Auth::verify_jwt( $cf_auth_sign( array( 'customer_id' => (int) $cf_auth_pass_user['id'], 'exp' => time() + 300 ), $cf_auth_secret ) );
cf_test_assert( 'the configured subject claim is read', $cf_auth_claim_ok instanceof WP_User && (int) $cf_auth_claim_ok->ID === $cf_auth_pass_user['id'] );
$cf_auth_claim_fallback = Checkflow_Auth::verify_jwt( $cf_auth_sign( array( 'sub' => $cf_auth_uid, 'exp' => time() + 300 ), $cf_auth_secret ) );
cf_test_assert( 'the sub claim is a fallback when the configured claim is missing', $cf_auth_claim_fallback instanceof WP_User && (int) $cf_auth_claim_fallback->ID === $cf_auth_pass_user['id'] );
$cf_auth_claim_array = Checkflow_Auth::verify_jwt( $cf_auth_sign( array( 'customer_id' => array( 'bad' ), 'sub' => $cf_auth_uid, 'exp' => time() + 300 ), $cf_auth_secret ) );
cf_test_assert( 'a non-scalar subject claim falls back to sub without a PHP error', $cf_auth_claim_array instanceof WP_User && (int) $cf_auth_claim_array->ID === $cf_auth_pass_user['id'] );
cf_test_eq( 'a JWT with no subject claim is rejected', $cf_auth_jwt_code( $cf_auth_sign( array( 'exp' => time() + 300 ), $cf_auth_secret ) ), 'checkflow_jwt_subject' );
Checkflow_Settings::update( array( 'jwt_claim' => 'sub' ) );
$cf_auth_jwt_phone = '+1555' . wp_rand( 1000000, 9999999 );
$cf_auth_jwt_phone_claims = array( 'sub' => $cf_auth_jwt_phone, 'exp' => time() + 300 );
cf_test_eq( 'a JWT for an unknown phone is rejected when provisioning is off', $cf_auth_jwt_code( $cf_auth_sign( $cf_auth_jwt_phone_claims, $cf_auth_secret ) ), 'checkflow_user_missing' );
Checkflow_Settings::update( array( 'jwt_provision_users' => 1 ) );
$cf_auth_provisioned = Checkflow_Auth::verify_jwt( $cf_auth_sign( $cf_auth_jwt_phone_claims, $cf_auth_secret ) );
cf_test_assert( 'a JWT phone subject creates a customer when provisioning is on', $cf_auth_provisioned instanceof WP_User && $cf_auth_jwt_phone === (string) get_user_meta( $cf_auth_provisioned->ID, 'checkflow_phone', true ) );
if ( $cf_auth_provisioned instanceof WP_User ) {
	$cf_auth_users[] = (int) $cf_auth_provisioned->ID;
}
Checkflow_Settings::update( array( 'jwt_provision_users' => 0 ) );

$cf_auth_sso_filter = function ( $result, $token ) use ( $cf_auth_pass_user ) {
	if ( 'good-sso' === $token ) {
		return get_user_by( 'id', $cf_auth_pass_user['id'] );
	}
	if ( 'denied-sso' === $token ) {
		return new WP_Error( 'checkflow_sso_denied', 'Denied', array( 'status' => 403 ) );
	}
	return $result;
};
add_filter( 'checkflow_verify_sso', $cf_auth_sso_filter, 10, 2 );
$cf_auth_sso_ok = Checkflow_Auth::verify_sso( 'good-sso' );
cf_test_assert( 'the SSO filter signs in the returned user', $cf_auth_sso_ok instanceof WP_User && (int) $cf_auth_sso_ok->ID === $cf_auth_pass_user['id'] );
$cf_auth_sso_err = Checkflow_Auth::verify_sso( 'denied-sso' );
cf_test_assert( 'an SSO WP_Error is returned to the caller', is_wp_error( $cf_auth_sso_err ) && 'checkflow_sso_denied' === $cf_auth_sso_err->get_error_code() );
$cf_auth_sso_unset = Checkflow_Auth::verify_sso( 'unknown-sso' );
cf_test_assert( 'an unhandled SSO token reports no provider', is_wp_error( $cf_auth_sso_unset ) && 'checkflow_sso_unconfigured' === $cf_auth_sso_unset->get_error_code() && 501 === (int) $cf_auth_sso_unset->get_error_data()['status'] );
$cf_auth_sso_bad = Checkflow_Auth::verify_sso( array( 'bad' ) );
cf_test_assert( 'a non-scalar SSO token is rejected without a PHP error', is_wp_error( $cf_auth_sso_bad ) && 'checkflow_sso_format' === $cf_auth_sso_bad->get_error_code() );
remove_filter( 'checkflow_verify_sso', $cf_auth_sso_filter, 10 );
$cf_auth_sso_after = Checkflow_Auth::verify_sso( 'good-sso' );
cf_test_assert( 'SSO is unconfigured when no provider filter handles the token', is_wp_error( $cf_auth_sso_after ) && 'checkflow_sso_unconfigured' === $cf_auth_sso_after->get_error_code() );

$cf_auth_resolver_before = array();
foreach ( array( 'resolved', 'funnel', 'step', 'resolving', 'native_checkout', 'native_cart' ) as $cf_auth_prop ) {
	$cf_auth_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_auth_prop );
	$cf_auth_ref->setAccessible( true );
	$cf_auth_resolver_before[ $cf_auth_prop ] = $cf_auth_ref->getValue();
}
$cf_auth_set_resolver = function ( $funnel, $step ) {
	$values = array( 'resolved' => true, 'funnel' => $funnel, 'step' => $step, 'resolving' => false, 'native_checkout' => false, 'native_cart' => false );
	foreach ( $values as $cf_auth_name => $cf_auth_value ) {
		$cf_auth_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_auth_name );
		$cf_auth_ref->setAccessible( true );
		$cf_auth_ref->setValue( null, $cf_auth_value );
	}
};
$cf_auth_safe = home_url( '/after-login/' );
$cf_auth_set_resolver( $cf_auth_page_funnel, $cf_auth_login_step );
cf_test_eq( 'a login step redirects to the funnel cart step', Checkflow_Auth::redirect_after_login( $cf_auth_page_funnel ), $cf_auth_cart_step->url() );
cf_test_eq( 'the funnel login URL carries the redirect back', Checkflow_Auth::login_url( $cf_auth_page_funnel ), $cf_auth_login_step->url( array( 'redirect_to' => $cf_auth_cart_step->url() ) ) );
cf_test_eq( 'a requested same-site URL is the redirect target', Checkflow_Auth::redirect_after_login( $cf_auth_page_funnel, $cf_auth_safe ), $cf_auth_safe );
cf_test_eq( 'an external redirect target is rejected', Checkflow_Auth::redirect_after_login( $cf_auth_page_funnel, 'https://evil.example/steal' ), home_url( '/' ) );
cf_test_eq( 'a protocol-relative redirect target is rejected', Checkflow_Auth::redirect_after_login( $cf_auth_page_funnel, '//evil.example/steal' ), home_url( '/' ) );
cf_test_eq( 'a javascript redirect target is rejected', Checkflow_Auth::redirect_after_login( $cf_auth_page_funnel, 'javascript:alert(1)' ), home_url( '/' ) );
cf_test_eq( 'a non-scalar redirect target falls back to the funnel step', Checkflow_Auth::redirect_after_login( $cf_auth_page_funnel, array( 'bad' ) ), $cf_auth_cart_step->url() );
$cf_auth_set_resolver( $cf_auth_page_funnel, $cf_auth_cart_step );
cf_test_eq( 'a non-login step keeps its own redirect target', Checkflow_Auth::redirect_after_login( $cf_auth_page_funnel ), $cf_auth_cart_step->url() );
$cf_auth_set_resolver( $cf_auth_page_funnel, null );
cf_test_eq( 'a funnel with no current step redirects to its cart step', Checkflow_Auth::redirect_after_login( $cf_auth_page_funnel ), $cf_auth_cart_step->url() );
$cf_auth_no_cart_funnel = $cf_auth_make_funnel( array( 'mode' => 'required' ) );
$cf_auth_set_resolver( $cf_auth_no_cart_funnel, null );
cf_test_eq( 'a funnel without a cart step redirects home', Checkflow_Auth::redirect_after_login( $cf_auth_no_cart_funnel ), home_url( '/' ) );
$cf_auth_no_login_funnel = $cf_auth_make_funnel( array( 'mode' => 'required' ) );
$cf_auth_no_login_cart   = $cf_auth_attach_step( $cf_auth_no_login_funnel, 'cart', 'cart' );
$cf_auth_set_resolver( $cf_auth_no_login_funnel, null );
cf_test_eq( 'a funnel without a login step uses wp-login with a redirect back', Checkflow_Auth::login_url( $cf_auth_no_login_funnel ), wp_login_url( $cf_auth_no_login_cart->url() ) );
$cf_auth_set_resolver( null, null );
cf_test_eq( 'outside a funnel the login URL is plain wp-login', Checkflow_Auth::login_url(), wp_login_url() );

wp_set_current_user( 0 );
add_filter( 'checkflow_verify_sso', $cf_auth_sso_filter, 10, 2 );
$cf_auth_set_resolver( $cf_auth_page_funnel, $cf_auth_cart_step );
$cf_auth_verify_req = new WP_REST_Request( 'POST', '/checkflow/v1/auth/verify' );
$cf_auth_verify_req->set_param( 'provider', 'sso' );
$cf_auth_verify_req->set_param( 'token', 'good-sso' );
$cf_auth_verify_req->set_param( 'remember', false );
$cf_auth_verify_req->set_param( 'redirect', $cf_auth_safe );
$cf_auth_rest_ok = Checkflow_Rest::verify( $cf_auth_verify_req );
$cf_auth_rest_data = $cf_auth_rest_ok instanceof WP_REST_Response ? $cf_auth_rest_ok->get_data() : array();
cf_test_assert( 'the REST verify endpoint signs in and returns the requested redirect back', $cf_auth_rest_ok instanceof WP_REST_Response && ! empty( $cf_auth_rest_data['ok'] ) && $cf_auth_safe === $cf_auth_rest_data['redirect'] && (int) $cf_auth_rest_data['user']['id'] === $cf_auth_pass_user['id'] && get_current_user_id() === $cf_auth_pass_user['id'], wp_json_encode( $cf_auth_rest_data ) );
wp_set_current_user( 0 );
$cf_auth_verify_req->set_param( 'redirect', 'https://evil.example/steal' );
$cf_auth_rest_safe = Checkflow_Rest::verify( $cf_auth_verify_req );
$cf_auth_rest_safe_data = $cf_auth_rest_safe instanceof WP_REST_Response ? $cf_auth_rest_safe->get_data() : array();
cf_test_assert( 'the REST verify endpoint rejects an external redirect back', ! empty( $cf_auth_rest_safe_data['redirect'] ) && home_url( '/' ) === $cf_auth_rest_safe_data['redirect'], wp_json_encode( $cf_auth_rest_safe_data ) );
wp_set_current_user( 0 );
$cf_auth_verify_req->set_param( 'provider', 'unknown' );
$cf_auth_rest_unknown = Checkflow_Rest::verify( $cf_auth_verify_req );
cf_test_assert( 'the REST verify endpoint rejects an unknown provider', is_wp_error( $cf_auth_rest_unknown ) && 'checkflow_provider' === $cf_auth_rest_unknown->get_error_code() && 400 === (int) $cf_auth_rest_unknown->get_error_data()['status'] );
wp_set_current_user( 0 );
$cf_auth_verify_req->set_param( 'provider', 'sso' );
$cf_auth_verify_req->set_param( 'token', 'unknown-sso' );
$cf_auth_rest_unset = Checkflow_Rest::verify( $cf_auth_verify_req );
cf_test_assert( 'the REST verify endpoint reports an unconfigured SSO provider', is_wp_error( $cf_auth_rest_unset ) && 'checkflow_sso_unconfigured' === $cf_auth_rest_unset->get_error_code() );
remove_filter( 'checkflow_verify_sso', $cf_auth_sso_filter, 10 );

wp_set_current_user( $cf_auth_user_before );
foreach ( array_unique( $cf_auth_phones ) as $cf_auth_clean_phone ) {
	delete_transient( 'checkflow_otp_' . md5( $cf_auth_clean_phone ) );
	delete_transient( 'checkflow_rl_' . md5( 'phone_' . $cf_auth_clean_phone ) );
}
foreach ( array( 'ip_' . $cf_auth_ip1, 'ip_' . $cf_auth_ip2 ) as $cf_auth_rl_key ) {
	delete_transient( 'checkflow_rl_' . md5( $cf_auth_rl_key ) );
}
if ( null === $cf_auth_remote_before ) {
	unset( $_SERVER['REMOTE_ADDR'] );
} else {
	$_SERVER['REMOTE_ADDR'] = $cf_auth_remote_before;
}
foreach ( array_unique( $cf_auth_users ) as $cf_auth_clean_user ) {
	wp_delete_user( (int) $cf_auth_clean_user );
}
update_option( 'checkflow_settings', is_array( $cf_auth_settings_before ) ? $cf_auth_settings_before : array() );
checkflow_settings( true );
foreach ( $cf_auth_resolver_before as $cf_auth_prop => $cf_auth_value ) {
	$cf_auth_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_auth_prop );
	$cf_auth_ref->setAccessible( true );
	$cf_auth_ref->setValue( null, $cf_auth_value );
}
wp_set_current_user( $cf_auth_user_before );

// ---------------------------------------------------------------------------
// 92. P1.12 Date fields: calendars, picker libraries and styles, standard
// storage and display conversion.
// ---------------------------------------------------------------------------
$cf_cal_post_before = $_POST;
cf_test_assert( 'all four calendars are offered', array( 'gregorian', 'persian', 'hijri', 'chinese' ) === array_keys( Checkflow_Calendar::calendars() ) );
$cf_cal_pickers = Checkflow_Calendar::pickers();
cf_test_assert( 'picker libraries list their styles', isset( $cf_cal_pickers['native']['styles']['native'], $cf_cal_pickers['checkflow']['styles']['classic'], $cf_cal_pickers['checkflow']['styles']['compact'], $cf_cal_pickers['checkflow']['styles']['dark'] ) );
cf_test_assert( 'an unknown calendar falls back to Gregorian', 'gregorian' === Checkflow_Calendar::sanitize_calendar( 'bogus' ) && 'persian' === Checkflow_Calendar::sanitize_calendar( 'Persian' ) );
cf_test_assert( 'an unknown picker or style falls back safely', 'native' === Checkflow_Calendar::sanitize_picker( 'bogus' ) && 'classic' === Checkflow_Calendar::sanitize_style( 'bogus' ) );
$cf_cal_resolved = Checkflow_Calendar::resolve( 'persian', 'native', 'dark' );
cf_test_assert( 'a non-Gregorian calendar forces the Checkflow picker and keeps its style', 'persian' === $cf_cal_resolved['calendar'] && 'checkflow' === $cf_cal_resolved['picker'] && 'dark' === $cf_cal_resolved['style'], wp_json_encode( $cf_cal_resolved ) );
$cf_cal_greg = Checkflow_Calendar::resolve( 'gregorian', 'native', 'classic' );
cf_test_assert( 'the native picker keeps its native style', 'native' === $cf_cal_greg['picker'] && 'native' === $cf_cal_greg['style'], wp_json_encode( $cf_cal_greg ) );
$cf_cal_added_picker = function ( $pickers ) {
	$pickers['flatpickr'] = array( 'label' => 'Flatpickr', 'styles' => array( 'airbnb' => 'Airbnb' ) );
	return $pickers;
};
add_filter( 'checkflow_date_pickers', $cf_cal_added_picker );
$cf_cal_custom_picker = Checkflow_Calendar::resolve( 'gregorian', 'flatpickr', 'airbnb' );
cf_test_assert( 'a filter can add a picker library and its style', 'flatpickr' === $cf_cal_custom_picker['picker'] && 'airbnb' === $cf_cal_custom_picker['style'] && isset( Checkflow_Calendar::styles()['airbnb'] ), wp_json_encode( $cf_cal_custom_picker ) );
remove_filter( 'checkflow_date_pickers', $cf_cal_added_picker );
cf_test_assert( 'ISO date validation accepts a real date and rejects a fake one', Checkflow_Calendar::is_iso_date( '2024-02-29' ) && ! Checkflow_Calendar::is_iso_date( '2023-02-29' ) && ! Checkflow_Calendar::is_iso_date( '2024-02-30' ) && ! Checkflow_Calendar::is_iso_date( '1403-13-01' ) );
cf_test_eq( 'a stored ISO date formats as Persian', Checkflow_Calendar::format_iso( '2024-03-20', 'persian' ), '1403-01-01' );
cf_test_eq( 'a stored ISO date formats as Hijri', Checkflow_Calendar::format_iso( '2000-01-01', 'hijri' ), '1420-09-24' );
cf_test_eq( 'a stored ISO date formats as Chinese lunar', Checkflow_Calendar::format_iso( '2024-02-10', 'chinese' ), '2024-01-01' );
cf_test_eq( 'a Chinese leap month is marked in the formatted date', Checkflow_Calendar::format_iso( '2023-03-22', 'chinese' ), '2023-02L-01' );
cf_test_assert( 'calendar dates convert back to the standard ISO date', '2024-03-20' === Checkflow_Calendar::to_standard( '1403-01-01', 'persian' ) && '2000-01-01' === Checkflow_Calendar::to_standard( '1420-09-24', 'hijri' ) && '2023-03-22' === Checkflow_Calendar::to_standard( '2023-02L-01', 'chinese' ) && '2024-02-10' === Checkflow_Calendar::to_standard( '2024-01-01', 'chinese' ) );
cf_test_assert( 'invalid calendar dates are rejected', '' === Checkflow_Calendar::to_standard( '1403-13-01', 'persian' ) && '' === Checkflow_Calendar::to_standard( '2024-13-01', 'chinese' ) && '' === Checkflow_Calendar::to_standard( 'not-a-date', 'gregorian' ) );
cf_test_assert( 'calendar month lengths are correct', 30 === Checkflow_Calendar::month_length( 'persian', 1403, 12 ) && 30 === Checkflow_Calendar::month_length( 'hijri', 1445, 9 ) && 29 === Checkflow_Calendar::month_length( 'chinese', 2023, 2, true ) && 29 === Checkflow_Calendar::month_length( 'chinese', 2024, 1 ) && 30 === Checkflow_Calendar::month_length( 'chinese', 2024, 2 ) );
$cf_cal_js = Checkflow_Calendar::js_config();
cf_test_assert( 'the picker config carries weekdays, month names and labels', 7 === count( $cf_cal_js['weekdays'] ) && 12 === count( $cf_cal_js['months']['persian'] ) && 12 === count( $cf_cal_js['months']['hijri'] ) && 12 === count( $cf_cal_js['months']['chinese'] ) && ! empty( $cf_cal_js['labels']['today'] ) && ! empty( $cf_cal_js['labels']['clear'] ) );

$cf_cal_step = new Checkflow_Step();
$cf_cal_step->key = 'calendar-form';
$cf_cal_step->type = 'landing';
$cf_cal_step->settings = array(
	'form_fields' => array(
		array( 'name' => 'event_date', 'label' => 'Event date', 'type' => 'date', 'required' => 1, 'calendar' => 'persian', 'picker' => 'native', 'style' => 'dark' ),
		array( 'name' => 'plain_date', 'label' => 'Plain date', 'type' => 'date' ),
		array( 'name' => 'lunar_date', 'label' => 'Lunar date', 'type' => 'date', 'calendar' => 'chinese', 'picker' => 'checkflow', 'style' => 'compact' ),
	),
);
$cf_cal_norm = Checkflow_Forms::fields( $cf_cal_step );
cf_test_assert( 'form date fields resolve their calendar, picker and style', 'persian' === $cf_cal_norm[0]['calendar'] && 'checkflow' === $cf_cal_norm[0]['picker'] && 'dark' === $cf_cal_norm[0]['style'] && 'gregorian' === $cf_cal_norm[1]['calendar'] && 'native' === $cf_cal_norm[1]['picker'] && 'native' === $cf_cal_norm[1]['style'] && 'chinese' === $cf_cal_norm[2]['calendar'] && 'compact' === $cf_cal_norm[2]['style'], wp_json_encode( $cf_cal_norm ) );
$cf_cal_field_method = new ReflectionMethod( 'Checkflow_Forms', 'field' );
$cf_cal_field_method->setAccessible( true );
ob_start();
$cf_cal_field_method->invoke( null, $cf_cal_norm[0], '2024-03-20' );
$cf_cal_persian_html = (string) ob_get_clean();
cf_test_assert( 'a custom picker date field shows the Persian date and keeps the ISO value', false !== strpos( $cf_cal_persian_html, 'data-cf-date' ) && false !== strpos( $cf_cal_persian_html, 'data-calendar="persian"' ) && false !== strpos( $cf_cal_persian_html, 'data-style="dark"' ) && false !== strpos( $cf_cal_persian_html, 'value="2024-03-20"' ) && false !== strpos( $cf_cal_persian_html, '1403-01-01' ), $cf_cal_persian_html );
ob_start();
$cf_cal_field_method->invoke( null, $cf_cal_norm[1], '2024-03-20' );
$cf_cal_native_html = (string) ob_get_clean();
cf_test_assert( 'a native date field still renders a browser date input', false !== strpos( $cf_cal_native_html, '<input type="date"' ) && false === strpos( $cf_cal_native_html, 'data-cf-date' ), $cf_cal_native_html );
cf_test_assert( 'date validation accepts the standard ISO value', array() === Checkflow_Forms::validate( $cf_cal_step, array( 'event_date' => '2024-03-20' ) ) );
$cf_cal_errors = Checkflow_Forms::validate( $cf_cal_step, array( 'event_date' => '2024-02-30' ) );
cf_test_assert( 'date validation rejects a calendar-formatted value so only ISO is stored', isset( $cf_cal_errors['event_date'] ), wp_json_encode( $cf_cal_errors ) );
$cf_cal_parse = new ReflectionMethod( 'Checkflow_Admin', 'parse_form_fields' );
$cf_cal_parse->setAccessible( true );
$cf_cal_parsed = $cf_cal_parse->invoke( null, array( 'form_fields' => array( array( 'name' => 'event_date', 'label' => 'Event date', 'type' => 'date', 'calendar' => 'hijri', 'picker' => 'checkflow', 'style' => 'compact' ), array( 'name' => 'bad_date', 'type' => 'date', 'calendar' => 'bogus', 'picker' => 'bogus', 'style' => 'bogus' ) ) ) );
cf_test_assert( 'the admin parser stores resolved calendar settings', 'hijri' === $cf_cal_parsed[0]['calendar'] && 'checkflow' === $cf_cal_parsed[0]['picker'] && 'compact' === $cf_cal_parsed[0]['style'] && 'gregorian' === $cf_cal_parsed[1]['calendar'] && 'checkflow' === $cf_cal_parsed[1]['picker'] && 'classic' === $cf_cal_parsed[1]['style'], wp_json_encode( $cf_cal_parsed ) );
$cf_cal_row = new ReflectionMethod( 'Checkflow_Admin', 'form_field_row' );
$cf_cal_row->setAccessible( true );
ob_start();
$cf_cal_row->invoke( null, 0, array( 'name' => 'event_date', 'type' => 'date', 'calendar' => 'persian', 'picker' => 'checkflow', 'style' => 'compact' ) );
$cf_cal_row_html = (string) ob_get_clean();
cf_test_assert( 'the admin field row offers calendar, picker library and style selects', false !== strpos( $cf_cal_row_html, '[calendar]' ) && false !== strpos( $cf_cal_row_html, '[picker]' ) && false !== strpos( $cf_cal_row_html, '[style]' ) && (bool) preg_match( '/value="persian"[^>]*selected/', $cf_cal_row_html ) && (bool) preg_match( '/value="compact"[^>]*selected/', $cf_cal_row_html ), $cf_cal_row_html );

$cf_cal_config = array(
	'custom' => array(
		array( 'key' => 'delivery_date', 'label' => 'Delivery date', 'type' => 'date', 'calendar' => 'persian', 'picker' => 'native', 'style' => 'dark', 'placeholder' => 'Pick a day' ),
		array( 'key' => 'plain_date', 'label' => 'Plain date', 'type' => 'date' ),
	),
	'conditional' => array(),
);
$cf_cal_customs = Checkflow_Fields::custom_fields( $cf_cal_config );
cf_test_assert( 'custom checkout date fields expose resolved calendar settings', 'persian' === $cf_cal_customs['checkflow_delivery_date']['calendar'] && 'checkflow' === $cf_cal_customs['checkflow_delivery_date']['picker'] && 'dark' === $cf_cal_customs['checkflow_delivery_date']['style'] && 'gregorian' === $cf_cal_customs['checkflow_plain_date']['calendar'], wp_json_encode( $cf_cal_customs ) );
$cf_cal_block = Checkflow_Fields::block_fields( $cf_cal_config );
$cf_cal_delivery = isset( $cf_cal_block['checkflow/delivery_date'] ) ? $cf_cal_block['checkflow/delivery_date'] : array();
cf_test_assert( 'the block checkout carries the date attributes for its date field', isset( $cf_cal_delivery['attributes']['data-cf-date'] ) && 'persian' === $cf_cal_delivery['attributes']['data-calendar'] && 'checkflow' === $cf_cal_delivery['attributes']['data-picker'] && 'dark' === $cf_cal_delivery['attributes']['data-style'] && 'text' === $cf_cal_delivery['type'], wp_json_encode( $cf_cal_delivery ) );

$cf_cal_funnel = new Checkflow_Funnel();
$cf_cal_funnel->id = 0;
$cf_cal_funnel->slug = 'harness-calendar-' . wp_rand( 10000, 99999 );
$cf_cal_funnel->name = 'Harness calendar';
$cf_cal_funnel->status = 'active';
$cf_cal_checkout = new Checkflow_Step();
$cf_cal_checkout->key = 'checkout';
$cf_cal_checkout->type = 'checkout';
$cf_cal_checkout->settings = array( 'field_rules' => $cf_cal_config );
cf_test_assert( 'the calendar test checkout step is built', $cf_cal_funnel && $cf_cal_checkout );
$cf_cal_resolver_props = array( 'resolved' => true, 'funnel' => $cf_cal_funnel, 'step' => $cf_cal_checkout, 'resolving' => false, 'native_checkout' => false, 'native_cart' => false );
$cf_cal_resolver_before = array();
foreach ( $cf_cal_resolver_props as $cf_cal_name => $cf_cal_value ) {
	$cf_cal_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_cal_name );
	$cf_cal_ref->setAccessible( true );
	$cf_cal_resolver_before[ $cf_cal_name ] = $cf_cal_ref->getValue( null );
	$cf_cal_ref->setValue( null, $cf_cal_value );
}
try {
	$cf_cal_filtered = Checkflow_Fields::filter_fields( array( 'billing' => array(), 'shipping' => array(), 'order' => array() ) );
	$cf_cal_filtered_field = isset( $cf_cal_filtered['billing']['checkflow_delivery_date'] ) ? $cf_cal_filtered['billing']['checkflow_delivery_date'] : array();
	cf_test_assert( 'classic checkout passes calendar attributes to the date field', 'date' === ( isset( $cf_cal_filtered_field['type'] ) ? $cf_cal_filtered_field['type'] : '' ) && '1' === $cf_cal_filtered_field['custom_attributes']['data-cf-date'] && 'persian' === $cf_cal_filtered_field['custom_attributes']['data-calendar'] && 'checkflow' === $cf_cal_filtered_field['custom_attributes']['data-picker'] && 'dark' === $cf_cal_filtered_field['custom_attributes']['data-style'] && 'Pick a day' === $cf_cal_filtered_field['custom_attributes']['data-date-placeholder'], wp_json_encode( $cf_cal_filtered_field ) );
	$cf_cal_order = function_exists( 'wc_create_order' ) ? wc_create_order() : null;
	if ( $cf_cal_order && ! is_wp_error( $cf_cal_order ) ) {
		$_POST['checkflow_delivery_date'] = '1403-02-31';
		$_POST['checkflow_plain_date']    = '2024-03-20';
		Checkflow_Fields::save_custom_fields( $cf_cal_order );
		cf_test_assert( 'a saved custom date stores the standard ISO date', '2024-05-20' === $cf_cal_order->get_meta( '_checkflow_delivery_date' ) && '2024-03-20' === $cf_cal_order->get_meta( '_checkflow_plain_date' ), $cf_cal_order->get_meta( '_checkflow_delivery_date' ) . ' / ' . $cf_cal_order->get_meta( '_checkflow_plain_date' ) );
		$cf_cal_order->delete( true );
	} else {
		cf_test_assert( 'the calendar date field test order is creatable', false );
	}
} finally {
	$_POST = $cf_cal_post_before;
	foreach ( $cf_cal_resolver_before as $cf_cal_name => $cf_cal_value ) {
		$cf_cal_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_cal_name );
		$cf_cal_ref->setAccessible( true );
		$cf_cal_ref->setValue( null, $cf_cal_value );
	}
}

// ---------------------------------------------------------------------------
// 93. Custom checkout fields editor: rows, date controls, JSON remainder and
// saving.
// ---------------------------------------------------------------------------
$cf_custom_row_method = new ReflectionMethod( 'Checkflow_Admin', 'custom_field_row' );
$cf_custom_row_method->setAccessible( true );
ob_start();
$cf_custom_row_method->invoke(
	null,
	0,
	array(
		'key'         => 'checkflow_delivery_date',
		'label'       => 'Delivery date',
		'type'        => 'date',
		'required'    => 1,
		'placeholder' => 'Pick a day',
		'calendar'    => 'persian',
		'picker'      => 'native',
		'style'       => 'dark',
	)
);
$cf_custom_row_html = (string) ob_get_clean();
cf_test_assert(
	'the custom field row offers calendar, picker library and style selects',
	false !== strpos( $cf_custom_row_html, '[field_rules][custom][{{cf}}][key]' )
	&& false !== strpos( $cf_custom_row_html, '[field_rules][custom][{{cf}}][calendar]' )
	&& false !== strpos( $cf_custom_row_html, '[field_rules][custom][{{cf}}][picker]' )
	&& false !== strpos( $cf_custom_row_html, '[field_rules][custom][{{cf}}][style]' )
	&& (bool) preg_match( '/value="persian"[^>]*selected/', $cf_custom_row_html )
	&& (bool) preg_match( '/value="checkflow"[^>]*selected/', $cf_custom_row_html )
	&& (bool) preg_match( '/value="dark"[^>]*selected/', $cf_custom_row_html ),
	$cf_custom_row_html
);

$cf_custom_section_method = new ReflectionMethod( 'Checkflow_Admin', 'section_fields' );
$cf_custom_section_method->setAccessible( true );
$cf_custom_section_html = (string) $cf_custom_section_method->invoke(
	null,
	0,
	array(
		'field_rules' => array(
			'custom'      => array(
				array( 'key' => 'delivery_date', 'label' => 'Delivery date', 'type' => 'date', 'calendar' => 'persian', 'picker' => 'native', 'style' => 'compact' ),
				array( 'key' => 'gift_note', 'label' => 'Gift note', 'type' => 'text' ),
			),
			'conditional' => array(
				array(
					'field' => 'delivery_date',
					'rules' => array( 'all' => array( array( 'source' => 'customer.logged_in', 'operator' => 'is', 'value' => '1' ) ) ),
				),
			),
		),
	)
);
cf_test_assert(
	'the checkout fields section shows custom field rows and an add button',
	false !== strpos( $cf_custom_section_html, 'checkflow-customfields-rows' )
	&& false !== strpos( $cf_custom_section_html, 'checkflow-add-customfield' )
	&& false !== strpos( $cf_custom_section_html, 'checkflow-customfield-row' )
	&& false !== strpos( $cf_custom_section_html, 'value="checkflow_delivery_date"' )
	&& false !== strpos( $cf_custom_section_html, 'value="Gift note"' )
	&& false !== strpos( $cf_custom_section_html, '<option value="checkflow_delivery_date"' )
	&& (bool) preg_match( '/value="persian"[^>]*selected/', $cf_custom_section_html )
	&& (bool) preg_match( '/value="compact"[^>]*selected/', $cf_custom_section_html ),
	$cf_custom_section_html
);

$cf_custom_json_method = new ReflectionMethod( 'Checkflow_Admin', 'section_json' );
$cf_custom_json_method->setAccessible( true );
$cf_custom_json_html = (string) $cf_custom_json_method->invoke(
	null,
	0,
	array(
		'field_rules' => array(
			'custom'        => array( array( 'key' => 'delivery_date', 'label' => 'Delivery date', 'type' => 'date' ) ),
			'smart_country' => 1,
			'handwritten'   => 'keep',
		),
	)
);
cf_test_assert(
	'the advanced field rules JSON leaves row-managed rules out',
	false !== strpos( $cf_custom_json_html, 'handwritten' )
	&& false === strpos( $cf_custom_json_html, 'delivery_date' )
	&& false === strpos( $cf_custom_json_html, 'smart_country' ),
	$cf_custom_json_html
);

$cf_custom_parse_method = new ReflectionMethod( 'Checkflow_Admin', 'parse_field_rules' );
$cf_custom_parse_method->setAccessible( true );
$cf_custom_errors = array();
$cf_custom_args   = array(
	array(
		'field_rules' => array(
			'custom'      => array(
				array( 'key' => 'delivery_date', 'label' => 'Delivery date', 'type' => 'date', 'required' => '1', 'placeholder' => 'Pick a day', 'calendar' => 'persian', 'picker' => 'native', 'style' => 'dark' ),
				array( 'key' => 'gift_size', 'label' => 'Gift size', 'type' => 'select', 'options' => 'Basic, Pro|pro' ),
				array( 'key' => 'gift_note', 'label' => 'Gift note', 'type' => 'bogus' ),
				array( 'key' => '', 'label' => 'No key' ),
			),
			'conditional' => array(
				array( 'field' => 'delivery_date', 'source' => 'customer.logged_in', 'operator' => 'is', 'value' => '1' ),
			),
		),
		'field_rules_advanced' => wp_json_encode(
			array(
				'custom'      => array(
					array( 'key' => 'extra_note', 'label' => 'Extra note', 'type' => 'text' ),
					array( 'key' => 'delivery_date', 'label' => 'Old label', 'type' => 'text' ),
				),
				'handwritten' => 'keep',
			)
		),
	),
	&$cf_custom_errors,
);
$cf_custom_parsed = $cf_custom_parse_method->invokeArgs( null, $cf_custom_args );
$cf_custom_map    = array();
foreach ( (array) ( isset( $cf_custom_parsed['custom'] ) ? $cf_custom_parsed['custom'] : array() ) as $cf_custom_item ) {
	if ( isset( $cf_custom_item['key'] ) ) {
		$cf_custom_map[ $cf_custom_item['key'] ] = $cf_custom_item;
	}
}
cf_test_assert(
	'custom date rows save resolved calendar, picker and style and beat a JSON duplicate',
	isset( $cf_custom_map['checkflow_delivery_date'] )
	&& 'date' === $cf_custom_map['checkflow_delivery_date']['type']
	&& 'Delivery date' === $cf_custom_map['checkflow_delivery_date']['label']
	&& 'persian' === $cf_custom_map['checkflow_delivery_date']['calendar']
	&& 'checkflow' === $cf_custom_map['checkflow_delivery_date']['picker']
	&& 'dark' === $cf_custom_map['checkflow_delivery_date']['style']
	&& 1 === $cf_custom_map['checkflow_delivery_date']['required']
	&& 'Pick a day' === $cf_custom_map['checkflow_delivery_date']['placeholder'],
	wp_json_encode( $cf_custom_map )
);
cf_test_assert(
	'custom select rows parse options and hand-written JSON fields survive',
	isset( $cf_custom_map['checkflow_gift_size']['options'] )
	&& 2 === count( $cf_custom_map['checkflow_gift_size']['options'] )
	&& array( 'value' => 'pro', 'label' => 'Pro' ) === $cf_custom_map['checkflow_gift_size']['options'][1]
	&& isset( $cf_custom_map['checkflow_gift_note'] )
	&& 'text' === $cf_custom_map['checkflow_gift_note']['type']
	&& isset( $cf_custom_map['extra_note'] )
	&& 'Extra note' === $cf_custom_map['extra_note']['label']
	&& 4 === count( $cf_custom_map ),
	wp_json_encode( $cf_custom_map )
);
cf_test_assert(
	'a conditional can name a custom field defined by a row and extra JSON keys survive',
	isset( $cf_custom_parsed['conditional'][0] )
	&& 'checkflow_delivery_date' === $cf_custom_parsed['conditional'][0]['field']
	&& 'keep' === $cf_custom_parsed['handwritten'],
	wp_json_encode( $cf_custom_parsed )
);

// ---------------------------------------------------------------------------
// 94. Calendar dates save on the order as ISO dates and display in the chosen
// calendar on the order screens.
// ---------------------------------------------------------------------------
$cf_ord_config = array(
	'custom' => array(
		array( 'key' => 'persian_date', 'label' => 'Persian date', 'type' => 'date', 'calendar' => 'persian', 'picker' => 'checkflow', 'style' => 'classic' ),
		array( 'key' => 'hijri_date', 'label' => 'Hijri date', 'type' => 'date', 'calendar' => 'hijri', 'picker' => 'checkflow', 'style' => 'classic' ),
		array( 'key' => 'chinese_date', 'label' => 'Chinese date', 'type' => 'date', 'calendar' => 'chinese', 'picker' => 'checkflow', 'style' => 'classic' ),
		array( 'key' => 'chinese_leap', 'label' => 'Chinese leap date', 'type' => 'date', 'calendar' => 'chinese', 'picker' => 'checkflow', 'style' => 'classic' ),
	),
);
$cf_ord_step = new Checkflow_Step();
$cf_ord_step->key = 'checkout';
$cf_ord_step->type = 'checkout';
$cf_ord_step->settings = array( 'field_rules' => $cf_ord_config );
$cf_ord_funnel = new Checkflow_Funnel();
$cf_ord_funnel->id = 0;
$cf_ord_funnel->slug = 'harness-order-calendar-' . wp_rand( 10000, 99999 );
$cf_ord_funnel->name = 'Harness order calendar';
$cf_ord_funnel->status = 'active';
$cf_ord_resolver_props = array( 'resolved' => true, 'funnel' => $cf_ord_funnel, 'step' => $cf_ord_step, 'resolving' => false, 'native_checkout' => false, 'native_cart' => false );
$cf_ord_resolver_before = array();
foreach ( $cf_ord_resolver_props as $cf_ord_name => $cf_ord_value ) {
	$cf_ord_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_ord_name );
	$cf_ord_ref->setAccessible( true );
	$cf_ord_resolver_before[ $cf_ord_name ] = $cf_ord_ref->getValue( null );
	$cf_ord_ref->setValue( null, $cf_ord_value );
}
$cf_ord_post_before = $_POST;
$cf_ord_hijri_iso = Checkflow_Calendar::to_standard( '1445-02-29', 'hijri' );
cf_test_assert( 'the Hijri date that is not a Gregorian date converts to ISO', Checkflow_Calendar::is_iso_date( $cf_ord_hijri_iso ) && '1445-02-29' === Checkflow_Calendar::format_iso( $cf_ord_hijri_iso, 'hijri' ), $cf_ord_hijri_iso );
try {
	$cf_ord_order = function_exists( 'wc_create_order' ) ? wc_create_order() : null;
	if ( $cf_ord_order && ! is_wp_error( $cf_ord_order ) ) {
		// The picker writes the standard ISO date into the field: picking
		// 1403-01-01 Persian writes 2024-03-20, 1420-09-24 Hijri writes
		// 2000-01-01, 2024-01-01 Chinese writes 2024-02-10 and the Chinese
		// leap month 2023-02L-01 writes 2023-03-22.
		$_POST['checkflow_persian_date'] = '2024-03-20';
		$_POST['checkflow_hijri_date']   = '2000-01-01';
		$_POST['checkflow_chinese_date'] = '2024-02-10';
		$_POST['checkflow_chinese_leap'] = '2023-03-22';
		Checkflow_Fields::save_custom_fields( $cf_ord_order );
		$cf_ord_saved = array(
			'persian' => $cf_ord_order->get_meta( '_checkflow_persian_date' ),
			'hijri'   => $cf_ord_order->get_meta( '_checkflow_hijri_date' ),
			'chinese' => $cf_ord_order->get_meta( '_checkflow_chinese_date' ),
			'leap'    => $cf_ord_order->get_meta( '_checkflow_chinese_leap' ),
		);
		cf_test_assert(
			'picked Persian, Hijri and Chinese lunar dates save on the order as standard ISO dates',
			'2024-03-20' === $cf_ord_saved['persian'] && '2000-01-01' === $cf_ord_saved['hijri'] && '2024-02-10' === $cf_ord_saved['chinese'] && '2023-03-22' === $cf_ord_saved['leap'],
			wp_json_encode( $cf_ord_saved )
		);
		$cf_ord_rows = Checkflow_Fields::order_field_rows( $cf_ord_order );
		$cf_ord_displays = array();
		foreach ( $cf_ord_rows as $cf_ord_row ) {
			$cf_ord_displays[ $cf_ord_row['key'] ] = $cf_ord_row['display'];
		}
		cf_test_assert(
			'the order displays each saved date back in its chosen calendar',
			'1403-01-01' === ( isset( $cf_ord_displays['checkflow_persian_date'] ) ? $cf_ord_displays['checkflow_persian_date'] : '' )
			&& '1420-09-24' === ( isset( $cf_ord_displays['checkflow_hijri_date'] ) ? $cf_ord_displays['checkflow_hijri_date'] : '' )
			&& '2024-01-01' === ( isset( $cf_ord_displays['checkflow_chinese_date'] ) ? $cf_ord_displays['checkflow_chinese_date'] : '' )
			&& '2023-02L-01' === ( isset( $cf_ord_displays['checkflow_chinese_leap'] ) ? $cf_ord_displays['checkflow_chinese_leap'] : '' )
			&& '2024-03-20' === ( isset( $cf_ord_rows[0]['value'] ) ? $cf_ord_rows[0]['value'] : '' ),
			wp_json_encode( $cf_ord_displays )
		);
		ob_start();
		Checkflow_Fields::render_admin_order_fields( $cf_ord_order );
		$cf_ord_admin_html = (string) ob_get_clean();
		cf_test_assert(
			'the order edit screen shows custom fields in the chosen calendar',
			false !== strpos( $cf_ord_admin_html, 'Persian date' ) && false !== strpos( $cf_ord_admin_html, '1403-01-01' ) && false !== strpos( $cf_ord_admin_html, '1420-09-24' ) && false !== strpos( $cf_ord_admin_html, '2024-01-01' ) && false !== strpos( $cf_ord_admin_html, '2023-02L-01' ),
			$cf_ord_admin_html
		);
		ob_start();
		Checkflow_Fields::render_order_fields( $cf_ord_order );
		$cf_ord_customer_html = (string) ob_get_clean();
		cf_test_assert(
			'the customer order details page shows custom dates in the chosen calendar',
			false !== strpos( $cf_ord_customer_html, 'Checkout fields' ) && false !== strpos( $cf_ord_customer_html, 'Persian date:' ) && false !== strpos( $cf_ord_customer_html, '1403-01-01' ) && false !== strpos( $cf_ord_customer_html, '1420-09-24' ) && false !== strpos( $cf_ord_customer_html, '2024-01-01' ) && false !== strpos( $cf_ord_customer_html, '2023-02L-01' ),
			$cf_ord_customer_html
		);
		ob_start();
		Checkflow_Fields::render_email_order_fields( $cf_ord_order, false, true );
		$cf_ord_email_text = (string) ob_get_clean();
		cf_test_assert(
			'order emails show custom dates in the saved calendar',
			false !== strpos( $cf_ord_email_text, 'Persian date: 1403-01-01' ) && false !== strpos( $cf_ord_email_text, 'Chinese leap date: 2023-02L-01' ),
			$cf_ord_email_text
		);
		ob_start();
		Checkflow_Fields::render_email_order_fields( $cf_ord_order, false, false );
		$cf_ord_email_html = (string) ob_get_clean();
		cf_test_assert(
			'HTML order emails show the Checkout fields section',
			false !== strpos( $cf_ord_email_html, '<h2>Checkout fields</h2>' ) && false !== strpos( $cf_ord_email_html, '1403-01-01' ),
			$cf_ord_email_html
		);
		$cf_ord_order->delete( true );
	} else {
		cf_test_assert( 'the order calendar test order is creatable', false );
	}

	$cf_ord_block_fields = Checkflow_Fields::block_fields( $cf_ord_config );
	$cf_ord_sanitize = function ( $id, $value ) use ( $cf_ord_block_fields ) {
		return isset( $cf_ord_block_fields[ $id ]['sanitize_callback'] ) && is_callable( $cf_ord_block_fields[ $id ]['sanitize_callback'] ) ? call_user_func( $cf_ord_block_fields[ $id ]['sanitize_callback'], $value ) : null;
	};
	$cf_ord_sanitized = array(
		'persian' => $cf_ord_sanitize( 'checkflow/persian_date', '1403-02-31' ),
		'hijri'   => $cf_ord_sanitize( 'checkflow/hijri_date', '1445-02-29' ),
		'chinese' => $cf_ord_sanitize( 'checkflow/chinese_date', '2024-02-10' ),
		'leap'    => $cf_ord_sanitize( 'checkflow/chinese_leap', '2023-02L-01' ),
	);
	cf_test_assert(
		'the block checkout sanitizer turns picked calendar dates into standard ISO dates',
		'2024-05-20' === $cf_ord_sanitized['persian'] && $cf_ord_hijri_iso === $cf_ord_sanitized['hijri'] && '2024-02-10' === $cf_ord_sanitized['chinese'] && '2023-03-22' === $cf_ord_sanitized['leap'],
		wp_json_encode( $cf_ord_sanitized )
	);

	$cf_ord_block_order = function_exists( 'wc_create_order' ) ? wc_create_order() : null;
	if ( $cf_ord_block_order && ! is_wp_error( $cf_ord_block_order ) ) {
		Checkflow_Fields::mirror_block_value( 'checkflow/persian_date', '1403-02-31', 'other', $cf_ord_block_order );
		Checkflow_Fields::mirror_block_value( 'checkflow/hijri_date', '1445-02-29', 'other', $cf_ord_block_order );
		Checkflow_Fields::mirror_block_value( 'checkflow/chinese_leap', '2023-02L-01', 'other', $cf_ord_block_order );
		Checkflow_Fields::mirror_block_value( 'checkflow/chinese_date', '2024-02-10', 'other', $cf_ord_block_order );
		$cf_ord_mirrored = array(
			'persian' => $cf_ord_block_order->get_meta( '_checkflow_persian_date' ),
			'hijri'   => $cf_ord_block_order->get_meta( '_checkflow_hijri_date' ),
			'chinese' => $cf_ord_block_order->get_meta( '_checkflow_chinese_date' ),
			'leap'    => $cf_ord_block_order->get_meta( '_checkflow_chinese_leap' ),
		);
		cf_test_assert(
			'a block checkout date is mirrored onto the order meta as a standard ISO date',
			'2024-05-20' === $cf_ord_mirrored['persian'] && $cf_ord_hijri_iso === $cf_ord_mirrored['hijri'] && '2024-02-10' === $cf_ord_mirrored['chinese'] && '2023-03-22' === $cf_ord_mirrored['leap'],
			wp_json_encode( $cf_ord_mirrored )
		);
		$cf_ord_block_order->delete( true );
	} else {
		cf_test_assert( 'the block calendar test order is creatable', false );
	}

	$cf_ord_form_step = new Checkflow_Step();
	$cf_ord_form_step->key = 'calendar-order-form';
	$cf_ord_form_step->type = 'landing';
	$cf_ord_form_step->settings = array(
		'form_fields' => array(
			array( 'name' => 'persian_form_date', 'label' => 'Persian form date', 'type' => 'date', 'calendar' => 'persian' ),
			array( 'name' => 'hijri_form_date', 'label' => 'Hijri form date', 'type' => 'date', 'calendar' => 'hijri' ),
			array( 'name' => 'chinese_form_date', 'label' => 'Chinese form date', 'type' => 'date', 'calendar' => 'chinese' ),
		),
	);
	$cf_ord_form_fields = Checkflow_Forms::fields( $cf_ord_form_step );
	$cf_ord_field_method = new ReflectionMethod( 'Checkflow_Forms', 'field' );
	$cf_ord_field_method->setAccessible( true );
	foreach ( array( 0 => '2024-03-20', 1 => '2000-01-01', 2 => '2023-03-22' ) as $cf_ord_index => $cf_ord_iso ) {
		ob_start();
		$cf_ord_field_method->invoke( null, $cf_ord_form_fields[ $cf_ord_index ], $cf_ord_iso );
		$cf_ord_form_html = (string) ob_get_clean();
		cf_test_assert(
			'the form field keeps the ISO value and displays the saved ' . $cf_ord_form_fields[ $cf_ord_index ]['calendar'] . ' date',
			false !== strpos( $cf_ord_form_html, 'value="' . $cf_ord_iso . '"' ) && false !== strpos( $cf_ord_form_html, Checkflow_Calendar::format_iso( $cf_ord_iso, $cf_ord_form_fields[ $cf_ord_index ]['calendar'] ) ),
			$cf_ord_form_html
		);
	}
} finally {
	$_POST = $cf_ord_post_before;
	foreach ( $cf_ord_resolver_before as $cf_ord_name => $cf_ord_value ) {
		$cf_ord_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_ord_name );
		$cf_ord_ref->setAccessible( true );
		$cf_ord_ref->setValue( null, $cf_ord_value );
	}
}

// ---------------------------------------------------------------------------
// 95. Checkout block date fields and order screens.
// ---------------------------------------------------------------------------
$cf_blk_config = array(
	'custom' => array(
		array( 'key' => 'persian_date', 'label' => 'Persian date', 'type' => 'date', 'calendar' => 'persian', 'picker' => 'checkflow', 'style' => 'classic', 'placeholder' => 'Choose a day' ),
		array( 'key' => 'hijri_date', 'label' => 'Hijri date', 'type' => 'date', 'calendar' => 'hijri', 'picker' => 'checkflow', 'style' => 'classic' ),
	),
);
$cf_blk_fields = Checkflow_Fields::block_fields( $cf_blk_config );
$cf_blk_persian = isset( $cf_blk_fields['checkflow/persian_date'] ) ? $cf_blk_fields['checkflow/persian_date'] : array();
$cf_blk_hijri   = isset( $cf_blk_fields['checkflow/hijri_date'] ) ? $cf_blk_fields['checkflow/hijri_date'] : array();
cf_test_assert(
	'the block date field uses the configured placeholder without an invalid placeholder attribute',
	'Choose a day' === ( isset( $cf_blk_persian['attributes']['data-date-placeholder'] ) ? $cf_blk_persian['attributes']['data-date-placeholder'] : '' )
	&& ! isset( $cf_blk_persian['attributes']['placeholder'] )
	&& ! isset( $cf_blk_hijri['attributes']['data-date-placeholder'] ),
	wp_json_encode( array( $cf_blk_persian, $cf_blk_hijri ) )
);
$cf_blk_order = new WC_Order();
$cf_blk_admin = Checkflow_Fields::filter_admin_block_fields(
	array(
		'first_name'                         => array( 'label' => 'First name' ),
		'checkflow/persian_date'             => array( 'label' => 'Persian date' ),
		'_wc_other/checkflow/hijri_date'     => array( 'label' => 'Hijri date' ),
		'chinese_date'                       => array( 'label' => 'Chinese date' ),
	),
	$cf_blk_order
);
cf_test_assert(
	'the admin order address box drops Checkflow block fields and keeps other fields',
	isset( $cf_blk_admin['first_name'] ) && isset( $cf_blk_admin['chinese_date'] )
	&& ! isset( $cf_blk_admin['checkflow/persian_date'] ) && ! isset( $cf_blk_admin['_wc_other/checkflow/hijri_date'] ),
	wp_json_encode( array_keys( $cf_blk_admin ) )
);
cf_test_assert(
	'custom checkout fields show on the admin and customer order screens',
	false !== has_action( 'woocommerce_admin_order_data_after_order_details', array( 'Checkflow_Fields', 'render_admin_order_fields' ) )
	&& false !== has_action( 'woocommerce_order_details_after_order_table', array( 'Checkflow_Fields', 'render_order_fields' ) ),
	'admin and customer order hooks active'
);
cf_test_assert(
	'the block confirmation filter hides Checkflow fields in customer order details and emails',
	false !== has_filter( 'woocommerce_filter_fields_for_order_confirmation', array( 'Checkflow_Fields', 'filter_block_confirmation_fields' ) )
	&& false === Checkflow_Fields::filter_block_confirmation_fields( true, array( 'id' => 'checkflow/persian_date' ), array(), array( 'caller' => 'CheckoutFieldsFrontend::render_order_other_fields' ) )
	&& false === Checkflow_Fields::filter_block_confirmation_fields( true, array( 'id' => 'checkflow/persian_date' ), array(), array( 'caller' => 'WC_Email::additional_checkout_fields' ) )
	&& false === Checkflow_Fields::filter_block_confirmation_fields( true, array( 'id' => 'checkflow/persian_date' ), array(), array( 'caller' => 'AdditionalFields::render_content' ) )
	&& true === Checkflow_Fields::filter_block_confirmation_fields( true, array( 'id' => 'checkflow/persian_date' ), array(), array( 'caller' => 'Another_Plugin::render' ) )
	&& true === Checkflow_Fields::filter_block_confirmation_fields( true, array( 'id' => 'other/field' ), array(), array( 'caller' => 'CheckoutFieldsFrontend::render_order_other_fields' ) ),
	'filter hides only Checkflow block fields in Checkflow-displayed contexts'
);
cf_test_assert(
	'the Store API checkout update action stamps Checkflow order context',
	false !== has_action( 'woocommerce_store_api_checkout_update_order_from_request', array( 'Checkflow_Commerce', 'stamp_order' ) ),
	'woocommerce_store_api_checkout_update_order_from_request stamp_order hook'
);
$cf_blk_stamp_order = function_exists( 'wc_create_order' ) ? wc_create_order() : null;
if ( $cf_blk_stamp_order && ! is_wp_error( $cf_blk_stamp_order ) ) {
	$cf_blk_funnel = new Checkflow_Funnel();
	$cf_blk_funnel->id = 43210;
	$cf_blk_funnel->slug = 'harness-block-stamp';
	$cf_blk_funnel->name = 'Harness block stamp';
	$cf_blk_funnel->status = 'active';
	$cf_blk_step = new Checkflow_Step();
	$cf_blk_step->id = 54321;
	$cf_blk_step->key = 'checkout';
	$cf_blk_step->type = 'checkout';
	$cf_blk_resolver_keys = array( 'funnel', 'step', 'resolved', 'resolving', 'native_checkout', 'native_cart' );
	$cf_blk_resolver_before = array();
	foreach ( $cf_blk_resolver_keys as $cf_blk_key ) {
		$cf_blk_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_blk_key );
		$cf_blk_ref->setAccessible( true );
		$cf_blk_resolver_before[ $cf_blk_key ] = $cf_blk_ref->getValue( null );
	}
	try {
		foreach ( array( 'resolved' => true, 'funnel' => $cf_blk_funnel, 'step' => $cf_blk_step, 'resolving' => false, 'native_checkout' => false, 'native_cart' => false ) as $cf_blk_key => $cf_blk_value ) {
			$cf_blk_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_blk_key );
			$cf_blk_ref->setAccessible( true );
			$cf_blk_ref->setValue( null, $cf_blk_value );
		}
		Checkflow_Commerce::stamp_order( $cf_blk_stamp_order );
		cf_test_assert(
			'stamp_order writes the Checkflow funnel, step and session on a block order',
			43210 === (int) $cf_blk_stamp_order->get_meta( '_checkflow_funnel_id' )
			&& 54321 === (int) $cf_blk_stamp_order->get_meta( '_checkflow_step_id' )
			&& 'checkout' === $cf_blk_stamp_order->get_meta( '_checkflow_step' )
			&& '' !== (string) $cf_blk_stamp_order->get_meta( '_checkflow_session' ),
			wp_json_encode( array( $cf_blk_stamp_order->get_meta( '_checkflow_funnel_id' ), $cf_blk_stamp_order->get_meta( '_checkflow_step_id' ), $cf_blk_stamp_order->get_meta( '_checkflow_step' ), $cf_blk_stamp_order->get_meta( '_checkflow_session' ) ) )
		);
	} finally {
		foreach ( $cf_blk_resolver_before as $cf_blk_key => $cf_blk_value ) {
			$cf_blk_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_blk_key );
			$cf_blk_ref->setAccessible( true );
			$cf_blk_ref->setValue( null, $cf_blk_value );
		}
	}
	$cf_blk_stamp_order->delete( true );
} else {
	cf_test_assert( 'the block stamp test order is creatable', false );
}

// ---------------------------------------------------------------------------
// 96. Date field localization: language, digits, week start and display.
// ---------------------------------------------------------------------------
cf_test_assert(
	'picker language, digit, week start and display options are offered',
	array( 'site', 'en', 'fa', 'ar', 'zh' ) === array_keys( Checkflow_Calendar::languages() )
	&& array( 'latin', 'persian', 'arabic', 'chinese' ) === array_keys( Checkflow_Calendar::digit_sets() )
	&& isset( Checkflow_Calendar::week_starts()['site'], Checkflow_Calendar::week_starts()['saturday'] )
	&& array( 'auto', 'numeric', 'text' ) === array_keys( Checkflow_Calendar::formats() )
);
cf_test_assert(
	'an unknown localization value falls back safely',
	'site' === Checkflow_Calendar::sanitize_lang( 'bogus' )
	&& 'latin' === Checkflow_Calendar::sanitize_digits( 'bogus' )
	&& 'auto' === Checkflow_Calendar::sanitize_format( 'bogus' )
	&& 'sunday' === Checkflow_Calendar::sanitize_week_start( 'bogus' )
);
$cf_loc_days = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );
$cf_loc_site_index = (int) get_option( 'start_of_week', 0 );
$cf_loc_site_day = isset( $cf_loc_days[ $cf_loc_site_index ] ) ? $cf_loc_days[ $cf_loc_site_index ] : 'sunday';
cf_test_assert(
	'the default localization keeps the native picker and the site week start',
	'native' === $cf_cal_greg['picker'] && $cf_loc_site_day === $cf_cal_greg['week_start']
	&& 'site' === $cf_cal_greg['lang'] && 'latin' === $cf_cal_greg['digits'] && 'auto' === $cf_cal_greg['format'],
	wp_json_encode( $cf_cal_greg )
);
$cf_loc_resolved = Checkflow_Calendar::resolve( 'gregorian', 'native', 'classic', 'fa', 'persian', 'monday', 'text' );
cf_test_assert(
	'a custom language, digit set or week start forces the Checkflow picker',
	'checkflow' === $cf_loc_resolved['picker'] && 'gregorian' === $cf_loc_resolved['calendar']
	&& 'fa' === $cf_loc_resolved['lang'] && 'persian' === $cf_loc_resolved['digits']
	&& 'monday' === $cf_loc_resolved['week_start'] && 'text' === $cf_loc_resolved['format'],
	wp_json_encode( $cf_loc_resolved )
);
cf_test_eq( 'a Persian month-name display uses the chosen language and digits', Checkflow_Calendar::format_iso( '2024-03-20', 'persian', array( 'lang' => 'fa', 'digits' => 'persian', 'format' => 'text' ) ), '۱ فروردین ۱۴۰۳' );
cf_test_eq( 'a Gregorian month-name display uses the chosen language', Checkflow_Calendar::format_iso( '2024-03-20', 'gregorian', array( 'lang' => 'en', 'format' => 'text' ) ), '20 March 2024' );
cf_test_eq( 'numeric calendar display uses the chosen digits', Checkflow_Calendar::format_iso( '2024-03-20', 'persian', array( 'digits' => 'arabic' ) ), '١٤٠٣-٠١-٠١' );
cf_test_eq( 'a Chinese month-name display uses Chinese digits', Checkflow_Calendar::format_iso( '2024-02-10', 'chinese', array( 'lang' => 'zh', 'digits' => 'chinese', 'format' => 'text' ) ), '一 一月 二〇二四' );
cf_test_eq( 'Chinese month and day numbers use Chinese numerals', Checkflow_Calendar::format_iso( '2026-12-23', 'chinese', array( 'lang' => 'zh', 'digits' => 'chinese', 'format' => 'text' ) ), '十五 十一月 二〇二六' );
cf_test_eq( 'Chinese numerals cover the tens and thirties', '十' === Checkflow_Calendar::chinese_number( 10 ) && '二十' === Checkflow_Calendar::chinese_number( 20 ) && '三十一' === Checkflow_Calendar::chinese_number( 31 ), true );
cf_test_eq( 'a Chinese leap month display keeps its marker in the month-name format', Checkflow_Calendar::format_iso( '2023-03-22', 'chinese', array( 'lang' => 'en', 'format' => 'text' ) ), '1 Leap Month 2 2023' );
$cf_loc_js = Checkflow_Calendar::js_config();
cf_test_assert(
	'the picker config carries per-language names, digits and labels',
	isset( $cf_loc_js['locales']['fa'], $cf_loc_js['locales']['ar'], $cf_loc_js['locales']['zh'], $cf_loc_js['locales']['en'] )
	&& 12 === count( $cf_loc_js['locales']['fa']['months']['persian'] )
	&& 'فروردین' === $cf_loc_js['locales']['fa']['months']['persian'][0]
	&& 'امروز' === $cf_loc_js['locales']['fa']['labels']['today']
	&& '۱' === $cf_loc_js['numerals']['persian']['1']
	&& '١' === $cf_loc_js['numerals']['arabic']['1']
	&& '一' === $cf_loc_js['numerals']['chinese']['1'],
	wp_json_encode( array_keys( $cf_loc_js ) )
);
$cf_loc_row = new ReflectionMethod( 'Checkflow_Admin', 'form_field_row' );
$cf_loc_row->setAccessible( true );
ob_start();
$cf_loc_row->invoke( null, 0, array( 'name' => 'event_date', 'type' => 'date', 'calendar' => 'persian', 'picker' => 'checkflow', 'style' => 'classic', 'lang' => 'fa', 'digits' => 'persian', 'week_start' => 'saturday', 'format' => 'text' ) );
$cf_loc_row_html = (string) ob_get_clean();
cf_test_assert(
	'the admin field row offers language, digits, week start and date display selects',
	false !== strpos( $cf_loc_row_html, '[lang]' ) && false !== strpos( $cf_loc_row_html, '[digits]' )
	&& false !== strpos( $cf_loc_row_html, '[week_start]' ) && false !== strpos( $cf_loc_row_html, '[format]' )
	&& (bool) preg_match( '/value="fa"[^>]*selected/', $cf_loc_row_html )
	&& (bool) preg_match( '/value="persian"[^>]*selected/', $cf_loc_row_html )
	&& (bool) preg_match( '/value="saturday"[^>]*selected/', $cf_loc_row_html )
	&& (bool) preg_match( '/value="text"[^>]*selected/', $cf_loc_row_html ),
	$cf_loc_row_html
);
$cf_loc_custom_row = new ReflectionMethod( 'Checkflow_Admin', 'custom_field_row' );
$cf_loc_custom_row->setAccessible( true );
ob_start();
$cf_loc_custom_row->invoke( null, 0, array( 'key' => 'delivery_date', 'type' => 'date', 'lang' => 'fa', 'digits' => 'persian', 'week_start' => 'saturday', 'format' => 'text' ) );
$cf_loc_custom_html = (string) ob_get_clean();
cf_test_assert(
	'the custom field row offers the localization selects',
	false !== strpos( $cf_loc_custom_html, '[field_rules][custom][{{cf}}][lang]' )
	&& false !== strpos( $cf_loc_custom_html, '[field_rules][custom][{{cf}}][digits]' )
	&& false !== strpos( $cf_loc_custom_html, '[field_rules][custom][{{cf}}][week_start]' )
	&& false !== strpos( $cf_loc_custom_html, '[field_rules][custom][{{cf}}][format]' )
	&& (bool) preg_match( '/value="fa"[^>]*selected/', $cf_loc_custom_html ),
	$cf_loc_custom_html
);
$cf_loc_parse = new ReflectionMethod( 'Checkflow_Admin', 'parse_form_fields' );
$cf_loc_parse->setAccessible( true );
$cf_loc_parsed = $cf_loc_parse->invoke( null, array( 'form_fields' => array( array( 'name' => 'event_date', 'type' => 'date', 'calendar' => 'gregorian', 'picker' => 'native', 'style' => 'classic', 'lang' => 'ar', 'digits' => 'arabic', 'week_start' => 'saturday', 'format' => 'text' ) ) ) );
cf_test_assert(
	'the admin parser stores resolved localization settings and forces the Checkflow picker',
	'checkflow' === $cf_loc_parsed[0]['picker'] && 'ar' === $cf_loc_parsed[0]['lang']
	&& 'arabic' === $cf_loc_parsed[0]['digits'] && 'saturday' === $cf_loc_parsed[0]['week_start']
	&& 'text' === $cf_loc_parsed[0]['format'],
	wp_json_encode( $cf_loc_parsed )
);
$cf_loc_config = array(
	'custom' => array(
		array( 'key' => 'local_date', 'label' => 'Local date', 'type' => 'date', 'calendar' => 'gregorian', 'picker' => 'native', 'style' => 'classic', 'lang' => 'fa', 'digits' => 'persian', 'week_start' => 'saturday', 'format' => 'text' ),
	),
);
$cf_loc_customs = Checkflow_Fields::custom_fields( $cf_loc_config );
$cf_loc_field = $cf_loc_customs['checkflow_local_date'];
cf_test_assert(
	'custom date fields keep their localization settings and use the Checkflow picker',
	'checkflow' === $cf_loc_field['picker'] && 'fa' === $cf_loc_field['lang']
	&& 'persian' === $cf_loc_field['digits'] && 'saturday' === $cf_loc_field['week_start']
	&& 'text' === $cf_loc_field['format'],
	wp_json_encode( $cf_loc_field )
);
cf_test_eq( 'a saved custom date shows the chosen language, month name and digits', Checkflow_Fields::custom_field_display( $cf_loc_field, '2024-03-20' ), '۲۰ مارس ۲۰۲۴' );
$cf_loc_chinese = array( 'key' => 'chinese_date', 'label' => 'Chinese date', 'type' => 'date', 'calendar' => 'chinese', 'lang' => 'zh', 'digits' => 'chinese', 'week_start' => 'saturday', 'format' => 'text' );
cf_test_eq( 'a Chinese date display shows Chinese month and day names on the page', Checkflow_Fields::custom_field_display( $cf_loc_chinese, '2026-12-23' ), '十五 十一月 二〇二六' );
cf_test_eq( 'the invoice PDF uses numeric Chinese calendar dates because its fonts have no Chinese glyphs', Checkflow_Fields::custom_field_display( $cf_loc_chinese, '2026-12-23', true ), '2026-11-15' );
$cf_loc_block = Checkflow_Fields::block_fields( $cf_loc_config );
$cf_loc_block_field = isset( $cf_loc_block['checkflow/local_date'] ) ? $cf_loc_block['checkflow/local_date'] : array();
cf_test_assert(
	'the block date field carries the localization attributes',
	isset( $cf_loc_block_field['attributes'] ) && 'fa' === $cf_loc_block_field['attributes']['data-lang']
	&& 'persian' === $cf_loc_block_field['attributes']['data-digits']
	&& 'saturday' === $cf_loc_block_field['attributes']['data-week-start']
	&& 'text' === $cf_loc_block_field['attributes']['data-format'],
	wp_json_encode( $cf_loc_block_field )
);
$cf_loc_step = new Checkflow_Step();
$cf_loc_step->key = 'local-form';
$cf_loc_step->type = 'landing';
$cf_loc_step->settings = array(
	'form_fields' => array(
		array( 'name' => 'local_date', 'label' => 'Local date', 'type' => 'date', 'calendar' => 'gregorian', 'lang' => 'fa', 'digits' => 'persian', 'week_start' => 'saturday', 'format' => 'text' ),
	),
);
$cf_loc_form_fields = Checkflow_Forms::fields( $cf_loc_step );
$cf_loc_field_method = new ReflectionMethod( 'Checkflow_Forms', 'field' );
$cf_loc_field_method->setAccessible( true );
ob_start();
$cf_loc_field_method->invoke( null, $cf_loc_form_fields[0], '2024-03-20' );
$cf_loc_form_html = (string) ob_get_clean();
cf_test_assert(
	'the form date field passes localization attributes to the picker and shows the localized date',
	false !== strpos( $cf_loc_form_html, 'data-lang="fa"' ) && false !== strpos( $cf_loc_form_html, 'data-digits="persian"' )
	&& false !== strpos( $cf_loc_form_html, 'data-week-start="saturday"' ) && false !== strpos( $cf_loc_form_html, 'data-format="text"' )
	&& false !== strpos( $cf_loc_form_html, '۲۰ مارس ۲۰۲۴' ),
	$cf_loc_form_html
);
$cf_loc_funnel = new Checkflow_Funnel();
$cf_loc_funnel->id = 0;
$cf_loc_funnel->slug = 'harness-local-' . wp_rand( 10000, 99999 );
$cf_loc_funnel->name = 'Harness localization';
$cf_loc_funnel->status = 'active';
$cf_loc_checkout = new Checkflow_Step();
$cf_loc_checkout->key = 'checkout';
$cf_loc_checkout->type = 'checkout';
$cf_loc_checkout->settings = array( 'field_rules' => $cf_loc_config );
$cf_loc_resolver_props = array( 'resolved' => true, 'funnel' => $cf_loc_funnel, 'step' => $cf_loc_checkout, 'resolving' => false, 'native_checkout' => false, 'native_cart' => false );
$cf_loc_resolver_before = array();
foreach ( $cf_loc_resolver_props as $cf_loc_name => $cf_loc_value ) {
	$cf_loc_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_loc_name );
	$cf_loc_ref->setAccessible( true );
	$cf_loc_resolver_before[ $cf_loc_name ] = $cf_loc_ref->getValue( null );
	$cf_loc_ref->setValue( null, $cf_loc_value );
}
try {
	$cf_loc_filtered = Checkflow_Fields::filter_fields( array( 'billing' => array(), 'shipping' => array(), 'order' => array() ) );
	$cf_loc_filtered_field = isset( $cf_loc_filtered['billing']['checkflow_local_date'] ) ? $cf_loc_filtered['billing']['checkflow_local_date'] : array();
	cf_test_assert(
		'classic checkout passes the localization attributes to the date field',
		isset( $cf_loc_filtered_field['custom_attributes'] )
		&& 'fa' === $cf_loc_filtered_field['custom_attributes']['data-lang']
		&& 'persian' === $cf_loc_filtered_field['custom_attributes']['data-digits']
		&& 'saturday' === $cf_loc_filtered_field['custom_attributes']['data-week-start']
		&& 'text' === $cf_loc_filtered_field['custom_attributes']['data-format'],
		wp_json_encode( $cf_loc_filtered_field )
	);
} finally {
	foreach ( $cf_loc_resolver_before as $cf_loc_name => $cf_loc_value ) {
		$cf_loc_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_loc_name );
		$cf_loc_ref->setAccessible( true );
		$cf_loc_ref->setValue( null, $cf_loc_value );
	}
}

// ---------------------------------------------------------------------------
// 97. WooCommerce thank-you page actions on the Checkflow thank-you step.
// ---------------------------------------------------------------------------
$cf_ty_order = function_exists( 'wc_create_order' ) ? wc_create_order() : null;
if ( $cf_ty_order && ! is_wp_error( $cf_ty_order ) ) {
	$cf_ty_order->set_payment_method( 'bacs' );
	$cf_ty_seen = array();
	$cf_ty_hooks = array(
		'woocommerce_before_thankyou'         => 'before',
		'woocommerce_thankyou_bacs'           => 'method',
		'woocommerce_thankyou'                => 'after',
	);
	$cf_ty_callbacks = array();
	foreach ( $cf_ty_hooks as $cf_ty_hook => $cf_ty_label ) {
		$cf_ty_callbacks[ $cf_ty_hook ] = static function ( $order_id ) use ( $cf_ty_label, &$cf_ty_seen ) {
			$cf_ty_seen[ $cf_ty_label ] = (int) $order_id;
			echo '<p class="cf-ty-' . $cf_ty_label . '">' . $cf_ty_label . '</p>';
		};
		add_action( $cf_ty_hook, $cf_ty_callbacks[ $cf_ty_hook ], 10, 1 );
	}
	$cf_ty_step = new Checkflow_Step();
	$cf_ty_step->key = 'thankyou';
	$cf_ty_step->type = 'thankyou';
	$cf_ty_step->settings = array();
	$cf_ty_funnel = new Checkflow_Funnel();
	$cf_ty_funnel->id = 0;
	$cf_ty_funnel->slug = 'harness-thankyou-' . wp_rand( 10000, 99999 );
	$cf_ty_funnel->name = 'Harness thank-you';
	$cf_ty_funnel->status = 'active';
	try {
		$cf_ty_html = Checkflow_Steps::default_content( $cf_ty_step, $cf_ty_funnel, $cf_ty_step->settings, $cf_ty_order );
	} finally {
		foreach ( $cf_ty_callbacks as $cf_ty_hook => $cf_ty_cb ) {
			remove_action( $cf_ty_hook, $cf_ty_cb, 10 );
		}
	}
	$cf_ty_id = (int) $cf_ty_order->get_id();
	cf_test_assert(
		'the thank-you step runs the WooCommerce thank-you actions with the order ID',
		isset( $cf_ty_seen['before'], $cf_ty_seen['method'], $cf_ty_seen['after'] )
		&& $cf_ty_id === $cf_ty_seen['before'] && $cf_ty_id === $cf_ty_seen['method'] && $cf_ty_id === $cf_ty_seen['after'],
		wp_json_encode( $cf_ty_seen )
	);
	$cf_ty_before_pos = strpos( $cf_ty_html, 'cf-ty-before' );
	$cf_ty_method_pos = strpos( $cf_ty_html, 'cf-ty-method' );
	$cf_ty_after_pos  = strpos( $cf_ty_html, 'cf-ty-after' );
	cf_test_assert(
		'the thank-you actions print their content in WooCommerce template order',
		false !== $cf_ty_before_pos && false !== $cf_ty_method_pos && false !== $cf_ty_after_pos
		&& $cf_ty_before_pos < $cf_ty_method_pos && $cf_ty_method_pos < $cf_ty_after_pos,
		'positions=' . wp_json_encode( array( $cf_ty_before_pos, $cf_ty_method_pos, $cf_ty_after_pos ) )
	);
	cf_test_assert(
		'the before-thankyou action prints before the order details and the thankyou actions after them',
		false !== strpos( $cf_ty_html, 'woocommerce-order-details' )
		&& $cf_ty_before_pos < strpos( $cf_ty_html, 'woocommerce-order-details' )
		&& strpos( $cf_ty_html, 'woocommerce-order-details' ) < $cf_ty_method_pos,
		'html=' . $cf_ty_html
	);
	cf_test_assert(
		'the thank-you step prints the order details once and restores the core thankyou hook',
		1 === substr_count( $cf_ty_html, 'woocommerce-order-details__title' )
		&& false !== has_action( 'woocommerce_thankyou', 'woocommerce_order_details_table' ),
		'count=' . substr_count( $cf_ty_html, 'woocommerce-order-details__title' ) . ' hook=' . var_export( has_action( 'woocommerce_thankyou', 'woocommerce_order_details_table' ), true )
	);
	$cf_ty_order->delete( true );
} else {
	cf_test_assert( 'the thank-you test order is creatable', false );
}

// ---------------------------------------------------------------------------
// 98. Login wall enforcement on the server and receipt visibility.
// ---------------------------------------------------------------------------
$cf_wall_get_before     = $_GET;
$cf_wall_post_before    = $_POST;
$cf_wall_request_before = $_REQUEST;
$cf_wall_cookie_before  = $_COOKIE;
$cf_wall_method_before  = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$cf_wall_user_before    = get_current_user_id();
$cf_wall_session        = function_exists( 'WC' ) && WC() && WC()->session ? WC()->session : null;
$cf_wall_session_keys   = array( 'checkflow_funnel_id', 'checkflow_funnel', 'checkflow_step_id', 'checkflow_step_key', 'checkflow_variant_id' );
$cf_wall_session_before = array();
if ( $cf_wall_session ) {
	foreach ( $cf_wall_session_keys as $cf_wall_session_key ) {
		$cf_wall_session_before[ $cf_wall_session_key ] = $cf_wall_session->get( $cf_wall_session_key, null );
	}
}
$cf_wall_events_table   = Checkflow_Schema::table( 'events' );
$cf_wall_visitors_table = Checkflow_Schema::table( 'visitors' );
$cf_wall_sid            = checkflow_sid();
$cf_wall_visitor_before = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$cf_wall_visitors_table} WHERE session_id = %s", $cf_wall_sid ), ARRAY_A );
$cf_wall_assign_prop    = new ReflectionProperty( 'Checkflow_Variants', 'assignments' );
$cf_wall_assign_prop->setAccessible( true );
$cf_wall_assign_before  = $cf_wall_assign_prop->getValue( null );
$cf_wall_resolved_prop  = new ReflectionProperty( 'Checkflow_Variants', 'resolved' );
$cf_wall_resolved_prop->setAccessible( true );
$cf_wall_resolved_before = $cf_wall_resolved_prop->getValue( null );

$cf_wall_product_id      = 0;
$cf_wall_own_product     = false;
$cf_wall_products        = function_exists( 'wc_get_products' ) ? wc_get_products( array( 'limit' => 1, 'return' => 'ids', 'status' => 'publish' ) ) : array();
if ( $cf_wall_products ) {
	$cf_wall_product_id = (int) reset( $cf_wall_products );
} elseif ( class_exists( 'WC_Product_Simple' ) ) {
	$cf_wall_product = new WC_Product_Simple();
	$cf_wall_product->set_name( 'Harness wall offer' );
	$cf_wall_product->set_status( 'publish' );
	$cf_wall_product->set_regular_price( '5' );
	$cf_wall_product->set_price( '5' );
	$cf_wall_product_id  = (int) $cf_wall_product->save();
	$cf_wall_own_product = $cf_wall_product_id > 0;
}

$cf_wall_slug = 'harness-wall-' . wp_rand( 10000, 99999 );
$cf_wall_id   = Checkflow_Repository::save(
	array(
		'name'     => 'Harness wall',
		'slug'     => $cf_wall_slug,
		'status'   => 'active',
		'priority' => 90,
		'settings' => array(
			'auth' => array( 'mode' => 'required', 'providers' => array( 'password' ), 'require_verified_phone' => 0 ),
		),
	)
);
$cf_wall_landing_settings = array( 'body' => 'Join the list' );
if ( $cf_wall_product_id ) {
	$cf_wall_landing_settings['offers'] = array(
		array( 'id' => 'wall-offer', 'product_id' => $cf_wall_product_id, 'title' => 'Wall offer', 'price' => '' ),
	);
}
Checkflow_Repository::save_steps(
	$cf_wall_id,
	array(
		array( 'key' => 'landing', 'type' => 'landing', 'title' => 'Landing', 'settings' => $cf_wall_landing_settings, 'variants' => array() ),
		array( 'key' => 'checkout', 'type' => 'checkout', 'title' => 'Checkout', 'settings' => array(), 'variants' => array() ),
		array( 'key' => 'thankyou', 'type' => 'thankyou', 'title' => 'Thank you', 'settings' => array(), 'variants' => array() ),
	)
);
Checkflow_Repository::flush_cache();
$cf_wall_funnel       = Checkflow_Repository::get( $cf_wall_id );
$cf_wall_landing      = $cf_wall_funnel ? $cf_wall_funnel->step( 'landing' ) : null;
$cf_wall_checkout_step = $cf_wall_funnel ? $cf_wall_funnel->step( 'checkout' ) : null;
$cf_wall_thankyou_step = $cf_wall_funnel ? $cf_wall_funnel->step( 'thankyou' ) : null;
cf_test_assert( 'the login wall test funnel is saved', $cf_wall_funnel && $cf_wall_landing && $cf_wall_checkout_step && $cf_wall_thankyou_step );

if ( $cf_wall_funnel && $cf_wall_landing && $cf_wall_checkout_step && $cf_wall_thankyou_step ) {
	wp_set_current_user( 0 );
	$cf_reset_resolver();
	set_query_var( 'cf_funnel', $cf_wall_slug );
	set_query_var( 'cf_step', 'checkout' );
	Checkflow_Resolver::resolve();

	cf_test_assert( 'a required wall blocks the checkout step for a guest', Checkflow_Auth::step_blocked( $cf_wall_funnel, $cf_wall_checkout_step ) );
	cf_test_assert( 'the thank-you receipt is never blocked by the wall', ! Checkflow_Auth::step_blocked( $cf_wall_funnel, $cf_wall_thankyou_step ) );
	cf_test_assert(
		'the classic checkout validation hook is registered',
		false !== has_action( 'woocommerce_after_checkout_validation', array( 'Checkflow_Auth', 'validate_classic_checkout' ) )
	);
	cf_test_assert(
		'the Store API checkout validation hook is registered',
		false !== has_action( 'woocommerce_store_api_checkout_update_order_from_request', array( 'Checkflow_Auth', 'validate_store_api_checkout' ) )
	);

	$cf_wall_errors = new WP_Error();
	Checkflow_Auth::validate_classic_checkout( array(), $cf_wall_errors );
	cf_test_assert(
		'classic checkout validation rejects a guest behind the wall',
		'' !== (string) $cf_wall_errors->get_error_message( 'checkflow_auth' )
	);
	wp_set_current_user( 1 );
	$cf_wall_errors_ok = new WP_Error();
	Checkflow_Auth::validate_classic_checkout( array(), $cf_wall_errors_ok );
	cf_test_assert( 'a signed-in buyer passes classic checkout validation', ! $cf_wall_errors_ok->has_errors() );
	wp_set_current_user( 0 );

	$cf_wall_form_html = do_shortcode( '[checkflow_form funnel="' . $cf_wall_slug . '" step="landing"]' );
	cf_test_eq( 'the guest form shortcode is empty behind the wall', $cf_wall_form_html, '' );
	$cf_wall_step_html = do_shortcode( '[checkflow_step funnel="' . $cf_wall_slug . '" step="checkout"]' );
	cf_test_assert(
		'the guest checkout shortcode shows the login screen, not the checkout form',
		false !== strpos( $cf_wall_step_html, 'data-cf-provider' ) && false === strpos( $cf_wall_step_html, 'woocommerce-checkout' ),
		substr( $cf_wall_step_html, 0, 500 )
	);
	$cf_wall_continue_html = do_shortcode( '[checkflow_continue funnel="' . $cf_wall_slug . '" step="checkout"]' );
	cf_test_eq( 'the guest continue shortcode is empty behind the wall', $cf_wall_continue_html, '' );
	$cf_wall_button_html = do_shortcode( '[checkflow_button funnel="' . $cf_wall_slug . '" step="checkout" label="Pay"]' );
	cf_test_eq( 'the guest button shortcode is empty behind the wall', $cf_wall_button_html, '' );
	if ( $cf_wall_product_id ) {
		$cf_wall_offers_guest = do_shortcode( '[checkflow_offers funnel="' . $cf_wall_slug . '" step="landing"]' );
		cf_test_eq( 'the guest offers shortcode is empty behind the wall', $cf_wall_offers_guest, '' );
		wp_set_current_user( 1 );
		$cf_wall_offers_admin = do_shortcode( '[checkflow_offers funnel="' . $cf_wall_slug . '" step="landing"]' );
		cf_test_assert( 'a signed-in buyer sees offers through the shortcode', '' !== trim( $cf_wall_offers_admin ), substr( $cf_wall_offers_admin, 0, 500 ) );
		wp_set_current_user( 0 );
	}

	$cf_wall_order = wc_create_order();
	if ( $cf_wall_order && ! is_wp_error( $cf_wall_order ) ) {
		$cf_wall_order->set_total( 20 );
		$cf_wall_order->save();
		$_GET['cf_order'] = $cf_wall_order->get_id();
		$_GET['key']      = $cf_wall_order->get_order_key();
		$cf_wall_receipt_html = Checkflow_Steps::render( $cf_wall_funnel, $cf_wall_thankyou_step );
		cf_test_assert(
			'a guest sees the order receipt on the thank-you step',
			false !== strpos( $cf_wall_receipt_html, 'checkflow-thankyou' )
				&& false !== strpos( $cf_wall_receipt_html, 'woocommerce-order-details__title' )
				&& false === strpos( $cf_wall_receipt_html, 'data-cf-provider' ),
			substr( $cf_wall_receipt_html, 0, 500 )
		);
		$cf_wall_receipt_shortcode = do_shortcode( '[checkflow_step funnel="' . $cf_wall_slug . '" step="thankyou"]' );
		cf_test_assert(
			'the thank-you shortcode also shows the receipt to a guest',
			false !== strpos( $cf_wall_receipt_shortcode, 'checkflow-thankyou' ) && false === strpos( $cf_wall_receipt_shortcode, 'data-cf-provider' ),
			substr( $cf_wall_receipt_shortcode, 0, 500 )
		);
		$_GET = $cf_wall_get_before;

		$cf_wall_store_order = wc_create_order();
		$cf_wall_store_order->set_total( 30 );
		$cf_wall_store_order->save();
		Checkflow_Commerce::stamp_order( $cf_wall_store_order, array() );
		$cf_wall_store_order->save();
		$cf_wall_store_exception = null;
		try {
			Checkflow_Auth::validate_store_api_checkout( $cf_wall_store_order );
		} catch ( Throwable $cf_wall_error ) {
			$cf_wall_store_exception = $cf_wall_error;
		}
		$cf_wall_store_code   = $cf_wall_store_exception ? ( method_exists( $cf_wall_store_exception, 'getErrorCode' ) ? $cf_wall_store_exception->getErrorCode() : $cf_wall_store_exception->getCode() ) : '';
		$cf_wall_store_status = $cf_wall_store_exception ? (int) $cf_wall_store_exception->getCode() : 0;
		cf_test_assert(
			'Store API checkout rejects a guest order behind the wall',
			$cf_wall_store_exception && 'checkflow_auth' === $cf_wall_store_code && 401 === $cf_wall_store_status,
			wp_json_encode( array( 'code' => $cf_wall_store_code, 'status' => $cf_wall_store_status ) )
		);
		wp_set_current_user( 1 );
		$cf_wall_store_passed = true;
		try {
			Checkflow_Auth::validate_store_api_checkout( $cf_wall_store_order );
		} catch ( Throwable $cf_wall_error ) {
			$cf_wall_store_passed = false;
		}
		cf_test_assert( 'a signed-in buyer passes Store API checkout validation', $cf_wall_store_passed );
		wp_set_current_user( 0 );

		$cf_wall_store_order->delete( true );
		$cf_wall_order->delete( true );
	} else {
		cf_test_assert( 'the login wall test order is creatable', false );
	}
}

$wpdb->delete( $cf_wall_events_table, array( 'funnel_id' => (int) $cf_wall_id ), array( '%d' ) );
Checkflow_Repository::delete( $cf_wall_id );
Checkflow_Repository::flush_cache();
if ( $cf_wall_own_product && $cf_wall_product_id ) {
	wp_delete_post( $cf_wall_product_id, true );
}
$wpdb->delete( $cf_wall_visitors_table, array( 'session_id' => $cf_wall_sid ), array( '%s' ) );
if ( is_array( $cf_wall_visitor_before ) ) {
	$wpdb->insert( $cf_wall_visitors_table, $cf_wall_visitor_before );
}
$cf_wall_assign_prop->setValue( null, $cf_wall_assign_before );
$cf_wall_resolved_prop->setValue( null, $cf_wall_resolved_before );
if ( $cf_wall_session ) {
	foreach ( $cf_wall_session_before as $cf_wall_session_key => $cf_wall_session_value ) {
		$cf_wall_session->set( $cf_wall_session_key, $cf_wall_session_value );
	}
}
$cf_reset_resolver();
set_query_var( 'cf_funnel', '' );
set_query_var( 'cf_step', '' );
$_GET     = $cf_wall_get_before;
$_POST    = $cf_wall_post_before;
$_REQUEST = $cf_wall_request_before;
$_COOKIE  = $cf_wall_cookie_before;
$_SERVER['REQUEST_METHOD'] = $cf_wall_method_before;
wp_set_current_user( $cf_wall_user_before );

// ---------------------------------------------------------------------------
// 99. A/B attribution: views carry the current step's variant and orders are
//     attributed to every tested step, not only checkout.
// ---------------------------------------------------------------------------
$cf_attr_get_before     = $_GET;
$cf_attr_post_before    = $_POST;
$cf_attr_request_before = $_REQUEST;
$cf_attr_cookie_before  = $_COOKIE;
$cf_attr_method_before  = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$cf_attr_user_before    = get_current_user_id();
$cf_attr_session        = function_exists( 'WC' ) && WC() && WC()->session ? WC()->session : null;
$cf_attr_session_keys   = array( 'checkflow_funnel_id', 'checkflow_funnel', 'checkflow_step_id', 'checkflow_step_key', 'checkflow_variant_id' );
$cf_attr_session_before = array();
if ( $cf_attr_session ) {
	foreach ( $cf_attr_session_keys as $cf_attr_session_key ) {
		$cf_attr_session_before[ $cf_attr_session_key ] = $cf_attr_session->get( $cf_attr_session_key, null );
	}
}
$cf_attr_events_table   = Checkflow_Schema::table( 'events' );
$cf_attr_visitors_table = Checkflow_Schema::table( 'visitors' );
$cf_attr_sid            = checkflow_sid();
$cf_attr_visitor_before = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$cf_attr_visitors_table} WHERE session_id = %s", $cf_attr_sid ), ARRAY_A );
$cf_attr_assign_prop    = new ReflectionProperty( 'Checkflow_Variants', 'assignments' );
$cf_attr_assign_prop->setAccessible( true );
$cf_attr_assign_before  = $cf_attr_assign_prop->getValue( null );
$cf_attr_resolved_prop  = new ReflectionProperty( 'Checkflow_Variants', 'resolved' );
$cf_attr_resolved_prop->setAccessible( true );
$cf_attr_resolved_before = $cf_attr_resolved_prop->getValue( null );

$cf_attr_slug = 'harness-ab-' . wp_rand( 10000, 99999 );
$cf_attr_id   = Checkflow_Repository::save(
	array(
		'name'     => 'Harness attribution',
		'slug'     => $cf_attr_slug,
		'status'   => 'active',
		'priority' => 91,
		'settings' => array( 'auth' => array( 'mode' => 'guest' ) ),
	)
);
Checkflow_Repository::save_steps(
	$cf_attr_id,
	array(
		array(
			'key'      => 'landing',
			'type'     => 'landing',
			'title'    => 'Landing',
			'settings' => array( 'body' => 'Landing' ),
			'variants' => array(
				array( 'label' => 'Control', 'weight' => 100, 'settings' => array() ),
				array( 'label' => 'Alt', 'weight' => 0, 'settings' => array() ),
			),
		),
		array(
			'key'      => 'checkout',
			'type'     => 'checkout',
			'title'    => 'Checkout',
			'settings' => array(),
			'variants' => array(
				array( 'label' => 'Control', 'weight' => 100, 'settings' => array() ),
				array( 'label' => 'Alt', 'weight' => 0, 'settings' => array() ),
			),
		),
		array( 'key' => 'thankyou', 'type' => 'thankyou', 'title' => 'Thank you', 'settings' => array( 'body' => 'Thanks' ), 'variants' => array() ),
	)
);
Checkflow_Repository::flush_cache();
$cf_attr_funnel   = Checkflow_Repository::get( $cf_attr_id );
$cf_attr_landing  = $cf_attr_funnel ? $cf_attr_funnel->step( 'landing' ) : null;
$cf_attr_checkout = $cf_attr_funnel ? $cf_attr_funnel->step( 'checkout' ) : null;
$cf_attr_variants = $cf_attr_landing ? $cf_attr_landing->variants() : array();
$cf_attr_checkout_variants = $cf_attr_checkout ? $cf_attr_checkout->variants() : array();
$cf_attr_landing_control = null;
$cf_attr_landing_alt     = null;
foreach ( $cf_attr_variants as $cf_attr_variant ) {
	if ( 'Control' === $cf_attr_variant->label ) {
		$cf_attr_landing_control = $cf_attr_variant;
	} else {
		$cf_attr_landing_alt = $cf_attr_variant;
	}
}
$cf_attr_checkout_control = null;
$cf_attr_checkout_alt     = null;
foreach ( $cf_attr_checkout_variants as $cf_attr_variant ) {
	if ( 'Control' === $cf_attr_variant->label ) {
		$cf_attr_checkout_control = $cf_attr_variant;
	} else {
		$cf_attr_checkout_alt = $cf_attr_variant;
	}
}
cf_test_assert(
	'the attribution test funnel and variants are saved',
	$cf_attr_funnel && $cf_attr_landing && $cf_attr_checkout && $cf_attr_landing_control && $cf_attr_landing_alt && $cf_attr_checkout_control && $cf_attr_checkout_alt
);

if ( $cf_attr_funnel && $cf_attr_landing && $cf_attr_checkout && $cf_attr_landing_control && $cf_attr_landing_alt && $cf_attr_checkout_control && $cf_attr_checkout_alt ) {
	wp_set_current_user( 0 );
	$cf_attr_assign_prop->setValue( null, array() );
	$cf_attr_resolved_prop->setValue( null, array() );
	if ( $cf_attr_session ) {
		// Simulate the previous step's variant still sitting in the session.
		$cf_attr_session->set( 'checkflow_variant_id', (int) $cf_attr_checkout_alt->id );
		$cf_attr_session->set( 'checkflow_funnel_id', (int) $cf_attr_id );
		$cf_attr_session->set( 'checkflow_funnel', $cf_attr_slug );
		$cf_attr_session->set( 'checkflow_step_id', (int) $cf_attr_landing->id );
		$cf_attr_session->set( 'checkflow_step_key', 'landing' );
	}
	$cf_reset_resolver();
	set_query_var( 'cf_funnel', $cf_attr_slug );
	set_query_var( 'cf_step', 'landing' );
	Checkflow_Resolver::resolve();
	Checkflow_Steps::track_view();
	$cf_attr_view = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT step_id, variant_id, event FROM {$cf_attr_events_table} WHERE funnel_id = %d AND step_id = %d AND event = 'view' ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $cf_attr_id,
			(int) $cf_attr_landing->id
		)
	);
	cf_test_assert(
		'a landing view carries the landing variant, not the stale session variant',
		$cf_attr_view && (int) $cf_attr_view->variant_id === (int) $cf_attr_landing_control->id
			&& (int) $cf_attr_view->variant_id !== (int) $cf_attr_checkout_alt->id,
		wp_json_encode( $cf_attr_view )
	);

	if ( $cf_attr_session ) {
		$cf_attr_session->set( 'checkflow_variant_id', (int) $cf_attr_checkout_alt->id );
	}
	Checkflow_Events::record(
		'view',
		array(
			'funnel_id'  => (int) $cf_attr_id,
			'step_id'    => (int) $cf_attr_landing->id,
			'variant_id' => 0,
			'session_id' => 'cf-attr-zero-' . $cf_attr_sid,
		)
	);
	$cf_attr_zero = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT variant_id FROM {$cf_attr_events_table} WHERE funnel_id = %d AND step_id = %d AND session_id = %s ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $cf_attr_id,
			(int) $cf_attr_landing->id,
			'cf-attr-zero-' . $cf_attr_sid
		)
	);
	cf_test_assert( 'an explicit zero variant id is not replaced by the session variant', $cf_attr_zero && 0 === (int) $cf_attr_zero->variant_id, wp_json_encode( $cf_attr_zero ) );

	$cf_reset_resolver();
	set_query_var( 'cf_step', 'checkout' );
	Checkflow_Resolver::resolve();
	$cf_attr_order = wc_create_order();
	if ( $cf_attr_order && ! is_wp_error( $cf_attr_order ) ) {
		$cf_attr_order->set_total( 42 );
		$cf_attr_order->save();
		Checkflow_Commerce::stamp_order( $cf_attr_order, array() );
		$cf_attr_order->save();
		Checkflow_Commerce::record_order( $cf_attr_order->get_id() );

		$cf_attr_checkout_event = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT step_id, variant_id, value FROM {$cf_attr_events_table} WHERE funnel_id = %d AND order_id = %d AND event = 'order_created' LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $cf_attr_id,
				(int) $cf_attr_order->get_id()
			)
		);
		cf_test_assert(
			'the order carries the checkout step and its variant',
			$cf_attr_checkout_event && (int) $cf_attr_checkout_event->step_id === (int) $cf_attr_checkout->id
				&& (int) $cf_attr_checkout_event->variant_id === (int) $cf_attr_checkout_control->id,
			wp_json_encode( $cf_attr_checkout_event )
		);
		$cf_attr_landing_event = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT step_id, variant_id, value FROM {$cf_attr_events_table} WHERE funnel_id = %d AND order_id = %d AND event = 'variant_order' AND step_id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $cf_attr_id,
				(int) $cf_attr_order->get_id(),
				(int) $cf_attr_landing->id
			)
		);
		cf_test_assert(
			'the order is attributed to the landing variant as a variant_order row',
			$cf_attr_landing_event && (int) $cf_attr_landing_event->variant_id === (int) $cf_attr_landing_control->id
				&& abs( (float) $cf_attr_landing_event->value - 42.0 ) < 0.001,
			wp_json_encode( $cf_attr_landing_event )
		);

		$cf_attr_landing_db = Checkflow_Repository::get_step( $cf_attr_landing->id );
		$cf_attr_report     = Checkflow_Stats::variants( $cf_attr_landing_db, 30 );
		$cf_attr_by_label   = array();
		foreach ( $cf_attr_report as $cf_attr_row ) {
			$cf_attr_by_label[ $cf_attr_row['variant']->label ] = $cf_attr_row;
		}
		cf_test_assert(
			'the landing variant report counts its view, order and buyer',
			isset( $cf_attr_by_label['Control'] )
				&& 1 === (int) $cf_attr_by_label['Control']['views']
				&& 1 === (int) $cf_attr_by_label['Control']['orders']
				&& 1 === (int) $cf_attr_by_label['Control']['buyers']
				&& isset( $cf_attr_by_label['Alt'] ) && 0 === (int) $cf_attr_by_label['Alt']['orders'],
			wp_json_encode( $cf_attr_report )
		);
		$cf_attr_step_report = Checkflow_Stats::steps( $cf_attr_id, 30 );
		cf_test_assert(
			'step reports credit both the landing and checkout steps with one order',
			isset( $cf_attr_step_report[ $cf_attr_landing->id ], $cf_attr_step_report[ $cf_attr_checkout->id ] )
				&& 1 === (int) $cf_attr_step_report[ $cf_attr_landing->id ]['orders']
				&& 1 === (int) $cf_attr_step_report[ $cf_attr_checkout->id ]['orders']
				&& abs( (float) $cf_attr_step_report[ $cf_attr_landing->id ]['revenue'] - 42.0 ) < 0.001,
			wp_json_encode( $cf_attr_step_report )
		);
		Checkflow_Events::update_order_revenue( $cf_attr_order->get_id(), 30 );
		$cf_attr_updated = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT value FROM {$cf_attr_events_table} WHERE funnel_id = %d AND order_id = %d AND event = 'variant_order' AND step_id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $cf_attr_id,
				(int) $cf_attr_order->get_id(),
				(int) $cf_attr_landing->id
			)
		);
		cf_test_assert( 'a revenue update also updates the per-step variant_order rows', null !== $cf_attr_updated && abs( (float) $cf_attr_updated - 30.0 ) < 0.001, var_export( $cf_attr_updated, true ) );
		$cf_attr_order->delete( true );
	} else {
		cf_test_assert( 'the attribution test order is creatable', false );
	}
}

$wpdb->delete( $cf_attr_events_table, array( 'funnel_id' => (int) $cf_attr_id ), array( '%d' ) );
Checkflow_Repository::delete( $cf_attr_id );
Checkflow_Repository::flush_cache();
$wpdb->delete( $cf_attr_visitors_table, array( 'session_id' => $cf_attr_sid ), array( '%s' ) );
if ( is_array( $cf_attr_visitor_before ) ) {
	$wpdb->insert( $cf_attr_visitors_table, $cf_attr_visitor_before );
}
$cf_attr_assign_prop->setValue( null, $cf_attr_assign_before );
$cf_attr_resolved_prop->setValue( null, $cf_attr_resolved_before );
if ( $cf_attr_session ) {
	foreach ( $cf_attr_session_before as $cf_attr_session_key => $cf_attr_session_value ) {
		$cf_attr_session->set( $cf_attr_session_key, $cf_attr_session_value );
	}
}
$cf_reset_resolver();
set_query_var( 'cf_funnel', '' );
set_query_var( 'cf_step', '' );
$_GET     = $cf_attr_get_before;
$_POST    = $cf_attr_post_before;
$_REQUEST = $cf_attr_request_before;
$_COOKIE  = $cf_attr_cookie_before;
$_SERVER['REQUEST_METHOD'] = $cf_attr_method_before;
wp_set_current_user( $cf_attr_user_before );

// ---------------------------------------------------------------------------
// 100. Auto-stop and the Statistics screen read landing-step variant_order
//      conversions, and totals still count each order once.
// ---------------------------------------------------------------------------
$cf_auto_get_before     = $_GET;
$cf_auto_post_before    = $_POST;
$cf_auto_request_before = $_REQUEST;
$cf_auto_cookie_before  = $_COOKIE;
$cf_auto_method_before  = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$cf_auto_user_before    = get_current_user_id();
$cf_auto_events_table   = Checkflow_Schema::table( 'events' );
$cf_auto_visitors_table = Checkflow_Schema::table( 'visitors' );
$cf_auto_sid            = checkflow_sid();
$cf_auto_visitor_before = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$cf_auto_visitors_table} WHERE session_id = %s", $cf_auto_sid ), ARRAY_A );
$cf_auto_assign_prop    = new ReflectionProperty( 'Checkflow_Variants', 'assignments' );
$cf_auto_assign_prop->setAccessible( true );
$cf_auto_assign_before  = $cf_auto_assign_prop->getValue( null );
$cf_auto_resolved_prop  = new ReflectionProperty( 'Checkflow_Variants', 'resolved' );
$cf_auto_resolved_prop->setAccessible( true );
$cf_auto_resolved_before = $cf_auto_resolved_prop->getValue( null );

$cf_auto_slug = 'harness-autostop-' . wp_rand( 10000, 99999 );
$cf_auto_id   = Checkflow_Repository::save(
	array(
		'name'     => 'Harness auto-stop A/B',
		'slug'     => $cf_auto_slug,
		'status'   => 'active',
		'priority' => 92,
		'settings' => array( 'auth' => array( 'mode' => 'guest' ) ),
	)
);
Checkflow_Repository::save_steps(
	$cf_auto_id,
	array(
		array(
			'key'      => 'landing',
			'type'     => 'landing',
			'title'    => 'Harness landing',
			'settings' => array( 'body' => 'Landing', 'variant_autostop' => 1 ),
			'variants' => array(
				array( 'label' => 'Control', 'weight' => 50, 'settings' => array() ),
				array( 'label' => 'Alt', 'weight' => 50, 'settings' => array() ),
			),
		),
		array( 'key' => 'checkout', 'type' => 'checkout', 'title' => 'Harness checkout', 'settings' => array(), 'variants' => array() ),
	)
);
Checkflow_Repository::flush_cache();
$cf_auto_funnel   = Checkflow_Repository::get( $cf_auto_id );
$cf_auto_landing  = $cf_auto_funnel ? $cf_auto_funnel->step( 'landing' ) : null;
$cf_auto_checkout = $cf_auto_funnel ? $cf_auto_funnel->step( 'checkout' ) : null;
$cf_auto_control  = null;
$cf_auto_alt      = null;
if ( $cf_auto_landing ) {
	foreach ( $cf_auto_landing->variants() as $cf_auto_variant ) {
		if ( 'Control' === $cf_auto_variant->label ) {
			$cf_auto_control = $cf_auto_variant;
		} else {
			$cf_auto_alt = $cf_auto_variant;
		}
	}
}
cf_test_assert( 'the auto-stop landing test funnel is saved', $cf_auto_funnel && $cf_auto_landing && $cf_auto_checkout && $cf_auto_control && $cf_auto_alt );

if ( $cf_auto_funnel && $cf_auto_landing && $cf_auto_checkout && $cf_auto_control && $cf_auto_alt ) {
	$cf_auto_args_control = array( 'funnel_id' => $cf_auto_id, 'step_id' => $cf_auto_landing->id, 'variant_id' => $cf_auto_control->id );
	$cf_auto_args_alt     = array( 'funnel_id' => $cf_auto_id, 'step_id' => $cf_auto_landing->id, 'variant_id' => $cf_auto_alt->id );
	for ( $i = 0; $i < 200; $i++ ) {
		Checkflow_Events::record( 'view', $cf_auto_args_control + array( 'session_id' => 'cf-auto-a-' . $i ) );
		Checkflow_Events::record( 'view', $cf_auto_args_alt + array( 'session_id' => 'cf-auto-b-' . $i ) );
	}
	for ( $i = 0; $i < 10; $i++ ) {
		Checkflow_Events::record( 'variant_order', $cf_auto_args_control + array( 'session_id' => 'cf-auto-a-' . $i, 'value' => 10 ) );
	}
	for ( $i = 0; $i < 40; $i++ ) {
		Checkflow_Events::record( 'variant_order', $cf_auto_args_alt + array( 'session_id' => 'cf-auto-b-' . $i, 'value' => 10 ) );
	}
	$cf_auto_checkout_args = array( 'funnel_id' => $cf_auto_id, 'step_id' => $cf_auto_checkout->id, 'variant_id' => 0 );
	for ( $i = 0; $i < 10; $i++ ) {
		Checkflow_Events::record( 'order_created', $cf_auto_checkout_args + array( 'session_id' => 'cf-auto-a-' . $i, 'value' => 10 ) );
	}
	for ( $i = 0; $i < 40; $i++ ) {
		Checkflow_Events::record( 'order_created', $cf_auto_checkout_args + array( 'session_id' => 'cf-auto-b-' . $i, 'value' => 10 ) );
	}
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . $cf_auto_events_table . ' SET created_at = %s WHERE funnel_id = %d', gmdate( 'Y-m-d H:i:s', time() - ( 8 * DAY_IN_SECONDS ) ), (int) $cf_auto_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	Checkflow_Stats::flush();

	$cf_auto_landing_db = Checkflow_Repository::get_step( $cf_auto_landing->id );
	$cf_auto_variant_report = Checkflow_Stats::variants( $cf_auto_landing_db, 30 );
	$cf_auto_by_label = array();
	foreach ( $cf_auto_variant_report as $cf_auto_row ) {
		$cf_auto_by_label[ $cf_auto_row['variant']->label ] = $cf_auto_row;
	}
	cf_test_assert(
		'the landing variant report counts variant_order conversions',
		isset( $cf_auto_by_label['Control'], $cf_auto_by_label['Alt'] )
			&& 200 === (int) $cf_auto_by_label['Control']['views'] && 10 === (int) $cf_auto_by_label['Control']['orders']
			&& 200 === (int) $cf_auto_by_label['Alt']['views'] && 40 === (int) $cf_auto_by_label['Alt']['orders']
			&& ! empty( $cf_auto_by_label['Alt']['leader'] ) && empty( $cf_auto_by_label['Control']['leader'] ),
		wp_json_encode( $cf_auto_variant_report )
	);
	$cf_auto_step_report = Checkflow_Stats::steps( $cf_auto_id, 30 );
	cf_test_assert(
		'the step report credits landing conversions once and keeps checkout orders',
		isset( $cf_auto_step_report[ $cf_auto_landing->id ], $cf_auto_step_report[ $cf_auto_checkout->id ] )
			&& 50 === (int) $cf_auto_step_report[ $cf_auto_landing->id ]['orders']
			&& abs( (float) $cf_auto_step_report[ $cf_auto_landing->id ]['revenue'] - 500.0 ) < 0.001
			&& 50 === (int) $cf_auto_step_report[ $cf_auto_checkout->id ]['orders'],
		wp_json_encode( $cf_auto_step_report )
	);
	$cf_auto_totals = Checkflow_Stats::totals( $cf_auto_id, 30 );
	cf_test_assert(
		'totals still count each order once and do not add variant_order rows',
		50 === (int) $cf_auto_totals['orders'] && abs( (float) $cf_auto_totals['revenue'] - 500.0 ) < 0.001,
		wp_json_encode( $cf_auto_totals )
	);

	$cf_auto_notify_filter = '__return_false';
	add_filter( 'checkflow_autostop_notify', $cf_auto_notify_filter );
	$cf_auto_winner = Checkflow_Stats::auto_stop( $cf_auto_landing_db, 30 );
	cf_test_assert( 'auto-stop declares the landing variant with variant_order conversions', $cf_auto_winner && (int) $cf_auto_winner->id === (int) $cf_auto_alt->id, wp_json_encode( $cf_auto_winner ) );
	Checkflow_Repository::flush_cache();

	wp_set_current_user( 1 );
	$_GET = array( 'page' => 'checkflow-stats', 'funnel_id' => (string) $cf_auto_id, 'days' => '30', 'cf_refresh' => '1' );
	ob_start();
	Checkflow_Admin::screen_stats();
	$cf_auto_stats_html = ob_get_clean();
	$cf_auto_card_start = strpos( $cf_auto_stats_html, 'Harness landing' );
	$cf_auto_card_end   = strpos( $cf_auto_stats_html, 'Harness checkout', $cf_auto_card_start );
	$cf_auto_card       = ( false !== $cf_auto_card_start && false !== $cf_auto_card_end && $cf_auto_card_end > $cf_auto_card_start )
		? substr( $cf_auto_stats_html, $cf_auto_card_start, $cf_auto_card_end - $cf_auto_card_start )
		: '';
	cf_test_assert(
		'the Statistics screen shows the landing conversions and auto-stop winner',
		'' !== $cf_auto_card
			&& false !== strpos( $cf_auto_card, 'Auto-stop: serving Alt' )
			&& false !== strpos( $cf_auto_card, number_format_i18n( 50 ) )
			&& false !== strpos( $cf_auto_card, number_format_i18n( 20, 2 ) . '%' ),
		substr( $cf_auto_stats_html, 0, 800 )
	);
	remove_filter( 'checkflow_autostop_notify', $cf_auto_notify_filter );
	wp_set_current_user( $cf_auto_user_before );
}

$wpdb->delete( $cf_auto_events_table, array( 'funnel_id' => (int) $cf_auto_id ), array( '%d' ) );
Checkflow_Repository::delete( $cf_auto_id );
Checkflow_Repository::flush_cache();
$wpdb->delete( $cf_auto_visitors_table, array( 'session_id' => $cf_auto_sid ), array( '%s' ) );
if ( is_array( $cf_auto_visitor_before ) ) {
	$wpdb->insert( $cf_auto_visitors_table, $cf_auto_visitor_before );
}
$cf_auto_assign_prop->setValue( null, $cf_auto_assign_before );
$cf_auto_resolved_prop->setValue( null, $cf_auto_resolved_before );
$_GET     = $cf_auto_get_before;
$_POST    = $cf_auto_post_before;
$_REQUEST = $cf_auto_request_before;
$_COOKIE  = $cf_auto_cookie_before;
$_SERVER['REQUEST_METHOD'] = $cf_auto_method_before;
wp_set_current_user( $cf_auto_user_before );

// ---------------------------------------------------------------------------
// 101. Multi-currency revenue is converted or grouped, and steps report
//      conversion and drop-off.
// ---------------------------------------------------------------------------
$cf_mc_get_before     = $_GET;
$cf_mc_post_before    = $_POST;
$cf_mc_request_before = $_REQUEST;
$cf_mc_cookie_before  = $_COOKIE;
$cf_mc_user_before    = get_current_user_id();
$cf_mc_base           = checkflow_base_currency();
$cf_mc_other          = 'EUR' === $cf_mc_base ? 'GBP' : 'EUR';
$cf_mc_slug           = 'harness-currency-' . wp_rand( 10000, 99999 );
$cf_mc_id             = Checkflow_Repository::save(
	array(
		'name'     => 'Harness currency funnel',
		'slug'     => $cf_mc_slug,
		'status'   => 'active',
		'priority' => 93,
		'settings' => array( 'auth' => array( 'mode' => 'guest' ) ),
	)
);
Checkflow_Repository::save_steps(
	$cf_mc_id,
	array(
		array( 'key' => 'landing', 'type' => 'landing', 'title' => 'Currency landing', 'settings' => array( 'body' => 'Landing' ), 'variants' => array() ),
		array( 'key' => 'checkout', 'type' => 'checkout', 'title' => 'Currency checkout', 'settings' => array(), 'variants' => array() ),
	)
);
Checkflow_Repository::flush_cache();
$cf_mc_funnel   = Checkflow_Repository::get( $cf_mc_id );
$cf_mc_landing  = $cf_mc_funnel ? $cf_mc_funnel->step( 'landing' ) : null;
$cf_mc_checkout = $cf_mc_funnel ? $cf_mc_funnel->step( 'checkout' ) : null;
cf_test_assert( 'the multi-currency test funnel is saved', $cf_mc_funnel && $cf_mc_landing && $cf_mc_checkout );

if ( $cf_mc_funnel && $cf_mc_landing && $cf_mc_checkout ) {
	for ( $cf_mc_i = 1; $cf_mc_i <= 4; $cf_mc_i++ ) {
		Checkflow_Events::record( 'view', array( 'funnel_id' => $cf_mc_id, 'step_id' => $cf_mc_landing->id, 'session_id' => 'cf-mc-' . $cf_mc_i, 'source' => 'newsletter / email' ) );
	}
	for ( $cf_mc_i = 1; $cf_mc_i <= 2; $cf_mc_i++ ) {
		Checkflow_Events::record( 'view', array( 'funnel_id' => $cf_mc_id, 'step_id' => $cf_mc_checkout->id, 'session_id' => 'cf-mc-' . $cf_mc_i, 'source' => 'newsletter / email' ) );
	}
	Checkflow_Events::record( 'variant_order', array( 'funnel_id' => $cf_mc_id, 'step_id' => $cf_mc_landing->id, 'session_id' => 'cf-mc-1', 'value' => 100, 'currency' => $cf_mc_base, 'source' => 'newsletter / email' ) );
	Checkflow_Events::record( 'variant_order', array( 'funnel_id' => $cf_mc_id, 'step_id' => $cf_mc_landing->id, 'session_id' => 'cf-mc-2', 'value' => 200, 'currency' => $cf_mc_other, 'source' => 'newsletter / email' ) );
	Checkflow_Events::record( 'order_created', array( 'funnel_id' => $cf_mc_id, 'step_id' => $cf_mc_checkout->id, 'session_id' => 'cf-mc-1', 'value' => 100, 'currency' => $cf_mc_base, 'source' => 'newsletter / email' ) );
	Checkflow_Events::record( 'order_created', array( 'funnel_id' => $cf_mc_id, 'step_id' => $cf_mc_checkout->id, 'session_id' => 'cf-mc-2', 'value' => 200, 'currency' => $cf_mc_other, 'source' => 'newsletter / email' ) );
	$cf_mc_currency_stored = $wpdb->get_var( $wpdb->prepare( "SELECT currency FROM {$events_table} WHERE funnel_id = %d AND event = 'order_created' AND session_id = %s LIMIT 1", $cf_mc_id, 'cf-mc-2' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_eq( 'an order event stores its order currency', $cf_mc_currency_stored, $cf_mc_other );

	$cf_mc_totals = Checkflow_Stats::totals( $cf_mc_id, 30 );
	cf_test_assert( 'without a rate, unconverted currency is left out of the base total', abs( (float) $cf_mc_totals['revenue'] - 100.0 ) < 0.001, wp_json_encode( $cf_mc_totals ) );
	cf_test_assert( 'without a rate, revenue is grouped by currency', isset( $cf_mc_totals['revenue_by_currency'][ $cf_mc_base ], $cf_mc_totals['revenue_by_currency'][ $cf_mc_other ] ) && abs( (float) $cf_mc_totals['revenue_by_currency'][ $cf_mc_other ] - 200.0 ) < 0.001, wp_json_encode( $cf_mc_totals ) );
	cf_test_assert( 'the unconverted currency is reported separately', isset( $cf_mc_totals['revenue_unconverted'][ $cf_mc_other ] ) && abs( (float) $cf_mc_totals['revenue_unconverted'][ $cf_mc_other ] - 200.0 ) < 0.001 && ! isset( $cf_mc_totals['revenue_unconverted'][ $cf_mc_base ] ), wp_json_encode( $cf_mc_totals ) );
	cf_test_eq( 'multi-currency orders and buyers are counted once', (int) $cf_mc_totals['orders'] . '/' . (int) $cf_mc_totals['buyers'] . '/' . (int) $cf_mc_totals['visitors'], '2/2/4' );
	cf_test_assert( 'funnel conversion uses buying sessions over visitors', abs( (float) $cf_mc_totals['conversion'] - 50.0 ) < 0.001, (string) $cf_mc_totals['conversion'] );

	$cf_mc_rate_filter = function ( $converted, $amount, $from, $to, $context ) use ( $cf_mc_base, $cf_mc_other ) {
		if ( null === $converted && $from === $cf_mc_other && $to === $cf_mc_base && 'report' === $context ) {
			return (float) $amount * 2;
		}
		return $converted;
	};
	add_filter( 'checkflow_convert_currency', $cf_mc_rate_filter, 10, 5 );
	$cf_mc_converted = Checkflow_Stats::totals( $cf_mc_id, 30 );
	remove_filter( 'checkflow_convert_currency', $cf_mc_rate_filter, 10 );
	cf_test_assert( 'with a rate, every order total is converted to the base currency', abs( (float) $cf_mc_converted['revenue'] - 500.0 ) < 0.001, wp_json_encode( $cf_mc_converted ) );
	cf_test_assert( 'a converted report has no unconverted remainder', empty( $cf_mc_converted['revenue_unconverted'] ), wp_json_encode( $cf_mc_converted ) );
	cf_test_assert( 'average order value uses converted orders', abs( (float) $cf_mc_converted['aov'] - 250.0 ) < 0.001, (string) $cf_mc_converted['aov'] );

	$cf_mc_settings_before = get_option( 'checkflow_settings', array() );
	Checkflow_Settings::update( array( 'exchange_rates' => $cf_mc_other . ' = 2' ) );
	$cf_mc_manual = Checkflow_Stats::totals( $cf_mc_id, 30 );
	cf_test_assert( 'a manual exchange rate converts report revenue into the base currency', abs( (float) $cf_mc_manual['revenue'] - 500.0 ) < 0.001 && empty( $cf_mc_manual['revenue_unconverted'] ), wp_json_encode( $cf_mc_manual ) );
	update_option( 'checkflow_settings', is_array( $cf_mc_settings_before ) ? $cf_mc_settings_before : array() );
	checkflow_settings( true );

	add_filter( 'checkflow_convert_currency', $cf_mc_rate_filter, 10, 5 );
	$cf_mc_steps = Checkflow_Stats::steps( $cf_mc_id, 30 );
	$cf_mc_sources = Checkflow_Stats::sources( $cf_mc_id, 30 );
	remove_filter( 'checkflow_convert_currency', $cf_mc_rate_filter, 10 );
	$cf_mc_landing_row  = isset( $cf_mc_steps[ $cf_mc_landing->id ] ) ? $cf_mc_steps[ $cf_mc_landing->id ] : array();
	$cf_mc_checkout_row = isset( $cf_mc_steps[ $cf_mc_checkout->id ] ) ? $cf_mc_steps[ $cf_mc_checkout->id ] : array();
	cf_test_assert( 'the landing step reports its conversion rate', isset( $cf_mc_landing_row['conversion'] ) && abs( (float) $cf_mc_landing_row['conversion'] - 50.0 ) < 0.001, wp_json_encode( $cf_mc_landing_row ) );
	cf_test_assert( 'the checkout step reports its conversion rate', isset( $cf_mc_checkout_row['conversion'] ) && abs( (float) $cf_mc_checkout_row['conversion'] - 100.0 ) < 0.001, wp_json_encode( $cf_mc_checkout_row ) );
	cf_test_assert( 'drop-off counts sessions that did not reach the next step on the route', isset( $cf_mc_landing_row['dropoff'], $cf_mc_landing_row['dropoff_rate'] ) && 2 === (int) $cf_mc_landing_row['dropoff'] && abs( (float) $cf_mc_landing_row['dropoff_rate'] - 50.0 ) < 0.001, wp_json_encode( $cf_mc_landing_row ) );
	cf_test_assert( 'the last step of the route has no drop-off', 0 === (int) $cf_mc_checkout_row['dropoff'] && abs( (float) $cf_mc_checkout_row['dropoff_rate'] ) < 0.001, wp_json_encode( $cf_mc_checkout_row ) );
	cf_test_assert( 'step revenue is converted and grouped by currency', isset( $cf_mc_checkout_row['revenue'], $cf_mc_checkout_row['revenue_by_currency'][ $cf_mc_other ] ) && abs( (float) $cf_mc_checkout_row['revenue'] - 500.0 ) < 0.001, wp_json_encode( $cf_mc_checkout_row ) );
	$cf_mc_source_row = $cf_mc_sources ? $cf_mc_sources[0] : array();
	cf_test_assert( 'source revenue is converted to the base currency', isset( $cf_mc_source_row['revenue'] ) && abs( (float) $cf_mc_source_row['revenue'] - 500.0 ) < 0.001, wp_json_encode( $cf_mc_sources ) );
	cf_test_assert( 'source revenue keeps the grouped currency amounts', isset( $cf_mc_source_row['revenue_by_currency'][ $cf_mc_base ], $cf_mc_source_row['revenue_by_currency'][ $cf_mc_other ] ), wp_json_encode( $cf_mc_source_row ) );

	// A real order stamps the same currency on its analytics rows.
	$cf_mc_order = wc_create_order();
	if ( $cf_mc_order && ! is_wp_error( $cf_mc_order ) ) {
		$cf_mc_order->set_currency( $cf_mc_other );
		$cf_mc_order->set_total( 60 );
		$cf_mc_order->update_meta_data( '_checkflow_funnel_id', $cf_mc_id );
		$cf_mc_order->update_meta_data( '_checkflow_step_id', $cf_mc_checkout->id );
		$cf_mc_order->update_meta_data( '_checkflow_session', 'cf-mc-order' );
		$cf_mc_order->save();
		Checkflow_Commerce::record_order( $cf_mc_order->get_id() );
		$cf_mc_order_currency = $wpdb->get_var( $wpdb->prepare( "SELECT currency FROM {$events_table} WHERE funnel_id = %d AND order_id = %d AND event = 'order_created' LIMIT 1", $cf_mc_id, $cf_mc_order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		cf_test_eq( 'a placed order stamps its currency on the analytics event', $cf_mc_order_currency, $cf_mc_other );
		Checkflow_Events::update_order_revenue( $cf_mc_order->get_id(), 55, $cf_mc_other );
		$cf_mc_order_updated = $wpdb->get_row( $wpdb->prepare( "SELECT value, currency FROM {$events_table} WHERE funnel_id = %d AND order_id = %d AND event = 'order_created' LIMIT 1", $cf_mc_id, $cf_mc_order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		cf_test_assert( 'a revenue update keeps the order currency', $cf_mc_order_updated && abs( (float) $cf_mc_order_updated->value - 55.0 ) < 0.001 && $cf_mc_order_updated->currency === $cf_mc_other, wp_json_encode( $cf_mc_order_updated ) );
		$wpdb->delete( $events_table, array( 'order_id' => (int) $cf_mc_order->get_id() ), array( '%d' ) );
		$cf_mc_order->delete( true );
	}

	wp_set_current_user( 1 );
	$_GET = array( 'page' => 'checkflow-stats', 'funnel_id' => (string) $cf_mc_id, 'days' => '30', 'cf_refresh' => '1' );
	ob_start();
	Checkflow_Admin::screen_stats();
	$cf_mc_html = ob_get_clean();
	cf_test_assert( 'the Statistics screen shows step conversion, drop-off and grouped unconverted revenue', false !== strpos( $cf_mc_html, 'Not converted:' ) && false !== strpos( $cf_mc_html, 'drop-off' ) && false !== strpos( $cf_mc_html, 'conversion' ), substr( $cf_mc_html, 0, 800 ) );
	wp_set_current_user( $cf_mc_user_before );
}

$wpdb->delete( $events_table, array( 'funnel_id' => (int) $cf_mc_id ), array( '%d' ) );
Checkflow_Repository::delete( $cf_mc_id );
Checkflow_Repository::flush_cache();
$_GET     = $cf_mc_get_before;
$_POST    = $cf_mc_post_before;
$_REQUEST = $cf_mc_request_before;
$_COOKIE  = $cf_mc_cookie_before;
wp_set_current_user( $cf_mc_user_before );

// ---------------------------------------------------------------------------
// 102. Report conversion handles manual and WooCommerce Multilingual rates in
//      both directions, and old order events get their currency backfilled.
// ---------------------------------------------------------------------------
$cf_conv_get_before      = $_GET;
$cf_conv_post_before     = $_POST;
$cf_conv_request_before  = $_REQUEST;
$cf_conv_user_before     = get_current_user_id();
$cf_conv_base            = checkflow_base_currency();
$cf_conv_other           = 'EUR' === $cf_conv_base ? 'GBP' : 'EUR';
$cf_conv_third           = 'JPY' === $cf_conv_base ? 'CAD' : 'JPY';
$cf_conv_settings_before = get_option( 'checkflow_settings', array() );
$cf_conv_guard_before    = get_option( 'checkflow_events_currency_backfilled', null );

$cf_conv_parsed = checkflow_parse_exchange_rates( $cf_conv_other . " = 1.25\nbad line\n" . $cf_conv_third . ': 1.60' );
cf_test_assert( 'manual exchange rates parse one code and rate per line', isset( $cf_conv_parsed['rates'][ $cf_conv_other ], $cf_conv_parsed['rates'][ $cf_conv_third ] ) && abs( $cf_conv_parsed['rates'][ $cf_conv_other ] - 1.25 ) < 0.001 && abs( $cf_conv_parsed['rates'][ $cf_conv_third ] - 1.60 ) < 0.001, wp_json_encode( $cf_conv_parsed ) );
cf_test_eq( 'a malformed exchange rate line is reported', count( $cf_conv_parsed['errors'] ), 1 );
cf_test_eq( 'exchange rate lines are normalized for saving', $cf_conv_parsed['normalized'], $cf_conv_other . " = 1.25\n" . $cf_conv_third . ' = 1.6' );

wp_set_current_user( 1 );
ob_start();
Checkflow_Admin::screen_settings();
$cf_conv_settings_html = ob_get_clean();
cf_test_assert( 'the Settings screen has a manual exchange rate field', false !== strpos( $cf_conv_settings_html, 'name="settings[exchange_rates]"' ) && false !== strpos( $cf_conv_settings_html, 'checkflow-set-currency' ), 'exchange rates field' );

$cf_conv_save = $cf_save_settings_post( array( 'exchange_rates' => $cf_conv_other . ' = 1.25' ) );
cf_test_assert( 'saving settings stores the normalized manual rate', false !== strpos( $cf_conv_save, 'checkflow_msg=saved' ) && $cf_conv_other . ' = 1.25' === (string) checkflow_setting( 'exchange_rates', '' ), $cf_conv_save . ' / ' . (string) checkflow_setting( 'exchange_rates', '' ) );
$cf_conv_bad_save = $cf_save_settings_post( array( 'exchange_rates' => 'not a rate' ) );
cf_test_assert( 'a malformed rate stops the settings save', false !== strpos( $cf_conv_bad_save, 'checkflow_msg=error' ), $cf_conv_bad_save );
cf_test_eq( 'a rejected save keeps the saved manual rate', (string) checkflow_setting( 'exchange_rates', '' ), $cf_conv_other . ' = 1.25' );

$cf_conv_manual_in  = checkflow_convert_currency( 100, $cf_conv_other, $cf_conv_base, 'report' );
$cf_conv_manual_out = checkflow_convert_currency( 125, $cf_conv_base, $cf_conv_other, 'report' );
cf_test_assert( 'a manual rate converts a foreign order total into the base currency', is_numeric( $cf_conv_manual_in ) && abs( (float) $cf_conv_manual_in - 125.0 ) < 0.001, var_export( $cf_conv_manual_in, true ) );
cf_test_assert( 'a manual rate converts a base amount into a foreign currency', is_numeric( $cf_conv_manual_out ) && abs( (float) $cf_conv_manual_out - 100.0 ) < 0.001, var_export( $cf_conv_manual_out, true ) );
cf_test_assert( 'a currency without a rate stays unconverted', null === checkflow_convert_currency( 100, $cf_conv_third, $cf_conv_base, 'report' ) );

Checkflow_Settings::update( array( 'exchange_rates' => '' ) );
$cf_conv_wcml_before = isset( $GLOBALS['woocommerce_wpml'] ) ? $GLOBALS['woocommerce_wpml'] : null;
$cf_conv_rates       = array(
	$cf_conv_base  => 1,
	$cf_conv_other => 0.8,
	$cf_conv_third => 0.01,
);
$GLOBALS['woocommerce_wpml'] = (object) array(
	'multi_currency' => new class( $cf_conv_rates ) {
		private $rates;
		public function __construct( $rates ) {
			$this->rates = $rates;
		}
		public function get_exchange_rates() {
			return $this->rates;
		}
	},
);
$cf_conv_wcml_in  = checkflow_convert_currency( 80, $cf_conv_other, $cf_conv_base, 'report' );
$cf_conv_wcml_out = checkflow_convert_currency( 100, $cf_conv_base, $cf_conv_other, 'report' );
cf_test_assert( 'a WooCommerce Multilingual rate converts a foreign order total into the base currency', is_numeric( $cf_conv_wcml_in ) && abs( (float) $cf_conv_wcml_in - 100.0 ) < 0.001, var_export( $cf_conv_wcml_in, true ) );
cf_test_assert( 'a WooCommerce Multilingual rate still converts from base into a foreign currency', is_numeric( $cf_conv_wcml_out ) && abs( (float) $cf_conv_wcml_out - 80.0 ) < 0.001, var_export( $cf_conv_wcml_out, true ) );
Checkflow_Settings::update( array( 'exchange_rates' => $cf_conv_other . ' = 2' ) );
$cf_conv_override = checkflow_convert_currency( 80, $cf_conv_other, $cf_conv_base, 'report' );
cf_test_assert( 'a manual rate takes priority over the WooCommerce Multilingual rate', is_numeric( $cf_conv_override ) && abs( (float) $cf_conv_override - 160.0 ) < 0.001, var_export( $cf_conv_override, true ) );
Checkflow_Settings::update( array( 'exchange_rates' => '' ) );
if ( null === $cf_conv_wcml_before ) {
	unset( $GLOBALS['woocommerce_wpml'] );
} else {
	$GLOBALS['woocommerce_wpml'] = $cf_conv_wcml_before;
}

$cf_conv_order = function_exists( 'wc_create_order' ) ? wc_create_order() : null;
if ( $cf_conv_order && ! is_wp_error( $cf_conv_order ) ) {
	$cf_conv_order->set_currency( $cf_conv_other );
	$cf_conv_order->set_total( 60 );
	$cf_conv_order->save();
	$cf_conv_order_id = (int) $cf_conv_order->get_id();
	$cf_conv_insert   = function ( $event, $step_id = 0 ) use ( $wpdb, $events_table, $cf_conv_order_id ) {
		$wpdb->insert(
			$events_table,
			array(
				'funnel_id'  => 0,
				'step_id'    => $step_id,
				'variant_id' => 0,
				'session_id' => 'cf-conv-' . $cf_conv_order_id,
				'event'      => $event,
				'value'      => 60,
				'currency'   => '',
				'order_id'   => $cf_conv_order_id,
				'ref'        => '',
				'source'     => '',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%d', '%s', '%s', '%f', '%s', '%d', '%s', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	};
	$cf_conv_insert( 'order_created' );
	$cf_conv_insert( 'variant_order', 999999 );
	delete_option( 'checkflow_events_currency_backfilled' );
	Checkflow_Schema::backfill_event_currency();
	$cf_conv_codes = $wpdb->get_col( $wpdb->prepare( "SELECT currency FROM {$events_table} WHERE order_id = %d AND event IN ('order_created','variant_order')", $cf_conv_order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert( 'the upgrade backfill fills old order event currency from the WooCommerce order', count( $cf_conv_codes ) === 2 && array( $cf_conv_other, $cf_conv_other ) === array_values( $cf_conv_codes ), wp_json_encode( $cf_conv_codes ) );
	cf_test_assert( 'the currency backfill guard is set after it runs', '1' === (string) get_option( 'checkflow_events_currency_backfilled' ) );

	$wpdb->query( $wpdb->prepare( "UPDATE {$events_table} SET currency = '' WHERE order_id = %d", $cf_conv_order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$cf_conv_again = Checkflow_Events::backfill_order_currency_all();
	$cf_conv_codes = $wpdb->get_col( $wpdb->prepare( "SELECT currency FROM {$events_table} WHERE order_id = %d AND event IN ('order_created','variant_order')", $cf_conv_order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert( 'the currency backfill can run again for rows that are still empty', $cf_conv_again['orders'] >= 1 && count( $cf_conv_codes ) === 2 && array( $cf_conv_other, $cf_conv_other ) === array_values( $cf_conv_codes ), wp_json_encode( array( $cf_conv_again, $cf_conv_codes ) ) );

	$wpdb->delete( $events_table, array( 'order_id' => $cf_conv_order_id ), array( '%d' ) );
	$cf_conv_order->delete( true );
}

update_option( 'checkflow_settings', is_array( $cf_conv_settings_before ) ? $cf_conv_settings_before : array() );
checkflow_settings( true );
if ( null === $cf_conv_guard_before ) {
	delete_option( 'checkflow_events_currency_backfilled' );
} else {
	update_option( 'checkflow_events_currency_backfilled', $cf_conv_guard_before, false );
}
$_GET     = $cf_conv_get_before;
$_POST    = $cf_conv_post_before;
$_REQUEST = $cf_conv_request_before;
wp_set_current_user( $cf_conv_user_before );

// ---------------------------------------------------------------------------
// 103. Internal traffic is excluded at report time too, with a visible
//      excluded count and maintenance actions for old test rows.
// ---------------------------------------------------------------------------
$cf_int_get_before     = $_GET;
$cf_int_post_before    = $_POST;
$cf_int_request_before = $_REQUEST;
$cf_int_user_before    = get_current_user_id();
$cf_int_ua_before      = isset( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : null;
$cf_int_guard_before   = get_option( 'checkflow_events_internal_backfilled', null );
$cf_int_table          = Checkflow_Schema::table( 'events' );
$cf_int_visitors_table = Checkflow_Schema::table( 'visitors' );
$cf_int_slug           = 'harness-internal-' . wp_rand( 10000, 99999 );
$cf_int_id             = Checkflow_Repository::save(
	array(
		'name'     => 'Harness internal traffic',
		'slug'     => $cf_int_slug,
		'status'   => 'active',
		'priority' => 94,
		'settings' => array( 'auth' => array( 'mode' => 'guest' ) ),
	)
);
Checkflow_Repository::save_steps(
	$cf_int_id,
	array(
		array(
			'key'      => 'landing',
			'type'     => 'landing',
			'title'    => 'Harness internal landing',
			'settings' => array( 'body' => 'Landing', 'variant_autostop' => 1 ),
			'variants' => array(
				array( 'label' => 'Control', 'weight' => 50, 'settings' => array() ),
				array( 'label' => 'Alt', 'weight' => 50, 'settings' => array() ),
			),
		),
	)
);
Checkflow_Repository::flush_cache();
$cf_int_funnel  = Checkflow_Repository::get( $cf_int_id );
$cf_int_step    = $cf_int_funnel ? $cf_int_funnel->step( 'landing' ) : null;
$cf_int_control = null;
$cf_int_alt     = null;
if ( $cf_int_step ) {
	foreach ( $cf_int_step->variants() as $cf_int_variant ) {
		if ( 'Control' === $cf_int_variant->label ) {
			$cf_int_control = $cf_int_variant;
		} else {
			$cf_int_alt = $cf_int_variant;
		}
	}
}
cf_test_assert( 'the internal traffic test funnel is saved', $cf_int_funnel && $cf_int_step && $cf_int_control && $cf_int_alt );

if ( $cf_int_funnel && $cf_int_step && $cf_int_control && $cf_int_alt ) {
	$cf_int_args = array( 'funnel_id' => $cf_int_id, 'step_id' => $cf_int_step->id );

	wp_set_current_user( 0 );
	unset( $_GET['cf_preview'] );
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/120 Safari/537.36';
	Checkflow_Events::record( 'view', $cf_int_args + array( 'variant_id' => $cf_int_control->id, 'session_id' => 'cf-int-real-control' ) );
	Checkflow_Events::record( 'view', $cf_int_args + array( 'variant_id' => $cf_int_alt->id, 'session_id' => 'cf-int-real-alt' ) );
	$cf_int_real_flag = $wpdb->get_var( $wpdb->prepare( "SELECT internal FROM {$cf_int_table} WHERE funnel_id = %d AND session_id = %s LIMIT 1", $cf_int_id, 'cf-int-real-control' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert( 'a normal shopper view is stored as countable', '0' === (string) $cf_int_real_flag, (string) $cf_int_real_flag );

	wp_set_current_user( 1 );
	Checkflow_Events::record( 'view', $cf_int_args + array( 'variant_id' => $cf_int_alt->id, 'session_id' => 'cf-int-admin' ) );
	for ( $cf_int_i = 0; $cf_int_i < 200; $cf_int_i++ ) {
		Checkflow_Events::record( 'view', $cf_int_args + array( 'variant_id' => $cf_int_control->id, 'session_id' => 'cf-int-bulk-c-' . $cf_int_i ) );
		Checkflow_Events::record( 'view', $cf_int_args + array( 'variant_id' => $cf_int_alt->id, 'session_id' => 'cf-int-bulk-a-' . $cf_int_i ) );
	}
	wp_set_current_user( 0 );
	$cf_int_admin_flag = $wpdb->get_var( $wpdb->prepare( "SELECT internal FROM {$cf_int_table} WHERE funnel_id = %d AND session_id = %s LIMIT 1", $cf_int_id, 'cf-int-admin' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert( 'an administrator event is flagged internal at write time', '1' === (string) $cf_int_admin_flag, (string) $cf_int_admin_flag );

	$_SERVER['HTTP_USER_AGENT'] = 'Googlebot/2.1 (+http://www.google.com/bot.html)';
	Checkflow_Events::record( 'view', $cf_int_args + array( 'variant_id' => $cf_int_alt->id, 'session_id' => 'cf-int-bot' ) );
	$cf_int_bot_flag = $wpdb->get_var( $wpdb->prepare( "SELECT internal FROM {$cf_int_table} WHERE funnel_id = %d AND session_id = %s LIMIT 1", $cf_int_id, 'cf-int-bot' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert( 'a bot event is flagged internal at write time', '1' === (string) $cf_int_bot_flag, (string) $cf_int_bot_flag );

	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/120 Safari/537.36';
	$_GET = array( 'cf_preview' => '1' );
	Checkflow_Events::record( 'view', $cf_int_args + array( 'variant_id' => $cf_int_alt->id, 'session_id' => 'cf-int-preview' ) );
	$_GET = $cf_int_get_before;
	$cf_int_preview_flag = $wpdb->get_var( $wpdb->prepare( "SELECT internal FROM {$cf_int_table} WHERE funnel_id = %d AND session_id = %s LIMIT 1", $cf_int_id, 'cf-int-preview' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert( 'a preview event is flagged internal at write time', '1' === (string) $cf_int_preview_flag, (string) $cf_int_preview_flag );

	// A legacy admin event stored before the flag existed: internal 0, but the
	// visitor row points at a manager account.
	$wpdb->insert(
		$cf_int_visitors_table,
		array(
			'session_id'  => 'cf-int-legacy-admin',
			'user_id'     => 1,
			'funnel_id'   => $cf_int_id,
			'assignments' => wp_json_encode( array( $cf_int_step->id => $cf_int_alt->id ) ),
			'first_seen'  => current_time( 'mysql' ),
			'last_seen'   => current_time( 'mysql' ),
		),
		array( '%s', '%d', '%d', '%s', '%s', '%s' )
	);
	$wpdb->insert(
		$cf_int_table,
		array(
			'funnel_id'  => $cf_int_id,
			'step_id'    => $cf_int_step->id,
			'variant_id' => $cf_int_alt->id,
			'session_id' => 'cf-int-legacy-admin',
			'event'      => 'view',
			'value'      => 0,
			'currency'   => '',
			'order_id'   => 0,
			'ref'        => '',
			'source'     => '',
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		),
		array( '%d', '%d', '%d', '%s', '%s', '%f', '%s', '%d', '%s', '%s', '%s' )
	);
	// Make the test old enough for auto-stop to act if internal rows counted.
	$wpdb->query( $wpdb->prepare( "UPDATE {$cf_int_table} SET created_at = %s WHERE funnel_id = %d", gmdate( 'Y-m-d H:i:s', time() - ( 8 * DAY_IN_SECONDS ) ), (int) $cf_int_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	Checkflow_Stats::flush();

	$cf_int_totals = Checkflow_Stats::totals( $cf_int_id, 30 );
	cf_test_eq( 'internal events do not count as visitors', (int) $cf_int_totals['visitors'], 2 );
	cf_test_assert( 'the excluded event count is reported, including the legacy admin row', isset( $cf_int_totals['excluded'] ) && (int) $cf_int_totals['excluded'] >= 404, wp_json_encode( $cf_int_totals ) );
	$cf_int_variants = Checkflow_Stats::variants( $cf_int_step, 30 );
	$cf_int_views    = array();
	foreach ( $cf_int_variants as $cf_int_row ) {
		$cf_int_views[ $cf_int_row['variant']->label ] = (int) $cf_int_row['views'];
	}
	cf_test_eq( 'variant rates count only real shopper views', $cf_int_views, array( 'Control' => 1, 'Alt' => 1 ) );
	cf_test_assert( 'auto-stop ignores internal traffic', null === Checkflow_Stats::auto_stop( $cf_int_step, 30 ) );

	$cf_int_ignored = Checkflow_Events::ignore_legacy_test_events( $cf_int_id );
	$cf_int_legacy_flag = $wpdb->get_var( $wpdb->prepare( "SELECT internal FROM {$cf_int_table} WHERE funnel_id = %d AND session_id = %s LIMIT 1", $cf_int_id, 'cf-int-legacy-admin' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert( 'the ignore action marks old manager rows as internal', $cf_int_ignored >= 1 && '1' === (string) $cf_int_legacy_flag, wp_json_encode( array( $cf_int_ignored, $cf_int_legacy_flag ) ) );

	wp_set_current_user( 1 );
	$_GET = array( 'page' => 'checkflow-stats', 'funnel_id' => (string) $cf_int_id, 'days' => '30', 'cf_refresh' => '1' );
	ob_start();
	Checkflow_Admin::screen_stats();
	$cf_int_html = ob_get_clean();
	wp_set_current_user( 0 );
	cf_test_assert(
		'the Statistics screen shows the excluded count and the test-row actions',
		false !== strpos( $cf_int_html, 'Excluded:' )
			&& false !== strpos( $cf_int_html, 'Ignore old test rows' )
			&& false !== strpos( $cf_int_html, 'Delete excluded test rows' )
			&& false !== strpos( $cf_int_html, 'checkflow_ignore_test_events' )
			&& false !== strpos( $cf_int_html, 'checkflow_delete_test_events' ),
		substr( $cf_int_html, 0, 800 )
	);

	$cf_int_deleted      = Checkflow_Events::delete_internal_events( $cf_int_id );
	$cf_int_left_internal = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$cf_int_table} WHERE funnel_id = %d AND internal = 1", $cf_int_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$cf_int_left_real     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$cf_int_table} WHERE funnel_id = %d AND session_id LIKE %s", $cf_int_id, 'cf-int-real-%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert( 'the delete action removes excluded rows and keeps shopper rows', $cf_int_deleted >= 400 && 0 === $cf_int_left_internal && 2 === $cf_int_left_real, wp_json_encode( array( $cf_int_deleted, $cf_int_left_internal, $cf_int_left_real ) ) );

	$wpdb->delete( $cf_int_visitors_table, array( 'session_id' => 'cf-int-legacy-admin' ), array( '%s' ) );
}

$wpdb->delete( $cf_int_table, array( 'funnel_id' => (int) $cf_int_id ), array( '%d' ) );
$wpdb->delete( $cf_int_visitors_table, array( 'funnel_id' => (int) $cf_int_id ), array( '%d' ) );
Checkflow_Repository::delete( $cf_int_id );
Checkflow_Repository::flush_cache();
$_GET     = $cf_int_get_before;
$_POST    = $cf_int_post_before;
$_REQUEST = $cf_int_request_before;
if ( null === $cf_int_ua_before ) {
	unset( $_SERVER['HTTP_USER_AGENT'] );
} else {
	$_SERVER['HTTP_USER_AGENT'] = $cf_int_ua_before;
}
if ( null === $cf_int_guard_before ) {
	delete_option( 'checkflow_events_internal_backfilled' );
} else {
	update_option( 'checkflow_events_internal_backfilled', $cf_int_guard_before, false );
}
wp_set_current_user( $cf_int_user_before );

// ---------------------------------------------------------------------------
// 104. Drop-off follows the real route, including branches and skipped steps,
//      and is reported per variant.
// ---------------------------------------------------------------------------
$cf_drop_get_before     = $_GET;
$cf_drop_post_before    = $_POST;
$cf_drop_request_before = $_REQUEST;
$cf_drop_user_before    = get_current_user_id();
$cf_drop_table          = Checkflow_Schema::table( 'events' );
$cf_drop_slug           = 'harness-dropoff-' . wp_rand( 10000, 99999 );
$cf_drop_id             = Checkflow_Repository::save(
	array(
		'name'     => 'Harness route drop-off',
		'slug'     => $cf_drop_slug,
		'status'   => 'active',
		'priority' => 95,
		'settings' => array( 'auth' => array( 'mode' => 'guest' ) ),
	)
);
Checkflow_Repository::save_steps(
	$cf_drop_id,
	array(
		array(
			'key'      => 'landing',
			'type'     => 'landing',
			'title'    => 'Drop landing',
			'settings' => array(
				'body'      => 'Landing',
				'next_step' => 'checkout',
				'branches'  => array(
					array( 'label' => 'Skip to receipt', 'rules' => array(), 'redirect_step' => 'thankyou' ),
				),
			),
			'variants' => array(
				array( 'label' => 'Control', 'weight' => 50, 'settings' => array() ),
				array( 'label' => 'Alt', 'weight' => 50, 'settings' => array() ),
			),
		),
		array( 'key' => 'hidden_offer', 'type' => 'offer', 'title' => 'Drop bypassed offer', 'settings' => array(), 'variants' => array() ),
		array( 'key' => 'checkout', 'type' => 'checkout', 'title' => 'Drop checkout', 'settings' => array( 'next_step' => 'upsell' ), 'variants' => array() ),
		array(
			'key'      => 'upsell',
			'type'     => 'offer',
			'title'    => 'Drop upsell',
			'settings' => array(
				'next_step'       => 'thankyou',
				'skip_conditions' => array( array( 'source' => 'cart.total', 'operator' => 'lt', 'value' => '1' ) ),
			),
			'variants' => array(),
		),
		array( 'key' => 'thankyou', 'type' => 'thankyou', 'title' => 'Drop thank you', 'settings' => array( 'next_step' => 'end-here' ), 'variants' => array() ),
		array( 'key' => 'orphan', 'type' => 'landing', 'title' => 'Drop orphan', 'settings' => array( 'body' => 'Orphan' ), 'variants' => array() ),
	)
);
Checkflow_Repository::flush_cache();
$cf_drop_funnel   = Checkflow_Repository::get( $cf_drop_id );
$cf_drop_landing  = $cf_drop_funnel ? $cf_drop_funnel->step( 'landing' ) : null;
$cf_drop_checkout = $cf_drop_funnel ? $cf_drop_funnel->step( 'checkout' ) : null;
$cf_drop_upsell   = $cf_drop_funnel ? $cf_drop_funnel->step( 'upsell' ) : null;
$cf_drop_thankyou = $cf_drop_funnel ? $cf_drop_funnel->step( 'thankyou' ) : null;
$cf_drop_bypassed = $cf_drop_funnel ? $cf_drop_funnel->step( 'hidden_offer' ) : null;
$cf_drop_control  = null;
$cf_drop_alt      = null;
if ( $cf_drop_landing ) {
	foreach ( $cf_drop_landing->variants() as $cf_drop_variant ) {
		if ( 'Control' === $cf_drop_variant->label ) {
			$cf_drop_control = $cf_drop_variant;
		} else {
			$cf_drop_alt = $cf_drop_variant;
		}
	}
}
cf_test_assert( 'the route drop-off test funnel is saved', $cf_drop_funnel && $cf_drop_landing && $cf_drop_checkout && $cf_drop_upsell && $cf_drop_thankyou && $cf_drop_bypassed && $cf_drop_control && $cf_drop_alt );

if ( $cf_drop_funnel && $cf_drop_landing && $cf_drop_checkout && $cf_drop_upsell && $cf_drop_thankyou && $cf_drop_bypassed && $cf_drop_control && $cf_drop_alt ) {
	$cf_drop_view = function ( $step, $variant_id, $session ) use ( $cf_drop_id ) {
		Checkflow_Events::record(
			'view',
			array(
				'funnel_id'  => $cf_drop_id,
				'step_id'    => (int) $step->id,
				'variant_id' => (int) $variant_id,
				'session_id' => $session,
				'internal'   => 0,
			)
		);
	};

	// Landing control: c1 → checkout → thankyou, c2 → checkout → upsell →
	// thankyou, c3 → thankyou through the branch, c4 stops after landing.
	$cf_drop_view( $cf_drop_landing, $cf_drop_control->id, 'drop-c1' );
	$cf_drop_view( $cf_drop_landing, $cf_drop_control->id, 'drop-c2' );
	$cf_drop_view( $cf_drop_landing, $cf_drop_control->id, 'drop-c3' );
	$cf_drop_view( $cf_drop_landing, $cf_drop_control->id, 'drop-c4' );
	// Landing alt: a1 → checkout → thankyou, a2 stops after landing.
	$cf_drop_view( $cf_drop_landing, $cf_drop_alt->id, 'drop-a1' );
	$cf_drop_view( $cf_drop_landing, $cf_drop_alt->id, 'drop-a2' );

	$cf_drop_view( $cf_drop_checkout, 0, 'drop-c1' );
	$cf_drop_view( $cf_drop_checkout, 0, 'drop-c2' );
	$cf_drop_view( $cf_drop_checkout, 0, 'drop-a1' );
	$cf_drop_view( $cf_drop_checkout, 0, 'drop-c5' );
	$cf_drop_view( $cf_drop_upsell, 0, 'drop-c2' );
	$cf_drop_view( $cf_drop_thankyou, 0, 'drop-c1' );
	$cf_drop_view( $cf_drop_thankyou, 0, 'drop-c2' );
	$cf_drop_view( $cf_drop_thankyou, 0, 'drop-c3' );
	$cf_drop_view( $cf_drop_thankyou, 0, 'drop-a1' );
	$cf_drop_view( $cf_drop_funnel->step( 'orphan' ), 0, 'drop-o1' );
	Checkflow_Stats::flush();

	$cf_drop_steps  = Checkflow_Stats::steps( $cf_drop_id, 30 );
	$cf_drop_lrow   = isset( $cf_drop_steps[ $cf_drop_landing->id ] ) ? $cf_drop_steps[ $cf_drop_landing->id ] : array();
	$cf_drop_crow   = isset( $cf_drop_steps[ $cf_drop_checkout->id ] ) ? $cf_drop_steps[ $cf_drop_checkout->id ] : array();
	$cf_drop_urow   = isset( $cf_drop_steps[ $cf_drop_upsell->id ] ) ? $cf_drop_steps[ $cf_drop_upsell->id ] : array();
	$cf_drop_trow   = isset( $cf_drop_steps[ $cf_drop_thankyou->id ] ) ? $cf_drop_steps[ $cf_drop_thankyou->id ] : array();
	$cf_drop_next   = isset( $cf_drop_lrow['next_steps'] ) ? $cf_drop_lrow['next_steps'] : array();
	cf_test_assert(
		'route drop-off uses the branch and bypassed next steps, not list order',
		isset( $cf_drop_lrow['dropoff'], $cf_drop_lrow['dropoff_rate'] )
			&& 2 === (int) $cf_drop_lrow['dropoff']
			&& abs( (float) $cf_drop_lrow['dropoff_rate'] - ( 200 / 6 ) ) < 0.01
			&& in_array( (int) $cf_drop_checkout->id, $cf_drop_next, true )
			&& in_array( (int) $cf_drop_thankyou->id, $cf_drop_next, true )
			&& ! in_array( (int) $cf_drop_bypassed->id, $cf_drop_next, true ),
		wp_json_encode( $cf_drop_lrow )
	);
	$cf_drop_lv = isset( $cf_drop_lrow['variants'] ) ? $cf_drop_lrow['variants'] : array();
	cf_test_assert(
		'per-variant drop-off uses the same real route',
		isset( $cf_drop_lv[ $cf_drop_control->id ], $cf_drop_lv[ $cf_drop_alt->id ] )
			&& 1 === (int) $cf_drop_lv[ $cf_drop_control->id ]['dropoff']
			&& abs( (float) $cf_drop_lv[ $cf_drop_control->id ]['dropoff_rate'] - 25.0 ) < 0.01
			&& 1 === (int) $cf_drop_lv[ $cf_drop_alt->id ]['dropoff']
			&& abs( (float) $cf_drop_lv[ $cf_drop_alt->id ]['dropoff_rate'] - 50.0 ) < 0.01,
		wp_json_encode( $cf_drop_lv )
	);
	cf_test_assert(
		'a conditional skipped step counts as a possible next step on the route',
		isset( $cf_drop_crow['dropoff'], $cf_drop_crow['next_steps'] )
			&& 1 === (int) $cf_drop_crow['dropoff']
			&& 4 === (int) $cf_drop_crow['views']
			&& in_array( (int) $cf_drop_upsell->id, $cf_drop_crow['next_steps'], true )
			&& in_array( (int) $cf_drop_thankyou->id, $cf_drop_crow['next_steps'], true )
			&& isset( $cf_drop_crow['variants'][0] )
			&& 1 === (int) $cf_drop_crow['variants'][0]['dropoff']
			&& abs( (float) $cf_drop_crow['variants'][0]['dropoff_rate'] - 25.0 ) < 0.01,
		wp_json_encode( $cf_drop_crow )
	);
	cf_test_assert(
		'upsell drop-off counts only thankyou as its next step',
		isset( $cf_drop_urow['dropoff'] )
			&& empty( $cf_drop_urow['dropoff'] )
			&& array( (int) $cf_drop_thankyou->id ) === array_values( $cf_drop_urow['next_steps'] ),
		wp_json_encode( $cf_drop_urow )
	);
	cf_test_assert(
		'an explicit end-here step has no list-order drop-off',
		isset( $cf_drop_trow['dropoff'], $cf_drop_trow['next_steps'] )
			&& empty( $cf_drop_trow['next_steps'] )
			&& 0 === (int) $cf_drop_trow['dropoff']
			&& abs( (float) $cf_drop_trow['dropoff_rate'] ) < 0.001,
		wp_json_encode( $cf_drop_trow )
	);

	wp_set_current_user( 1 );
	$_GET = array( 'page' => 'checkflow-stats', 'funnel_id' => (string) $cf_drop_id, 'days' => '30', 'cf_refresh' => '1' );
	ob_start();
	Checkflow_Admin::screen_stats();
	$cf_drop_html = ob_get_clean();
	wp_set_current_user( 0 );
	$cf_drop_control_cell = number_format_i18n( 1 ) . ' (' . number_format_i18n( 25.0, 1 ) . '%)';
	$cf_drop_header_text  = sprintf( __( '%1$s drop-off (%2$s%%)', 'checkflow' ), number_format_i18n( 2 ), number_format_i18n( (float) $cf_drop_lrow['dropoff_rate'], 1 ) );
	cf_test_assert(
		'the Statistics screen shows route drop-off and per-variant drop-off',
		false !== strpos( $cf_drop_html, 'Drop-off' )
			&& false !== strpos( $cf_drop_html, $cf_drop_control_cell )
			&& false !== strpos( $cf_drop_html, $cf_drop_header_text ),
		substr( $cf_drop_html, 0, 800 )
	);
}

$wpdb->delete( $cf_drop_table, array( 'funnel_id' => (int) $cf_drop_id ), array( '%d' ) );
Checkflow_Repository::delete( $cf_drop_id );
Checkflow_Repository::flush_cache();
$_GET     = $cf_drop_get_before;
$_POST    = $cf_drop_post_before;
$_REQUEST = $cf_drop_request_before;
wp_set_current_user( $cf_drop_user_before );

// ---------------------------------------------------------------------------
// 105. Old bot rows with no stored user agent can be excluded by date or
//      deleted, from reports and from the Statistics maintenance tools.
// ---------------------------------------------------------------------------
$cf_old_get_before     = $_GET;
$cf_old_post_before    = $_POST;
$cf_old_request_before = $_REQUEST;
$cf_old_user_before    = get_current_user_id();
$cf_old_cutoff_before  = get_option( 'checkflow_exclude_before', null );
$cf_old_table          = Checkflow_Schema::table( 'events' );
$cf_old_slug           = 'harness-old-rows-' . wp_rand( 10000, 99999 );
$cf_old_id             = Checkflow_Repository::save(
	array(
		'name'     => 'Harness old bot rows',
		'slug'     => $cf_old_slug,
		'status'   => 'active',
		'priority' => 96,
		'settings' => array( 'auth' => array( 'mode' => 'guest' ) ),
	)
);
Checkflow_Repository::save_steps(
	$cf_old_id,
	array(
		array( 'key' => 'landing', 'type' => 'landing', 'title' => 'Old rows landing', 'settings' => array( 'body' => 'Landing' ), 'variants' => array() ),
	)
);
Checkflow_Repository::flush_cache();
$cf_old_funnel = Checkflow_Repository::get( $cf_old_id );
$cf_old_step   = $cf_old_funnel ? $cf_old_funnel->step( 'landing' ) : null;
cf_test_assert( 'the old bot rows test funnel is saved', $cf_old_funnel && $cf_old_step );

if ( $cf_old_funnel && $cf_old_step ) {
	$cf_old_insert = function ( $session, $created_at ) use ( $cf_old_table, $cf_old_id, $cf_old_step ) {
		global $wpdb;
		$wpdb->insert(
			$cf_old_table,
			array(
				'funnel_id'  => $cf_old_id,
				'step_id'    => $cf_old_step->id,
				'variant_id' => 0,
				'session_id' => $session,
				'event'      => 'view',
				'value'      => 0,
				'currency'   => '',
				'order_id'   => 0,
				'ref'        => '',
				'source'     => '',
				'internal'   => 0,
				'created_at' => $created_at,
			),
			array( '%d', '%d', '%d', '%s', '%s', '%f', '%s', '%d', '%s', '%s', '%d', '%s' )
		);
	};
	// Two old bot rows with no user agent and internal 0, inside the 30-day
	// window but before the cutoff, plus one recent real shopper row.
	$cf_old_time   = gmdate( 'Y-m-d H:i:s', time() - ( 20 * DAY_IN_SECONDS ) );
	$cf_old_cutoff = gmdate( 'Y-m-d', time() - ( 10 * DAY_IN_SECONDS ) ) . ' 00:00:00';
	$cf_old_insert( 'cf-old-bot-1', $cf_old_time );
	$cf_old_insert( 'cf-old-bot-2', $cf_old_time );
	$cf_old_insert( 'cf-old-real', gmdate( 'Y-m-d H:i:s' ) );
	Checkflow_Stats::flush();

	$cf_old_totals_before = Checkflow_Stats::totals( $cf_old_id, 30 );
	cf_test_eq( 'old bot rows count before a cutoff is set', (int) $cf_old_totals_before['visitors'], 3 );

	update_option( 'checkflow_exclude_before', $cf_old_cutoff, false );
	Checkflow_Stats::flush();
	$cf_old_totals = Checkflow_Stats::totals( $cf_old_id, 30 );
	$cf_old_steps  = Checkflow_Stats::steps( $cf_old_id, 30 );
	$cf_old_row    = isset( $cf_old_steps[ $cf_old_step->id ] ) ? $cf_old_steps[ $cf_old_step->id ] : array();
	cf_test_assert(
		'the date cutoff removes old bot rows from totals, steps and the excluded count',
		1 === (int) $cf_old_totals['visitors']
			&& 2 === (int) $cf_old_totals['excluded']
			&& isset( $cf_old_row['views'] ) && 1 === (int) $cf_old_row['views'],
		wp_json_encode( array( $cf_old_totals, $cf_old_row ) )
	);
	update_option( 'checkflow_exclude_before', '2026-02-30 00:00:00', false );
	$cf_old_bad_cutoff = checkflow_exclude_before();
	update_option( 'checkflow_exclude_before', $cf_old_cutoff, false );
	cf_test_assert( 'an invalid stored cutoff is ignored', '' === $cf_old_bad_cutoff, $cf_old_bad_cutoff );

	wp_set_current_user( 1 );
	$_GET = array( 'page' => 'checkflow-stats', 'funnel_id' => (string) $cf_old_id, 'days' => '30', 'cf_refresh' => '1' );
	ob_start();
	Checkflow_Admin::screen_stats();
	$cf_old_html = ob_get_clean();
	wp_set_current_user( 0 );
	cf_test_assert(
		'the Statistics screen shows the old-row cutoff tools',
		false !== strpos( $cf_old_html, 'checkflow_old_test_rows' )
			&& false !== strpos( $cf_old_html, 'name="before"' )
			&& false !== strpos( $cf_old_html, 'Older than (UTC date)' )
			&& false !== strpos( $cf_old_html, 'Stop excluding old rows' ),
				substr( $cf_old_html, 0, 800 )
	);

	$cf_old_day = substr( $cf_old_cutoff, 0, 10 );
	cf_test_assert(
		'old-row counts match one funnel or every funnel',
		2 === Checkflow_Events::count_events_before( $cf_old_cutoff, $cf_old_id )
			&& Checkflow_Events::count_events_before( $cf_old_cutoff ) >= 2
			&& 0 === Checkflow_Events::count_events_before( 'not-a-date' ),
		wp_json_encode( array( Checkflow_Events::count_events_before( $cf_old_cutoff, $cf_old_id ), Checkflow_Events::count_events_before( $cf_old_cutoff ) ) )
	);

	$cf_old_call = function ( $post ) use ( $cf_old_id, $cf_old_day ) {
		$_POST    = array_merge(
			array(
				'_wpnonce'  => wp_create_nonce( 'checkflow_old_test_rows' ),
				'action'    => 'checkflow_old_test_rows',
				'funnel_id' => (string) $cf_old_id,
				'before'    => $cf_old_day,
			),
			$post
		);
		$_REQUEST = $_POST;
		$location = '';
		$capture  = function ( $url ) {
			throw new Cf_Test_Die( (string) $url );
		};
		add_filter( 'wp_redirect', $capture, 10, 1 );
		try {
			Checkflow_Admin::old_test_rows();
		} catch ( Cf_Test_Die $die ) {
			$location = $die->getMessage();
		}
		remove_filter( 'wp_redirect', $capture, 10 );
		$query = array();
		parse_str( (string) parse_url( $location, PHP_URL_QUERY ), $query );
		return $query;
	};
	wp_set_current_user( 1 );
	$cf_old_preview  = $cf_old_call( array( 'operation' => 'delete', 'scope' => 'funnel' ) );
	$cf_old_preview_left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$cf_old_table} WHERE funnel_id = %d AND session_id LIKE %s", $cf_old_id, 'cf-old-bot-%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$cf_old_wrong    = $cf_old_call( array( 'operation' => 'delete', 'scope' => 'funnel', 'step' => 'confirm', 'confirm' => 'yes' ) );
	$cf_old_wrong_left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$cf_old_table} WHERE funnel_id = %d AND session_id LIKE %s", $cf_old_id, 'cf-old-bot-%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$_GET = array(
		'page'             => 'checkflow-stats',
		'funnel_id'        => (string) $cf_old_id,
		'days'             => '30',
		'cf_old_confirm'   => '1',
		'old_before'       => $cf_old_day,
		'old_scope'        => 'funnel',
		'checkflow_msg'    => 'confirm_old',
		'checkflow_detail' => rawurlencode( 'confirm' ),
	);
	ob_start();
	Checkflow_Admin::screen_stats();
	$cf_old_confirm_html = ob_get_clean();
	wp_set_current_user( 0 );
	$cf_old_preview_detail = isset( $cf_old_preview['checkflow_detail'] ) ? rawurldecode( $cf_old_preview['checkflow_detail'] ) : '';
	$cf_old_wrong_detail   = isset( $cf_old_wrong['checkflow_detail'] ) ? rawurldecode( $cf_old_wrong['checkflow_detail'] ) : '';
	cf_test_assert(
		'old-row delete first shows the count and waits for DELETE',
		isset( $cf_old_preview['checkflow_msg'], $cf_old_preview['cf_old_confirm'], $cf_old_preview['old_scope'], $cf_old_preview['old_before'] )
			&& 'confirm_old' === $cf_old_preview['checkflow_msg']
			&& 'funnel' === $cf_old_preview['old_scope']
			&& $cf_old_day === $cf_old_preview['old_before']
			&& false !== strpos( $cf_old_preview_detail, '2 events before ' . $cf_old_day . ' UTC in this funnel only will be permanently deleted.' )
			&& 2 === $cf_old_preview_left,
		wp_json_encode( array( $cf_old_preview, $cf_old_preview_left ) )
	);
	cf_test_assert(
		'a wrong old-row confirmation word keeps the rows',
		isset( $cf_old_wrong['checkflow_msg'], $cf_old_wrong['cf_old_confirm'] )
			&& 'error' === $cf_old_wrong['checkflow_msg']
			&& false !== strpos( $cf_old_wrong_detail, 'Type DELETE' )
			&& 2 === $cf_old_wrong_left,
		wp_json_encode( array( $cf_old_wrong, $cf_old_wrong_left ) )
	);
	cf_test_assert(
		'the confirmation form names the count, scope and typed word',
		false !== strpos( $cf_old_confirm_html, 'Type DELETE to confirm' )
			&& false !== strpos( $cf_old_confirm_html, '2 events before ' . $cf_old_day . ' UTC will be permanently deleted.' )
			&& false !== strpos( $cf_old_confirm_html, 'Scope: this funnel only.' )
			&& false !== strpos( $cf_old_confirm_html, 'name="step" value="confirm"' )
			&& false !== strpos( $cf_old_confirm_html, 'checkflow-old-confirm' ),
		substr( $cf_old_confirm_html, 0, 800 )
	);

	$cf_old_wrong_scope_deleted = Checkflow_Events::delete_events_before( $cf_old_cutoff, 0 );
	$cf_old_wrong_scope_left    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$cf_old_table} WHERE funnel_id = %d AND session_id LIKE %s", $cf_old_id, 'cf-old-bot-%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert(
		'a funnel-scoped delete with funnel id 0 removes nothing',
		0 === $cf_old_wrong_scope_deleted && 2 === $cf_old_wrong_scope_left,
		wp_json_encode( array( $cf_old_wrong_scope_deleted, $cf_old_wrong_scope_left ) )
	);

	$cf_old_invalid_deleted = Checkflow_Events::delete_events_before( 'not-a-date' );
	$cf_old_deleted         = Checkflow_Events::delete_events_before( $cf_old_cutoff );
	$cf_old_left_old        = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$cf_old_table} WHERE funnel_id = %d AND session_id LIKE %s", $cf_old_id, 'cf-old-bot-%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$cf_old_left_real       = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$cf_old_table} WHERE funnel_id = %d AND session_id = %s", $cf_old_id, 'cf-old-real' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert(
		'the delete-before action removes old rows and keeps recent shopper rows',
		0 === (int) $cf_old_invalid_deleted && (int) $cf_old_deleted >= 2 && 0 === $cf_old_left_old && 1 === $cf_old_left_real,
		wp_json_encode( array( $cf_old_invalid_deleted, $cf_old_deleted, $cf_old_left_old, $cf_old_left_real ) )
	);

	wp_set_current_user( 1 );
	$cf_old_insert( 'cf-old-bot-handler', $cf_old_time );
	$cf_old_handler = $cf_old_call( array( 'operation' => 'delete', 'scope' => 'funnel', 'step' => 'confirm', 'confirm' => 'DELETE' ) );
	$cf_old_handler_detail = isset( $cf_old_handler['checkflow_detail'] ) ? rawurldecode( $cf_old_handler['checkflow_detail'] ) : '';
	$cf_old_handler_left   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$cf_old_table} WHERE funnel_id = %d AND session_id = %s", $cf_old_id, 'cf-old-bot-handler' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$cf_old_handler_real   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$cf_old_table} WHERE funnel_id = %d AND session_id = %s", $cf_old_id, 'cf-old-real' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert(
		'a confirmed old-row delete through the handler removes only the matching rows',
		isset( $cf_old_handler['checkflow_msg'] ) && 'purged_old' === $cf_old_handler['checkflow_msg']
			&& ! isset( $cf_old_handler['cf_old_confirm'] )
			&& false !== strpos( $cf_old_handler_detail, '1 event before ' . $cf_old_day . ' UTC in this funnel only was deleted.' )
			&& 0 === $cf_old_handler_left && 1 === $cf_old_handler_real,
		wp_json_encode( array( $cf_old_handler, $cf_old_handler_detail, $cf_old_handler_left, $cf_old_handler_real ) )
	);
	$cf_old_insert( 'cf-old-bot-zero', $cf_old_time );
	$cf_old_zero      = $cf_old_call( array( 'operation' => 'delete', 'scope' => 'funnel', 'funnel_id' => '0', 'step' => 'confirm', 'confirm' => 'DELETE' ) );
	$cf_old_zero_text = isset( $cf_old_zero['checkflow_detail'] ) ? rawurldecode( $cf_old_zero['checkflow_detail'] ) : '';
	$cf_old_zero_left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$cf_old_table} WHERE funnel_id = %d AND session_id = %s", $cf_old_id, 'cf-old-bot-zero' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	cf_test_assert(
		'a confirmed old-row delete with no funnel id removes nothing',
		isset( $cf_old_zero['checkflow_msg'] ) && 'error' === $cf_old_zero['checkflow_msg']
			&& false !== strpos( $cf_old_zero_text, 'Select a funnel before deleting rows from one funnel.' )
			&& 1 === $cf_old_zero_left,
		wp_json_encode( array( $cf_old_zero, $cf_old_zero_text, $cf_old_zero_left ) )
	);
	$wpdb->delete( $cf_old_table, array( 'funnel_id' => $cf_old_id, 'session_id' => 'cf-old-bot-zero' ), array( '%d', '%s' ) );

	delete_option( 'checkflow_exclude_before' );
	Checkflow_Stats::flush();
	$cf_old_totals_after = Checkflow_Stats::totals( $cf_old_id, 30 );
	cf_test_assert(
		'clearing the cutoff counts the remaining recent row again',
		1 === (int) $cf_old_totals_after['visitors'] && 0 === (int) $cf_old_totals_after['excluded'],
		wp_json_encode( $cf_old_totals_after )
	);
}

$wpdb->delete( $cf_old_table, array( 'funnel_id' => (int) $cf_old_id ), array( '%d' ) );
Checkflow_Repository::delete( $cf_old_id );
Checkflow_Repository::flush_cache();
$_GET     = $cf_old_get_before;
$_POST    = $cf_old_post_before;
$_REQUEST = $cf_old_request_before;
if ( null === $cf_old_cutoff_before ) {
	delete_option( 'checkflow_exclude_before' );
} else {
	update_option( 'checkflow_exclude_before', $cf_old_cutoff_before, false );
}
wp_set_current_user( $cf_old_user_before );

// ---------------------------------------------------------------------------
// 106. Designed block templates: markup, photos, page layouts, forms, branches,
//      export/import, preview and the Templates screen.
// ---------------------------------------------------------------------------
$cf_des_get_before  = $_GET;
$cf_des_user_before = get_current_user_id();
$cf_des_library     = Checkflow_Portability::templates();
$cf_des_ids         = array( 'creator-course-checkout', 'brand-kit-landing', 'wellness-coaching-booking', 'fitness-challenge-waitlist', 'team-workshop-landing' );
$cf_des_layouts     = array(
	'creator-course-checkout'    => 'full',
	'brand-kit-landing'          => 'full-no-header-footer',
	'wellness-coaching-booking'  => 'full-no-header',
	'fitness-challenge-waitlist' => 'full-no-header-footer',
	'team-workshop-landing'      => 'full',
);
$cf_des_ok          = true;
$cf_des_delims      = function ( $html ) {
	preg_match_all( '/<!--\s*\/?wp:.*?-->/s', (string) $html, $matches );
	return $matches[0];
};
foreach ( $cf_des_ids as $cf_des_tid ) {
	$cf_des_tpl = isset( $cf_des_library[ $cf_des_tid ] ) ? $cf_des_library[ $cf_des_tid ] : null;
	if ( ! $cf_des_tpl || empty( $cf_des_tpl['steps'][0]['settings']['custom_css'] ) || empty( $cf_des_tpl['steps'][0]['settings']['body'] ) || false === strpos( $cf_des_tpl['steps'][0]['settings']['body'], 'wp-block' ) || false === strpos( $cf_des_tpl['steps'][0]['settings']['body'], 'images.unsplash.com' ) || ! isset( $cf_des_tpl['funnel']['settings']['page_layout'] ) || $cf_des_tpl['funnel']['settings']['page_layout'] !== $cf_des_layouts[ $cf_des_tid ] ) {
		$cf_des_ok = false;
		break;
	}
}
cf_test_assert( 'the library has five new designed templates with photos, block markup and page layouts', $cf_des_ok );
cf_test_assert(
	'the old starter templates are removed',
	! isset( $cf_des_library['single-product'], $cf_des_library['phone-gate'], $cf_des_library['upsell'], $cf_des_library['lead-capture'], $cf_des_library['webinar'], $cf_des_library['waitlist'], $cf_des_library['aurora-lead-magnet'], $cf_des_library['atelier-booking'], $cf_des_library['summit-waitlist'] )
);
$cf_des_forms_ok = true;
foreach ( array( 'brand-kit-landing', 'wellness-coaching-booking', 'fitness-challenge-waitlist', 'team-workshop-landing' ) as $cf_des_form_id ) {
	$cf_des_form_tpl = isset( $cf_des_library[ $cf_des_form_id ] ) ? $cf_des_library[ $cf_des_form_id ] : null;
	$cf_des_form_st  = $cf_des_form_tpl && isset( $cf_des_form_tpl['steps'][0]['settings'] ) ? $cf_des_form_tpl['steps'][0]['settings'] : array();
	if ( empty( $cf_des_form_st['form_fields'] ) || empty( $cf_des_form_st['button']['label'] ) || empty( $cf_des_form_st['branches'][0]['notify_email'] ) || empty( $cf_des_form_st['next_step'] ) ) {
		$cf_des_forms_ok = false;
		break;
	}
}
cf_test_assert( 'every landing template has a working form, button and lead email branch', $cf_des_forms_ok );

wp_set_current_user( 0 );
$cf_des_lead_id   = Checkflow_Portability::create_from_template( 'brand-kit-landing', 'Seasonal brand kit' );
$cf_des_lead      = is_int( $cf_des_lead_id ) ? Checkflow_Repository::get( $cf_des_lead_id ) : null;
cf_test_assert(
	'a named template import creates a separate draft with its own slug and no WooCommerce overrides',
	$cf_des_lead && 'Seasonal brand kit' === $cf_des_lead->name && 0 === strpos( $cf_des_lead->slug, 'seasonal-brand-kit' )
		&& 'draft' === $cf_des_lead->status && ! $cf_des_lead->overrides( 'cart' ) && ! $cf_des_lead->overrides( 'checkout' )
);
$cf_des_lead_step = $cf_des_lead && isset( $cf_des_lead->steps['landing'] ) ? $cf_des_lead->steps['landing'] : null;
$cf_des_lead_body = $cf_des_lead_step ? (string) $cf_des_lead_step->settings['body'] : '';
$cf_des_lead_css  = $cf_des_lead_step ? (string) $cf_des_lead_step->settings['custom_css'] : '';
$cf_des_tpl_body  = (string) $cf_des_library['brand-kit-landing']['steps'][0]['settings']['body'];
$cf_des_tpl_delims = $cf_des_delims( $cf_des_tpl_body );
cf_test_assert(
	'the brand kit template import keeps every block delimiter comment and its photo',
	$cf_des_tpl_delims && $cf_des_tpl_delims === $cf_des_delims( $cf_des_lead_body )
		&& false !== strpos( $cf_des_lead_body, '<!-- wp:group' )
		&& false !== strpos( $cf_des_lead_body, '<!-- /wp:group -->' )
		&& false !== strpos( $cf_des_lead_body, 'images.unsplash.com' ),
	$cf_des_lead_body
);
$cf_des_sanitized = checkflow_kses_blocks( '<!-- wp:paragraph {"x":"a > b"} --><p>Safe</p><!-- /wp:paragraph --><script>alert(1)</script>' );
cf_test_assert(
	'block sanitizing keeps block delimiters and drops scripts',
	false !== strpos( $cf_des_sanitized, '<!-- wp:paragraph {"x":"a > b"} -->' )
		&& false !== strpos( $cf_des_sanitized, '<!-- /wp:paragraph -->' )
		&& false === strpos( $cf_des_sanitized, '<script' ),
	$cf_des_sanitized
);
cf_test_assert(
	'the brand kit template imports its block hero, photo, CSS, form, action and page layout',
	$cf_des_lead && 'draft' === $cf_des_lead->status
		&& false !== strpos( $cf_des_lead_body, 'cf-brandkit__title' )
		&& false !== strpos( $cf_des_lead_body, 'href="#checkflow-form"' )
		&& false !== strpos( $cf_des_lead_css, '.cf-brandkit--hero' )
		&& false !== strpos( $cf_des_lead_css, 'linear-gradient' )
		&& isset( $cf_des_lead_step->settings['form_fields'][1]['name'] ) && 'email' === $cf_des_lead_step->settings['form_fields'][1]['name']
		&& 'Send my brand kit' === $cf_des_lead_step->settings['button']['label']
		&& 'full-no-header-footer' === (string) $cf_des_lead->setting( 'page_layout', '' ),
	$cf_des_lead_body
);
if ( $cf_des_lead && $cf_des_lead_step ) {
	$cf_des_rendered = Checkflow_Steps::render_content( $cf_des_lead_body );
	$cf_des_form     = Checkflow_Forms::render( $cf_des_lead_step );
	cf_test_assert(
		'the imported hero, photo and form render as a landing page with a form anchor',
		false !== strpos( $cf_des_rendered, 'cf-brandkit--hero' )
			&& false !== strpos( $cf_des_rendered, 'images.unsplash.com' )
			&& false !== strpos( $cf_des_rendered, 'href="#checkflow-form"' )
			&& false !== strpos( $cf_des_form, 'id="checkflow-form"' )
			&& false !== strpos( $cf_des_form, 'Send my brand kit' ),
		substr( $cf_des_form, 0, 400 )
	);
	cf_test_assert(
		'the brand kit confirmation keeps its designed body and CSS',
		isset( $cf_des_lead->steps['thankyou'] )
			&& false !== strpos( (string) $cf_des_lead->steps['thankyou']->settings['body'], 'cf-brandkit--thanks' )
			&& false !== strpos( (string) $cf_des_lead->steps['thankyou']->settings['custom_css'], '.cf-brandkit__title' )
	);
	$cf_des_export  = Checkflow_Portability::export_funnel( $cf_des_lead_id );
	$cf_des_copy_id = $cf_des_export ? Checkflow_Portability::import_funnel( wp_json_encode( $cf_des_export ) ) : 0;
	$cf_des_copy    = is_int( $cf_des_copy_id ) ? Checkflow_Repository::get( $cf_des_copy_id ) : null;
	$cf_des_copy_st = $cf_des_copy && isset( $cf_des_copy->steps['landing'] ) ? $cf_des_copy->steps['landing'] : null;
	cf_test_assert(
		'an exported designed funnel imports again with its block markup, photo, CSS and page layout',
		$cf_des_copy_st
			&& false !== strpos( (string) $cf_des_copy_st->settings['body'], 'cf-brandkit__title' )
			&& false !== strpos( (string) $cf_des_copy_st->settings['body'], 'images.unsplash.com' )
			&& false !== strpos( (string) $cf_des_copy_st->settings['custom_css'], '.cf-brandkit--hero' )
			&& false !== strpos( (string) $cf_des_copy_st->settings['custom_css'], 'linear-gradient' )
			&& 'full-no-header-footer' === (string) $cf_des_copy->setting( 'page_layout', '' ),
		$cf_des_copy_st ? (string) $cf_des_copy_st->settings['custom_css'] : ''
	);
	cf_test_assert(
		'the exported designed funnel keeps its block comments and imports them again',
		$cf_des_export
			&& $cf_des_tpl_delims === $cf_des_delims( (string) $cf_des_export['steps'][0]['settings']['body'] )
			&& $cf_des_copy_st
			&& $cf_des_tpl_delims === $cf_des_delims( (string) $cf_des_copy_st->settings['body'] )
			&& false !== strpos( (string) $cf_des_copy_st->settings['body'], '<!-- wp:buttons' ),
		$cf_des_copy_st ? (string) $cf_des_copy_st->settings['body'] : ''
	);
	if ( $cf_des_copy ) {
		Checkflow_Repository::delete( $cf_des_copy_id );
	}
}
Checkflow_Repository::delete( $cf_des_lead_id );
Checkflow_Repository::flush_cache();

$cf_des_more = array(
	'creator-course-checkout'    => array( 'cf-creator__title', '.cf-creator--hero', 5 ),
	'wellness-coaching-booking'  => array( 'cf-wellness__title', '.cf-wellness--hero', 2 ),
	'fitness-challenge-waitlist' => array( 'cf-fitness__title', '.cf-fitness--hero', 2 ),
	'team-workshop-landing'      => array( 'cf-workshop__title', '.cf-workshop--hero', 2 ),
);
$cf_des_more_ok = true;
foreach ( $cf_des_more as $cf_more_id => $cf_more_expect ) {
	$cf_more_new = Checkflow_Portability::create_from_template( $cf_more_id );
	$cf_more_fun = is_int( $cf_more_new ) ? Checkflow_Repository::get( $cf_more_new ) : null;
	if ( ! $cf_more_fun || count( $cf_more_fun->steps ) !== $cf_more_expect[2] ) {
		$cf_des_more_ok = false;
	}
	if ( $cf_more_fun ) {
		$cf_more_first = reset( $cf_more_fun->steps );
		if ( false === strpos( (string) $cf_more_first->settings['body'], $cf_more_expect[0] )
			|| false === strpos( (string) $cf_more_first->settings['custom_css'], $cf_more_expect[1] )
			|| false === strpos( (string) $cf_more_first->settings['body'], 'images.unsplash.com' ) ) {
			$cf_des_more_ok = false;
		}
		Checkflow_Repository::delete( $cf_more_new );
	}
}
Checkflow_Repository::flush_cache();
cf_test_assert( 'the other four templates import with their photos, styles and step count', $cf_des_more_ok );

cf_test_assert(
	'every designed template lists only the block editor',
	array( 'block-editor' ) === Checkflow_Portability::template_builders( $cf_des_library['brand-kit-landing'] )
		&& array( 'block-editor' ) === Checkflow_Portability::template_builders( $cf_des_library['wellness-coaching-booking'] )
		&& array( 'block-editor' ) === Checkflow_Portability::template_builders( $cf_des_library['team-workshop-landing'] )
);

$cf_preview_funnel = Checkflow_Portability::preview_funnel( 'brand-kit-landing' );
$cf_preview_step   = $cf_preview_funnel ? $cf_preview_funnel->step( 'landing' ) : null;
$cf_preview_url    = Checkflow_Portability::preview_url( 'brand-kit-landing', 'thankyou' );
$cf_preview_html   = '';
$cf_preview_vars   = array();
foreach ( array( 'resolved', 'funnel', 'step', 'resolving', 'native_checkout', 'native_cart', 'template_preview', 'template_preview_url' ) as $cf_preview_prop ) {
	$cf_preview_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_preview_prop );
	$cf_preview_ref->setAccessible( true );
	$cf_preview_vars[ $cf_preview_prop ] = $cf_preview_ref->getValue();
}
if ( $cf_preview_funnel && $cf_preview_step ) {
	try {
		Checkflow_Resolver::set_preview( $cf_preview_funnel, $cf_preview_step, Checkflow_Portability::preview_url( 'brand-kit-landing', 'landing' ) );
		$cf_preview_html = Checkflow_Steps::render( Checkflow_Resolver::funnel(), Checkflow_Resolver::step() );
	} finally {
		foreach ( $cf_preview_vars as $cf_preview_prop => $cf_preview_value ) {
			$cf_preview_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_preview_prop );
			$cf_preview_ref->setAccessible( true );
			$cf_preview_ref->setValue( null, $cf_preview_value );
		}
	}
}
cf_test_assert(
	'the template preview builds an unsaved funnel and renders its design',
	$cf_preview_funnel && $cf_preview_step && 0 === (int) $cf_preview_funnel->id
		&& false !== strpos( (string) $cf_preview_step->settings['body'], 'cf-brandkit__title' )
		&& false !== strpos( (string) $cf_preview_step->settings['custom_css'], '.cf-brandkit--hero' )
		&& $cf_preview_funnel->step( 'thankyou' )
		&& false !== strpos( (string) $cf_preview_funnel->step( 'thankyou' )->settings['body'], 'cf-brandkit--thanks' )
		&& 'full-no-header-footer' === (string) $cf_preview_funnel->setting( 'page_layout', '' )
		&& false !== strpos( $cf_preview_html, 'cf-brandkit__title' )
		&& false !== strpos( $cf_preview_html, 'images.unsplash.com' )
		&& false !== strpos( $cf_preview_html, 'id="checkflow-form"' ),
	substr( $cf_preview_html, 0, 500 )
);
cf_test_assert(
	'the template preview URL is signed and can pick a step',
	false !== strpos( $cf_preview_url, 'checkflow_template_preview=brand-kit-landing' )
		&& false !== strpos( $cf_preview_url, 'cf_tpl_nonce=' )
		&& false !== strpos( $cf_preview_url, 'template_step=thankyou' ),
	$cf_preview_url
);
$cf_preview_layouts    = Checkflow_Portability::page_layouts();
$cf_preview_url_layout = Checkflow_Portability::preview_url( 'brand-kit-landing', 'thankyou', 'full-no-header' );
$cf_preview_url_bad    = Checkflow_Portability::preview_url( 'brand-kit-landing', 'thankyou', 'not-a-layout' );
cf_test_assert(
	'the template preview offers three full-width page layouts',
	array( 'full', 'full-no-header', 'full-no-header-footer' ) === array_keys( $cf_preview_layouts )
		&& 'Full width' === $cf_preview_layouts['full']
		&& 'Full width without header' === $cf_preview_layouts['full-no-header']
		&& 'Full width without header and footer' === $cf_preview_layouts['full-no-header-footer']
		&& 'full' === Checkflow_Portability::page_layout( 'not-a-layout' )
		&& '' === Checkflow_Portability::page_layout( 'not-a-layout', '' )
		&& false !== strpos( $cf_preview_url_layout, 'template_layout=full-no-header' )
		&& false === strpos( $cf_preview_url_bad, 'template_layout=' ),
	$cf_preview_url_layout
);
$cf_layout_html = array();
foreach ( array_keys( $cf_preview_layouts ) as $cf_layout_key ) {
	$cf_layout_links = array();
	foreach ( $cf_preview_layouts as $cf_layout_link_key => $cf_layout_link_label ) {
		$cf_layout_links[] = array(
			'label'   => $cf_layout_link_label,
			'url'     => Checkflow_Portability::preview_url( 'brand-kit-landing', 'landing', $cf_layout_link_key ),
			'current' => $cf_layout_link_key === $cf_layout_key,
		);
	}
	$cf_layout_html[ $cf_layout_key ] = Checkflow_Steps::template(
		'standalone.php',
		array(
			'html'             => '<p>Layout test</p>',
			'template_preview' => array(
				'label'        => 'Brand kit landing page',
				'links'        => array(),
				'layout'       => $cf_layout_key,
				'layout_links' => $cf_layout_links,
			),
		)
	);
}
cf_test_assert(
	'template preview layouts show or hide the header and footer',
	1 === preg_match( '/<body[^>]*class="[^"]*\bcheckflow-standalone(?![\w-])[^"]*\bcheckflow-template-layout--full(?![\w-])/', $cf_layout_html['full'] )
		&& false !== strpos( $cf_layout_html['full'], '<header class="checkflow-topbar"' )
		&& false !== strpos( $cf_layout_html['full'], '<footer class="checkflow-footer"' )
		&& 1 === preg_match( '/<body[^>]*class="[^"]*\bcheckflow-standalone(?![\w-])[^"]*\bcheckflow-template-layout--full-no-header(?![\w-])/', $cf_layout_html['full-no-header'] )
		&& false === strpos( $cf_layout_html['full-no-header'], '<header class="checkflow-topbar"' )
		&& false !== strpos( $cf_layout_html['full-no-header'], '<footer class="checkflow-footer"' )
		&& 1 === preg_match( '/<body[^>]*class="[^"]*\bcheckflow-standalone(?![\w-])[^"]*\bcheckflow-template-layout--full-no-header-footer(?![\w-])/', $cf_layout_html['full-no-header-footer'] )
		&& false === strpos( $cf_layout_html['full-no-header-footer'], '<header class="checkflow-topbar"' )
		&& false === strpos( $cf_layout_html['full-no-header-footer'], '<footer class="checkflow-footer"' )
		&& false !== strpos( $cf_layout_html['full'], 'Page layout:' )
		&& false !== strpos( $cf_layout_html['full'], 'template_layout=full-no-header-footer' )
		&& false !== strpos( $cf_layout_html['full-no-header'], 'template_layout=full-no-header' ),
	substr( $cf_layout_html['full-no-header'], 0, 500 )
);
$cf_layout_wellness = Checkflow_Portability::preview_funnel( 'wellness-coaching-booking' );
$cf_layout_page     = Checkflow_Steps::template(
	'standalone.php',
	array(
		'html'   => '<p>Funnel page layout test</p>',
		'funnel' => $cf_layout_wellness,
		'step'   => $cf_layout_wellness ? $cf_layout_wellness->step( 'landing' ) : null,
	)
);
cf_test_assert(
	'a funnel page layout hides the header and keeps a plain footer on normal step pages',
	$cf_layout_wellness
		&& 1 === preg_match( '/<body[^>]*class="[^"]*\bcheckflow-standalone(?![\w-])[^"]*\bcheckflow-template-layout--full-no-header(?![\w-])/', $cf_layout_page )
		&& false === strpos( $cf_layout_page, '<header class="checkflow-topbar"' )
		&& false !== strpos( $cf_layout_page, '<footer class="checkflow-footer"' )
		&& false === strpos( $cf_layout_page, 'Template preview' ),
	substr( $cf_layout_page, 0, 500 )
);
wp_set_current_user( 1 );
$_GET = array( 'page' => 'checkflow-templates', 'templates_search' => 'brand kit', 'templates_builder' => 'block-editor' );
ob_start();
Checkflow_Admin::screen_templates();
$cf_des_html = ob_get_clean();
$_GET = array( 'page' => 'checkflow-templates', 'templates_search' => 'brand kit', 'templates_builder' => 'elementor' );
ob_start();
Checkflow_Admin::screen_templates();
$cf_des_html_elementor = ob_get_clean();
wp_set_current_user( 0 );
cf_test_assert(
	'the Templates screen lists a designed template for the block editor and hides it from other builders',
	false !== strpos( $cf_des_html, 'Brand kit landing page' )
		&& false !== strpos( $cf_des_html, 'name="checkflow_template" value="brand-kit-landing"' )
		&& false !== strpos( $cf_des_html, 'Use this template' )
		&& false !== strpos( $cf_des_html, 'name="templates_builder"' )
		&& false !== strpos( $cf_des_html, 'checkflow-builder-badge--block-editor' )
		&& false === strpos( $cf_des_html, 'checkflow-builder-badge--elementor' )
		&& false !== strpos( $cf_des_html, 'checkflow_template_preview=brand-kit-landing' )
		&& false !== strpos( $cf_des_html, '>Preview<' )
		&& false !== strpos( $cf_des_html, 'assets/images/templates/brand-kit-landing.svg' )
		&& false !== strpos( $cf_des_html, 'template_step=thankyou' )
		&& false !== strpos( $cf_des_html, '<dialog class="checkflow-review"' )
		&& false !== strpos( $cf_des_html, 'name="checkflow_draft_name"' )
		&& false === strpos( $cf_des_html_elementor, 'Brand kit landing page' ),
	substr( $cf_des_html, 0, 800 )
);
$_GET = $cf_des_get_before;

// Exercise real registrations, including the WordPress AI Client resolver when present.
// No prompts are sent to a provider.
if ( function_exists( 'wp_get_ability' ) ) {
	$cf_list_tool  = wp_get_ability( 'checkflow/list-templates' );
	$cf_draft_tool = wp_get_ability( 'checkflow/create-draft' );
	cf_test_assert( 'the template abilities are registered', $cf_list_tool && $cf_draft_tool );
	if ( $cf_list_tool && $cf_draft_tool ) {
		$cf_tool_input = array( 'template' => 'wellness-coaching-booking', 'name' => 'Harness coaching' );
		wp_set_current_user( 0 );
		cf_test_assert(
			'guests cannot discover template details or create drafts',
			is_wp_error( $cf_list_tool->execute( array( 'search' => 'brand kit' ) ) )
				&& is_wp_error( $cf_draft_tool->execute( $cf_tool_input ) )
		);
		wp_set_current_user( 1 );
		$cf_all_tools = $cf_list_tool->execute();
		cf_test_assert( 'an empty tool call lists the library', is_array( $cf_all_tools ) && count( $cf_all_tools ) >= 5 );
		cf_test_assert(
			'the draft ability refuses unknown templates and additional publish fields',
			is_wp_error( $cf_draft_tool->execute( array( 'template' => 'no-such-template-186' ) ) )
				&& is_wp_error( $cf_draft_tool->execute( $cf_tool_input + array( 'status' => 'active' ) ) )
		);
		if ( class_exists( 'WP_AI_Client_Ability_Function_Resolver' ) && class_exists( 'WordPress\AiClient\Tools\DTO\FunctionCall' ) ) {
			$cf_resolver = new WP_AI_Client_Ability_Function_Resolver( $cf_list_tool, $cf_draft_tool );
			$cf_call = static function ( $tool, $input ) use ( $cf_resolver ) {
				$function_name = WP_AI_Client_Ability_Function_Resolver::ability_name_to_function_name( $tool->get_name() );
				$call = new WordPress\AiClient\Tools\DTO\FunctionCall( 'cf-tool-test', $function_name, $input );
				return $cf_resolver->execute_ability( $call )->getResponse();
			};
			$cf_matches = $cf_call( $cf_list_tool, array( 'search' => 'wellness' ) );
			$cf_created = $cf_call( $cf_draft_tool, $cf_tool_input );
			cf_test_assert(
				'the WordPress AI Client resolver returns Checkflow template and draft results',
				! empty( $cf_matches[0]['id'] ) && ! empty( $cf_created['editor_url'] )
			);
		} else {
			$cf_matches = $cf_list_tool->execute( array( 'search' => 'wellness' ) );
			$cf_created = $cf_draft_tool->execute( $cf_tool_input );
		}
		cf_test_assert(
			'an agent can find the booking template without receiving settings or form data',
			is_array( $cf_matches ) && 'wellness-coaching-booking' === ( $cf_matches[0]['id'] ?? '' )
				&& array( 'landing', 'thankyou' ) === $cf_matches[0]['steps'] && ! isset( $cf_matches[0]['funnel'] )
		);
		$cf_created_funnel = is_array( $cf_created ) && ! empty( $cf_created['id'] ) ? Checkflow_Repository::get( $cf_created['id'] ) : null;
		cf_test_assert(
			'an agent can create a named draft, receive its editor URL and keep both steps',
			$cf_created_funnel && 'draft' === $cf_created_funnel->status && 'Harness coaching' === $cf_created_funnel->name
				&& 2 === count( $cf_created_funnel->steps ) && false !== strpos( $cf_created['editor_url'], 'view=edit' ),
			wp_json_encode( $cf_created )
		);
		if ( $cf_created_funnel ) {
			Checkflow_Repository::delete( $cf_created_funnel->id );
		}
	}
}
wp_set_current_user( $cf_des_user_before );

// ---------------------------------------------------------------------------
// 107. Template preview forms are inert on the server: the nonce and
// capability guard, silent refusal, 405 on POST, inert form action, and no
// funnel created or changed.
// ---------------------------------------------------------------------------
$cf_prev_get_before    = $_GET;
$cf_prev_post_before   = $_POST;
$cf_prev_req_before    = $_REQUEST;
$cf_prev_method_before = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null;
$cf_prev_user_before   = get_current_user_id();
$cf_prev_id            = 'brand-kit-landing';
$cf_prev_count         = count( Checkflow_Repository::all() );
$cf_prev_funnel        = Checkflow_Portability::preview_funnel( $cf_prev_id );
cf_test_eq( 'building a template preview does not create a funnel', count( Checkflow_Repository::all() ), $cf_prev_count );
cf_test_assert( 'the preview funnel stays unsaved', $cf_prev_funnel && 0 === (int) $cf_prev_funnel->id, $cf_prev_funnel ? (string) $cf_prev_funnel->id : 'missing' );
$cf_prev_real = Checkflow_Repository::get_by_slug( $cf_prev_id );
$cf_prev_real_id = $cf_prev_real ? (int) $cf_prev_real->id : 0;
if ( ! $cf_prev_real_id ) {
	$cf_prev_real_id = Checkflow_Repository::save( array( 'name' => 'Real brand kit funnel', 'slug' => $cf_prev_id, 'status' => 'active', 'settings' => array() ) );
	Checkflow_Repository::save_steps(
		$cf_prev_real_id,
		array(
			array( 'key' => 'landing', 'type' => 'custom', 'title' => 'Landing', 'settings' => array( 'body' => '<p>Real funnel landing</p>' ), 'variants' => array() ),
			array( 'key' => 'thankyou', 'type' => 'custom', 'title' => 'Thanks', 'settings' => array( 'body' => '<p>Real funnel thanks</p>' ), 'variants' => array() ),
		)
	);
}
wp_set_current_user( 1 );
$cf_prev_nonce = wp_create_nonce( 'checkflow_template_preview_' . $cf_prev_id );
$cf_prev_url   = Checkflow_Portability::preview_url( $cf_prev_id, 'landing' );
$cf_prev_query = array();
parse_str( (string) wp_parse_url( $cf_prev_url, PHP_URL_QUERY ), $cf_prev_query );

cf_test_assert(
	'the preview guard accepts a signed link for a manager and refuses a bad nonce',
	Checkflow_Router::template_preview_allowed( $cf_prev_id, $cf_prev_nonce )
		&& ! Checkflow_Router::template_preview_allowed( $cf_prev_id, 'not-a-nonce' ),
	$cf_prev_nonce
);
wp_set_current_user( 0 );
cf_test_assert( 'the preview guard refuses a user without manage_woocommerce', ! Checkflow_Router::template_preview_allowed( $cf_prev_id, $cf_prev_nonce ) );
$_GET = $cf_prev_query;
ob_start();
Checkflow_Router::maybe_render_template_preview();
$cf_prev_cap_html = ob_get_clean();
wp_set_current_user( 1 );
cf_test_eq( 'the preview handler outputs nothing without the capability', $cf_prev_cap_html, '' );

$_GET                 = $cf_prev_query;
$_GET['cf_tpl_nonce'] = 'not-a-nonce';
ob_start();
Checkflow_Router::maybe_render_template_preview();
$cf_prev_bad_html = ob_get_clean();
cf_test_eq( 'the preview handler outputs nothing for a bad nonce', $cf_prev_bad_html, '' );

$cf_prev_action = Checkflow_Portability::preview_url( $cf_prev_id, 'landing' );
$cf_prev_step   = $cf_prev_funnel ? $cf_prev_funnel->step( 'landing' ) : null;
$cf_prev_form   = '';
$cf_prev_vars   = array();
foreach ( array( 'resolved', 'funnel', 'step', 'resolving', 'native_checkout', 'native_cart', 'template_preview', 'template_preview_url' ) as $cf_prev_prop ) {
	$cf_prev_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_prev_prop );
	$cf_prev_ref->setAccessible( true );
	$cf_prev_vars[ $cf_prev_prop ] = $cf_prev_ref->getValue();
}
if ( $cf_prev_funnel && $cf_prev_step ) {
	try {
		Checkflow_Resolver::set_preview( $cf_prev_funnel, $cf_prev_step, $cf_prev_action );
		$cf_prev_form = Checkflow_Steps::render( Checkflow_Resolver::funnel(), Checkflow_Resolver::step() );
	} finally {
		foreach ( $cf_prev_vars as $cf_prev_prop => $cf_prev_value ) {
			$cf_prev_ref = new ReflectionProperty( 'Checkflow_Resolver', $cf_prev_prop );
			$cf_prev_ref->setAccessible( true );
			$cf_prev_ref->setValue( null, $cf_prev_value );
		}
	}
}
$cf_prev_form_tag = array();
if ( preg_match( '/<form[^>]*\bid="checkflow-form"[^>]*>/', html_entity_decode( (string) $cf_prev_form ), $cf_prev_form_tag ) ) {
	$cf_prev_form_tag = $cf_prev_form_tag[0];
}
$cf_prev_form_action = '';
if ( preg_match( '/\baction="([^"]*)"/', (string) $cf_prev_form_tag, $cf_prev_action_match ) ) {
	$cf_prev_form_action = html_entity_decode( $cf_prev_action_match[1] );
}
cf_test_assert(
	'a preview form posts to its signed preview URL, even when a real funnel uses the same slug',
	'' !== $cf_prev_form_action
		&& $cf_prev_form_action === $cf_prev_action
		&& false !== strpos( $cf_prev_form_action, 'checkflow_template_preview=' . $cf_prev_id )
		&& false !== strpos( $cf_prev_form_action, 'cf_tpl_nonce=' )
		&& false === strpos( $cf_prev_form_action, '/checkflow/' . $cf_prev_id )
		&& false === strpos( $cf_prev_form_action, 'template_step=thankyou' ),
	$cf_prev_form_tag
);

$cf_prev_creator          = Checkflow_Portability::preview_funnel( 'creator-course-checkout' );
$cf_prev_cart             = $cf_prev_creator ? $cf_prev_creator->step( 'cart' ) : null;
$cf_prev_checkout         = $cf_prev_creator ? $cf_prev_creator->step( 'checkout' ) : null;
$cf_prev_render_progress  = function ( $funnel, $step, $url ) {
	$vars = array();
	foreach ( array( 'resolved', 'funnel', 'step', 'resolving', 'native_checkout', 'native_cart', 'template_preview', 'template_preview_url' ) as $prop ) {
		$ref = new ReflectionProperty( 'Checkflow_Resolver', $prop );
		$ref->setAccessible( true );
		$vars[ $prop ] = $ref->getValue();
	}
	try {
		Checkflow_Resolver::set_preview( $funnel, $step, $url );
		return Checkflow_Steps::progress( $funnel, $step );
	} finally {
		foreach ( $vars as $prop => $value ) {
			$ref = new ReflectionProperty( 'Checkflow_Resolver', $prop );
			$ref->setAccessible( true );
			$ref->setValue( null, $value );
		}
	}
};
$cf_prev_bar_cart     = ( $cf_prev_creator && $cf_prev_cart ) ? $cf_prev_render_progress( $cf_prev_creator, $cf_prev_cart, Checkflow_Portability::preview_url( 'creator-course-checkout', 'cart', 'full' ) ) : '';
$cf_prev_bar_checkout = ( $cf_prev_creator && $cf_prev_checkout ) ? $cf_prev_render_progress( $cf_prev_creator, $cf_prev_checkout, Checkflow_Portability::preview_url( 'creator-course-checkout', 'checkout', 'full' ) ) : '';
cf_test_assert(
	'a template preview progress marks only the first step current with a 0% bar',
	1 === substr_count( $cf_prev_bar_cart, 'class="is-current"' )
		&& false === strpos( $cf_prev_bar_cart, 'is-complete' )
		&& false !== strpos( $cf_prev_bar_cart, 'width:0%' )
		&& false !== strpos( $cf_prev_bar_cart, 'aria-current="step"' )
		&& false === strpos( $cf_prev_bar_cart, '<a href=' )
		&& false === strpos( $cf_prev_bar_cart, '/checkflow/creator-course-checkout' ),
	$cf_prev_bar_cart
);
cf_test_assert(
	'a completed preview progress step links to its signed preview URL',
	false !== strpos( $cf_prev_bar_checkout, 'class="is-complete"' )
		&& false !== strpos( $cf_prev_bar_checkout, 'template_step=cart' )
		&& false !== strpos( $cf_prev_bar_checkout, 'checkflow_template_preview=creator-course-checkout' )
		&& false !== strpos( $cf_prev_bar_checkout, 'cf_tpl_nonce=' )
		&& false !== strpos( $cf_prev_bar_checkout, 'width:25%' )
		&& false === strpos( $cf_prev_bar_checkout, '/checkflow/creator-course-checkout' ),
	$cf_prev_bar_checkout
);

$cf_prev_render_step = function ( $funnel, $step, $url ) {
	$vars = array();
	foreach ( array( 'resolved', 'funnel', 'step', 'resolving', 'native_checkout', 'native_cart', 'template_preview', 'template_preview_url' ) as $prop ) {
		$ref = new ReflectionProperty( 'Checkflow_Resolver', $prop );
		$ref->setAccessible( true );
		$vars[ $prop ] = $ref->getValue();
	}
	try {
		Checkflow_Resolver::set_preview( $funnel, $step, $url );
		return Checkflow_Steps::render( $funnel, $step );
	} finally {
		foreach ( $vars as $prop => $value ) {
			$ref = new ReflectionProperty( 'Checkflow_Resolver', $prop );
			$ref->setAccessible( true );
			$ref->setValue( null, $value );
		}
	}
};
$cf_prev_cart_html     = '';
$cf_prev_checkout_html = '';
$cf_prev_thanks_html   = '';
$cf_prev_upsell_html   = '';
if ( $cf_prev_creator && $cf_prev_cart && $cf_prev_checkout ) {
	$cf_prev_cart_html     = $cf_prev_render_step( $cf_prev_creator, $cf_prev_cart, Checkflow_Portability::preview_url( 'creator-course-checkout', 'cart', 'full' ) );
	$cf_prev_checkout_html = $cf_prev_render_step( $cf_prev_creator, $cf_prev_checkout, Checkflow_Portability::preview_url( 'creator-course-checkout', 'checkout', 'full' ) );
	$cf_prev_thanks         = $cf_prev_creator->step( 'thankyou' );
	$cf_prev_upsell         = $cf_prev_creator->step( 'upsell' );
	if ( $cf_prev_thanks ) {
		$cf_prev_thanks_html = $cf_prev_render_step( $cf_prev_creator, $cf_prev_thanks, Checkflow_Portability::preview_url( 'creator-course-checkout', 'thankyou', 'full' ) );
	}
	if ( $cf_prev_upsell ) {
		$cf_prev_upsell_html = $cf_prev_render_step( $cf_prev_creator, $cf_prev_upsell, Checkflow_Portability::preview_url( 'creator-course-checkout', 'upsell', 'full' ) );
	}
}
cf_test_assert(
	'template preview cart and checkout show dummy cart items and an order bump',
	false !== strpos( $cf_prev_cart_html, 'Sample product' )
		&& false !== strpos( $cf_prev_cart_html, 'Sample add-on' )
		&& false !== strpos( $cf_prev_cart_html, 'template_step=checkout' )
		&& false !== strpos( $cf_prev_checkout_html, 'checkflow-bump' )
		&& false !== strpos( $cf_prev_checkout_html, 'Course workbook bundle' )
		&& false !== strpos( $cf_prev_checkout_html, 'data-checkflow-bump-total="19"' )
		&& false !== strpos( $cf_prev_checkout_html, 'template_step=thankyou' ),
	substr( $cf_prev_checkout_html, 0, 500 )
);
cf_test_assert(
	'template preview thank-you and upsell steps show a sample order and dummy offer',
	false !== strpos( $cf_prev_thanks_html, 'Sample order #PREVIEW-1001' )
		&& false !== strpos( $cf_prev_thanks_html, 'Dummy data' )
		&& false !== strpos( $cf_prev_thanks_html, 'template_step=upsell' )
		&& false !== strpos( $cf_prev_upsell_html, 'One private coaching call' )
		&& false !== strpos( $cf_prev_upsell_html, 'template_step=downsell' ),
	substr( $cf_prev_upsell_html, 0, 500 )
);

$cf_prev_die_filter = function () {
	return function ( $message, $title = '', $args = array() ) {
		throw new Cf_Test_Die( is_wp_error( $message ) ? $message->get_error_message() : wp_strip_all_tags( (string) $message ) );
	};
};
$cf_prev_mail_count = 0;
$cf_prev_mail_cb    = function () use ( &$cf_prev_mail_count ) {
	$cf_prev_mail_count++;
	return true;
};
add_filter( 'wp_die_handler', $cf_prev_die_filter );
add_filter( 'pre_wp_mail', $cf_prev_mail_cb, 10, 2 );
$_GET                     = $cf_prev_query;
$_POST                    = array( 'cf_from' => 'landing', 'email' => 'preview@example.com', '_cf_token' => 'abc', '_cf_nonce' => 'bad', '_cf_hp' => '' );
$_REQUEST                 = array_merge( $_GET, $_POST );
$_SERVER['REQUEST_METHOD'] = 'POST';
$cf_prev_post_die  = '';
$cf_prev_post_html = '';
ob_start();
try {
	Checkflow_Router::maybe_render_template_preview();
} catch ( Cf_Test_Die $cf_prev_ex ) {
	$cf_prev_post_die = $cf_prev_ex->getMessage();
}
$cf_prev_post_html = ob_get_clean();
remove_filter( 'wp_die_handler', $cf_prev_die_filter );
remove_filter( 'pre_wp_mail', $cf_prev_mail_cb, 10 );
cf_test_assert(
	'a POST to a signed template preview is refused before it renders',
	'' !== $cf_prev_post_die && false !== stripos( $cf_prev_post_die, 'do not submit' ) && '' === $cf_prev_post_html,
	$cf_prev_post_die
);
cf_test_eq( 'a refused preview POST sends no mail', $cf_prev_mail_count, 0 );
cf_test_eq( 'a refused preview POST creates no funnel', count( Checkflow_Repository::all() ), $cf_prev_count + ( $cf_prev_real ? 0 : 1 ) );
$cf_prev_real_after = Checkflow_Repository::get_by_slug( $cf_prev_id );
$cf_prev_real_step  = $cf_prev_real_after ? $cf_prev_real_after->step( 'landing' ) : null;
cf_test_assert(
	'a refused preview POST leaves the real funnel step unchanged',
	$cf_prev_real_after && (int) $cf_prev_real_after->id === $cf_prev_real_id
		&& $cf_prev_real_step
		&& false !== strpos( (string) $cf_prev_real_step->settings['body'], 'Real funnel landing' ),
	$cf_prev_real_step ? (string) $cf_prev_real_step->settings['body'] : 'missing'
);

cf_test_assert(
	'the early template preview guard runs on plugins_loaded before WooCommerce wp_loaded handlers',
	1 === has_action( 'plugins_loaded', array( 'Checkflow_Router', 'guard_template_preview_post' ) ),
	var_export( has_action( 'plugins_loaded', array( 'Checkflow_Router', 'guard_template_preview_post' ) ), true )
);
$cf_prev_guard_call = function ( $get, $method ) {
	$_GET                      = $get;
	$_POST                     = array( 'add-to-cart' => '1' );
	$_REQUEST                  = array_merge( $_GET, $_POST );
	$_SERVER['REQUEST_METHOD'] = $method;
	$result                    = array( 'html' => '', 'threw' => false, 'message' => '' );
	ob_start();
	try {
		Checkflow_Router::guard_template_preview_post();
	} catch ( Cf_Test_Die $die ) {
		$result['threw']   = true;
		$result['message'] = $die->getMessage();
	}
	$result['html'] = ob_get_clean();
	return $result;
};
wp_set_current_user( 0 );
add_filter( 'wp_die_handler', $cf_prev_die_filter );
$cf_prev_early_post  = $cf_prev_guard_call( $cf_prev_query, 'POST' );
$cf_prev_early_bad   = $cf_prev_guard_call( array( 'checkflow_template_preview' => $cf_prev_id ), 'POST' );
$cf_prev_early_get   = $cf_prev_guard_call( $cf_prev_query, 'GET' );
$cf_prev_early_plain = $cf_prev_guard_call( array( 'foo' => 'bar' ), 'POST' );
remove_filter( 'wp_die_handler', $cf_prev_die_filter );
cf_test_assert(
	'the early preview guard refuses a preview POST before a user is set',
	$cf_prev_early_post['threw'] && false !== stripos( $cf_prev_early_post['message'], 'do not submit' ) && '' === $cf_prev_early_post['html'],
	wp_json_encode( $cf_prev_early_post )
);
cf_test_assert(
	'the early preview guard refuses a preview POST even without a nonce',
	$cf_prev_early_bad['threw'] && false !== stripos( $cf_prev_early_bad['message'], 'do not submit' ) && '' === $cf_prev_early_bad['html'],
	wp_json_encode( $cf_prev_early_bad )
);
cf_test_assert(
	'the early preview guard lets a preview GET and a normal POST pass',
	! $cf_prev_early_get['threw'] && '' === $cf_prev_early_get['html']
		&& ! $cf_prev_early_plain['threw'] && '' === $cf_prev_early_plain['html'],
	wp_json_encode( array( $cf_prev_early_get, $cf_prev_early_plain ) )
);

$_GET     = $cf_prev_get_before;
$_POST    = $cf_prev_post_before;
$_REQUEST = $cf_prev_req_before;
if ( null === $cf_prev_method_before ) {
	unset( $_SERVER['REQUEST_METHOD'] );
} else {
	$_SERVER['REQUEST_METHOD'] = $cf_prev_method_before;
}
wp_set_current_user( $cf_prev_user_before );
if ( ! $cf_prev_real && $cf_prev_real_id ) {
	Checkflow_Repository::delete( $cf_prev_real_id );
}
Checkflow_Repository::flush_cache();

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
