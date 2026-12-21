<?php
namespace Krokedil\KustomCheckout\Utility;

/**
 * Class UrlUtility
 *
 * Helpers for URLs sent to Kustom, such as the product and image URLs of an order line.
 */
class UrlUtility {
	/**
	 * Percent-encode the characters a URI may not contain (RFC 3986), such as "™" or a space in a file name.
	 *
	 * @param string|false|null $url The URL.
	 *
	 * @return string|false|null The encoded URL, or the value as given if it is not a non-empty string.
	 */
	public static function encode( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return $url;
		}

		$prefix = '';
		$rest   = $url;
		if ( preg_match( '#^([a-z][a-z0-9+.\-]*://[^/?\#]*)(.*)$#is', $url, $matches ) ) {
			$prefix = $matches[1];
			$rest   = $matches[2];
		}

		// Keep the RFC 3986 unreserved and reserved characters, and % only where it starts a valid escape.
		$encoded = preg_replace_callback(
			'/%(?![0-9A-Fa-f]{2})|[^A-Za-z0-9\-._~:\/?#@!$&\'()*+,;=%]+/',
			function ( $chars ) {
				return rawurlencode( $chars[0] );
			},
			$rest
		);

		return $prefix . ( null === $encoded ? $rest : $encoded );
	}
}
