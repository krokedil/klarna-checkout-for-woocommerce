<?php
/**
 * API Class file.
 *
 * @package Klarna_Checkout/Classes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Krokedil\KustomCheckout\Utility\ConfirmationUtility;

/**
 * KCO_API class.
 *
 * Class that has functions for the Kustom communication.
 */
class KCO_API {
	/**
	 * Creates a Kustom Checkout order.
	 *
	 * @param int|false $order_id The WooCommerce order id.
	 * @param string    $checkout_flow The checkout flow to use, either 'embedded' or 'redirect'.
	 *
	 * @return mixed
	 */
	public function create_klarna_order( $order_id = false, $checkout_flow = 'embedded' ) {
		$request  = new KCO_Request_Create();
		$response = $request->request( $order_id, $checkout_flow );

		if ( is_array( $response ) && ! empty( $response['order_id'] ) ) {
			/**
			 * Fires after a Kustom Checkout session has been created.
			 *
			 * Carries only ids, amounts and codes, never customer data. Fires after the session is created and does not affect the flow.
			 * Runs in the checkout, so listeners must be light: no remote requests, queue heavy work.
			 *
			 * @since 2.26.0
			 *
			 * @param string   $klarna_order_id The Kustom order id of the new session.
			 * @param int      $order_amount    The order amount in minor units.
			 * @param string   $currency        The purchase currency, ISO 4217.
			 * @param int|null $order_id        The WooCommerce order id, when the session was created from an order.
			 */
			do_action( 'kco_session_created', $response['order_id'], absint( $response['order_amount'] ?? 0 ), (string) ( $response['purchase_currency'] ?? '' ), $order_id ? absint( $order_id ) : null );
		}

		return $this->check_for_api_error( $response );
	}

	/**
	 * Creates a Kustom HPP session.
	 *
	 * @param string $session_id The Kustom Checkout session to use for the HPP request.
	 * @param int    $order_id The WooCommerce order id to use for the HPP request.
	 * @return array|WP_Error
	 */
	public function create_klarna_hpp_url( $session_id, $order_id ) {
		$request = new KCO_Request_Create_HPP();
		return $request->request( $session_id, $order_id );
	}

	/**
	 * Gets a Kustom Checkout order
	 *
	 * @param string $klarna_order_id The Kustom Checkout order id.
	 * @return array|false
	 */
	public function get_klarna_order( $klarna_order_id ) {
		$request  = new KCO_Request_Retrieve();
		$response = $request->request( $klarna_order_id );
		return $this->check_for_api_error( $response );
	}


	/**
	 * Updates a Kustom Checkout order.
	 *
	 * @param string $klarna_order_id The Kustom Checkout order id.
	 * @param int    $order_id The WooCommerce order id.
	 * @param bool   $force If true always update the order, even if not needed.
	 * @return mixed
	 */
	public function update_klarna_order( $klarna_order_id, $order_id = null, $force = false ) {
		$request  = new KCO_Request_Update();
		$response = $request->request( $klarna_order_id, $order_id, $force );

		if ( is_array( $response ) ) {
			/**
			 * Fires after a Kustom Checkout session has been updated with Kustom.
			 *
			 * Does not fire when the update was skipped because nothing changed. Carries only ids, amounts and codes.
			 * Runs in the checkout on every cart change, so listeners must be light: no remote requests, queue heavy work.
			 *
			 * @since 2.26.0
			 *
			 * @param string   $klarna_order_id The Kustom order id.
			 * @param int      $order_amount    The new order amount in minor units.
			 * @param string   $currency        The purchase currency, ISO 4217.
			 * @param int|null $order_id        The WooCommerce order id, when the session is updated from an order.
			 */
			do_action( 'kco_session_updated', $klarna_order_id, absint( $response['order_amount'] ?? 0 ), (string) ( $response['purchase_currency'] ?? '' ), $order_id ? absint( $order_id ) : null );
		}

		// If the update results in a READ_ONLY_ORDER response, let's try to redirect the customer to thank you page.
		if ( is_wp_error( $response ) ) {

			// Read the structured response body preserved by process_response.
			$error = $response->get_error_data( 'klarna_error_body' );
			if ( is_array( $error ) && 'READ_ONLY_ORDER' === ( $error['error_code'] ?? false ) ) {
				ConfirmationUtility::redirect( $klarna_order_id );
			}

			// Handle BAD_VALUE purchase_currency mismatch (e.g. customer changes country to one incompatible with the store currency).
			if ( is_array( $error ) && 'BAD_VALUE' === ( $error['error_code'] ?? false ) ) {
				$has_currency_error = false;
				foreach ( $error['error_messages'] ?? array() as $message ) {
					if ( false !== strpos( $message, 'purchase_currency' ) ) {
						$has_currency_error = true;
						break;
					}
				}
				if ( $has_currency_error ) {
					WC()->session->set( 'reload_checkout', true );
					KCO_Logger::log( 'Kustom BAD_VALUE purchase_currency mismatch for order ' . $klarna_order_id . '. Reloading checkout.' );
					return false;
				}
			}
		}

		return $this->check_for_api_error( $response );
	}

