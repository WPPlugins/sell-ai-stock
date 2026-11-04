<?php
/**
 * Bulk stock & price upsert used by the REST API and by PHP integrations.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Canonical sync logic.
 *
 * Input item (canonical format):
 * {
 *   "sku": "ABC-1",            // or "product_id": 123 (at least one)
 *   "replace": false,          // true = warehouses not listed are removed from the product
 *   "timestamp": "2026-10-27T12:00:00Z", // optional, older updates are skipped
 *   "warehouses": [ { "warehouse_id": "WAW", "stock": 10, "price": 12.5 } ]
 * }
 *
 * Values are absolute (never deltas), so repeating a request is idempotent.
 */
final class SellAI_Stock_Sync_Service {

	/**
	 * Process a batch.
	 *
	 * @param array $items Items in canonical format.
	 * @param array $args  {
	 *     @type bool   $create_missing_warehouses Create unknown warehouse IDs in the registry. Default false.
	 *     @type bool   $dry_run                   Validate only, do not save. Default false.
	 *     @type string $source                    Free label passed to hooks, e.g. "rest". Default "php".
	 *     @type string $reason                    Change reason for hooks/webhooks: sync|admin|import. Default "sync".
	 * }
	 * @return array{success:bool,dry_run:bool,summary:array,results:array}
	 */
	public static function process( array $items, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'create_missing_warehouses' => false,
				'dry_run'                   => false,
				'source'                    => 'php',
				'reason'                    => 'sync',
			)
		);

		/**
		 * Filters the raw items before processing. Adapters can convert a foreign
		 * payload (e.g. an ERP export) into the canonical format here.
		 *
		 * @param array $items Items.
		 * @param array $args  Processing arguments.
		 */
		$items = apply_filters( 'sellai_stock_sync_items', $items, $args );

		/**
		 * Fires before a sync batch is processed.
		 *
		 * @param array $items Items.
		 * @param array $args  Processing arguments.
		 */
		do_action( 'sellai_stock_before_sync', $items, $args );

		$started = microtime( true );
		$source  = (string) $args['source'];
		// Data sources log their own runs; dry runs are not logged.
		$log_run = empty( $args['dry_run'] ) && 0 !== strpos( $source, 'pull:' ) && ( ! isset( $args['log'] ) || false !== $args['log'] )
			? SellAI_Stock_Log::start( 'api', $source, '', 'cli' === $source ? 'cli' : 'api' )
			: 0;
		$args['log_run'] = $log_run;

		$summary = array(
			'received'  => count( $items ),
			'updated'   => 0,
			'unchanged' => 0,
			'skipped'   => 0,
			'failed'    => 0,
		);
		$results = array();

		foreach ( array_values( $items ) as $index => $item ) {
			$result          = self::process_item( $item, $args );
			$result          = array( 'index' => $index ) + $result;
			if ( $log_run && 'error' === $result['status'] && 'product_not_found' !== $result['code'] ) {
				SellAI_Stock_Log::error( $log_run, isset( $result['product_id'] ) ? $result['product_id'] : 0, isset( $result['sku'] ) ? $result['sku'] : '', $result['message'] );
			}
			$results[]       = $result;
			$status          = $result['status'];
			$summary_key     = 'error' === $status ? 'failed' : ( 'would_update' === $status ? 'updated' : $status );
			$summary[ $summary_key ] = isset( $summary[ $summary_key ] ) ? $summary[ $summary_key ] + 1 : 1;
		}

		if ( $log_run ) {
			$not_found = 0;
			foreach ( $results as $r ) {
				if ( isset( $r['code'] ) && in_array( $r['code'], array( 'product_not_found', 'missing_identifier' ), true ) ) {
					++$not_found;
				}
			}
			SellAI_Stock_Log::finish(
				$log_run,
				array(
					'received'  => $summary['received'],
					'updated'   => $summary['updated'],
					'unchanged' => $summary['unchanged'] + $summary['skipped'],
					'failed'    => $summary['failed'] - $not_found,
					'not_found' => $not_found,
				),
				round( microtime( true ) - $started, 2 ),
				'',
				array_values(
					array_filter(
						array_map(
							static function ( $r ) {
								return isset( $r['code'] ) && 'product_not_found' === $r['code'] ? ( isset( $r['sku'] ) && '' !== $r['sku'] ? $r['sku'] : ( isset( $r['product_id'] ) ? '#' . $r['product_id'] : '' ) ) : '';
							},
							$results
						)
					)
				)
			);
		}

		$response = array(
			'success' => 0 === $summary['failed'],
			'dry_run' => (bool) $args['dry_run'],
			'summary' => $summary,
			'results' => $results,
		);

		/**
		 * Fires after a sync batch has been processed.
		 *
		 * @param array $response Result returned to the caller.
		 * @param array $items    Items.
		 * @param array $args     Processing arguments.
		 */
		do_action( 'sellai_stock_after_sync', $response, $items, $args );

		return $response;
	}

	/**
	 * Process a single item.
	 *
	 * @param mixed $item Item.
	 * @param array $args Processing arguments.
	 * @return array
	 */
	private static function process_item( $item, array $args ) {
		/**
		 * Filters a single item before processing.
		 *
		 * @param mixed $item Item.
		 * @param array $args Processing arguments.
		 */
		$item = apply_filters( 'sellai_stock_sync_item', $item, $args );

		if ( ! is_array( $item ) ) {
			return self::error( 'invalid_item', __( 'Item must be a JSON object.', 'sell-ai-stock' ) );
		}

		$sku = isset( $item['sku'] ) && is_scalar( $item['sku'] ) ? wc_clean( (string) $item['sku'] ) : '';

		$product_id = self::resolve_product_id( $item, $sku );
		if ( is_array( $product_id ) ) {
			return $product_id + array( 'sku' => $sku );
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return self::error( 'product_not_found', __( 'Product not found.', 'sell-ai-stock' ), $product_id, $sku );
		}
		if ( $product->is_type( array( 'variable', 'grouped', 'external' ) ) ) {
			return self::error( 'unsupported_product_type', __( 'Stock can be set on simple products and variations only (send the variation SKU or ID instead of the parent).', 'sell-ai-stock' ), $product_id, $sku );
		}
		if ( '' === $sku ) {
			$sku = (string) $product->get_sku();
		}

		// Out-of-order protection.
		$timestamp = null;
		if ( isset( $item['timestamp'] ) && '' !== $item['timestamp'] && null !== $item['timestamp'] ) {
			$timestamp = self::parse_timestamp( $item['timestamp'] );
			if ( null === $timestamp ) {
				return self::error( 'invalid_timestamp', __( 'Timestamp must be a Unix time or an ISO 8601 date.', 'sell-ai-stock' ), $product_id, $sku );
			}
			$last = (float) get_post_meta( $product_id, SellAI_Stock_Product_Stock::META_SYNC_TS, true );
			if ( $last && $timestamp < $last ) {
				return array(
					'status'     => 'skipped',
					'code'       => 'stale_update',
					'message'    => __( 'A newer update has already been applied to this product.', 'sell-ai-stock' ),
					'product_id' => $product_id,
					'sku'        => $sku,
				);
			}
		}

		if ( ! isset( $item['warehouses'] ) || ! is_array( $item['warehouses'] ) ) {
			return self::error( 'invalid_warehouses', __( 'Field "warehouses" must be an array.', 'sell-ai-stock' ), $product_id, $sku );
		}

		$replace = ! empty( $item['replace'] );
		$old     = SellAI_Stock_Product_Stock::get_raw( $product_id );
		$new     = $replace ? array() : $old;
		$create  = array();

		foreach ( $item['warehouses'] as $entry ) {
			if ( ! is_array( $entry ) ) {
				return self::error( 'invalid_warehouses', __( 'Each warehouse entry must be a JSON object.', 'sell-ai-stock' ), $product_id, $sku );
			}

			$raw_id = isset( $entry['warehouse_id'] ) ? $entry['warehouse_id'] : ( isset( $entry['id'] ) ? $entry['id'] : '' );

			/**
			 * Maps an external warehouse code to a registry ID.
			 *
			 * @param string $warehouse_id Warehouse ID from the payload.
			 * @param array  $entry        Warehouse entry.
			 * @param array  $item         Whole item.
			 */
			$wh_id = SellAI_Stock_Warehouses::sanitize_id( apply_filters( 'sellai_stock_map_warehouse_id', is_scalar( $raw_id ) ? (string) $raw_id : '', $entry, $item ) );

			if ( '' === $wh_id ) {
				return self::error( 'invalid_warehouses', __( 'Each warehouse entry needs a "warehouse_id".', 'sell-ai-stock' ), $product_id, $sku );
			}

			if ( ! SellAI_Stock_Warehouses::get( $wh_id ) ) {
				if ( empty( $args['create_missing_warehouses'] ) ) {
					return self::error(
						'unknown_warehouse',
						/* translators: %s: warehouse ID */
						sprintf( __( 'Unknown warehouse "%s". Create it first or send create_missing_warehouses=true.', 'sell-ai-stock' ), $wh_id ),
						$product_id,
						$sku
					);
				}
				$create[ $wh_id ] = array(
					'id'   => $wh_id,
					'name' => isset( $entry['name'] ) && is_scalar( $entry['name'] ) ? (string) $entry['name'] : $wh_id,
				);
			}

			if ( ! isset( $entry['stock'] ) || ! is_numeric( $entry['stock'] ) ) {
				return self::error(
					'invalid_stock',
					/* translators: %s: warehouse ID */
					sprintf( __( 'Warehouse "%s": "stock" must be a number.', 'sell-ai-stock' ), $wh_id ),
					$product_id,
					$sku
				);
			}

			$row = array(
				'stock' => max( 0, (int) wc_stock_amount( $entry['stock'] ) ),
				// Omitted price = keep the current one (also with "replace").
				'price' => isset( $new[ $wh_id ] ) ? $new[ $wh_id ]['price'] : ( isset( $old[ $wh_id ] ) ? $old[ $wh_id ]['price'] : null ),
			);

			if ( array_key_exists( 'price', $entry ) ) {
				if ( null === $entry['price'] || '' === $entry['price'] ) {
					$row['price'] = null;
				} elseif ( is_numeric( $entry['price'] ) && (float) $entry['price'] >= 0 ) {
					$row['price'] = (float) $entry['price'];
				} else {
					return self::error(
						'invalid_price',
						/* translators: %s: warehouse ID */
						sprintf( __( 'Warehouse "%s": "price" must be a non-negative number or null.', 'sell-ai-stock' ), $wh_id ),
						$product_id,
						$sku
					);
				}
			}

			$new[ $wh_id ] = $row;
		}

		$new    = SellAI_Stock_Product_Stock::normalize_entries( $new );
		$status = $new === $old ? 'unchanged' : 'updated';

		if ( 'updated' === $status && ! empty( $args['dry_run'] ) ) {
			$status = 'would_update';
		}

		if ( empty( $args['dry_run'] ) ) {
			if ( $create ) {
				SellAI_Stock_Warehouses::upsert( array_values( $create ) );
			}
			if ( 'updated' === $status ) {
				SellAI_Stock_Product_Stock::save( $product_id, $new, in_array( $args['reason'], array( 'sync', 'admin', 'import' ), true ) ? $args['reason'] : 'sync' );
				if ( ! empty( $args['log_run'] ) ) {
					SellAI_Stock_Log::entries_diff( $args['log_run'], $product_id, $sku, $old, $new );
				}

				/**
				 * Fires after one product has been updated by a sync.
				 *
				 * @param int   $product_id Product or variation ID.
				 * @param array $new        New entries.
				 * @param array $old        Previous entries.
				 * @param array $item       Item.
				 * @param array $args       Processing arguments.
				 */
				do_action( 'sellai_stock_item_synced', $product_id, $new, $old, $item, $args );
			}
			if ( null !== $timestamp ) {
				update_post_meta( $product_id, SellAI_Stock_Product_Stock::META_SYNC_TS, $timestamp );
			}
		}

		$warehouses = array();
		foreach ( $new as $wh_id => $row ) {
			$warehouses[] = array(
				'warehouse_id' => (string) $wh_id,
				'stock'        => $row['stock'],
				'price'        => $row['price'],
			);
		}

		return array(
			'status'      => $status,
			'product_id'  => $product_id,
			'sku'         => $sku,
			'total_stock' => SellAI_Stock_Product_Stock::total( $new ),
			'warehouses'  => $warehouses,
		);
	}

	/**
	 * Resolve the product ID from product_id and/or sku.
	 *
	 * @param array  $item Item.
	 * @param string $sku  Cleaned SKU.
	 * @return int|array Product ID or an error array.
	 */
	private static function resolve_product_id( array $item, $sku ) {
		$by_id  = isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0;
		$by_sku = '' !== $sku ? (int) wc_get_product_id_by_sku( $sku ) : 0;

		if ( $by_id && $by_sku && $by_id !== $by_sku ) {
			return self::error( 'identifier_mismatch', __( 'The "sku" and "product_id" point to different products.', 'sell-ai-stock' ), $by_id );
		}

		$product_id = $by_id ? $by_id : $by_sku;

		/**
		 * Resolves the product for an item. Use it to match on other identifiers
		 * such as EAN or an ERP product ID.
		 *
		 * @param int   $product_id Resolved ID (0 when not found).
		 * @param array $item       Item.
		 */
		$product_id = absint( apply_filters( 'sellai_stock_resolve_product_id', $product_id, $item ) );

		if ( ! $product_id ) {
			if ( ! $by_id && '' === $sku ) {
				return self::error( 'missing_identifier', __( 'Send "sku" or "product_id".', 'sell-ai-stock' ) );
			}
			return self::error( 'product_not_found', __( 'Product not found.', 'sell-ai-stock' ), $by_id );
		}

		return $product_id;
	}

	/**
	 * Parse a Unix or ISO 8601 timestamp.
	 *
	 * @param mixed $value Raw value.
	 * @return float|null
	 */
	private static function parse_timestamp( $value ) {
		if ( is_numeric( $value ) ) {
			$ts = (float) $value;
			// Milliseconds.
			return $ts > 100000000000 ? $ts / 1000 : $ts;
		}
		if ( is_string( $value ) ) {
			$ts = strtotime( $value );
			return false === $ts ? null : (float) $ts;
		}
		return null;
	}

	/**
	 * Build an error result.
	 *
	 * @param string $code       Error code.
	 * @param string $message    Message.
	 * @param int    $product_id Product ID, if known.
	 * @param string $sku        SKU, if known.
	 * @return array
	 */
	private static function error( $code, $message, $product_id = 0, $sku = '' ) {
		$out = array(
			'status'  => 'error',
			'code'    => $code,
			'message' => $message,
		);
		if ( $product_id ) {
			$out['product_id'] = (int) $product_id;
		}
		if ( '' !== $sku ) {
			$out['sku'] = $sku;
		}
		return $out;
	}
}
