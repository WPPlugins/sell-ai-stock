<?php
/**
 * Per-product warehouse stock and price.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product data layer.
 *
 * Stored in the `_sellai_stock` post meta of a product or variation:
 * [ 'WAREHOUSE_ID' => [ 'stock' => int, 'price' => float|null ], ... ]
 *
 * A null price means "use the regular WooCommerce product price".
 * The WooCommerce stock quantity of the product is kept equal to the sum of all
 * warehouse stocks, so core stock checks, feeds and reports stay consistent.
 */
final class SellAI_Stock_Product_Stock {

	const META = '_sellai_stock';

	/**
	 * Depth of the plugin's own WooCommerce stock writes.
	 *
	 * @var int
	 */
	private static $writing = 0;
	const META_SYNC_TS      = '_sellai_stock_synced_at';

	/**
	 * Raw stored entries for a product (all warehouse IDs, including unknown ones).
	 *
	 * @param int $product_id Product or variation ID.
	 * @return array<string,array{stock:int,price:float|null}>
	 */
	public static function get_raw( $product_id ) {
		$product_id = absint( $product_id );
		if ( ! $product_id ) {
			return array();
		}
		$data = get_post_meta( $product_id, self::META, true );
		return self::normalize_entries( is_array( $data ) ? $data : array() );
	}