	/**
	 * Sets the merchant reference for the Kustom order. Goes to the order management API.
	 *
	 * @param string $klarna_order_id The Kustom Checkout order id.
	 * @param int    $order_id The WooCommerce order id.
	 * @return mixed
	 */
	public function set_merchant_reference( $klarna_order_id, $order_id ) {
		$request  = new KCO_Request_Set_Merchant_Reference();
		$response = $request->request( $klarna_order_id, $order_id );

		return $this->check_for_api_error( $response );
	}

	/**
	 * Acknowledges the order with Kustom Goes to the order management API.
	 *
	 * @param string $klarna_order_id The Kustom Checkout order id.
	 * @return mixed
	 */
	public function acknowledge_klarna_order( $klarna_order_id ) {
		$request  = new KCO_Request_Acknowledge_Order();
		$response = $request->request( $klarna_order_id );

		return $this->check_for_api_error( $response );
	}

	/**
	 * Acknowledges the order with Kustom Goes to the order management API.
	 *
	 * @param int    $order_id The WooCommerce order id.
	 * @param string $recurring_token The Kustom recurring token.
	 * @return mixed
	 */
	public function create_recurring_order( $order_id, $recurring_token ) {
		$request  = new KCO_Request_Create_Recurring();
		$response = $request->request( $order_id, $recurring_token );

		return $response;
	}

	/**
	 * Acknowledges the order with Kustom Goes to the order management API.
	 *
	 * @param string $klarna_order_id The Kustom Checkout order id.
	 * @return mixed
	 */
	public function get_klarna_om_order( $klarna_order_id ) {
		$request  = new KCO_Request_Get_Order();
		$response = $request->request( $klarna_order_id );

		return $this->check_for_api_error( $response );
	}

	/**
	 * Acknowledges the order with Kustom Goes to the order management API.
	 *
	 * @param string $klarna_order_id The Kustom Checkout order id.
	 * @param array  $klarna_order The Kustom order.
	 * @param int    $order_id The WooCommerce order id.
	 * @return mixed
	 */
	public function update_klarna_confirmation( $klarna_order_id, $klarna_order, $order_id ) {
		$request  = new KCO_Request_Update_Confirmation();
		$response = $request->request( $klarna_order_id, $klarna_order, $order_id );

		return $this->check_for_api_error( $response );
	}

	/**
	 * Checks for WP Errors and returns either the response as array or a false.
	 *
	 * @param array|WP_Error $response The response from the request.
	 * @return array|false The response array or false if there was an error.
	 */
	private function check_for_api_error( $response ) {
		if ( is_wp_error( $response ) ) {
			kco_print_error_message( $response );
			return false;
		}
		return $response;
	}

