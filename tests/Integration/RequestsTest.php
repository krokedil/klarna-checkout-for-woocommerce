<?php

declare(strict_types=1);

namespace Tests\Integration;

use Krokedil\KustomCheckout\OrderManagement\Request\Get\RequestGetOrder;
use Tests\Support\IntegrationTestCase;

/**
 * How a request signs itself, where it is sent, and the payload builder behind it.
 * KCO_Request is abstract, so the routing runs through KCO_Request_Create.
 *
 * @covers \KCO_Request::get_api_url_base
 * @covers \KCO_Request::get_request_headers
 * @covers \KCO_Request_Cart
 * @covers \KCO_Request_Options::get_options
 * @covers \KCO_Request_Update_Confirmation::get_body
 */
class RequestsTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	protected function setUp(): void {
		parent::setUp();

		$this->haveCustomerAddress( $this->swedishAddress(), $this->swedishAddress() );
	}

	/**
	 * Which host a request goes to. There is one API host, and testmode picks the
	 * playground subdomain of it.
	 *
	 * @dataProvider provide_endpoint_routing
	 */
	public function test_testmode_decides_the_host( bool $testmode, string $expected ): void {
		$this->haveGatewayCredentials( [], $testmode );

		$this->assertSame( $expected, ( new \KCO_Request_Create() )->get_api_url_base() );
	}

	/** @return array<string, array{0: bool, 1: string}> */
	public function provide_endpoint_routing(): array {
		return [
			'test mode uses the playground host' => [ true, 'https://api.playground.kustom.co/' ],
			'live mode drops the subdomain'      => [ false, 'https://api.kustom.co/' ],
		];
	}

	/** Order management routes itself the same way, off the order's stored environment. */
	public function test_order_management_routes_off_the_orders_environment(): void {
		$order = $this->haveGatewayOrder();

		$request = new RequestGetOrder( KCO_WC()->order_management, [ 'order_id' => $order->get_id() ] );

		$this->assertSame(
			'https://api.playground.kustom.co/ordermanagement/v1/orders/kustom-order-123',
			$this->readRequestUrl( $request )
		);
	}

	/**
	 * Which merchant account a request signs itself with, read back out of the header.
	 *
	 * @dataProvider provide_signing
	 */
	public function test_signs_the_request_with_the_resolved_credentials( array $settings, array $expected ): void {
		$this->setGatewaySettings( $settings );

		$this->assertSame( $expected, $this->decodedAuth() );
	}

	/** @return array<string, array{0: array, 1: array}> */
	public function provide_signing(): array {
		$both_modes = [
			'merchant_id'        => 'live-mid',
			'shared_secret'      => 'live-secret',
			'test_merchant_id'   => 'test-mid',
			'test_shared_secret' => 'test-secret',
		];

		return [
			'test mode signs with the test keys' => [ array_merge( [ 'testmode' => 'yes' ], $both_modes ), [ 'test-mid', 'test-secret' ] ],
			'live mode signs with the live keys' => [ array_merge( [ 'testmode' => 'no' ], $both_modes ), [ 'live-mid', 'live-secret' ] ],
		];
	}

	public function test_every_request_names_the_partner(): void {
		$headers = $this->requestHeaders();

		$this->assertSame( 'PG000651', $headers['kustom-partner'] );
		$this->assertSame( 'application/json', $headers['Content-Type'] );
	}

	/**
	 * @dataProvider provide_numeric_coercions
	 *
	 * @param mixed $value    The value to coerce.
	 * @param mixed $expected What it has to become before it reaches the API.
	 */
	public function test_amounts_are_coerced_to_numbers( $value, $expected ): void {
		$this->assertSame( $expected, kco_ensure_numeric( $value ) );
	}

	/** @return array<string, array{0: mixed, 1: mixed}> */
	public function provide_numeric_coercions(): array {
		return [
			'an int passes through as a float' => [ 25000, 25000.0 ],
			'a numeric string is converted'    => [ '25000', 25000.0 ],
			'a decimal string is converted'    => [ '250.55', 250.55 ],
			// Empty is 0 rather than the default, so a missing amount is not a silent fallback.
			'an empty string is zero'          => [ '', 0 ],
			'null is zero'                     => [ null, 0 ],
			'a non-numeric string is zero'     => [ 'not-a-number', 0.0 ],
			'a negative amount survives'       => [ -10000, -10000.0 ],
		];
	}

	public function test_the_order_lines_add_up_to_the_order_amount(): void {
		$this->haveCartWith(
			[
				[ $this->haveSimpleProduct( [ 'price' => '100.00' ] ), 2 ],
				[ $this->haveSimpleProduct( [ 'price' => '59.50' ] ), 3 ],
			]
		);
		$this->haveCartFee( 'Handling fee', 25.00 );
		$this->haveChosenFlatRateShipping( 'SE', '50.00' );
		$this->recalculateCart();

		$cart = new \KCO_Request_Cart();
		$cart->process_data();

		$this->assertSame(
			$cart->get_order_amount(),
			$cart->get_order_lines_total_amount(),
			'The API rejects an order whose lines do not sum to the order amount.'
		);
	}

	/** A product image named with "™" once made Kustom Shipping Assistant return no shipping options. */
	public function test_a_non_ascii_image_file_name_is_percent_encoded(): void {
		$image_id = self::factory()->attachment->create_object(
			[
				'file'           => '2026/11/Sojourn™ Travel Pack.jpg',
				'post_mime_type' => 'image/jpeg',
			]
		);
		$product  = $this->haveSimpleProduct();
		$product->set_image_id( $image_id );
		$product->save();
		$this->haveCartWith( [ [ $product, 1 ] ] );

		$cart = new \KCO_Request_Cart();
		$cart->process_data();

		$this->assertStringEndsWith(
			'/2026/11/Sojourn%E2%84%A2%20Travel%20Pack.jpg',
			$cart->get_order_lines()[0]['image_url'] ?? '',
			'Kustom must get an image URL without raw non-ASCII characters or spaces.'
		);
	}

	/**
	 * The body a create-order request carries.
	 *
	 * @dataProvider provide_order_bodies
	 */
	public function test_the_order_body_matches_the_snapshot( string $scenario ): void {
		$placeholders = $this->arrangeOrderBody( $scenario );

		$this->willCreateOrder();
		KCO_WC()->api->create_klarna_order();

		$this->assertRequestMatchesSnapshot(
			$this->gatewayRequestTo( '/checkout/v3/orders' ),
			'create-' . $scenario,
			$placeholders
		);
	}

	/** @return array<string, array{0: string}> */
	public function provide_order_bodies(): array {
		return [
			'b2c SE'         => [ 'se-b2c' ],
			'b2b SE'         => [ 'se-b2b' ],
			'US sales tax'   => [ 'us-sales-tax' ],
			'cart fee'       => [ 'cart-fee' ],
			'no SKU'         => [ 'no-sku' ],
			'shipping'       => [ 'shipping' ],
			'coupon'         => [ 'coupon' ],
		];
	}

	/**
	 * Only PAYMENT reaches Kustom, since it refuses the whole order for any other scope.
	 *
	 * @dataProvider provide_scopes
	 *
	 * @param mixed $filtered What the kco_checkout_scope filter returns.
	 */
	public function test_the_scope_filter_only_sends_payment_only_mode( $filtered, ?string $expected ): void {
		add_filter( 'kco_checkout_scope', static fn() => $filtered );

		$options = ( new \KCO_Request_Options() )->get_options();

		$this->assertSame( $expected, $options['scope'] ?? null );
	}

	/** @return array<string, array{0: mixed, 1: ?string}> */
	public function provide_scopes(): array {
		return [
			'payment'                     => [ 'PAYMENT', 'PAYMENT' ],
			'payment, lower case, padded' => [ ' payment ', 'PAYMENT' ],
			'empty'                       => [ '', null ],
			'an unknown scope'            => [ 'ADDRESS', null ],
			'not a string'                => [ true, null ],
		];
	}

	/** @dataProvider provide_checkout_flows */
	public function test_the_scope_filter_is_told_the_checkout_flow( string $flow ): void {
		$args = [];
		add_filter(
			'kco_checkout_scope',
			static function ( $scope, ...$rest ) use ( &$args ) {
				$args = $rest;
				return $scope;
			},
			10,
			3
		);

		( new \KCO_Request_Options() )->get_options( $flow );

		$this->assertSame( [ $flow, 'checkout' ], $args );
	}

	/** @return array<string, array{0: string}> */
	public function provide_checkout_flows(): array {
		return [
			'embedded' => [ 'embedded' ],
			'redirect' => [ 'redirect' ],
		];
	}

	/**
	 * Kustom omits an optional field it has no value for (e.g. shipping_countries
	 * on a store with shipping disabled) rather than sending it as null, so the
	 * confirmation update must not invent the key back in.
	 *
	 * @dataProvider provide_omitted_fields
	 */
	public function test_the_confirmation_update_only_sends_fields_kustom_returned( string $field ): void {
		$order        = $this->haveGatewayOrder();
		$klarna_order = $this->kustomRetrievedOrder( [], [ $field ] );

		$this->willRespondWith( [], 200, '/checkout/v3/orders/' . $klarna_order['order_id'] );
		KCO_WC()->api->update_klarna_confirmation( $klarna_order['order_id'], $klarna_order, $order->get_id() );

		$request = $this->gatewayRequestTo( '/checkout/v3/orders/' . $klarna_order['order_id'] );
		$this->assertArrayNotHasKey( $field, $request['json'] );
	}

	/** @return array<string, array{0: string}> */
	public function provide_omitted_fields(): array {
		return [
			'shipping is disabled' => [ 'shipping_countries' ],
			'no billing countries' => [ 'billing_countries' ],
			'no merchant data'     => [ 'merchant_data' ],
			'no options'           => [ 'options' ],
		];
	}

	/**
	 * The fields the confirmation update carries when Kustom returned all of them.
	 * The references are asserted rather than masked, because merchant_reference2 is
	 * a bare int and the snapshot masking only survives inside a JSON string.
	 */
	public function test_the_confirmation_update_body_matches_the_snapshot(): void {
		$order        = $this->haveGatewayOrder();
		$klarna_order = $this->kustomRetrievedOrder( [ 'status' => 'checkout_complete' ] );

		$this->willRespondWith( [], 200, '/checkout/v3/orders/' . $klarna_order['order_id'] );
		KCO_WC()->api->update_klarna_confirmation( $klarna_order['order_id'], $klarna_order, $order->get_id() );

		$body = $this->gatewayRequestTo( '/checkout/v3/orders/' . $klarna_order['order_id'] )['json'];

		$this->assertSame( $order->get_order_number(), $body['merchant_reference1'] );
		$this->assertSame( $order->get_id(), $body['merchant_reference2'] );

		unset( $body['merchant_reference1'], $body['merchant_reference2'] );

		$this->assertMatchesSnapshot(
			$body,
			'update-confirmation-se',
			[
				'<order-id>'  => $order->get_id(),
				'<order-key>' => $order->get_order_key(),
			]
		);
	}

	/** @return array<string, scalar> Volatile values to mask out of the snapshot. */
	private function arrangeOrderBody( string $scenario ): array {
		$product = $this->haveSimpleProduct( [ 'name' => 'Kustom Test Product', 'sku' => 'kco-test-1', 'price' => '100.00' ] );

		switch ( $scenario ) {
			case 'se-b2b':
				$this->haveGatewayCredentials( [ 'allowed_customer_types' => 'B2B' ] );
				$this->flushGatewaySettingsCache();
				break;
			case 'us-sales-tax':
				$this->deleteAllTaxRates();
				$this->configureUsStore();
				$this->haveGatewayCredentials();
				$this->flushGatewaySettingsCache();
				$this->haveCustomerAddress( $this->usAddress(), $this->usAddress() );
				break;
			case 'cart-fee':
				$this->haveCartFee( 'Handling fee', 25.00 );
				break;
			case 'no-sku':
				$product = $this->haveSimpleProduct( [ 'name' => 'No SKU Product', 'sku' => '', 'price' => '100.00' ] );
				break;
		}

		$this->haveCartWith( [ [ $product, 2 ] ] );

		if ( 'shipping' === $scenario ) {
			$this->haveChosenFlatRateShipping( 'SE', '50.00' );
		}

		if ( 'coupon' === $scenario ) {
			$this->haveAppliedCoupon( 'kco-request-10', 10 );
		}

		$this->resetHttpInterception();

		return [ '<product-id>' => $product->get_id() ];
	}

	private function haveAppliedCoupon( string $code, int $percent ): void {
		$coupon = new \WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( $percent );
		$coupon->save();

		WC()->cart->apply_coupon( $code );
		$this->recalculateCart();
	}

	/**
	 * The Basic auth header decoded back into a merchant id / shared secret pair.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function decodedAuth(): array {
		$header = $this->requestHeaders()['Authorization'];

		$this->assertStringStartsWith( 'Basic ', $header );

		return explode( ':', base64_decode( substr( $header, strlen( 'Basic ' ) ) ), 2 );
	}

	/** @return array<string, string> */
	private function requestHeaders(): array {
		$method = new \ReflectionMethod( \KCO_Request::class, 'get_request_headers' );
		$method->setAccessible( true );

		return $method->invoke( new \KCO_Request_Create() );
	}

	private function readRequestUrl( object $request ): string {
		$method = new \ReflectionMethod( $request, 'get_request_url' );
		$method->setAccessible( true );

		return $method->invoke( $request );
	}
}
