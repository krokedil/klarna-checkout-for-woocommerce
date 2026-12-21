<?php
namespace Krokedil\KustomCheckout\OrderManagement\Request;

use Krokedil\KustomCheckout\Logging\LogMasking;
use Krokedil\KustomCheckout\OrderManagement\OrderManagement;
use Krokedil\KustomCheckout\Utility\OrderUtility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base class for all request classes.
 */
abstract class Request {
	/**
	 * The request method.
	 *
	 * @var string
	 */
	protected $method;

	/**
	 * The request loggable title.
	 *
	 * @var string
	 */
	protected $log_title;

	/**
	 * The decoded body of the last request sent, null before a request is sent.
	 *
	 * @var array|null
	 */
	protected $sent_body = null;

	/**
	 * The Kustom order id.
	 *
	 * @var string
	 */
	protected $klarna_order_id;

	/**
	 * The Kustom order object.
	 *
	 * @var object
	 */
	protected $klarna_order;

	/**
	 * The WC order id.
	 *
	 * @var int
	 */
	protected $order_id;

	/**
	 * The request arguments.
	 *
	 * @var array
	 */
	protected $arguments;

	/**
	 * The plugin settings for the order.
	 *
	 * @var array
	 */
	protected $settings;

	/**
	 * The order management instance.
	 *
	 * @var OrderManagement
	 */
	protected $order_management;

	/**
	 * Class constructor.
	 *
	 * @param OrderManagement $order_management The order management instance.
	 * @param array           $arguments The request args.
	 */
	public function __construct( $order_management, $arguments = array() ) {
		$this->order_management = $order_management;
		$this->arguments        = $arguments;
		$this->order_id         = $arguments['order_id'];
		$this->settings         = $this->get_settings();
		$this->klarna_order_id  = $this->get_klarna_order_id();
		$this->klarna_order     = array_key_exists( 'klarna_order', $arguments ) ? $arguments['klarna_order'] : false;
	}

	/**
	 * Returns the settings for the plugin based on the orders payment method.
	 *
	 * @return array
	 */
	private function get_settings() {
		return $this->order_management->settings->get_settings( $this->order_id );
	}

	/**
	 * Gets Kustom order ID from WooCommerce order.
	 *
	 * @return mixed
	 */
	public function get_klarna_order_id() {
		$order = wc_get_order( $this->order_id );
		return ! empty( $order->get_transaction_id() ) ? $order->get_transaction_id() : $order->get_meta( '_wc_klarna_order_id', true );
	}

	/**
	 * Get the API base URL.
	 *
	 * @return string
	 */
	protected function get_api_url_base() {
		$playground = $this->use_playground() ? '.playground' : '';
		return "https://api{$playground}.kustom.co/";
	}

	/**
	 * Get the full request URL.
	 *
	 * @return string
	 */
	abstract protected function get_request_url();

	/**
	 * Returns the decoded body of the last request sent, after all filters. Null before a request is sent or when it has no body.
	 *
	 * @return array|null
	 */
	public function get_sent_body() {
		return is_array( $this->sent_body ) ? $this->sent_body : null;
	}

	/**
	 * Make the request.
	 *
	 * @return object|\WP_Error
	 */
	public function request() {
		$url  = $this->get_request_url();
		$args = $this->get_request_args();
		if ( is_wp_error( $args ) || ( isset( $args['body'] ) && is_null( json_decode( $args['body'] ) ) ) ) {
			return is_wp_error( $args ) ? $args : new \WP_Error( 'invalid_json', __( 'Invalid JSON response from the server.', 'woocommerce' ) );
		}
		$this->sent_body = isset( $args['body'] ) ? json_decode( $args['body'], true ) : null;
		$response        = wp_remote_request( $url, $args );
		return $this->process_response( $response, $args, $url );
	}

	/**
	 * Get the request headers.
	 *
	 * @return array|\WP_Error
	 */
	protected function get_request_headers() {
		$auth = $this->calculate_auth();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		return array(
			'Authorization' => $auth,
			'Content-Type'  => 'application/json',
		);
	}

	/**
	 * Get the user agent via filter 'http_headers_useragent'.
	 *
	 * @return string
	 */
	protected function get_user_agent() {
		return apply_filters(
			'http_headers_useragent',
			'WordPress/' . get_bloginfo( 'version' ) . '; ' . get_bloginfo( 'url' )
			. ' - WooCommerce: ' . WC()->version
			. ' - OM: ' . KCO_WC_VERSION
			. ' - PHP Version: ' . phpversion()
			. ' - Krokedil'
		);
	}

	/**
	 * Get if this order should use the Kustom Playground or not.
	 *
	 * @return bool
	 */
	protected function use_playground() {
		$playground = false;

		$payment_method_settings = get_option( 'woocommerce_kco_settings' );
		if ( ! $payment_method_settings || 'yes' === $payment_method_settings['testmode'] ) {
			$playground = true;
		}

		return $playground;
	}

