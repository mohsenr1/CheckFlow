<?php
/**
 * Privacy policy text, personal data export and erasure.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tells WordPress what personal data Checkflow stores and how to remove it.
 */
class Checkflow_Privacy {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'admin_init', array( __CLASS__, 'policy' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'eraser' ) );
	}

	/**
	 * Suggested privacy policy text.
	 *
	 * @return void
	 */
	public static function policy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content  = '<p>' . esc_html__( 'Checkflow records funnel activity so the store can measure its checkout journey. It stores an anonymous visitor identifier in a first-party cookie (checkflow_sid, 400 days), the funnel steps and A/B variants that identifier was shown, and events such as a step view or an order being created.', 'checkflow' ) . '</p>';
		$content .= '<p>' . esc_html__( 'When the login wall is enabled, a phone number and whether it was verified are stored against the customer account. A one-time code is stored hashed for at most 10 minutes and is sent to the phone number through the SMS gateway the store configured.', 'checkflow' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If abandoned checkout recovery is enabled, the store keeps the billing name, email and phone entered at checkout together with a snapshot of the cart, so it can send a reminder with a link that restores the cart. Recovery records are deleted after the retention period configured under Checkflow → Settings, and personal data can be exported or erased from Tools → Export Personal Data / Erase Personal Data.', 'checkflow' ) . '</p>';
		wp_add_privacy_policy_content( 'Checkflow', $content );
	}

	/**
	 * Register the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function exporter( $exporters ) {
		$exporters['checkflow'] = array(
			'exporter_friendly_name' => __( 'Checkflow', 'checkflow' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function eraser( $erasers ) {
		$erasers['checkflow'] = array(
			'eraser_friendly_name' => __( 'Checkflow', 'checkflow' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Personal data held for an email address.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return array
	 */
	public static function export( $email, $page = 1 ) {
		global $wpdb;
		$email = sanitize_email( $email );
		$user  = get_user_by( 'email', $email );
		$data  = array();

		if ( $user ) {
			$phone = (string) get_user_meta( $user->ID, 'checkflow_phone', true );
			if ( '' !== $phone ) {
				$data[] = array(
					'group_id'    => 'checkflow',
					'group_label' => __( 'Checkflow', 'checkflow' ),
					'item_id'     => 'checkflow-phone',
					'data'        => array(
						array( 'name' => __( 'Phone number', 'checkflow' ), 'value' => $phone ),
						array( 'name' => __( 'Phone verified', 'checkflow' ), 'value' => get_user_meta( $user->ID, 'checkflow_phone_verified', true ) ? __( 'Yes', 'checkflow' ) : __( 'No', 'checkflow' ) ),
					),
				);
			}
		}

		$recoveries = Checkflow_Schema::table( 'recoveries' );
		$exists     = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $recoveries ) );
		if ( $exists ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$recoveries} WHERE email = %s ORDER BY id DESC LIMIT 50", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $rows as $row ) {
				$data[] = array(
					'group_id'    => 'checkflow',
					'group_label' => __( 'Checkflow', 'checkflow' ),
					'item_id'     => 'checkflow-recovery-' . (int) $row->id,
					'data'        => array(
						array( 'name' => __( 'Cart captured at', 'checkflow' ), 'value' => (string) $row->updated_at ),
						array( 'name' => __( 'Cart total', 'checkflow' ), 'value' => (string) $row->total ),
						array( 'name' => __( 'Reminder sent', 'checkflow' ), 'value' => $row->reminded_at ? (string) $row->reminded_at : __( 'No', 'checkflow' ) ),
					),
				);
			}
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Erase personal data held for an email address.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		global $wpdb;
		$email   = sanitize_email( $email );
		$removed = false;
		$user    = get_user_by( 'email', $email );
		$messages = array();

		if ( $user ) {
			$phone = (string) get_user_meta( $user->ID, 'checkflow_phone', true );
			delete_user_meta( $user->ID, 'checkflow_phone' );
			delete_user_meta( $user->ID, 'checkflow_phone_verified' );
			delete_user_meta( $user->ID, 'checkflow_otp' );
			$removed    = true;
			$messages[] = $phone ? __( 'Removed the stored phone number.', 'checkflow' ) : __( 'No stored phone number.', 'checkflow' );

			// Session ids belonging to this account can be dropped with their events.
			$visitors = Checkflow_Schema::table( 'visitors' );
			$sessions = $wpdb->get_col( $wpdb->prepare( "SELECT session_id FROM {$visitors} WHERE user_id = %d", $user->ID ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $sessions ) {
				$events = Checkflow_Schema::table( 'events' );
				$in     = implode( ',', array_map( array( $wpdb, 'prepare' ), array_fill( 0, count( $sessions ), '%s' ), $sessions ) );
				$wpdb->query( "DELETE FROM {$events} WHERE session_id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( "DELETE FROM {$visitors} WHERE user_id = " . (int) $user->ID ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$messages[] = __( 'Removed funnel view history for this account.', 'checkflow' );
			}
		}

		$recoveries = Checkflow_Schema::table( 'recoveries' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $recoveries ) ) ) {
			$deleted = (int) $wpdb->delete( $recoveries, array( 'email' => $email ), array( '%s' ) );
			if ( $deleted ) {
				$removed    = true;
				$messages[] = __( 'Removed captured abandoned checkout records.', 'checkflow' );
			}
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => true,
		);
	}
}
