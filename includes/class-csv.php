<?php
/**
 * CSV export and import of warehouse stock and prices.
 *
 * File format (one row per simple product or variation):
 *
 *   product_id;parent_id;sku;name;stock:WAW;price:WAW;stock:KRK;price:KRK
 *   123;0;ABC-1;Cable;12;49,99;3;
 *
 * - Products are matched by product_id, or by sku when product_id is empty.
 * - Only warehouses that have a column in the file are touched; others stay as they are.
 * - Empty stock = the product is not sold from that warehouse (removed).
 * - Empty price = the regular product price. Without a price column the price is kept.
 * - Polish headers "stan:WAW" / "cena:WAW" are accepted too.
 * - Separator ";" , "," or tab (detected); decimals with comma or dot.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * CSV export / import.
 */
final class SellAI_Stock_CSV {

	const MAX_ROWS = 50000;

	/*
	|--------------------------------------------------------------------------
	| Export
	|--------------------------------------------------------------------------
	*/

	/**
	 * Write the CSV for the given products to a stream.
	 *
	 * @param resource $out        Output stream.
	 * @param int[]    $ids        Parent product IDs (simple or variable), in order.
	 * @param string   $delimiter  ";" or ",".
	 * @param bool     $header     Whether to write the header row (and BOM).
	 */
	public static function export( $out, array $ids, $delimiter = ';', $header = true ) {
		$warehouses = SellAI_Stock_Warehouses::all();
		$decimal    = ';' === $delimiter ? ',' : '.';
		if ( $header ) {
			fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- BOM for Excel.
			$cols = array( 'product_id', 'parent_id', 'sku', 'name' );
			foreach ( array_keys( $warehouses ) as $wh_id ) {
				$cols[] = 'stock:' . $wh_id;
				$cols[] = 'price:' . $wh_id;
			}
			fputcsv( $out, $cols, $delimiter, '"', '\\' );
		}
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			$items = $product->is_type( 'variable' ) ? $product->get_children() : array( $product->get_id() );
			foreach ( $items as $item_id ) {
				$item = $item_id === $product->get_id() ? $product : wc_get_product( $item_id );
				if ( ! $item ) {
					continue;
				}
				$raw  = SellAI_Stock_Product_Stock::get_raw( $item->get_id() );
				$name = $item->is_type( 'variation' ) ? $product->get_name() . ' – ' . wc_get_formatted_variation( $item, true, false, false ) : $item->get_name();
				$row  = array( $item->get_id(), $item->get_parent_id(), self::cell( $item->get_sku() ), self::cell( wp_strip_all_tags( $name ) ) );
				foreach ( array_keys( $warehouses ) as $wh_id ) {
					$entry = isset( $raw[ $wh_id ] ) ? $raw[ $wh_id ] : null;
					$row[] = null !== $entry ? $entry['stock'] : '';
					$row[] = null !== $entry && null !== $entry['price'] ? str_replace( '.', $decimal, (string) $entry['price'] ) : '';
				}
				fputcsv( $out, $row, $delimiter, '"', '\\' );
			}
		}
	}

	/**
	 * Protect text cells against spreadsheet formula injection.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function cell( $value ) {
		$value = (string) $value;
		return '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ? "'" . $value : $value;
	}

	/*
	|--------------------------------------------------------------------------
	| Import
	|--------------------------------------------------------------------------
	*/

	/**
	 * Parse a CSV file.
	 *
	 * @param string $path File path.
	 * @return array|WP_Error {
	 *     @type string[] $warehouses Known warehouse IDs found in the header.
	 *     @type string[] $unknown    Warehouse IDs in the header that are not in the registry.
	 *     @type array    $rows       [ line, product_id, sku, cells => [ WH => [ stock => string, price? => string ] ] ].
	 * }
	 */
	public static function parse( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fh = fopen( $path, 'r' );
		if ( ! $fh ) {
			return new WP_Error( 'sellai_stock_csv_read', __( 'The file could not be read.', 'sell-ai-stock' ) );
		}
		$first = (string) fgets( $fh );
		$first = preg_replace( '/^\xEF\xBB\xBF/', '', $first );
		$delim = self::detect_delimiter( $first );
		$head  = str_getcsv( trim( $first, "\r\n" ), $delim, '"', '\\' );

		$registry = SellAI_Stock_Warehouses::all();
		$cols     = array(
			'product_id' => null,
			'sku'        => null,
		);
		$wh_cols  = array();
		$unknown  = array();
		foreach ( $head as $i => $name ) {
			$name = strtolower( trim( (string) $name ) );
			if ( in_array( $name, array( 'product_id', 'id' ), true ) ) {
				$cols['product_id'] = $i;
			} elseif ( 'sku' === $name ) {
				$cols['sku'] = $i;
			} elseif ( preg_match( '/^(stock|stan|price|cena):(.+)$/', $name, $m ) ) {
				// Warehouse IDs are case sensitive: take them from the original header.
				$wh_raw = trim( substr( trim( (string) $head[ $i ] ), strlen( $m[1] ) + 1 ) );
				$wh_id  = SellAI_Stock_Warehouses::sanitize_id( $wh_raw );
				if ( ! isset( $registry[ $wh_id ] ) ) {
					$unknown[ $wh_raw ] = true;
					continue;
				}
				$wh_cols[ $wh_id ][ in_array( $m[1], array( 'stock', 'stan' ), true ) ? 'stock' : 'price' ] = $i;
			}
		}

		if ( null === $cols['product_id'] && null === $cols['sku'] ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new WP_Error( 'sellai_stock_csv_header', __( 'The first row must contain a "product_id" or "sku" column.', 'sell-ai-stock' ) );
		}
		// A price column alone cannot say whether the product is sold from the warehouse.
		foreach ( $wh_cols as $wh_id => $c ) {
			if ( ! isset( $c['stock'] ) ) {
				unset( $wh_cols[ $wh_id ] );
				$unknown[ 'price:' . $wh_id . ' (' . __( 'no stock column', 'sell-ai-stock' ) . ')' ] = true;
			}
		}
		if ( ! $wh_cols ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new WP_Error( 'sellai_stock_csv_header', __( 'No warehouse columns found. Use "stock:WAREHOUSE_ID" and optionally "price:WAREHOUSE_ID" (IDs from the warehouse registry).', 'sell-ai-stock' ) );
		}

		$rows = array();
		$line = 1;
		while ( false !== ( $data = fgetcsv( $fh, 0, $delim, '"', '\\' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			++$line;
			if ( array( null ) === $data || '' === trim( implode( '', $data ) ) ) {
				continue;
			}
			if ( count( $rows ) >= self::MAX_ROWS ) {
				break;
			}
			$row = array(
				'line'       => $line,
				'product_id' => null !== $cols['product_id'] && isset( $data[ $cols['product_id'] ] ) ? absint( $data[ $cols['product_id'] ] ) : 0,
				'sku'        => null !== $cols['sku'] && isset( $data[ $cols['sku'] ] ) ? wc_clean( ltrim( (string) $data[ $cols['sku'] ], "'" ) ) : '',
				'cells'      => array(),
			);
			foreach ( $wh_cols as $wh_id => $c ) {
				$cell = array( 'stock' => isset( $data[ $c['stock'] ] ) ? trim( (string) $data[ $c['stock'] ] ) : '' );
				if ( isset( $c['price'] ) ) {
					$cell['price'] = isset( $data[ $c['price'] ] ) ? trim( (string) $data[ $c['price'] ] ) : '';
				}
				$row['cells'][ $wh_id ] = $cell;
			}
			$rows[] = $row;
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return array(
			'warehouses' => array_keys( $wh_cols ),
			'unknown'    => array_keys( $unknown ),
			'rows'       => $rows,
			'truncated'  => count( $rows ) >= self::MAX_ROWS,
		);
	}

	/**
	 * Separator of the header line.
	 *
	 * @param string $line Header line.
	 * @return string
	 */
	private static function detect_delimiter( $line ) {
		$best  = ';';
		$count = -1;
		foreach ( array( ';', ',', "\t" ) as $d ) {
			$n = substr_count( $line, $d );
			if ( $n > $count ) {
				$best  = $d;
				$count = $n;
			}
		}
		return $best;
	}

	/**
	 * Compare the file with the current data and, optionally, save it.
	 *
	 * @param array $parsed  Result of parse().
	 * @param bool  $apply   Save the changes.
	 * @param int   $log_run Run of the data exchange log (0 = no logging).
	 * @return array{rows:int,changed:int,unchanged:int,failed:int,not_found:int,unmatched:array,errors:array,changes:array}
	 */
	public static function run( array $parsed, $apply = false, $log_run = 0 ) {
		$result = array(
			'rows'      => count( $parsed['rows'] ),
			'changed'   => 0,
			'unchanged' => 0,
			'failed'    => 0,
			'not_found' => 0,
			'unmatched' => array(),
			'errors'    => array(),
			'changes'   => array(),
		);
		$seen   = array();

		foreach ( $parsed['rows'] as $row ) {
			$id = $row['product_id'] ? $row['product_id'] : ( '' !== $row['sku'] ? (int) wc_get_product_id_by_sku( $row['sku'] ) : 0 );
			$product = $id ? wc_get_product( $id ) : null;
			if ( ! $product ) {
				self::error( $result, $row, __( 'Product not found.', 'sell-ai-stock' ) );
				++$result['not_found'];
				if ( count( $result['unmatched'] ) < 500 ) {
					$result['unmatched'][] = $row['product_id'] ? '#' . $row['product_id'] : $row['sku'];
				}
				continue;
			}
			if ( $product->is_type( array( 'variable', 'grouped', 'external' ) ) ) {
				self::error( $result, $row, __( 'Stock is set on variations, not on the variable product.', 'sell-ai-stock' ) );
				continue;
			}
			if ( isset( $seen[ $id ] ) ) {
				/* translators: %d: line number */
				self::error( $result, $row, sprintf( __( 'Duplicate of line %d.', 'sell-ai-stock' ), $seen[ $id ] ) );
				continue;
			}
			$seen[ $id ] = $row['line'];

			$current = SellAI_Stock_Product_Stock::get_raw( $id );
			$new     = $current;
			$error   = '';
			foreach ( $row['cells'] as $wh_id => $cell ) {
				$stock = SellAI_Stock_Product_Stock::parse_decimal( $cell['stock'] );
				if ( '' === $stock ) {
					unset( $new[ $wh_id ] );
					continue;
				}
				if ( false === $stock || (float) $stock < 0 || floor( (float) $stock ) !== (float) $stock ) {
					/* translators: %s: warehouse ID */
					$error = sprintf( __( '%s: stock must be a whole number ≥ 0.', 'sell-ai-stock' ), $wh_id );
					break;
				}
				$price = isset( $cell['price'] ) ? SellAI_Stock_Product_Stock::parse_decimal( $cell['price'] ) : null;
				if ( false === $price || ( is_string( $price ) && '' !== $price && (float) $price < 0 ) ) {
					/* translators: %s: warehouse ID */
					$error = sprintf( __( '%s: price must be a number ≥ 0 or empty.', 'sell-ai-stock' ), $wh_id );
					break;
				}
				$new[ $wh_id ] = array(
					'stock' => (int) $stock,
					// No price column: keep the current price.
					'price' => null === $price ? ( isset( $current[ $wh_id ] ) ? $current[ $wh_id ]['price'] : null ) : ( '' === $price ? null : (float) $price ),
				);
			}
			if ( '' !== $error ) {
				self::error( $result, $row, $error );
				continue;
			}

			$new = SellAI_Stock_Product_Stock::normalize_entries( $new );
			if ( $new === $current ) {
				++$result['unchanged'];
				continue;
			}
			++$result['changed'];
			if ( count( $result['changes'] ) < 50 ) {
				$result['changes'][] = array(
					'line'   => $row['line'],
					'id'     => $id,
					'sku'    => (string) $product->get_sku(),
					'before' => self::describe( $current, $parsed['warehouses'] ),
					'after'  => self::describe( $new, $parsed['warehouses'] ),
				);
			}
			if ( $apply ) {
				SellAI_Stock_Product_Stock::save( $id, $new, 'import' );
				if ( $log_run ) {
					SellAI_Stock_Log::entries_diff( $log_run, $id, (string) $product->get_sku(), $current, $new );
				}
			}
		}
		if ( $log_run ) {
			$not_found = __( 'Product not found.', 'sell-ai-stock' );
			foreach ( $result['errors'] as $e ) {
				if ( $e['message'] !== $not_found ) {
					/* translators: 1: line number, 2: message */
					SellAI_Stock_Log::error( $log_run, 0, $e['ref'], sprintf( __( 'Line %1$d: %2$s', 'sell-ai-stock' ), $e['line'], $e['message'] ) );
				}
			}
		}
		return $result;
	}

	/**
	 * Apply a parsed file and record it in the data exchange log.
	 *
	 * @param array  $parsed  Result of parse().
	 * @param string $name    File name.
	 * @param string $trigger manual|cli.
	 * @return array Result of run().
	 */
	public static function import( array $parsed, $name, $trigger = 'manual' ) {
		$started = microtime( true );
		$log_run = SellAI_Stock_Log::start( 'csv', 'csv', $name, $trigger );
		$result  = self::run( $parsed, true, $log_run );
		SellAI_Stock_Log::finish(
			$log_run,
			array(
				'received'  => $result['rows'],
				'updated'   => $result['changed'],
				'unchanged' => $result['unchanged'],
				'failed'    => $result['failed'] - $result['not_found'],
				'not_found' => $result['not_found'],
			),
			round( microtime( true ) - $started, 2 ),
			'',
			$result['unmatched']
		);
		return $result;
	}

	/**
	 * Count an error (the first 100 messages are kept).
	 *
	 * @param array  $result  Result (by reference).
	 * @param array  $row     Row.
	 * @param string $message Message.
	 */
	private static function error( array &$result, array $row, $message ) {
		++$result['failed'];
		if ( count( $result['errors'] ) < 100 ) {
			$result['errors'][] = array(
				'line'    => $row['line'],
				'ref'     => $row['product_id'] ? (string) $row['product_id'] : $row['sku'],
				'message' => $message,
			);
		}
	}

	/**
	 * Short text of the file's warehouses, e.g. "WAW 5 @ 49.99, KRK —".
	 *
	 * @param array    $entries    Entries.
	 * @param string[] $warehouses Warehouses in the file.
	 * @return string
	 */
	private static function describe( array $entries, array $warehouses ) {
		$parts = array();
		foreach ( $warehouses as $wh_id ) {
			if ( ! isset( $entries[ $wh_id ] ) ) {
				$parts[] = $wh_id . ' —';
			} else {
				$parts[] = $wh_id . ' ' . $entries[ $wh_id ]['stock'] . ( null !== $entries[ $wh_id ]['price'] ? ' @ ' . wc_format_localized_price( $entries[ $wh_id ]['price'] ) : '' );
			}
		}
		return implode( ', ', $parts );
	}
}