	/**
	 * Calculate basic auth for the request.
	 *
	 * @return string|\WP_Error
	 */
	protected function calculate_auth() {
		$order = wc_get_order( $this->order_id );

		if ( ! OrderUtility::is_kustom_order( $order ) ) {
			return new \WP_Error( 'wrong_gateway', 'This order was not created via Kustom Checkout for WooCommerce.' );
		}

		$merchant_id   = $this->get_auth_component( 'merchant_id' );
		$shared_secret = $this->get_auth_component( 'shared_secret' );
		if ( '' === $merchant_id || '' === $shared_secret ) {
			return new \WP_Error( 'missing_credentials', 'Kustom Checkout credentials are missing' );
		}
		return 'Basic ' . base64_encode( $merchant_id . ':' . htmlspecialchars_decode( $shared_secret ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64 used to calculate auth headers.
	}

	/**
	 * Gets the Merchant ID for this request.
	 *
	 * @param string $component_name What auth component to get from settings.
	 * @return string
	 */
	protected function get_auth_component( $component_name ) {
		$order     = wc_get_order( $this->order_id );
		$component = $order->get_meta( "_wc_klarna_{$component_name}", true );
		if ( ! empty( $component ) ) {
			return iconv( mb_detect_encoding( $component, mb_detect_order(), true ), 'UTF-8', $component );
		}

		$options = get_option( 'woocommerce_kco_settings' );
		if ( ! $options ) {
			return '';
		}

		$prefix = $this->use_playground() ? 'test_' : '';
		$key    = "{$prefix}{$component_name}";

		if ( key_exists( $key, $options ) ) {
			return $options[ $key ];
		}
		return '';
	}

	/**
	 * Processes the response checking for errors.
	 *
	 * @param object|\WP_Error $response The response from the request.
	 * @param array            $request_args The request args.
	 * @param string           $request_url The request url.
	 * @return array|\WP_Error
	 */
	protected function process_response( $response, $request_args, $request_url ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$response_code = wp_remote_retrieve_response_code( $response );
		$body          = json_decode( wp_remote_retrieve_body( $response ) );

		if ( $response_code < 200 || $response_code >= 300 ) { // Anything not in the 200 range is an error.
			$data          = "URL: {$request_url} - " . wp_json_encode( LogMasking::mask_request( $request_args ) );
			$error_message = "API Error {$response_code}";

			if ( null !== $body && property_exists( $body, 'error_messages' ) ) {
				// Callers end their notes with their own full stop.
				$error_message = rtrim( join( ' ', $body->error_messages ), '.' );
			}
			$processed_response = new \WP_Error( $response_code, $error_message, $data );
			// Keep the body so callers can branch on Kustom's error_code, as the checkout requests do.
			$processed_response->add_data( (array) $body, 'klarna_error_body' );
		} else { // Response is *not* an error!
			$processed_response = $body;

			// On capture, the $body is null and capture id is sent in the HTTP headers.
			if ( isset( $this->arguments['request'] ) && 'capture' === $this->arguments['request'] ) {
				$processed_response = sanitize_key( $response['headers']->offsetGet( 'capture-id' ) );
			}
		}

		$this->log_response( $response, $request_args, $request_url, $response_code );
		return $processed_response;
	}

	/**
	 * Builds the request args for a request.
	 *
	 * @return array|\WP_Error
	 */
	public function get_request_args() {
		$headers = $this->get_request_headers();
		if ( is_wp_error( $headers ) ) {
			return $headers;
		}

		/**
		 * Filters the timeout in seconds for order management requests to Kustom.
		 *
		 * @param int $timeout The request timeout in seconds. Default 10.
		 */
		$timeout = apply_filters( 'kom_request_timeout', 10 );

		$args = array(
			'headers'    => $headers,
			'user-agent' => $this->get_user_agent(),
			'method'     => $this->method,
			'timeout'    => $timeout,
		);
		$body = $this->get_body();
		if ( ! empty( $body ) ) {
			$args['body'] = wp_json_encode( $body );
		}
		return $args;
	}

	/**
	 * Build the request body for this request.
	 *
	 * @return array
	 */
	protected function get_body() {
		return array();
	}

	/**
	 * Standardized logging format for requests/responses.
	 *
	 * @param array|\WP_Error $response The request response.
	 * @param array           $request_args The arguments of the request.
	 * @param string          $request_url The request URL.
	 * @param int             $code The HTTP Response Code this request returned.
	 * @return void
	 */
	protected function log_response( $response, $request_args, $request_url, $code ) {
		// Log the decoded body so the masking can reach into it. The rest of the HTTP response holds nothing a log needs.
		$body = is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );

		$log = \KCO_Logger::format_log( $this->klarna_order_id, $this->method, $this->log_title, $request_args, $body, $code, $request_url );
		\KCO_Logger::log( $log );
	}
}
