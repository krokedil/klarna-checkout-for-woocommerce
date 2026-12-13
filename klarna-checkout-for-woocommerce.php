<?php // phpcs:ignore
/**
 * Plugin Name: Kustom Checkout for WooCommerce
 * Plugin URI: https://krokedil.com/kustom/
 * Description: Kustom Checkout payment gateway for WooCommerce.
 * Author: Kustom
 * Author URI: https://klarna.com/
 * Version: 2.25.1
 * Text Domain: klarna-checkout-for-woocommerce
 * Domain Path: /languages
 *
 * WC requires at least: 9.7.0
 * WC tested up to: 11.3.1
 *
 * Copyright (c) 2017-2026 Krokedil
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

use Krokedil\KustomCheckout\Blocks\BlockExtension;
use Krokedil\KustomCheckout\Compatibility;
use KrokedilKlarnaCheckoutDeps\Krokedil\Shipping\PickupPoints;
use KrokedilKlarnaCheckoutDeps\Krokedil\WooCommerce\KrokedilWooCommerce;
use Krokedil\KustomCheckout\Migrations\CredentialsMigration;
use Krokedil\KustomCheckout\InPersonPayments\InPersonPayments;
use Krokedil\KustomCheckout\OrderManagement\OrderManagement;
use Krokedil\KustomCheckout\ShippingAssistant\ShippingAssistant;
use Krokedil\KustomCheckout\Elements\Elements;
use Krokedil\KustomCheckout\Express\Express;
use Krokedil\KustomCheckout\Compatibility\YITHGiftCards;
use Krokedil\KustomCheckout\Admin\SetupChecks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Required minimums and constants
 */
define( 'KCO_WC_VERSION', '2.25.1' );
define( 'KCO_WC_MIN_PHP_VER', '5.6.0' );
define( 'KCO_WC_MIN_WC_VER', '3.9.0' );
define( 'KCO_WC_MAIN_FILE', __FILE__ );
define( 'KCO_WC_PLUGIN_PATH', untrailingslashit( plugin_dir_path( __FILE__ ) ) );
define( 'KCO_WC_PLUGIN_URL', untrailingslashit( plugin_dir_url( __FILE__ ) ) );

