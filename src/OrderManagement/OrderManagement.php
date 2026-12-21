<?php

namespace Krokedil\KustomCheckout\OrderManagement;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Required minimums and constants
 */
use Krokedil\KustomCheckout\OrderManagement\Settings;
use Krokedil\KustomCheckout\OrderManagement\Request\Get\RequestGetOrder;
use Krokedil\KustomCheckout\OrderManagement\Request\Post\RequestPostRefund;
use Krokedil\KustomCheckout\OrderManagement\Request\Post\RequestPostCapture;
use Krokedil\KustomCheckout\OrderManagement\Request\Patch\RequestPatchUpdate;
use Krokedil\KustomCheckout\OrderManagement\Request\Post\RequestPostCancel;
use Krokedil\KustomCheckout\OrderManagement\MetaBox;
use Krokedil\KustomCheckout\OrderManagement\Ajax;
use Krokedil\KustomCheckout\OrderManagement\PendingOrders;
use Krokedil\KustomCheckout\InPersonPayments\RefundDevice;
use Krokedil\KustomCheckout\InPersonPayments\RefundLines;
use Krokedil\KustomCheckout\Utility\OrderUtility;
use KrokedilKlarnaCheckoutDeps\Krokedil\Support\SystemReport;

/**
 * Kustom Order Management class.
 *
 * The main class responsible for initializing the plugin.
 */
class OrderManagement {

	/**
	 * Kustom Order Management settings.
	 *
	 * @var Settings $settings
	 */
	public $settings;

	/**
	 * Kustom Order Management metabox.
	 *
	 * @var MetaBox $metabox
	 */
	public $metabox;

	/**
	 * Kustom Order Management AJAX handler.
	 *
	 * @var Ajax $ajax
	 */
	public $ajax;

	/**
	 * Kustom Order Management return fee handler.
	 *
	 * @var ReturnFee $return_fee
	 */
	public $return_fee;

