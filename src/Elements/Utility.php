<?php
namespace Krokedil\KustomCheckout\Elements;

use Krokedil\KustomCheckout\Utility\SettingsUtility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Utility class.
 *
 * Shared helpers for rendering Kustom Elements web components.
 */
class Utility {
	/**
	 * Get the public API key for the current environment (test or production).
	 *
	 * @return string
	 */
	public static function get_public_api_key() {
		return SettingsUtility::is_testmode()
			? SettingsUtility::get_setting( 'elements_playground_public_api_key', '' )
			: SettingsUtility::get_setting( 'elements_live_public_api_key', '' );
	}

	/**
	 * Locale used when the WordPress locale cannot be expressed as language-COUNTRY.
	 */
	const FALLBACK_LOCALE = 'en-US';

	/**
	 * Get the 5-character locale (language-COUNTRY) to use for Elements.
	 *
	 * @return string
	 */
	public static function get_locale() {
		$locale = self::normalize_locale( get_locale(), self::get_fallback_country() );

		/**
		 * Filters the locale used for Kustom Elements.
		 *
		 * @param string $locale The 5-character locale (language-COUNTRY), derived from the WordPress locale.
		 */
		return apply_filters( 'kco_elements_locale', $locale );
	}

	/**
	 * Turn a WordPress locale into the language-COUNTRY format Elements requires.
	 *
	 * @param string $wp_locale The WordPress locale, for example "sv_SE" or "fi".
	 * @param string $country   ISO 3166-1 alpha-2 country to use when the locale has no region.
	 * @return string
	 */
	public static function normalize_locale( $wp_locale, $country = '' ) {
		$parts    = explode( '_', str_replace( '-', '_', (string) $wp_locale ) );
		$language = strtolower( $parts[0] );
		$region   = isset( $parts[1] ) ? strtoupper( $parts[1] ) : '';

		if ( ! preg_match( '/^[a-z]{2}$/', $language ) ) {
			return self::FALLBACK_LOCALE;
		}

		if ( ! preg_match( '/^[A-Z]{2}$/', $region ) ) {
			$region = strtoupper( (string) $country );
		}

		if ( ! preg_match( '/^[A-Z]{2}$/', $region ) ) {
			return self::FALLBACK_LOCALE;
		}

		return $language . '-' . $region;
	}

	/**
	 * Get the country to complete a WordPress locale that has no region.
	 *
	 * @return string
	 */
	private static function get_fallback_country() {
		$customer = function_exists( 'WC' ) ? WC()->customer : null;
		$country  = $customer instanceof \WC_Customer ? $customer->get_billing_country( 'edit' ) : '';

		if ( empty( $country ) && function_exists( 'wc_get_base_location' ) ) {
			$country = wc_get_base_location()['country'] ?? '';
		}

		return (string) $country;
	}

	/**
	 * Render the payment method display element.
	 *
	 * @param array $atts Optional atts (locale, include, exclude).
	 * @return string
	 */
	public static function render_payment_element( $atts = array() ) {
		return self::render_element( 'kustom-payment-method-display', $atts );
	}

	/**
	 * Render the delivery method display element.
	 *
	 * @param array $atts Optional atts (locale, include, exclude).
	 * @return string
	 */
	public static function render_delivery_element( $atts = array() ) {
		return self::render_element( 'kustom-delivery-method-display', $atts );
	}

	/**
	 * Build the markup for a Kustom Elements custom element tag.
	 *
	 * @param string $tag  The custom element tag name.
	 * @param array  $atts Optional atts (locale, include, exclude).
	 * @return string
	 */
	private static function render_element( $tag, $atts ) {
		$locale = empty( $atts['locale'] ) ? self::get_locale() : $atts['locale'];

		$html = sprintf( '<%1$s locale="%2$s"', esc_attr( $tag ), esc_attr( $locale ) );

		foreach ( array( 'include', 'exclude' ) as $key ) {
			if ( ! empty( $atts[ $key ] ) ) {
				$html .= sprintf( ' %1$s="%2$s"', esc_attr( $key ), esc_attr( $atts[ $key ] ) );
			}
		}

		$html .= sprintf( '></%1$s>', esc_attr( $tag ) );

		return $html;
	}
}
