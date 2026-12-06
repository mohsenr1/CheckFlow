<?php
/**
 * Audience segments: named rule sets saved once for the whole store.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Named, reusable rule sets stored in the store settings.
 *
 * A segment is a rule set in the same grammar a step's conditions, an offer,
 * a bump, a coupon rule or a branch already uses. It is saved once in
 * `checkflow_settings['segments']` and referenced by a rule whose source is
 * `segment.<id>`, so editing the segment changes every rule that names it —
 * in any funnel. It is store-wide rather than per funnel because the same
 * audience is tested from any journey: a per-funnel copy made merchants
 * recreate “VIP customers” in every funnel, and two copies could drift apart
 * without anyone noticing, while the picker could only offer the segments of
 * the funnel being edited.
 */
class Checkflow_Segments {

	/** Segment list inside the plugin settings option. */
	const SETTINGS_KEY = 'segments';

	/** Option that records the one-time move away from per-funnel segments. */
	const MIGRATED_OPTION = 'checkflow_segments_migrated';

	/**
	 * Store-wide segments, normalized.
	 *
	 * Ids are sanitized and the first definition of an id wins, so a store
	 * written before the duplicate check cannot resolve the same segment two
	 * different ways. A segment without a name falls back to its id.
	 *
	 * @return array[] Each: id, name, rules.
	 */
	public static function all() {
		$stored = checkflow_setting( self::SETTINGS_KEY, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$segments = array();
		$seen     = array();
		foreach ( $stored as $segment ) {
			if ( ! is_array( $segment ) ) {
				continue;
			}
			$id = isset( $segment['id'] ) ? sanitize_key( (string) $segment['id'] ) : '';
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$name        = isset( $segment['name'] ) ? trim( wp_strip_all_tags( (string) $segment['name'] ) ) : '';
			$rules       = isset( $segment['rules'] ) && is_array( $segment['rules'] ) ? $segment['rules'] : array();
			$segments[]  = array(
				'id'    => $id,
				'name'  => '' !== $name ? $name : $id,
				'rules' => $rules,
			);
		}
		return $segments;
	}

	/**
	 * Segment rules keyed by id, for the condition context.
	 *
	 * @return array<string,array>
	 */
	public static function rules() {
		$map = array();
		foreach ( self::all() as $segment ) {
			$map[ $segment['id'] ] = $segment['rules'];
		}
		return $map;
	}

	/**
	 * Whether the request matches a segment.
	 *
	 * A segment that no longer exists never matches, so deleting one cannot
	 * quietly include everyone. Its rules are evaluated with the same context
	 * the referencing rule got, and a segment whose rules name another
	 * segment resolves through that context; `Checkflow_Conditions::evaluate()`
	 * stops a cycle at its depth limit.
	 *
	 * @param string $id      Segment id.
	 * @param array  $context Condition context (carries `segments`).
	 * @param int    $depth   Recursion guard.
	 * @return bool
	 */
	public static function matches( $id, $context, $depth = 0 ) {
		$id = sanitize_key( (string) $id );
		if ( '' === $id || ! is_array( $context ) || ! isset( $context['segments'] ) || ! is_array( $context['segments'] ) || ! array_key_exists( $id, $context['segments'] ) ) {
			return false;
		}
		return Checkflow_Conditions::evaluate( $context['segments'][ $id ], $context, $depth + 1 );
	}

	/**
	 * Segments as condition sources for the rule picker.
	 *
	 * @return array<string,array> `segment.<id>` => label, type, options.
	 */
	public static function sources() {
		$sources = array();
		foreach ( self::all() as $segment ) {
			$sources[ 'segment.' . $segment['id'] ] = array(
				'label'   => $segment['name'],
				'type'    => 'segment',
				'options' => array(),
			);
		}
		return $sources;
	}

	/**
	 * Merge imported segments into the store-wide list.
	 *
	 * An id that is new is imported unchanged. An id that is already stored
	 * with the same name and rules is dropped (a funnel export for a store
	 * that already has the segment). An id that is already stored with a
	 * *different* definition is imported as `<id>-2` (then `-3`, …), and the
	 * returned map tells the caller to repoint the rules that came with it:
	 * replacing the stored definition would silently change every other
	 * funnel that names the segment.
	 *
	 * @param array $segments Segments to import.
	 * @return array<string,string> Old id => new id, for the ones repointed.
	 */
	public static function merge( $segments ) {
		$map   = array();
		$known = array();
		$list  = self::all();
		foreach ( $list as $segment ) {
			$known[ $segment['id'] ] = array( $segment['name'], $segment['rules'] );
		}

		$changed = false;
		foreach ( (array) $segments as $segment ) {
			if ( ! is_array( $segment ) ) {
				continue;
			}
			$id = isset( $segment['id'] ) ? sanitize_key( (string) $segment['id'] ) : '';
			if ( '' === $id ) {
				continue;
			}
			$name  = isset( $segment['name'] ) ? trim( wp_strip_all_tags( (string) $segment['name'] ) ) : '';
			$name  = '' !== $name ? $name : $id;
			$rules = isset( $segment['rules'] ) && is_array( $segment['rules'] ) ? $segment['rules'] : array();
			$entry      = array(
				'id'    => $id,
				'name'  => $name,
				'rules' => $rules,
			);
			$definition = array( $name, $rules );

			if ( isset( $known[ $id ] ) ) {
				if ( $known[ $id ] === $definition ) {
					continue;
				}
				$base = $id;
				for ( $suffix = 2; isset( $known[ $id ] ); $suffix++ ) {
					$id = $base . '-' . $suffix;
				}
				$entry['id'] = $id;
				if ( ! isset( $map[ $base ] ) ) {
					$map[ $base ] = $id;
				}
			}

			$known[ $id ] = $definition;
			$list[]       = $entry;
			$changed      = true;
		}

		if ( $changed ) {
			Checkflow_Settings::update( array( self::SETTINGS_KEY => $list ) );
		}
		return $map;
	}

	/**
	 * Move a settings tree's `segment.<old>` sources to their new ids.
	 *
	 * @param mixed               $value Settings tree, walked by reference.
	 * @param array<string,string> $map   Old id => new id.
	 * @return void
	 */
	public static function repoint( &$value, $map ) {
		if ( ! is_array( $value ) || ! $map ) {
			return;
		}
		foreach ( $value as $key => &$child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}
			if ( isset( $child['source'] ) && is_string( $child['source'] ) && 0 === strpos( $child['source'], 'segment.' ) ) {
				$old = substr( $child['source'], 8 );
				if ( isset( $map[ $old ] ) ) {
					$child['source'] = 'segment.' . $map[ $old ];
				}
			}
			self::repoint( $child, $map );
		}
		unset( $child );
	}

