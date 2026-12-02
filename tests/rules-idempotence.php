<?php
/**
 * Standalone proof that saving a funnel stores each rule once.
 *
 * This script stubs the few WordPress functions the rule parser touches so the
 * editor round trip can be exercised without a database. The same case also
 * lives in tests/harness.php for a real WordPress request.
 *
 * Run with: php tests/rules-idempotence.php
 *
 * @package Checkflow
 */

// phpcs:disable

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

function sanitize_key( $key ) {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
}
function sanitize_text_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}
function wp_json_encode( $value ) {
	return json_encode( $value );
}
function __( $text, $domain = null ) {
	return $text;
}

require dirname( __DIR__ ) . '/includes/class-conditions.php';
require dirname( __DIR__ ) . '/includes/class-admin.php';

$failures = array();

function cf_check( $label, $ok, $detail = '' ) {
	global $failures;
	if ( ! $ok ) {
		$failures[] = $label . ( $detail ? ' — ' . $detail : '' );
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $detail ? '' : ' — ' . $detail ) . "\n";
}

function cf_method( $name ) {
	$method = new ReflectionMethod( 'Checkflow_Admin', $name );
	if ( method_exists( $method, 'setAccessible' ) ) {
		$method->setAccessible( true );
	}
	return $method;
}

$to_rows    = cf_method( 'rules_to_rows' );
$remainder  = cf_method( 'rules_remainder' );
$json_text  = cf_method( 'json_text' );
$gateways   = cf_method( 'parse_gateway_rules' );
$conditions = cf_method( 'parse_step_conditions' );

/**
 * Call a protected parser that takes an error collector by reference.
 */
function cf_parse( ReflectionMethod $method, $row, $type = '' ) {
	$errors = array();
	$args   = 'checkflow' === $method->class ? array() : array();
	if ( '' === $type ) {
		$args = array( $row, &$errors );
	} else {
		$args = array( $row, $type, &$errors );
	}
	$result = $method->invokeArgs( null, $args );
	return array( $result, $errors );
}

/**
 * Render the editor post exactly as the browser would submit it.
 */
function cf_editor_post( array $stored ) {
	$to_rows   = cf_method( 'rules_to_rows' );
	$remainder = cf_method( 'rules_remainder' );
	$json_text = cf_method( 'json_text' );

	return array(
		'payment_rows'    => $to_rows->invoke( null, $stored['payment_rules'], true ),
		'shipping_rows'   => $to_rows->invoke( null, $stored['shipping_rules'], true ),
		'step_conditions' => $to_rows->invoke( null, $stored['conditions'], false ),
		'payment_rules'   => $json_text->invoke( null, $remainder->invoke( null, $stored['payment_rules'], true ) ),
		'shipping_rules'  => $json_text->invoke( null, $remainder->invoke( null, $stored['shipping_rules'], true ) ),
		'conditions'      => $json_text->invoke( null, $remainder->invoke( null, $stored['conditions'], false ) ),
	);
}

$stored = array(
	'payment_rules'  => array(),
	'shipping_rules' => array(),
	'conditions'     => array(),
);
$shapes = array();

for ( $save = 1; $save <= 3; $save++ ) {
	$post = cf_editor_post( $stored );

	if ( 1 === $save ) {
		$post['payment_rows']    = array( array( 'source' => 'cart.total', 'operator' => 'gte', 'value' => '100', 'targets' => 'cod', 'action' => 'hide' ) );
		$post['shipping_rows']   = array( array( 'source' => 'customer.country', 'operator' => 'is', 'value' => 'US', 'targets' => 'flat_rate:3', 'action' => 'allow' ) );
		$post['step_conditions'] = array( array( 'source' => 'cart.count', 'operator' => 'gte', 'value' => '2' ) );
	}

	list( $stored['payment_rules'] )  = cf_parse( $gateways, $post, 'payment' );
	list( $stored['shipping_rules'] ) = cf_parse( $gateways, $post, 'shipping' );
	list( $stored['conditions'] )     = cf_parse( $conditions, $post );

	$shapes[ $save ] = array(
		'payment'  => count( $stored['payment_rules'] ),
		'shipping' => count( $stored['shipping_rules'] ),
		'steps'    => isset( $stored['conditions']['all'] ) ? count( $stored['conditions']['all'] ) : 0,
		'json'     => wp_json_encode( $stored ),
	);
	echo "save {$save}: payment={$shapes[ $save ]['payment']} shipping={$shapes[ $save ]['shipping']} steps={$shapes[ $save ]['steps']}\n";
}

cf_check( 'one payment rule after every save', 1 === $shapes[3]['payment'], 'count=' . $shapes[3]['payment'] );
cf_check( 'one shipping rule after every save', 1 === $shapes[3]['shipping'], 'count=' . $shapes[3]['shipping'] );
cf_check( 'one step condition after every save', 1 === $shapes[3]['steps'], 'count=' . $shapes[3]['steps'] );
cf_check(
	'stored rules are byte-identical between saves',
	$shapes[1] === $shapes[2] && $shapes[2] === $shapes[3],
	'save1=' . $shapes[1]['json'] . ' save3=' . $shapes[3]['json']
);

$emptied = cf_method( 'rules_remainder' );
cf_check(
	'the JSON box no longer repeats builder rows',
	array() === $emptied->invoke( null, $stored['payment_rules'], true ),
	'json=' . wp_json_encode( $emptied->invoke( null, $stored['payment_rules'], true ) )
);

// A store written before the fix already holds the same rule three times.
$entry = array(
	'rules' => array( 'all' => array( array( 'source' => 'cart.total', 'operator' => 'gte', 'value' => 100 ) ) ),
	'hide'  => array( 'cod' ),
);
$legacy_post = array(
	'payment_rows'  => array(),
	'payment_rules' => wp_json_encode( array( $entry, $entry, $entry ) ),
);
list( $collapsed ) = cf_parse( $gateways, $legacy_post, 'payment' );
cf_check( 'duplicated rules already stored collapse to one on save', 1 === count( $collapsed ), 'count=' . count( $collapsed ) );

$legacy_step = array(
	'step_conditions' => array(),
	'conditions'      => wp_json_encode( array( 'all' => array( array( 'source' => 'cart.count', 'operator' => 'gte', 'value' => 2 ), array( 'source' => 'cart.count', 'operator' => 'gte', 'value' => 2 ) ) ) ),
);
list( $collapsed_steps ) = cf_parse( $conditions, $legacy_step );
$collapsed_count = isset( $collapsed_steps['all'] ) ? count( $collapsed_steps['all'] ) : 0;
cf_check( 'duplicated step conditions collapse to one on save', 1 === $collapsed_count, 'count=' . $collapsed_count );

// A hand-written gateway entry with two rules must not be truncated.
$manual = array(
	'rules' => array( 'all' => array( array( 'source' => 'cart.total', 'operator' => 'gte', 'value' => 50 ), array( 'source' => 'customer.country', 'operator' => 'is', 'value' => 'US' ) ) ),
	'hide'  => array( 'cod' ),
);
$manual_post = array(
	'payment_rows'  => array(),
	'payment_rules' => wp_json_encode( array( $manual ) ),
);
list( $manual_stored ) = cf_parse( $gateways, $manual_post, 'payment' );
cf_check( 'a hand-written multi-rule entry is kept once', 1 === count( $manual_stored ), 'count=' . count( $manual_stored ) );
cf_check( 'a hand-written multi-rule entry stays in the JSON box', 1 === count( $emptied->invoke( null, $manual_stored, true ) ) );

echo $failures ? "\n" . count( $failures ) . " failed\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
