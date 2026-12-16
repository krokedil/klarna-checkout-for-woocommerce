<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\IntegrationTestCase;

/**
 * When the checkout block may sync the cart to the Kustom order.
 *
 * @covers \Krokedil\KustomCheckout\Blocks\BlockExtension::get_address
 * @covers \Krokedil\KustomCheckout\Blocks\BlockExtension::block_callback
 * @covers \Krokedil\KustomCheckout\ShippingAssistant\Checkout::keep_chosen_shipping_rate
 */
class BlockExtensionTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	protected function setUp(): void {
		parent::setUp();

		$this->simulateCheckoutPage();
		WC()->session->set( 'kco_wc_order_id', 'checkout-order-123' );
	}

	protected function tearDown(): void {
		delete_transient( 'kss_data_checkout-order-123' );
		unset( $_GET['kco_confirm'], $_GET['kco_order_id'], $GLOBALS['wp']->query_vars['order-received'] );

		parent::tearDown();
	}

	public function test_the_confirmation_return_leaves_the_kustom_order_alone(): void {
		$_GET['kco_confirm']  = 'yes';
		$_GET['kco_order_id'] = 'checkout-order-123';

		$this->assertSame( [], KCO_WC()->block_extension->get_address() );
		$this->assertNoGatewayRequests( 'Kustom answers 403 READ_ONLY_ORDER once the purchase is complete.' );
	}

	/**
	 * When WooCommerce loads first, e.g. network-activated on a multisite, woocommerce_blocks_loaded has already fired
	 * when the plugin sets up the block checkout. The payment methods must register anyway.
	 *
	 * @covers \Krokedil\KustomCheckout\Blocks\BlockExtension::init_checkout_block
	 */
	public function test_the_payment_methods_register_when_woocommerce_loaded_first(): void {
		$this->assertGreaterThan( 0, did_action( 'woocommerce_blocks_loaded' ), 'WooCommerce Blocks has loaded.' );

		$hook     = 'woocommerce_blocks_payment_method_type_registration';
		$hooks    = [ $hook, 'init' ];
		$saved    = [];
		$existing = $this->callbacks( $hook );
		foreach ( $hooks as $name ) {
			$saved[ $name ] = isset( $GLOBALS['wp_filter'][ $name ] ) ? clone $GLOBALS['wp_filter'][ $name ] : null;
		}

		try {
			new \Krokedil\KustomCheckout\Blocks\BlockExtension();

			$registry = new class() {
				/** @var string[] */
				public array $names = [];

				public function register( $method ): void {
					$this->names[] = $method->get_name();
				}
			};
			foreach ( array_diff_key( $this->callbacks( $hook ), $existing ) as $callback ) {
				call_user_func( $callback, $registry );
			}
		} finally {
			foreach ( $saved as $name => $wp_hook ) {
				$GLOBALS['wp_filter'][ $name ] = $wp_hook;
			}
		}

		$this->assertSame( [ 'kco', 'kco_express' ], array_slice( $registry->names, 0, 2 ) );
	}

	/** @return array<string, callable> The callbacks on a hook, keyed by WordPress's own callback id. */
	private function callbacks( string $hook ): array {
		$callbacks = [];
		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? [] as $priority ) {
			foreach ( $priority as $id => $callback ) {
				$callbacks[ $id ] = $callback['function'];
			}
		}

		return $callbacks;
	}

	public function test_the_thank_you_page_leaves_the_kustom_order_alone(): void {
		$GLOBALS['wp']->query_vars['order-received'] = '920';

		$this->assertSame( [], KCO_WC()->block_extension->get_address() );
		$this->assertNoGatewayRequests( 'Kustom answers 403 READ_ONLY_ORDER once the purchase is complete.' );
	}

	public function test_the_shipping_option_kustom_preselects_stays_chosen(): void {
		new \Krokedil\KustomCheckout\ShippingAssistant\Checkout(); // Its hooks only load with the assistant enabled.
		WC()->cart->cart_context = 'store-api';
		$this->haveCustomerAddress( $this->swedishAddress(), $this->swedishAddress() );
		$this->haveCartWith( [ $this->haveSimpleProduct() ] );

		// The zone's flat rate is listed before the shipping assistant, so WooCommerce picks it by default.
		$flat_rate = $this->haveChosenFlatRateShipping( 'SE', '59.00' );
		$zone      = \WC_Shipping_Zones::get_zone_matching_package( WC()->cart->get_shipping_packages()[0] );
		$ksa_rate  = 'klarna_kss:' . $zone->add_shipping_method( 'klarna_kss' );
		$this->resetShippingCaches();
		$this->recalculateCart();

		$this->willRespondWith(
			$this->kustomRetrievedOrder(
				[
					'selected_shipping_option' => [
						'id'         => 'ESOVRKBXH7DCHHCQ',
						'name'       => 'PostNord Mailbox/door',
						'price'      => 2700,
						'tax_rate'   => 2500,
						'tax_amount' => 540,
					],
				]
			),
			200,
			'/checkout/v3/orders/checkout-order-123'
		);

		// What the Store API does with the block's first shipping option event: run the callback, then recalculate.
		KCO_WC()->block_extension->block_callback( [ 'action' => 'shipping_option_changed' ] );
		WC()->session->__unset( 'shipping_for_package_0' ); // The callback finds it through session data the test session does not expose.
		$this->recalculateCart();

		$this->assertSame( [ $ksa_rate ], WC()->session->get( 'chosen_shipping_methods' ), "The rate appears for the first time here, which made WooCommerce fall back to {$flat_rate}." );
		$this->assertSame( '27.00', wc_format_decimal( WC()->cart->get_shipping_total() + WC()->cart->get_shipping_tax(), 2 ), 'The cart must charge the shipping Kustom charges.' );
	}
}
