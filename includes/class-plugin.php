<?php
/**
 * Plugin bootstrap.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads modules once WooCommerce is available.
 */
final class SellAI_Stock_Plugin {

	/**
	 * Whether the plugin has already been booted.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Entry point, hooked to plugins_loaded.
	 */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'notice_missing_woocommerce' ) );
			return;
		}

		$dir = SELLAI_STOCK_DIR . 'includes/';

		// Core (no UI): data layer and services, usable from integrations.
		require_once $dir . 'class-settings.php';
		require_once $dir . 'class-warehouses.php';
		require_once $dir . 'class-product-stock.php';
		require_once $dir . 'class-sync-service.php';
		require_once $dir . 'class-fields.php';
		require_once $dir . 'functions.php';

		// Store behaviour.
		require_once $dir . 'class-cart.php';
		require_once $dir . 'class-shipping.php';
		require_once $dir . 'class-orders.php';
		require_once $dir . 'class-frontend.php';
		require_once $dir . 'class-blocks.php';

		// Integrations.
		require_once $dir . 'class-rest-api.php';
		require_once $dir . 'class-wc-rest.php';
		require_once $dir . 'class-log.php';
		require_once $dir . 'class-csv.php';

		SellAI_Stock_Cart::init();
		SellAI_Stock_Shipping::init();
		SellAI_Stock_Orders::init();
		SellAI_Stock_Frontend::init();
		SellAI_Stock_Blocks::init();
		SellAI_Stock_REST_API::init();
		SellAI_Stock_WC_REST::init();
		SellAI_Stock_Log::init();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once $dir . 'class-cli.php';
			WP_CLI::add_command( 'sellai-stock', 'SellAI_Stock_CLI' );
		}

		if ( is_admin() ) {
			require_once $dir . 'class-admin.php';
			require_once $dir . 'class-admin-product.php';
			require_once $dir . 'class-admin-grid.php';
			require_once $dir . 'class-admin-csv.php';
			require_once $dir . 'class-admin-log.php';
			require_once $dir . 'class-admin-start.php';
			require_once $dir . 'class-admin-pro.php';
			SellAI_Stock_Admin::init();
			SellAI_Stock_Admin_Grid::init();
			SellAI_Stock_Admin_CSV::init();
			SellAI_Stock_Admin_Log::init();
			SellAI_Stock_Admin_Start::init();
			SellAI_Stock_Admin_Pro::init();
			SellAI_Stock_Admin_Product::init();
			add_action( 'admin_init', array( __CLASS__, 'upgrade' ) );
		}

		/**
		 * Fires when Sell.AI Stock is fully loaded. Integrations (ERP adapters, the Pro
		 * add-on etc.) should hook here.
		 */
		do_action( 'sellai_stock_loaded' );
	}

	/**
	 * One-time data upgrades after an update.
	 */
	public static function upgrade() {
		$version = (string) get_option( 'sellai_stock_db_version', '0' );
		if ( version_compare( $version, '1.4.2', '<' ) && SellAI_Stock_Warehouses::all() ) {
			// Before 1.4.2 deleting a warehouse left its stock on the products: clean it up.
			// Skipped while the registry is empty, so data is never wiped by a missing option.
			SellAI_Stock_Product_Stock::purge();
		}
		if ( SELLAI_STOCK_VERSION !== $version ) {
			SellAI_Stock_Log::install();
			update_option( 'sellai_stock_db_version', SELLAI_STOCK_VERSION );
		}
	}

	/**
	 * Activation: seed default options.
	 */
	public static function activate() {
		if ( false === get_option( 'sellai_stock_settings' ) ) {
			add_option( 'sellai_stock_settings', array() );
		}
		if ( false === get_option( 'sellai_stock_warehouses' ) ) {
			add_option( 'sellai_stock_warehouses', array() );
		}
	}

	/**
	 * Admin notice shown when WooCommerce is not active.
	 */
	public static function notice_missing_woocommerce() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Sell.AI Stock requires WooCommerce to be installed and active.', 'sell-ai-stock' ) . '</p></div>';
	}
}
