<?php
/**
 * Captures data passed between steps and resolves field prefill.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sanitizes GET/POST/cookie data and maps it onto fields inside a step.
 */
class Checkflow_Capture {

	const MAX_KEYS         = 60;
	const MAX_VALUE_LENGTH = 1000;
	const MAX_DEPTH        = 2;
	const MAX_SESSION_ROWS = 12;
	const DATA_TTL         = 2 * DAY_IN_SECONDS;
	const TIME_KEY         = 'checkflow_data_at';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		// Data is captured on read; no hooks needed. Kept for a symmetric API.
	}

	/**
	 * Deep-sanitize a submitted value tree.
	 *
	 * @param mixed $input Raw input.
	 * @param int   $depth Recursion depth.
	 * @return array
	 */
	public static function sanitize( $input, $depth = 0 ) {
		if ( ! is_array( $input ) || $depth > self::MAX_DEPTH ) {
			return array();
		}
		if ( 0 === $depth ) {
			$input = wp_unslash( $input );
		}
		$clean = array();
		$count = 0;
		foreach ( $input as $key => $value ) {
			if ( $count >= self::MAX_KEYS ) {
				break;
			}
			$key = self::clean_key( $key );
			if ( '' === $key ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$clean[ $key ] = self::sanitize( $value, $depth + 1 );
			} elseif ( is_scalar( $value ) ) {
				$clean[ $key ] = self::clean_value( $value );
			} else {
				continue;
			}
			$count++;
		}
		return $clean;
	}

	/**
	 * Normalize a field/parameter name.
	 *
	 * @param mixed $key Raw key.
	 * @return string
	 */
	protected static function clean_key( $key ) {
		$key = preg_replace( '/[^A-Za-z0-9_.\-\[\]]/', '', (string) $key );
		return substr( (string) $key, 0, 64 );
	}

	/**
	 * Normalize a single value.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	protected static function clean_value( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		$value = sanitize_textarea_field( (string) $value );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, self::MAX_VALUE_LENGTH );
		}
		return substr( $value, 0, self::MAX_VALUE_LENGTH );
	}

	/**
	 * Current request payload (minus WordPress and Checkflow internals).
	 *
	 * @return array
	 */
	public static function request_data() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$raw    = 'POST' === $method ? (array) $_POST : (array) $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
		foreach ( array( '_wpnonce', '_wp_http_referer', 'action', 'cf_funnel', 'cf_step', 'cf_from', 'cf_method', 'cf_preview', 'cf_debug', 'cf_skip', 'cf_variant', 'cf_notice', 'cf_offer', 'cf_do', 'cf_order', 'cf_resume', 'cf_unsub', 'cf_refresh', '_cf_token', '_cf_nonce', '_cf_hp' ) as $skip ) {
			unset( $raw[ $skip ] );
		}
		return self::sanitize( $raw );
	}

	/**
	 * WooCommerce session, when available.
	 *
	 * @return WC_Session|false
	 */
	protected static function session() {
		if ( function_exists( 'WC' ) && WC()->session ) {
			return WC()->session;
		}
		return false;
	}

	/**
	 * Remember what was submitted on a step for later steps in the session.
	 *
	 * @param string $step_key Step key the data was submitted on.
	 * @param array  $data     Sanitized data.
	 * @return void
	 */
	public static function remember( $step_key, $data ) {
		$session = self::session();
		$step_key = sanitize_key( $step_key );
		if ( ! $session || ! $data || '' === $step_key ) {
			return;
		}
		$all = (array) $session->get( 'checkflow_data', array() );
		$at  = (array) $session->get( self::TIME_KEY, array() );
		$ttl = (int) apply_filters( 'checkflow_capture_ttl', self::DATA_TTL );
		if ( $ttl > 0 ) {
			$cutoff = time() - $ttl;
			foreach ( $all as $key => $bucket ) {
				if ( isset( $at[ $key ] ) && is_scalar( $at[ $key ] ) && (int) $at[ $key ] < $cutoff ) {
					unset( $all[ $key ], $at[ $key ] );
				}
			}
		}
		// Keep the buckets in update order, so a step visited again becomes
		// the newest source for rules and prefill when two steps share a key.
		unset( $all[ $step_key ], $at[ $step_key ] );
		$all[ $step_key ] = $data;
		$at[ $step_key ]  = time();
		if ( count( $all ) > self::MAX_SESSION_ROWS ) {
			$all = array_slice( $all, -self::MAX_SESSION_ROWS, self::MAX_SESSION_ROWS, true );
		}
		$at = array_intersect_key( $at, $all );
		$session->set( 'checkflow_data', $all );
		$session->set( self::TIME_KEY, $at );
	}

	/**
	 * Every bucket of data remembered in this session.
	 *
	 * @return array<string,array>
	 */
	public static function session_data() {
		$session = self::session();
		if ( ! $session ) {
			return array();
		}
		$all    = (array) $session->get( 'checkflow_data', array() );
		$at     = (array) $session->get( self::TIME_KEY, array() );
		$ttl    = (int) apply_filters( 'checkflow_capture_ttl', self::DATA_TTL );
		$cutoff = $ttl > 0 ? time() - $ttl : null;
		$out    = array();
		foreach ( $all as $key => $bucket ) {
			if ( ! is_array( $bucket ) ) {
				continue;
			}
			if ( null !== $cutoff && isset( $at[ $key ] ) && is_scalar( $at[ $key ] ) && (int) $at[ $key ] < $cutoff ) {
				continue;
			}
			$out[ (string) $key ] = $bucket;
		}
		return $out;
	}

	/**
	 * Data remembered for a step in this session.
	 *
	 * @param string $step_key Step key.
	 * @return array
	 */
	public static function remembered( $step_key ) {
		$all = self::session_data();
		$key = sanitize_key( $step_key );
		return isset( $all[ $key ] ) ? $all[ $key ] : array();
	}

	/**
	 * Prefill rules configured on a step.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array
	 */
	public static function rules( $step ) {
		$variant  = Checkflow_Variants::for_step( $step );
		$settings = $step->settings_for( $variant );
		$rows     = isset( $settings['prefill'] ) && is_array( $settings['prefill'] ) ? $settings['prefill'] : array();
		$rules    = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( isset( $row['source'] ) && ! is_scalar( $row['source'] ) ) {
				continue;
			}
			$source = isset( $row['source'] ) ? sanitize_key( (string) $row['source'] ) : 'query';
			$key    = isset( $row['key'] ) && is_scalar( $row['key'] ) ? trim( (string) $row['key'] ) : '';
			$target = isset( $row['target'] ) && is_scalar( $row['target'] ) ? checkflow_sanitize_selector( (string) $row['target'] ) : '';
			if ( '' === $key || '' === $target ) {
				continue;
			}
			$rules[] = array(
				'source' => in_array( $source, array( 'query', 'post', 'cookie', 'session' ), true ) ? $source : 'query',
				'key'    => substr( $key, 0, 64 ),
				'target' => $target,
			);
		}
		return $rules;
	}

	/**
	 * Resolved prefill values for a step, ready for the browser.
	 *
	 * Values are computed server-side and only ever written into form fields by
	 * the client, never into HTML.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array<int,array{target:string,value:string}>
	 */
	public static function prefill_rows( $step ) {
		$out  = array();
		$seen = array();
		foreach ( self::rules( $step ) as $rule ) {
			$value = self::lookup( $rule['source'], $rule['key'], $step );
			if ( null === $value || '' === $value ) {
				continue;
			}
			if ( isset( $seen[ $rule['target'] ] ) ) {
				continue;
			}
			$seen[ $rule['target'] ] = true;
			$out[]                   = array(
				'target' => $rule['target'],
				'value'  => $value,
			);
			if ( count( $out ) >= 40 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Read one value from the configured source.
	 *
	 * @param string         $source Source type.
	 * @param string         $key    Parameter / cookie / session key.
	 * @param Checkflow_Step $step   Step.
	 * @return string|null
	 */
	protected static function lookup( $source, $key, $step ) {
		$value = null;
		switch ( $source ) {
			case 'post':
				$value = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				break;
			case 'cookie':
				$value = isset( $_COOKIE[ $key ] ) ? wp_unslash( $_COOKIE[ $key ] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				break;
			case 'session':
				$value = self::dig( self::remembered( $step->key ), $key );
				if ( null === $value ) {
					// Data belongs to the step it was submitted on, so look through
					// every bucket, newest first.
					foreach ( array_reverse( self::session_data(), true ) as $bucket ) {
						$candidate = self::dig( $bucket, $key );
						if ( null !== $candidate ) {
							$value = $candidate;
							break;
						}
					}
				}
				break;
			default:
				$value = isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}

		if ( is_array( $value ) ) {
			$value = implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
		}
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		return self::clean_value( $value );
	}

	/**
	 * Dot-notation lookup inside remembered data.
	 *
	 * @param array  $data Data.
	 * @param string $key  Dot path.
	 * @return mixed
	 */
	protected static function dig( $data, $key ) {
		if ( isset( $data[ $key ] ) ) {
			return $data[ $key ];
		}
		$current = $data;
		foreach ( explode( '.', $key ) as $part ) {
			if ( ! is_array( $current ) || ! array_key_exists( $part, $current ) ) {
				return null;
			}
			$current = $current[ $part ];
		}
		return $current;
	}

	/**
	 * String value of a dot path in captured data (webhook payload tokens).
	 *
	 * @param array  $data Data.
	 * @param string $key  Dot path.
	 * @return string
	 */
	public static function string_for_token( $data, $key ) {
		$value = self::dig( (array) $data, (string) $key );
		if ( is_array( $value ) ) {
			return implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Prefill value for a form field rendered by Checkflow itself.
	 *
	 * @param array  $rows Resolved prefill rows.
	 * @param string $name Field name.
	 * @return string
	 */
	public static function value_for( $rows, $name ) {
		$candidates = array(
			$name,
			'input[name="' . $name . '"]',
			'select[name="' . $name . '"]',
			'textarea[name="' . $name . '"]',
			'[name="' . $name . '"]',
			'#' . $name,
			'#checkflow-field-' . $name,
		);
		foreach ( $rows as $row ) {
			if ( in_array( $row['target'], $candidates, true ) ) {
				return $row['value'];
			}
		}
		return '';
	}
}
