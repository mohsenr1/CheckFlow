<?php
/**
 * Step forms and buttons: the lightweight form builder.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders forms and buttons for steps that have no WooCommerce component.
 */
class Checkflow_Forms {

	const TYPES = array( 'text', 'email', 'tel', 'number', 'date', 'url', 'textarea', 'select', 'radio', 'checkbox', 'hidden' );

	/** WC session key holding a rejected submission for the next render. */
	const FLASH_KEY = 'checkflow_form_flash';

	/** WC session key holding the last processed handoff per step. */
	const SEEN_KEY = 'checkflow_form_seen';

	/** Seconds in which the same handoff counts as a duplicate. */
	const DUPLICATE_WINDOW = 60;

	/**
	 * Form fields configured on a step.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array
	 */
	public static function fields( $step ) {
		if ( ! $step ) {
			return array();
		}
		$variant  = Checkflow_Variants::for_step( $step );
		$settings = $step->settings_for( $variant );
		$rows     = isset( $settings['form_fields'] ) && is_array( $settings['form_fields'] ) ? $settings['form_fields'] : array();
		$fields   = array();
		$seen     = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$name = isset( $row['name'] ) ? sanitize_key( $row['name'] ) : '';
			if ( '' === $name || isset( $seen[ $name ] ) ) {
				continue;
			}
			$type        = isset( $row['type'] ) ? sanitize_key( $row['type'] ) : 'text';
			$type        = in_array( $type, self::TYPES, true ) ? $type : 'text';
			$seen[ $name ] = true;
			$field       = array(
				'name'        => $name,
				'label'       => isset( $row['label'] ) && '' !== $row['label'] ? sanitize_text_field( $row['label'] ) : $name,
				'type'        => $type,
				'required'    => ! empty( $row['required'] ),
				'placeholder' => isset( $row['placeholder'] ) ? sanitize_text_field( $row['placeholder'] ) : '',
				'options'     => self::options( isset( $row['options'] ) ? $row['options'] : array() ),
				'default'     => isset( $row['default'] ) ? sanitize_text_field( (string) $row['default'] ) : '',
				'show_if'     => self::show_if( isset( $row['show_if'] ) ? $row['show_if'] : array() ),
			);
			if ( 'date' === $type ) {
				$field = array_merge( $field, Checkflow_Calendar::resolve_field( $row ) );
			}
			$fields[] = $field;
		}