if ( ! class_exists( 'KCO' ) ) {
	/**
	 * Class KCO
	 */
	class KCO {

		/**
		 * The reference the *Singleton* instance of this class.
		 *
		 * @var KCO $instance
		 */
		private static $instance;

		/**
		 * Reference to API class.
		 *
		 * @var KCO_API $api
		 */
		public $api;

		/**
		 * Reference to merchant URLs class.
		 *
		 * @var KCO_Merchant_URLs $merchant_urls
		 */
		public $merchant_urls;

		/**
		 * Reference to order lines class.
		 *
		 * @var array $order_lines
		 */
		public $order_lines;

		/**
		 * Reference to credentials class.
		 *
		 * @var KCO_Credentials $credentials
		 */
		public $credentials;

		/**
		 * Reference to logging class.
		 *
		 * @var KCO_Logger $logger
		 */
		public $logger;

		/**
		 * Reference to the block extension class.
		 *
		 * @var BlockExtension $block_extension
		 */
		public $block_extension;

		/**
		 * Reference to order lines from order class.
		 *
		 * @var array $order_lines_from_order
		 */
		public $order_lines_from_order;

		/**
		 * The WooCommerce package from Krokedil.
		 *
		 * @var KrokedilWooCommerce
		 */
		public $krokedil = null;

		/**
		 * Reference to order management class.
		 *
		 * @var OrderManagement $order_management
		 */
		public $order_management;

		/**
		 * Reference to in-person payments class.
		 *
		 * @var InPersonPayments $in_person_payments
		 */
		public $in_person_payments;

		/**
		 * Reference to pickup points class.
		 *
		 * @var PickupPoints $pickup_points
		 */
		public $pickup_points;

		/**
		 * Reference to shipping assistant class.
		 *
		 * @var ShippingAssistant $shipping_assistant
		 */
		public $shipping_assistant;

		/**
		 * Reference to Elements class.
		 *
		 * @var Elements $elements
		 */
		public $elements;

		/**
		 * Kustom express buttons.
		 *
		 * @var Express $express
		 */
		public $express;

		/**
		 * Store setup checks.
		 *
		 * @var SetupChecks $setup_checks
		 */
		public $setup_checks;

		/**
		 * Reference to the credentials migration class.
		 *
		 * @var CredentialsMigration $credentials_migration
		 */
		public $credentials_migration;

		/**
		 * Returns the *Singleton* instance of this class.
		 *
		 * @return KCO The *Singleton* instance.
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		/**
		 * Private clone method to prevent cloning of the instance of the
		 * *Singleton* instance.
		 *
		 * @return void
		 */
		private function __clone() {
			wc_doing_it_wrong( __FUNCTION__, __( 'Nope', 'klarna-checkout-for-woocommerce' ), '1.0' );
		}

		/**
		 * Private unserialize method to prevent unserializing of the *Singleton*
		 * instance.
		 *
		 * @return void
		 */
		public function __wakeup() {
			wc_doing_it_wrong( __FUNCTION__, __( 'Nope', 'klarna-checkout-for-woocommerce' ), '1.0' );
		}

		/**
		 * Protected constructor to prevent creating a new instance of the
		 * *Singleton* via the `new` operator from outside of this class.
		 */
		protected function __construct() {
			add_action( 'plugins_loaded', array( $this, 'init' ) );

			// Add quantity button in woocommerce_order_review() function.
			add_filter( 'woocommerce_checkout_cart_item_quantity', array( $this, 'add_quantity_field' ), 10, 3 );
			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'plugin_action_links' ) );
		}

		/**
		 * Init the plugin after plugins_loaded so environment variables are set.
		 */
		public function init() {
			// Init the gateway itself.
			$this->init_gateways();

			// Declare HPOS compatibility.
			add_action(
				'before_woocommerce_init',
				function () {
					if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
						\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );

						// Declare compatibility with cart and checkout blocks. See https://developer.woocommerce.com/2023/11/06/faq-extending-cart-and-checkout-blocks.
						\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
					}
				}
			);
		}

		/**
		 * Adds plugin action links
		 *
		 * @param array $links Plugin action link before filtering.
		 *
		 * @return array Filtered links.
		 */
		public function plugin_action_links( $links ) {
			$setting_link = $this->get_setting_link();
			$support_link = add_query_arg( 'subsection', 'support', $setting_link );

			$plugin_links = array(
				'<a href="' . $setting_link . '">' . __( 'Settings', 'klarna-checkout-for-woocommerce' ) . '</a>',
				'<a href="' . $support_link . '">' . __( 'Support', 'klarna-checkout-for-woocommerce' ) . '</a>',
			);

			return array_merge( $plugin_links, $links );
		}

		/**
		 * Get setting link.
		 *
		 * @since 1.0.0
		 *
		 * @return string Setting link
		 */
		public function get_setting_link() {
			$section_slug = 'kco';

			$params = array(
				'page'    => 'wc-settings',
				'tab'     => 'checkout',
				'section' => $section_slug,
			);

			$admin_url = add_query_arg( $params, 'admin.php' );
			return $admin_url;
		}

		/**
		 * Initialize the gateway. Called very early - in the context of the plugins_loaded action
		 *
		 * @since 1.0.0
		 */
		public function init_gateways() {
			if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
				return;
			}

			// Include the autoloader from composer. If it fails, we'll just return and not load the plugin. But an admin notice will show to the merchant.
			if ( ! self::init_composer() ) {
				return;
			}

			// Classes.
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-ajax.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-api-callbacks.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-api.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-confirmation.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-credentials.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-fields.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-gateway.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-gdpr.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-logger.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-status.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-subscription.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-templates.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-settings-saved.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/class-kco-checkout.php';

			// Admin includes.
			if ( is_admin() ) {
				include_once KCO_WC_PLUGIN_PATH . '/classes/admin/class-kco-admin-notices.php';
				include_once KCO_WC_PLUGIN_PATH . '/classes/admin/class-wc-klarna-banners.php';
			}

			// Requests.
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/class-kco-request.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/checkout/post/class-kco-request-create-recurring.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/checkout/post/class-kco-request-create-hpp.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/checkout/post/class-kco-request-create.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/checkout/post/class-kco-request-update.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/checkout/post/class-kco-request-test-credentials.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/checkout/post/class-kco-request-update-confirmation.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/checkout/get/class-kco-request-retrieve.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/order-management/get/class-kco-request-get-order.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/order-management/patch/class-kco-request-set-merchant-reference.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/order-management/patch/class-kco-request-upsell-order.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/order-management/post/class-kco-request-acknowledge-order.php';

			// Helpers.
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-kco-merchant-urls.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-kco-request-cart.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-kco-request-countries.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-kco-request-merchant-data.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-kco-request-options.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-kco-request-order.php';
			include_once KCO_WC_PLUGIN_PATH . '/classes/requests/helpers/class-kco-request-shipping-options.php';

			// Includes.
			include_once KCO_WC_PLUGIN_PATH . '/includes/kco-functions.php';

			// Set class variables.
			// A store still on the old per-region settings is consolidated here, before
			// KCO_Credentials reads them.
			$this->credentials_migration = new CredentialsMigration();
			$this->credentials_migration->maybe_migrate();

			$this->credentials        = new KCO_Credentials();
			$this->merchant_urls      = new KCO_Merchant_URLs();
			$this->logger             = new KCO_Logger();
			$this->api                = new KCO_API();
			$this->krokedil           = new KrokedilWooCommerce(
				array(
					'slug'         => 'kco',
					'price_format' => 'minor',
				)
			);
			$this->order_management   = new OrderManagement();
			$this->pickup_points      = new PickupPoints();
			$this->shipping_assistant = new ShippingAssistant();
			$this->elements           = new Elements();
			$this->express            = new Express();
			$this->in_person_payments = new InPersonPayments();
			$this->setup_checks       = new SetupChecks();

			YITHGiftCards::init();

			load_plugin_textdomain( 'klarna-checkout-for-woocommerce', false, plugin_basename( __DIR__ ) . '/languages' );
			add_filter( 'woocommerce_payment_gateways', array( $this, 'add_gateways' ) );
			add_action( 'before_woocommerce_init', array( $this, 'declare_wc_compatibility' ) );

			// Load the autoloader.
			$autoloader_result = self::init_composer();
			if ( $autoloader_result ) {
				$this->block_extension = new BlockExtension();

				// Register compatibility with third-party plugins late, once every plugin has been loaded.
				add_action( 'plugins_loaded', array( Compatibility::class, 'register' ), 99 );
			}
		}

		/**
		 * Add the gateways to WooCommerce
		 *
		 * @param  array $methods Payment methods.
		 *
		 * @return array $methods Payment methods.
		 * @since  1.0.0
		 */
		public function add_gateways( $methods ) {
			$methods[] = 'KCO_Gateway';

			return $methods;
		}

		/**
		 * Declare compatibility with WooCommerce features.
		 *
		 * @return void
		 */
		public function declare_wc_compatibility() {
			// Declare HPOS compatibility.
			if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			}
		}

		/**
		 * Filters cart item quantity output.
		 *
		 * @param string $output HTML output.
		 * @param array  $cart_item Cart item.
		 * @param string $cart_item_key Cart item key.
		 *
		 * @return string $output
		 */
		public function add_quantity_field( $output, $cart_item, $cart_item_key ) {
			$settings    = get_option( 'woocommerce_kco_settings' );
			$show_fields = isset( $settings['quantity_fields'] ) ? $settings['quantity_fields'] : 'yes';
			if ( 'yes' !== $show_fields ) {
				return $output;
			}

			if ( 'kco' === WC()->session->get( 'chosen_payment_method' ) ) {
				foreach ( WC()->cart->get_cart() as $cart_key => $cart_value ) {
					if ( $cart_key === $cart_item_key ) {
						$_product = $cart_item['data'];

						if ( $_product->is_sold_individually() ) {
							$return_value = sprintf( '1 <input type="hidden" name="cart[%s][qty]" value="1" />', $cart_key );
						} else {
							$return_value = woocommerce_quantity_input(
								array(
									'input_name'  => 'cart[' . $cart_key . '][qty]',
									'input_value' => $cart_item['quantity'],
									'max_value'   => $_product->backorders_allowed() ? '' : $_product->get_stock_quantity(),
									'min_value'   => '1',
								),
								$_product,
								false
							);
						}

						$output = $return_value;
					}
				}
			}

			return $output;
		}

		/**
		 * Initialize composers autoloader. If it does not exist, bail and show an error.
		 *
		 * @return mixed
		 */
		private static function init_composer() {
			$autoloader              = KCO_WC_PLUGIN_PATH . '/vendor/autoload.php';
			$autoloader_dependencies = KCO_WC_PLUGIN_PATH . '/dependencies/autoload.php';

			if ( ! is_readable( $autoloader ) || ! is_readable( $autoloader_dependencies ) ) {
				self::missing_autoloader();
				return false;
			}

			$autoloader_result              = require $autoloader;
			$autoloader_dependencies_result = require $autoloader_dependencies;

			if ( ! $autoloader_result || ! $autoloader_dependencies_result ) {
				return false;
			}

			return true;
		}

		/**
		 * Print error message for missing autoloader.
		 *
		 * @return void
		 */
		private static function missing_autoloader() {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( // phpcs:ignore
					esc_html__( 'Your installation of Kustom Checkout for WooCommerce is not complete. If you installed this plugin directly from Github please refer to the README.DEV.md file in the plugin.', 'klarna-checkout-for-woocommerce' )
				);
			}

			add_action(
				'admin_notices',
				function () {
					?>
						<div class="notice notice-error">
							<p>
								<?php echo esc_html__( 'Your installation of Kustom Checkout for WooCommerce is not complete. If you installed this plugin directly from Github please refer to the README.DEV.md file in the plugin.', 'klarna-checkout-for-woocommerce' ); ?>
							</p>
						</div>
					<?php
				}
			);
		}
	}
	KCO::get_instance();
}

/**
 * Main instance KCO WooCommerce.
 *
 * Returns the main instance of KCO.
 *
 * @return KCO
 */
function KCO_WC() { // phpcs:ignore
	return KCO::get_instance();
}
