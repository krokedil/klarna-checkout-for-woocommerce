<?php
/**
 * Subscription handler.
 *
 * @package Klarna_Checkout/Classes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Handles subscription payments with Kustom Checkout.
 *
 * @class    Klarna_Checkout_Subscription
 * @version  1.0
 * @package  Klarna_Checkout/Classes
 * @category Class
 * @author   Krokedil
 */
class KCO_Subscription {
	/**
	 * Class constructor.
	 */
	public function __construct() {
		add_filter( 'kco_wc_api_request_args', array( $this, 'create_extra_merchant_data' ) );
		add_filter( 'kco_wc_api_request_args', array( $this, 'set_recurring' ) );
		add_filter( 'kco_wc_api_hpp_request_args', array( $this, 'change_return_url_for_recurring_change_payment_method' ), 10, 3 );
		add_action( 'kco_wc_payment_complete', array( $this, 'set_recurring_token_for_order' ), 10, 2 );
		add_action( 'kco_wc_payment_complete', array( $this, 'save_subscription_meta' ) );
		add_action( 'woocommerce_scheduled_subscription_payment_kco', array( $this, 'trigger_scheduled_payment' ), 10, 2 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'show_recurring_token' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_kco_recurring_token_update' ), 45, 1 );

		add_action( 'wc_klarna_push_cb', array( $this, 'handle_push_cb_for_payment_method_change' ) );
		add_action( 'init', array( $this, 'display_thankyou_message_for_payment_method_change' ) );
		add_action( 'woocommerce_account_view-subscription_endpoint', array( $this, 'maybe_confirm_change_payment_method' ) );
		add_filter( 'allowed_redirect_hosts', array( $this, 'extend_allowed_domains_list' ) );

		// Since not all metadata is copied to the renewal subscription, we have to manually copy them over.
		add_filter( 'wcs_renewal_order_created', array( $this, 'copy_meta_fields_to_renewal_order' ), 10, 2 );

		// This is required for non-trial, free subscriptions products to be processed in KCO, since WC Subscriptions does not consider them as needing payment.
		add_filter( 'woocommerce_cart_needs_payment', array( $this, 'allow_processing_free_subscription' ) );
	}


	/**
	 * Allow processing free subscription products in KCO.
	 *
	 * @param bool $needs_payment Whether the cart needs payment or not.
	 * @return bool
	 */
	public function allow_processing_free_subscription( $needs_payment ) {
		// Avoid additional checks if we already know that payment is needed.
		if ( $needs_payment ) {
			return $needs_payment;
		}

		if ( ! self::cart_has_subscription() ) {
			return $needs_payment;
		}

		// Ensure we only change needs_payment for WC is determining whether it should be processed with or without gateway payment.
		$is_processing = did_action( 'woocommerce_checkout_order_processed' ) !== 0;
		if ( ! $is_processing ) {
			return $needs_payment;
		}

		// Only modify needs_payment when KCO is the chosen payment method.
		$chosen_payment_method = WC()->session
		? WC()->session->get( 'chosen_payment_method' )
		: null;

		if ( 'kco' !== $chosen_payment_method ) {
			return $needs_payment;
		}

		return true;
	}

	/**
	 * Check if a cart contains a subscription.
	 *
	 * @return bool
	 */
	public static function cart_has_subscription() {
		return ( class_exists( 'WC_Subscriptions_Cart' ) && WC_Subscriptions_Cart::cart_contains_subscription() ) ||
			( function_exists( 'wcs_cart_contains_renewal' ) && wcs_cart_contains_renewal() ) ||
			( function_exists( 'wcs_cart_contains_failed_renewal_order_payment' ) && wcs_cart_contains_failed_renewal_order_payment() ) ||
			( function_exists( 'wcs_cart_contains_resubscribe' ) && wcs_cart_contains_resubscribe() ) ||
			( function_exists( 'wcs_cart_contains_early_renewal' ) && wcs_cart_contains_early_renewal() ) ||
			( function_exists( 'wcs_cart_contains_switches' ) && wcs_cart_contains_switches() );
	}

	/**
	 * Checks if this is a KCO subscription payment method change.
	 *
	 * @return bool
	 */
	public function is_kco_subs_change_payment_method() {
		$key                   = filter_input( INPUT_GET, 'key', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$change_payment_method = filter_input( INPUT_GET, 'change_payment_method', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		if ( ! empty( $key ) && ( ! empty( $change_payment_method ) ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Creates the extra merchant data array needed for a subscription.
	 *
	 * @param array $request_args The Kustom request arguments.
	 * @return array
	 */
	public function create_extra_merchant_data( $request_args ) {
		if ( self::cart_has_subscription() ) {
			$subscription_product_id = false;
			if ( ! empty( WC()->cart->cart_contents ) ) {
				foreach ( WC()->cart->cart_contents as $cart_item ) {
					if ( WC_Subscriptions_Product::is_subscription( $cart_item['product_id'] ) ) {
						$subscription_product_id = $cart_item['product_id'];
						break;
					}
				}
			}

			if ( $subscription_product_id ) {
				$subscription_expiration_time = WC_Subscriptions_Product::get_expiration_date( $subscription_product_id );
				if ( 0 !== $subscription_expiration_time ) {
					$end_time = date( 'Y-m-d\TH:i', strtotime( $subscription_expiration_time ) ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions -- Date is not used for display.
				} else {
					$end_time = date( 'Y-m-d\TH:i', strtotime( '+50 year' ) ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions -- Date is not used for display.
				}

				$emd_subscription = array(
					'subscription_name'            => 'Subscription: ' . get_the_title( $subscription_product_id ),
					'start_time'                   => date( 'Y-m-d\TH:i' ), // phpcs:ignore WordPress.DateTime.RestrictedFunctions -- Date is not used for display.
					'end_time'                     => $end_time,
					'auto_renewal_of_subscription' => false,
				);

				if ( is_user_logged_in() ) {
					// User is logged in - add user_login as unique_account_identifier.
					$current_user = wp_get_current_user();

					$emd_account = array(
						'unique_account_identifier' => $current_user->user_login,
						'account_registration_date' => date( 'Y-m-d\TH:i', strtotime( $current_user->user_registered ) ), // phpcs:ignore WordPress.DateTime.RestrictedFunctions -- Date is not used for display.
						'account_last_modified'     => date( 'Y-m-d\TH:i' ), // phpcs:ignore WordPress.DateTime.RestrictedFunctions -- Date is not used for display.
					);
				} else {
					// User is not logged in - send empty params.
					$emd_account = array(
						'unique_account_identifier' => '',
					);
				}
				$emd                                        = array(
					'Subscription'          => array( $emd_subscription ),
					'customer_account_info' => array( $emd_account ),
				);
				$request_args['attachment']['content_type'] = 'application/vnd.klarna.internal.emd-v2+json';
				$request_args['attachment']['body']         = wp_json_encode( $emd );
			}
		}
		return $request_args;
	}

	/**
	 * Marks the order as a recurring order for Kustom.
	 *
	 * @param array $request_args The Kustom request arguments.
	 * @return array
	 */
	public function set_recurring( $request_args ) {

		// Check if we have a subscription product. If yes set recurring field.
		if ( self::cart_has_subscription() || $this->is_kco_subs_change_payment_method() ) {
			$request_args['recurring'] = true;
		}

		// If this is a change payment method request.
		if ( $this->is_kco_subs_change_payment_method() ) {
			$key      = filter_input( INPUT_GET, 'key', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
			$order_id = wc_get_order_id_by_order_key( $key );
			if ( $order_id ) {
				$wc_order = wc_get_order( $order_id );
				if ( is_object( $wc_order ) && function_exists( 'wcs_order_contains_subscription' ) && function_exists( 'wcs_is_subscription' ) ) {
					if ( wcs_order_contains_subscription( $wc_order, array( 'parent', 'renewal', 'resubscribe', 'switch' ) ) || wcs_is_subscription( $wc_order ) ) {

						// Modify order lines.
						$order_lines = array();
						foreach ( $wc_order->get_items() as $item ) {
							$order_lines[] = array(
								'name'             => $item->get_name(),
								'quantity'         => $item->get_quantity(),
								'total_amount'     => 0,
								'unit_price'       => 0,
								'total_tax_amount' => 0,
								'tax_rate'         => 0,
							);
						}
						$request_args['order_lines']      = $order_lines;
						$request_args['order_tax_amount'] = 0;
						$request_args['order_amount']     = 0;

						// Modify merchant url's.
						global $wp;
						$query_string     = filter_input( INPUT_SERVER, 'QUERY_STRING', FILTER_SANITIZE_URL );
						$current_url      = add_query_arg( $query_string, '', home_url( $wp->request ) );
						$confirmation_url = add_query_arg(
							array(
								'kco-action'   => 'subs-payment-changed',
								'kco-order-id' => '{checkout.order.id}',
							),
							$wc_order->get_view_order_url()
						);
						$push_url         = add_query_arg(
							array(
								'kco-action' => 'subs-payment-changed',
								'key'        => sanitize_key( $order_id ),
							),
							$request_args['merchant_urls']['push']
						);

						unset( $request_args['merchant_urls']['validation'] );
						unset( $request_args['merchant_urls']['shipping_option_update'] );
						unset( $request_args['options']['require_client_validation'] );
						unset( $request_args['options']['require_client_validation_callback_response'] );
						$request_args['merchant_urls']['checkout']     = $current_url;
						$request_args['merchant_urls']['confirmation'] = $confirmation_url;
						$request_args['merchant_urls']['push']         = $push_url;
					}
				}
			}
		}

		return $request_args;
	}

	/**
	 * Changes the success URL for HPP payments if this is a subscription payment method change.
	 *
	 * @param array $request_args The Kustom HPP request arguments.
	 * @param int   $order_id The WooCommerce order ID.
	 * @param array $session_id The Kustom Checkout order ID.
	 * @return array
	 */
	public function change_return_url_for_recurring_change_payment_method( $request_args, $order_id, $session_id ) {

		// If this is a change payment method request.
		if ( $this->is_kco_subs_change_payment_method() ) {

			$order = wc_get_order( $order_id );
			if ( is_object( $order ) ) {
				$success_url = add_query_arg(
					array(
						'kco-action'   => 'subs-payment-changed',
						'hppid'        => '{{session_id}}',
						'kco-order-id' => $session_id,
					),
					$order->get_view_order_url()
				);

				$request_args['merchant_urls']['success'] = $success_url;
			}
		}

		return $request_args;
	}

	/**
	 * Sets the recurring token for the subscription order
	 *
	 * @param int   $order_id The WooCommerce order id.
	 * @param array $kco_order The Kustom order.
	 * @return void
	 */
	public function set_recurring_token_for_order( $order_id = null, $kco_order = null ) {
		if ( ! class_exists( 'WC_Subscription' ) || ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return;
		}

		$order           = wc_get_order( $order_id );
		$recurring_order = $order->get_meta( '_kco_recurring_order', true );

		if ( 'yes' === $recurring_order || wcs_order_contains_subscription( $order, array( 'parent', 'renewal', 'resubscribe', 'switch' ) ) || wcs_is_subscription( $order ) ) {
			$subscriptions = wcs_get_subscriptions_for_order( $order_id, array( 'order_type' => 'any' ) );

			// Use the passed-in Kustom order if it has the recurring token, otherwise fetch it.
			if ( ! isset( $kco_order['recurring_token'] ) ) {
				$klarna_order_id = $order->get_transaction_id();
				$kco_order       = KCO_WC()->api->get_klarna_order( $klarna_order_id );
			}

			if ( isset( $kco_order['recurring_token'] ) ) {
				$recurring_token = $kco_order['recurring_token'];
				// translators: %s Kustom recurring token.
				$note = sprintf( __( 'Recurring token for subscription: %s', 'klarna-checkout-for-woocommerce' ), sanitize_key( $recurring_token ) );
				$order->add_order_note( $note );

				foreach ( $subscriptions as $subscription ) {
					$subscription->update_meta_data( '_kco_recurring_token', $recurring_token );
					$subscription->add_order_note( $note );

					// Do not overwrite any existing phone number in case the customer has changed payment method (and thus shipping details).
					if ( empty( $subscription->get_shipping_phone() ) ) {
						$shipping_phone = $kco_order['shipping_address']['phone'] ?? $kco_order['billing_address']['phone'] ?? '';
						if ( ! empty( $shipping_phone ) ) {
							// NOTE: Since we declare support for WC v4+, and WC_Order::set_shipping_phone was only added in 5.6.0, we need to use update_meta_data instead. There is no default shipping email field in WC.
							if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '5.6.0', '>=' ) ) {
								$subscription->set_shipping_phone( sanitize_text_field( $shipping_phone ) );
							} else {
								$subscription->update_meta_data( '_shipping_phone', sanitize_text_field( $shipping_phone ) );
							}
						}
					}

					if ( empty( $subscription->get_meta( '_shipping_email' ) ) ) {
						$shipping_email = $kco_order['shipping_address']['email'] ?? $kco_order['billing_address']['email'] ?? '';
						if ( ! empty( $shipping_email ) ) {
							$subscription->update_meta_data( '_shipping_email', sanitize_text_field( $shipping_email ) );
						}
					}

					$subscription->save();
				}

				// Also update the renewal order with the new recurring token.
				$order->update_meta_data( '_kco_recurring_token', sanitize_key( $recurring_token ) );

			} else {
				$order->add_order_note( __( 'Recurring token was missing from the Kustom order during the checkout process. Please contact Kustom for help.', 'klarna-checkout-for-woocommerce' ) );
				$order->set_status( 'on-hold' );
				foreach ( $subscriptions as $subscription ) {
					$subscription->set_status( 'on-hold' );
				}
			}

			$order->save();
		}
	}

	/**
	 * Propagate subscription-specific meta from the parent order to its subscriptions.
	 *
	 * These values (Kustom environment, KSS shipping data) are written to the parent order during
	 * checkout, after the subscription has already been created. Saving them to the subscription
	 * here ensures the Data Copier can copy them to renewal orders automatically.
	 *
	 * @param int $order_id The WooCommerce order id.
	 * @return void
	 */
	public function save_subscription_meta( $order_id = null ) {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$subscriptions = wcs_get_subscriptions_for_order( $order_id, array( 'order_type' => 'any' ) );
		if ( empty( $subscriptions ) ) {
			return;
		}

		$env = $order->get_meta( '_wc_klarna_environment' );
		if ( empty( $env ) ) {
			$settings = get_option( 'woocommerce_kco_settings' );
			$env      = wc_string_to_bool( $settings['testmode'] ?? 'yes' ) ? 'test' : 'live';
		}

		$kss_data      = $order->get_meta( '_kco_kss_data' );
		$kss_reference = $order->get_meta( '_kco_kss_reference' );

		foreach ( $subscriptions as $subscription ) {
			$subscription->update_meta_data( '_wc_klarna_environment', $env );

			if ( ! empty( $kss_data ) ) {
				$subscription->update_meta_data( '_kco_kss_data', $kss_data );
			}

			if ( ! empty( $kss_reference ) ) {
				$subscription->update_meta_data( '_kco_kss_reference', $kss_reference );
			}

			$subscription->save_meta_data();
		}
	}

	/**
	 * Sets the recurring token for a subscription
	 *
	 * @param int   $subscription_id The WooCommerce Subscription ID.
	 * @param array $klarna_order The Kustom order.
	 * @return void
	 */
	public function set_recurring_token_for_subscription( $subscription_id = null, $klarna_order = null ) {
		if ( isset( $klarna_order['recurring_token'] ) ) {
			$recurring_token    = sanitize_key( $klarna_order['recurring_token'] );
			$subscription_order = wc_get_order( $subscription_id );
			$subscription_order->update_meta_data( '_kco_recurring_token', $recurring_token );
			$subscription_order->save();
		}
	}

	/**
	 * Creates an order in Kustom from the recurring token saved.
	 *
	 * @param string   $renewal_total The total price for the order.
	 * @param WC_Order $renewal_order The WooCommerce order for the renewal.
	 */
	public function trigger_scheduled_payment( $renewal_total, $renewal_order ) {
		$order_id = $renewal_order->get_id();

		$subscriptions = wcs_get_subscriptions_for_renewal_order( $order_id );

		// The subscription that is associated with the renewal order.
		$subscription = reset( $subscriptions );

		$recurring_token = $renewal_order->get_meta( '_kco_recurring_token', true );
		if ( empty( $recurring_token ) ) {
			// Try the subscription (source of truth).
			$recurring_token = $subscription->get_meta( '_kco_recurring_token', true );

			if ( empty( $recurring_token ) ) {
				// Try the old Klarna plugin meta key on renewal order, then subscription.
				$recurring_token = $renewal_order->get_meta( '_klarna_recurring_token', true );

				if ( empty( $recurring_token ) ) {
					$recurring_token = $subscription->get_meta( '_klarna_recurring_token', true );
				}

				if ( empty( $recurring_token ) ) {
					// Last resort: try the parent order for legacy/migrated subscriptions.
					$parent = $subscription->get_parent();
					if ( $parent ) {
						$recurring_token = $parent->get_meta( '_kco_recurring_token', true );

						if ( empty( $recurring_token ) ) {
							$recurring_token = $parent->get_meta( '_klarna_recurring_token', true );
						}
					}
				}

				// Persist the token back to the subscription and renewal so future renewals don't need the fallback.
				if ( ! empty( $recurring_token ) ) {
					$renewal_order->update_meta_data( '_kco_recurring_token', $recurring_token );
					foreach ( $subscriptions as $related_subscription ) {
						$related_subscription->update_meta_data( '_kco_recurring_token', $recurring_token );
						$related_subscription->save_meta_data();
					}
				}
			} else {
				$renewal_order->update_meta_data( '_kco_recurring_token', $recurring_token );
			}

			$renewal_order->save_meta_data();
		}

		// A renewal created before these identifiers were excluded can still carry the parent's; they are never valid for this attempt.
		$this->delete_inherited_klarna_ids( $renewal_order, $subscription );

		$create_order_response = KCO_WC()->api->create_recurring_order( $order_id, $recurring_token );
		if ( ! is_wp_error( $create_order_response ) ) {
			$klarna_order_id = $create_order_response['order_id'];

			// Translators: Kustom order id.
			$renewal_order->add_order_note( sprintf( __( 'Subscription payment made with Kustom. Kustom order id: %s', 'klarna-checkout-for-woocommerce' ), $klarna_order_id ) );

			// The renewal has its own Kustom order, not the one inherited from the parent.
			$renewal_order->update_meta_data( '_wc_klarna_order_id', $klarna_order_id );
			$renewal_order->save_meta_data();

			// Complete the order that was charged. WC Subscriptions propagates this to the subscription.
			$renewal_order->payment_complete( $klarna_order_id );
		} else {
			$error_message = $create_order_response->get_error_message();
			// Translators: Error message.
			$note     = sprintf( __( 'Subscription payment failed with Kustom. Message: %1$s', 'klarna-checkout-for-woocommerce' ), $error_message );
			$mismatch = ( new KCO_Request_Order() )->get_order_total_mismatch( $order_id );
			if ( $mismatch ) {
				$price_args = array( 'currency' => $renewal_order->get_currency() );
				$note      .= ' ' . sprintf(
					// translators: %1$s: Order total, %2$s: Sum of the order lines.
					__( 'The order total (%1$s) does not match the sum of the order lines (%2$s). Recalculate the order totals and try again.', 'klarna-checkout-for-woocommerce' ),
					wc_price( $mismatch['order_amount'] / 100, $price_args ),
					wc_price( $mismatch['lines_amount'] / 100, $price_args )
				);
			}
			$renewal_order->add_order_note( $note );
			$renewal_order->update_status( 'failed' );
		}
	}

	/**
	 * Removes Kustom identifiers a renewal order inherited from its subscription or parent order.
	 *
	 * @param WC_Order        $renewal_order The renewal order being charged.
	 * @param WC_Subscription $subscription  The subscription the renewal belongs to.
	 * @return void
	 */
	private function delete_inherited_klarna_ids( $renewal_order, $subscription ) {
		$parent  = $subscription->get_parent();
		$deleted = false;

		foreach ( array( '_wc_klarna_order_id', '_wc_klarna_capture_id' ) as $meta_key ) {
			$value = $renewal_order->get_meta( $meta_key, true );
			if ( empty( $value ) ) {
				continue;
			}

			// Only a value matching the subscription or parent is inherited; one the renewal earned itself stays.
			$inherited = $value === $subscription->get_meta( $meta_key, true )
				|| ( ! empty( $parent ) && $value === $parent->get_meta( $meta_key, true ) );

			if ( $inherited ) {
				$renewal_order->delete_meta_data( $meta_key );
				$deleted = true;
			}
		}

		if ( $deleted ) {
			$renewal_order->save_meta_data();
		}
	}

	/**
	 * Copy meta fields to renewal order.
	 *
	 * For new subscriptions, the Data Copier handles this automatically since meta is saved
	 * directly to the subscription. This method serves as a fallback for old or migrated
	 * subscriptions that may not have the meta on the subscription yet.
	 *
	 * @param  WC_Order        $renewal_order Woo renewal order.
	 * @param  WC_Subscription $subscription Woo subscription.
	 * @return WC_Order
	 */
	public function copy_meta_fields_to_renewal_order( $renewal_order, $subscription ) {
		if ( 'kco' !== $subscription->get_payment_method() ) {
			return $renewal_order;
		}

		// The Data Copier inherits these from the subscription; they belong to the parent order, not this renewal.
		$renewal_order->delete_meta_data( '_wc_klarna_order_id' );
		$renewal_order->delete_meta_data( '_wc_klarna_capture_id' );

		// YITH Gift Cards meta is also inherited, but the gift card only paid the parent order.
		foreach ( array( '_ywgc_applied_gift_cards', '_ywgc_applied_gift_cards_totals', '_ywgc_applied_gift_cards_order_total', 'ywgc_gift_card_updated_as_fee' ) as $meta_key ) {
			$renewal_order->delete_meta_data( $meta_key );
		}

		$parent = $subscription->get_parent();

		// Environment: only set if the Data Copier didn't already copy it from the subscription.
		if ( empty( $renewal_order->get_meta( '_wc_klarna_environment' ) ) ) {
			$env = $subscription->get_meta( '_wc_klarna_environment' );

			// Fall back to the parent order for legacy subscriptions.
			if ( empty( $env ) && $parent ) {
				$env = $parent->get_meta( '_wc_klarna_environment' );
			}

			if ( empty( $env ) ) {
				$settings = get_option( 'woocommerce_kco_settings' );
				$env      = wc_string_to_bool( $settings['testmode'] ?? 'yes' ) ? 'test' : 'live';
			}

			// Persist to the subscription so future renewals don't need the fallback.
			$subscription->update_meta_data( '_wc_klarna_environment', $env );
			$subscription->save_meta_data();

			$renewal_order->update_meta_data( '_wc_klarna_environment', $env );
		}

		// KSS data: only set if the Data Copier didn't already copy it.
		if ( empty( $renewal_order->get_meta( '_kco_kss_data' ) ) ) {
			$kss_data = $subscription->get_meta( '_kco_kss_data' );

			if ( empty( $kss_data ) && $parent ) {
				$kss_data = $parent->get_meta( '_kco_kss_data' );
			}

			if ( ! empty( $kss_data ) ) {
				$subscription->update_meta_data( '_kco_kss_data', $kss_data );
				$subscription->save_meta_data();

				$renewal_order->update_meta_data( '_kco_kss_data', $kss_data );
			}
		}

		if ( empty( $renewal_order->get_meta( '_kco_kss_reference' ) ) ) {
			$kss_reference = $subscription->get_meta( '_kco_kss_reference' );

			if ( empty( $kss_reference ) && $parent ) {
				$kss_reference = $parent->get_meta( '_kco_kss_reference' );
			}

			if ( ! empty( $kss_reference ) ) {
				$subscription->update_meta_data( '_kco_kss_reference', $kss_reference );
				$subscription->save_meta_data();

				$renewal_order->update_meta_data( '_kco_kss_reference', $kss_reference );
			}
		}

		$renewal_order->save_meta_data();
		return $renewal_order;
	}

	/**
	 * Shows the recurring token for the order.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return void
	 */
	public function show_recurring_token( $order ) {
		if ( 'shop_subscription' === $order->get_type() ) {
			$recurring_token = $order->get_meta( '_kco_recurring_token', true );
			if ( empty( $recurring_token ) ) {
				$parent          = $order->get_parent() ?? false;
				$recurring_token = ! empty( $parent ) ? $parent->get_meta( '_kco_recurring_token', true ) : '';
			}

			?>
			<div class="order_data_column" style="clear:both; float:none; width:100%;">
				<div class="address">
					<p>
						<strong><?php echo esc_html( 'Kustom recurring token' ); ?>:</strong><?php echo esc_html( $recurring_token ); ?>
					</p>
				</div>
				<div class="edit_address">
					<?php
						woocommerce_wp_text_input(
							array(
								'id'            => '_kco_recurring_token',
								'label'         => __( 'Kustom recurring token', 'klarna-checkout-for-woocommerce' ),
								'wrapper_class' => '_billing_company_field',
								'value'         => $recurring_token,
							)
						);
					?>
				</div>
			</div>
			<?php
		}
	}

	/**
	 * Saves the recurring token.
	 *
	 * @param int $post_id WordPress post id.
	 * @return void
	 */
	public function save_kco_recurring_token_update( $post_id ) {
		$klarna_recurring_token = filter_input( INPUT_POST, '_kco_recurring_token', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$order                  = wc_get_order( $post_id );
		if ( 'shop_subscription' === $order->get_type() && $order->get_meta( '_kco_recurring_token', true ) ) {
			$order->update_meta_data( '_kco_recurring_token', $klarna_recurring_token );
			$order->save();
		}
	}

	/**
	 * Handle push callback from Kustom if this is a KCO subscription payment method change.
	 *
	 * @param string $klarna_order_id The order id for the Kustom order.
	 * @return void
	 */
	public function handle_push_cb_for_payment_method_change( $klarna_order_id ) {
		$subscription_id = filter_input( INPUT_GET, 'key', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$kco_action      = filter_input( INPUT_GET, 'kco-action', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! empty( $subscription_id ) && ( ! empty( $kco_action ) && 'subs-payment-changed' === $kco_action ) ) {
			$this->process_payment_method_change_push( $klarna_order_id, $subscription_id );
			exit;
		}
	}

	/**
	 * Saves the new recurring token from a payment method change push, and acknowledges the Kustom order.
	 *
	 * @param string     $klarna_order_id The Kustom order ID.
	 * @param int|string $subscription_id The WooCommerce Subscription ID.
	 * @return bool Whether the subscription was updated.
	 */
	public function process_payment_method_change_push( $klarna_order_id, $subscription_id ) {
		$subscription = wcs_get_subscription( $subscription_id );
		if ( empty( $subscription ) ) {
			return false;
		}

		$klarna_order = KCO_WC()->api->get_klarna_order( $klarna_order_id );
		if ( is_wp_error( $klarna_order ) ) {
			KCO_WC()->logger->log( "Could not retrieve Kustom order {$klarna_order_id} for a payment method change on subscription {$subscription->get_id()}." );
			return false;
		}

		if ( ! $this->is_payment_change_order_for( $klarna_order, $subscription->get_id() ) ) {
			KCO_WC()->logger->log( "Rejected payment method change push: Kustom order {$klarna_order_id} was not opened for subscription {$subscription->get_id()}." );
			return false;
		}

		if ( ! empty( $klarna_order['recurring_token'] ) ) {
			$recurring_token = sanitize_key( $klarna_order['recurring_token'] );
			$subscription->update_meta_data( '_kco_recurring_token', $recurring_token );
			$subscription->save();

			// translators: %s Kustom recurring token.
			$note = sprintf( __( 'Payment method changed via Kustom Checkout. New recurring token for subscription: %s', 'klarna-checkout-for-woocommerce' ), $recurring_token );
			$subscription->add_order_note( $note );
		}

		KCO_WC()->api->acknowledge_klarna_order( $klarna_order_id );
		KCO_WC()->api->set_merchant_reference( $klarna_order_id, $subscription->get_id() );

		return true;
	}

	/**
	 * Whether a Kustom order was opened to change the payment method of this subscription.
	 *
	 * The push URL is set by set_recurring() only for a caller holding the subscription's order key, and Kustom echoes it back.
	 *
	 * @param array      $klarna_order The Kustom order.
	 * @param int|string $subscription_id The WooCommerce Subscription ID.
	 * @return bool
	 */
	private function is_payment_change_order_for( $klarna_order, $subscription_id ) {
		$push_url = $klarna_order['merchant_urls']['push'] ?? '';
		if ( ! is_string( $push_url ) || empty( $push_url ) ) {
			return false;
		}

		$query = array();
		wp_parse_str( (string) wp_parse_url( $push_url, PHP_URL_QUERY ), $query );

		return 'subs-payment-changed' === ( $query['kco-action'] ?? '' )
			&& absint( $subscription_id ) > 0
			&& (string) absint( $subscription_id ) === (string) ( $query['key'] ?? '' );
	}

	/**
	 * Display thankyou notice when customer is redirected back to the
	 * subscription page in front-end after changing payment method.
	 *
	 * @return void
	 */
	public function display_thankyou_message_for_payment_method_change() {
		// A push to a wp-json URL arrives with no session to put a notice in.
		if ( ! WC()->session ) {
			return;
		}

		$kco_action = filter_input( INPUT_GET, 'kco-action', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! empty( $kco_action ) && 'subs-payment-changed' === $kco_action ) {
			wc_add_notice( __( 'Thank you, your subscription payment method is now updated.', 'klarna-checkout-for-woocommerce' ), 'success' );
			kco_unset_sessions();
		}
	}

	/**
	 * Maybe confirm the change payment method of a Kustom subscription.
	 *
	 * @param int $subscription_id The WooCommerce Subscription ID.
	 * @return void
	 */
	public function maybe_confirm_change_payment_method( $subscription_id ) {
		$klarna_order_id = filter_input( INPUT_GET, 'kco-order-id', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! empty( $klarna_order_id ) ) {
			$this->confirm_change_payment_method( $subscription_id, $klarna_order_id );
		}
	}

	/**
	 * Saves the new recurring token and address when the customer returns from a payment method change.
	 *
	 * WooCommerce fires the view-subscription endpoint for any logged-in user and ID, so ownership is checked here.
	 *
	 * @param int|string $subscription_id The WooCommerce Subscription ID.
	 * @param string     $klarna_order_id The Kustom order ID.
	 * @return bool Whether the subscription was updated.
	 */
	public function confirm_change_payment_method( $subscription_id, $klarna_order_id ) {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce grants view_order to the order's owner.
		if ( ! current_user_can( 'view_order', absint( $subscription_id ) ) || empty( wcs_get_subscription( $subscription_id ) ) ) {
			return false;
		}

		$klarna_order = KCO_WC()->api->get_klarna_order( $klarna_order_id );
		if ( is_wp_error( $klarna_order ) || ! $this->is_payment_change_order_for( $klarna_order, $subscription_id ) ) {
			return false;
		}

		$this->set_recurring_token_for_subscription( $subscription_id, $klarna_order );
		$this->update_subscription_address( $subscription_id, $klarna_order );

		return true;
	}

	/**
	 * Update the address for a subscription after changing payment method.
	 *
	 * @param int   $subscription_id The ID of the WooCommerce Subscription.
	 * @param array $klarna_order The Kustom order.
	 * @return void
	 */
	public function update_subscription_address( $subscription_id, $klarna_order ) {
		$subscription = wcs_get_subscription( $subscription_id );

		$subscription->set_billing_first_name( $klarna_order['billing_address']['given_name'] );
		$subscription->set_billing_last_name( $klarna_order['billing_address']['family_name'] );
		$subscription->set_billing_address_1( $klarna_order['billing_address']['street_address'] );
		if ( isset( $klarna_order['billing_address']['street_address2'] ) ) {
			$subscription->set_billing_address_2( $klarna_order['billing_address']['street_address2'] );
		}
		$subscription->set_billing_country( strtoupper( $klarna_order['billing_address']['country'] ) );
		$subscription->set_billing_postcode( $klarna_order['billing_address']['postal_code'] );
		$subscription->set_billing_city( $klarna_order['billing_address']['city'] );
		$subscription->set_billing_email( $klarna_order['billing_address']['email'] );
		$subscription->set_billing_phone( $klarna_order['billing_address']['phone'] );

		$subscription->set_shipping_first_name( $klarna_order['shipping_address']['given_name'] );
		$subscription->set_shipping_last_name( $klarna_order['shipping_address']['family_name'] );
		$subscription->set_shipping_address_1( $klarna_order['shipping_address']['street_address'] );
		if ( isset( $klarna_order['shipping_address']['street_address2'] ) ) {
			$subscription->set_shipping_address_2( $klarna_order['shipping_address']['street_address2'] );
		}
		$subscription->set_shipping_country( strtoupper( $klarna_order['shipping_address']['country'] ) );
		$subscription->set_shipping_postcode( $klarna_order['shipping_address']['postal_code'] );
		$subscription->set_shipping_city( $klarna_order['shipping_address']['city'] );

		// NOTE: Since we declare support for WC v4+, and WC_Order::set_shipping_phone was only added in 5.6.0, we need to use update_meta_data instead. There is no default shipping email field in WC.
		$shipping_phone = $klarna_order['shipping_address']['phone'] ?? $klarna_order['billing_address']['phone'] ?? '';
		if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '5.6.0', '>=' ) ) {
			$subscription->set_shipping_phone( sanitize_text_field( $shipping_phone ) );
		} else {
			$subscription->update_meta_data( '_shipping_phone', sanitize_text_field( $shipping_phone ) );
		}

		$shipping_email = $klarna_order['shipping_address']['email'] ?? $klarna_order['billing_address']['email'] ?? '';
		$subscription->update_meta_data( '_shipping_email', sanitize_text_field( $shipping_email ) );

		$subscription->save();
	}

	/**
	 * Add Kustom hosted payment page as allowed external url for wp_safe_redirect.
	 * We do this because WooCommerce Subscriptions use wp_safe_redirect when processing a payment method change request (from v5.1.0).
	 *
	 * @param array $hosts Domains that are allowed when wp_safe_redirect is used.
	 * @return array
	 */
	public function extend_allowed_domains_list( $hosts ) {
		$hosts[] = 'pay.playground.klarna.com';
		$hosts[] = 'pay.klarna.com';
		$hosts[] = 'pay.playground.kustom.co';
		$hosts[] = 'pay.kustom.co';
		return $hosts;
	}
}
new KCO_Subscription();
