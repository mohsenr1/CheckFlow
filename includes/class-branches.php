<?php
/**
 * Per-step branches: conditional redirects and outbound webhooks.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Evaluates branches when data moves from one step to the next and fires
 * merchant-configured HTTP hooks with the submitted data.
 */
class Checkflow_Branches {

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
			$url      = isset( $row['webhook_url'] ) ? esc_url_raw( trim( (string) $row['webhook_url'] ) ) : '';
			$redirect = isset( $row['redirect_step'] ) ? sanitize_key( $row['redirect_step'] ) : '';
			if ( '' === $url && '' === $redirect ) {
				continue;
			}
			$schema = $url ? wp_parse_url( $url, PHP_URL_SCHEME ) : '';
			if ( $url && ! in_array( strtolower( (string) $schema ), array( 'http', 'https' ), true ) ) {
				$url = '';
			}
			$branches[] = array(
				'label'          => isset( $row['label'] ) ? sanitize_text_field( $row['label'] ) : '',
				'rules'          => isset( $row['rules'] ) && is_array( $row['rules'] ) ? $row['rules'] : array(),
				'webhook_url'    => $url,
				'webhook_method' => isset( $row['webhook_method'] ) && 'GET' === strtoupper( (string) $row['webhook_method'] ) ? 'GET' : 'POST',
				'payload'        => isset( $row['payload'] ) && is_array( $row['payload'] ) ? $row['payload'] : array(),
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
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}
		$funnel = Checkflow_Resolver::funnel();
		$step   = Checkflow_Resolver::step();
		if ( ! $funnel || ! $step ) {
			return;
		}

		$from = '';
		if ( isset( $_POST['cf_from'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$from = sanitize_key( wp_unslash( $_POST['cf_from'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		} elseif ( isset( $_GET['cf_from'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$from = sanitize_key( wp_unslash( $_GET['cf_from'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( '' === $from ) {
			return;
		}

		$source = $funnel->step( $from );
		if ( ! $source ) {
			return;
		}

		$data = Checkflow_Capture::request_data();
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
	 * Send the branch webhook.
	 *
	 * @param array          $branch Branch.
	 * @param Checkflow_Step $step   Source step.
	 * @param array          $data   Submitted data.
	 * @return bool
	 */
	public static function fire( $branch, $step, $data ) {
		$url = isset( $branch['webhook_url'] ) ? (string) $branch['webhook_url'] : '';
		if ( '' === $url ) {
			return false;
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

		if ( 'GET' === $branch['webhook_method'] ) {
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

		return ! is_wp_error( $response );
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
			if ( ! is_scalar( $value ) ) {
				return $value;
			}
			$value = (string) $value;
			$value = str_replace(
				array( '{{step}}', '{{funnel}}' ),
				array( $step->key, $step->funnel ? $step->funnel->slug : '' ),
				$value
			);
			return preg_replace_callback(
				'/\{\{data\.([A-Za-z0-9_.\-]+)\}\}/',
				function ( $matches ) use ( $data ) {
					return Checkflow_Capture::string_for_token( $data, $matches[1] );
				},
				$value
			);
		};

		$out = array();
		foreach ( $payload as $key => $value ) {
			$out[ $key ] = is_array( $value ) ? self::tokens( $value, $step, $data ) : $replace( $value );
		}
		return $out;
	}
}