	/**
	 * Entries for enabled registry warehouses only, in registry order, with names.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return array<string,array{id:string,name:string,stock:int,price:float|null,shipping_info:string,min_order:float}>
	 */
	public static function get( $product_id ) {
		$raw = self::get_raw( $product_id );
		if ( empty( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( SellAI_Stock_Warehouses::all( true ) as $id => $wh ) {
			if ( ! isset( $raw[ $id ] ) ) {
				continue;
			}
			$out[ $id ] = array(
				'id'            => $id,
				'name'          => $wh['name'],
				'stock'         => $raw[ $id ]['stock'],
				'price'         => $raw[ $id ]['price'],
				'shipping_info' => $wh['shipping_info'],
				'min_order'     => $wh['min_order'],
			);
		}

		/**
		 * Filters the warehouses offered for a product.
		 *
		 * @param array $out        Warehouse entries keyed by ID.
		 * @param int   $product_id Product or variation ID.
		 */
		return apply_filters( 'sellai_stock_product_warehouses', $out, (int) $product_id );
	}

	/**
	 * Which post holds the warehouse data for a cart line: the variation when it has
	 * its own data, otherwise the parent product.
	 *
	 * @param int $product_id   Product ID.
	 * @param int $variation_id Variation ID (0 for simple products).
	 * @return int
	 */
	public static function owner_id( $product_id, $variation_id = 0 ) {
		$variation_id = absint( $variation_id );
		if ( $variation_id && self::get_raw( $variation_id ) ) {
			return $variation_id;
		}
		return absint( $product_id );
	}

	/**
	 * Whether a product (or variation) is handled by the plugin.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return bool
	 */
	public static function has_warehouses( $product_id ) {
		return ! empty( self::get( $product_id ) );
	}

	/**
	 * Stock of one warehouse for a product.
	 *
	 * @param int    $product_id   Product or variation ID.
	 * @param string $warehouse_id Warehouse ID.
	 * @return int|null Null when the product is not offered from that warehouse.
	 */
	public static function stock( $product_id, $warehouse_id ) {
		$list = self::get( $product_id );
		return isset( $list[ $warehouse_id ] ) ? (int) $list[ $warehouse_id ]['stock'] : null;
	}

	/**
	 * Price of one warehouse for a product.
	 *
	 * @param int    $product_id   Product or variation ID.
	 * @param string $warehouse_id Warehouse ID.
	 * @return float|null Null = no override, use the product price.
	 */
	public static function price( $product_id, $warehouse_id ) {
		$list  = self::get( $product_id );
		$price = isset( $list[ $warehouse_id ] ) ? $list[ $warehouse_id ]['price'] : null;

		/**
		 * Filters the warehouse price used in the cart.
		 *
		 * @param float|null $price        Price or null for the product price.
		 * @param int        $product_id   Product or variation ID.
		 * @param string     $warehouse_id Warehouse ID.
		 */
		return apply_filters( 'sellai_stock_warehouse_price', $price, (int) $product_id, (string) $warehouse_id );
	}

	/**
	 * Parse a decimal typed by a person: accepts "12,5", "12.5", "1 234,50", "1.234,50" and
	 * "1,234.50" regardless of the shop's decimal separator.
	 *
	 * @param mixed $value Raw value.
	 * @return string|false "" for empty, a dot-decimal string, or false when not a number.
	 */
	public static function parse_decimal( $value ) {
		$v = trim( str_replace( array( ' ', "\xc2\xa0", "'" ), '', (string) $value ) );
		if ( '' === $v ) {
			return '';
		}
		$comma = strrpos( $v, ',' );
		$dot   = strrpos( $v, '.' );
		if ( false !== $comma && false !== $dot ) {
			// The separator that comes last is the decimal one.
			$decimal = $comma > $dot ? ',' : '.';
			$v       = str_replace( ',' === $decimal ? '.' : ',', '', $v );
			$v       = str_replace( ',', '.', $v );
		} elseif ( false !== $comma ) {
			$v = 1 === substr_count( $v, ',' ) ? str_replace( ',', '.', $v ) : str_replace( ',', '', $v );
		} elseif ( false !== $dot && substr_count( $v, '.' ) > 1 ) {
			$v = str_replace( '.', '', $v );
		}
		return is_numeric( $v ) ? $v : false;
	}

	/**
	 * Normalise stored entries.
	 *
	 * @param array $entries Raw entries.
	 * @return array
	 */
	public static function normalize_entries( array $entries ) {
		$out = array();
		foreach ( $entries as $id => $entry ) {
			$id = SellAI_Stock_Warehouses::sanitize_id( $id );
			if ( '' === $id || ! is_array( $entry ) ) {
				continue;
			}
			$price = isset( $entry['price'] ) && '' !== $entry['price'] && null !== $entry['price'] ? round( (float) $entry['price'], wc_get_price_decimals() ) : null;
			if ( null !== $price && $price < 0 ) {
				$price = null;
			}
			$out[ $id ] = array(
				'stock' => isset( $entry['stock'] ) ? max( 0, (int) $entry['stock'] ) : 0,
				'price' => $price,
			);
		}
		return $out;
	}

	/**
	 * Save entries and sync the WooCommerce stock quantity.
	 *
	 * @param int    $product_id Product or variation ID.
	 * @param array  $entries    Entries keyed by warehouse ID (full replacement).
	 * @param string $reason     Why the change happened: admin|sync|order|restore|import.
	 * @param bool   $sync_wc    Whether to update the WooCommerce stock quantity here. The
	 *                           product edit screen sets it on the product object instead.
	 * @return bool Whether anything changed.
	 */
	public static function save( $product_id, array $entries, $reason = 'admin', $sync_wc = true ) {
		$product_id = absint( $product_id );
		$old        = self::get_raw( $product_id );
		$new        = self::normalize_entries( $entries );

		if ( $old === $new ) {
			return false;
		}

		if ( empty( $new ) ) {
			delete_post_meta( $product_id, self::META );
		} else {
			update_post_meta( $product_id, self::META, $new );
		}

		if ( $sync_wc ) {
			self::sync_wc_stock( $product_id, $new );
		}

		foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) ) as $wh_id ) {
			$before = isset( $old[ $wh_id ] ) ? $old[ $wh_id ]['stock'] : null;
			$after  = isset( $new[ $wh_id ] ) ? $new[ $wh_id ]['stock'] : null;
			if ( $before !== $after ) {
				/**
				 * Fires when the stock of a product in one warehouse changes.
				 * Useful for adapters that push stock back to an ERP.
				 *
				 * @param int      $product_id   Product or variation ID.
				 * @param string   $warehouse_id Warehouse ID.
				 * @param int|null $before       Previous stock (null = not offered).
				 * @param int|null $after        New stock (null = removed).
				 * @param string   $reason       admin|sync|order|restore|import|warehouse_removed.
				 */
				do_action( 'sellai_stock_stock_changed', $product_id, (string) $wh_id, $before, $after, $reason );
			}
		}

		/**
		 * Fires after the warehouse data of a product has been saved.
		 *
		 * @param int    $product_id Product or variation ID.
		 * @param array  $new        New entries.
		 * @param array  $old        Previous entries.
		 * @param string $reason     admin|sync|order|restore|import|warehouse_removed.
		 */
		do_action( 'sellai_stock_product_saved', $product_id, $new, $old, $reason );

