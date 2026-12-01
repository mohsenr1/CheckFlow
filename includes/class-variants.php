<?php
/**
 * A/B variant assignment with sticky visitors.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Assigns visitors to step variants and remembers the choice.
 */
class Checkflow_Variants {

	/** @var array<int,int> step id => variant id */
	protected static $assignments = null;

	/** @var array<int,Checkflow_Variant|null> */
	protected static $resolved = array();

	/**
	 * Variant shown for a step in this request.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return Checkflow_Variant
	 */
	public static function for_step( $step ) {
		$hash = spl_object_hash( $step ) . ':' . $step->id;
		if ( array_key_exists( $hash, self::$resolved ) ) {
			return self::$resolved[ $hash ];
		}

		$preview = self::preview_variant( $step );
		if ( $preview ) {
			self::$resolved[ $hash ] = $preview;
			return $preview;
		}

		$assignments = self::assignments();
		if ( $step->id && isset( $assignments[ $step->id ] ) ) {
			foreach ( $step->variants() as $variant ) {
				if ( $variant->id === (int) $assignments[ $step->id ] ) {
					self::$resolved[ $hash ] = $variant;
					return $variant;
				}
			}
		}

		$variant = self::pick( $step->variants() );
		if ( $variant && $step->id && $variant->id ) {
			self::store( $step, $variant );
		}
		self::$resolved[ $hash ] = $variant;
		return $variant;
	}

	/**
	 * Weighted random variant.
	 *
	 * @param Checkflow_Variant[] $variants Variants.
	 * @return Checkflow_Variant|null
	 */
	public static function pick( $variants ) {
		if ( empty( $variants ) ) {
			return null;
		}
		$total = 0;
		foreach ( $variants as $variant ) {
			$total += max( 0, (int) $variant->weight );
		}
		if ( $total <= 0 ) {
			return $variants[ array_rand( $variants ) ];
		}
		$roll    = wp_rand( 1, $total );
		$current = 0;
		foreach ( $variants as $variant ) {
			$current += max( 0, (int) $variant->weight );
			if ( $roll <= $current ) {
				return $variant;
			}
		}
		return end( $variants );
	}

	/**
	 * Variant forced by an authenticated preview link.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return Checkflow_Variant|null
	 */
	public static function preview_variant( $step ) {
		if ( empty( $_GET['cf_variant'] ) || ! checkflow_is_preview_request() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return null;
		}
		$id = (int) $_GET['cf_variant']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		foreach ( $step->variants() as $variant ) {
			if ( $variant->id === $id ) {
				return $variant;
			}
		}
		return null;
	}

	/**
	 * Visitor assignments keyed by step id.
	 *
	 * @return array<int,int>
	 */
	public static function assignments() {
		if ( null !== self::$assignments ) {
			return self::$assignments;
		}
		self::$assignments = array();
		global $wpdb;
		$table = Checkflow_Schema::table( 'visitors' );
		$sid   = checkflow_sid();
		$row   = $wpdb->get_var( $wpdb->prepare( "SELECT assignments FROM {$table} WHERE session_id = %s", $sid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $row ) {
			$decoded = checkflow_json_decode( $row );
			foreach ( $decoded as $step_id => $variant_id ) {
				self::$assignments[ (int) $step_id ] = (int) $variant_id;
			}
		}
		return self::$assignments;
	}

	/**
	 * Persist the assignment for this visitor.
	 *
	 * @param Checkflow_Step    $step    Step.
	 * @param Checkflow_Variant $variant Variant.
	 * @return void
	 */
	protected static function store( $step, $variant ) {
		self::$assignments[ $step->id ] = $variant->id;
		$funnel                         = $step->funnel;

		global $wpdb;
		$table = Checkflow_Schema::table( 'visitors' );
		$sid   = checkflow_sid();
		$now   = current_time( 'mysql' );
		$data  = wp_json_encode( self::$assignments );

		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE session_id = %s", $sid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $exists ) {
			$wpdb->update(
				$table,
				array(
					'assignments' => $data,
					'user_id'     => get_current_user_id(),
					'funnel_id'   => $funnel ? $funnel->id : 0,
					'last_seen'   => $now,
				),
				array( 'id' => (int) $exists ),
				array( '%s', '%d', '%d', '%s' ),
				array( '%d' )
			);
			return;
		}

		$wpdb->insert(
			$table,
			array(
				'session_id'  => $sid,
				'user_id'     => get_current_user_id(),
				'funnel_id'   => $funnel ? $funnel->id : 0,
				'assignments' => $data,
				'first_seen'  => $now,
				'last_seen'   => $now,
			),
			array( '%s', '%d', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Preview URL for a variant.
	 *
	 * @param Checkflow_Step    $step    Step.
	 * @param Checkflow_Variant $variant Variant.
	 * @return string
	 */
	public static function preview_url( $step, $variant ) {
		return $step->url(
			array(
				'cf_preview' => 1,
				'cf_variant' => $variant->id,
			)
		);
	}
}
