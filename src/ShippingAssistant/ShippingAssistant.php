<?php
namespace Krokedil\KustomCheckout\ShippingAssistant;

use Krokedil\KustomCheckout\Migrations\ShippingAssistantMigration;
use Krokedil\KustomCheckout\ShippingAssistant\API\ApiRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kustom Shipping Assistant class.
 *
 * The main class responsible for initializing the Shipping Assistant module, which lets a TMS
 * (transport management system) control shipping methods and pricing inside the Kustom iframe.
 */
class ShippingAssistant {

	/**
	 * Kustom Shipping Assistant settings.
	 *
	 * @var Settings $settings
	 */
	public $settings;

	/**
	 * Decides whether the module is enabled for a store updating from a version without it.
	 *
	 * @var ShippingAssistantMigration
	 */
	public $migration;

	/**
	 * The API registry instance. Only set when the module is enabled.
	 *
	 * @var ApiRegistry|null
	 */
	protected $api_registry;

	/**
	 * The service that decides whether WooCommerce's shipping address gate applies. Only set when the module is enabled.
	 *
	 * @var ShippingCostRequiresAddress|null
	 */
	private $shipping_cost_requires_address;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->init();
	}

	/**
	 * Init the module at plugins_loaded.
	 */
	public function init() {

		// Runs before init_modules() reads the setting, and also while the standalone plugin is still active,
		// so the decision is made from what the store used before the update.
		$this->migration = new ShippingAssistantMigration();
		add_action( 'init', array( $this->migration, 'maybe_migrate' ), 9 );

		// If the standalone Kustom Shipping Assistant plugin is active, do nothing.
		if ( class_exists( 'Klarna_Shipping_Service_For_WooCommerce' ) ) {

			add_action(
				'admin_notices',
				function () {
					?>
					<div class="notice notice-warning">
							<p><strong><?php esc_html_e( 'Kustom Shipping Assistant is now included in Kustom Checkout for WooCommerce.', 'klarna-checkout-for-woocommerce' ); ?></strong></p>
							<p>
								<?php esc_html_e( 'Please deactivate the separate Kustom Shipping Assistant plugin. The built-in version takes over automatically and keeps your shipping zones and settings.', 'klarna-checkout-for-woocommerce' ); ?>
								<a href="<?php echo esc_url( 'https://docs.krokedil.com/kustom-checkout-for-woocommerce/setup-and-configuration/kustom-shipping-assistant/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read more', 'klarna-checkout-for-woocommerce' ); ?></a>
							</p>
					</div>
					<?php
				}
			);

			return;
		}

		// The shipping method and its settings are always registered, so shipping zones stay visible and
		// editable regardless of the toggle below. The method itself stays inert (see ShippingMethod::is_available())
		// unless a checkout session has actually enabled it.
		add_filter( 'woocommerce_shipping_methods', array( $this, 'add_shipping_method' ) );
		$this->settings = new Settings();

		// Deferred to init: reading the settings translates the gateway field defaults, which WP forbids this early.
		add_action( 'init', array( $this, 'init_modules' ) );
	}

	/**
	 * Register the module's hooks at init, unless it is disabled.
	 *
	 * @return void
	 */
	public function init_modules() {
		if ( ! Settings::is_enabled() ) {
			return;
		}

		new CartPage();
		new CartItemAttributes();
		new RequestModifier();
		new FreeOrders();
		new CompareTotals();
		new Checkout();
		new MerchantUrls();

		$this->shipping_cost_requires_address = new ShippingCostRequiresAddress();
		add_filter( 'option_woocommerce_shipping_cost_requires_address', array( $this->shipping_cost_requires_address, 'maybe_disable' ) );

		$this->api_registry = new ApiRegistry();
	}

	/**
	 * Get the instance of the shipping cost requires address service.
	 *
	 * Exposed so the filter above can be removed with remove_filter() without
	 * having to drop every other callback on the option.
	 *
	 * @return ShippingCostRequiresAddress|null
	 */
	public function shipping_cost_requires_address() {
		return $this->shipping_cost_requires_address;
	}

	/**
	 * Register the Kustom Shipping Assistant shipping method.
	 *
	 * @param array $methods WooCommerce shipping methods.
	 * @return array
	 */
	public function add_shipping_method( $methods ) {
		$methods['klarna_kss'] = ShippingMethod::class;
		return $methods;
	}

	/**
	 * Get the instance of the API registry class.
	 *
	 * @return ApiRegistry|null
	 */
	public function api_registry() {
		return $this->api_registry;
	}
}