	/**
	 * SystemReport instance.
	 *
	 * @var SystemReport
	 */
	private $system_report;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->init();
	}

	/**
	 * Init the plugin at plugins_loaded.
	 */
	public function init() {

		// If the Klarna Order Management plugin is active, do nothing.
		if ( class_exists( 'WC_Klarna_Order_Management' ) ) {

			add_action(
				'admin_notices',
				function () {
					?>
					<div class="notice notice-error">
							<p><strong><?php esc_html_e( 'Order Management is now included in Kustom Checkout for WooCommerce.', 'klarna-checkout-for-woocommerce' ); ?></strong></p>
							<p><?php esc_html_e( 'You no longer need the separate Klarna Order Management plugin.', 'klarna-checkout-for-woocommerce' ); ?></p>
					</div>
					<?php
				}
			);

			return;
		}

		$this->settings   = new Settings();
		$this->metabox    = new MetaBox( $this );
		$this->ajax       = new Ajax();
		$this->return_fee = new ReturnFee();

		add_action( 'kco_wc_supports', array( $this, 'add_gateway_support' ) );

		$report_about        = array(
			array( 'id' => 'kom_enabled' ),
			array( 'id' => 'kom_auto_capture' ),
			array( 'id' => 'kom_auto_cancel' ),
			array( 'id' => 'kom_auto_update' ),
			array( 'id' => 'kom_auto_order_sync' ),
			array( 'id' => 'kom_force_full_capture' ),
		);
		$this->system_report = new SystemReport( 'kco', 'Kustom Order Management for WooCommerce', $report_about );

		// Cancel order.
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'cancel_klarna_order' ) );

		// Capture an order.
		add_action( 'woocommerce_order_status_completed', array( $this, 'capture_klarna_order' ) );

		// Update an order.
		add_action( 'woocommerce_saved_order_items', array( $this, 'update_klarna_order_items' ), 10, 2 );

		// Refund an order. Runs after lower-priority callbacks so they can't discard our result.
		add_filter( 'wc_klarna_checkout_process_refund', array( $this, 'refund_klarna_order' ), PHP_INT_MAX, 4 );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin' ) );
	}

	/**
	 * Register and enqueue scripts for the admin.
	 *
	 * @return void
	 */
	public function enqueue_admin() {
		$order_id = Utility::get_the_ID();
		if ( empty( $order_id ) ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( empty( $order ) ) {
			return;
		}

		if ( ! OrderUtility::is_kustom_order( $order ) ) {
			return;
		}

		$params = array(
			'ajax_url'                                => admin_url( 'admin-ajax.php' ),
			'with_return_fee_text'                    => __( 'minus a return fee of', 'klarna-checkout-for-woocommerce' ),
			'refund_amount_less_than_return_fee_text' => __( 'Refund amount is less than the return fee.', 'klarna-checkout-for-woocommerce' ),
		);

		if ( isset( $this->metabox ) ) {
			$params = array_merge(
				$params,
				array(
					'ajax'    => array(
						'setOrderSync' => array(
							'url'    => admin_url( 'admin-ajax.php' ),
							'action' => 'woocommerce_kom_wc_set_order_sync',
							'nonce'  => wp_create_nonce( 'kom_wc_set_order_sync' ),
						),
					),
					'orderId' => $order_id,
				)
			);
		}

		wp_enqueue_style( 'kom-admin-style', plugin_dir_url( __FILE__ ) . '/assets/css/klarna-order-management.css', array(), KCO_WC_VERSION );
		wp_register_script(
			'kom-admin-js',
			plugin_dir_url( __FILE__ ) . '/assets/js/klarna-order-management.js',
			array( 'jquery' ),
			KCO_WC_VERSION,
			true
		);

		wp_localize_script(
			'kom-admin-js',
			'komAdminParams',
			$params
		);

		wp_enqueue_script( 'kom-admin-js' );
	}

	/**
	 * Add refunds support to the Kustom Checkout gateway.
	 *
	 * @param array $features Supported features.
	 *
	 * @return array $features Supported features.
	 */
	public function add_gateway_support( $features ) {
		// Without order management, refunds must be made in the Kustom portal and only registered in WooCommerce.
		if ( Settings::is_enabled() ) {
			$features[] = 'refunds';
		}

		return $features;
	}

	/**
	 * Cancels a Kustom order.
	 *
	 * @param int  $order_id Order ID.
	 * @param bool $action If this was triggered through an action or not.
	 *
	 * @return bool|null|\WP_Error Returns bool true if cancellation was successful or a WP_Error object if not.
	 */
	public function cancel_klarna_order( $order_id, $action = false ) {

		$options = $this->settings->get_settings( $order_id );
		if ( ! isset( $options['kom_auto_cancel'] ) || 'yes' === $options['kom_auto_cancel'] || $action ) {
			$order = wc_get_order( $order_id );

			// If the order was not paid using the plugin that instanced this class, bail.
			if ( ! OrderUtility::is_kustom_order( $order ) ) {
				return null;
			}

			// The merchant manages orders outside of WooCommerce.
			if ( ! $action && ! Settings::is_enabled() ) {
				return new \WP_Error( 'order_management_disabled', 'Order management is disabled.' );
			}

			// The merchant has disconnected the order from the order manager.
			if ( $order->get_meta( '_kom_disconnect' ) ) {
				return new \WP_Error( 'order_sync_off', 'Order management is disabled' );
			}

			// Check if the order has been paid.
			if ( empty( $order->get_date_paid() ) ) {
				return new \WP_Error( 'not_paid', 'Order has not been paid.' );
			}

			// Don't do this if the order is being rejected in pending flow.
			if ( $order->get_meta( '_wc_klarna_pending_to_cancelled', true ) ) {
				return new \WP_Error( 'rejected_in_pending_flow', 'Order is being rejected in pending flow.' );
			}

			// Retrieve Kustom order first.
			$klarna_order = $this->retrieve_klarna_order( $order_id );

			if ( is_wp_error( $klarna_order ) ) {
				$order->add_order_note( 'Kustom order could not be cancelled due to an error.' );
				$order->save();

				return new \WP_Error( 'object_error', 'Kustom order object is of type WP_Error.', $klarna_order );
			}

			// Captured, part-captured and cancelled orders cannot be cancelled.
			if ( in_array( $klarna_order->status, array( 'CAPTURED', 'PART_CAPTURED' ), true ) ) {
				$order->add_order_note( 'The Kustom order cannot be cancelled due to it already being captured.' );
				$order->save();
				return new \WP_Error( 'already_captured', 'Kustom order is captured and must be refunded.' );
			} elseif ( 'CANCELLED' === $klarna_order->status ) {
				$order->add_order_note( 'Kustom order has already been cancelled.' );
				$order->save();
				return new \WP_Error( 'already_cancelled', 'Kustom order is already cancelled.' );
			} else {
				$request  = new RequestPostCancel( $this, array( 'order_id' => $order_id ) );
				$response = $this->report()->request( $request->request() );
				$this->order_management_result( 'cancel', $order, $response, $request );

				if ( ! is_wp_error( $response ) ) {
					$order->add_order_note( 'Kustom order cancelled.' );
					$order->update_meta_data( '_wc_klarna_cancelled', 'yes' );
					if ( $order->save() ) {
						return true;
					} else {
						return new \WP_Error( 'save_error', 'Could not save WooCommerce order object.' );
					}
				} else {
					$order->add_order_note( 'Could not cancel Kustom order. ' . $response->get_error_message() . '.' );
					$order->save();
					return new \WP_Error( 'unknown_error', 'Response object is of type WP_Error.', $response );
				}
			}
		}

		return true;
	}

	/**
	 * Updates Kustom order items.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $items Order items.
	 * @param bool  $action If this was triggered by an action.
	 *
	 * @return \WP_Error|null|true Returns true if updating was successful or a WP_Error object if not.
	 */
	public function update_klarna_order_items( $order_id, $items, $action = false ) {
		$options = $this->settings->get_settings( $order_id );
		$order   = wc_get_order( $order_id );

		// If the order was not paid using the plugin that instanced this class, bail.
		if ( 'kco' !== $order->get_payment_method() ) {
			return null;
		}

		// Are we on the subscription page?
		if ( 'shop_subscription' === $order->get_type() ) {
			$token_key = '_kco_recurring_token';

			// Did the customer update the subscription's recurring token?
			$recurring_token = wc_get_var( $items[ $token_key ] );
			$existing_token  = $order->get_meta( $token_key );
			if ( ! empty( $recurring_token ) && $existing_token !== $recurring_token ) {
				$order->update_meta_data( $token_key, $recurring_token );
				$order->add_order_note(
					sprintf(
					// translators: 1: User name, 2: Existing token, 3: New token.
						__( '%1$s updated the subscription recurring token from "%2$s" to "%3$s".', 'klarna-checkout-for-woocommerce' ),
						ucfirst( wp_get_current_user()->display_name ),
						$existing_token,
						$recurring_token
					)
				);
				$order->save();

				// If the recurring token was changed, we can assume the merchant didn't update the subscription as that would require a recurring token which as has now been modified, but not yet saved.
				return true;
			}

			// A subscription is not a Kustom order. Any Kustom order ID it carries was copied from the parent order.
			return null;
		}

		if ( ! isset( $options['kom_auto_update'] ) || 'yes' === $options['kom_auto_update'] || $action ) {

			// The merchant manages orders outside of WooCommerce.
			if ( ! $action && ! Settings::is_enabled() ) {
				return new \WP_Error( 'order_management_disabled', 'Order management is disabled.' );
			}

			// The merchant has disconnected the order from the order manager.
			if ( $order->get_meta( '_kom_disconnect' ) ) {
				return new \WP_Error( 'order_sync_off', 'Order management is disabled' );
			}

			// Check if the order has been paid.
			if ( empty( $order->get_date_paid() ) ) {
				return new \WP_Error( 'not_paid', 'Order has not been paid.' );
			}

			/**
			 * Filters the WooCommerce order statuses in which order updates are synced to Kustom.
			 *
			 * @param string[] $allowed_statuses The allowed order statuses, without the "wc-" prefix. Default array( 'on-hold' ).
			 */
			$allowed_statuses = apply_filters( 'kom_allowed_update_statuses', array( 'on-hold' ) );

			// Changes are only possible if order is an allowed order status.
			if ( ! in_array( $order->get_status(), $allowed_statuses, true ) ) {
				return new \WP_Error( 'not_allowed_status', 'Order is not in allowed status.' );
			}

			// Retrieve Kustom order first.
			$klarna_order = $this->retrieve_klarna_order( $order_id );
			if ( is_wp_error( $klarna_order ) ) {
				// translators: %s: Error message from Kustom.
				$note = sprintf( __( 'Kustom order could not be updated due to an error: %s.', 'klarna-checkout-for-woocommerce' ), $klarna_order->get_error_message() );
				$order->add_order_note( $this->format_error_note( $note, $klarna_order ) );
				$order->save();

				return new \WP_Error( 'object_error', 'Kustom order object is of type WP_Error.', $klarna_order );
			}

			if ( ! in_array( $klarna_order->status, array( 'CANCELLED', 'CAPTURED', 'PART_CAPTURED' ), true ) ) {
				$request  = new RequestPatchUpdate(
					$this,
					array(
						'request'      => 'update_order_lines',
						'order_id'     => $order_id,
						'klarna_order' => $klarna_order,
					)
				);
				$response = $this->report()->request( $request->request() );
				if ( ! is_wp_error( $response ) ) {
					$order->add_order_note( 'Kustom order updated.' );
					$order->save();
				} else {
					$reason = $response->get_error_message();
					if ( ! empty( $reason ) ) {
						// translators: %s: error message from Kustom.
						$order_note = sprintf( __( 'Could not update Kustom order lines: %s.', 'klarna-checkout-for-woocommerce' ), $reason );
					} else {
						$order_note = __( 'Could not update Kustom order lines. An unknown error occurred.', 'klarna-checkout-for-woocommerce' );
					}

					$order->add_order_note( $this->format_error_note( $order_note, $response ) );
					$order->save();
					return new \WP_Error( 'unknown_error', 'Response object is of type WP_Error.', $response );
				}
			}
		}

		return true;
	}

	/**
	 * Captures a Kustom order.
	 *
	 * @param int  $order_id Order ID.
	 * @param bool $action If this was triggered by an action.
	 *
	 * @return bool|null|\WP_Error Returns bool true if capture was successful or a WP_Error object if not.
	 */
	public function capture_klarna_order( $order_id, $action = false ) {
		$options = $this->settings->get_settings( $order_id );
		$order   = wc_get_order( $order_id );

		// If the order was not paid using the plugin that instanced this class, bail.
		if ( 'kco' !== $order->get_payment_method() ) {
			return null;
		}

		if ( ! isset( $options['kom_auto_capture'] ) || 'yes' === $options['kom_auto_capture'] || $action ) {

			// The merchant manages orders outside of WooCommerce.
			if ( ! $action && ! Settings::is_enabled() ) {
				return new \WP_Error( 'order_management_disabled', 'Order management is disabled.' );
			}

			// The merchant has disconnected the order from the order manager.
			if ( $order->get_meta( '_kom_disconnect' ) ) {
				return new \WP_Error( 'order_sync_off', 'Order management is disabled' );
			}

				// Check if the order has been paid.
			if ( empty( $order->get_date_paid() ) ) {
				return new \WP_Error( 'not_paid', 'Order has not been paid.' );
			}

			// Do nothing if Kustom order was already captured.
			if ( $order->get_meta( '_wc_klarna_capture_id', true ) ) {
				$order->add_order_note( 'Kustom order has already been captured.' );
				$order->save();

				return new \WP_Error( 'already_captured', 'Order has already been captured.' );
			}
			// Do nothing if we don't have Kustom order ID.
			if ( ! $order->get_meta( '_wc_klarna_order_id', true ) && ! $order->get_transaction_id() ) {
				$order->update_status( 'on-hold', 'Kustom order ID is missing, Kustom order could not be captured at this time.' );
				return new \WP_Error( 'klarna_id_missing', 'Kustom order id is missing for order.' );
			}
			// Retrieve Kustom order.
			$klarna_order = $this->retrieve_klarna_order( $order_id );

			if ( is_wp_error( $klarna_order ) ) {
				// translators: %s: Error message from Kustom.
				$note = sprintf( __( 'Kustom order could not be captured due to an error: %s.', 'klarna-checkout-for-woocommerce' ), $klarna_order->get_error_message() );
				$this->put_on_hold( $order, $this->format_error_note( $note, $klarna_order ) );
				return new \WP_Error( 'object_error', 'Kustom order object is of type WP_Error.', $klarna_order );
			}
			// Check if order is pending review.
			if ( 'PENDING' === $klarna_order->fraud_status ) {
				$order->update_status( 'on-hold', 'Kustom order is pending review and could not be captured at this time.' );
				return new \WP_Error( 'pending_fraud_review', 'Order is pending fraud review and cannot be captured.' );
			}
			// Check if Kustom order has already been captured.
			if ( in_array( $klarna_order->status, array( 'CAPTURED' ), true ) ) {
				$order->add_order_note( 'Kustom order has already been captured on ' . $klarna_order->captures[0]->captured_at );
				$order->update_meta_data( '_wc_klarna_capture_id', $klarna_order->captures[0]->capture_id );
				$order->save();
				return new \WP_Error( 'already_captured', 'Order has already been captured.' );
			}
			// Check if Kustom order has already been canceled.
			if ( 'CANCELLED' === $klarna_order->status ) {
				$order->add_order_note( 'Kustom order failed to capture, the order has already been canceled' );
				$order->save();

				return new \WP_Error( 'klarna_order_cancelled', 'Order is cancelled. Capture failed.' );
			}
			// Only send capture request if Kustom order fraud status is accepted.
			if ( 'ACCEPTED' !== $klarna_order->fraud_status ) {
				$order->add_order_note( 'Kustom order could not be captured at this time.' );
				$order->save();

				return new \WP_Error( 'pending_fraud_review', 'Order is pending fraud review and cannot be captured.' );
			} else {
				$request  = new RequestPostCapture(
					$this,
					array(
						'request'      => 'capture',
						'order_id'     => $order_id,
						'klarna_order' => $klarna_order,
					)
				);
				$response = $request->request();
				$this->order_management_result( 'capture', $order, $response, $request, 'captured_amount' );

				if ( ! is_wp_error( $response ) ) {
					$order->add_order_note( 'Kustom order captured. Capture amount: ' . $order->get_formatted_order_total( '', false ) . '. Capture ID: ' . $response );
					$order->update_meta_data( '_wc_klarna_capture_id', $response );
					$order->save();
					return true;
				}

				$kustom_error_code = $response->get_error_data( 'klarna_error_body' )['error_code'] ?? '';

				/* The suggested approach by Kustom is to try again after some time. If that still fails, the merchant should inform the customer, and ask them to either "create a new subscription or add funds to their payment method if they wish to continue." */
				if ( 'PAYMENT_METHOD_FAILED' === $kustom_error_code ) {
					$note = __( 'Kustom could not charge the customer. Please try again later. If that still fails, the customer may have to create a new subscription or add funds to their payment method if they wish to continue.', 'klarna-checkout-for-woocommerce' );
					$this->put_on_hold( $order, $this->format_error_note( $note, $response ) );
					return new \WP_Error( 'capture_failed', 'Capture failed. Please try again later.' );
				}

				$error_message = $response->get_error_message() . '.';

				if ( 'CAPTURE_NOT_ALLOWED' === $kustom_error_code ) {
					$remaining_amount = wc_price( $klarna_order->remaining_authorized_amount / 100, array( 'currency' => $klarna_order->purchase_currency ) );
					// translators: %s: Formatted amount that is still authorized and can be captured.
					$error_message .= ' ' . sprintf( __( 'Remaining authorized amount: %s.', 'klarna-checkout-for-woocommerce' ), $remaining_amount );
				}

				// translators: %s: Error message from Kustom.
				$note = sprintf( __( 'Could not capture Kustom order. %s', 'klarna-checkout-for-woocommerce' ), $error_message );
				$this->put_on_hold( $order, $this->format_error_note( $note, $response ) );
				return new \WP_Error( 'capture_failed', 'Capture failed.', $error_message );
			}
		}
	}

	/**
	 * Refund a Kustom order.
	 *
	 * @param bool        $result Refund attempt result.
	 * @param int         $order_id WooCommerce order ID.
	 * @param null|string $amount Refund amount, full order amount if null.
	 * @param string      $reason Refund reason.
	 *
	 * @return bool|null|\WP_Error Returns bool true if refund was successful or a WP_Error object if not.
	 */
	public function refund_klarna_order( $result, $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );

		// If the order was not paid using Kustom Checkout, return the original result.
		if ( ! OrderUtility::is_kustom_order( $order ) ) {
			return $result;
		}

		// The merchant credits orders in the Kustom portal, so we must not do it here as well.
		if ( ! Settings::is_enabled() ) {
			return $result;
		}

		// The merchant has disconnected the order from the order manager.
		if ( $order->get_meta( '_kom_disconnect' ) ) {
			return new \WP_Error( 'order_sync_off', 'Order management is disabled' );
		}

		// Do nothing if Kustom order is not captured. An in-person payment is captured
		// by Kustom at the tap, so it has no capture of ours; its status is checked below.
		if ( ! $order->get_meta( '_wc_klarna_capture_id', true ) && ! OrderUtility::is_in_person_order( $order ) ) {
			$order->add_order_note( __( 'Kustom order has not been captured and cannot be refunded.', 'klarna-checkout-for-woocommerce' ) );
			$order->save();

			return new \WP_Error( 'not_captured', 'Order has not been captured and cannot be refunded.' );
		}

		// Retrieve Kustom order first.
		$klarna_order = $this->retrieve_klarna_order( $order_id );

		if ( is_wp_error( $klarna_order ) ) {
			// translators: %s Kustom error message.
			$message = \sprintf( __( 'Could not refund Kustom order. %s.', 'klarna-checkout-for-woocommerce' ), $klarna_order->get_error_message() );
			$order->add_order_note( $message );
			$order->save();

			// WooCommerce shows this message to the merchant, so it has to say what went wrong.
			return new \WP_Error( 'object_error', $message, $klarna_order );
		}

		// We've checked for the metadata `_wc_klarna_capture_id`, now we check for the Kustom status.
		if ( ! in_array( $klarna_order->status, array( 'CAPTURED', 'PART_CAPTURED' ), true ) ) {
			$order->add_order_note( __( 'Kustom order has not been captured and cannot be refunded.', 'klarna-checkout-for-woocommerce' ) );
			$order->save();

			return new \WP_Error( 'not_captured', 'Order has not been captured and cannot be refunded.' );
		}

		// Get the refund order ID.
		$refund_order_id = $order->get_refunds()[0]->get_id();
		$refund_order    = wc_get_order( $refund_order_id );

		// Check that the refund order is valid.
		if ( ! $refund_order ) {
			$order->add_order_note( __( 'Could not retrieve the refund order.', 'klarna-checkout-for-woocommerce' ) );
			$order->save();
			return new \WP_Error( 'invalid_refund_order', 'Refund order is not valid.' );
		}

		// An in-person refund is fiscally registered on a device with an open cash register.
		$refund_device = null;
		if ( OrderUtility::is_in_person_order( $order ) ) {
			$refundable    = RefundLines::validate( $order, $refund_order, $amount );
			$refund_device = is_wp_error( $refundable ) ? $refundable : RefundDevice::for_order( $order );

			if ( is_wp_error( $refund_device ) ) {
				// translators: %s Kustom error message.
				$order->add_order_note( \sprintf( __( 'Could not refund Kustom order. %s.', 'klarna-checkout-for-woocommerce' ), rtrim( $refund_device->get_error_message(), '.' ) ) );
				$order->save();

				return $refund_device;
			}
		}

		// A return fee matches no line of the sale, which the extended API refuses.
		$return_fee = $refund_device ? array() : $this->get_return_fee_from_post();
		$request    = new RequestPostRefund(
			$this,
			array(
				'order_id'      => $order_id,
				'refund_amount' => $amount,
				'refund_reason' => $reason,
				'return_fee'    => $return_fee,
				'refund_id'     => $refund_order_id,
				'device_id'     => $refund_device['kco_id'] ?? '',
			)
		);

		$response = $request->request();
		$this->order_management_result( 'refund', $order, $response, $request, 'refunded_amount' );
		if ( is_wp_error( $response ) ) {
			// translators: %s Kustom error message.
			$message = \sprintf( __( 'Could not refund Kustom order. %s.', 'klarna-checkout-for-woocommerce' ), rtrim( $response->get_error_message(), '.' ) );
			$order->add_order_note( $message );
			$order->save();

			return new \WP_Error( 'unknown_error', $message, $response );
		}

		/**
		 * Filters the return fees applied to the refund, used when writing the refund order note.
		 *
		 * @param array $applied_return_fees The applied return fee data, with 'amount' and 'tax_amount' keys. Default empty array.
		 */
		$applied_return_fees = apply_filters( 'klarna_applied_return_fees', array() );

		// translators: refund amount, refund id.
		$text = __( 'Processing a refund of %1$s with Kustom', 'klarna-checkout-for-woocommerce' );
		if ( ! empty( \floatval( $applied_return_fees['amount'] ?? 0 ) ) ) {
			$total_return_fee_amount     = $applied_return_fees['amount'] ?? 0;
			$total_return_fee_tax_amount = $applied_return_fees['tax_amount'] ?? 0;
			$total_return_fees           = $total_return_fee_amount + $total_return_fee_tax_amount;
			$original_amount             = wc_price( $amount + $total_return_fees, array( 'currency' => $order->get_currency() ) );

			$formatted_total_return_fees = wc_price( $total_return_fees, array( 'currency' => $order->get_currency() ) );

			// translators: 1: original amount, 2: return fee amount.
			$extra_text = \sprintf( __( ' (original amount of %1$s - return fee of %2$s)', 'klarna-checkout-for-woocommerce' ), $original_amount, $formatted_total_return_fees );
			$text      .= $extra_text;
		}

		$formatted_text = \sprintf( $text, wc_price( $amount, array( 'currency' => $order->get_currency() ) ) );
		$order->add_order_note( "$formatted_text." );

		if ( $refund_device ) {
			$device_name = empty( $refund_device['name'] ) ? $refund_device['kco_id'] : $refund_device['name'];
			// translators: %s: the name of the POS device.
			$order->add_order_note( \sprintf( __( 'The refund was registered on the Kustom POS device %s.', 'klarna-checkout-for-woocommerce' ), $device_name ) );
		}

		return true;
	}

	/**
	 * Retrieve a Kustom order.
	 *
	 * @param int $order_id WooCommerce order ID.
	 *
	 * @return object $klarna_order Kustom Order.
	 */
	public function retrieve_klarna_order( $order_id ) {
		$request      = new RequestGetOrder(
			$this,
			array(
				'order_id' => $order_id,
			)
		);
		$klarna_order = $request->request();

		return $klarna_order;
	}

	/**
	 * Puts the order on hold with a note, keeping the note when the order is already on hold.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $note  The order note.
	 * @return void
	 */
	private function put_on_hold( $order, $note ) {
		// WooCommerce drops the update_status() note when the status does not change, e.g. on a retried capture.
		if ( $order->has_status( 'on-hold' ) ) {
			$order->add_order_note( $note );
			$order->save();
			return;
		}

		$order->update_status( 'on-hold', $note );
	}

	/**
	 * Appends Kustom's error code and correlation ID from a failed request to an order note.
	 *
	 * @param string    $note  The order note.
	 * @param \WP_Error $error The error returned by a request.
	 * @return string
	 */
	private function format_error_note( $note, $error ) {
		return trim( $note . ' ' . $this->get_error_details( $error ) );
	}

	/**
	 * Signals the outcome of an order management request to Kustom.
	 *
	 * @param string          $action     One of capture, refund or cancel.
	 * @param \WC_Order       $order      The WooCommerce order.
	 * @param mixed           $response   The request response, a WP_Error on failure.
	 * @param Request\Request $request    The request that was sent.
	 * @param string|null     $amount_key The key of the amount in the sent body, null when the request has no amount.
	 * @return void
	 */
	private function order_management_result( $action, $order, $response, $request, $amount_key = null ) {
		$success    = ! is_wp_error( $response );
		$error_code = '';
		if ( ! $success ) {
			$body       = (array) $response->get_error_data( 'klarna_error_body' );
			$error_code = (string) ( $body['error_code'] ?? $response->get_error_code() );
		}

		// The amount actually sent, after filters and the full capture setting. Null when the request never went out.
		$sent_body = $request->get_sent_body();
		$amount    = null !== $amount_key && isset( $sent_body[ $amount_key ] ) ? absint( $sent_body[ $amount_key ] ) : null;

		/**
		 * Fires after a capture, refund or cancellation request has been sent to Kustom.
		 *
		 * Carries only ids, amounts and codes, never customer data. Fires after the request and does not affect the flow.
		 *
		 * @since 2.26.0
		 *
		 * @param string   $action       One of capture, refund or cancel.
		 * @param int      $order_id     The WooCommerce order ID.
		 * @param bool     $success      Whether Kustom accepted the request.
		 * @param string   $error_code   Kustom's error code, or else the HTTP status or WP_Error code, for example http_request_failed or missing_credentials. Empty on success.
		 * @param int|null $amount_minor The amount sent to Kustom in minor units, null for a cancellation or when the request was not sent.
		 * @param string   $currency     The order currency, ISO 4217.
		 */
		do_action( 'kco_order_management_result', $action, $order->get_id(), $success, $error_code, $amount, $order->get_currency() );
	}

	/**
	 * Formats Kustom's error code and correlation ID from a failed request for an order note.
	 *
	 * @param \WP_Error $error The error returned by a request.
	 * @return string Empty when Kustom returned neither, for example on a timeout.
	 */
	private function get_error_details( $error ) {
		$body    = (array) $error->get_error_data( 'klarna_error_body' );
		$details = array();

		if ( ! empty( $body['error_code'] ) ) {
			// translators: %s: Kustom error code.
			$details[] = sprintf( __( 'Error code: %s.', 'klarna-checkout-for-woocommerce' ), sanitize_text_field( $body['error_code'] ) );
		}

		if ( ! empty( $body['correlation_id'] ) ) {
			// translators: %s: Kustom correlation ID.
			$details[] = sprintf( __( 'Correlation ID: %s.', 'klarna-checkout-for-woocommerce' ), sanitize_text_field( $body['correlation_id'] ) );
		}

		return implode( ' ', $details );
	}

	/**
	 * Get the return fee from the posted data.
	 *
	 * @return array
	 */
	public static function get_return_fee_from_post() {
		$return_fee = array(
			'amount'      => 0,
			'tax_amount'  => 0,
			'tax_rate_id' => 0,
		);

		$line_item_totals_json     = filter_input( INPUT_POST, 'line_item_totals', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$line_item_tax_totals_json = filter_input( INPUT_POST, 'line_item_tax_totals', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		$line_item_totals     = json_decode( htmlspecialchars_decode( $line_item_totals_json ), true ) ?? array();
		$line_item_tax_totals = json_decode( htmlspecialchars_decode( $line_item_tax_totals_json ), true ) ?? array();

		foreach ( $line_item_totals as $key => $total ) {
			if ( 'klarna_return_fee' === $key ) {
				$return_fee['amount'] = str_replace( ',', '.', $total );
			}
		}

		foreach ( $line_item_tax_totals as $key => $tax_line ) {
			if ( 'klarna_return_fee' === $key ) {
				// Get the rate id from the tax by the first key in the line.
				$tax_rate_id               = array_keys( $tax_line )[0];
				$return_fee['tax_rate_id'] = $tax_rate_id;
				$return_fee['tax_amount']  = str_replace( ',', '.', $tax_line[ $tax_rate_id ] );
			}
		}

		return $return_fee;
	}

	/**
	 * System report.
	 *
	 * @return SystemReport
	 */
	public function report() {
		return $this->system_report;
	}
}