	/**
	 * Import the segments saved on funnels before this version, once.
	 *
	 * A segment that only existed on a funnel is imported under the same id,
	 * so the rules that name it keep resolving to the same definition. A
	 * funnel copy that collides with a different store-wide definition is
	 * imported under a new id and that funnel's rules are repointed, because
	 * dropping it would silently change what they match. The legacy copy on
	 * the funnel is not read again and disappears when the funnel is next
	 * saved (its segments are no longer part of Funnel settings).
	 *
	 * @return void
	 */
	public static function maybe_migrate() {
		if ( get_option( self::MIGRATED_OPTION ) ) {
			return;
		}
		if ( ! class_exists( 'Checkflow_Repository' ) ) {
			return;
		}

		foreach ( Checkflow_Repository::all() as $funnel ) {
			$legacy = $funnel->setting( self::SETTINGS_KEY, array() );
			if ( ! is_array( $legacy ) || ! $legacy ) {
				continue;
			}
			$map = self::merge( $legacy );
			if ( $map ) {
				$settings = $funnel->settings;
				self::repoint( $settings, $map );
				Checkflow_Repository::update_settings( $funnel->id, $settings );
			}
		}

		update_option( self::MIGRATED_OPTION, 1 );
	}

	/**
	 * Rules that name each segment, for the editor's blast radius.
	 *
	 * Scans every funnel's steps and variants (conditions, skip rules, coupon
	 * rules, field visibility, offers, bumps and branches) and every segment's
	 * own rules, so deleting a segment lists exactly what would stop matching.
	 * References are de-duplicated per segment.
	 *
	 * @return array<string,string[]>
	 */
	public static function usage() {
		static $usage = null;
		if ( null !== $usage ) {
			return $usage;
		}
		$usage = array();
		if ( ! class_exists( 'Checkflow_Repository' ) ) {
			return $usage;
		}

		foreach ( Checkflow_Repository::all() as $funnel ) {
			$funnel_name = '' !== trim( (string) $funnel->name ) ? trim( (string) $funnel->name ) : (string) $funnel->slug;
			foreach ( $funnel->steps as $step ) {
				$step_name = '' !== trim( (string) $step->title ) ? trim( (string) $step->title ) : (string) $step->key;
				$context   = $funnel_name . ' · ' . $step_name;
				self::usage_settings( $usage, $step->settings, $context );
				foreach ( (array) $step->variants as $variant ) {
					$variant_name = '' !== trim( (string) $variant->label ) ? trim( (string) $variant->label ) : (string) $variant->id;
					self::usage_settings( $usage, $variant->settings, $context . ' · ' . $variant_name );
				}
			}
		}

		foreach ( self::all() as $segment ) {
			self::usage_scan( $usage, $segment['rules'], __( 'Audience segments', 'checkflow' ), __( 'segment', 'checkflow' ), $segment['name'] );
		}

		foreach ( $usage as $id => $labels ) {
			$usage[ $id ] = array_keys( $labels );
		}

		return $usage;
	}

