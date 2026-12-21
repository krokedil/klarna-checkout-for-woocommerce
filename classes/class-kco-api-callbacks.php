<?php
/**
 * API Callbacks class.
 *
 * @package Klarna_Checkout/Classes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * KCO_API_Callbacks class.
 *
 * Class that handles KCO API callbacks.
 */
class KCO_API_Callbacks {

	/**
	 * The reference the *Singleton* instance of this class.
	 *
	 * @var KCO_API_Callbacks
	 */
	private static $instance;

	/**
	 * Returns the *Singleton* instance of this class.
	 *
	 * @return KCO_API_Callbacks The *Singleton* instance.
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * KCO_API_Callbacks constructor.
	 */
	public function __construct() {
		add_action( 'woocommerce_api_kco_wc_push', array( $this, 'push_cb' ) );
		add_action( 'woocommerce_api_kco_wc_address_update', array( $this, 'address_update_cb' ) );
	}

	/**
	 * Push callback function.
	 */
	public function push_cb() {
		/**
		 * 1. Handle POST request
		 * 2. Request the order from Kustom
		 * 4. Acknowledge the order
		 * 5. Send merchant_reference1
		 */
		$klarna_order_id = filter_input( INPUT_GET, 'kco_wc_order_id', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		// Do nothing if there's no Kustom Checkout order ID.
		if ( empty( $klarna_order_id ) ) {
			return;
		}

		$this->process_push( $klarna_order_id );
	}

	/**
	 * Handle a push notification for a Kustom order. Also used by the express push route.
	 *
	 * @param string $klarna_order_id The Kustom order ID.
	 */
	public function process_push( $klarna_order_id ) {
		KCO_WC()->logger->log( 'Push callback hit for order: ' . $klarna_order_id );

		// Let other plugins hook into the push notification.
		// Used by Klarna_Checkout_Subscription::handle_push_cb_for_payment_method_change().
		/**
		 * Fires when a push notification is received from Kustom, before the WooCommerce order is processed.
		 *
		 * @param string $klarna_order_id The Kustom order ID.
		 */
		do_action( 'wc_klarna_push_cb', $klarna_order_id );

		$order = kco_get_order_by_klarna_id( $klarna_order_id );
		if ( empty( $order ) ) {
			// Backup order creation.
			KCO_WC()->logger->log( 'ERROR Push callback but no existing WC order found for Kustom order ID ' . stripslashes_deep( wp_json_encode( $klarna_order_id ) ) );
			$this->push_processed( $klarna_order_id, null, 'error', 'order_not_found' );
			return;

		}

		$order_id = $order->get_id();

		$did_lock = false;
		if ( apply_filters( 'kco_wc_lock_confirmation', true, $klarna_order_id, $order_id ) ) {
			$did_lock = KCO_Confirmation::lock_kco_confirmation( $klarna_order_id, $order_id );
			if ( ! $did_lock ) {
				KCO_WC()->logger->log( "[PUSH CALLBACK]: Simultaneous push callback for Kustom order ID $klarna_order_id and WooCommerce order ID $order_id. Stopping process." );
				$this->push_processed( $klarna_order_id, $order_id, 'ignored', 'locked' );
				return;
			}
		}

		try {
			if ( $order ) {
				// Get the Kustom order data.
				/**
				 * Filters the Kustom order data retrieved during the push notification callback.
				 *
				 * @param array|false $klarna_order The Kustom order data from the order management API, or false on failure.
				 */
				$klarna_order = apply_filters(
					'kco_wc_api_callbacks_push_klarna_order',
					KCO_WC()->api->get_klarna_om_order( $klarna_order_id )
				);

				if ( empty( $klarna_order ) || is_wp_error( $klarna_order ) ) {
					KCO_WC()->logger->log( '[PUSH CALLBACK]: ERROR Push callback failed to get Kustom order data for Kustom order ID ' . stripslashes_deep( wp_json_encode( $klarna_order_id ) ) );
					$this->push_processed( $klarna_order_id, $order_id, 'error', 'order_fetch_failed' );
					return;
				}

				if ( ! kco_validate_order_total( $klarna_order, $order ) || ! kco_validate_order_content( $klarna_order, $order ) ) {
					$this->push_processed( $klarna_order_id, $order_id, 'error', 'order_mismatch' );
					return;
				}

				// The Woo order was already created. Check if order status was set (in process_payment_handler).
				if ( empty( $order->get_date_paid() ) ) {
					kco_use_kustom_order( $order, $klarna_order_id );
					if ( 'ACCEPTED' === $klarna_order['fraud_status'] ) {
						$order->payment_complete( $klarna_order_id );
						// translators: Kustom order ID.
						$note = sprintf( __( 'Payment via Kustom Checkout, order ID: %s', 'klarna-checkout-for-woocommerce' ), sanitize_key( $klarna_order['order_id'] ) );
						$order->add_order_note( $note );
						/**
						 * Triggers after an accepted Kustom order has been completed.
						 *
						 * @link https://docs.krokedil.com/kustom-checkout-for-woocommerce/customization/hooks-action-filter/#add-additional-checkboxes Add additional checkboxes
						 * @param int   $order_id     The WooCommerce order ID.
						 * @param array $klarna_order The Kustom order data.
						 */
						do_action( 'kco_wc_payment_complete', $order_id, $klarna_order );
					} elseif ( 'REJECTED' === $klarna_order['fraud_status'] ) {
						$order->update_status( 'on-hold', __( 'Kustom Checkout order was rejected.', 'klarna-checkout-for-woocommerce' ) );
					} elseif ( 'PENDING' === $klarna_order['fraud_status'] ) {
						// translators: Kustom order ID.
						$note = sprintf( __( 'Kustom order is under review, order ID: %s.', 'klarna-checkout-for-woocommerce' ), sanitize_key( $klarna_order['order_id'] ) );
						$order->update_status( 'on-hold', $note );
					}

					kco_signal_order_confirmed( $order, $klarna_order_id, (string) $klarna_order['fraud_status'], (string) ( $klarna_order['initial_payment_method']['type'] ?? '' ) );
				}

				// Acknowledge order in Kustom.
				$acknowledged = KCO_WC()->api->acknowledge_klarna_order( $klarna_order_id );

				// Set the merchant references for the order.
				$referenced = KCO_WC()->api->set_merchant_reference( $klarna_order_id, $order_id );

				if ( false === $acknowledged ) {
					$this->push_processed( $klarna_order_id, $order_id, 'error', 'acknowledge_failed' );
				} elseif ( false === $referenced ) {
					$this->push_processed( $klarna_order_id, $order_id, 'error', 'merchant_reference_failed' );
				} else {
					$this->push_processed( $klarna_order_id, $order_id, 'processed' );
				}
			}
		} finally {
			if ( $did_lock ) {
				KCO_Confirmation::unlock_kco_confirmation( $klarna_order_id, $order_id );
			}
		}
	}

	/**
	 * Signals how a push notification was handled.
	 *
	 * @param string   $klarna_order_id The Kustom order ID.
	 * @param int|null $order_id        The WooCommerce order ID, null when no order was found.
	 * @param string   $result          One of processed, ignored or error.
	 * @param string   $reason          A short machine readable reason, empty when processed.
	 * @return void
	 */
	private function push_processed( $klarna_order_id, $order_id, $result, $reason = '' ) {
		/**
		 * Fires when a push notification from Kustom has been handled.
		 *
		 * Carries only ids and codes, never customer data. Fires after the push is handled and does not affect the flow.
		 * Push notifications for a subscription payment method change end in wc_klarna_push_cb and never reach this hook.
		 *
		 * Results and reasons:
		 * - processed: the order was handled and acknowledged with Kustom. The reason is empty.
		 * - ignored, locked: another request is confirming the same order.
		 * - error, order_not_found: no WooCommerce order has this Kustom order ID.
		 * - error, order_fetch_failed: the order could not be read from Kustom.
		 * - error, order_mismatch: the Kustom order's total or content does not match the WooCommerce order.
		 * - error, acknowledge_failed: the order was handled, but acknowledging it with Kustom failed.
		 * - error, merchant_reference_failed: the order was handled and acknowledged, but setting the merchant reference failed.
		 *
		 * @since 2.26.0
		 *
		 * @param string   $klarna_order_id The Kustom order ID.
		 * @param int|null $order_id        The WooCommerce order ID, null when no order was found.
		 * @param string   $result          One of processed, ignored or error.
		 * @param string   $reason          A short machine readable reason, see above. Empty when processed.
		 */
		do_action( 'kco_push_processed', $klarna_order_id, $order_id, $result, $reason );
	}

	/**
	 * Address update callback function.
	 * Response must be sent to Kustom API.
	 *
	 * @link https://docs.kustom.co/v3/checkout/additional-resources/server-side-callbacks#address-update
	 * @ref  https://github.com/mmartche/coach/blob/30022c266089fc7499c54e149883e951c288dc9f/catalog/controller/extension/payment/klarna_checkout.php#L509
	 */
	public function address_update_cb() {
		// Currently disabled, because of how response body needs to be calculated in WooCommerce.
	}
}

KCO_API_Callbacks::get_instance();
