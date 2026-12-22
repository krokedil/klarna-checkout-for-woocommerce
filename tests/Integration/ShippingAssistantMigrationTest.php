<?php

declare(strict_types=1);

namespace Tests\Integration;

use Krokedil\KustomCheckout\Migrations\ShippingAssistantMigration;
use Krokedil\KustomCheckout\ShippingAssistant\Settings;
use Tests\Support\IntegrationTestCase;

/**
 * Decides once, on update, whether the built-in Kustom Shipping Assistant is enabled. Enabling it
 * removes shipping from the Kustom order, so only a store that really used the standalone plugin
 * may get it.
 *
 * @covers \Krokedil\KustomCheckout\Migrations\ShippingAssistantMigration
 */
class ShippingAssistantMigrationTest extends IntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();

		delete_option( ShippingAssistantMigration::NOTICE_OPTION );
		$this->setGatewaySettings( [ 'enabled' => 'yes' ] );
	}

	/**
	 * @dataProvider provide_stores
	 */
	public function test_ksa_is_only_enabled_for_stores_that_used_the_standalone_plugin( string $zone_method, bool $standalone_active, bool $tms_order, string $expected ): void {
		if ( 'none' !== $zone_method ) {
			$this->haveKsaZoneMethod( 'enabled' === $zone_method );
		}

		if ( $tms_order ) {
			$order = $this->haveOrder();
			$order->update_meta_data( '_kco_kss_data', '{"id":"tms-option"}' );
			$order->save();
		}

		$this->migration( $standalone_active )->maybe_migrate();

		$this->assertSame( $expected, get_option( 'woocommerce_kco_settings' )['ksa_enabled'] );
		$this->assertSame( 'yes' === $expected ? 'yes' : false, get_option( ShippingAssistantMigration::NOTICE_OPTION ), 'The notice is due exactly when KSA was turned on.' );
	}

	public function provide_stores(): array {
		return [
			'standalone plugin active'                      => [ 'enabled', true, false, 'yes' ],
			'standalone deactivated, earlier TMS orders'    => [ 'enabled', false, true, 'yes' ],
			'leftover zone method, no standalone, no TMS'   => [ 'enabled', false, false, 'no' ],
			'zone method disabled, standalone active'       => [ 'disabled', true, true, 'no' ],
			'no zone method, standalone active'             => [ 'none', true, true, 'no' ],
		];
	}

	public function test_a_saved_setting_is_left_alone(): void {
		$this->setGatewaySettings( [ 'ksa_enabled' => 'no' ] );
		$this->haveKsaZoneMethod( true );

		$this->migration( true )->maybe_migrate();

		$this->assertSame( 'no', get_option( 'woocommerce_kco_settings' )['ksa_enabled'] );
		$this->assertFalse( get_option( ShippingAssistantMigration::NOTICE_OPTION ) );
	}

	public function test_a_store_that_never_saved_its_settings_stays_opt_in(): void {
		delete_option( 'woocommerce_kco_settings' );
		$this->haveKsaZoneMethod( true );

		$this->migration( true )->maybe_migrate();

		$this->assertFalse( get_option( 'woocommerce_kco_settings' ) );
		$this->assertSame( 'no', Settings::get_enabled_default() );
	}

	/** Adds a KSA shipping method to a new zone, enabled or not. */
	private function haveKsaZoneMethod( bool $enabled ): void {
		global $wpdb;

		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'KSA zone' );
		$zone->add_location( 'NO', 'country' );
		$zone->save();
		$zone->add_shipping_method( 'flat_rate' );
		$instance_id = $zone->add_shipping_method( 'klarna_kss' );

		if ( ! $enabled ) {
			$wpdb->update( "{$wpdb->prefix}woocommerce_shipping_zone_methods", [ 'is_enabled' => 0 ], [ 'instance_id' => $instance_id ] );
		}

		$this->resetShippingCaches();
	}

	/** The migration, with whether the standalone plugin is active stubbed. */
	private function migration( bool $standalone_active ): ShippingAssistantMigration {
		return new class( $standalone_active ) extends ShippingAssistantMigration {
			private $standalone_active;

			public function __construct( bool $standalone_active ) {
				$this->standalone_active = $standalone_active;
			}

			protected function is_standalone_plugin_active() {
				return $this->standalone_active;
			}
		};
	}
}
