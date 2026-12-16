<?php
namespace Krokedil\KustomCheckout\Blocks;

use Krokedil\KustomCheckout\Express\Express;
use Krokedil\KustomCheckout\Express\ExpressSession;
use Krokedil\KustomCheckout\Utility\BlocksUtility;
use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Class OrderValidation.
 *
 * Handles the order validation and submission for Kustom Checkout orders placed with the block checkout.
 * Ensures the order is valid, and able to be submitted to WooCommerce.
 */
class OrderValidation {
	/**
	 * Validate the Kustom order.
	 *
	 * @param string $klarna_order_id The Kustom order ID.
	 *
	 * @return void
	 * @throws Exception If the request is invalid or the order could not be verified.
	 */
	public static function validate_kco_order( $klarna_order_id ) {
		if ( empty( $klarna_order_id ) ) {
			throw new Exception( 'Missing the Kustom order ID.', 400 );
		}

		$klarna_order         = self::get_klarna_order( $klarna_order_id );
		$klarna_merchant_data = json_decode( $klarna_order['merchant_data'] ?? '', true ) ?? array();
		// The merchant data (which carries the cart token used to place the order) is always required.
		if ( empty( $klarna_merchant_data ) ) {
			throw new Exception( 'The Kustom order has no merchant data.', 400 );
		}

		// On WooCommerce 10.9.x there is no early draft order, so the reference may be empty and the order is created from
		// the cart token below. When a reference exists, we validate and reuse that existing order instead.
		$merchant_reference = $klarna_order['merchant_reference2'] ?? '';
		$order              = ! empty( $merchant_reference ) ? self::get_wc_order( $merchant_reference ) : null;

		$express_context = self::get_express_context( $klarna_merchant_data );
		$pay_order       = $order && ! self::is_draft( $order ) && ( $express_context || ! self::contains_subscription( $order ) ) ? $order : null;

		if ( $order ) {
			self::validate_wc_order( $order );
		}

		if ( $pay_order ) {
			// Set the Kustom order id in the order meta data, keeping one it replaces, e.g. from the pay for order page.
			kco_set_kustom_order_id( $pay_order, $klarna_order_id );

			// Set the customers billing email from the Kustom order.
			$pay_order->set_billing_email( $klarna_order['billing_address']['email'] ?? '' );

			$pay_order->save();
		}

		if ( $express_context ) {
			self::validate_express_order( $klarna_order, $order, $express_context );
			return;
		}

		$updated_order = self::submit_wc_order( $klarna_order, $pay_order );

		// Kustom confirms to the referenced order, so the create route must not have placed another one.
		if ( $order && $updated_order->get_id() !== $order->get_id() ) {
			\KCO_Logger::log( "[Blocks] - Kustom order $klarna_order_id references order {$order->get_id()}, but the Store API placed order {$updated_order->get_id()}." );
			throw new Exception( 'The Store API placed another order than the referenced one.', 401 );
		}

		// Compare the order hashes to the once stored in the merchant data to ensure the order is valid.
		self::validate_hash( 'Cart', $klarna_merchant_data['wc_cart_hash'] ?? '', $updated_order->get_cart_hash() );
		self::validate_hash( 'Shipping', $klarna_merchant_data['wc_shipping_hash'] ?? '', $updated_order->get_meta( '_shipping_hash' ) );
		self::validate_hash( 'Fees', $klarna_merchant_data['wc_fees_hash'] ?? '', $updated_order->get_meta( '_fees_hash' ) );
		self::validate_hash( 'Coupons', $klarna_merchant_data['wc_coupons_hash'] ?? '', $updated_order->get_meta( '_coupons_hash' ) );
		self::validate_hash( 'Taxes', $klarna_merchant_data['wc_taxes_hash'] ?? '', $updated_order->get_meta( '_taxes_hash' ) );

		// The create route may have placed another order than earlier attempts in this Kustom session left behind.
		if ( ! $pay_order ) {
			self::release_superseded_orders( $updated_order, $klarna_order_id );
		}
	}