		return $fields;
	}

	/**
	 * Normalize a "show this field only when…" rule.
	 *
	 * @param mixed $raw Raw rule.
	 * @return array
	 */
	public static function show_if( $raw ) {
		if ( ! is_array( $raw ) || empty( $raw['source'] ) ) {
			return array();
		}
		$source   = sanitize_text_field( (string) $raw['source'] );
		$operator = isset( $raw['operator'] ) ? sanitize_key( $raw['operator'] ) : 'is';
		$operators = Checkflow_Conditions::operators();
		if ( '' === $source || ! isset( $operators[ $operator ] ) ) {
			return array();
		}
		return array(
			'source'   => $source,
			'operator' => $operator,
			'value'    => isset( $raw['value'] ) ? sanitize_text_field( (string) $raw['value'] ) : '',
		);
	}

	/**
	 * Conditional visibility rules for the rendered fields, for the browser.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array<string,array>
	 */
	public static function conditions( $step ) {
		$out = array();
		foreach ( self::fields( $step ) as $field ) {
			if ( ! empty( $field['show_if'] ) ) {
				$out[ $field['name'] ] = $field['show_if'];
			}
		}
		return $out;
	}

	/**
	 * Normalize select/radio options from a textarea or array.
	 *
	 * @param mixed $raw Raw options.
	 * @return array<int,array{value:string,label:string}>
	 */
	public static function options( $raw ) {
		$items = is_array( $raw ) ? $raw : preg_split( '/\r\n|\r|\n|,/', (string) $raw );
		$out   = array();
		foreach ( (array) $items as $item ) {
			if ( is_array( $item ) ) {
				$value = isset( $item['value'] ) ? $item['value'] : '';
				$label = isset( $item['label'] ) ? $item['label'] : $value;
			} else {
				$label = trim( (string) $item );
				$parts = array_map( 'trim', explode( '|', $label, 2 ) );
				if ( isset( $parts[1] ) && '' !== $parts[1] ) {
					$value = $parts[1];
					$label = '' !== $parts[0] ? $parts[0] : $value;
				} else {
					$value = $label;
				}
			}
			if ( '' === (string) $value ) {
				continue;
			}
			$out[] = array(
				'value' => sanitize_text_field( (string) $value ),
				'label' => sanitize_text_field( (string) $label ),
			);
			if ( count( $out ) >= 40 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Step settings merged for the active variant.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array
	 */
	protected static function settings( $step ) {
		$variant = Checkflow_Variants::for_step( $step );
		return $step->settings_for( $variant );
	}

	/**
	 * How submitted data travels: get or post.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return string
	 */
	public static function method( $step ) {
		$settings = self::settings( $step );
		$button   = isset( $settings['button'] ) && is_array( $settings['button'] ) ? $settings['button'] : array();
		$method   = isset( $button['method'] ) ? strtolower( (string) $button['method'] ) : 'post';
		return 'get' === $method ? 'get' : 'post';
	}

	/**
	 * URL of the step after this one.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return string
	 */
	public static function next_url( $step ) {
		if ( Checkflow_Resolver::is_template_preview() ) {
			// A template preview has no funnel. Post to the signed preview URL
			// itself, never to a real funnel step with the same slug.
			return Checkflow_Resolver::template_preview_url();
		}
		$funnel = $step->funnel;
		if ( ! $funnel ) {
			return '';
		}
		$next = $funnel->next_step( $step );
		return $next ? $next->url() : '';
	}

	/**
	 * Button + data-passing configuration for the browser.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array
	 */
	public static function button_config( $step ) {
		$settings = self::settings( $step );
		$button   = isset( $settings['button'] ) && is_array( $settings['button'] ) ? $settings['button'] : array();
		$token    = self::token();
		return array(
			'selector' => isset( $button['selector'] ) ? checkflow_sanitize_selector( $button['selector'] ) : '',
			'scope'    => isset( $button['scope'] ) ? checkflow_sanitize_selector( $button['scope'] ) : '',
			'method'   => self::method( $step ),
			'from'     => $step->key,
			'next'     => self::next_url( $step ),
			'token'    => $token,
			'nonce'    => self::nonce( $step, $token ),
		);
	}

	/**
	 * Button label configured for a step.
	 *
	 * @param Checkflow_Step $step  Step.
	 * @param string         $label Label override.
	 * @return string
	 */
	public static function button_label( $step, $label = '' ) {
		if ( '' !== $label ) {
			return $label;
		}
		$settings = self::settings( $step );
		$button   = isset( $settings['button'] ) && is_array( $settings['button'] ) ? $settings['button'] : array();
		return isset( $button['label'] ) && '' !== $button['label'] ? $button['label'] : __( 'Continue', 'checkflow' );
	}

	/**
	 * A fresh handoff token for one rendered form or button.
	 *
	 * @return string
	 */
	public static function token() {
		return sanitize_key( wp_generate_password( 20, false, false ) );
	}

	/**
	 * Nonce action for a step and handoff token.
	 *
	 * @param Checkflow_Step $step  Step.
	 * @param string         $token Handoff token.
	 * @return string
	 */
	protected static function nonce_action( $step, $token ) {
		return 'checkflow_form_' . ( $step && isset( $step->key ) ? $step->key : '' ) . '_' . $token;
	}

	/**
	 * Nonce for a step and handoff token.
	 *
	 * @param Checkflow_Step $step  Step.
	 * @param string         $token Handoff token.
	 * @return string
	 */
	public static function nonce( $step, $token = '' ) {
		$token = '' !== (string) $token ? sanitize_key( (string) $token ) : self::token();
		return wp_create_nonce( self::nonce_action( $step, $token ) );
	}

	/**
	 * Whether a handoff token and nonce belong to the step.
	 *
	 * @param Checkflow_Step $step  Step.
	 * @param string         $token Handoff token.
	 * @param string         $nonce Nonce.
	 * @return bool
	 */
	public static function verify( $step, $token, $nonce ) {
		$token = sanitize_key( (string) $token );
		$nonce = sanitize_text_field( (string) $nonce );
		if ( '' === $token || '' === $nonce || ! $step ) {
			return false;
		}
		return (bool) wp_verify_nonce( $nonce, self::nonce_action( $step, $token ) );
	}

	/**
	 * Check a step handoff from its form or button.
	 *
	 * Returns `ok`, `error` (expired nonce or invalid fields), `spam`
	 * (honeypot filled) or `duplicate` (same token and data just processed).
	 *
	 * @param Checkflow_Step $step Source step.
	 * @param array          $data Submitted data.
	 * @return array{status:string,errors:array,signature?:string}
	 */
	public static function check_incoming( $step, $data ) {
		if ( ! $step ) {
			return array( 'status' => 'error', 'errors' => array() );
		}
		$token = sanitize_key( self::request_value( '_cf_token' ) );
		$nonce = sanitize_text_field( self::request_value( '_cf_nonce' ) );
		if ( ! self::verify( $step, $token, $nonce ) ) {
			return array(
				'status' => 'error',
				'errors' => array( '_form' => __( 'This form has expired. Please submit the form again.', 'checkflow' ) ),
			);
		}
		if ( '' !== self::request_value( '_cf_hp' ) ) {
			return array( 'status' => 'spam', 'errors' => array() );
		}
		$signature = self::signature( $token, $data );
		if ( self::is_duplicate( $step, $signature ) ) {
			return array( 'status' => 'duplicate', 'errors' => array() );
		}
		$errors = self::validate( $step, $data );
		if ( $errors ) {
			return array( 'status' => 'error', 'errors' => $errors );
		}
		return array( 'status' => 'ok', 'errors' => array(), 'signature' => $signature );
	}

	/**
	 * Validate submitted values against the source step's fields.
	 *
	 * @param Checkflow_Step $step Step.
	 * @param array          $data Submitted data.
	 * @return array<string,string> Errors keyed by field name.
	 */
	public static function validate( $step, $data ) {
		$errors = array();
		$fields = self::fields( $step );
		$data   = is_array( $data ) ? $data : array();
		if ( ! $fields ) {
			return $errors;
		}
		$context = self::field_context( $data );
		foreach ( $fields as $field ) {
			if ( 'hidden' === $field['type'] ) {
				continue;
			}
			if ( ! empty( $field['show_if'] ) && ! Checkflow_Conditions::evaluate( $field['show_if'], $context ) ) {
				continue;
			}
			$raw   = isset( $data[ $field['name'] ] ) ? $data[ $field['name'] ] : '';
			$value = is_scalar( $raw ) ? trim( (string) $raw ) : '';
			$label = $field['label'];
			if ( $field['required'] && '' === $value ) {
				/* translators: %s: field label. */
				$errors[ $field['name'] ] = sprintf( __( '%s is required.', 'checkflow' ), $label );
				continue;
			}
			if ( '' === $value ) {
				continue;
			}
			$type = $field['type'];
			if ( 'email' === $type && ! is_email( $value ) ) {
				/* translators: %s: field label. */
				$errors[ $field['name'] ] = sprintf( __( '%s must be a valid email address.', 'checkflow' ), $label );
			} elseif ( 'url' === $type && ( ! preg_match( '#^https?://#i', $value ) || ! filter_var( $value, FILTER_VALIDATE_URL ) ) ) {
				/* translators: %s: field label. */
				$errors[ $field['name'] ] = sprintf( __( '%s must be a valid web address.', 'checkflow' ), $label );
			} elseif ( 'number' === $type && ! is_numeric( $value ) ) {
				/* translators: %s: field label. */
				$errors[ $field['name'] ] = sprintf( __( '%s must be a number.', 'checkflow' ), $label );
			} elseif ( 'date' === $type && ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $date_parts ) || ( 'date' === $type && ! checkdate( (int) $date_parts[2], (int) $date_parts[3], (int) $date_parts[1] ) ) ) {
				/* translators: %s: field label. */
				$errors[ $field['name'] ] = sprintf( __( '%s must be a valid date.', 'checkflow' ), $label );
			} elseif ( in_array( $type, array( 'select', 'radio' ), true ) && ! empty( $field['options'] ) ) {
				$allowed = wp_list_pluck( $field['options'], 'value' );
				if ( ! in_array( $value, $allowed, true ) ) {
					/* translators: %s: field label. */
					$errors[ $field['name'] ] = sprintf( __( 'Choose one of the available options for %s.', 'checkflow' ), $label );
				}
			}
		}
		return $errors;
	}

	/**
	 * Remember a processed handoff so a reload does not run it twice.
	 *
	 * @param Checkflow_Step $step      Source step.
	 * @param array          $data      Submitted data.
	 * @param string         $signature Signature from check_incoming().
	 * @return void
	 */
	public static function mark_incoming( $step, $data = array(), $signature = '' ) {
		$session = self::session();
		if ( ! $step || ! $session ) {
			return;
		}
		$token = sanitize_key( self::request_value( '_cf_token' ) );
		$seen  = self::seen();
		$now   = time();
		$seen  = array_filter(
			$seen,
			function ( $entry ) use ( $now ) {
				return is_array( $entry ) && isset( $entry['time'] ) && (int) $entry['time'] >= $now - HOUR_IN_SECONDS;
			}
		);
		$seen[ $step->key ] = array(
			'sig'  => '' !== (string) $signature ? (string) $signature : self::signature( $token, $data ),
			'time' => $now,
		);
		if ( count( $seen ) > 20 ) {
			$seen = array_slice( $seen, -20, null, true );
		}
		$session->set( self::SEEN_KEY, $seen );
	}

	/**
	 * Store a rejected submission for the source step's next render.
	 *
	 * @param Checkflow_Step $step   Source step.
	 * @param array          $data   Submitted data.
	 * @param array          $errors Errors keyed by field name.
	 * @return void
	 */
	public static function flash_error( $step, $data, $errors ) {
		$session = self::session();
		if ( ! $step || ! $session ) {
			return;
		}
		$session->set(
			self::FLASH_KEY,
			array(
				'step'   => $step->key,
				'data'   => is_array( $data ) ? $data : array(),
				'errors' => is_array( $errors ) ? array_map( 'strval', $errors ) : array(),
			)
		);
	}

	/**
	 * Render a step form.
	 *
	 * @param Checkflow_Step $step Step.
	 * @param array          $args Optional label override.
	 * @return string
	 */
	public static function render( $step, $args = array() ) {
		$fields = self::fields( $step );
		if ( empty( $fields ) ) {
			return '';
		}
		$next       = self::next_url( $step );
		$method     = self::method( $step );
		$prefill    = Checkflow_Capture::prefill_rows( $step );
		$label      = self::button_label( $step, isset( $args['label'] ) ? $args['label'] : '' );
		$flash      = self::take_flash( $step );
		$errors     = $flash ? $flash['errors'] : array();
		$flash_data = $flash ? $flash['data'] : array();
		$token      = self::token();
		$nonce      = self::nonce( $step, $token );
		$names      = wp_list_pluck( $fields, 'name' );

		ob_start();
		echo '<form id="checkflow-form" class="checkflow-form" method="' . esc_attr( $method ) . '" action="' . esc_url( $next ? $next : home_url( '/' ) ) . '" data-checkflow-form>';
		echo '<input type="hidden" name="cf_from" value="' . esc_attr( $step->key ) . '">';
		echo '<input type="hidden" name="_cf_token" value="' . esc_attr( $token ) . '">';
		echo '<input type="hidden" name="_cf_nonce" value="' . esc_attr( $nonce ) . '">';
		if ( 'get' === $method && $next ) {
			self::route_inputs( $next, $names );
		}
		if ( $errors ) {
			echo '<div class="checkflow-form__errors" role="alert"><p>' . esc_html__( 'Please check the form and try again.', 'checkflow' ) . '</p><ul>';
			foreach ( $errors as $message ) {
				echo '<li>' . esc_html( $message ) . '</li>';
			}
			echo '</ul></div>';
		}
		$hp_id = 'checkflow-field-hp-' . $token;
		echo '<span class="checkflow-form__hp" aria-hidden="true"><label for="' . esc_attr( $hp_id ) . '">' . esc_html__( 'Leave this field empty', 'checkflow' ) . '</label><input type="text" id="' . esc_attr( $hp_id ) . '" name="_cf_hp" value="" tabindex="-1" autocomplete="off"></span>';
		foreach ( $fields as $field ) {
			if ( array_key_exists( $field['name'], $flash_data ) ) {
				$raw   = $flash_data[ $field['name'] ];
				$value = is_scalar( $raw ) ? (string) $raw : '';
			} else {
				$value = Checkflow_Capture::value_for( $prefill, $field['name'] );
				if ( '' === $value && '' !== $field['default'] ) {
					$value = $field['default'];
				}
			}
			self::field( $field, $value, isset( $errors[ $field['name'] ] ) ? $errors[ $field['name'] ] : '', $flash_data );
		}
		echo '<button class="checkflow-btn checkflow-btn--primary" type="submit">' . esc_html( $label ) . '</button>';
		echo '</form>';
		return (string) ob_get_clean();
	}

	/**
	 * Render one field.
	 *
	 * @param array  $field        Field config.
	 * @param string $value        Field value.
	 * @param string $error        Validation message for this field.
	 * @param array  $context_data Submitted values kept after an error.
	 * @return void
	 */
	protected static function field( $field, $value, $error = '', $context_data = array() ) {
		$name     = $field['name'];
		$id       = 'checkflow-field-' . $name;
		$type     = $field['type'];
		$error_id = $id . '-error';
		$attrs    = ' name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '"';
		if ( $field['required'] && 'hidden' !== $type ) {
			$attrs .= ' required';
		}
		if ( '' !== $field['placeholder'] ) {
			$attrs .= ' placeholder="' . esc_attr( $field['placeholder'] ) . '"';
		}
		if ( '' !== $error ) {
			$attrs .= ' aria-invalid="true" aria-describedby="' . esc_attr( $error_id ) . '"';
		}

		if ( 'hidden' === $type ) {
			echo '<input type="hidden"' . $attrs . ' value="' . esc_attr( $value ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return;
		}

		$wrapper = '';
		if ( ! empty( $field['show_if'] ) ) {
			$visible  = Checkflow_Conditions::evaluate( $field['show_if'], self::field_context( $context_data ) );
			$wrapper .= ' data-cf-show-if="' . esc_attr( (string) wp_json_encode( $field['show_if'] ) ) . '"';
			if ( ! $visible ) {
				$wrapper .= ' hidden';
			}
		}

		echo '<p class="checkflow-form__row checkflow-form__row--' . esc_attr( $type ) . ( '' !== $error ? ' has-error' : '' ) . '"' . $wrapper . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( 'checkbox' !== $type ) {
			echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . ( $field['required'] ? ' <span class="checkflow-form__req">*</span>' : '' ) . '</label>';
		}

		switch ( $type ) {
			case 'textarea':
				echo '<textarea' . $attrs . ' rows="4">' . esc_textarea( $value ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'select':
				echo '<select' . $attrs . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<option value="">' . esc_html__( '— Select —', 'checkflow' ) . '</option>';
				foreach ( $field['options'] as $option ) {
					echo '<option value="' . esc_attr( $option['value'] ) . '" ' . selected( $value, $option['value'], false ) . '>' . esc_html( $option['label'] ) . '</option>';
				}
				echo '</select>';
				break;
			case 'radio':
				foreach ( $field['options'] as $index => $option ) {
					$option_id = $id . '-' . $index;
					echo '<label class="checkflow-form__choice" for="' . esc_attr( $option_id ) . '"><input type="radio" id="' . esc_attr( $option_id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $option['value'] ) . '" ' . checked( $value, $option['value'], false ) . ( $field['required'] ? ' required' : '' ) . ( '' !== $error ? ' aria-invalid="true" aria-describedby="' . esc_attr( $error_id ) . '"' : '' ) . '> ' . esc_html( $option['label'] ) . '</label>';
				}
				break;
			case 'checkbox':
				echo '<label class="checkflow-form__choice" for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . ( $field['required'] ? ' required' : '' ) . ( '' !== $error ? ' aria-invalid="true" aria-describedby="' . esc_attr( $error_id ) . '"' : '' ) . ' ' . checked( $value, '1', false ) . '> ' . esc_html( $field['label'] ) . '</label>';
				break;
			case 'date':
				if ( 'native' === $field['picker'] ) {
					echo '<input type="date"' . $attrs . ' value="' . esc_attr( $value ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					break;
				}
				$display = '' !== $value ? Checkflow_Calendar::format_iso( $value, $field['calendar'], $field ) : '';
				if ( '' === $display && '' !== $value ) {
					$display = $value;
				}
				$date_label = '' !== $display ? $display : ( '' !== $field['placeholder'] ? $field['placeholder'] : __( 'Choose a date', 'checkflow' ) );
				echo '<span class="checkflow-date checkflow-date--style-' . esc_attr( $field['style'] ) . '" data-cf-date data-calendar="' . esc_attr( $field['calendar'] ) . '" data-picker="' . esc_attr( $field['picker'] ) . '" data-style="' . esc_attr( $field['style'] ) . '" data-lang="' . esc_attr( $field['lang'] ) . '" data-digits="' . esc_attr( $field['digits'] ) . '" data-week-start="' . esc_attr( $field['week_start'] ) . '" data-format="' . esc_attr( $field['format'] ) . '">';
				echo '<input type="date" class="checkflow-date__native"' . $attrs . ' value="' . esc_attr( $value ) . '" data-cf-date-input>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<button type="button" class="checkflow-date__display" data-cf-date-display aria-haspopup="dialog">' . esc_html( $date_label ) . '</button>';
				echo '<span class="checkflow-date__popup" data-cf-date-popup hidden></span>';
				echo '</span>';
				break;
			default:
				echo '<input type="' . esc_attr( $type ) . '"' . $attrs . ' value="' . esc_attr( $value ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		if ( '' !== $error ) {
			echo '<span class="checkflow-form__error-text" id="' . esc_attr( $error_id ) . '">' . esc_html( $error ) . '</span>';
		}
		echo '</p>';
	}

	/**
	 * Hidden route query args for a GET form.
	 *
	 * A GET form replaces the action URL's query string on submit, so route
	 * args such as cf_funnel and cf_step on plain permalinks must be repeated
	 * as hidden fields or the next step loses the funnel.
	 *
	 * @param string   $url         Form action URL.
	 * @param string[] $field_names Form field names.
	 * @return void
	 */
	protected static function route_inputs( $url, $field_names ) {
		$query = wp_parse_url( $url, PHP_URL_QUERY );
		if ( ! $query ) {
			return;
		}
		$args = array();
		wp_parse_str( $query, $args );
		foreach ( $args as $key => $value ) {
			$key = (string) $key;
			if ( '' === $key || ! is_scalar( $value ) || ! preg_match( '/^[A-Za-z0-9_\-]+$/', $key ) ) {
				continue;
			}
			if ( in_array( $key, $field_names, true ) || in_array( $key, array( 'cf_from', '_cf_token', '_cf_nonce', '_cf_hp' ), true ) ) {
				continue;
			}
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( sanitize_text_field( (string) $value ) ) . '">';
		}
	}

	/**
	 * WC session when WooCommerce has one.
	 *
	 * @return WC_Session|null
	 */
	protected static function session() {
		return function_exists( 'WC' ) && WC()->session ? WC()->session : null;
	}

	/**
	 * Merged captured and request data for field rules and validation.
	 *
	 * @param array $extra Values that override the request.
	 * @return array
	 */
	protected static function merged_data( $extra = array() ) {
		$merged = array();
		foreach ( Checkflow_Capture::session_data() as $bucket ) {
			if ( is_array( $bucket ) ) {
				$merged = array_replace( $merged, $bucket );
			}
		}
		return array_replace( $merged, Checkflow_Capture::request_data(), is_array( $extra ) ? $extra : array() );
	}

	/**
	 * Condition context for a field's show_if rule.
	 *
	 * Maps field and data sources and plain field names to the submitted
	 * values, matching what the browser evaluates.
	 *
	 * @param array $extra Values that override the request.
	 * @return array
	 */
	protected static function field_context( $extra = array() ) {
		$context = Checkflow_Conditions::context();
		$data    = self::merged_data( $extra );
		$context['data']      = $data;
		$context['field']     = $data;
		$context['submitted'] = $data;
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && '' !== $key && ! array_key_exists( $key, $context ) ) {
				$context[ $key ] = $value;
			}
		}
		return $context;
	}

	/**
	 * Raw control value from POST or GET.
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	protected static function request_value( $key ) {
		$raw = null;
		if ( isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$raw = $_POST[ $key ]; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Sanitized with sanitize_text_field( wp_unslash() ) below.
		} elseif ( isset( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$raw = $_GET[ $key ]; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Sanitized with sanitize_text_field( wp_unslash() ) below.
		}
		if ( null === $raw ) {
			return '';
		}
		if ( ! is_scalar( $raw ) ) {
			return '__array__';
		}
		return sanitize_text_field( wp_unslash( (string) $raw ) );
	}

	/**
	 * Stable signature for one token and data set.
	 *
	 * @param string $token Handoff token.
	 * @param array  $data  Submitted data.
	 * @return string
	 */
	protected static function signature( $token, $data ) {
		return hash( 'sha256', (string) $token . '|' . wp_json_encode( is_array( $data ) ? $data : array() ) );
	}

	/**
	 * Last processed handoffs kept in the session.
	 *
	 * @return array
	 */
	protected static function seen() {
		$session = self::session();
		if ( ! $session ) {
			return array();
		}
		$seen = $session->get( self::SEEN_KEY, array() );
		return is_array( $seen ) ? $seen : array();
	}

	/**
	 * Whether this exact handoff was just processed.
	 *
	 * @param Checkflow_Step $step      Source step.
	 * @param string         $signature Signature.
	 * @return bool
	 */
	protected static function is_duplicate( $step, $signature ) {
		$seen = self::seen();
		if ( ! $step || ! isset( $seen[ $step->key ] ) || ! is_array( $seen[ $step->key ] ) ) {
			return false;
		}
		$entry = $seen[ $step->key ];
		return isset( $entry['sig'], $entry['time'] ) && hash_equals( (string) $entry['sig'], (string) $signature ) && (int) $entry['time'] >= time() - self::DUPLICATE_WINDOW;
	}

	/**
	 * Consume a rejected submission for this step, when one is waiting.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array{errors:array,data:array}|null
	 */
	protected static function take_flash( $step ) {
		$session = self::session();
		if ( ! $step || ! $session ) {
			return null;
		}
		$flash = $session->get( self::FLASH_KEY, array() );
		if ( ! is_array( $flash ) || ! isset( $flash['step'] ) || $flash['step'] !== $step->key ) {
			return null;
		}
		$session->set( self::FLASH_KEY, array() );
		return array(
			'errors' => isset( $flash['errors'] ) && is_array( $flash['errors'] ) ? $flash['errors'] : array(),
			'data'   => isset( $flash['data'] ) && is_array( $flash['data'] ) ? $flash['data'] : array(),
		);
	}

	/**
	 * Render the step button (used when a step has no form fields).
	 *
	 * @param Checkflow_Step      $step   Step whose destination and label apply.
	 * @param string              $label  Label override.
	 * @param string              $url    Explicit destination (defaults to the next step).
	 * @param Checkflow_Step|null $source Step whose data travels; defaults to $step.
	 * @return string
	 */
	public static function button( $step, $label = '', $url = '', $source = null ) {
		$next = '' !== $url ? $url : self::next_url( $step );
		if ( '' === $next ) {
			return '';
		}
		$label  = self::button_label( $step, $label );
		$origin = $source ? $source : $step;
		$method = self::method( $origin );

		if ( 'get' === $method ) {
			return '<a class="checkflow-btn checkflow-btn--primary" href="' . esc_url( $next ) . '" data-checkflow-next data-method="get" data-from="' . esc_attr( $origin->key ) . '">' . esc_html( $label ) . '</a>';
		}

		return '<button type="button" class="checkflow-btn checkflow-btn--primary" data-checkflow-next data-method="post" data-target="' . esc_url( $next ) . '" data-from="' . esc_attr( $origin->key ) . '">' . esc_html( $label ) . '</button>';
	}
}
