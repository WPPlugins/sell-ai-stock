<?php
/**
 * Cart & Checkout blocks support (WooCommerce Store API).
 *
 * Server-side cart logic (warehouse assignment, prices, packages, validation, order
 * meta) already runs for Store API requests because they use WC_Cart. This class adds:
 * - warehouse data on every cart item in the Store API response,
 * - an update callback to move a cart item to another warehouse,
 * - a front-end panel (warehouse notice and selectors) in the block order summary.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Store API extension.
 */
final class SellAI_Stock_Blocks {

	const NAMESPACE_EXT = 'sell-ai-stock';

	/**
	 * Register hooks.
	 */
	public static function init() {
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_store_api();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api' ) );
		}
		add_action( 'woocommerce_blocks_cart_block_registration', array( __CLASS__, 'register_integration' ) );
		add_action( 'woocommerce_blocks_checkout_block_registration', array( __CLASS__, 'register_integration' ) );
	}

	/**
	 * Extend the Store API.
	 */
	public static function register_store_api() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema::IDENTIFIER,
				'namespace'       => self::NAMESPACE_EXT,
				'data_callback'   => array( __CLASS__, 'cart_item_data' ),
				'schema_callback' => array( __CLASS__, 'cart_item_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);

		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::NAMESPACE_EXT,
				'callback'  => array( __CLASS__, 'update_callback' ),
			)
		);
	}

	/**
	 * Warehouse data of one cart item.
	 *
	 * @param array $cart_item Cart item.
	 * @return array
	 */
	public static function cart_item_data( $cart_item ) {
		$current = isset( $cart_item[ SellAI_Stock_Cart::ITEM_KEY ] ) ? (string) $cart_item[ SellAI_Stock_Cart::ITEM_KEY ] : '';
		$out     = array(
			'warehouse'      => $current,
			'warehouse_name' => '' !== $current ? SellAI_Stock_Warehouses::name( $current ) : '',
			'options'        => array(),
		);
		if ( '' === $current ) {
			return $out;
		}
		$owner   = SellAI_Stock_Product_Stock::owner_id( $cart_item['product_id'], $cart_item['variation_id'] );
		$product = wc_get_product( $owner );
		$list    = SellAI_Stock_Product_Stock::get( $owner );
		if ( ! $product || count( $list ) < 2 ) {
			return $out;
		}
		$backorders = $product->backorders_allowed();
		foreach ( $list as $id => $wh ) {
			$entry            = SellAI_Stock_Frontend::public_entry( $product, $wh );
			$out['options'][] = array(
				'id'       => (string) $id,
				'label'    => $wh['name'] . ' — ' . trim( html_entity_decode( wp_strip_all_tags( $entry['priceHtml'] ), ENT_QUOTES, get_bloginfo( 'charset' ) ) ) . ' — ' . SellAI_Stock_Frontend::stock_label( (int) $wh['stock'], $backorders ),
				'disabled' => ! $entry['inStock'] && $id !== $current,
			);
		}
		return $out;
	}

	/**
	 * Schema of the cart item data.
	 *
	 * @return array
	 */
	public static function cart_item_schema() {
		return array(
			'warehouse'      => array(
				'description' => __( 'Warehouse ID of the cart item.', 'sell-ai-stock' ),
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'warehouse_name' => array(
				'description' => __( 'Warehouse name of the cart item.', 'sell-ai-stock' ),
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'options'        => array(
				'description' => __( 'Warehouses the cart item can be moved to.', 'sell-ai-stock' ),
				'type'        => 'array',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'id'       => array( 'type' => 'string' ),
						'label'    => array( 'type' => 'string' ),
						'disabled' => array( 'type' => 'boolean' ),
					),
				),
			),
		);
	}

	/**
	 * Store API cart/extensions update: { key, warehouse }.
	 *
	 * @param array $data Data from the client.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the move fails.
	 */
	public static function update_callback( $data ) {
		$key    = isset( $data['key'] ) ? sanitize_key( (string) $data['key'] ) : '';
		$wh     = isset( $data['warehouse'] ) ? sanitize_text_field( (string) $data['warehouse'] ) : '';
		$result = SellAI_Stock_Cart::move_item( $key, $wh );
		if ( is_wp_error( $result ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'sellai_stock_change_failed', esc_html( $result->get_error_message() ), 400 );
		}
	}

	/**
	 * Register the front-end integration for the cart or checkout block.
	 *
	 * @param object $registry Integration registry.
	 */
	public static function register_integration( $registry ) {
		if ( ! interface_exists( '\Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface' ) ) {
			return;
		}
		require_once SELLAI_STOCK_DIR . 'includes/class-blocks-integration.php';
		if ( ! $registry->is_registered( 'sell-ai-stock' ) ) {
			$registry->register( new SellAI_Stock_Blocks_Integration() );
		}
	}
}
