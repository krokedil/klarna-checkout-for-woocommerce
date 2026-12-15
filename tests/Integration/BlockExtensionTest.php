<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\IntegrationTestCase;

/**
 * When the checkout block may sync the cart to the Kustom order.
 *
 * @covers \Krokedil\KustomCheckout\Blocks\BlockExtension::get_address
 */
class BlockExtensionTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	protected function setUp(): void {
		parent::setUp();

		$this->simulateCheckoutPage();
		WC()->session->set( 'kco_wc_order_id', 'checkout-order-123' );
	}

	protected function tearDown(): void {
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
}
