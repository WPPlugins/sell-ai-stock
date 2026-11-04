<?php
/**
 * Central warehouse registry.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Warehouses (or suppliers) are defined once in the plugin settings. Products only
 * store stock and price per warehouse ID.
 *
 * Stored in the `sellai_stock_warehouses` option as an ordered list:
 * [ [ id, name, enabled, shipping_info, min_order, shipping_methods[] ], ... ]
 */
final class SellAI_Stock_Warehouses {

	const OPTION = 'sellai_stock_warehouses';

	/**
	 * Request-level cache.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Normalise a warehouse ID: letters, digits, "_", "-", "." — max 64 chars, case preserved
	 * (ERP codes such as "BL_WAR" are often upper case).
	 *
	 * @param mixed $id Raw ID.
	 * @return string
	 */
	public static function sanitize_id( $id ) {
		if ( ! is_scalar( $id ) ) {
			return '';
		}
		$id = preg_replace( '/[^A-Za-z0-9_\-\.]/', '', (string) $id );
		return substr( (string) $id, 0, 64 );
	}

	/**
	 * All warehouses keyed by ID, in admin order.
	 *
	 * @param bool $enabled_only Return only enabled warehouses.
	 * @return array<string,array>
	 */
	public static function all( $enabled_only = false ) {
		if ( null === self::$cache ) {
			$raw         = get_option( self::OPTION, array() );
			self::$cache = array();
			foreach ( is_array( $raw ) ? $raw : array() as $row ) {
				$row = self::normalize( $row );
				if ( '' !== $row['id'] && ! isset( self::$cache[ $row['id'] ] ) ) {
					self::$cache[ $row['id'] ] = $row;
				}
			}
		}

		$list = self::$cache;
		if ( $enabled_only ) {
			$list = array_filter(
				$list,
				static function ( $wh ) {
					return ! empty( $wh['enabled'] );
				}
			);
		}

		/**
		 * Filters the warehouse registry.
		 *
		 * @param array $list         Warehouses keyed by ID.
		 * @param bool  $enabled_only Whether only enabled warehouses were requested.
		 */
		return apply_filters( 'sellai_stock_warehouses', $list, $enabled_only );
	}

	/**
	 * Single warehouse.
	 *
	 * @param string $id Warehouse ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		$all = self::all();
		$id  = (string) $id;
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Whether the warehouse exists and is enabled.
	 *
	 * @param string $id Warehouse ID.
	 * @return bool
	 */
	public static function is_enabled( $id ) {
		$wh = self::get( $id );
		return $wh && ! empty( $wh['enabled'] );
	}

	/**
	 * Display name of a warehouse (falls back to the ID).
	 *
	 * @param string $id Warehouse ID.
	 * @return string
	 */
	public static function name( $id ) {
		$wh = self::get( $id );
		return $wh && '' !== $wh['name'] ? $wh['name'] : (string) $id;
	}

	/**
	 * Normalise a warehouse record.
	 *
	 * @param mixed $row Raw record.
	 * @return array
	 */
	public static function normalize( $row ) {
		$row     = is_array( $row ) ? $row : array();
		$methods = isset( $row['shipping_methods'] ) ? (array) $row['shipping_methods'] : array();
		$methods = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', $methods ) ) ) ) );

		return array(
			'id'               => self::sanitize_id( isset( $row['id'] ) ? $row['id'] : '' ),
			'name'             => isset( $row['name'] ) ? sanitize_text_field( (string) $row['name'] ) : '',
			'enabled'          => ! isset( $row['enabled'] ) || ! empty( $row['enabled'] ),
			'shipping_info'    => isset( $row['shipping_info'] ) ? sanitize_text_field( (string) $row['shipping_info'] ) : '',
			'min_order'        => isset( $row['min_order'] ) ? max( 0, (float) wc_format_decimal( $row['min_order'] ) ) : 0.0,
			'shipping_methods' => $methods,
		);
	}

	/**
	 * Number of products cleaned by the last save_all() that removed warehouses.
	 *
	 * @var int
	 */
	public static $purged = 0;

	/**
	 * Code for a new warehouse made from its name: "Magazyn Łódź" → "MAGAZYN_LODZ".
	 *
	 * @param string   $name  Name.
	 * @param string[] $taken Codes already in use.
	 * @return string
	 */
	public static function id_from_name( $name, array $taken ) {
		$base = strtoupper( (string) remove_accents( (string) $name ) );
		$base = trim( (string) preg_replace( '/[^A-Z0-9]+/', '_', $base ), '_' );
		$base = '' === $base ? 'WH' : substr( $base, 0, 20 );
		$id   = $base;
		$n    = 2;
		while ( in_array( $id, $taken, true ) ) {
			$id = $base . '_' . $n++;
		}
		return $id;
	}

	/**
	 * Replace the whole registry.
	 *
	 * Warehouses missing from the new list are deleted, and so is their stock and
	 * price on every product and variation (see SellAI_Stock_Product_Stock::purge()).
	 *
	 * @param array $rows List of warehouse records.
	 * @return array Saved list keyed by ID.
	 */
	public static function save_all( array $rows ) {
		$before = array_keys( self::all() );
		$clean  = array();
		foreach ( $rows as $row ) {
			$row = self::normalize( $row );
			if ( '' === $row['id'] || isset( $clean[ $row['id'] ] ) ) {
				continue;
			}
			if ( '' === $row['name'] ) {
				$row['name'] = $row['id'];
			}
			$clean[ $row['id'] ] = $row;
		}
		update_option( self::OPTION, array_values( $clean ), false );
		self::$cache = null;

		self::$purged = 0;
		$removed      = array_values( array_diff( $before, array_keys( $clean ) ) );
		if ( $removed ) {
			self::$purged = SellAI_Stock_Product_Stock::purge( $removed );

			/**
			 * Fires after warehouses were deleted from the registry and from all products.
			 *
			 * @param string[] $removed  Deleted warehouse IDs.
			 * @param int      $products Number of products and variations cleaned.
			 */
			do_action( 'sellai_stock_warehouses_removed', $removed, self::$purged );
		}
		return $clean;
	}

	/**
	 * Insert or update warehouses without touching the others.
	 *
	 * Only keys present in each row are changed on existing warehouses.
	 *
	 * @param array $rows Partial warehouse records (each needs an "id").
	 * @return array{created:string[],updated:string[]}
	 */
	public static function upsert( array $rows ) {
		$all     = self::all();
		$created = array();
		$updated = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id = self::sanitize_id( isset( $row['id'] ) ? $row['id'] : '' );
			if ( '' === $id ) {
				continue;
			}
			if ( isset( $all[ $id ] ) ) {
				$all[ $id ] = self::normalize( array_merge( $all[ $id ], $row, array( 'id' => $id ) ) );
				$updated[]  = $id;
			} else {
				$all[ $id ] = self::normalize( array_merge( array( 'name' => $id ), $row, array( 'id' => $id ) ) );
				$created[]  = $id;
			}
		}

		self::save_all( array_values( $all ) );

		return array(
			'created' => $created,
			'updated' => $updated,
		);
	}

	/**
	 * Clear the request cache (after external option changes).
	 */
	public static function flush_cache() {
		self::$cache = null;
	}
}
