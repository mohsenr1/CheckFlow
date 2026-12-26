<?php
/**
 * A/B variant assignment with sticky visitors.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Checkflow stores its data in custom tables created by Checkflow_Schema.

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
	 * @return Checkflow_Variant|null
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

		// A WordPress preview of a variant's own builder page shows that
		// variant's settings, not a new random assignment.
		if ( is_preview() && is_singular() ) {
			$preview_page = (int) get_queried_object_id();
			if ( $preview_page && $preview_page !== (int) $step->page_id ) {
				foreach ( $step->variants() as $variant ) {
					if ( ! empty( $variant->settings['page_id'] ) && (int) $variant->settings['page_id'] === $preview_page ) {
						self::$resolved[ $hash ] = $variant;
						return $variant;
					}
				}
			}
		}

		$assignments    = self::assignments();
		$has_assignment = $step->id && isset( $assignments[ $step->id ] );
		if ( $has_assignment ) {
			foreach ( $step->variants() as $variant ) {
				if ( $variant->id === (int) $assignments[ $step->id ] && self::is_scheduled_in( $variant ) ) {
					self::$resolved[ $hash ] = $variant;
					return $variant;
				}
			}
		} else {
			// The auto-stop winner goes only to a visitor with no assignment
			// yet, so a shopper who already saw the control cannot flip
			// mid-session. It is stored like any other pick, so the visitors
			// it is served to keep it when they return.
			$winner = self::auto_stop_winner( $step );
			if ( $winner ) {
				self::store( $step, $winner );
				self::$resolved[ $hash ] = $winner;
				return $winner;
			}
		}

		// A variant outside its window takes no new visitors. When every variant
		// is closed the step falls back to its default content.
		$variant = self::pick( array_values( array_filter( $step->variants(), array( __CLASS__, 'is_scheduled_in' ) ) ) );
		if ( $variant && $step->id && $variant->id ) {
			self::store( $step, $variant );
		}
		self::$resolved[ $hash ] = $variant;
		return $variant;
	}

	/**
	 * Winner an experiment can serve once it is conclusive, or null.
	 *
	 * A winning variant whose own window has closed takes no new visitors, so
	 * the weighted assignment keeps the step on its open variants instead.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return Checkflow_Variant|null
	 */
	protected static function auto_stop_winner( $step ) {
		// Stats::auto_stop() refuses a single-variant step too, but only
		// after querying its report; the in-memory check skips that query.
		if ( empty( $step->settings['variant_autostop'] ) || ! $step->id || count( $step->variants() ) < 2 ) {
			return null;
		}
		$winner = Checkflow_Stats::auto_stop( $step );
		if ( ! $winner || ! self::is_scheduled_in( $winner ) ) {
			return null;
		}
		return $winner;
	}

	/**
	 * Whether a variant is inside its scheduled window.
	 *
	 * Windows are stored as UTC datetimes (`Y-m-d H:i:s`) in the variant
	 * settings, so they compare against `time()` without site-timezone drift.
	 *
	 * @param Checkflow_Variant $variant Variant.
	 * @return bool
	 */
	public static function is_scheduled_in( $variant ) {
		$settings = isset( $variant->settings ) && is_array( $variant->settings ) ? $variant->settings : array();
		$now      = time();
		if ( ! empty( $settings['schedule_start'] ) ) {
			$start = self::schedule_timestamp( $settings['schedule_start'] );
			if ( $start && $now < $start ) {
				return false;
			}
		}
		if ( ! empty( $settings['schedule_end'] ) ) {
			$end = self::schedule_timestamp( $settings['schedule_end'] );
			if ( $end && $now > $end ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Parse a stored or submitted schedule value as UTC.
	 *
	 * @param string $value `Y-m-d H:i:s` or a datetime-local value.
	 * @return int Unix timestamp, or 0 when unreadable.
	 */
	public static function schedule_timestamp( $value ) {
		if ( ! is_scalar( $value ) ) {
			return 0;
		}
		$value = str_replace( 'T', ' ', trim( (string) $value ) );
		if ( '' === $value ) {
			return 0;
		}
		$ts = strtotime( $value . ' UTC' );
		return $ts ? (int) $ts : 0;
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
		if ( ! isset( $_GET['cf_variant'] ) || ! is_scalar( $_GET['cf_variant'] ) || '' === (string) $_GET['cf_variant'] || ! checkflow_is_preview_request() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only compared and cast to an integer below.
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
	 * A draft or private builder page opens through the WordPress preview URL,
	 * so the merchant can see the page they selected before it is published.
	 * Published pages and variants without a page keep the step URL; the route
	 * then sends the visitor to the assigned page or falls back.
	 *
	 * Both the Checkflow preview flag and the WordPress preview carry a nonce
	 * for the signed-in editor, so another user cannot reuse the link.
	 *
	 * @param Checkflow_Step    $step    Step.
	 * @param Checkflow_Variant $variant Variant.
	 * @return string
	 */
	public static function preview_url( $step, $variant ) {
		$args               = checkflow_preview_args();
		$args['cf_variant'] = $variant->id;
		$page_id            = isset( $variant->settings['page_id'] ) ? (int) $variant->settings['page_id'] : 0;
		if ( $page_id > 0 ) {
			$page = get_post( $page_id );
			if ( $page && in_array( $page->post_status, array( 'draft', 'pending', 'private', 'future' ), true ) && current_user_can( 'edit_post', $page_id ) ) {
				if ( $step->funnel ) {
					$args['cf_funnel'] = $step->funnel->slug;
					$args['cf_step']   = $step->key;
				}
				$args['preview_id']    = (int) $page->ID;
				$args['preview_nonce'] = wp_create_nonce( 'post_preview_' . $page->ID );
				$preview               = get_preview_post_link( $page, $args );
				if ( $preview ) {
					return $preview;
				}
			}
		}
		return $step->url( $args );
	}

	/**
	 * Note shown on a preview that falls back from the variant's builder page.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return string Empty when the preview shows the selected builder page.
	 */
	public static function preview_fallback_note( $step ) {
		if ( ! checkflow_is_preview_request() ) {
			return '';
		}
		$variant = self::preview_variant( $step );
		if ( ! $variant ) {
			return '';
		}
		$page_id = isset( $variant->settings['page_id'] ) ? (int) $variant->settings['page_id'] : 0;
		if ( $page_id > 0 && Checkflow_Step::page_is_available( $page_id ) ) {
			return '';
		}
		$fallback = Checkflow_Step::page_is_published( $step->page_id ) ? __( 'step page', 'checkflow' ) : __( 'Checkflow layout', 'checkflow' );
		$label    = $variant->label ? $variant->label : __( 'Control', 'checkflow' );
		if ( $page_id > 0 ) {
			$page = get_post( $page_id );
			if ( $page ) {
				return sprintf(
					/* translators: 1: variant label, 2: fallback design name */
					__( '%1$s preview is showing the %2$s because its builder page is not published.', 'checkflow' ),
					$label,
					$fallback
				);
			}
			return sprintf(
				/* translators: 1: variant label, 2: fallback design name */
				__( '%1$s preview is showing the %2$s because its builder page was not found.', 'checkflow' ),
				$label,
				$fallback
			);
		}
		return sprintf(
			/* translators: 1: variant label, 2: fallback design name */
			__( '%1$s preview is showing the %2$s because this variant has no builder page.', 'checkflow' ),
			$label,
			$fallback
		);
	}
}