	// Deprecated functions.
	/**
	 * Deprecated function, adds support for the get_order function.
	 *
	 * @return object
	 */
	public function get_order() {
		wc_deprecated_function( 'get_order', '2.0.0', 'get_klarna_order' );
		$klarna_order = $this->get_klarna_order( WC()->session->get( 'kco_wc_order_id' ) );

		// Make Kustom order an object.
		$klarna_order = json_decode( wp_json_encode( $klarna_order ) );
		return $klarna_order;
	}

	/**
	 * Deprecated function, adds support for the request_pre_get_order function.
	 *
	 * @param  string $klarna_order_id Kustom order ID.
	 * @param  string $order_id WooCommerce order ID. Passed if request happens after WooCommerce has been created.
	 * @return object
	 */
	public function request_pre_get_order( $klarna_order_id, $order_id = null ) { // phpcs:ignore
		wc_deprecated_function( 'request_pre_get_order', '2.0.0', 'get_klarna_order' );
		$klarna_order = $this->get_klarna_order( $klarna_order_id );

		// Make Kustom order an object.
		$klarna_order = json_decode( wp_json_encode( $klarna_order ) );
		return $klarna_order;
	}

	/**
	 * Deprecated function, adds support for the request_post_get_order function.
	 *
	 * @param  string $klarna_order_id Kustom order ID.
	 * @param  string $order_id WooCommerce order ID. Passed if request happens after WooCommerce has been created.
	 * @return object
	 */
	public function request_post_get_order( $klarna_order_id, $order_id = null ) { // phpcs:ignore
		wc_deprecated_function( 'request_post_get_order', '2.0.0', 'get_klarna_order' );
		$klarna_order = $this->get_klarna_order( $klarna_order_id );

		// Make Kustom order an object.
		$klarna_order = json_decode( wp_json_encode( $klarna_order ) );
		return $klarna_order;
	}

	/**
	 * Deprecated function, adds support for the request_pre_create_order function.
	 *
	 * @return object
	 */
	public function request_pre_create_order() {
		wc_deprecated_function( 'request_post_get_order', '2.0.0', 'create_klarna_order' );
		$klarna_order = $this->create_klarna_order();

		// Make Kustom order an object.
		$klarna_order = json_decode( wp_json_encode( $klarna_order ) );
		return $klarna_order;
	}

	/**
	 * Deprecated function, adds support for the request_pre_update_order function.
	 *
	 * @return object
	 */
	public function request_pre_update_order() {
		wc_deprecated_function( 'request_pre_update_order', '2.0.0', 'update_klarna_order' );
		$klarna_order = $this->create_klarna_order();

		// Make Kustom order an object.
		$klarna_order = json_decode( wp_json_encode( $klarna_order ) );
		return $klarna_order;
	}

	/**
	 * Deprecated function, adds support for the get_snippet function.
	 *
	 * @param array $klarna_order The Kustom Checkout order.
	 * @return string
	 */
	public function get_snippet( $klarna_order ) {
		// Make Kustom order an object.
		$klarna_order = json_decode( wp_json_encode( $klarna_order ) );
		if ( ! is_wp_error( $klarna_order ) ) {
			return $klarna_order->html_snippet;
		}
		return $klarna_order->get_error_message();
	}

	/**
	 * Make an upsell request to Kustom.
	 *
	 * @param int    $order_id The WooCommerce order id.
	 * @param string $upsell_uuid The unique id for the upsell request.
	 * @return array|WP_Error
	 */
	public function upsell_klarna_order( $order_id, $upsell_uuid ) {
		$order           = wc_get_order( $order_id );
		$klarna_order_id = $order->get_meta( '_wc_klarna_order_id', true );
		$request         = new KCO_Request_Upsell_Order();
		$response        = $request->request( $klarna_order_id, $order_id, $upsell_uuid );

		return $response;
	}
}