	/**
	 * Detach the Kustom order from unpaid orders that earlier attempts in the same Kustom session left behind.
	 *
	 * @param \WC_Order $placed_order    The order the Store API placed.
	 * @param string    $klarna_order_id The Kustom order ID.
	 *
	 * @return void
	 */
	private static function release_superseded_orders( $placed_order, $klarna_order_id ) {
		$orders = wc_get_orders(
			array(
				'meta_key'   => '_wc_klarna_order_id', // phpcs:ignore WordPress.DB.SlowDBQuery -- We need to query by meta key.
				'meta_value' => sanitize_key( $klarna_order_id ), // phpcs:ignore WordPress.DB.SlowDBQuery -- We need to query by meta value.
				'type'       => 'shop_order',
				'status'     => array( 'pending', 'failed', 'checkout-draft' ),
				'limit'      => -1,
			)
		);

		foreach ( $orders as $order ) {
			if ( $order->get_id() === $placed_order->get_id() || ! empty( $order->get_date_paid() ) ) {
				continue;
			}

			\KCO_Logger::log( "[Blocks] - Kustom order $klarna_order_id was placed as order {$placed_order->get_id()}, detaching it from unpaid order {$order->get_id()}." );

			$order->delete_meta_data( '_wc_klarna_order_id' );
			$order->add_order_note(
				sprintf(
					// translators: %s: The number of the order that was placed instead.
					__( 'The Kustom order was placed as order %s instead, because the cart changed.', 'klarna-checkout-for-woocommerce' ),
					$placed_order->get_order_number()
				)
			);
			$order->save();
		}
	}

	/**
	 * The express context stored in the merchant data, or an empty string for an iframe order.
	 *
	 * @param array $klarna_merchant_data The decoded merchant data.
	 *
	 * @return string
	 */
	private static function get_express_context( $klarna_merchant_data ) {
		$context = $klarna_merchant_data['kco_express'] ?? '';

		return in_array( $context, array( Express::CONTEXT_CART, Express::CONTEXT_PRODUCT ), true ) ? $context : '';
	}

	/**
	 * Submit and validate an order placed with an express button.
	 *
	 * The sheet's shipping choice never reached WooCommerce, so it is written to the cart token's session first. That
	 * changes the cart, shipping and tax hashes taken at creation, so the order total is compared with Kustom's instead.
	 *
	 * @param array          $klarna_order The Kustom order.
	 * @param \WC_Order|null $order        The existing WooCommerce order, if any.
	 * @param string         $context      The express context.
	 *
	 * @return void
	 * @throws Exception If the order could not be submitted or does not match the Kustom order.
	 */
	private static function validate_express_order( $klarna_order, $order, $context ) {
		$klarna_merchant_data = json_decode( $klarna_order['merchant_data'], true ) ?? array();
		$wc_cart_token        = BlocksUtility::refresh_cart_token( $klarna_merchant_data['wc_cart_token'] ?? '' );
		$klarna_order_id      = $klarna_order['order_id'];

		$previous = ExpressSession::prime_for_validation( $wc_cart_token, $klarna_order );

		try {
			$updated_order = self::submit_wc_order( $klarna_order, $order, $context );
		} finally {
			ExpressSession::restore_after_validation( $wc_cart_token, $klarna_order_id, $previous );
		}

		$updated_order->update_meta_data( Express::ORDER_META, $context );
		$updated_order->save();

		self::validate_hash( 'Fees', $klarna_merchant_data['wc_fees_hash'] ?? '', $updated_order->get_meta( '_fees_hash' ) );
		self::validate_hash( 'Coupons', $klarna_merchant_data['wc_coupons_hash'] ?? '', $updated_order->get_meta( '_coupons_hash' ) );
		self::validate_express_items( $klarna_order, $updated_order );
		self::validate_express_total( $klarna_order, $updated_order );
	}

	/**
	 * Compare the products and quantities on the WooCommerce order with the Kustom order lines.
	 *
	 * Stands in for the cart hash, which the express flow cannot use, so a cart changed after the sheet opened is refused.
	 *
	 * @param array     $klarna_order The Kustom order.
	 * @param \WC_Order $order        The WooCommerce order.
	 *
	 * @return void
	 * @throws Exception If the items differ.
	 */
	private static function validate_express_items( $klarna_order, $order ) {
		$klarna_items = array();
		foreach ( $klarna_order['order_lines'] ?? array() as $line ) {
			if ( in_array( $line['type'] ?? '', array( 'physical', 'digital' ), true ) ) {
				$reference                  = (string) ( $line['reference'] ?? '' );
				$klarna_items[ $reference ] = ( $klarna_items[ $reference ] ?? 0 ) + intval( $line['quantity'] ?? 0 );
			}
		}

		$order_data = new \KCO_Request_Order();
		$wc_items   = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$line                   = $order_data->get_order_line_items( $item );
			$reference              = (string) $line['reference'];
			$wc_items[ $reference ] = ( $wc_items[ $reference ] ?? 0 ) + intval( $line['quantity'] );
		}

		ksort( $klarna_items );
		ksort( $wc_items );

