<?php
/**
 * List funnels that still hold the unused `flow_layout` setting, and clear it.
 *
 * `flow_layout` stored the flow diagram's card positions. The diagram now lays
 * its cards out from the journey order and ignores the setting, so a funnel
 * that still holds one only carries dead data. This script names those funnels,
 * prints the value it would remove, and, with `apply`, removes the key from
 * each funnel's settings. No other setting is touched, and a funnel without the
 * key is left alone.
 *
 * Every value is printed before the first write, so the output alone is enough
 * to put the setting back.
 *
 * Run it with WP-CLI from the site root:
 *
 *     wp eval-file bin/clear-flow-layout.php            # list only, no writes
 *     wp eval-file bin/clear-flow-layout.php apply      # list, then clear
 *
 * WP-CLI 3 also takes `-- --apply`. The bare `apply` works on every version.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Print one line, through WP-CLI when it is there.
 *
 * @param string $line Text to print.
 * @return void
 */
$checkflow_say = static function ( $line ) {
	if ( class_exists( 'WP_CLI' ) ) {
		WP_CLI::log( $line );
		return;
	}
	echo $line . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text for a terminal or a plain-text response.
};

if ( ! class_exists( 'Checkflow_Repository' ) ) {
	$checkflow_say( 'Checkflow is not active on this site.' );
	return;
}

$checkflow_args  = isset( $args ) && is_array( $args ) ? $args : array();
$checkflow_apply = in_array( '--apply', $checkflow_args, true ) || in_array( 'apply', $checkflow_args, true );

$checkflow_found = array();

foreach ( Checkflow_Repository::all() as $checkflow_funnel ) {
	$checkflow_settings = is_array( $checkflow_funnel->settings ) ? $checkflow_funnel->settings : array();
	if ( ! array_key_exists( 'flow_layout', $checkflow_settings ) ) {
		continue;
	}
	$checkflow_found[] = array(
		'funnel' => $checkflow_funnel,
		'value'  => $checkflow_settings['flow_layout'],
	);
}

if ( ! $checkflow_found ) {
	$checkflow_say( 'No funnel holds a flow_layout setting. Nothing to do.' );
	return;
}

$checkflow_say( sprintf( '%d funnel(s) hold a flow_layout setting:', count( $checkflow_found ) ) );

// Print every value before the first write, so a cleared run can be undone
// from this output alone.
foreach ( $checkflow_found as $checkflow_hit ) {
	$checkflow_funnel = $checkflow_hit['funnel'];
	$checkflow_json   = wp_json_encode( $checkflow_hit['value'] );
	$checkflow_say(
		sprintf(
			'  #%d  %s (%s) — %s bytes',
			$checkflow_funnel->id,
			$checkflow_funnel->name,
			$checkflow_funnel->status,
			number_format( strlen( (string) $checkflow_json ) )
		)
	);
	$checkflow_say( '      flow_layout = ' . $checkflow_json );
}

if ( ! $checkflow_apply ) {
	$checkflow_say( 'No change made. Run the same command with --apply to clear the setting.' );
	return;
}

$checkflow_cleared = 0;
foreach ( $checkflow_found as $checkflow_hit ) {
	$checkflow_settings = is_array( $checkflow_hit['funnel']->settings ) ? $checkflow_hit['funnel']->settings : array();
	unset( $checkflow_settings['flow_layout'] );
	Checkflow_Repository::update_settings( $checkflow_hit['funnel']->id, $checkflow_settings );
	$checkflow_cleared++;
}

$checkflow_say(
	sprintf( 'Cleared flow_layout from %d funnel(s). Every other setting was kept.', $checkflow_cleared )
);