		return true;
	}

	/**
	 * Change the stock of one warehouse by a delta (orders and cancellations).
	 *
	 * @param int    $product_id   Product or variation ID.
	 * @param string $warehouse_id Warehouse ID.
	 * @param int    $delta        Negative to reduce.
	 * @param string $reason       order|restore.
	 * @return int|null New stock or null when the product is not offered there.
	 */
	public static function adjust( $product_id, $warehouse_id, $delta, $reason ) {
		$entries = self::get_raw( $product_id );
		if ( ! isset( $entries[ $warehouse_id ] ) ) {
			return null;
		}
		$entries[ $warehouse_id ]['stock'] = max( 0, (int) $entries[ $warehouse_id ]['stock'] + (int) $delta );
		self::save( $product_id, $entries, $reason );
		return $entries[ $warehouse_id ]['stock'];
	}

	/**
	 * Total stock across all warehouses (unknown/disabled warehouses are not counted).
	 *
	 * @param array $entries Normalised entries.
	 * @return int
	 */
	public static function total( array $entries ) {
		$total = 0;
		foreach ( $entries as $wh_id => $entry ) {
			if ( SellAI_Stock_Warehouses::is_enabled( $wh_id ) ) {
				$total += (int) $entry['stock'];
			}
		}
		return $total;
	}

	/**
	 * Remove warehouses from every product and variation.
	 *
	 * Each product goes through save(), so the WooCommerce stock is set to the total of
	 * the remaining warehouses, hooks fire (reason "warehouse_removed") and webhooks are
	 * sent. A product left without warehouses keeps its current WooCommerce stock and is
	 * handled by WooCommerce alone again.
	 *
	 * @param string[]|null $warehouse_ids IDs to remove; null removes every ID that is
	 *                                     not in the registry (orphaned data).
	 * @return int Number of products and variations changed.
	 */
	public static function purge( $warehouse_ids = null ) {
		global $wpdb;
		$registry = SellAI_Stock_Warehouses::all();
		$targets  = null === $warehouse_ids ? null : array_flip( array_map( 'strval', (array) $warehouse_ids ) );
		if ( null !== $targets && ! $targets ) {
			return 0;
		}

		$changed = 0;
		$last    = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- batch scan of the plugin's own meta.
			$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT 200', $wpdb->postmeta, self::META, $last ) ) );
			foreach ( $ids as $product_id ) {
				$last    = $product_id;
				$entries = self::get_raw( $product_id );
				$keep    = array();
				foreach ( $entries as $wh_id => $entry ) {
					$drop = null === $targets ? ! isset( $registry[ $wh_id ] ) : isset( $targets[ $wh_id ] );
					if ( ! $drop ) {
						$keep[ $wh_id ] = $entry;
					}
				}
				if ( count( $keep ) !== count( $entries ) && self::save( $product_id, $keep, 'warehouse_removed' ) ) {
					++$changed;
				}
			}
		} while ( count( $ids ) === 200 );

		return $changed;
	}

	/**
	 * Set the WooCommerce stock quantity to the warehouse total.
	 *
	 * @param int   $product_id Product or variation ID.
	 * @param array $entries    Normalised entries.
	 */
	public static function sync_wc_stock( $product_id, array $entries ) {
		++self::$writing;
		self::write_wc_stock( $product_id, $entries );
		--self::$writing;
	}

	/**
	 * Whether the plugin itself is writing a WooCommerce stock quantity right now.
	 *
	 * @return bool
	 */
	public static function writing() {
		return self::$writing > 0;
	}

	/**
	 * Body of sync_wc_stock().
	 *
	 * @param int   $product_id Product or variation ID.
	 * @param array $entries    Normalised entries.
	 */
	private static function write_wc_stock( $product_id, array $entries ) {
		if ( empty( $entries ) ) {
			return;
		}

		/**
		 * Whether the WooCommerce stock quantity should follow the warehouse total.
		 *
		 * @param bool $sync       Default true.
		 * @param int  $product_id Product or variation ID.
		 */
		if ( ! apply_filters( 'sellai_stock_sync_wc_stock', true, (int) $product_id ) ) {
			return;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product || $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) || $product->is_type( 'external' ) ) {
			return;
		}

		$total = self::total( $entries );
		if ( ! $product->get_manage_stock() ) {
			$product->set_manage_stock( true );
			$product->set_stock_quantity( $total );
			$product->save();
			return;
		}
		if ( (int) $product->get_stock_quantity() !== $total ) {
			wc_update_product_stock( $product, $total, 'set' );
		}
	}
}
