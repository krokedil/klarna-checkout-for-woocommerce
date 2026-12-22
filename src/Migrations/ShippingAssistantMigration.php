<?php

namespace Krokedil\KustomCheckout\Migrations;

use Krokedil\KustomCheckout\Utility\SettingsUtility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ShippingAssistantMigration class.
 *
 * Enables the built-in Kustom Shipping Assistant after migration for stores that used the standalone plugin.
 */
class ShippingAssistantMigration {

	/**
	 * Option set to 'yes' when the admin notice about the automatic enabling is due, and absent otherwise.
	 *
	 * @var string
	 */
	public const NOTICE_OPTION = 'kco_ksa_auto_enabled_notice';

	/**
	 * Class constructor.
	 */
	public function __construct() {
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_notice_style' ) );
		add_action( 'woocommerce_update_options_checkout_kco', array( $this, 'clear_notice' ) );
	}

	/**
	 * Runs the migration unless the store has already saved a value for the setting.
	 *
	 * @return void
	 */
	public function maybe_migrate() {
		$settings = get_option( 'woocommerce_kco_settings', array() );

		// A store that never saved its settings cannot have taken Kustom Checkout into use, so it stays opt-in.
		if ( empty( $settings ) || ! is_array( $settings ) || isset( $settings['ksa_enabled'] ) ) {
			return;
		}

		$enable                  = $this->was_in_use();
		$settings['ksa_enabled'] = wc_bool_to_string( $enable );
		update_option( 'woocommerce_kco_settings', $settings );
		SettingsUtility::flush();

		if ( $enable ) {
			update_option( self::NOTICE_OPTION, 'yes' );
		}
	}

	/**
	 * Whether the store was using Kustom Shipping Assistant before the built-in version took over.
	 *
	 * @return bool
	 */
	public function was_in_use() {
		if ( ! $this->has_enabled_shipping_method() ) {
			return false;
		}

		return $this->is_standalone_plugin_active() || $this->has_orders_with_tms_shipping();
	}

	/**
	 * Whether the standalone Kustom Shipping Assistant plugin is active. Every active plugin is loaded by init.
	 *
	 * @return bool
	 */
	protected function is_standalone_plugin_active() {
		return class_exists( 'Klarna_Shipping_Service_For_WooCommerce' );
	}

	/**
	 * Whether any shipping zone, including "Rest of the world", has the KSA shipping method enabled.
	 *
	 * @return bool
	 */
	private function has_enabled_shipping_method() {
		$zone_ids = array_merge( array( 0 ), array_keys( \WC_Shipping_Zones::get_zones() ) );

		foreach ( $zone_ids as $zone_id ) {
			$zone = \WC_Shipping_Zones::get_zone( $zone_id );
			if ( ! $zone ) {
				continue;
			}

			foreach ( $zone->get_shipping_methods( true ) as $method ) {
				if ( 'klarna_kss' === $method->id ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether any order has shipping details from a TMS, which both the standalone plugin and the
	 * built-in version only save when the TMS actually provided the shipping.
	 *
	 * Covers stores that already deactivated the standalone plugin on an earlier version.
	 *
	 * @return bool
	 */
	private function has_orders_with_tms_shipping() {
		$order_ids = wc_get_orders(
			array(
				'limit'        => 1,
				'return'       => 'ids',
				'type'         => 'shop_order',
				// The meta_key shorthand, since the posts order store does not support meta_query.
				'meta_key'     => '_kco_kss_data', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Runs once per store.
				'meta_compare' => 'EXISTS',
			)
		);

		return ! empty( $order_ids );
	}

	/**
	 * Loads WooCommerce's notice stylesheet, which positions the dismiss link.
	 *
	 * @return void
	 */
	public function enqueue_notice_style() {
		if ( ! $this->should_show_notice() || ! defined( 'WC_PLUGIN_FILE' ) ) {
			return;
		}

		wp_enqueue_style( 'woocommerce-activation', plugins_url( '/assets/css/activation.css', WC_PLUGIN_FILE ), array(), WC_VERSION );
	}

	/**
	 * Whether the notice is due and the current user should see it.
	 *
	 * @return bool
	 */
	private function should_show_notice() {
		return get_option( self::NOTICE_OPTION )
			&& ! $this->is_standalone_plugin_active()
			&& current_user_can( 'manage_woocommerce' )
			&& ! get_user_meta( get_current_user_id(), 'dismissed_kco_ksa_auto_enabled_notice', true );
	}

	/**
	 * Renders the admin notice saying that Kustom Shipping Assistant was enabled automatically.
	 *
	 * @return void
	 */
	public function render_notice() {
		if ( ! $this->should_show_notice() ) {
			return;
		}

		$dismiss_url  = wp_nonce_url( add_query_arg( 'wc-hide-notice', 'kco_ksa_auto_enabled' ), 'woocommerce_hide_notices_nonce', '_wc_notice_nonce' );
		$settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=kco' );
		?>
		<div class="kco-message notice woocommerce-message notice-warning">
			<a class="woocommerce-message-close notice-dismiss" href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Dismiss', 'woocommerce' ); ?></a>
			<p><strong><?php esc_html_e( 'Kustom Shipping Assistant has been enabled automatically in Kustom Checkout.', 'klarna-checkout-for-woocommerce' ); ?></strong></p>
			<p><?php esc_html_e( 'Your store was using the separate Kustom Shipping Assistant plugin, which is now built into Kustom Checkout. While it is enabled, shipping is not sent to Kustom as part of the order. The shipping options and their prices come from the shipping integration (TMS) set up in your Kustom account instead.', 'klarna-checkout-for-woocommerce' ); ?></p>
			<p><?php esc_html_e( 'If you do not have a shipping integration set up in Kustom, turn off "Enable Kustom Shipping Assistant", or orders will be placed without shipping.', 'klarna-checkout-for-woocommerce' ); ?></p>
			<p><a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Go to the Kustom Checkout settings', 'klarna-checkout-for-woocommerce' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Clears the notice when the settings are saved, since the merchant has then made their own choice.
	 *
	 * @return void
	 */
	public function clear_notice() {
		if ( get_option( self::NOTICE_OPTION ) ) {
			delete_option( self::NOTICE_OPTION );
		}
	}
}
