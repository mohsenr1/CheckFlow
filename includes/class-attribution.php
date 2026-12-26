<?php
/**
 * First-touch traffic-source attribution.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Remembers where a visitor first came from so orders can be attributed.
 *
 * The value is stored in a 30-day cookie on the first front-end request and
 * copied onto every analytics event, which keeps reporting independent of how
 * long the funnel takes or which request finally creates the order.
 */
class Checkflow_Attribution {

	/** Cookie holding the first-touch source. */
	const COOKIE = 'checkflow_source';

	/** Source used when nothing identifies the traffic. */
	const DIRECT = 'direct';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		// `wp` (not template_redirect): the landing step records its view on the
		// `wp` action, so the source has to exist by then or the first visit of
		// every campaign would be attributed to direct traffic.
		add_action( 'wp', array( __CLASS__, 'capture' ), 5 );
	}

	/**
	 * Store the source on the first front-end request of a visit.
	 *
	 * @return void
	 */
	public static function capture() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( isset( $_COOKIE[ self::COOKIE ] ) && '' !== self::clean( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- self::clean() sanitizes the value.
			return;
		}

		$utm_source = isset( $_GET['utm_source'] ) ? sanitize_text_field( wp_unslash( $_GET['utm_source'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$utm_medium = isset( $_GET['utm_medium'] ) ? sanitize_text_field( wp_unslash( $_GET['utm_medium'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$referrer   = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';

		$source = self::derive( $utm_source, $utm_medium, $referrer );

		checkflow_set_cookie( self::COOKIE, $source, 30 );

		// The rule builder reads a persisted utm_source; keep that working now
		// that the campaign parameters are only present on the landing URL.
		if ( '' !== self::clean( $utm_source ) ) {
			checkflow_set_cookie( 'checkflow_utm', self::clean( $utm_source ), 30 );
		}
	}

	/**
	 * Turn campaign parameters and a referrer into one source label.
	 *
	 * @param string $utm_source utm_source parameter.
	 * @param string $utm_medium utm_medium parameter.
	 * @param string $referrer   Referrer URL.
	 * @param string $site_url   Current site URL, used to ignore internal referrers.
	 * @return string
	 */
	public static function derive( $utm_source, $utm_medium, $referrer = '', $site_url = '' ) {
		$source = self::clean( $utm_source );
		if ( '' !== $source ) {
			$medium = self::clean( $utm_medium );
			return '' !== $medium ? $source . ' / ' . $medium : $source;
		}

		$host = $referrer ? (string) wp_parse_url( $referrer, PHP_URL_HOST ) : '';
		$host = strtolower( preg_replace( '/^www\./', '', $host ) );
		if ( '' !== $host ) {
			$own = $site_url ? (string) wp_parse_url( $site_url, PHP_URL_HOST ) : (string) wp_parse_url( home_url(), PHP_URL_HOST );
			$own = strtolower( preg_replace( '/^www\./', '', $own ) );
			if ( $host !== $own ) {
				return self::clean( $host );
			}
		}

		return self::DIRECT;
	}

	/**
	 * Source of the current visitor.
	 *
	 * @return string
	 */
	public static function source() {
		if ( isset( $_COOKIE[ self::COOKIE ] ) ) {
			$source = self::clean( wp_unslash( $_COOKIE[ self::COOKIE ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- self::clean() sanitizes the value.
			if ( '' !== $source ) {
				return $source;
			}
		}
		return self::DIRECT;
	}

	/**
	 * Human label for a stored source.
	 *
	 * @param string $source Stored source.
	 * @return string
	 */
	public static function label( $source ) {
		$source = (string) $source;
		if ( '' === $source ) {
			return __( 'Unknown (before 0.6.0)', 'checkflow' );
		}
		if ( self::DIRECT === $source ) {
			return __( 'Direct / none', 'checkflow' );
		}
		return $source;
	}

	/**
	 * Normalise a source for storage and grouping.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function clean( $value ) {
		$value = strtolower( sanitize_text_field( (string) $value ) );
		$value = preg_replace( '#[^a-z0-9 ._\-/]#', '', $value );
		return substr( trim( (string) $value ), 0, 190 );
	}
}
