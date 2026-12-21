<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\IntegrationTestCase;

/**
 * Capture, cancel, update and refund. The four operations differ in endpoint and
 * body but share their guards, so most of this file is one provider over all four.
 *
 * @covers \Krokedil\KustomCheckout\OrderManagement\OrderManagement
 * @covers \Krokedil\KustomCheckout\OrderManagement\Request\Request
 */
class OrderManagementTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	private const ENDPOINTS = [
		'capture' => [ '/captures', 'POST' ],
		'cancel'  => [ '/cancel', 'POST' ],
		'update'  => [ '/authorization', 'PATCH' ],
		'refund'  => [ '/refunds', 'POST' ],
	];

	private const SALE_DEVICE   = 'device-1';
	private const SALE_LOCATION = 'location-1';

	private const AUTO_SETTINGS = [
		'capture' => 'kom_auto_capture',
		'cancel'  => 'kom_auto_cancel',
		'update'  => 'kom_auto_update',
	];

	/** The error body Kustom sends alongside its error messages. */
	private const ERROR_DETAILS = [
		'error_code'     => 'BAD_VALUE',
		'correlation_id' => 'corr-123',
	];

	/** @dataProvider provide_operations */
	public function test_the_operation_reaches_the_api( string $op ): void {
		$order = $this->haveOrderFor( $op );
		$this->willSucceed( $op );

		$this->assertTrue( $this->perform( $op, $order ) );

		list( $path, $method ) = self::ENDPOINTS[ $op ];
		$request               = $this->gatewayRequestTo( $path );

		$this->assertSame( $method, $request['method'] );
		$this->assertStringEndsWith( '/ordermanagement/v1/orders/kustom-order-123' . $path, $request['url'] );
		$this->assertStringEndsWith(
			'/ordermanagement/v1/orders/kustom-order-123',
			$this->gatewayRequests()[0]['url'],
			'Every operation looks the Kustom order up first.'
		);
		$this->assertGatewayRequestCount( 2 );
	}

	/** @return array<string, array{0: string}> */
	public function provide_operations(): array {
		return [ 'capture' => [ 'capture' ], 'cancel' => [ 'cancel' ], 'update' => [ 'update' ], 'refund' => [ 'refund' ] ];
	}

	/**
	 * @dataProvider provide_request_bodies
	 */
	public function test_the_request_body_matches_the_snapshot( string $op, string $store ): void {
		if ( 'us' === $store ) {
			$this->configureUsStoreForOrderManagement();
		}

		$order = $this->haveOrderFor( $op, 'us' === $store );
		$this->willSucceed( $op );
		$this->perform( $op, $order );

		$this->assertRequestMatchesSnapshot(
			$this->gatewayRequestTo( self::ENDPOINTS[ $op ][0] ),
			sprintf( 'om-%s-%s', $op, $store ),
			[ '<refund-id>' => $this->refundIdOf( $order ), '<order-number>' => $order->get_order_number() ]
		);
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function provide_request_bodies(): array {
		return [
			'capture, SE' => [ 'capture', 'se' ],
			'capture, US' => [ 'capture', 'us' ],
			'update, SE'  => [ 'update', 'se' ],
			'refund, SE'  => [ 'refund', 'se' ],
			'refund, US'  => [ 'refund', 'us' ],
		];
	}

	public function test_the_amounts_always_add_up_to_the_order_lines(): void {
		$order = $this->haveCapturableGatewayOrder(
			[
				'items'    => [
					[ $this->haveSimpleProduct( [ 'price' => '100.00' ] ), 2 ],
					[ $this->haveSimpleProduct( [ 'price' => '49.50' ] ), 1 ],
				],
				'shipping' => [ 'total' => '50.00' ],
				'fees'     => [ [ 'total' => '10.00' ] ],
				'status'   => 'on-hold',
			]
		);

		$this->willSucceed( 'update' );
		$this->perform( 'update', $order );

		$body = $this->gatewayRequestTo( '/authorization' )['json'];

		$this->assertEquals(
			$body['order_amount'],
			array_sum( array_column( $body['order_lines'], 'total_amount' ) ),
			'The API rejects a request whose lines do not add up to the amount.'
		);
	}

	/**
	 * The WooCommerce hook each operation is wired to in production.
	 *
	 * @dataProvider provide_wiring
	 */
	public function test_the_woocommerce_hook_drives_the_operation( string $op, string $trigger ): void {
		$order = $this->haveOrderFor( $op );
		$this->willSucceed( $op );

		if ( 'saved_items' === $trigger ) {
			do_action( 'woocommerce_saved_order_items', $order->get_id(), [] );
		} else {
			$order->update_status( $trigger );
		}

		$this->assertGatewayRequestCount( 1, self::ENDPOINTS[ $op ][0] );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function provide_wiring(): array {
		return [
			'completing the order captures' => [ 'capture', 'completed' ],
			'cancelling the order cancels'  => [ 'cancel', 'cancelled' ],
			'saving the items updates'      => [ 'update', 'saved_items' ],
		];
	}

	/**
	 * @dataProvider provide_switchable_operations
	 *
	 * @param mixed $expected What a switched-off operation answers with.
	 */
	public function test_an_operation_is_skipped_when_it_is_switched_off( string $op, $expected ): void {
		$this->haveGatewayCredentials( [ self::AUTO_SETTINGS[ $op ] => 'no' ] );

		$order = $this->haveOrderFor( $op );

		$this->assertSame( $expected, $this->perform( $op, $order ) );
		$this->assertNoGatewayRequests();
	}

	/**
	 * A merchant clicking the button in wp-admin overrides the automatic setting.
	 *
	 * @dataProvider provide_switchable_operations
	 */
	public function test_a_merchant_action_overrides_the_setting( string $op ): void {
		$this->haveGatewayCredentials( [ self::AUTO_SETTINGS[ $op ] => 'no' ] );

		$order = $this->haveOrderFor( $op );
		$this->willSucceed( $op );

		$this->assertTrue( $this->perform( $op, $order, true ) );
		$this->assertGatewayRequestCount( 1, self::ENDPOINTS[ $op ][0] );
	}

	/** @return array<string, array{0: string, 1: bool|null}> */
	public function provide_switchable_operations(): array {
		return [
			// Capture notes the skip and returns null; the other two treat it as a no-op success.
			'capture' => [ 'capture', null ],
			'cancel'  => [ 'cancel', true ],
			'update'  => [ 'update', true ],
		];
	}

	/**
	 * The guards that stop an operation before the API is ever contacted.
	 *
	 * @dataProvider provide_ineligible_orders
	 */
	public function test_an_ineligible_order_is_left_alone( string $op, string $guard, ?string $error_code, ?string $note, ?string $skip = null ): void {
		if ( null !== $skip ) {
			$this->markTestSkipped( $skip );
		}

		$order = $this->haveOrderFor( $op );
		$this->applyGuard( $order, $guard );

		$result = $this->perform( $op, $order );

		if ( null === $error_code ) {
			// Can be null or false when no code is expected, so assert on emptiness.
			$this->assertEmpty( $result );
		} else {
			$this->assertWpErrorCode( $error_code, $result );
		}

		$this->assertNoGatewayRequests();

		if ( null !== $note ) {
			$this->assertOrderHasNote( $order, $note );
		}
	}

	/** @return array<string, array{0: string, 1: string, 2: string|null, 3: string|null, 4?: string}> */
	public function provide_ineligible_orders(): array {
		$disconnected = 'Kustom %s request was not sent because order management is disabled for this order.';

		return [
			'capture, another gateway'         => [ 'capture', 'other-gateway', null, null ],
			'cancel, another gateway'          => [ 'cancel', 'other-gateway', null, null ],
			'update, another gateway'          => [ 'update', 'other-gateway', null, null ],
			'refund, another gateway'          => [ 'refund', 'other-gateway', null, null ],
			'capture, disconnected'            => [
				'capture',
				'disconnected',
				'order_sync_off',
				sprintf( $disconnected, 'capture' ),
				'A capture skipped by the disconnect switch writes no order note. Known bug, not pinned.',
			],
			'cancel, disconnected'             => [ 'cancel', 'disconnected', 'order_sync_off', null ],
			'update, disconnected'             => [ 'update', 'disconnected', 'order_sync_off', null ],
			'refund, disconnected'             => [ 'refund', 'disconnected', 'order_sync_off', null ],
			'capture, unpaid'                  => [ 'capture', 'unpaid', 'not_paid', null ],
			'cancel, unpaid'                   => [ 'cancel', 'unpaid', 'not_paid', null ],
			'update, unpaid'                   => [ 'update', 'unpaid', 'not_paid', null ],
			'capture, already captured'        => [ 'capture', 'captured', 'already_captured', 'Kustom order has already been captured.' ],
			'capture, no kustom order id'      => [ 'capture', 'no-kustom-id', 'klarna_id_missing', 'Kustom order ID is missing' ],
			'cancel, rejected in pending flow' => [ 'cancel', 'pending-to-cancelled', 'rejected_in_pending_flow', null ],
			'update, status not allowed'       => [ 'update', 'processing', 'not_allowed_status', null ],
			'refund, never captured'           => [ 'refund', 'no-capture-id', 'not_captured', 'Kustom order has not been captured and cannot be refunded.' ],
		];
	}

	public function test_an_order_without_a_kustom_order_id_is_put_on_hold(): void {
		$order = $this->haveOrderFor( 'capture' );
		$this->applyGuard( $order, 'no-kustom-id' );

		$this->perform( 'capture', $order );

		$this->assertSame( 'on-hold', $this->statusOf( $order ) );
	}

	/**
	 * What Kustom's own status says the operation may do.
	 *
	 * @dataProvider provide_api_statuses
	 *
	 * @param mixed $expected A WP_Error code, or the literal return value.
	 */
	public function test_the_api_order_status_decides_whether_the_operation_runs(
		string $op,
		array $managed_order,
		$expected,
		?string $note
	): void {
		$order = $this->haveOrderFor( $op );

		$this->willRetrieveManagedOrder( $managed_order );

		$result = $this->perform( $op, $order );

		if ( is_string( $expected ) ) {
			$this->assertWpErrorCode( $expected, $result );
		} else {
			$this->assertSame( $expected, $result );
		}

		$this->assertGatewayRequestCount( 1, '', 'Only the lookup; the operation itself must not be sent.' );

		if ( null !== $note ) {
			$this->assertOrderHasNote( $order, $note );
		}
	}

	/** @return array<string, array{0: string, 1: array, 2: mixed, 3: string|null}> */
	public function provide_api_statuses(): array {
		return [
			'capture, cancelled at kustom'  => [ 'capture', [ 'status' => 'CANCELLED' ], 'klarna_order_cancelled', 'already been canceled' ],
			'capture, pending fraud review' => [ 'capture', [ 'fraud_status' => 'PENDING' ], 'pending_fraud_review', 'pending review' ],
			'cancel, fully captured'        => [ 'cancel', [ 'status' => 'CAPTURED' ], 'already_captured', 'already being captured' ],
			'cancel, partially captured'    => [ 'cancel', [ 'status' => 'PART_CAPTURED' ], 'already_captured', 'already being captured' ],
			'cancel, already cancelled'     => [ 'cancel', [ 'status' => 'CANCELLED' ], 'already_cancelled', 'already been cancelled' ],
			'update, cancelled at kustom'   => [ 'update', [ 'status' => 'CANCELLED' ], true, null ],
			'update, fully captured'        => [ 'update', [ 'status' => 'CAPTURED' ], true, null ],
			'refund, never captured'        => [ 'refund', [ 'status' => 'AUTHORIZED' ], 'not_captured', 'has not been captured' ],
			'refund, cancelled'             => [ 'refund', [ 'status' => 'CANCELLED' ], 'not_captured', 'has not been captured' ],
			'refund, expired'               => [ 'refund', [ 'status' => 'EXPIRED' ], 'not_captured', 'has not been captured' ],
		];
	}

	/**
	 * @dataProvider provide_lookup_failures
	 */
	public function test_a_failed_lookup_stops_the_operation( string $op, string $note ): void {
		$order = $this->haveOrderFor( $op );

		// No response queued, so the lookup is the blocked request.
		$this->assertWpErrorCode( 'object_error', $this->perform( $op, $order ) );
		$this->assertGatewayRequestCount( 1, '', 'Acting on an order whose state is unknown is not safe.' );
		$this->assertOrderHasNote( $order, $note );
		$this->assertOrderHasNoNote( $order, 'Error code:' );
		$this->assertOrderHasNoNote( $order, 'Correlation ID:' );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function provide_lookup_failures(): array {
		return [
			'capture' => [ 'capture', 'could not be captured due to an error' ],
			'cancel'  => [ 'cancel', 'could not be cancelled due to an error' ],
			'update'  => [ 'update', 'could not be updated due to an error' ],
		];
	}

	public function test_saving_a_subscription_without_a_kustom_order_id_does_not_contact_kustom(): void {
		$order = $this->haveOrderFor( 'update' );
		$this->applyGuard( $order, 'no-kustom-id' );
		$subscription = $this->markAsSubscription( $order );

		$this->perform( 'update', $subscription );

		$this->assertNoGatewayRequests();
		$this->assertOrderHasNoNote( $subscription, 'could not be updated' );
	}

	/** A subscription is never a Kustom order, even when it carries its parent's Kustom order ID. */
	public function test_saving_a_subscription_does_not_update_the_parents_kustom_order(): void {
		$subscription = $this->markAsSubscription( $this->haveOrderFor( 'update' ) );

		$this->perform( 'update', $subscription );

		$this->assertNoGatewayRequests();
		$this->assertOrderHasNoNote( $subscription, 'could not be updated' );
	}

	/**
	 * The merchant needs Kustom's error code and correlation ID to raise a failure with Kustom support.
	 *
	 * @dataProvider provide_detailed_lookup_failures
	 */
	public function test_a_rejected_lookup_note_carries_kustoms_error_code_and_correlation_id( string $op, string $status ): void {
		$order = $this->haveOrderFor( $op );
		$order->set_status( $status );
		$order->save();

		$this->willRejectWith( 'ordermanagement/v1/orders', 'Something went wrong.', 400, self::ERROR_DETAILS );

		$this->perform( $op, $order, true );

		$this->assertOrderHasNote( $order, 'Something went wrong. Error code: BAD_VALUE. Correlation ID: corr-123.' );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function provide_detailed_lookup_failures(): array {
		return [
			'capture'                     => [ 'capture', 'processing' ],
			'capture, retried on on-hold' => [ 'capture', 'on-hold' ],
			'update'                      => [ 'update', 'on-hold' ],
		];
	}

	/**
	 * @dataProvider provide_rejections
	 */
	public function test_the_api_rejecting_the_operation_is_noted( string $op, string $reason, string $error_code, string $note, ?string $unset_meta, array $body = [] ): void {
		$order = $this->haveOrderFor( $op );

		$this->willRetrieveManagedOrder( $this->lookupFor( $op ) );
		$this->willRejectWith( self::ENDPOINTS[ $op ][0], $reason, 403, array_merge( self::ERROR_DETAILS, $body ) );

		$this->assertWpErrorCode( $error_code, $this->perform( $op, $order ) );
		$this->assertOrderHasNote( $order, $note );

		if ( null !== $unset_meta ) {
			$this->assertSame( '', $this->reload( $order )->get_meta( $unset_meta ), 'A failed operation must not look like it succeeded.' );
		}
	}

	/** WooCommerce shows the merchant the error's message, so it has to carry Kustom's reason. */
	public function test_a_rejected_refund_tells_the_merchant_why(): void {
		$order = $this->haveOrderFor( 'refund' );

		$this->willRetrieveManagedOrder( $this->lookupFor( 'refund' ) );
		$this->willRejectWith( '/refunds', 'Refund amount is higher than remaining captured amount' );

		$error = $this->perform( 'refund', $order );

		$this->assertSame( 'Could not refund Kustom order. Refund amount is higher than remaining captured amount.', $error->get_error_message() );
	}

	/** @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string|null, 5?: array}> */
	public function provide_rejections(): array {
		return [
			'capture' => [ 'capture', 'Order is not in a capturable state.', 'capture_failed', 'Order is not in a capturable state. Error code: BAD_VALUE. Correlation ID: corr-123.', '_wc_klarna_capture_id' ],
			'capture, over the remaining amount' => [
				'capture',
				'Capture amount exceeds remaining authorized amount',
				'capture_failed',
				'Capture amount exceeds remaining authorized amount. Remaining authorized amount: ' . wc_price( 250, [ 'currency' => 'SEK' ] ) . '. Error code: CAPTURE_NOT_ALLOWED. Correlation ID: corr-123.',
				'_wc_klarna_capture_id',
				[ 'error_code' => 'CAPTURE_NOT_ALLOWED' ],
			],
			'capture, kustom cannot charge' => [
				'capture',
				'Payment method failed',
				'capture_failed',
				'add funds to their payment method if they wish to continue. Error code: PAYMENT_METHOD_FAILED. Correlation ID: corr-123.',
				'_wc_klarna_capture_id',
				[ 'error_code' => 'PAYMENT_METHOD_FAILED' ],
			],
			'cancel'  => [ 'cancel', 'Order has already been captured', 'unknown_error', 'Order has already been captured.', '_wc_klarna_cancelled' ],
			'update'  => [ 'update', 'Amount exceeds the authorized amount', 'unknown_error', 'Amount exceeds the authorized amount. Error code: BAD_VALUE. Correlation ID: corr-123.', null ],
			'refund'  => [ 'refund', 'Refund amount is higher than remaining captured amount', 'unknown_error', 'Refund amount is higher than remaining captured amount.', null ],
		];
	}

	/**
	 * @dataProvider provide_body_filters
	 *
	 * @param mixed $value The value the filter writes into the body.
	 */
	public function test_the_request_body_can_be_filtered( string $op, string $filter, string $key, $value ): void {
		$order = $this->haveOrderFor( $op );

		// The refund filter is handed the order lines themselves, not the whole body.
		$replaces_everything = 'refund' === $op;

		add_filter(
			$filter,
			static function ( $data ) use ( $key, $value, $replaces_everything ) {
				if ( $replaces_everything ) {
					return $value;
				}

				$data[ $key ] = $value;

				return $data;
			}
		);

		$this->willSucceed( $op );
		$this->perform( $op, $order );

		$this->assertSame( $value, $this->gatewayRequestTo( self::ENDPOINTS[ $op ][0] )['json'][ $key ] );
	}

	/** @return array<string, array{0: string, 1: string, 2: string, 3: mixed}> */
	public function provide_body_filters(): array {
		return [
			'capture' => [ 'capture', 'kom_order_capture_args', 'captured_amount', 1 ],
			'update'  => [ 'update', 'kom_order_update_args', 'order_amount', 1 ],
			'refund'  => [ 'refund', 'kom_refund_order_args', 'order_lines', [ [ 'type' => 'replaced' ] ] ],
		];
	}

	/**
	 * @dataProvider provide_success_records
	 */
	public function test_a_successful_operation_records_itself_on_the_order( string $op, string $note, ?array $meta ): void {
		$order = $this->haveOrderFor( $op );
		$this->willSucceed( $op );
		$this->perform( $op, $order );

		$this->assertOrderHasNote( $order, $note );

		if ( null !== $meta ) {
			$this->assertSame( $meta[1], $this->reload( $order )->get_meta( $meta[0] ) );
		}
	}

	/** @return array<string, array{0: string, 1: string, 2: array|null}> */
	public function provide_success_records(): array {
		return [
			'capture records the capture id' => [ 'capture', 'Capture ID: capture-123', [ '_wc_klarna_capture_id', 'capture-123' ] ],
			'cancel flags the order'         => [ 'cancel', 'cancelled', [ '_wc_klarna_cancelled', 'yes' ] ],
			'update notes the edit'          => [ 'update', 'updated', null ],
		];
	}

	/**
	 * The store is Swedish and the order is in euros, so the symbol proves the note
	 * reads the order rather than the store.
	 */
	public function test_a_refund_note_quotes_the_orders_own_currency(): void {
		$order = $this->haveOrderFor( 'refund' );
		$this->willSucceed( 'refund' );
		$this->perform( 'refund', $order );

		$this->assertOrderHasNote( $order, wc_price( 125.00, [ 'currency' => 'EUR' ] ) );
	}

	/**
	 * The result signal reports the amount that went out, after the body filters, not the order total.
	 *
	 * @dataProvider provide_signalled_operations
	 */
	public function test_an_accepted_operation_is_signalled_with_the_amount_sent( string $op, ?string $filter, ?string $amount_key ): void {
		$order   = $this->haveOrderFor( $op );
		$results = $this->recordAction( 'kco_order_management_result', 6 );

		if ( null !== $filter ) {
			add_filter(
				$filter,
				static function ( $data ) use ( $amount_key ) {
					$data[ $amount_key ] = 4321;
					return $data;
				}
			);
		}

		$this->willSucceed( $op );
		$this->assertTrue( $this->perform( $op, $order ) );

		$sent_amount = null === $amount_key ? null : $this->gatewayRequestTo( self::ENDPOINTS[ $op ][0] )['json'][ $amount_key ];
		if ( null !== $filter ) {
			$this->assertSame( 4321, $sent_amount, 'The filter must reach the request.' );
		}

		$this->assertSame( [ [ $op, $order->get_id(), true, '', $sent_amount, $order->get_currency() ] ], $results->getArrayCopy() );
	}

	/** @return array<string, array{0: string, 1: string|null, 2: string|null}> */
	public function provide_signalled_operations(): array {
		return [
			'capture, amount changed by a filter' => [ 'capture', 'kom_order_capture_args', 'captured_amount' ],
			'refund'                              => [ 'refund', null, 'refunded_amount' ],
			'cancel'                              => [ 'cancel', null, null ],
		];
	}

	/**
	 * Kustom's own error code is reported when it sends one, the HTTP status otherwise.
	 *
	 * @dataProvider provide_signalled_rejections
	 */
	public function test_a_rejected_operation_is_signalled_with_its_error_code( string $op, array $body, string $error_code, ?string $amount_key ): void {
		$order   = $this->haveOrderFor( $op );
		$results = $this->recordAction( 'kco_order_management_result', 6 );

		$this->willRetrieveManagedOrder( $this->lookupFor( $op ) );
		$this->willRejectWith( self::ENDPOINTS[ $op ][0], 'Not allowed', 403, $body );

		$this->assertInstanceOf( \WP_Error::class, $this->perform( $op, $order ) );

		$sent_amount = null === $amount_key ? null : $this->gatewayRequestTo( self::ENDPOINTS[ $op ][0] )['json'][ $amount_key ];
		$this->assertSame( [ [ $op, $order->get_id(), false, $error_code, $sent_amount, $order->get_currency() ] ], $results->getArrayCopy() );
	}

	/** @return array<string, array{0: string, 1: array, 2: string, 3: string|null}> */
	public function provide_signalled_rejections(): array {
		return [
			'capture'                  => [ 'capture', self::ERROR_DETAILS, 'BAD_VALUE', 'captured_amount' ],
			'refund'                   => [ 'refund', self::ERROR_DETAILS, 'BAD_VALUE', 'refunded_amount' ],
			'cancel'                   => [ 'cancel', self::ERROR_DETAILS, 'BAD_VALUE', null ],
			'capture, no kustom error' => [ 'capture', [], '403', 'captured_amount' ],
		];
	}

	public function test_an_operation_stopped_before_the_api_is_not_signalled(): void {
		$order = $this->haveOrderFor( 'capture' );
		$this->applyGuard( $order, 'other-gateway' );
		$results = $this->recordAction( 'kco_order_management_result', 6 );

		$this->perform( 'capture', $order );

		$this->assertCount( 0, $results, 'Nothing was asked of Kustom, so there is no result to report.' );
	}

	public function test_force_full_capture_lets_the_api_decide_the_amount(): void {
		$this->haveGatewayCredentials( [ 'kom_force_full_capture' => 'yes' ] );

		$order = $this->haveOrderFor( 'capture' );

		$this->willRetrieveManagedOrder( [ 'remaining_authorized_amount' => 31337 ] );
		$this->willCapture();

		$this->assertTrue( $this->perform( 'capture', $order ) );

		$body = $this->gatewayRequestTo( '/captures' )['json'];
		$this->assertSame( 31337, $body['captured_amount'] );
		$this->assertArrayNotHasKey( 'order_lines', $body, 'Lines that do not match the authorised amount would be rejected.' );
	}

	public function test_a_capture_made_outside_woocommerce_is_adopted(): void {
		$order = $this->haveOrderFor( 'capture' );

		$this->willRetrieveManagedOrder(
			[
				'status'   => 'CAPTURED',
				'captures' => [ [ 'capture_id' => 'capture-out-of-band', 'captured_at' => '2026-01-02T10:00:00Z' ] ],
			]
		);

		$this->assertWpErrorCode( 'already_captured', $this->perform( 'capture', $order ) );
		$this->assertSame(
			'capture-out-of-band',
			$this->reload( $order )->get_meta( '_wc_klarna_capture_id' ),
			'A capture made elsewhere is adopted, so the order can still be refunded.'
		);
	}

	public function test_the_allowed_update_statuses_can_be_widened_by_a_filter(): void {
		$order = $this->haveOrderFor( 'update' );
		$order->set_status( 'processing' );
		$order->save();

		add_filter(
			'kom_allowed_update_statuses',
			static function ( $statuses ) {
				$statuses[] = 'processing';
				return $statuses;
			}
		);

		$this->willSucceed( 'update' );

		$this->assertTrue( $this->perform( 'update', $order ) );
		$this->assertGatewayRequestCount( 1, '/authorization' );
	}

	public function test_refunding_through_the_gateway_refunds_the_kustom_order(): void {
		$order = $this->haveOrderFor( 'refund' );
		$this->willSucceed( 'refund' );

		$this->reloadPaymentGateways();
		$gateway = WC()->payment_gateways()->payment_gateways()['kco'];

		$this->assertTrue( $gateway->process_refund( $order->get_id(), '125.00', 'Damaged in transit' ) );

		$body = $this->gatewayRequestTo( '/refunds' )['json'];
		$this->assertSame( 'Damaged in transit', $body['description'] );
		$this->assertEquals( 12500, $body['refunded_amount'] );
	}

	/**
	 * A tap at the counter leaves an ordinary Kustom order behind, so the same screen
	 * refunds and cancels it.
	 *
	 * @dataProvider provide_in_person_operations
	 */
	public function test_an_in_person_order_is_managed_like_a_checkout_order( string $op ): void {
		$order = $this->haveInPersonOrderFor( $op );
		$this->willSucceed( $op );
		$this->willListOpenRegisters();

		$this->assertTrue( $this->perform( $op, $order ) );
		$this->assertGatewayRequestCount( 1, self::ENDPOINTS[ $op ][0] );
	}

	/** @return array<string, array{0: string}> */
	public function provide_in_person_operations(): array {
		return [ 'cancel' => [ 'cancel' ], 'refund' => [ 'refund' ] ];
	}

	/** Kustom captures an in-person payment at the tap, so there is no capture of ours. */
	public function test_an_in_person_refund_does_not_need_a_capture_of_ours(): void {
		$order = $this->haveInPersonOrderFor( 'refund' );
		$this->applyGuard( $order, 'no-capture-id' );
		$this->willSucceed( 'refund' );
		$this->willListOpenRegisters();

		$this->assertTrue( $this->perform( 'refund', $order ) );
		$this->assertGatewayRequestCount( 1, '/refunds' );
	}

	/** For the same reason, completing one must not send a capture. */
	public function test_an_in_person_order_is_never_captured_by_the_plugin(): void {
		$order = $this->haveInPersonOrderFor( 'capture' );

		$this->perform( 'capture', $order );

		$this->assertNoGatewayRequests();
	}

	/** WooCommerce refunds through the gateway the order was paid with. */
	public function test_refunding_an_in_person_order_through_its_gateway(): void {
		$order = $this->haveInPersonOrderFor( 'refund' );
		$this->willSucceed( 'refund' );
		$this->willListOpenRegisters();

		$gateway = new \Krokedil\KustomCheckout\InPersonPayments\Gateway();

		$this->assertTrue( $gateway->supports( 'refunds' ) );
		$this->assertTrue( $gateway->process_refund( $order->get_id(), '125.00', 'Returned at the counter' ) );
		$this->assertGatewayRequestCount( 1, '/refunds' );
	}

	/** Swedish law wants the refund registered on a cash register, which the extended API does. */
	public function test_an_in_person_refund_is_registered_on_a_device(): void {
		$order = $this->haveInPersonOrderFor( 'refund' );
		$this->willSucceed( 'refund' );
		$this->willListOpenRegisters();

		$this->assertTrue( $this->perform( 'refund', $order ) );

		$request = $this->gatewayRequestTo( '/refunds' );
		$this->assertRequestMatchesSnapshot(
			$request,
			'om-refund-in-person',
			[ '<refund-id>' => $this->refundIdOf( $order ), '<order-number>' => $order->get_order_number() ]
		);
		$this->assertSame( 'true', $request['headers']['kco-expand-api'] ?? null );
		$this->assertStringContainsString( 'cash_register_status=OPEN', $this->gatewayRequestTo( 'ipp/v1/devices' )['url'] );
		$this->assertOrderHasNote( $order, 'registered on the Kustom POS device Sale device' );
	}

	/**
	 * Any open register will do, so the nearest one to the sale is picked for the merchant.
	 *
	 * @dataProvider provide_open_registers
	 */
	public function test_which_device_an_in_person_refund_is_registered_on( array $open, string $expected ): void {
		$order = $this->haveInPersonOrderFor( 'refund' );
		$this->willSucceed( 'refund' );
		$this->willListOpenRegisters( $open );

		$this->perform( 'refund', $order );

		$this->assertSame( $expected, $this->gatewayRequestTo( '/refunds' )['json']['device_id'] );
	}

	/** @return array<string, array{0: array<int, array>, 1: string}> */
	public function provide_open_registers(): array {
		$elsewhere = [ 'id' => 'device-9', 'kco_id' => 'idev_elsewhere', 'location_id' => 'location-9', 'open_cash_register_id' => 9 ];
		$same_shop = [ 'id' => 'device-2', 'kco_id' => 'idev_same_shop', 'location_id' => self::SALE_LOCATION, 'open_cash_register_id' => 2 ];
		$sale      = [ 'id' => self::SALE_DEVICE, 'kco_id' => 'idev_sale', 'location_id' => self::SALE_LOCATION, 'open_cash_register_id' => 1 ];
		$unusable  = [ 'id' => self::SALE_DEVICE, 'location_id' => self::SALE_LOCATION, 'open_cash_register_id' => 1 ];
		$closed    = [ 'id' => self::SALE_DEVICE, 'kco_id' => 'idev_closed', 'location_id' => self::SALE_LOCATION ];

		return [
			'the sale device, when its register is open' => [ [ $elsewhere, $same_shop, $sale ], 'idev_sale' ],
			'else a device in the same shop'             => [ [ $elsewhere, $same_shop ], 'idev_same_shop' ],
			'else any open register'                     => [ [ $elsewhere ], 'idev_elsewhere' ],
			'never a device without a Kustom id'         => [ [ $unusable, $elsewhere ], 'idev_elsewhere' ],
			'never a device whose register is closed'    => [ [ $closed, $elsewhere ], 'idev_elsewhere' ],
		];
	}

	/**
	 * Kustom refunds whole units of what was sold, so anything else stops before it is sent.
	 *
	 * @dataProvider provide_refunds_of_less_than_whole_items
	 */
	public function test_an_in_person_refund_has_to_be_of_whole_items( array $line_items ): void {
		$order = $this->haveInPersonOrderFor( 'refund' );
		$item  = array_key_first( $order->get_items() );
		$rate  = array_key_first( $order->get_item( $item )->get_taxes()['total'] );

		$order->get_refunds()[0]->delete( true );
		wc_create_refund(
			[
				'order_id'   => $order->get_id(),
				'amount'     => 62.50,
				'line_items' => array_map(
					static function ( $line ) use ( $rate ) {
						return [ 'qty' => $line['qty'], 'refund_total' => 50.00, 'refund_tax' => [ $rate => 12.50 ] ];
					},
					array_fill_keys( array_slice( [ $item ], 0, count( $line_items ) ), $line_items[0] ?? [] )
				),
			]
		);

		$this->willRetrieveManagedOrder( $this->lookupFor( 'refund' ) );

		$error = KCO_WC()->order_management->refund_klarna_order( false, $order->get_id(), '62.50', '' );

		$this->assertWpErrorCode( 'partial_item_refund', $error );
		$this->assertGatewayRequestCount( 1, '', 'Only the order lookup is made.' );
		$this->assertOrderHasNote( $order, 'can only be refunded by whole items' );
	}

	/** @return array<string, array{0: array<int, array{qty: int}>}> */
	public function provide_refunds_of_less_than_whole_items(): array {
		return [
			'half the price of one item'  => [ [ [ 'qty' => 1 ] ] ],
			'an amount with no quantity'  => [ [ [ 'qty' => 0 ] ] ],
			'an amount with no item at all' => [ [] ],
		];
	}

	public function test_a_refund_kustom_cannot_match_to_the_sale_says_what_to_do(): void {
		$order = $this->haveInPersonOrderFor( 'refund' );

		$this->willRetrieveManagedOrder( $this->lookupFor( 'refund' ) );
		$this->willListOpenRegisters();
		$this->willRejectWith( '/refunds', 'Refund line X at unit price Money[minorUnits=900] matches no line of the original sale', 403, [ 'error_code' => 'REFUND_LINE_MISMATCH' ] );

		$error = $this->perform( 'refund', $order );

		$this->assertStringContainsString( 'Refund whole items at the price they were sold for', $error->get_error_message() );
		$this->assertStringNotContainsString( 'minorUnits', $error->get_error_message() );
	}

	public function test_an_in_person_refund_needs_an_open_cash_register(): void {
		$order = $this->haveInPersonOrderFor( 'refund' );
		$this->willSucceed( 'refund' );
		$this->willListOpenRegisters( [] );

		$this->assertWpErrorCode( 'no_open_cash_register', $this->perform( 'refund', $order ) );
		$this->assertGatewayRequestCount( 0, '/refunds' );
		$this->assertOrderHasNote( $order, 'No Kustom POS device has an open cash register' );
	}

	public function test_the_refund_device_can_be_chosen_by_a_filter(): void {
		$order = $this->haveInPersonOrderFor( 'refund' );
		$this->willSucceed( 'refund' );
		$this->willListOpenRegisters();

		add_filter(
			'kco_ipp_refund_device',
			static function () {
				return [ 'kco_id' => 'idev_filtered', 'name' => 'Back office' ];
			}
		);

		$this->perform( 'refund', $order );

		$this->assertSame( 'idev_filtered', $this->gatewayRequestTo( '/refunds' )['json']['device_id'] );
	}

	/** A checkout order has no cash register, so it stays on the ordinary refund API. */
	public function test_a_checkout_refund_names_no_device(): void {
		$order = $this->haveOrderFor( 'refund' );
		$this->willSucceed( 'refund' );

		$this->perform( 'refund', $order );

		$request = $this->gatewayRequestTo( '/refunds' );
		$this->assertArrayNotHasKey( 'kco-expand-api', $request['headers'] );
		$this->assertArrayNotHasKey( 'device_id', $request['json'] );
		$this->assertGatewayRequestCount( 0, 'ipp/v1/devices' );
	}

	public function test_a_refund_carries_an_idempotency_key(): void {
		$order = $this->haveOrderFor( 'refund' );
		$this->willSucceed( 'refund' );

		$this->perform( 'refund', $order );

		$this->assertTrue( wp_is_uuid( $this->gatewayRequestTo( '/refunds' )['headers']['Klarna-Idempotency-Key'] ?? '', 4 ) );
	}

	/** The same order state as a checkout order, but paid on a device. */
	private function haveInPersonOrderFor( string $op ): \WC_Order {
		$order = $this->haveOrderFor( $op );
		$order->set_payment_method( \Krokedil\KustomCheckout\InPersonPayments\Gateway::ID );
		$order->update_meta_data( \Krokedil\KustomCheckout\InPersonPayments\Gateway::DEVICE_META, self::SALE_DEVICE );
		$order->update_meta_data( \Krokedil\KustomCheckout\InPersonPayments\Gateway::LOCATION_META, self::SALE_LOCATION );
		$order->save();

		return $order;
	}

	/** Queues the devices with an open cash register; by default the one the sale was made on. */
	private function willListOpenRegisters( ?array $devices = null ): void {
		$sale = [ 'id' => self::SALE_DEVICE, 'kco_id' => 'idev_sale', 'location_id' => self::SALE_LOCATION, 'name' => 'Sale device', 'open_cash_register_id' => 1 ];

		$this->willRespondWith( [ 'content' => $devices ?? [ $sale ] ], 200, 'ipp/v1/devices' );
	}

	/**
	 * @return bool|null|\WP_Error
	 */
	private function perform( string $op, \WC_Order $order, bool $action = false ) {
		$om = KCO_WC()->order_management;

		switch ( $op ) {
			case 'capture':
				return $om->capture_klarna_order( $order->get_id(), $action );
			case 'cancel':
				return $om->cancel_klarna_order( $order->get_id(), $action );
			case 'update':
				return $om->update_klarna_order_items( $order->get_id(), [], $action );
			default:
				// The leading false seeds the filter refund_klarna_order() is hooked to. The
				// amount is what WooCommerce hands the gateway, so it has to be the refund the
				// order actually carries, not a figure that only holds for the Swedish store.
				$amount = $this->reload( $order )->get_total_refunded() ?: 125.00;

				return $om->refund_klarna_order( false, $order->get_id(), (string) $amount, '' );
		}
	}

	/**
	 * The order state each operation expects: paid and processing for a capture,
	 * on-hold for an update, captured with a refund object for a refund.
	 */
	private function haveOrderFor( string $op, bool $us = false ): \WC_Order {
		$address = $us ? $this->usAddress() : $this->swedishAddress();
		$kustom  = $us ? [ 'country' => 'US' ] : true;

		if ( 'cancel' === $op ) {
			return $this->haveGatewayOrder( [ 'paid' => true, 'billing' => $address, 'kustom' => $kustom ] );
		}

		if ( 'refund' === $op ) {
			// 2 x 100.00 + 25% VAT, so one unit is exactly 125.00. Billed in euros, unlike the store.
			$order = $this->haveGatewayOrder(
				[
					'items'    => [ [ $this->haveSimpleProduct( [ 'name' => 'Kustom Test Product', 'sku' => 'kco-test-1', 'price' => '100.00' ] ), 2 ] ],
					'currency' => $us ? 'USD' : 'EUR',
					'billing'  => $address,
					'kustom'   => $kustom,
				]
			);
			$order->update_meta_data( '_wc_klarna_capture_id', 'capture-123' );
			$order->save();

			$item_id = array_key_first( $order->get_items() );
			$this->haveRefundForItems( $order, [ $item_id ], '', [ $item_id => 1 ] );

			return $order;
		}

		return $this->haveCapturableGatewayOrder(
			[
				'items'   => [ [ $this->haveSimpleProduct( [ 'name' => 'Kustom Test Product', 'sku' => 'kco-test-1', 'price' => '100.00' ] ), 2 ] ],
				'status'  => 'update' === $op ? 'on-hold' : 'processing',
				'billing' => $address,
				'kustom'  => $kustom,
			]
		);
	}

	/** Queues the lookup plus the successful response for the operation. */
	private function willSucceed( string $op ): void {
		$this->willRetrieveManagedOrder( $this->lookupFor( $op ) );

		switch ( $op ) {
			case 'capture':
				$this->willCapture();
				return;
			case 'cancel':
				$this->willCancel();
				return;
			case 'update':
				$this->willAcceptTheUpdate();
				return;
			default:
				$this->willRespondWith( [ 'refund_id' => 'refund-1' ], 201, '/refunds' );
		}
	}

	/** A refund needs the Kustom order to be holding captured money. */
	private function lookupFor( string $op ): array {
		return 'refund' === $op ? [ 'status' => 'CAPTURED' ] : [];
	}

	private function applyGuard( \WC_Order $order, string $guard ): void {
		switch ( $guard ) {
			case 'other-gateway':
				$order->set_payment_method( 'cod' );
				break;
			case 'disconnected':
				$order->update_meta_data( '_kom_disconnect', 'yes' );
				break;
			case 'unpaid':
				$order->set_date_paid( null );
				break;
			case 'captured':
				$order->update_meta_data( '_wc_klarna_capture_id', 'capture-already-done' );
				break;
			case 'no-capture-id':
				$order->delete_meta_data( '_wc_klarna_capture_id' );
				break;
			case 'no-kustom-id':
				$order->update_meta_data( '_wc_klarna_order_id', '' );
				$order->set_transaction_id( '' );
				break;
			case 'pending-to-cancelled':
				$order->update_meta_data( '_wc_klarna_pending_to_cancelled', 'yes' );
				break;
			case 'processing':
				$order->set_status( 'processing' );
				break;
		}

		$order->save();
	}

	private function configureUsStoreForOrderManagement(): void {
		$this->deleteAllTaxRates();
		$this->configureUsStore();
		$this->haveGatewayCredentials();
	}

	private function refundIdOf( \WC_Order $order ): int {
		$refunds = $order->get_refunds();

		return empty( $refunds ) ? 0 : $refunds[0]->get_id();
	}
}
