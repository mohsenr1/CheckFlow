<?php
/**
 * SMS delivery for one-time codes.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Gateway-agnostic SMS sender.
 *
 * Any provider can be used through the `checkflow_sms_send` filter, or the
 * built-in generic HTTP gateway (point it at Twilio, Vonage, Kavenegar,
 * an internal API, etc.).
 */
class Checkflow_Sms {

	/**
	 * Provider presets offered in Settings.
	 *
	 * A preset only fills the endpoint, method, headers and body; every send
	 * still goes through the same HTTP path, so a provider outage or a custom
	 * gateway behaves identically.
	 *
	 * @return array[]
	 */
	public static function presets() {
		return array(
			''          => array( 'label' => __( 'Custom / manual', 'checkflow' ) ),
			'twilio'    => array(
				'label'    => __( 'Twilio', 'checkflow' ),
				'endpoint' => 'https://api.twilio.com/2010-04-01/Accounts/{{api_key}}/Messages.json',
				'method'   => 'POST',
				'headers'  => "Content-Type: application/x-www-form-urlencoded",
				'body'     => 'To={{phone}}&From={{from}}&Body={{message}}',
			),
			'vonage'    => array(
				'label'    => __( 'Vonage (Nexmo)', 'checkflow' ),
				'endpoint' => 'https://rest.nexmo.com/sms/json',
				'method'   => 'POST',
				'headers'  => "Content-Type: application/x-www-form-urlencoded",
				'body'     => 'api_key={{api_key}}&api_secret={{secret}}&from={{from}}&to={{phone}}&text={{message}}',
			),
			'kavenegar' => array(
				'label'    => __( 'Kavenegar', 'checkflow' ),
				'endpoint' => 'https://api.kavenegar.com/v1/{{api_key}}/sms/send.json',
				'method'   => 'POST',
				'headers'  => "Content-Type: application/x-www-form-urlencoded",
				'body'     => 'receptor={{phone}}&sender={{from}}&message={{message}}',
			),
		);
	}

	/**
	 * Write a preset into the stored gateway settings.
	 *
	 * @param string $preset Preset id.
	 * @return bool Whether the preset was applied.
	 */
	public static function apply_preset( $preset ) {
		$presets = self::presets();
		if ( ! isset( $presets[ $preset ] ) || empty( $presets[ $preset ]['endpoint'] ) ) {
			return false;
		}
		$config = $presets[ $preset ];
		Checkflow_Settings::update(
			array(
				'sms_gateway'      => 'http',
				'sms_preset'       => $preset,
				'sms_endpoint'     => $config['endpoint'],
				'sms_method'       => $config['method'],
				'sms_headers'      => $config['headers'],
				'sms_body'         => $config['body'],
				'sms_success_status' => 200,
			)
		);
		return true;
	}

