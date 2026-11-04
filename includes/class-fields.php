<?php
/**
 * Field keys used in the data exchange log and by integrations:
 * wh_stock:<warehouse>, wh_price:<warehouse>, wc_stock, wc_regular_price,
 * wc_sale_price, meta:<key>.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Field labels and kinds.
 */
final class SellAI_Stock_Fields {

	/**
	 * Kind of a field: stock, price or text.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	public static function kind( $key ) {
		if ( 'wc_stock' === $key || 0 === strpos( $key, 'wh_stock:' ) ) {
			return 'stock';
		}
		if ( in_array( $key, array( 'wc_regular_price', 'wc_sale_price' ), true ) || 0 === strpos( $key, 'wh_price:' ) ) {
			return 'price';
		}
		return 'text';
	}

	/**
	 * Label of a field for people, e.g. "Warsaw – stock".
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	public static function label( $key ) {
		if ( preg_match( '/^wh_(stock|price):(.+)$/', $key, $m ) ) {
			$name = SellAI_Stock_Warehouses::name( $m[2] );
			return ( $name ? $name : $m[2] ) . ' – ' . ( 'stock' === $m[1] ? __( 'stock', 'sell-ai-stock' ) : __( 'price', 'sell-ai-stock' ) );
		}
		if ( 0 === strpos( $key, 'meta:' ) ) {
			return substr( $key, 5 );
		}
		$labels = array(
			'wc_stock'         => __( 'Stock quantity', 'sell-ai-stock' ),
			'wc_regular_price' => __( 'Regular price', 'sell-ai-stock' ),
			'wc_sale_price'    => __( 'Sale price', 'sell-ai-stock' ),
		);
		return isset( $labels[ $key ] ) ? $labels[ $key ] : (string) $key;
	}
}
