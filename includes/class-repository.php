<?php
/**
 * Funnel persistence.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes funnels, steps and variants.
 */
class Checkflow_Repository {

	/** @var array<int,Checkflow_Funnel> */
	protected static $cache = array();

	/**
	 * Count funnels.
	 *
	 * @return int
	 */
	public static function count() {
		global $wpdb;
		$table = Checkflow_Schema::table( 'funnels' );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Load a funnel with steps and variants.
	 *
	 * @param int $id Funnel id.
	 * @return Checkflow_Funnel|null
	 */
	public static function get( $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			return null;
		}
		if ( isset( self::$cache[ $id ] ) ) {
			return self::$cache[ $id ];
		}
		global $wpdb;
		$table = Checkflow_Schema::table( 'funnels' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return null;
		}
		$funnel                = self::hydrate( $row );
		self::$cache[ $id ]    = $funnel;
		return $funnel;
	}

	/**
	 * Load a funnel by slug.
	 *
	 * @param string $slug Slug.
	 * @return Checkflow_Funnel|null
	 */
	public static function get_by_slug( $slug ) {
		global $wpdb;
		$table = Checkflow_Schema::table( 'funnels' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE slug = %s", $slug ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return null;
		}
		return self::get( (int) $row->id );
	}

	/**
	 * All funnels, optionally filtered by status.
	 *
	 * @param string $status Status, or empty for all.
	 * @return Checkflow_Funnel[]
	 */
	public static function all( $status = '' ) {
		global $wpdb;
		$table = Checkflow_Schema::table( 'funnels' );
		if ( $status ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id FROM {$table} WHERE status = %s ORDER BY priority ASC, id ASC", $status ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$rows = $wpdb->get_results( "SELECT id FROM {$table} ORDER BY priority ASC, id ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$funnels = array();
		foreach ( (array) $rows as $row ) {
			$funnel = self::get( (int) $row->id );
			if ( $funnel ) {
				$funnels[] = $funnel;
			}
		}
		return $funnels;
	}

	/**
	 * Save a funnel's settings only.
	 *
	 * Used by one-time migrations and imports that have to rewrite the rules
	 * on a funnel without touching its steps.
	 *
	 * @param int   $funnel_id Funnel id.
	 * @param array $settings  Settings.
	 * @return void
	 */
	public static function update_settings( $funnel_id, $settings ) {
		global $wpdb;
		$table = Checkflow_Schema::table( 'funnels' );
		$wpdb->update(
			$table,
			array(
				'settings'   => wp_json_encode( $settings ),
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => (int) $funnel_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		unset( self::$cache[ (int) $funnel_id ] );
	}

	/**
	 * Persist a step's settings without rewriting the rest of the funnel.
	 *
	 * Used when runtime state (such as the declared auto-stop winner) has to
	 * be recorded after the step has been saved through the editor.
	 *
	 * @param int   $step_id  Step id.
	 * @param array $settings Settings.
	 * @return void
	 */
	public static function update_step_settings( $step_id, $settings ) {
		global $wpdb;
		$step_id = (int) $step_id;
		if ( $step_id < 1 ) {
			return;
		}
		$table      = Checkflow_Schema::table( 'steps' );
		$funnel_id  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT funnel_id FROM {$table} WHERE id = %d", $step_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->update(
			$table,
			array( 'settings' => wp_json_encode( is_array( $settings ) ? $settings : array() ) ),
			array( 'id' => $step_id ),
			array( '%s' ),
			array( '%d' )
		);
		if ( $funnel_id ) {
			unset( self::$cache[ $funnel_id ] );
		}
	}

	/**
	 * Active funnel that owns a page.
	 *
	 * @param int $page_id Page id.
	 * @return Checkflow_Step|null
	 */
	public static function step_for_page( $page_id ) {
		global $wpdb;
		$steps   = Checkflow_Schema::table( 'steps' );
		$funnels = Checkflow_Schema::table( 'funnels' );
		$row     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.id FROM {$steps} s INNER JOIN {$funnels} f ON f.id = s.funnel_id WHERE s.page_id = %d AND f.status = 'active' ORDER BY f.priority ASC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $page_id
			)
		);
		if ( ! $row ) {
			return null;
		}
		$step = self::get_step( (int) $row->id );
		return $step;
	}