		if ( $klarna_items !== $wc_items ) {
			\KCO_Logger::log( "[Express] Order items mismatch for Kustom order {$klarna_order['order_id']}." );
			throw new Exception( 'Order items mismatch.', 401 );
		}
	}

	/**
	 * Compare the WooCommerce order total with what the shopper approved in the sheet, shipping included.
	 *
	 * @param array     $klarna_order The Kustom order.
	 * @param \WC_Order $order        The WooCommerce order.
	 *
	 * @return void
	 * @throws Exception If the totals differ by more than the rounding tolerance used at confirmation.
	 */
	private static function validate_express_total( $klarna_order, $order ) {
		$klarna_total      = intval( $klarna_order['order_amount'] ?? 0 );
		$has_shipping_line = in_array( 'shipping_fee', array_column( $klarna_order['order_lines'] ?? array(), 'type' ), true );

		// KSA keeps the selected option outside the order lines until the purchase completes. With the shipping option update
		// callback Kustom charges only order_amount, so an option the callback never priced must fail here.
		if ( ! $has_shipping_line && empty( $klarna_order['merchant_urls']['shipping_option_update'] ) ) {
			$klarna_total += intval( $klarna_order['selected_shipping_option']['price'] ?? 0 );
		}

		$wc_total = intval( wc_format_decimal( $order->get_total() * 100, 0 ) );

		if ( abs( $klarna_total - $wc_total ) > 1 ) {
			\KCO_Logger::log( "[Express] Order total mismatch for Kustom order {$klarna_order['order_id']}: Kustom {$klarna_total}, WooCommerce {$wc_total}." );
			throw new Exception( 'Order total mismatch.', 401 );
		}
	}

	/**
	 * Validate the hashes to ensure the order is valid.
	 *
	 * @param string $name        What the hash covers, named in the exception message.
	 * @param string $klarna_hash The hash from Kustom.
	 * @param string $wc_hash     The hash from WooCommerce.
	 *
	 * @return void
	 * @throws Exception If the hashes do not match.
	 */
	private static function validate_hash( $name, $klarna_hash, $wc_hash ) {
		if ( ! hash_equals( (string) $klarna_hash, (string) $wc_hash ) ) {
			throw new Exception( esc_html( "$name hash mismatch." ), 401 );
		}
	}

	/**
	 * Get the WooCommerce order and ensure it exists.
	 *
	 * @param string $merchant_reference The merchant reference. Should match the order ID in WooCommerce.
	 *
	 * @return \WC_Order
	 * @throws Exception If the order could not be found.
	 */
	private static function get_wc_order( $merchant_reference ) {
		$order = wc_get_order( $merchant_reference );

		if ( ! $order ) {
			throw new Exception( esc_html( "WooCommerce order $merchant_reference does not exist." ), 404 );
		}

		return $order;
	}

	/**
	 * Get the Kustom order and ensure that it's valid.
	 *
	 * @param string $klarna_order_id The Kustom order ID.
	 *
	 * @return array
	 * @throws Exception If the request is invalid or the Kustom order could not be found.
	 */
	private static function get_klarna_order( $klarna_order_id ) {
		$klarna_order = KCO_WC()->api->get_klarna_order( $klarna_order_id );

		if ( ! $klarna_order || is_wp_error( $klarna_order ) ) {
			throw new Exception( 'Could not retrieve the Kustom order.', 404 );
		}

		return $klarna_order;
	}

	/**
	 * Validate the WooCommerce order.
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return void
	 * @throws Exception If the order is invalid.
	 */
	private static function validate_wc_order( $order ) {
		// Check if the order is paid.
		if ( ! empty( $order->get_date_paid() ) ) {
			throw new Exception( esc_html( "WooCommerce order {$order->get_id()} is already paid." ), 400 );
		}
	}

	/**
	 * Whether the order is a Store API draft. WooCommerce 11.3 refuses to pay for one directly, so a draft is placed
	 * from the cart instead, which reuses the draft the session holds.
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return bool
	 */
	private static function is_draft( $order ) {
		return 'checkout-draft' === $order->get_status();
	}

	/**
	 * Check if the order contains a subscription product.
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return bool
	 */
	private static function contains_subscription( $order ) {
		if ( ! class_exists( 'WC_Subscriptions_Product' ) ) {
			return false;
		}

		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && \WC_Subscriptions_Product::is_subscription( $item->get_product() ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the shopper's checkout session from the cart token.
	 *
	 * @param string $wc_cart_token The cart token from the Kustom order merchant data.
	 *
	 * @return \Automattic\WooCommerce\StoreApi\SessionHandler|null
	 */
	private static function get_checkout_session( $wc_cart_token ) {
		try {
			return ExpressSession::open( $wc_cart_token );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Get the extension data the checkout block script stashed in the session.
	 *
	 * @param \Automattic\WooCommerce\StoreApi\SessionHandler $session The shopper's checkout session.
	 *
	 * @return array
	 */
	private static function get_stashed_extension_data( $session ) {
		$extensions = $session->get( 'kco_wc_extension_data', array() );

		return is_array( $extensions ) ? $extensions : array();
	}

	/**
	 * Get the order note the shopper entered in the checkout block.
	 *
	 * The Store API sets the note only from the request that places the order, so it is lost unless passed on here.
	 *
	 * @param \Automattic\WooCommerce\StoreApi\SessionHandler $session The shopper's checkout session.
	 *
	 * @return string
	 */
	private static function get_customer_note( $session ) {
		$note = $session->get( 'store_api_customer_note' );
		if ( null !== $note ) {
			return (string) $note;
		}

		// Before WooCommerce 10.8 the checkout wrote the note to the draft order instead of the session.
		$draft_order_id = absint( $session->get( 'store_api_draft_order' ) );
		$draft_order    = $draft_order_id ? wc_get_order( $draft_order_id ) : null;

		return $draft_order ? $draft_order->get_customer_note() : '';
	}

	/**
	 * Submit the WooCommerce order.
	 *
	 * @param array          $klarna_order The Kustom order.
	 * @param \WC_Order|null $order The WooCommerce order, or null when it should be created from the cart token.
	 * @param string         $express_context The express context, or an empty string for an iframe order.
	 *
	 * @return \WC_Order The updated WooCommerce order after submission.
	 * @throws Exception If the order could not be submitted.
	 */
	private static function submit_wc_order( $klarna_order, $order = null, $express_context = '' ) {
		$settings                = get_option( 'woocommerce_kco_settings', array() );
		$klarna_billing_address  = $klarna_order['billing_address'] ?? array();
		$klarna_shipping_address = $klarna_order['shipping_address'] ?? array();
		$klarna_id               = $klarna_order['order_id'];
		$klarna_merchant_data    = json_decode( $klarna_order['merchant_data'], true ) ?? array();
		$wc_cart_token           = BlocksUtility::refresh_cart_token( $klarna_merchant_data['wc_cart_token'] ?? '' );
		$wc_nonce                = $klarna_merchant_data['wc_nonce'] ?? '';
		$wp_logged_in_cookie     = $klarna_merchant_data['wp_logged_in_cookie'] ?? null;

		// Pay for the existing order, or post to the base endpoint so the Store API creates it from the cart token.
		$request_url = $order ? rest_url( 'wc/store/v1/checkout/' . $order->get_id() ) : rest_url( 'wc/store/v1/checkout' );

		$body = array(
			'payment_method'   => 'kco',
			'billing_email'    => $klarna_billing_address['email'] ?? '',
			'payment_data'     => array(
				array(
					'key'   => '_wc_klarna_checkout_flow',
					'value' => 'embedded',
				),
				array(
					'key'   => '_wc_klarna_order_id',
					'value' => $klarna_id,
				),
				array(
					'key'   => '_wc_klarna_environment',
					'value' => 'yes' === $settings['testmode'] ? 'test' : 'live',
				),
				array(
					'key'   => '_wc_klarna_country',
					'value' => wc_get_base_location()['country'],
				),
				array(
					'key'   => '_shipping_email',
					'value' => $klarna_shipping_address['email'] ?? $klarna_billing_address['email'] ?? '',
				),
				array(
					'key'   => '_shipping_phone',
					'value' => $klarna_shipping_address['phone'] ?? $klarna_billing_address['phone'] ?? '',
				),
			),
			'billing_address'  => array(
				'first_name' => $klarna_billing_address['given_name'] ?? '',
				'last_name'  => $klarna_billing_address['family_name'] ?? '',
				'address_1'  => $klarna_billing_address['street_address'] ?? '',
				'city'       => $klarna_billing_address['city'] ?? '',
				'state'      => $klarna_billing_address['region'] ?? '',
				'postcode'   => $klarna_billing_address['postal_code'] ?? '',
				'country'    => strtoupper( $klarna_billing_address['country'] ?? '' ),
				'email'      => $klarna_billing_address['email'] ?? '',
				'phone'      => $klarna_billing_address['phone'] ?? '',
			),
			'shipping_address' => array(
				'first_name' => $klarna_shipping_address['given_name'] ?? '',
				'last_name'  => $klarna_shipping_address['family_name'] ?? '',
				'address_1'  => $klarna_shipping_address['street_address'] ?? '',
				'city'       => $klarna_shipping_address['city'] ?? '',
				'state'      => $klarna_shipping_address['region'] ?? '',
				'postcode'   => $klarna_shipping_address['postal_code'] ?? '',
				'country'    => strtoupper( $klarna_shipping_address['country'] ?? '' ),
				'phone'      => ! empty( $klarna_shipping_address['phone'] ) ? $klarna_shipping_address['phone'] : ( $klarna_billing_address['phone'] ?? '' ),
			),
		);

		// Pass on what the checkout block collected in the browser. Not for express orders, which never
		// pass through the checkout page, so that data is not theirs.
		$session = $express_context ? null : self::get_checkout_session( $wc_cart_token );
		if ( $session ) {
			$body['customer_note'] = self::get_customer_note( $session );

			$extensions = self::get_stashed_extension_data( $session );
			if ( ! empty( $extensions ) ) {
				$body['extensions'] = $extensions;
			}
		}

		// The order key is required by the Store API to pay for an existing order, and omitted for the create flow.
		if ( $order ) {
			$body['key'] = $order->get_order_key();
		}

		// Set the billing company name if it exists.
		if ( isset( $klarna_billing_address['organization_name'] ) ) {
			$body['billing_address']['company'] = $klarna_billing_address['organization_name'];
		}

		// Set the shipping company name if it exists.
		if ( isset( $klarna_shipping_address['organization_name'] ) ) {
			$body['shipping_address']['company'] = $klarna_shipping_address['organization_name'];
		}

		// Read by CheckoutFlow::get_handler(), so an express order on a classic checkout store uses the block flow.
		if ( $express_context ) {
			$body['payment_data'][] = array(
				'key'   => Express::ORDER_META,
				'value' => $express_context,
			);
		}

		// If the Kustom order is a recurring order.
		if ( isset( $klarna_order['recurring'] ) ) {
			$body['payment_data'][] = array(
				'key'   => '_kco_recurring_order',
				'value' => $klarna_order['recurring'] ? 'yes' : 'no',
			);
		}

		if ( isset( $klarna_order['recurring_token'] ) ) {
			$body['payment_data'][] = array(
				'key'   => '_kco_recurring_token',
				'value' => $klarna_order['recurring_token'],
			);
		}

		// Set the request args.
		$request_args = array(
			'method'  => 'POST',
			'timeout' => 30,
			'headers' => array(
				'Content-Type' => 'application/json',
				'Cart-Token'   => sanitize_text_field( wp_unslash( $wc_cart_token ) ),
				'Nonce'        => $wc_nonce,
			),
			'body'    => wp_json_encode( $body ),
		);

		if ( $wp_logged_in_cookie ) {
			$request_args['cookies'] = array(
				new \WP_Http_Cookie(
					array(
						'name'  => LOGGED_IN_COOKIE,
						'value' => $wp_logged_in_cookie,
					)
				),
			);
		}

		// Submit the order to the store api.
		$response = wp_remote_post( $request_url, $request_args );
		if ( is_wp_error( $response ) ) {
			$log = \KCO_Logger::format_log( $klarna_id, 'POST', '[Blocks] - Submit WC Order', $request_args, array( 'error' => $response->get_error_message() ), $response->get_error_code(), $request_url );
			\KCO_Logger::log( $log );
			throw new Exception( 'Could not submit the order to WooCommerce.' );
		}

		$order_response = json_decode( wp_remote_retrieve_body( $response ), true );

		// Check if the response is not a 2xx.
		$response_code = wp_remote_retrieve_response_code( $response );
		if ( 200 > $response_code || 300 <= $response_code ) {
			$log = \KCO_Logger::format_log( $klarna_id, 'POST', '[Blocks] - Submit WC Order', $request_args, $order_response, $response_code, $request_url );
			\KCO_Logger::log( $log );
			throw new Exception( 'Could not submit the order to WooCommerce.' );
		}

		$updated_order = wc_get_order( $order_response['order_id'] ?? null );

		if ( ! $updated_order ) {
			\KCO_Logger::log( "[Blocks] - Could not find the WooCommerce order for Kustom order $klarna_id." );
			throw new Exception( 'Could not find the WooCommerce order.' );
		}

		$log = \KCO_Logger::format_log( $klarna_id, 'POST', '[Blocks] - Submit WC Order', $request_args, $order_response, $response_code, $request_url );
		\KCO_Logger::log( $log );

		return $updated_order;
	}
}
