<?php

declare(strict_types=1);

namespace Tests\Integration;

use Krokedil\KustomCheckout\OrderManagement\PendingOrders;
use Tests\Support\IntegrationTestCase;

/**
 * The out-of-band fraud resolution flow: Kustom calls back once it has finished
 * reviewing an order it first answered PENDING for.
 *
 * @covers \Krokedil\KustomCheckout\OrderManagement\PendingOrders::notification_listener
 */
class PendingOrdersTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	/** @var array<int, array> Every mail wp_mail() was asked to send, in order. */
	private $sentMail = [];

	protected function setUp(): void {
		parent::setUp();

		add_filter( 'pre_wp_mail', [ $this, 'recordMail' ], 10, 2 );
	}

	/**
	 * The `pre_wp_mail` callback; public so WordPress can call it. wp-browser's mock
	 * PHPMailer never resets between tests and stores a quoted-printable body.
	 *
	 * @param null|bool $short_circuit Whether sending has already been handled.
	 * @param array     $attributes    to / subject / message / headers / attachments.
	 */
	public function recordMail( $short_circuit, $attributes ): bool {
		$this->sentMail[] = $attributes;

		return true;
	}

	/**
	 * What Kustom's finished fraud verdict does to the order.
	 *
	 * @dataProvider provide_verdicts
	 */
	public function test_the_fraud_verdict_resolves_the_order( string $fraud_status, string $status, bool $paid, ?string $note ): void {
		$order = $this->havePendingGatewayOrder();

		$this->willRetrieveManagedOrder( [ 'fraud_status' => $fraud_status ] );

		PendingOrders::notification_listener( 'kustom-order-123' );

		$reloaded = $this->reload( $order );

		$this->assertSame( $status, $reloaded->get_status() );
		$this->assertSame( $paid, null !== $reloaded->get_date_paid() );
		$this->assertGatewayRequestCount( 1, '', 'The verdict is read; nothing else is sent.' );

		if ( null !== $note ) {
			$this->assertOrderHasNote( $order, $note );
		}
	}

	/** @return array<string, array{0: string, 1: string, 2: bool, 3: string|null}> */
	public function provide_verdicts(): array {
		return [
			'accepted'                  => [ 'ACCEPTED', 'processing', true, 'accepted' ],
			'refused outright'          => [ 'REJECTED', 'cancelled', false, 'rejected' ],
			'held back by Kustom fraud' => [ 'STOPPED', 'cancelled', false, 'rejected' ],
			'still undecided'           => [ 'PENDING', 'on-hold', false, null ],
		];
	}

	public function test_an_accepted_order_records_the_kustom_reference(): void {
		$order = $this->havePendingGatewayOrder();
		$order->set_transaction_id( '' );
		$order->save();

		$this->willRetrieveManagedOrder( [ 'fraud_status' => 'ACCEPTED' ] );

		PendingOrders::notification_listener( 'kustom-order-123' );

		$this->assertSame( 'kustom-order-123', $this->reload( $order )->get_transaction_id() );
	}

	/**
	 * @dataProvider provide_untouchable_orders
	 */
	public function test_an_order_the_notification_cannot_resolve_is_left_alone( string $scenario, int $requests ): void {
		$order = 'no-orders' === $scenario ? null : $this->havePendingGatewayOrder( [ 'paid' => 'paid' === $scenario ] );

		if ( 'lookup-failed' !== $scenario && null !== $order ) {
			$this->willRetrieveManagedOrder( [ 'fraud_status' => 'REJECTED' ] );
		}

		PendingOrders::notification_listener( 'no-orders' === $scenario ? 'kustom-order-nobody-has' : 'kustom-order-123' );

		if ( null !== $order ) {
			$this->assertSame( 'on-hold', $this->statusOf( $order ) );
		}

		$this->assertSame( [], $this->sentMail, 'Nothing was resolved, so nobody is told anything.' );
		$this->assertGatewayRequestCount( $requests );
	}

	/** @return array<string, array{0: string, 1: int}> */
	public function provide_untouchable_orders(): array {
		return [
			// The lookup happens before the paid guard, so a replay still costs a round trip.
			'the order already paid'  => [ 'paid', 1 ],
			'the kustom lookup failed' => [ 'lookup-failed', 1 ],
			'the store has no orders' => [ 'no-orders', 0 ],
		];
	}

	public function test_a_held_confirmation_lock_stops_the_notification(): void {
		$order = $this->havePendingGatewayOrder();
		$this->assertTrue( \KCO_Confirmation::lock_kco_confirmation( 'kustom-order-123', $order->get_id() ), 'The confirmation or push holds the lock.' );

		PendingOrders::notification_listener( 'kustom-order-123' );

		$this->assertNoGatewayRequests( 'A second request must not resolve the order while another one does.' );
		$this->assertSame( 'on-hold', $this->statusOf( $order ) );
	}

	public function test_a_finished_notification_releases_the_lock(): void {
		$order = $this->havePendingGatewayOrder();
		$this->willRetrieveManagedOrder( [ 'fraud_status' => 'ACCEPTED' ] );

		PendingOrders::notification_listener( 'kustom-order-123' );

		$this->assertTrue( \KCO_Confirmation::lock_kco_confirmation( 'kustom-order-123', $order->get_id() ), 'The lock is released afterwards.' );
	}

	/**
	 * An order signalled PENDING at checkout is signalled again with its final verdict, but never twice with one.
	 *
	 * @dataProvider provide_signalled_verdicts
	 */
	public function test_the_final_verdict_is_signalled_once( string $fraud_status, bool $signalled ): void {
		$order = $this->havePendingGatewayOrder();
		$order->update_meta_data( '_kco_signalled_fraud_status', 'kustom-order-123:PENDING' );
		$order->save();
		$confirmed = $this->recordAction( 'kco_order_confirmed', 4 );

		$this->willRetrieveManagedOrder( [ 'fraud_status' => $fraud_status ] );

		PendingOrders::notification_listener( 'kustom-order-123' );

		$expected = $signalled ? [ [ $order->get_id(), 'kustom-order-123', $fraud_status, '' ] ] : [];
		$this->assertSame( $expected, $confirmed->getArrayCopy() );
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public function provide_signalled_verdicts(): array {
		return [
			'accepted after review' => [ 'ACCEPTED', true ],
			'rejected after review' => [ 'REJECTED', true ],
			'still under review'    => [ 'PENDING', false ],
		];
	}

	public function test_a_refused_order_emails_the_admin(): void {
		update_option( 'admin_email', 'shop-admin@example.com' );

		$this->havePendingGatewayOrder();

		// Distinct from the order's own id, so only the reference Kustom answered with can pass.
		$this->willRetrieveManagedOrder( [ 'fraud_status' => 'REJECTED', 'order_id' => 'kustom-ref-from-om' ] );

		PendingOrders::notification_listener( 'kustom-order-123' );

		$this->assertNotEmpty( $this->sentMail, 'A refusal nobody reads is a shipped fraud order.' );
		$this->assertSame( 'shop-admin@example.com', $this->sentMail[0]['to'] );
		$this->assertStringContainsString( 'do not ship this order', $this->sentMail[0]['message'] );
		$this->assertStringContainsString( 'kustom-ref-from-om', $this->sentMail[0]['message'] );
	}

	/**
	 * The verdict has to reach an order whose type the customer never sees. The type is
	 * registered in tests/_mu-plugins/07-kustom-hidden-order-type.php.
	 */
	public function test_resolves_an_order_of_a_type_hidden_from_customers(): void {
		$order = new \KCO_Tests_Hidden_Order();
		// Needs a real line item: without one needs_processing() is false, payment_complete()
		// lands on 'completed' rather than 'processing', and that fires the capture.
		$order->add_product( $this->haveSimpleProduct( [ 'price' => '100.00' ] ), 1 );
		$order->set_status( 'on-hold' );
		$order->calculate_totals( true );
		$this->markAsGatewayOrder( $order, 'kustom-order-hidden-789' );

		// Guards the fixture itself: a plain shop_order here would pass whatever the lookup does.
		$this->assertNotContains( $order->get_type(), wc_get_order_types( 'view-orders' ) );

		$this->willRetrieveManagedOrder( [ 'fraud_status' => 'ACCEPTED' ] );

		PendingOrders::notification_listener( 'kustom-order-hidden-789' );

		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}

	private function havePendingGatewayOrder( array $args = [] ): \WC_Order {
		return $this->haveGatewayOrder( array_merge( [ 'status' => 'on-hold' ], $args ) );
	}
}
