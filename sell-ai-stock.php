<?php
/**
 * Plugin Name:       Sell.AI Stock – Multi-Warehouse & Suppliers for WooCommerce
 * Plugin URI:        https://trysellai.com/magazyny-woocommerce
 * Description:       Multiple warehouses and suppliers for WooCommerce: separate stock and price per warehouse, customer warehouse choice, one shipping package per warehouse and an authenticated sync API for ERP systems, Baselinker and other integrations.
 * Version:           2.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            creatywniwsieci.pl
 * Author URI:        https://creatywniwsieci.pl/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sell-ai-stock
 * Domain Path:       /languages
 * WC requires at least: 7.6
 * WC tested up to:   11.2
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

define( 'SELLAI_STOCK_VERSION', '2.1.0' );
define( 'SELLAI_STOCK_FILE', __FILE__ );
define( 'SELLAI_STOCK_DIR', plugin_dir_path( __FILE__ ) );
define( 'SELLAI_STOCK_URL', plugin_dir_url( __FILE__ ) );

/*
 * WooCommerce feature compatibility:
 * - HPOS (custom order tables): the plugin only uses the WC_Order / WC_Order_Item APIs.
 * - Cart & Checkout blocks: supported through a Store API extension (class-blocks.php).
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

require_once SELLAI_STOCK_DIR . 'includes/class-plugin.php';

add_action( 'plugins_loaded', array( 'SellAI_Stock_Plugin', 'boot' ), 20 );

register_activation_hook( __FILE__, array( 'SellAI_Stock_Plugin', 'activate' ) );

register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( 'sellai_stock_webhooks_retry' );
		wp_clear_scheduled_hook( 'sellai_stock_pull_hourly' );
		wp_clear_scheduled_hook( 'sellai_stock_pull_tick' );
		wp_clear_scheduled_hook( 'sellai_stock_log_cleanup' );
	}
);
