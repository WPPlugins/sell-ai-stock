<?php
/**
 * Public PHP API for themes and integrations.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * All warehouses from the registry.
 *
 * @param bool $enabled_only Only enabled warehouses.
 * @return array Warehouses keyed by ID.
 */
function sellai_stock_get_warehouses( $enabled_only = true ) {
	return SellAI_Stock_Warehouses::all( $enabled_only );
}

/**
 * Warehouses offered for a product (enabled ones only), with stock and price.
 *
 * @param int $product_id Product or variation ID.
 * @return array Entries keyed by warehouse ID.
 */
function sellai_stock_get_product_warehouses( $product_id ) {
	return SellAI_Stock_Product_Stock::get( $product_id );
}

/**
 * Upsert stock and prices for many products — the same code path as the REST API.
 *
 * @param array $items Items in the canonical sync format (see README).
 * @param array $args  create_missing_warehouses, dry_run, source.
 * @return array Batch result.
 */
function sellai_stock_sync( array $items, array $args = array() ) {
	return SellAI_Stock_Sync_Service::process( $items, $args );
}

/**
 * Warehouse ID assigned to a cart item, or an empty string.
 *
 * @param array $cart_item Cart item.
 * @return string
 */
function sellai_stock_get_cart_item_warehouse( array $cart_item ) {
	return isset( $cart_item[ SellAI_Stock_Cart::ITEM_KEY ] ) ? (string) $cart_item[ SellAI_Stock_Cart::ITEM_KEY ] : '';
}
