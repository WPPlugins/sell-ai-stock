<?php
/**
 * Warehouse data in the standard WooCommerce REST API (/wp-json/wc/v3/).
 *
 * Systems that only talk to WooCommerce (and never to the Sell.AI Stock API) can read
 * and write warehouse stock with the endpoints they already use:
 *
 * - products and variations: field `sellai_stock` (read/write, also in /batch),
 *   or `meta_data` with key `_sellai_stock`;
 * - orders: `sellai_stock_warehouse` on every line item and shipping line (read).
 *
 * Writes go through SellAI_Stock_Sync_Service, so validation, the WooCommerce stock
 * total and all hooks behave exactly as with POST /sell-ai-stock/v1/stock.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce REST API integration.
 */
final class SellAI_Stock_WC_REST {

	const FIELD = 'sellai_stock';

	/**
	 * Parsed warehouse payloads waiting for the product to be saved, keyed by request hash.
	 *
	 * @var array
	 */
	private static $pending = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_fields' ) );
		foreach ( array( 'product', 'product_variation' ) as $type ) {
			add_filter( "woocommerce_rest_pre_insert_{$type}_object", array( __CLASS__, 'pre_insert' ), 10, 3 );
			add_action( "woocommerce_rest_insert_{$type}_object", array( __CLASS__, 'after_insert' ), 10, 3 );
		}
		add_filter( 'woocommerce_rest_prepare_shop_order_object', array( __CLASS__, 'prepare_order' ), 10, 2 );
	}

	/**
	 * Register the `sellai_stock` field on products and variations.
	 */
	public static function register_fields() {
		$schema = array(
			'description' => __( 'Stock and price per warehouse (Sell.AI Stock). Write: a list of { warehouse_id, stock, price } or { replace, warehouses: [...] }.', 'sell-ai-stock' ),
			'type'        => array( 'array', 'object' ),
			'context'     => array( 'view', 'edit' ),
		);
		foreach ( array( 'product', 'product_variation' ) as $type ) {
			register_rest_field(
				$type,
				self::FIELD,
				array(
					'get_callback' => array( __CLASS__, 'get_field' ),
					'schema'       => $schema,
				)
			);
		}
	}

	/**
	 * Read callback.
	 *
	 * @param array $data Response data (contains "id").
	 * @return array
	 */
	public static function get_field( $data ) {
		$id  = isset( $data['id'] ) ? absint( $data['id'] ) : 0;
		$out = array();
		foreach ( SellAI_Stock_Product_Stock::get_raw( $id ) as $wh_id => $row ) {
			$out[] = array(
				'warehouse_id' => (string) $wh_id,
				'name'         => SellAI_Stock_Warehouses::name( $wh_id ),
				'stock'        => $row['stock'],
				'price'        => $row['price'],
			);
		}
		return $out;
	}

	/**
	 * Warehouse payload from the request: the field, or a `_sellai_stock` meta_data entry.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|null { warehouses: array, replace: bool } or null when not sent.
	 */
	private static function payload( $request ) {
		$raw = $request->get_param( self::FIELD );
		if ( null === $raw ) {
			$meta = $request->get_param( 'meta_data' );
			foreach ( is_array( $meta ) ? $meta : array() as $entry ) {
				if ( is_array( $entry ) && isset( $entry['key'] ) && in_array( $entry['key'], array( '_sellai_stock', 'sellai_stock' ), true ) ) {
					$raw = isset( $entry['value'] ) ? $entry['value'] : array();
				}
			}
		}
		if ( null === $raw ) {
			return null;
		}
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}
		$raw     = is_array( $raw ) ? $raw : array();
		$replace = false;
		if ( isset( $raw['warehouses'] ) && is_array( $raw['warehouses'] ) ) {
			$replace = ! empty( $raw['replace'] );
			$raw     = $raw['warehouses'];
		}

		// Accept the stored map format too: { "WAW": { "stock": 5, "price": 10 } }.
		$list = array();
		foreach ( $raw as $key => $entry ) {
			if ( is_array( $entry ) && ! isset( $entry['warehouse_id'] ) && ! isset( $entry['id'] ) && ! is_int( $key ) ) {
				$entry['warehouse_id'] = (string) $key;
			}
			$list[] = $entry;
		}
		return array(
			'warehouses' => $list,
			'replace'    => $replace,
		);
	}

	/**
	 * Before WooCommerce saves the product: validate the warehouse payload (updates only)
	 * and keep the raw meta from being written as is.
	 *
	 * @param WC_Product|WP_Error $product  Product about to be saved.
	 * @param WP_REST_Request     $request  Request.
	 * @param bool                $creating Whether a product is being created.
	 * @return WC_Product|WP_Error
	 */
	public static function pre_insert( $product, $request, $creating ) {
		if ( ! $product instanceof WC_Product ) {
			return $product;
		}
		$payload = self::payload( $request );
		if ( null === $payload ) {
			return $product;
		}

		// The meta is applied after the save through the sync service.
		if ( $product->get_id() ) {
			$current = get_post_meta( $product->get_id(), SellAI_Stock_Product_Stock::META, true );
			if ( '' !== $current ) {
				$product->update_meta_data( SellAI_Stock_Product_Stock::META, $current );
			} else {
				$product->delete_meta_data( SellAI_Stock_Product_Stock::META );
			}
		} else {
			$product->delete_meta_data( SellAI_Stock_Product_Stock::META );
		}

		if ( ! $creating && $product->get_id() ) {
			$check = SellAI_Stock_Sync_Service::process(
				array( self::item( $product->get_id(), $payload ) ),
				array(
					'dry_run' => true,
					'source'  => 'wc-rest',
				)
			);
			$result = $check['results'][0];
			if ( 'error' === $result['status'] ) {
				return new WP_Error( 'sellai_stock_' . $result['code'], $result['message'], array( 'status' => 400 ) );
			}
		}

		self::$pending[ spl_object_hash( $request ) ] = $payload;
		return $product;
	}

	/**
	 * After WooCommerce saved the product: apply the warehouse payload.
	 *
	 * @param WC_Product      $product  Saved product.
	 * @param WP_REST_Request $request  Request.
	 * @param bool            $creating Whether the product was created.
	 * @throws WC_REST_Exception When the payload is invalid (new products only; updates were validated before saving).
	 */
	public static function after_insert( $product, $request, $creating ) {
		$hash = spl_object_hash( $request );
		if ( ! isset( self::$pending[ $hash ] ) || ! $product instanceof WC_Product ) {
			return;
		}
		$payload = self::$pending[ $hash ];
		unset( self::$pending[ $hash ] );

		$result = SellAI_Stock_Sync_Service::process( array( self::item( $product->get_id(), $payload ) ), array( 'source' => 'wc-rest' ) );
		$result = $result['results'][0];
		if ( 'error' === $result['status'] ) {
			throw new WC_REST_Exception( 'sellai_stock_' . esc_html( $result['code'] ), esc_html( $result['message'] ), 400 );
		}

		// The response is built from this object: copy the stock the sync wrote to the database.
		$fresh = wc_get_product( $product->get_id() );
		if ( $fresh ) {
			$product->set_manage_stock( $fresh->get_manage_stock() );
			$product->set_stock_quantity( $fresh->get_stock_quantity() );
			$product->set_stock_status( $fresh->get_stock_status() );
			$product->apply_changes();
		}
	}

	/**
	 * Canonical sync item.
	 *
	 * @param int   $product_id Product ID.
	 * @param array $payload    Parsed payload.
	 * @return array
	 */
	private static function item( $product_id, array $payload ) {
		return array(
			'product_id' => (int) $product_id,
			'replace'    => $payload['replace'],
			'warehouses' => $payload['warehouses'],
		);
	}

	/**
	 * Add `sellai_stock_warehouse` to order line items and shipping lines.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param WC_Order         $order    Order.
	 * @return WP_REST_Response
	 */
	public static function prepare_order( $response, $order ) {
		if ( ! $response instanceof WP_REST_Response || ! $order instanceof WC_Order ) {
			return $response;
		}
		$data = $response->get_data();
		foreach ( array( 'line_items', 'shipping_lines' ) as $group ) {
			if ( empty( $data[ $group ] ) || ! is_array( $data[ $group ] ) ) {
				continue;
			}
			foreach ( $data[ $group ] as $i => $line ) {
				$item = isset( $line['id'] ) ? $order->get_item( (int) $line['id'] ) : null;
				$id   = $item ? (string) $item->get_meta( SellAI_Stock_Orders::META_WH_ID ) : '';

				$data[ $group ][ $i ]['sellai_stock_warehouse'] = '' === $id ? null : array(
					'id'   => $id,
					'name' => (string) $item->get_meta( SellAI_Stock_Orders::META_WH_NAME ),
				);
			}
		}
		$response->set_data( $data );
		return $response;
	}
}
