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
			$fields[]    = array(
				'name'        => $name,
				'label'       => isset( $row['label'] ) && '' !== $row['label'] ? sanitize_text_field( $row['label'] ) : $name,
				'type'        => $type,
				'required'    => ! empty( $row['required'] ),
				'placeholder' => isset( $row['placeholder'] ) ? sanitize_text_field( $row['placeholder'] ) : '',
				'options'     => self::options( isset( $row['options'] ) ? $row['options'] : array() ),
				'default'     => isset( $row['default'] ) ? sanitize_text_field( (string) $row['default'] ) : '',
				'show_if'     => self::show_if( isset( $row['show_if'] ) ? $row['show_if'] : array() ),
			);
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
				$value = $label;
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
		return array(
			'selector' => isset( $button['selector'] ) ? checkflow_sanitize_selector( $button['selector'] ) : '',
			'scope'    => isset( $button['scope'] ) ? checkflow_sanitize_selector( $button['scope'] ) : '',
			'method'   => self::method( $step ),
			'from'     => $step->key,
			'next'     => self::next_url( $step ),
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
		$next    = self::next_url( $step );
		$method  = self::method( $step );
		$prefill = Checkflow_Capture::prefill_rows( $step );
		$label   = self::button_label( $step, isset( $args['label'] ) ? $args['label'] : '' );

		ob_start();
		echo '<form class="checkflow-form" method="' . esc_attr( $method ) . '" action="' . esc_url( $next ? $next : home_url( '/' ) ) . '" data-checkflow-form>';
		echo '<input type="hidden" name="cf_from" value="' . esc_attr( $step->key ) . '">';
		foreach ( $fields as $field ) {
			$value = Checkflow_Capture::value_for( $prefill, $field['name'] );
			if ( '' === $value && '' !== $field['default'] ) {
				$value = $field['default'];
			}
			self::field( $field, $value );
		}
		echo '<button class="checkflow-btn checkflow-btn--primary" type="submit">' . esc_html( $label ) . '</button>';
		echo '</form>';
		return (string) ob_get_clean();
	}

	/**
	 * Render one field.
	 *
	 * @param array  $field Field config.
	 * @param string $value Prefill value.
	 * @return void
	 */
	protected static function field( $field, $value ) {
		$name  = $field['name'];
		$id    = 'checkflow-field-' . $name;
		$type  = $field['type'];
		$attrs = ' name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '"';
		if ( $field['required'] ) {
			$attrs .= ' required';
		}
		if ( '' !== $field['placeholder'] ) {
			$attrs .= ' placeholder="' . esc_attr( $field['placeholder'] ) . '"';
		}

		if ( 'hidden' === $type ) {
			echo '<input type="hidden"' . $attrs . ' value="' . esc_attr( $value ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return;
		}

		$wrapper = '';
		if ( ! empty( $field['show_if'] ) ) {
			$visible  = Checkflow_Conditions::evaluate( $field['show_if'] );
			$wrapper .= ' data-cf-show-if="' . esc_attr( (string) wp_json_encode( $field['show_if'] ) ) . '"';
			if ( ! $visible ) {
				$wrapper .= ' hidden';
			}
		}

		echo '<p class="checkflow-form__row checkflow-form__row--' . esc_attr( $type ) . '"' . $wrapper . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( 'checkbox' !== $type ) {
			echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . ( $field['required'] ? ' <span class="checkflow-form__req">*</span>' : '' ) . '</label>';
		}

		switch ( $type ) {
			case 'textarea':
				echo '<textarea' . $attrs . ' rows="4">' . esc_textarea( $value ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'select':
				echo '<select' . $attrs . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				if ( ! $field['required'] ) {
					echo '<option value="">' . esc_html__( '— Select —', 'checkflow' ) . '</option>';
				}
				foreach ( $field['options'] as $option ) {
					echo '<option value="' . esc_attr( $option['value'] ) . '" ' . selected( $value, $option['value'], false ) . '>' . esc_html( $option['label'] ) . '</option>';
				}
				echo '</select>';
				break;
			case 'radio':
				foreach ( $field['options'] as $index => $option ) {
					$option_id = $id . '-' . $index;
					echo '<label class="checkflow-form__choice" for="' . esc_attr( $option_id ) . '"><input type="radio" id="' . esc_attr( $option_id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $option['value'] ) . '" ' . checked( $value, $option['value'], false ) . ( $field['required'] ? ' required' : '' ) . '> ' . esc_html( $option['label'] ) . '</label>';
				}
				break;
			case 'checkbox':
				echo '<label class="checkflow-form__choice" for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( $value, '1', false ) . '> ' . esc_html( $field['label'] ) . '</label>';
				break;
			default:
				echo '<input type="' . esc_attr( $type ) . '"' . $attrs . ' value="' . esc_attr( $value ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		echo '</p>';
	}

	/**
	 * Render the step button (used when a step has no form fields).
	 *
	 * @param Checkflow_Step $step  Step.
	 * @param string         $label Label override.
	 * @param string         $url   Explicit destination (defaults to the next step).
	 * @return string
	 */
	public static function button( $step, $label = '', $url = '' ) {
		$next = '' !== $url ? $url : self::next_url( $step );
		if ( '' === $next ) {
			return '';
		}
		$label  = self::button_label( $step, $label );
		$method = self::method( $step );

		if ( 'get' === $method ) {
			return '<a class="checkflow-btn checkflow-btn--primary" href="' . esc_url( $next ) . '" data-checkflow-next data-method="get" data-from="' . esc_attr( $step->key ) . '">' . esc_html( $label ) . '</a>';
		}

		return '<button type="button" class="checkflow-btn checkflow-btn--primary" data-checkflow-next data-method="post" data-target="' . esc_url( $next ) . '" data-from="' . esc_attr( $step->key ) . '">' . esc_html( $label ) . '</button>';
	}
}
