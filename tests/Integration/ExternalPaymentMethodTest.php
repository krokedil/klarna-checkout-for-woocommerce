<?php

declare(strict_types=1);

namespace Tests\Integration;

use Krokedil\KustomCheckout\Utility\SigningKeyUtility;
use Tests\Support\IntegrationTestCase;

/**
 * Switching a Kustom order to an external payment method, with and without the Kustom order id in the URL.
 *
 * @covers \KCO_Confirmation::run_kepm
 */
class ExternalPaymentMethodTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	private const KUSTOM_ORDER_ID = 'checkout-order-123';

	protected function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_bacs_settings', [ 'enabled' => 'yes' ] );
		$this->reloadPaymentGateways();

		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( "Redirected to {$location}" );
			}
		);
	}

	protected function tearDown(): void {
		delete_option( 'woocommerce_bacs_settings' );
		remove_all_filters( 'wp_redirect' );

		parent::tearDown();
	}

	/**
	 * @dataProvider provide_unmatched_requests
	 */
	public function test_an_order_that_does_not_match_the_kustom_order_is_left_unchanged( ?string $url_id, ?string $session_id, string $stored_id ): void {
		$order = $this->haveCapturableGatewayOrder( [ 'kustom' => [ 'order_id' => $stored_id ] ] );

		if ( null !== $session_id ) {
			WC()->session->set( 'kco_wc_order_id', $session_id );
		}

		if ( null === $url_id ) {
			$this->setExpectedDeprecated( 'run_kepm' );
		}

		$this->willRetrieveOrder( $this->epmKustomOrderFor( $order, $url_id ?? $session_id ?? self::KUSTOM_ORDER_ID ) );

		\KCO_Confirmation::get_instance()->run_kepm( 'bacs', (string) $order->get_id(), $url_id );

		$order = $this->reload( $order );
		$this->assertSame( 'kco', $order->get_payment_method(), 'The gateway must not change.' );
		$this->assertSame( 'processing', $this->statusOf( $order ) );
		$this->assertCount( 1, wc_get_notices( 'error' ), 'The customer is told the payment could not go ahead.' );
	}

	/** @return array<string, array{0: ?string, 1: ?string, 2: string}> */
	public function provide_unmatched_requests(): array {
		return [
			'no Kustom id in the URL or the session'   => [ null, null, self::KUSTOM_ORDER_ID ],
			'a session holding another Kustom order'   => [ null, self::KUSTOM_ORDER_ID, 'kustom-order-other' ],
			'a URL naming another Kustom order'        => [ self::KUSTOM_ORDER_ID, null, 'kustom-order-other' ],
		];
	}

	/**
	 * Snippets from before 2.20 put no Kustom id in the URL, so the customer's session supplies it.
	 *
	 * @dataProvider provide_customer_requests
	 */
	public function test_the_customer_is_sent_on_to_the_external_payment_method( ?string $url_id, ?string $session_id ): void {
		$order = $this->haveGatewayOrder( [ 'kustom' => [ 'order_id' => self::KUSTOM_ORDER_ID ] ] );

		if ( null !== $session_id ) {
			WC()->session->set( 'kco_wc_order_id', $session_id );
		}

		if ( null === $url_id ) {
			$this->setExpectedDeprecated( 'run_kepm' );
		}

		$this->willRetrieveOrder( $this->epmKustomOrderFor( $order, self::KUSTOM_ORDER_ID ) );

		try {
			\KCO_Confirmation::get_instance()->run_kepm( 'bacs', (string) $order->get_id(), $url_id );
			$this->fail( 'The customer was not redirected to the external payment method.' );
		} catch ( \RuntimeException $redirect ) {
			$this->assertStringContainsString( 'order-received', $redirect->getMessage() );
		}

		$this->assertSame( 'bacs', $this->reload( $order )->get_payment_method() );
		$this->assertGatewayRequestCount( 1, '/checkout/v3/orders/' . self::KUSTOM_ORDER_ID, 'The order is matched against Kustom first.' );
	}

	/** @return array<string, array{0: ?string, 1: ?string}> */
	public function provide_customer_requests(): array {
		return [
			'Kustom id in the URL'          => [ self::KUSTOM_ORDER_ID, null ],
			'Kustom id only in the session' => [ null, self::KUSTOM_ORDER_ID ],
		];
	}

	/** The incomplete Kustom order an EPM redirect comes from, signed and referencing the WooCommerce order. */
	private function epmKustomOrderFor( \WC_Order $order, string $kustom_order_id ): array {
		return [
			'order_id'            => $kustom_order_id,
			'status'              => 'checkout_incomplete',
			'merchant_reference1' => $order->get_order_number(),
			'merchant_reference2' => (string) $order->get_id(),
			'merchant_data'       => wp_json_encode( [ 'signing_key' => SigningKeyUtility::generate( $kustom_order_id ) ] ),
		];
	}
}
