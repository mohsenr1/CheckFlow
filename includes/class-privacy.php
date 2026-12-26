<?php
/**
 * Privacy policy text, personal data export and erasure.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Checkflow stores its data in custom tables created by Checkflow_Schema.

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
		wp_add_privacy_policy_content( 'Checkflow', self::policy_content() );
	}

	/**
	 * The suggested policy text.
	 *
	 * @return string
	 */
	public static function policy_content() {
		$content  = '<p>' . esc_html__( 'Checkflow records funnel activity so the store can measure its checkout journey. It stores an anonymous visitor identifier in a first-party cookie (checkflow_sid, 400 days), the funnel steps and A/B variants that identifier was shown, and events such as a step view or an order being created.', 'checkflow' ) . '</p>';
		$content .= '<p>' . esc_html__( 'When the login wall is enabled, a phone number and whether it was verified are stored against the customer account. A one-time code is stored hashed for at most 10 minutes and is sent to the phone number through the SMS gateway the store configured.', 'checkflow' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If abandoned checkout recovery is enabled, the store keeps the billing name, email and phone entered at checkout together with a snapshot of the cart, so it can send a reminder with a link that restores the cart. Recovery records are deleted after the retention period configured under Checkflow → Settings, and personal data can be exported or erased from Tools → Export Personal Data / Erase Personal Data.', 'checkflow' ) . '</p>';
		$content .= '<p>' . esc_html__( 'When a branch is set to email a lead and the site’s mailer rejects it, that failed lead email is kept under Checkflow → Health so the lead is not lost. The submitted values are included in the personal data export for the visitor’s address and are deleted when the visitor’s data is erased.', 'checkflow' ) . '</p>';

		return $content;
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
			$phones = self::recovery_phones( $email, $user );
			$sql    = "SELECT * FROM {$recoveries} WHERE email = %s";
			$args   = array( $email );
			if ( $phones ) {
				$sql   .= " OR ( email = '' AND phone IN (" . implode( ',', array_fill( 0, count( $phones ), '%s' ) ) . ') )';
				$args   = array_merge( $args, $phones );
			}
			$rows = $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY id DESC LIMIT 50', ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name comes from Checkflow_Schema and the phone placeholders match the arguments.
			foreach ( (array) $rows as $row ) {
				$fields = array();
				if ( ! empty( $row->email ) ) {
					$fields[] = array( 'name' => __( 'Email', 'checkflow' ), 'value' => (string) $row->email );
				}
				if ( ! empty( $row->phone ) ) {
					$fields[] = array( 'name' => __( 'Phone number', 'checkflow' ), 'value' => (string) $row->phone );
				}
				if ( ! empty( $row->name ) ) {
					$fields[] = array( 'name' => __( 'Name', 'checkflow' ), 'value' => (string) $row->name );
				}
				$fields[] = array( 'name' => __( 'Cart captured at', 'checkflow' ), 'value' => (string) $row->updated_at );
				$fields[] = array( 'name' => __( 'Cart total', 'checkflow' ), 'value' => (string) $row->total );
				$fields[] = array( 'name' => __( 'Reminder sent', 'checkflow' ), 'value' => $row->reminded_at ? (string) $row->reminded_at : __( 'No', 'checkflow' ) );
				$data[] = array(
					'group_id'    => 'checkflow',
					'group_label' => __( 'Checkflow', 'checkflow' ),
					'item_id'     => 'checkflow-recovery-' . (int) $row->id,
					'data'        => $fields,
				);
			}
		}

		foreach ( self::failed_lead_rows( $email ) as $index => $row ) {
			$fields = array(
				array(
					'name'  => __( 'Failed lead email kept since', 'checkflow' ),
					'value' => date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( isset( $row['time'] ) ? $row['time'] : 0 ) ),
				),
			);
			if ( ! empty( $row['funnel'] ) ) {
				$fields[] = array( 'name' => __( 'Funnel', 'checkflow' ), 'value' => (string) $row['funnel'] );
			}
			if ( ! empty( $row['step'] ) ) {
				$fields[] = array( 'name' => __( 'Step', 'checkflow' ), 'value' => (string) $row['step'] );
			}
			foreach ( self::submitted_values( isset( $row['data'] ) ? $row['data'] : array() ) as $name => $value ) {
				$fields[] = array( 'name' => (string) $name, 'value' => $value );
			}
			$data[] = array(
				'group_id'    => 'checkflow',
				'group_label' => __( 'Checkflow', 'checkflow' ),
				'item_id'     => 'checkflow-lead-email-' . (int) ( isset( $row['time'] ) ? $row['time'] : 0 ) . '-' . (int) $index,
				'data'        => $fields,
			);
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
		// Read the phone before the account meta and email rows are removed.
		$recovery_phones = self::recovery_phones( $email, $user );

		if ( $user ) {
			$phone    = (string) get_user_meta( $user->ID, 'checkflow_phone', true );
			$verified = (string) get_user_meta( $user->ID, 'checkflow_phone_verified', true );
			delete_user_meta( $user->ID, 'checkflow_phone' );
			delete_user_meta( $user->ID, 'checkflow_phone_verified' );
			delete_user_meta( $user->ID, 'checkflow_otp' );
			if ( '' !== $phone ) {
				// A pending one-time code is a transient keyed by the phone.
				$normalized = checkflow_normalize_phone( $phone, (string) checkflow_setting( 'default_country', '' ) );
				delete_transient( 'checkflow_otp_' . md5( $normalized ? $normalized : $phone ) );
			}
			if ( '' !== $phone || '' !== $verified ) {
				$removed = true;
			}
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
			if ( $recovery_phones ) {
				$extra = $wpdb->query( $wpdb->prepare( "DELETE FROM {$recoveries} WHERE email = '' AND phone IN (" . implode( ',', array_fill( 0, count( $recovery_phones ), '%s' ) ) . ')', ...$recovery_phones ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$deleted += (int) $extra;
			}
			if ( $deleted ) {
				$removed    = true;
				$messages[] = __( 'Removed captured abandoned checkout records.', 'checkflow' );
			}
		}

		$stored = get_option( Checkflow_Branches::FAILED_EMAILS_OPTION, array() );
		if ( is_array( $stored ) && $stored ) {
			$kept  = array();
			$hits  = 0;
			foreach ( $stored as $row ) {
				if ( self::row_has_email( $row, strtolower( $email ) ) ) {
					$hits++;
					continue;
				}
				$kept[] = $row;
			}
			if ( $hits ) {
				update_option( Checkflow_Branches::FAILED_EMAILS_OPTION, $kept, false );
				$removed    = true;
				$messages[] = sprintf(
					/* translators: %d number of stored failed lead emails */
					_n( 'Removed %d stored failed lead email.', 'Removed %d stored failed lead emails.', $hits, 'checkflow' ),
					$hits
				);
			}
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Normalized phone numbers tied to an email address.
	 *
	 * Uses the phone stored on the customer account and the phones captured
	 * on recovery rows with this email, so a recovery row whose email is
	 * empty but whose phone was captured can still be found.
	 *
	 * @param string       $email Email.
	 * @param WP_User|null $user  User for the email, when one exists.
	 * @return string[]
	 */
	protected static function recovery_phones( $email, $user = null ) {
		global $wpdb;
		$phones  = array();
		$country = (string) checkflow_setting( 'default_country', '' );
		$add     = function ( $phone ) use ( &$phones, $country ) {
			$phone = trim( (string) $phone );
			if ( '' === $phone ) {
				return;
			}
			$phones[] = $phone;
			$normalized = checkflow_normalize_phone( $phone, $country );
			if ( '' !== $normalized ) {
				$phones[] = $normalized;
			}
		};
		if ( $user ) {
			$add( get_user_meta( $user->ID, 'checkflow_phone', true ) );
		}
		$recoveries = Checkflow_Schema::table( 'recoveries' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $recoveries ) ) ) {
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT phone FROM {$recoveries} WHERE email = %s AND phone <> ''", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $rows as $phone ) {
				$add( $phone );
			}
		}
		return array_values( array_unique( $phones ) );
	}

	/**
	 * Stored failed lead emails whose submitted values name this address.
	 *
	 * @param string $email Email.
	 * @return array[]
	 */
	protected static function failed_lead_rows( $email ) {
		$rows  = array();
		$email = strtolower( (string) $email );
		if ( '' === $email || ! class_exists( 'Checkflow_Branches' ) ) {
			return $rows;
		}
		foreach ( Checkflow_Branches::failed_emails() as $index => $row ) {
			if ( self::row_has_email( $row, $email ) ) {
				$rows[ $index ] = $row;
			}
		}
		return $rows;
	}

	/**
	 * Whether a stored failure submitted exactly this address.
	 *
	 * Values are compared as whole sanitized addresses, not as substrings:
	 * notlead@example.com must not match lead@example.com.
	 *
	 * @param array  $row   Stored failure.
	 * @param string $email Email.
	 * @return bool
	 */
	protected static function row_has_email( $row, $email ) {
		$email = strtolower( trim( (string) $email ) );
		if ( ! is_array( $row ) || '' === $email ) {
			return false;
		}
		foreach ( self::submitted_values( isset( $row['data'] ) ? $row['data'] : array() ) as $value ) {
			$candidate = strtolower( sanitize_email( trim( $value ) ) );
			if ( '' !== $candidate && $candidate === $email ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Flatten submitted form values into name => string pairs.
	 *
	 * @param mixed  $data   Submitted data.
	 * @param string $prefix Parent key for nested arrays.
	 * @return array
	 */
	protected static function submitted_values( $data, $prefix = '' ) {
		$values = array();
		foreach ( (array) $data as $key => $value ) {
			$name = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( is_array( $value ) ) {
				$values += self::submitted_values( $value, $name );
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? '1' : '0';
			}
			$values[ $name ] = (string) $value;
		}
		return $values;
	}
}
