<?php
/**
 * Database schema, activation and demo seeding.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Checkflow owns its custom tables and creates them on activation.

/**
 * Install / upgrade plugin tables.
 */
class Checkflow_Schema {

	/**
	 * Table name for a Checkflow table.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'checkflow_' . $name;
	}

	/**
	 * Every table the plugin needs, without the site prefix.
	 *
	 * @return string[]
	 */
	public static function required_tables() {
		return array( 'funnels', 'steps', 'variants', 'events', 'visitors', 'recoveries' );
	}

	/**
	 * Tables the plugin needs that are missing from the database.
	 *
	 * @return string[] Short table names.
	 */
	public static function missing_tables() {
		global $wpdb;
		$prefix   = $wpdb->prefix . 'checkflow_';
		$existing = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$existing = is_array( $existing ) ? $existing : array();
		$missing  = array();
		foreach ( self::required_tables() as $name ) {
			if ( ! in_array( $prefix . $name, $existing, true ) ) {
				$missing[] = $name;
			}
		}
		return $missing;
	}

	/**
	 * Create or migrate tables.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$funnels = self::table( 'funnels' );
		$steps   = self::table( 'steps' );
		$vars    = self::table( 'variants' );
		$events  = self::table( 'events' );
		$visits  = self::table( 'visitors' );
		$recover = self::table( 'recoveries' );

		dbDelta(
			"CREATE TABLE {$funnels} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				slug varchar(120) NOT NULL,
				name varchar(190) NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'active',
				priority int(11) NOT NULL DEFAULT 10,
				settings longtext NULL,
				created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug),
				KEY status (status)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$steps} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				funnel_id bigint(20) unsigned NOT NULL,
				step_key varchar(64) NOT NULL,
				type varchar(32) NOT NULL DEFAULT 'custom',
				title varchar(190) NOT NULL DEFAULT '',
				page_id bigint(20) unsigned NOT NULL DEFAULT 0,
				position int(11) NOT NULL DEFAULT 0,
				settings longtext NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY funnel_step (funnel_id,step_key),
				KEY funnel_id (funnel_id),
				KEY page_id (page_id)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$vars} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				step_id bigint(20) unsigned NOT NULL,
				label varchar(190) NOT NULL DEFAULT '',
				weight int(11) NOT NULL DEFAULT 50,
				position int(11) NOT NULL DEFAULT 0,
				settings longtext NULL,
				PRIMARY KEY  (id),
				KEY step_id (step_id)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$events} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				funnel_id bigint(20) unsigned NOT NULL DEFAULT 0,
				step_id bigint(20) unsigned NOT NULL DEFAULT 0,
				variant_id bigint(20) unsigned NOT NULL DEFAULT 0,
				session_id varchar(64) NOT NULL DEFAULT '',
				event varchar(40) NOT NULL DEFAULT '',
				value decimal(18,4) NOT NULL DEFAULT 0,
				currency varchar(10) NOT NULL DEFAULT '',
				order_id bigint(20) unsigned NOT NULL DEFAULT 0,
				ref varchar(190) NOT NULL DEFAULT '',
				source varchar(190) NOT NULL DEFAULT '',
				internal tinyint(1) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY  (id),
				KEY funnel_step (funnel_id,step_id),
				KEY session_id (session_id),
				KEY event (event),
				KEY created_at (created_at),
				KEY funnel_created (funnel_id,created_at),
				KEY funnel_internal (funnel_id,internal,created_at),
				KEY order_id (order_id),
				KEY source (source)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$visits} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				session_id varchar(64) NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				funnel_id bigint(20) unsigned NOT NULL DEFAULT 0,
				assignments longtext NULL,
				first_seen datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				last_seen datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY  (id),
				UNIQUE KEY session_id (session_id)
			) {$charset};"
		);

		// Abandoned checkout snapshots. One open row per visitor session.
		dbDelta(
			"CREATE TABLE {$recover} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				session_id varchar(64) NOT NULL DEFAULT '',
				funnel_id bigint(20) unsigned NOT NULL DEFAULT 0,
				step_id bigint(20) unsigned NOT NULL DEFAULT 0,
				email varchar(190) NOT NULL DEFAULT '',
				phone varchar(32) NOT NULL DEFAULT '',
				name varchar(190) NOT NULL DEFAULT '',
				cart longtext NULL,
				total decimal(18,4) NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'open',
				attempts int(11) NOT NULL DEFAULT 0,
				channel varchar(20) NOT NULL DEFAULT '',
				updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				token varchar(64) NOT NULL DEFAULT '',
				reminded_at datetime NULL DEFAULT NULL,
				recovered_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY session_id (session_id),
				KEY status_updated (status,updated_at)
			) {$charset};"
		);

		self::migrate_events_to_utc();
		self::backfill_event_currency();
		self::backfill_internal_test_events();

		// Rows written before the resume token column existed need one, or
		// their reminder links cannot be authorised.
		if ( class_exists( 'Checkflow_Recovery' ) ) {
			Checkflow_Recovery::backfill_tokens();
		}

		update_option( 'checkflow_db_version', CHECKFLOW_DB_VERSION );
	}

	/**
	 * Events were originally stamped with the site's local time while every
	 * statistics window is computed in UTC, which shifted reports by the
	 * store's timezone offset. Convert the rows written before the switch once.
	 *
	 * @return void
	 */
	public static function migrate_events_to_utc() {
		if ( '1' === (string) get_option( 'checkflow_events_utc' ) ) {
			return;
		}
		global $wpdb;
		$table   = self::table( 'events' );
		$exists  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		$offset  = (int) ( new DateTime( 'now', wp_timezone() ) )->getOffset();
		if ( $exists && 0 !== $offset ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET created_at = DATE_SUB(created_at, INTERVAL %d SECOND)", $offset ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		update_option( 'checkflow_events_utc', '1', false );
	}

	/**
	 * Fill the currency on order events written before the column existed.
	 *
	 * Runs once; the guard keeps every later request from rescanning the
	 * table. A missing WooCommerce order cannot supply a currency, so the
	 * backfill leaves those rows as they are.
	 *
	 * @return void
	 */
	public static function backfill_event_currency() {
		if ( '1' === (string) get_option( 'checkflow_events_currency_backfilled' ) ) {
			return;
		}
		if ( class_exists( 'Checkflow_Events' ) ) {
			Checkflow_Events::backfill_order_currency_all();
		}
		update_option( 'checkflow_events_currency_backfilled', '1', false );
	}

	/**
	 * Mark old admin and preview events as internal once.
	 *
	 * @return void
	 */
	public static function backfill_internal_test_events() {
		if ( '1' === (string) get_option( 'checkflow_events_internal_backfilled' ) ) {
			return;
		}
		if ( class_exists( 'Checkflow_Events' ) ) {
			Checkflow_Events::ignore_legacy_test_events( 0 );
		}
		update_option( 'checkflow_events_internal_backfilled', '1', false );
	}

	/**
	 * Run on activation.
	 *
	 * @return void
	 */
	public static function activate() {
		self::install();
		Checkflow_Seeder::run();
		self::remove_unused_capability();

		if ( ! wp_next_scheduled( 'checkflow_daily_maintenance' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'checkflow_daily_maintenance' );
		}
		if ( ! wp_next_scheduled( 'checkflow_recovery_scan' ) ) {
			wp_schedule_event( time() + ( 15 * MINUTE_IN_SECONDS ), 'checkflow_fifteen_minutes', 'checkflow_recovery_scan' );
		}
		if ( ! wp_next_scheduled( 'checkflow_reconcile_offer_charges' ) ) {
			wp_schedule_event( time() + ( 15 * MINUTE_IN_SECONDS ), 'checkflow_fifteen_minutes', 'checkflow_reconcile_offer_charges' );
		}

		flush_rewrite_rules();
	}

	/**
	 * Run on deactivation.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'checkflow_daily_maintenance' );
		wp_clear_scheduled_hook( 'checkflow_recovery_scan' );
		wp_clear_scheduled_hook( 'checkflow_reconcile_offer_charges' );
		flush_rewrite_rules();
	}

	/**
	 * Install tables when the stored schema version is behind.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		self::remove_unused_capability();
		if ( get_option( 'checkflow_db_version' ) !== CHECKFLOW_DB_VERSION || self::missing_tables() ) {
			self::install();
			return;
		}
		self::backfill_event_currency();
		self::backfill_internal_test_events();
	}

	/**
	 * Remove the old manage_checkflow capability once.
	 *
	 * Every screen and handler checks manage_woocommerce, so the separate
	 * capability gave nobody extra access. Administrators who received it
	 * from an earlier activation lose it.
	 *
	 * @return void
	 */
	public static function remove_unused_capability() {
		if ( '1' === (string) get_option( 'checkflow_capability_cleanup' ) ) {
			return;
		}
		$role = get_role( 'administrator' );
		if ( $role && $role->has_cap( 'manage_checkflow' ) ) {
			$role->remove_cap( 'manage_checkflow' );
		}
		update_option( 'checkflow_capability_cleanup', '1', false );
	}
}

/**
 * Creates the default funnel on first activation.
 */
class Checkflow_Seeder {