	/**
	 * Load one step with its funnel and variants.
	 *
	 * @param int $step_id Step id.
	 * @return Checkflow_Step|null
	 */
	public static function get_step( $step_id ) {
		global $wpdb;
		$table = Checkflow_Schema::table( 'steps' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT funnel_id FROM {$table} WHERE id = %d", (int) $step_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return null;
		}
		$funnel = self::get( (int) $row->funnel_id );
		if ( ! $funnel ) {
			return null;
		}
		foreach ( $funnel->steps as $step ) {
			if ( $step->id === (int) $step_id ) {
				return $step;
			}
		}
		return null;
	}

	/**
	 * Create or update a funnel.
	 *
	 * @param array $data Funnel data.
	 * @return int Funnel id (0 on failure).
	 */
	public static function save( $data ) {
		global $wpdb;
		$table = Checkflow_Schema::table( 'funnels' );
		$now   = current_time( 'mysql' );

		$slug = sanitize_title( isset( $data['slug'] ) ? $data['slug'] : ( isset( $data['name'] ) ? $data['name'] : '' ) );
		if ( '' === $slug ) {
			$slug = 'funnel-' . wp_rand( 1000, 9999 );
		}
		$slug = self::unique_slug( $slug, isset( $data['id'] ) ? (int) $data['id'] : 0 );

		$fields = array(
			'slug'       => $slug,
			'name'       => isset( $data['name'] ) ? sanitize_text_field( $data['name'] ) : $slug,
			'status'     => in_array( isset( $data['status'] ) ? $data['status'] : 'active', array( 'active', 'draft', 'archived' ), true ) ? $data['status'] : 'active',
			'priority'   => isset( $data['priority'] ) ? (int) $data['priority'] : 10,
			'settings'   => wp_json_encode( isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : array() ),
			'updated_at' => $now,
		);
		$format = array( '%s', '%s', '%s', '%d', '%s', '%s' );

		if ( ! empty( $data['id'] ) ) {
			$id = (int) $data['id'];
			$wpdb->update( $table, $fields, array( 'id' => $id ), $format, array( '%d' ) );
			unset( self::$cache[ $id ] );
			return $id;
		}

		$fields['created_at'] = $now;
		$format[]             = '%s';
		$inserted             = $wpdb->insert( $table, $fields, $format );
		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Delete a funnel and its children.
	 *
	 * @param int $id Funnel id.
	 * @return void
	 */
	public static function delete( $id ) {
		global $wpdb;
		$id = (int) $id;
		if ( $id <= 0 ) {
			return;
		}
		$steps = self::step_ids( $id );
		if ( $steps ) {
			$variants = Checkflow_Schema::table( 'variants' );
			$wpdb->query( "DELETE FROM {$variants} WHERE step_id IN (" . implode( ',', array_map( 'intval', $steps ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$wpdb->delete( Checkflow_Schema::table( 'steps' ), array( 'funnel_id' => $id ), array( '%d' ) );
		$wpdb->delete( Checkflow_Schema::table( 'funnels' ), array( 'id' => $id ), array( '%d' ) );
		unset( self::$cache[ $id ] );
	}

	/**
	 * Sync a funnel's steps with the submitted rows.
	 *
	 * @param int   $funnel_id Funnel id.
	 * @param array $steps     Step rows.
	 * @return void
	 */
	public static function save_steps( $funnel_id, $steps ) {
		global $wpdb;
		$funnel_id = (int) $funnel_id;
		$table     = Checkflow_Schema::table( 'steps' );
		$existing          = array();
		$existing_settings = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, step_key, settings FROM {$table} WHERE funnel_id = %d", $funnel_id ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$existing[ $row->step_key ]          = (int) $row->id;
			$existing_settings[ $row->step_key ] = checkflow_json_decode( $row->settings );
		}

		$keep = array();
		$pos  = 0;
		foreach ( (array) $steps as $step ) {
			$key = sanitize_key( isset( $step['key'] ) && '' !== $step['key'] ? $step['key'] : 'step-' . ( $pos + 1 ) );
			if ( isset( $keep[ $key ] ) ) {
				$key .= '-' . wp_rand( 10, 99 );
			}
			$keep[ $key ] = true;

			$settings = isset( $step['settings'] ) && is_array( $step['settings'] ) ? $step['settings'] : array();
			if ( isset( $existing_settings[ $key ] ) && is_array( $existing_settings[ $key ] ) ) {
				$old = $existing_settings[ $key ];
				if ( ! empty( $settings['variant_autostop'] ) && empty( $settings['variant_autostop_winner'] ) && ! empty( $old['variant_autostop_winner'] ) ) {
					$settings['variant_autostop_winner'] = $old['variant_autostop_winner'];
				}
				if ( empty( $settings['variant_autostop'] ) ) {
					unset( $settings['variant_autostop_winner'] );
				}
			}

			$row = array(
				'funnel_id' => $funnel_id,
				'step_key'  => $key,
				'type'      => sanitize_key( isset( $step['type'] ) ? $step['type'] : 'custom' ),
				'title'     => sanitize_text_field( isset( $step['title'] ) ? $step['title'] : '' ),
				'page_id'   => isset( $step['page_id'] ) ? (int) $step['page_id'] : 0,
				'position'  => $pos,
				'settings'  => wp_json_encode( $settings ),
			);
			$pos += 10;

			if ( isset( $existing[ $key ] ) ) {
				$step_id = $existing[ $key ];
				$wpdb->update( $table, $row, array( 'id' => $step_id ), array( '%d', '%s', '%s', '%s', '%d', '%d', '%s' ), array( '%d' ) );
			} else {
				$wpdb->insert( $table, $row, array( '%d', '%s', '%s', '%s', '%d', '%d', '%s' ) );
				$step_id = (int) $wpdb->insert_id;
			}

			if ( $step_id ) {
				self::save_variants( $step_id, isset( $step['variants'] ) ? $step['variants'] : array() );
			}
		}

		foreach ( $existing as $key => $step_id ) {
			if ( ! isset( $keep[ $key ] ) ) {
				$variants = Checkflow_Schema::table( 'variants' );
				$wpdb->delete( $variants, array( 'step_id' => $step_id ), array( '%d' ) );
				$wpdb->delete( $table, array( 'id' => $step_id ), array( '%d' ) );
			}
		}

		unset( self::$cache[ $funnel_id ] );
	}

	/**
	 * Sync variants of a step.
	 *
	 * @param int   $step_id Step id.
	 * @param array $rows    Variant rows (id optional, label, weight, settings).
	 * @return void
	 */
	public static function save_variants( $step_id, $rows ) {
		global $wpdb;
		$table    = Checkflow_Schema::table( 'variants' );
		$existing = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id FROM {$table} WHERE step_id = %d", (int) $step_id ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$existing[] = (int) $row->id;
		}

		$keep = array();
		$pos  = 0;
		foreach ( (array) $rows as $variant ) {
			$data = array(
				'step_id'  => (int) $step_id,
				'label'    => sanitize_text_field( isset( $variant['label'] ) ? $variant['label'] : '' ),
				'weight'   => max( 0, isset( $variant['weight'] ) ? (int) $variant['weight'] : 50 ),
				'position' => $pos++,
				'settings' => isset( $variant['settings'] ) ? wp_json_encode( checkflow_json_decode( $variant['settings'] ) ) : wp_json_encode( checkflow_json_decode( isset( $variant['settings_raw'] ) ? $variant['settings_raw'] : array() ) ),
			);
			$id = isset( $variant['id'] ) ? (int) $variant['id'] : 0;
			if ( $id && in_array( $id, $existing, true ) ) {
				$wpdb->update( $table, $data, array( 'id' => $id ), array( '%d', '%s', '%d', '%d', '%s' ), array( '%d' ) );
				$keep[] = $id;
			} else {
				$wpdb->insert( $table, $data, array( '%d', '%s', '%d', '%d', '%s' ) );
				if ( $wpdb->insert_id ) {
					$keep[] = (int) $wpdb->insert_id;
				}
			}
		}

		foreach ( $existing as $id ) {
			if ( ! in_array( $id, $keep, true ) ) {
				$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
			}
		}
	}

	/**
	 * Step ids of a funnel.
	 *
	 * @param int $funnel_id Funnel id.
	 * @return int[]
	 */
	protected static function step_ids( $funnel_id ) {
		global $wpdb;
		$table = Checkflow_Schema::table( 'steps' );
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE funnel_id = %d", (int) $funnel_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Build a funnel model with steps + variants.
	 *
	 * @param object $row Funnel row.
	 * @return Checkflow_Funnel
	 */
	protected static function hydrate( $row ) {
		global $wpdb;
		$funnel = Checkflow_Funnel::from_row( $row );

		$steps_table = Checkflow_Schema::table( 'steps' );
		$steps       = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$steps_table} WHERE funnel_id = %d ORDER BY position ASC, id ASC", $funnel->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$variants = array();
		if ( $steps ) {
			$ids          = array_map( 'intval', wp_list_pluck( $steps, 'id' ) );
			$var_table    = Checkflow_Schema::table( 'variants' );
			$variant_rows = $wpdb->get_results( "SELECT * FROM {$var_table} WHERE step_id IN (" . implode( ',', $ids ) . ') ORDER BY position ASC, id ASC' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( (array) $variant_rows as $variant_row ) {
				$variants[ (int) $variant_row->step_id ][] = Checkflow_Variant::from_row( $variant_row );
			}
		}

		foreach ( (array) $steps as $step_row ) {
			$step           = Checkflow_Step::from_row( $step_row );
			$step->variants = isset( $variants[ $step->id ] ) ? $variants[ $step->id ] : array();
			$step->funnel   = $funnel;
			$funnel->steps[ $step->key ] = $step;
		}

		return $funnel;
	}

	/**
	 * Ensure a slug is unique.
	 *
	 * @param string $slug Slug.
	 * @param int    $ignore_id Funnel id to ignore.
	 * @return string
	 */
	protected static function unique_slug( $slug, $ignore_id = 0 ) {
		global $wpdb;
		$table  = Checkflow_Schema::table( 'funnels' );
		$base   = $slug;
		$suffix = 2;
		while ( true ) {
			$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s AND id != %d", $slug, $ignore_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $found ) {
				return $slug;
			}
			$slug = $base . '-' . $suffix++;
		}
	}

	/**
	 * Active funnel that replaces the native WooCommerce checkout page.
	 *
	 * Only one funnel may do this; @see set_checkout_override() keeps it unique.
	 *
	 * @return Checkflow_Funnel|null
	 */
	public static function override_funnel() {
		foreach ( self::all( 'active' ) as $funnel ) {
			if ( $funnel->overrides( 'checkout' ) && $funnel->step_of_type( 'checkout' ) ) {
				return $funnel;
			}
		}
		return null;
	}

	/**
	 * Active funnel that replaces the native WooCommerce cart page.
	 *
	 * Only one funnel may do this; @see set_cart_override() keeps it unique.
	 *
	 * @return Checkflow_Funnel|null
	 */
	public static function cart_override_funnel() {
		foreach ( self::all( 'active' ) as $funnel ) {
			if ( $funnel->overrides( 'cart' ) && $funnel->step_of_type( 'cart' ) ) {
				return $funnel;
			}
		}
		return null;
	}

	/**
	 * Make one funnel the only checkout override.
	 *
	 * @param int $id Funnel id that keeps the override.
	 * @return void
	 */
	public static function set_checkout_override( $id ) {
		self::set_override_flag( $id, 'checkout' );
	}

	/**
	 * Make one funnel the only cart override.
	 *
	 * @param int $id Funnel id that keeps the override.
	 * @return void
	 */
	public static function set_cart_override( $id ) {
		self::set_override_flag( $id, 'cart' );
	}

	/**
	 * Clear an override flag on every funnel except one.
	 *
	 * @param int    $id   Funnel id that keeps the override.
	 * @param string $type Step type: cart or checkout.
	 * @return void
	 */
	protected static function set_override_flag( $id, $type ) {
		global $wpdb;
		$id    = (int) $id;
		$key   = 'override_' . ( 'cart' === $type ? 'cart' : 'checkout' );
		$table = Checkflow_Schema::table( 'funnels' );
		$now   = current_time( 'mysql' );

		foreach ( self::all() as $funnel ) {
			if ( $funnel->id === $id || ! $funnel->overrides( $type ) ) {
				continue;
			}
			$settings         = $funnel->settings;
			$settings[ $key ] = 0;
			$wpdb->update(
				$table,
				array(
					'settings'   => wp_json_encode( $settings ),
					'updated_at' => $now,
				),
				array( 'id' => $funnel->id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			unset( self::$cache[ $funnel->id ] );
		}
	}

	/**
	 * Clear the in-memory cache (after writes in other classes).
	 *
	 * @return void
	 */
	public static function flush_cache() {
		self::$cache = array();
	}
}