	/**
	 * Rules that name one segment.
	 *
	 * @param string $id Segment id.
	 * @return string[]
	 */
	public static function usage_for( $id ) {
		$usage = self::usage();
		$id    = sanitize_key( (string) $id );
		return isset( $usage[ $id ] ) ? $usage[ $id ] : array();
	}

	/**
	 * References to one segment whose operator is `is_not`.
	 *
	 * Deleting the segment turns each of these into a rule that matches
	 * everyone, so the editor flags them before the deletion is saved.
	 *
	 * @param string $id Segment id.
	 * @return string[]
	 */
	public static function is_not_usage_for( $id ) {
		$id = sanitize_key( (string) $id );
		if ( '' === $id ) {
			return array();
		}
		static $cache = array();
		if ( isset( $cache[ $id ] ) ) {
			return $cache[ $id ];
		}
		$known  = array();
		foreach ( self::all() as $segment ) {
			$known[ $segment['id'] ] = true;
		}
		$usage = array();
		if ( ! class_exists( 'Checkflow_Repository' ) ) {
			$cache[ $id ] = array();
			return array();
		}
		foreach ( Checkflow_Repository::all() as $funnel ) {
			$funnel_name = '' !== trim( (string) $funnel->name ) ? trim( (string) $funnel->name ) : (string) $funnel->slug;
			foreach ( $funnel->steps as $step ) {
				$step_name = '' !== trim( (string) $step->title ) ? trim( (string) $step->title ) : (string) $step->key;
				$context   = $funnel_name . ' · ' . $step_name;
				self::usage_settings_is_not( $usage, $step->settings, $context, $known, $id );
				foreach ( (array) $step->variants as $variant ) {
					$variant_name = '' !== trim( (string) $variant->label ) ? trim( (string) $variant->label ) : (string) $variant->id;
					self::usage_settings_is_not( $usage, $variant->settings, $context . ' · ' . $variant_name, $known, $id );
				}
			}
		}
		foreach ( self::all() as $segment ) {
			self::scan_is_not_references( $usage, $segment['rules'], __( 'Audience segments', 'checkflow' ), __( 'segment', 'checkflow' ), $known, $id, $segment['name'] );
		}
		$labels       = array_keys( $usage );
		$cache[ $id ] = $labels;
		return $labels;
	}

