<?php
/**
 * AI copy variants for a step.
 *
 * The merchant brings their own OpenAI-compatible endpoint and key. The plugin
 * sends one request with the step's current copy and parses the answer into
 * plain strings the editor turns into A/B variants. Nothing is saved here: the
 * variants go through the normal editor form.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writes alternative copy for a step through a configured model.
 */
class Checkflow_Copy {

	/**
	 * Most variants one request asks for.
	 */
	const MAX_VARIANTS = 3;

	/**
	 * Most characters of existing copy sent to the model.
	 */
	const MAX_INPUT = 4000;

	/**
	 * Whether an endpoint and a key are both set.
	 *
	 * @return bool
	 */
	public static function configured() {
		return '' !== trim( (string) checkflow_setting( 'ai_endpoint', '' ) )
			&& '' !== trim( (string) checkflow_setting( 'ai_api_key', '' ) );
	}

	/**
	 * Ask the model for alternative copy.
	 *
	 * @param string $title Step title.
	 * @param string $body  Current copy (HTML or plain text).
	 * @param string $type  Step type.
	 * @param int    $count How many versions to ask for.
	 * @return array|WP_Error List of copy strings, or the reason it failed.
	 */
	public static function variants( $title, $body, $type = 'custom', $count = 2 ) {
		if ( ! self::configured() ) {
			return new WP_Error(
				'checkflow_ai_config',
				__( 'Add an endpoint and an API key under Checkflow → Settings → AI copy first.', 'checkflow' )
			);
		}

		$count = max( 1, min( self::MAX_VARIANTS, (int) $count ) );
		$title = self::clean( $title, 200 );
		$type  = sanitize_key( (string) $type );
		$body  = self::clean( $body, self::MAX_INPUT );

		if ( '' === $title && '' === $body ) {
			return new WP_Error( 'checkflow_ai_empty', __( 'Write a title or some content first.', 'checkflow' ) );
		}

		$prompt = self::prompt( $title, $body, $type, $count );
		$prompt = (string) apply_filters( 'checkflow_ai_prompt', $prompt, $title, $body, $type, $count );

		$payload = array(
			'model'       => (string) checkflow_setting( 'ai_model', '' ),
			'temperature' => 0.8,
			'messages'    => array(
				array(
					'role'    => 'system',
					'content' => 'You write short, plain conversion copy for an online store checkout. You never invent prices, products or promises.',
				),
				array(
					'role'    => 'user',
					'content' => $prompt,
				),
			),
		);
		$payload = apply_filters( 'checkflow_ai_payload', $payload, $title, $body, $type, $count );

		$response = wp_remote_post(
			(string) checkflow_setting( 'ai_endpoint', '' ),
			array(
				'timeout' => 25,
				'headers' => array(
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . trim( (string) checkflow_setting( 'ai_api_key', '' ) ),
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			checkflow_log( 'AI copy request failed: ' . $response->get_error_message(), 'warning' );
			return new WP_Error( 'checkflow_ai_http', __( 'The AI service could not be reached. Check the endpoint under Settings → AI copy.', 'checkflow' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code ) {
			checkflow_log( 'AI copy request answered HTTP ' . $code, 'warning' );
			$detail = '';
			if ( is_array( $json ) && isset( $json['error']['message'] ) ) {
				$detail = ' ' . self::clean( $json['error']['message'], 200 );
			}
			return new WP_Error(
				'checkflow_ai_status',
				sprintf(
					/* translators: 1: HTTP status code, 2: optional service message */
					__( 'The AI service answered HTTP %1$d.%2$s', 'checkflow' ),
					$code,
					$detail
				)
			);
		}

		$text = self::answer_text( $json );
		$text = (string) apply_filters( 'checkflow_ai_answer', $text, $json );
		if ( '' === trim( $text ) ) {
			checkflow_log( 'AI copy request returned no text.', 'warning' );
			return new WP_Error( 'checkflow_ai_answer', __( 'The AI service did not return any copy. Check the model name under Settings → AI copy.', 'checkflow' ) );
		}

		$variants = self::parse( $text, $count );
		if ( ! $variants ) {
			return new WP_Error( 'checkflow_ai_parse', __( 'The AI service returned copy in a shape this editor cannot read.', 'checkflow' ) );
		}

		return $variants;
	}

	/**
	 * The prompt sent as the user message.
	 *
	 * @param string $title Step title.
	 * @param string $body  Current copy.
	 * @param string $type  Step type.
	 * @param int    $count Number of versions.
	 * @return string
	 */
	protected static function prompt( $title, $body, $type, $count ) {
		$lines = array(
			sprintf(
				/* translators: 1: number of versions, 2: step type */
				__( 'Write %1$d alternative versions of the copy on this %2$s step of a store checkout.', 'checkflow' ),
				$count,
				'' !== $type ? $type : 'custom'
			),
			'',
			__( 'Step title:', 'checkflow' ) . ' ' . ( '' !== $title ? $title : '(none)' ),
			__( 'Current copy:', 'checkflow' ),
			'' !== $body ? $body : '(none)',
			'',
			__( 'Keep every fact the current copy states. Change the wording, not the offer. Each version must be 15 to 60 words, plain text with no HTML, and each must read differently from the others.', 'checkflow' ),
			'',
			sprintf(
				/* translators: %d number of versions */
				__( 'Return only a JSON array of %d strings, with no commentary and no code fence.', 'checkflow' ),
				$count
			),
		);
		return implode( "\n", $lines );
	}

	/**
	 * Text of a chat-completions answer, for the common provider shapes.
	 *
	 * @param mixed $json Decoded response body.
	 * @return string
	 */
	protected static function answer_text( $json ) {
		if ( ! is_array( $json ) ) {
			return '';
		}
		if ( isset( $json['choices'][0]['message']['content'] ) && is_string( $json['choices'][0]['message']['content'] ) ) {
			return $json['choices'][0]['message']['content'];
		}
		if ( isset( $json['choices'][0]['text'] ) && is_string( $json['choices'][0]['text'] ) ) {
			return $json['choices'][0]['text'];
		}
		if ( isset( $json['output_text'] ) && is_string( $json['output_text'] ) ) {
			return $json['output_text'];
		}
		if ( isset( $json['content'][0]['text'] ) && is_string( $json['content'][0]['text'] ) ) {
			return $json['content'][0]['text'];
		}
		return '';
	}

	/**
	 * Turn the model's text into up to $count copy strings.
	 *
	 * The model is asked for a JSON array. A fenced array, an array of objects
	 * and a plain bulleted list are all accepted, because a model that ignores
	 * the format should not cost the merchant the request.
	 *
	 * @param string $text  Model text.
	 * @param int    $count Limit.
	 * @return array
	 */
	public static function parse( $text, $count ) {
		$text = trim( (string) $text );
		$text = preg_replace( '/^```(?:json)?\s*/i', '', $text );
		$text = preg_replace( '/\s*```$/', '', (string) $text );

		$items = array();
		$decoded = json_decode( (string) $text, true );
		if ( is_array( $decoded ) ) {
			foreach ( $decoded as $entry ) {
				if ( is_string( $entry ) ) {
					$items[] = $entry;
				} elseif ( is_array( $entry ) ) {
					foreach ( array( 'body', 'text', 'copy', 'content' ) as $key ) {
						if ( isset( $entry[ $key ] ) && is_string( $entry[ $key ] ) ) {
							$items[] = $entry[ $key ];
							break;
						}
					}
				}
			}
		}

		if ( ! $items ) {
			$chunks = preg_split( '/\n\s*\n|\n(?=\s*(?:[-*]|\d+[.)])\s)/', (string) $text );
			foreach ( (array) $chunks as $chunk ) {
				$chunk = trim( preg_replace( '/^\s*(?:[-*]|\d+[.)])\s*/', '', (string) $chunk ) );
				if ( '' !== $chunk ) {
					$items[] = $chunk;
				}
			}
		}

		$out = array();
		foreach ( $items as $item ) {
			$item = trim( wp_kses_post( (string) $item ) );
			if ( '' === $item ) {
				continue;
			}
			$out[] = self::clean( $item, 1200 );
			if ( count( $out ) >= max( 1, (int) $count ) ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * One line of plain text, cut to a length.
	 *
	 * @param mixed $value  Value.
	 * @param int   $length Maximum characters.
	 * @return string
	 */
	protected static function clean( $value, $length ) {
		$value = wp_strip_all_tags( (string) $value );
		$value = trim( preg_replace( '/\s+/', ' ', $value ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $length );
		}
		return substr( $value, 0, $length );
	}
}
