<?php
/**
 * Per-step branches: conditional redirects and outbound webhooks.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Evaluates branches when data moves from one step to the next and hands the
 * submission to the merchant's own apps: an HTTP webhook (a CRM's inbound
 * hook) or a plain-text email to an inbox.
 */
class Checkflow_Branches {

	/** Option holding recent lead-email failures, newest first. */
	const FAILED_EMAILS_OPTION = 'checkflow_failed_branch_emails';

	/** Default number of failures to keep for inspection. */
	const FAILED_EMAILS_LIMIT = 200;

	/** Option counting failures dropped once the stored list was full. */
	const FAILED_EMAILS_DROPS_OPTION = 'checkflow_failed_branch_email_drops';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'template_redirect', array( __CLASS__, 'handle_incoming' ), 5 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_skip_step' ), 6 );
	}

	/**
	 * Send a shopper past a step whose visibility conditions are not met.
	 *
	 * Handles direct links to a hidden step; the same conditions already make
	 * it invisible to normal navigation.
	 *
	 * @return void
	 */
	public static function maybe_skip_step() {
		if ( is_admin() || wp_doing_ajax() || checkflow_is_preview_request() ) {
			return;
		}
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) ) {
			return;
		}
		$funnel = Checkflow_Resolver::funnel();
		$step   = Checkflow_Resolver::step();
		if ( ! $funnel || ! $step || Checkflow_Conditions::step_matches( $step ) ) {
			return;
		}
		$skips = isset( $_GET['cf_skip'] ) ? absint( $_GET['cf_skip'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $skips >= 5 ) {
			return;
		}
		$next = $funnel->next_step( $step );
		if ( ! $next || $next->key === $step->key ) {
			return;
		}
		nocache_headers();
		wp_safe_redirect( add_query_arg( 'cf_skip', $skips + 1, $next->url() ), 302 );
		exit;
	}

	/**
	 * Normalized branch configuration for a step.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array
	 */
	public static function branches( $step ) {
		if ( ! $step ) {
			return array();
		}
		$variant  = Checkflow_Variants::for_step( $step );
		$settings = $step->settings_for( $variant );
		$rows     = isset( $settings['branches'] ) && is_array( $settings['branches'] ) ? $settings['branches'] : array();
		$branches = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$url      = isset( $row['webhook_url'] ) && is_scalar( $row['webhook_url'] ) ? esc_url_raw( trim( (string) $row['webhook_url'] ) ) : '';
			$redirect = isset( $row['redirect_step'] ) && is_scalar( $row['redirect_step'] ) ? sanitize_key( (string) $row['redirect_step'] ) : '';
			$email    = isset( $row['notify_email'] ) && is_scalar( $row['notify_email'] ) ? sanitize_email( (string) $row['notify_email'] ) : '';
			$schema   = $url ? wp_parse_url( $url, PHP_URL_SCHEME ) : '';
			if ( $url && ! in_array( strtolower( (string) $schema ), array( 'http', 'https' ), true ) ) {
				$url = '';
			}
			if ( '' === $url && '' === $redirect && '' === $email ) {
				continue;
			}
			$branches[] = array(
				'label'          => isset( $row['label'] ) && is_scalar( $row['label'] ) ? sanitize_text_field( (string) $row['label'] ) : '',
				'rules'          => isset( $row['rules'] ) && is_array( $row['rules'] ) ? $row['rules'] : array(),
				'webhook_url'    => $url,
				'webhook_method' => isset( $row['webhook_method'] ) && is_scalar( $row['webhook_method'] ) && 'GET' === strtoupper( (string) $row['webhook_method'] ) ? 'GET' : 'POST',
				'payload'        => isset( $row['payload'] ) && is_array( $row['payload'] ) ? $row['payload'] : array(),
				'notify_email'   => $email,
				'notify_subject' => isset( $row['notify_subject'] ) && is_scalar( $row['notify_subject'] ) ? sanitize_text_field( (string) $row['notify_subject'] ) : '',
				'notify_body'    => isset( $row['notify_body'] ) && is_scalar( $row['notify_body'] ) ? sanitize_textarea_field( (string) $row['notify_body'] ) : '',
				'redirect_step'  => $redirect,
			);
		}

		return $branches;
	}

	/**
	 * First branch whose rules match the submitted data.
	 *
	 * @param array               $branches Branches.
	 * @param array               $data     Submitted data.
	 * @param Checkflow_Step|null $step     Source step.
	 * @return array|null
	 */
	public static function match( $branches, $data, $step = null ) {
		if ( empty( $branches ) ) {
			return null;
		}
		$context              = Checkflow_Conditions::context();
		$context['data']      = $data;
		$context['submitted'] = $data;
		if ( $step ) {
			$context['step']['key']  = $step->key;
			$context['step']['type'] = $step->type;
		}

		foreach ( $branches as $branch ) {
			if ( empty( $branch['rules'] ) || Checkflow_Conditions::evaluate( $branch['rules'], $context ) ) {
				return $branch;
			}
		}
		return null;
	}

	/**
	 * React to data arriving on a step from a previous step.
	 *
	 * @return void
	 */
	public static function handle_incoming() {
		if ( is_admin() || wp_doing_ajax() || checkflow_is_preview_request() ) {
			return;
		}
		$funnel = Checkflow_Resolver::funnel();
		$step   = Checkflow_Resolver::step();
		if ( ! $funnel || ! $step ) {
			return;
		}

		$from_raw = null;
		if ( isset( $_POST['cf_from'] ) && is_scalar( $_POST['cf_from'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with sanitize_key() below.
			$from_raw = wp_unslash( $_POST['cf_from'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with sanitize_key() below.
		} elseif ( isset( $_GET['cf_from'] ) && is_scalar( $_GET['cf_from'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with sanitize_key() below.
			$from_raw = wp_unslash( $_GET['cf_from'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with sanitize_key() below.
		}
		$from = null !== $from_raw ? sanitize_key( (string) $from_raw ) : '';
		if ( '' === $from ) {
			return;
		}

		$source = $funnel->step( $from );
		if ( ! $source ) {
			return;
		}
		if ( Checkflow_Auth::step_blocked( $funnel, $source ) ) {
			nocache_headers();
			wp_safe_redirect( $source->url(), 303 );
			exit;
		}

		$data  = Checkflow_Capture::request_data();
		$check = Checkflow_Forms::check_incoming( $source, $data );
		if ( 'spam' === $check['status'] || 'duplicate' === $check['status'] ) {
			return;
		}
		if ( 'error' === $check['status'] ) {
			Checkflow_Forms::flash_error( $source, $data, $check['errors'] );
			nocache_headers();
			wp_safe_redirect( $source->url(), 303 );
			exit;
		}
		Checkflow_Forms::mark_incoming( $source, $data, isset( $check['signature'] ) ? $check['signature'] : '' );
		Checkflow_Capture::remember( $source->key, $data );

		$branch = self::match( self::branches( $source ), $data, $source );
		if ( ! $branch ) {
			return;
		}

		self::fire( $branch, $source, $data );

		if ( '' === $branch['redirect_step'] ) {
			return;
		}
		$target = $funnel->step( $branch['redirect_step'] );
		if ( ! $target || $target->id === $step->id ) {
			return;
		}
		nocache_headers();
		wp_safe_redirect( $target->url(), 302 );
		exit;
	}

	/**
	 * Dispatch a branch: its email notification and/or webhook.
	 *
	 * A CRM that accepts inbound email needs no integration, and a CRM with an
	 * inbound webhook uses the payload. Both read the same tokens, so a
	 * merchant can file the lead either way.
	 *
	 * @param array          $branch Branch.
	 * @param Checkflow_Step $step   Source step.
	 * @param array          $data   Submitted data.
	 * @return bool Whether the email was accepted or the webhook dispatched.
	 */
	public static function fire( $branch, $step, $data ) {
		$dispatched = false;

		if ( ! empty( $branch['notify_email'] ) ) {
			$dispatched = self::notify( $branch, $step, $data );
		}

		$url = isset( $branch['webhook_url'] ) ? (string) $branch['webhook_url'] : '';
		if ( '' === $url ) {
			return $dispatched;
		}

		$payload = apply_filters(
			'checkflow_webhook_payload',
			array(
				'event'        => 'checkflow.step_submitted',
				'funnel'       => $step->funnel ? $step->funnel->slug : '',
				'funnel_id'    => (int) $step->funnel_id,
				'step'         => $step->key,
				'step_id'      => (int) $step->id,
				'branch'       => isset( $branch['label'] ) ? $branch['label'] : '',
				'data'         => $data,
				'submitted_at' => gmdate( 'c' ),
			),
			$branch,
			$step
		);

		if ( ! empty( $branch['payload'] ) && is_array( $branch['payload'] ) ) {
			$payload = array_replace_recursive( $payload, self::tokens( $branch['payload'], $step, $data ) );
		}

		$body = wp_json_encode( $payload );
		$args = array(
			'timeout'  => 5,
			'blocking' => false,
			'headers'  => array( 'Content-Type' => 'application/json; charset=utf-8' ),
			'body'     => $body,
		);

		// Local development hosts are blocked by WordPress' safe HTTP helpers.
		$dev = 'local' === wp_get_environment_type();
		if ( $dev ) {
			add_filter( 'http_request_host_is_external', '__return_true' );
		}

		$method = isset( $branch['webhook_method'] ) && is_scalar( $branch['webhook_method'] ) ? strtoupper( (string) $branch['webhook_method'] ) : 'POST';
		if ( 'GET' === $method ) {
			$response = wp_safe_remote_get(
				add_query_arg( array( 'checkflow_payload' => rawurlencode( (string) $body ) ), $url ),
				$args
			);
		} else {
			$response = wp_safe_remote_post( $url, $args );
		}

		if ( $dev ) {
			remove_filter( 'http_request_host_is_external', '__return_true' );
		}

		/**
		 * Fires after a branch webhook has been dispatched.
		 *
		 * @param array          $branch   Branch config.
		 * @param Checkflow_Step $step     Source step.
		 * @param array          $data     Submitted data.
		 * @param mixed          $response HTTP response or WP_Error.
		 */
		do_action( 'checkflow_step_webhook', $branch, $step, $data, $response );

		return $dispatched || ! is_wp_error( $response );
	}

	/**
	 * Email a branch's destination (a CRM inbox or the merchant's own inbox).
	 *
	 * @param array          $branch Branch.
	 * @param Checkflow_Step $step   Source step.
	 * @param array          $data   Submitted data.
	 * @return bool
	 */
	protected static function notify( $branch, $step, $data ) {
		$to = isset( $branch['notify_email'] ) ? sanitize_email( (string) $branch['notify_email'] ) : '';

		$funnel  = $step->funnel ? $step->funnel : null;
		$subject = isset( $branch['notify_subject'] ) ? trim( self::replace_tokens( (string) $branch['notify_subject'], $step, $data ) ) : '';
		if ( '' === $subject ) {
			$subject = sprintf(
				/* translators: 1: step name, 2: funnel name */
				__( 'New lead: %1$s in %2$s', 'checkflow' ),
				'' !== (string) $step->title ? $step->title : $step->key,
				$funnel && '' !== $funnel->name ? $funnel->name : __( 'Checkflow funnel', 'checkflow' )
			);
		}

		$message = isset( $branch['notify_body'] ) ? trim( (string) $branch['notify_body'] ) : '';
		$message = '' !== $message ? self::replace_tokens( $message, $step, $data ) : self::summary( $step, $data );

		if ( '' === $to ) {
			self::record_failure(
				array(
					'to'      => '',
					'subject' => $subject,
					'message' => $message,
				),
				$step,
				$data,
				__( 'The branch has no valid recipient address, so the lead email was not sent.', 'checkflow' )
			);
			return false;
		}

		/**
		 * Filter the branch email before it is sent.
		 *
		 * @param array          $email  to, subject, message.
		 * @param array          $branch Branch.
		 * @param Checkflow_Step $step   Source step.
		 * @param array          $data   Submitted data.
		 */
		$email = apply_filters(
			'checkflow_branch_email',
			array(
				'to'      => $to,
				'subject' => $subject,
				'message' => $message,
			),
			$branch,
			$step,
			$data
		);
		if ( ! is_array( $email ) || empty( $email['to'] ) ) {
			self::record_failure(
				array(
					'to'      => $to,
					'subject' => $subject,
					'message' => $message,
				),
				$step,
				$data,
				__( 'The branch email filter removed the recipient address, so the lead email was not sent.', 'checkflow' )
			);
			return false;
		}

		$mail_error = '';
		$capture    = static function ( $error ) use ( &$mail_error ) {
			if ( is_wp_error( $error ) ) {
				$mail_error = $error->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $capture );
		try {
			$sent = wp_mail(
				$email['to'],
				isset( $email['subject'] ) ? (string) $email['subject'] : $subject,
				isset( $email['message'] ) ? (string) $email['message'] : $message,
				array( 'Content-Type: text/plain; charset=UTF-8' )
			);
		} catch ( \Throwable $throwable ) {
			$sent       = false;
			$mail_error = $throwable->getMessage();
		} finally {
			remove_action( 'wp_mail_failed', $capture );
		}

		if ( ! $sent ) {
			self::record_failure( $email, $step, $data, $mail_error );
		}

		/**
		 * Fires after a branch email has been handed to wp_mail().
		 *
		 * @param array          $branch Branch config.
		 * @param Checkflow_Step $step   Source step.
		 * @param array          $data   Submitted data.
		 * @param bool           $sent   Whether wp_mail() accepted it.
		 */
		do_action( 'checkflow_step_email', $branch, $step, $data, $sent );

		return (bool) $sent;
	}

	/**
	 * Keep a failed lead email so the submission is not lost with the request.
	 *
	 * @param array          $email Filtered email (to, subject, message).
	 * @param Checkflow_Step $step  Source step.
	 * @param array          $data  Submitted data.
	 * @param string         $error Mail error, when WordPress supplied one.
	 * @return void
	 */
	protected static function record_failure( $email, $step, $data, $error ) {
		$funnel    = $step->funnel ? $step->funnel : null;
		$recipient = isset( $email['to'] ) ? $email['to'] : '';
		$recipient = is_array( $recipient ) ? implode( ', ', array_map( 'sanitize_email', $recipient ) ) : sanitize_email( (string) $recipient );
		$row       = array(
			'time'      => time(),
			'to'        => $recipient,
			'subject'   => isset( $email['subject'] ) ? sanitize_text_field( (string) $email['subject'] ) : '',
			'error'     => '' !== trim( (string) $error ) ? sanitize_text_field( (string) $error ) : __( 'wp_mail() returned false without an error message.', 'checkflow' ),
			'funnel'    => $funnel && '' !== (string) $funnel->name ? $funnel->name : '',
			'funnel_id' => $funnel ? (int) $funnel->id : 0,
			'step'      => '' !== (string) $step->title ? $step->title : $step->key,
			'step_id'   => (int) $step->id,
			'data'      => is_array( $data ) ? $data : array(),
		);

		$limit = self::failed_email_limit();
		$rows  = get_option( self::FAILED_EMAILS_OPTION, array() );
		$rows  = is_array( $rows ) ? $rows : array();
		array_unshift( $rows, $row );
		$dropped = max( 0, count( $rows ) - $limit );
		if ( $dropped ) {
			$drops          = self::failed_email_drops();
			$drops['count'] = $drops['count'] + $dropped;
			$drops['time']  = time();
			update_option( self::FAILED_EMAILS_DROPS_OPTION, $drops, false );
			checkflow_log(
				sprintf(
					/* translators: 1: number dropped, 2: limit */
					__( '%1$d older failed lead email(s) were dropped because the stored list reached its limit of %2$d. Raise “Failed lead emails to keep” in Checkflow → Settings.', 'checkflow' ),
					$dropped,
					$limit
				),
				'error'
			);
		}
		update_option( self::FAILED_EMAILS_OPTION, array_slice( $rows, 0, $limit ), false );

		checkflow_log(
			sprintf(
				/* translators: 1: recipient, 2: funnel, 3: step, 4: error */
				__( 'Lead email to %1$s failed for “%2$s” / “%3$s”: %4$s', 'checkflow' ),
				$row['to'],
				$row['funnel'],
				$row['step'],
				$row['error']
			),
			'error'
		);
	}

	/**
	 * Recent lead-email failures, newest first.
	 *
	 * @return array[]
	 */
	public static function failed_emails() {
		$rows = get_option( self::FAILED_EMAILS_OPTION, array() );
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
	}

	/**
	 * How many failed lead emails are kept before the oldest is dropped.
	 *
	 * The default covers a long mail outage; the setting and the
	 * `checkflow_failed_email_limit` filter can raise or lower it.
	 *
	 * @return int
	 */
	public static function failed_email_limit() {
		$limit = (int) checkflow_setting( 'failed_email_limit', self::FAILED_EMAILS_LIMIT );
		$limit = (int) apply_filters( 'checkflow_failed_email_limit', $limit );
		return max( 1, min( 5000, $limit ) );
	}

	/**
	 * Failures dropped because the stored list was full.
	 *
	 * @return array{count:int,time:int}
	 */
	public static function failed_email_drops() {
		$drops = get_option( self::FAILED_EMAILS_DROPS_OPTION, array() );
		$drops = is_array( $drops ) ? $drops : array();
		return array(
			'count' => isset( $drops['count'] ) ? (int) $drops['count'] : 0,
			'time'  => isset( $drops['time'] ) ? (int) $drops['time'] : 0,
		);
	}

	/**
	 * Forget the stored lead-email failures and the drop count.
	 *
	 * @return void
	 */
	public static function clear_failed_emails() {
		delete_option( self::FAILED_EMAILS_OPTION );
		delete_option( self::FAILED_EMAILS_DROPS_OPTION );
	}

	/**
	 * Forget one stored lead-email failure.
	 *
	 * @param int $index Position in the stored list, newest first.
	 * @return bool Whether a failure was removed.
	 */
	public static function forget_failed_email( $index ) {
		$index = (int) $index;
		$rows  = get_option( self::FAILED_EMAILS_OPTION, array() );
		$rows  = is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
		if ( ! isset( $rows[ $index ] ) ) {
			return false;
		}
		unset( $rows[ $index ] );
		update_option( self::FAILED_EMAILS_OPTION, array_values( $rows ), false );
		return true;
	}

	/**
	 * Send a stored failed lead email again.
	 *
	 * The saved step and branch are read when they still exist, so the current
	 * subject, body and tokens are used; otherwise the stored subject and a
	 * summary of the stored data go to the same recipients. A failure can hold
	 * several comma-separated addresses (a branch filter may return an array),
	 * so each one is sent separately. The record is removed only when every
	 * delivery is accepted; if any fails it stays, narrowed to the addresses
	 * that still need the email, with the new error.
	 *
	 * @param int $index Position in the stored list, newest first.
	 * @return true|WP_Error
	 */
	public static function resend_failed_email( $index ) {
		$index = (int) $index;
		$rows  = get_option( self::FAILED_EMAILS_OPTION, array() );
		$rows  = is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
		if ( ! isset( $rows[ $index ] ) ) {
			return new WP_Error( 'checkflow_failure_missing', __( 'That stored failure is no longer there.', 'checkflow' ) );
		}

		$email = self::failure_email( $rows[ $index ] );
		if ( ! $email || empty( $email['to'] ) ) {
			return new WP_Error( 'checkflow_failure_recipient', __( 'That stored failure has no recipient address to send to.', 'checkflow' ) );
		}

		$failed = array();
		$errors = array();
		foreach ( (array) $email['to'] as $recipient ) {
			$mail_error = '';
			$capture    = static function ( $error ) use ( &$mail_error ) {
				if ( is_wp_error( $error ) ) {
					$mail_error = $error->get_error_message();
				}
			};
			add_action( 'wp_mail_failed', $capture );
			try {
				$sent = wp_mail( $recipient, $email['subject'], $email['message'], array( 'Content-Type: text/plain; charset=UTF-8' ) );
			} catch ( \Throwable $throwable ) {
				$sent       = false;
				$mail_error = $throwable->getMessage();
			} finally {
				remove_action( 'wp_mail_failed', $capture );
			}
			if ( $sent ) {
				continue;
			}
			$failed[] = $recipient;
			$errors[] = '' !== trim( (string) $mail_error ) ? sanitize_text_field( (string) $mail_error ) : __( 'wp_mail() returned false without an error message.', 'checkflow' );
		}

		if ( ! $failed ) {
			unset( $rows[ $index ] );
			update_option( self::FAILED_EMAILS_OPTION, array_values( $rows ), false );
			return true;
		}

		$rows[ $index ]['time']  = time();
		$rows[ $index ]['to']    = implode( ', ', $failed );
		$rows[ $index ]['error'] = sanitize_text_field(
			sprintf(
				/* translators: 1: recipient addresses, 2: mail error */
				__( 'Resend failed for %1$s: %2$s', 'checkflow' ),
				implode( ', ', $failed ),
				implode( ' ', array_unique( $errors ) )
			)
		);
		update_option( self::FAILED_EMAILS_OPTION, $rows, false );

		return new WP_Error( 'checkflow_failure_resend', $rows[ $index ]['error'] );
	}

	/**
	 * Rebuild a stored failure into an email.
	 *
	 * @param array $row Stored failure.
	 * @return array|null to (address list), subject, message.
	 */
	protected static function failure_email( $row ) {
		$recipients = self::failure_recipients( $row );
		if ( ! $recipients ) {
			return null;
		}

		$data    = isset( $row['data'] ) && is_array( $row['data'] ) ? $row['data'] : array();
		$funnel  = isset( $row['funnel'] ) ? (string) $row['funnel'] : '';
		$step    = isset( $row['step'] ) ? (string) $row['step'] : '';
		$subject = isset( $row['subject'] ) ? trim( (string) $row['subject'] ) : '';
		$message = '';
		$saved   = self::failed_step( $row );
		$branch  = null;
		if ( $saved ) {
			foreach ( $recipients as $recipient ) {
				$branch = self::failed_branch( $saved, $recipient );
				if ( $branch ) {
					break;
				}
			}
		}

		if ( $saved && $branch ) {
			if ( ! empty( $branch['notify_subject'] ) ) {
				$subject = trim( self::replace_tokens( (string) $branch['notify_subject'], $saved, $data ) );
			}
			if ( ! empty( $branch['notify_body'] ) ) {
				$message = trim( self::replace_tokens( (string) $branch['notify_body'], $saved, $data ) );
			}
		}

		if ( '' === $subject ) {
			$subject = sprintf(
				/* translators: 1: step name, 2: funnel name */
				__( 'New lead: %1$s in %2$s', 'checkflow' ),
				'' !== $step ? $step : '—',
				'' !== $funnel ? $funnel : __( 'Checkflow funnel', 'checkflow' )
			);
		}

		if ( '' === $message ) {
			$message = $saved ? self::summary( $saved, $data ) : implode( "\n", self::summary_lines( $funnel, $step, $data ) );
		}

		return array(
			'to'      => $recipients,
			'subject' => $subject,
			'message' => $message,
		);
	}

	/**
	 * Valid addresses stored in a failure's recipient field.
	 *
	 * A branch email filter may return an array of recipients, which is stored
	 * comma-separated, so the field can hold more than one address.
	 *
	 * @param array $row Stored failure.
	 * @return string[]
	 */
	protected static function failure_recipients( $row ) {
		$raw = isset( $row['to'] ) ? $row['to'] : '';
		if ( is_array( $raw ) ) {
			$raw = implode( ', ', array_map( 'strval', $raw ) );
		}
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return array();
		}

		$recipients = array();
		foreach ( preg_split( '/[,;]+/', $raw ) as $part ) {
			$email = sanitize_email( trim( (string) $part ) );
			if ( '' !== $email && is_email( $email ) && ! in_array( $email, $recipients, true ) ) {
				$recipients[] = $email;
			}
		}
		return $recipients;
	}

	/**
	 * The step a stored failure came from, when it still exists.
	 *
	 * @param array $row Stored failure.
	 * @return Checkflow_Step|null
	 */
	protected static function failed_step( $row ) {
		$step_id = isset( $row['step_id'] ) ? (int) $row['step_id'] : 0;
		if ( ! $step_id || ! class_exists( 'Checkflow_Repository' ) ) {
			return null;
		}
		$step = Checkflow_Repository::get_step( $step_id );
		return $step ? $step : null;
	}

	/**
	 * The branch on that step that emails the stored recipient.
	 *
	 * @param Checkflow_Step $step Step.
	 * @param string         $to   Recipient.
	 * @return array|null
	 */
	protected static function failed_branch( $step, $to ) {
		foreach ( self::branches( $step ) as $branch ) {
			$email = isset( $branch['notify_email'] ) ? sanitize_email( (string) $branch['notify_email'] ) : '';
			if ( '' !== $email && $email === $to ) {
				return $branch;
			}
		}
		return null;
	}

	/**
	 * Plain-text summary of a submission, used when a branch has no body.
	 *
	 * @param Checkflow_Step $step Step.
	 * @param array          $data Submitted data.
	 * @return string
	 */
	protected static function summary( $step, $data ) {
		$funnel = $step->funnel ? $step->funnel : null;
		return implode(
			"\n",
			self::summary_lines(
				$funnel && '' !== $funnel->name ? $funnel->name : '',
				'' !== (string) $step->title ? $step->title : $step->key,
				$data
			)
		);
	}

	/**
	 * Summary lines for a submission.
	 *
	 * @param string $funnel Funnel name.
	 * @param string $step   Step name.
	 * @param array  $data   Submitted data.
	 * @return string[]
	 */
	protected static function summary_lines( $funnel, $step, $data ) {
		$lines   = array();
		$lines[] = sprintf( /* translators: %s funnel name */ __( 'Funnel: %s', 'checkflow' ), '' !== (string) $funnel ? $funnel : '—' );
		$lines[] = sprintf( /* translators: %s step name */ __( 'Step: %s', 'checkflow' ), '' !== (string) $step ? $step : '—' );
		$lines[] = '';
		foreach ( (array) $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = implode( ', ', array_map( 'strval', $value ) );
			}
			$lines[] = $key . ': ' . (string) $value;
		}
		return $lines;
	}

	/**
	 * Replace {{step}}, {{funnel}} and {{data.key}} tokens in a payload map.
	 *
	 * @param array          $payload Payload.
	 * @param Checkflow_Step $step    Step.
	 * @param array          $data    Submitted data.
	 * @return array
	 */
	protected static function tokens( $payload, $step, $data ) {
		$replace = function ( $value ) use ( $step, $data ) {
			return is_scalar( $value ) ? self::replace_tokens( (string) $value, $step, $data ) : $value;
		};

		$out = array();
		foreach ( $payload as $key => $value ) {
			$out[ $key ] = is_array( $value ) ? self::tokens( $value, $step, $data ) : $replace( $value );
		}
		return $out;
	}

	/**
	 * Replace {{step}}, {{funnel}} and {{data.key}} tokens in a string.
	 *
	 * @param string         $value Value.
	 * @param Checkflow_Step $step  Step.
	 * @param array          $data  Submitted data.
	 * @return string
	 */
	protected static function replace_tokens( $value, $step, $data ) {
		$value = str_replace(
			array( '{{step}}', '{{funnel}}' ),
			array( $step->key, $step->funnel ? $step->funnel->slug : '' ),
			(string) $value
		);
		return preg_replace_callback(
			'/\{\{data\.([A-Za-z0-9_.\-]+)\}\}/',
			function ( $matches ) use ( $data ) {
				return Checkflow_Capture::string_for_token( $data, $matches[1] );
			},
			$value
		);
	}
}
