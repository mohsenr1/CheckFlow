<?php
/**
 * Plugin settings and defaults.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Global Checkflow settings.
 */
class Checkflow_Settings {

	const OPTION = 'checkflow_settings';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'sms_gateway'          => 'log',
			'sms_endpoint'         => '',
			'sms_method'           => 'POST',
			'sms_headers'          => '',
			'sms_body'             => '{"to":"{{phone}}","message":"{{message}}"}',
			'sms_success_status'   => 200,
			'sms_preset'           => '',
			'sms_api_key'          => '',
			'sms_secret'           => '',
			'sms_from'             => '',
			'recovery_enabled'     => 0,
			'recovery_delay'       => 60,
			'recovery_max'         => 1,
			'recovery_channel'     => 'email',
			'recovery_subject'     => 'Your {site} cart is still here',
			'recovery_message'     => "Hi {{name}},\n\nYou left {{cart}} ({{total}}) in your cart at {{site}}.\n\nPick up where you left off: {{link}}",
			'recovery_sms'         => '{{site}}: your cart ({{total}}) is saved. Continue here: {{link}}',
			'recovery_retention_days' => 30,
			'default_country'      => '',
			'otp_length'           => 6,
			'otp_ttl'              => 10,
			'jwt_secret'           => '',
			'jwt_alg'              => 'HS256',
			'jwt_issuer'           => '',
			'jwt_audience'         => '',
			'jwt_claim'            => 'sub',
			'jwt_provision_users'  => 0,
			'jwt_require_exp'      => 1,
			'guest_email_domain'   => 'no-email.invalid',
			'invoice_heading'      => 'Invoice',
			'invoice_note'         => '',
			'invoice_footer'       => '',
			'invoice_accent'       => '#0b5cff',
			'invoice_show_logo'    => 1,
			'invoice_show_sku'     => 1,
			'delete_data'          => 0,
			'event_retention_days' => 180,
			'failed_email_limit'   => 200,
			'template_catalogue_url' => '',
			'exchange_rates'       => '',
			// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- OpenAI is the documented default endpoint for an OpenAI-compatible API the merchant can change.
			'ai_endpoint'          => 'https://api.openai.com/v1/chat/completions',
			'ai_model'             => 'gpt-4o-mini',
			'ai_api_key'           => '',
		);
	}

	/**
	 * All settings.
	 *
	 * @return array
	 */
	public static function all() {
		return checkflow_settings();
	}

	/**
	 * One setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( $key, $default = '' ) {
		return checkflow_setting( $key, $default );
	}

	/**
	 * Persist settings (already sanitized by the caller).
	 *
	 * @param array $values Values.
	 * @return void
	 */
	public static function update( $values ) {
		update_option( self::OPTION, array_merge( self::all(), $values ) );
		checkflow_settings( true );
	}
}