	/**
	 * References to segments that no longer exist, using `is_not`.
	 *
	 * These match everyone silently, so the settings screen flags them.
	 *
	 * @return string[]
	 */
	public static function missing_references() {
		static $references = null;
		if ( null !== $references ) {
			return $references;
		}
		$known  = array();
		foreach ( self::all() as $segment ) {
			$known[ $segment['id'] ] = true;
		}
		$usage = array();
		if ( ! class_exists( 'Checkflow_Repository' ) ) {
			$references = array();
			return $references;
		}
		foreach ( Checkflow_Repository::all() as $funnel ) {
			$funnel_name = '' !== trim( (string) $funnel->name ) ? trim( (string) $funnel->name ) : (string) $funnel->slug;
			foreach ( $funnel->steps as $step ) {
				$step_name = '' !== trim( (string) $step->title ) ? trim( (string) $step->title ) : (string) $step->key;
				$context   = $funnel_name . ' · ' . $step_name;
				self::usage_settings_is_not( $usage, $step->settings, $context, $known, null );
				foreach ( (array) $step->variants as $variant ) {
					$variant_name = '' !== trim( (string) $variant->label ) ? trim( (string) $variant->label ) : (string) $variant->id;
					self::usage_settings_is_not( $usage, $variant->settings, $context . ' · ' . $variant_name, $known, null );
				}
			}
		}
		foreach ( self::all() as $segment ) {
			self::scan_is_not_references( $usage, $segment['rules'], __( 'Audience segments', 'checkflow' ), __( 'segment', 'checkflow' ), $known, null, $segment['name'] );
		}
		$references = array_keys( $usage );
		return $references;
	}

	/**
	 * Aliases for the dangerous-reference helpers.
	 */
	public static function dangerous_usage() {
		return self::missing_references();
	}
	public static function dangerous_references() {
		return self::missing_references();
	}
	public static function missing_segment_rules() {
		return self::missing_references();
	}
	public static function orphaned_is_not_references() {
		return self::missing_references();
	}

	/**
	 * Scan one settings tree for segment references.
	 *
	 * @param array  $usage   Collected references (by reference).
	 * @param mixed  $settings Settings tree.
	 * @param string $context Readable funnel · step prefix.
	 * @return void
	 */
	protected static function usage_settings( &$usage, $settings, $context ) {
		if ( ! is_array( $settings ) ) {
			return;
		}
		foreach ( array(
			'conditions'      => __( 'conditions', 'checkflow' ),
			'skip_conditions' => __( 'skip rules', 'checkflow' ),
			'coupon_rules'    => __( 'coupon rule', 'checkflow' ),
			'field_rules'     => __( 'field visibility', 'checkflow' ),
		) as $key => $label ) {
			if ( ! empty( $settings[ $key ] ) ) {
				self::usage_scan( $usage, $settings[ $key ], $context, $label );
			}
		}
		foreach ( array(
			'offers'   => __( 'offer', 'checkflow' ),
			'bumps'    => __( 'bump', 'checkflow' ),
			'branches' => __( 'branch', 'checkflow' ),
		) as $key => $label ) {
			if ( empty( $settings[ $key ] ) || ! is_array( $settings[ $key ] ) ) {
				continue;
			}
			foreach ( $settings[ $key ] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$name = isset( $item['label'] ) ? trim( wp_strip_all_tags( (string) $item['label'] ) ) : '';
				self::usage_scan( $usage, $item, $context, $label, $name );
			}
		}
	}

	/**
	 * Record `segment.<id>` sources in a value, recursively.
	 *
	 * @param array  $usage   Collected references (by reference).
	 * @param mixed  $value   Value to scan.
	 * @param string $context Readable funnel · step prefix.
	 * @param string $kind    Where the rule lives (conditions, offer, branch…).
	 * @param string $name    Offer/bump/branch/segment name, when it has one.
	 * @return void
	 */
	protected static function usage_scan( &$usage, $value, $context, $kind, $name = '' ) {
		if ( ! is_array( $value ) ) {
			return;
		}
		if ( isset( $value['source'] ) && is_string( $value['source'] ) && 0 === strpos( $value['source'], 'segment.' ) ) {
			$id = sanitize_key( substr( $value['source'], 8 ) );
			if ( '' !== $id ) {
				$label = $context . ' · ' . $kind;
				if ( '' !== trim( (string) $name ) ) {
					$label .= ' “' . trim( (string) $name ) . '”';
				}
				if ( ! isset( $usage[ $id ] ) ) {
					$usage[ $id ] = array();
				}
				$usage[ $id ][ $label ] = true;
			}
		}
		foreach ( $value as $child ) {
			if ( is_array( $child ) ) {
				self::usage_scan( $usage, $child, $context, $kind, $name );
			}
		}
	}

