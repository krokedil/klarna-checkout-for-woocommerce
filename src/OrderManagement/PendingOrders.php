<?php
namespace Krokedil\KustomCheckout\OrderManagement;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PendingOrders class.
 *
 * Handles pending orders.
 */
class PendingOrders {

	/**
	 * Notification listener for Pending orders.
	 *
	 * @param string $klarna_order_id Kustom order ID.
	 *
	 * @link https://developers.klarna.com/en/us/kco-v3/pending-orders
	 */
	public static function notification_listener( $klarna_order_id = null ) {
		$order_id = filter_input( INPUT_GET, 'order_id', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( empty( $klarna_order_id ) ) {
			$klarna_order_id = filter_input( INPUT_GET, 'kco_wc_order_id', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		}

		// Get order id from the Kustom order id.
		if ( empty( $order_id ) && ! empty( $klarna_order_id ) ) {
			$order_id = self::get_order_id_from_klarna_order_id( $klarna_order_id );
		}

		// Get the Kustom order id from order id.
		if ( empty( $klarna_order_id ) && ! empty( $order_id ) ) {
			$klarna_order_id = self::get_klarna_order_id_from_order_id( $order_id );
		}

		// Bail if we do not have the order id or a Kustom order id.
		if ( empty( $order_id ) || empty( $klarna_order_id ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$order_management = \KCO_WC()->order_management ?? null;
		if ( ! $order_management instanceof OrderManagement ) {
			return;
		}

		// The same lock as the confirmation page and the push, so the three never resolve one order at the same time.
		$did_lock = false;
		/** This filter is documented in includes/kco-functions.php */
		if ( apply_filters( 'kco_wc_lock_confirmation', true, $klarna_order_id, $order->get_id() ) ) {
			$did_lock = \KCO_Confirmation::lock_kco_confirmation( $klarna_order_id, $order->get_id() );
			if ( ! $did_lock ) {
				\KCO_Logger::log( "Simultaneous pending order notification for Kustom order ID $klarna_order_id and WooCommerce order ID {$order->get_id()}. Stopping process." );
				return;
			}
		}

		try {
			// Check the order status for the Kustom order. Bail if it does not exist in order management.
			$klarna_order = $order_management->retrieve_klarna_order( $order->get_id() );
			if ( is_wp_error( $klarna_order ) ) {
				return;
			}

			// If a paid date is set, the order has already been processed. It is therefore not a pending order.
			if ( ! empty( $order->get_date_paid() ) ) {
				return;
			}

			// Use the order from Kustom for the fraud status check.
			if ( 'ACCEPTED' === $klarna_order->fraud_status ) {
				$order->payment_complete( $klarna_order_id );
				$order->add_order_note( 'Payment with Kustom is accepted.' );
			} elseif ( 'REJECTED' === $klarna_order->fraud_status || 'STOPPED' === $klarna_order->fraud_status ) {
				// Set meta field so order cancellation doesn't trigger Kustom API requests.
				$order->update_meta_data( '_wc_klarna_pending_to_cancelled', true );
				$order->update_status( 'cancelled', 'Kustom order rejected.' );
				$order->save();
				wc_mail(
					get_option( 'admin_email' ),
					'Kustom order rejected',
					sprintf(
						'Kustom has identified order %1$s, Kustom Reference %2$s as high risk and request that you do not ship this order. Please contact the Kustom Fraud Team to resolve.',
						$order->get_order_number(),
						$klarna_order->order_id
					)
				);
			}

			\kco_signal_order_confirmed( $order, $klarna_order_id, (string) $klarna_order->fraud_status, (string) ( $klarna_order->initial_payment_method->type ?? '' ) );
		} finally {
			if ( $did_lock ) {
				\KCO_Confirmation::unlock_kco_confirmation( $klarna_order_id, $order->get_id() );
			}
		}
	}

	/**
	 * Gets WooCommerce order ID from Kustom order ID.
	 *
	 * @param string $klarna_order_id The Kustom order id.
	 * @return int|null The WooCommerce order ID or null if not found.
	 */
	private static function get_order_id_from_klarna_order_id( $klarna_order_id ) {
		$order = kco_get_order_by_klarna_id( $klarna_order_id );

		return $order ? $order->get_id() : null;
	}

	/**
	 * Get Kustom order id from WooCommerce order id.
	 *
	 * @param int $order_id The WooCommerce order id.
	 * @return string|bool
	 */
	private static function get_klarna_order_id_from_order_id( $order_id ) {
		return wc_get_order( $order_id )->get_meta( '_wc_klarna_order_id', true );
	}
}