	/**
	 * Send a message.
	 *
	 * @param string $phone   Normalized phone number.
	 * @param string $message Message.
	 * @param array  $context Extra context (code, funnel).
	 * @return true|WP_Error
	 */
	public static function send( $phone, $message, $context = array() ) {
		/**
		 * Short-circuit SMS delivery. Return true on success, WP_Error on failure.
		 *
		 * @param true|WP_Error|null $handled Result.
		 * @param string             $phone   Phone.
		 * @param string             $message Message.
		 * @param array              $context Context.
		 */
		$handled = apply_filters( 'checkflow_sms_send', null, $phone, $message, $context );
		if ( true === $handled ) {
			checkflow_log( 'SMS sent to ' . $phone . ' via filter.', 'info' );
			return true;
		}
		if ( is_wp_error( $handled ) ) {
			return $handled;
		}

		$gateway = (string) checkflow_setting( 'sms_gateway', 'log' );

		if ( 'none' === $gateway ) {
			return new WP_Error( 'checkflow_sms_disabled', __( 'SMS delivery is not configured.', 'checkflow' ) );
		}

		if ( 'log' === $gateway ) {
			// A one-time code is a password: keep it out of the stored log
			// outside a local development site.
			$logged = $message;
			if ( ! empty( $context['code'] ) && 'local' !== wp_get_environment_type() ) {
				$logged = str_replace( (string) $context['code'], '******', $logged );
			}
			checkflow_log( 'SMS to ' . $phone . ': ' . $logged, 'info' );
			return true;
		}

		if ( 'http' !== $gateway ) {
			return new WP_Error( 'checkflow_sms_gateway', __( 'Unknown SMS gateway.', 'checkflow' ) );
		}

		$endpoint = (string) checkflow_setting( 'sms_endpoint', '' );
		if ( ! $endpoint || ! wp_http_validate_url( $endpoint ) ) {
			return new WP_Error( 'checkflow_sms_endpoint', __( 'SMS endpoint URL is missing or invalid.', 'checkflow' ) );
		}
		if ( 0 !== strpos( $endpoint, 'https://' ) && 'local' !== wp_get_environment_type() ) {
			return new WP_Error( 'checkflow_sms_endpoint', __( 'The SMS endpoint must use HTTPS.', 'checkflow' ) );
		}

		$tokens = array(
			'{{phone}}'   => $phone,
			'{{message}}' => $message,
			'{{code}}'    => isset( $context['code'] ) ? (string) $context['code'] : '',
			'{{api_key}}' => (string) checkflow_setting( 'sms_api_key', '' ),
			'{{secret}}'  => (string) checkflow_setting( 'sms_secret', '' ),
			'{{from}}'    => (string) checkflow_setting( 'sms_from', '' ),
		);

		$endpoint = str_replace( array_keys( $tokens ), array_map( 'rawurlencode', array_map( 'strval', array_values( $tokens ) ) ), $endpoint );

		$body_template = (string) checkflow_setting( 'sms_body', '{"to":"{{phone}}","message":"{{message}}"}' );
		$body          = str_replace( array_keys( $tokens ), array_map( 'strval', array_values( $tokens ) ), $body_template );

		$headers = array();
		$raw     = (string) checkflow_setting( 'sms_headers', '' );
		foreach ( preg_split( '/[\r\n]+/', $raw ) as $line ) {
			if ( false !== strpos( $line, ':' ) ) {
				list( $key, $value )                    = explode( ':', $line, 2 );
				$headers[ trim( $key ) ]                = trim( $value );
			}
		}

		// Twilio authenticates with HTTP Basic, so the preset builds it from the
		// account SID and auth token instead of a literal header token.
		$preset = (string) checkflow_setting( 'sms_preset', '' );
		if ( 'twilio' === $preset && ! isset( $headers['Authorization'] ) ) {
			$sid  = (string) checkflow_setting( 'sms_api_key', '' );
			$auth = (string) checkflow_setting( 'sms_secret', '' );
			if ( '' !== $sid && '' !== $auth ) {
				$headers['Authorization'] = 'Basic ' . base64_encode( $sid . ':' . $auth ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			}
		}
		$method = strtoupper( (string) checkflow_setting( 'sms_method', 'POST' ) );
		$method = in_array( $method, array( 'GET', 'POST', 'PUT', 'PATCH' ), true ) ? $method : 'POST';

		if ( false === strpos( $endpoint, '{{' ) ) {
			if ( 'GET' === $method ) {
				$endpoint = add_query_arg(
					array(
						'phone'   => rawurlencode( $phone ),
						'message' => rawurlencode( $message ),
					),
					$endpoint
				);
			}
		}

		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => $headers,
		);
		if ( 'GET' !== $method ) {
			if ( ! isset( $headers['Content-Type'] ) ) {
				$args['headers']['Content-Type'] = 'application/json';
			}
			$args['body'] = $body;
		}

		$response = wp_remote_request( $endpoint, $args );
		if ( is_wp_error( $response ) ) {
			checkflow_log( 'SMS request failed: ' . $response->get_error_message(), 'error' );
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$ok     = (int) checkflow_setting( 'sms_success_status', 200 );
		if ( $status < 200 || $status >= 300 ) {
			checkflow_log( 'SMS gateway returned HTTP ' . $status . ': ' . wp_remote_retrieve_body( $response ), 'error' );
			return new WP_Error( 'checkflow_sms_status', sprintf( /* translators: %d HTTP status */ __( 'SMS gateway returned HTTP %d.', 'checkflow' ), $status ) );
		}

		return true;
	}
}
