<?php
namespace Krokedil\KustomCheckout\CheckoutFlow;

use Exception;
use Krokedil\KustomCheckout\Express\Express;
use Krokedil\KustomCheckout\Utility\BlocksUtility;
use Krokedil\KustomCheckout\Utility\SettingsUtility;

/**
 * Abstract class for processing different checkout flows.
 */
abstract class CheckoutFlow {
	/**
	 * Process the payment depending on the flow that should be used.
	 *
	 * @param int $order_id The WooCommerce order id.
	 *
	 * @return array
	 * @throws Exception If there is an error during the payment processing.
	 */
	public static function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			$message = __( 'Invalid order ID.', 'klarna-checkout-for-woocommerce' );
			throw new Exception( esc_html( $message ) );
		}
		$handler         = self::get_handler();
		$kustom_order_id = $order->get_meta( '_wc_klarna_order_id', true );
		if ( empty( $kustom_order_id ) && WC()->session ) {
			$kustom_order_id = WC()->session->get( 'kco_wc_order_id' );
		}
		if ( empty( $kustom_order_id ) ) {
			$kustom_order_id = 'N/A';
		}

		\KCO_Logger::log( \sprintf( 'Processing order %s|%s (Kustom ID: %s) with flow %s.', $order->get_id(), $order->get_order_number(), $kustom_order_id, \get_class( $handler ) ) );

		return $handler->process( $order );
	}

	/**
	 * Get the appropriate checkout flow handler based on the settings or context.
	 *
	 * @return CheckoutFlow
	 */
	public static function get_handler() {
		$flow_setting   = SettingsUtility::get_setting( 'checkout_flow', 'embedded' );
		$change_payment = filter_input( INPUT_GET, 'change_payment_method', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$order_pay      = is_wc_endpoint_url( 'order-pay' );
		$blocks_enabled = BlocksUtility::is_checkout_block_enabled();

		$is_store_api = WC()->is_store_api_request();
		$is_express   = $is_store_api && ! empty( $_POST[ Express::ORDER_META ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only checks presence, set by OrderValidation.
		$is_embedded  = $is_store_api && 'embedded' === sanitize_key( wp_unslash( $_POST['_wc_klarna_checkout_flow'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only compares, set by OrderValidation.
		if ( $is_express || $is_embedded ) {
			return new EmbeddedBlockFlow();
		}

		// If we are on the change_payment or order_pay pages, use the redirect flow no matter the setting.
		if ( $change_payment || $order_pay ) {
			return new RedirectFlow();
		}

		// If the checkout block is enabled, use the embedded block flow no matter the setting.
		if ( $blocks_enabled ) {
			return new EmbeddedBlockFlow();
		}

		switch ( $flow_setting ) {
			case 'redirect':
				return new RedirectFlow();
			case 'embedded':
			default:
				return new EmbeddedFlow();
		}
	}

	/**
	 * Process the payment for the WooCommerce order.
	 *
	 * @param \WC_Order $order The WooCommerce order to be processed.
	 *
	 * @return array
	 * @throws Exception If there is an error during the payment processing.
	 */
	abstract public function process( $order );

	/**
	 * Get the Kustom order id for the order.
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return string|null The Kustom order id or null if not set.
	 * @throws Exception If there is an error retrieving the Kustom order id.
	 */
	public function get_klarna_order_id( $order ) {
		// For the initial subscription, the Kustom order ID should always exist in the session.
		// This also applies to (pending) renewal subscription since existing Kustom order ID is no longer valid for the renewal, we must retrieve it from the session, not the order.
		$is_subscription = false;
		if ( function_exists( 'wcs_order_contains_subscription' ) && wcs_order_contains_subscription( $order, array( 'parent', 'resubscribe', 'switch', 'renewal' ) ) ) {
			$is_subscription = true;
		} elseif ( function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) ) {
			$is_subscription = true;
		}

		if ( ! empty( $order ) && ! $is_subscription ) {
			$klarna_order_id = $order->get_meta( '_wc_klarna_order_id', true );
		}
		$klarna_order_id = ! empty( $klarna_order_id ) ? $klarna_order_id : WC()->session->get( 'kco_wc_order_id' );

		if ( empty( $klarna_order_id ) ) {
			throw new Exception( __( 'Kustom order ID not found.', 'klarna-checkout-for-woocommerce' ) ); // phpcs:ignore
		}

		return $klarna_order_id;
	}

	/**
	 * Log extra shipping debug information.
	 *
	 * @param string    $klarna_order_id The Kustom order ID.
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return void
	 */
	public function debug_log_shipping( $klarna_order_id, $order ) {
		try {
			$shipping_debug_log = array(
				'kco_order_id'           => $klarna_order_id,
				'wc_order_shipping'      => $order->get_shipping_method(),
				'wc_session_shipping'    => WC()->session->get( 'chosen_shipping_methods' ),
				// selected_shipping_option is only available if shipping is displayed in iframe.
				'kco_order_shipping'     => $klarna_order['selected_shipping_option'] ?? 'N/A',
				'kco_shipping_transient' => get_transient( "kss_data_$klarna_order_id" ),
			);
			$data               = wp_json_encode( $shipping_debug_log );
			\KCO_Logger::log( "Extra shipping debug: $data" );
		} catch ( Exception $e ) {
			\KCO_Logger::log( 'Extra shipping debug: Error generating log due to ' . $e->getMessage() );
		}
	}

	/**
	 * Get the order number from the order, with a fallback to N/A.
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return string
	 */
	public function get_order_number( $order ) {
		return $order->get_order_number() ?? $order->get_id() ?? 'N/A';
	}

	/**
	 * Get the Kustom order for an order number, or throw an error.
	 *
	 * @param string $klarna_order_id The Kustom order ID.
	 *
	 * @return array
	 * @throws Exception If the Kustom order is not found or if there is an error.
	 */
	public function get_klarna_order( $klarna_order_id ) {
		$klarna_order = KCO_WC()->api->get_klarna_order( $klarna_order_id );

		if ( is_wp_error( $klarna_order ) || empty( $klarna_order ) ) {
			throw new Exception( __( 'Kustom order not found or an error occurred.', 'klarna-checkout-for-woocommerce' ) ); // phpcs:ignore
		}

		return $klarna_order;
	}

	/**
	 * Save metadata to the order.
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 * @param array     $klarna_order The Kustom order data.
	 * @param string    $checkout_flow The checkout flow type (e.g., 'embedded', 'redirect').
	 * @param bool      $save Whether to save the order metadata or not. Default is true.
	 *
	 * @return void
	 */
	public function save_order_metadata( $order, $klarna_order, $checkout_flow, $save = true ) {
		// Set Kustom Checkout flow.
		$order->update_meta_data( '_wc_klarna_checkout_flow', sanitize_text_field( $checkout_flow ) );

		// Set Kustom order ID. The one it replaces is kept, since the customer can still complete that Kustom order.
		kco_set_kustom_order_id( $order, $klarna_order['order_id'] );

		// Set recurring order.
		$kco_recurring_order = isset( $klarna_order['recurring'] ) && true === $klarna_order['recurring'] ? 'yes' : 'no';
		$order->update_meta_data( '_kco_recurring_order', sanitize_key( $kco_recurring_order ) );

		// Set recurring token if it exists.
		if ( isset( $klarna_order['recurring_token'] ) ) {
			$order->update_meta_data( '_kco_recurring_token', sanitize_key( $klarna_order['recurring_token'] ) );
		}

		$environment = SettingsUtility::is_testmode() ? 'test' : 'live';
		$order->update_meta_data( '_wc_klarna_environment', $environment );

		$klarna_country = wc_get_base_location()['country'];
		$order->update_meta_data( '_wc_klarna_country', $klarna_country );

		$shipping_phone = $klarna_order['shipping_address']['phone'] ?? $klarna_order['billing_address']['phone'] ?? '';
		if ( ! empty( $shipping_phone ) ) {
			// NOTE: Since we declare support for WC v4+, and WC_Order::set_shipping_phone was only added in 5.6.0, we need to use update_meta_data instead. There is no default shipping email field in WC.
			if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '5.6.0', '>=' ) ) {
				$order->set_shipping_phone( sanitize_text_field( $shipping_phone ) );
			} else {
				$order->update_meta_data( '_shipping_phone', sanitize_text_field( $shipping_phone ) );
			}
		}

		$shipping_email = $klarna_order['shipping_address']['email'] ?? $klarna_order['billing_address']['email'] ?? '';
		$order->update_meta_data( '_shipping_email', sanitize_text_field( $shipping_email ) );

		$this->maybe_set_selected_pickup_point_on_order( $order, $klarna_order );

		if ( $save ) {
			$order->save();
		}
	}

	/**
	 * Reconcile the selected pickup point on the order's shipping line with the Kustom order data.
	 *
	 * When Kustom Shipping Assistant is backed by WooCommerce (via Kroconnect's KSA integration), the customer
	 * may pick a pickup point in the iframe after the WC shipping rate was built. In that window the order's
	 * shipping line meta can disagree with what the customer actually selected. The Kustom order is the source
	 * of truth, so we copy `selected_shipping_option.delivery_details.pickup_location` onto the matching
	 * shipping line. Lines without `krokedil_pickup_points` meta belong to other TMS integrations and are left
	 * untouched.
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 * @param array     $klarna_order The Kustom order data.
	 *
	 * @return void
	 */
	protected function maybe_set_selected_pickup_point_on_order( $order, $klarna_order ) {
		$pickup_location    = $klarna_order['selected_shipping_option']['delivery_details']['pickup_location'] ?? null;
		$shipping_method_id = $klarna_order['selected_shipping_option']['id'] ?? null;

		if ( empty( $pickup_location['id'] ) || empty( $shipping_method_id ) ) {
			return;
		}

		foreach ( $order->get_items( 'shipping' ) as $shipping_line ) {
			/**
			 * Shipping line item.
			 *
			 * @var \WC_Order_Item_Shipping $shipping_line
			 */
			$instance_id = $shipping_line->get_instance_id();
			$rate_id     = $instance_id ? $shipping_line->get_method_id() . ':' . $instance_id : $shipping_line->get_method_id();

			if ( $rate_id !== $shipping_method_id ) {
				continue;
			}

			$pickup_points_json = $shipping_line->get_meta( 'krokedil_pickup_points' );
			if ( empty( $pickup_points_json ) ) {
				continue;
			}

			$pickup_points = json_decode( $pickup_points_json, true );
			if ( ! is_array( $pickup_points ) ) {
				continue;
			}

			foreach ( $pickup_points as $pickup_point ) {
				if ( ! isset( $pickup_point['id'] ) || (string) $pickup_point['id'] !== (string) $pickup_location['id'] ) {
					continue;
				}

				$shipping_line->update_meta_data( 'krokedil_selected_pickup_point_id', $pickup_point['id'] );
				$shipping_line->update_meta_data( 'krokedil_selected_pickup_point', wp_json_encode( $pickup_point ) );
				break;
			}
		}
	}

	/**
	 * Return error response.
	 *
	 * @param string|null $error_message The error message to return. If null, a default message will be used.
	 *
	 * @return array
	 */
	public static function error_response( $error_message = null ) {
		return array(
			'result'   => 'error',
			'messages' => $error_message ?? __( 'There was an error processing your payment. Please try again.', 'klarna-checkout-for-woocommerce' ),
		);
	}
}