	/**
	 * Seed a ready-to-use funnel when none exists.
	 *
	 * @return void
	 */
	public static function run() {
		if ( ! class_exists( 'Checkflow_Repository' ) ) {
			return;
		}
		if ( Checkflow_Repository::count() > 0 ) {
			return;
		}

		$funnel_id = Checkflow_Repository::save(
			array(
				'name'     => __( 'Main checkout', 'checkflow' ),
				'slug'     => 'main',
				'status'   => 'active',
				'priority' => 10,
				'settings' => array(
					'override_checkout'      => 1,
					'override_cart'          => 0,
					'progress'               => 1,
					'entry_step'             => 'cart',
					'auth'                   => array(
						'mode'                  => 'guest',
						'providers'             => array( 'phone_otp', 'password' ),
						'require_verified_phone' => 0,
						'email_policy'          => 'optional',
					),
				),
			)
		);

		if ( ! $funnel_id ) {
			return;
		}

		Checkflow_Repository::save_steps(
			$funnel_id,
			array(
				array(
					'key'      => 'cart',
					'type'     => 'cart',
					'title'    => __( 'Your cart', 'checkflow' ),
					'position' => 0,
					'settings' => array( 'next_step' => 'checkout' ),
					'variants' => array( array( 'label' => __( 'Control', 'checkflow' ), 'weight' => 100, 'settings' => array() ) ),
				),
				array(
					'key'      => 'checkout',
					'type'     => 'checkout',
					'title'    => __( 'Checkout', 'checkflow' ),
					'position' => 10,
					'settings' => array( 'next_step' => 'thankyou' ),
					'variants' => array( array( 'label' => __( 'Control', 'checkflow' ), 'weight' => 100, 'settings' => array() ) ),
				),
				array(
					'key'      => 'thankyou',
					'type'     => 'thankyou',
					'title'    => __( 'Thank you', 'checkflow' ),
					'position' => 20,
					'settings' => array(),
					'variants' => array( array( 'label' => __( 'Control', 'checkflow' ), 'weight' => 100, 'settings' => array() ) ),
				),
			)
		);
	}
}
