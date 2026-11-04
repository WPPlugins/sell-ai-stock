<?php
/**
 * Script registration for the Cart & Checkout blocks.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

/**
 * Block integration: loads assets/js/blocks.js inside the cart and checkout blocks.
 */
final class SellAI_Stock_Blocks_Integration implements IntegrationInterface {

	/**
	 * Integration name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'sell-ai-stock';
	}

	/**
	 * Register scripts and styles.
	 */
	public function initialize() {
		$file = SELLAI_STOCK_DIR . 'assets/js/blocks.js';
		wp_register_script(
			'sellai-stock-blocks',
			SELLAI_STOCK_URL . 'assets/js/blocks.js',
			array( 'wp-plugins', 'wp-element', 'wp-data', 'wp-html-entities', 'wc-settings', 'wc-blocks-checkout' ),
			SELLAI_STOCK_VERSION . '.' . ( file_exists( $file ) ? filemtime( $file ) : 0 ),
			true
		);

		wp_enqueue_style( 'sellai-stock', SELLAI_STOCK_URL . 'assets/css/frontend.css', array(), SELLAI_STOCK_VERSION . '.' . filemtime( SELLAI_STOCK_DIR . 'assets/css/frontend.css' ) );
		wp_add_inline_style( 'sellai-stock', SellAI_Stock_Settings::css_vars() );
	}

	/**
	 * Front-end script handles.
	 *
	 * @return string[]
	 */
	public function get_script_handles() {
		return array( 'sellai-stock-blocks' );
	}

	/**
	 * Editor script handles.
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles() {
		return array();
	}

	/**
	 * Data available in the browser as wc.wcSettings.getSetting( 'sell-ai-stock_data' ).
	 *
	 * @return array
	 */
	public function get_script_data() {
		return array(
			'splitPackages' => (bool) SellAI_Stock_Settings::get( 'split_packages' ),
			'i18n'          => array(
				'title'       => __( 'Your order ships from several warehouses', 'sell-ai-stock' ),
				/* translators: %s: warehouse names */
				'from'        => __( 'Products in your cart come from: %s.', 'sell-ai-stock' ),
				/* translators: %d: number of parcels */
				'parcels'     => __( 'They will be shipped in %d separate parcels.', 'sell-ai-stock' ),
				'warehouse'   => __( 'Warehouse', 'sell-ai-stock' ),
				'warehouses'  => __( 'Warehouses', 'sell-ai-stock' ),
				'error'       => __( 'Could not change the warehouse.', 'sell-ai-stock' ),
			),
		);
	}
}