	/**
	 * Scan one settings tree for `is_not` references to segments.
	 *
	 * @param array  $usage     Collected references (by reference).
	 * @param mixed  $settings  Settings tree.
	 * @param string $context   Readable funnel · step prefix.
	 * @param array  $known     Known segment ids.
	 * @param string|null $target_id Segment id to match, or null for missing ones.
	 * @return void
	 */
	protected static function usage_settings_is_not( &$usage, $settings, $context, $known, $target_id ) {
		if ( ! is_array( $settings ) ) {
			return;
		}
		foreach ( array(
			'conditions'      => __( 'conditions', 'checkflow' ),
			'skip_conditions' => __( 'skip rules', 'checkflow' ),
			'coupon_rules'    => __( 'coupon rule', 'checkflow' ),
			'field_rules'     => __( 'field visibility', 'checkflow' ),
		) as $key => $label ) {
			if ( ! empty( $settings[ $key ] ) ) {
				self::scan_is_not_references( $usage, $settings[ $key ], $context, $label, $known, $target_id );
			}
		}
		foreach ( array(
			'offers'   => __( 'offer', 'checkflow' ),
			'bumps'    => __( 'bump', 'checkflow' ),
			'branches' => __( 'branch', 'checkflow' ),
		) as $key => $label ) {
			if ( empty( $settings[ $key ] ) || ! is_array( $settings[ $key ] ) ) {
				continue;
			}
			foreach ( $settings[ $key ] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$name = isset( $item['label'] ) ? trim( wp_strip_all_tags( (string) $item['label'] ) ) : '';
				self::scan_is_not_references( $usage, $item, $context, $label, $known, $target_id, $name );
			}
		}
	}

	/**
	 * Record `is_not` references to segments in a value, recursively.
	 *
	 * @param array  $usage     Collected references (by reference).
	 * @param mixed  $value     Value to scan.
	 * @param string $context   Readable funnel · step prefix.
	 * @param string $kind      Where the rule lives.
	 * @param array  $known     Known segment ids.
	 * @param string|null $target_id Segment id to match, or null for missing ones.
	 * @param string $name      Offer/bump/branch name.
	 * @return void
	 */
	protected static function scan_is_not_references( &$usage, $value, $context, $kind, $known, $target_id, $name = '' ) {
		if ( ! is_array( $value ) ) {
			return;
		}
		if ( isset( $value['source'] ) && is_string( $value['source'] ) && 0 === strpos( $value['source'], 'segment.' ) ) {
			$id = sanitize_key( substr( $value['source'], 8 ) );
			$operator = isset( $value['operator'] ) ? (string) $value['operator'] : 'is';
			if ( 'is_not' === $operator && '' !== $id ) {
				$matches = null === $target_id ? ! isset( $known[ $id ] ) : ( $id === $target_id );
				if ( $matches ) {
					$label = $context;
					if ( '' !== trim( (string) $kind ) ) {
						$label .= ' · ' . $kind;
					}
					if ( '' !== trim( (string) $name ) ) {
						$label .= ' “' . trim( (string) $name ) . '”';
					}
					if ( null === $target_id ) {
						$label = 'segment.' . $id . ' · ' . $label;
					}
					if ( ! isset( $usage[ $label ] ) ) {
						$usage[ $label ] = true;
					}
				}
			}
		}
		foreach ( $value as $child ) {
			if ( is_array( $child ) ) {
				self::scan_is_not_references( $usage, $child, $context, $kind, $known, $target_id, $name );
			}
		}
	}

}
