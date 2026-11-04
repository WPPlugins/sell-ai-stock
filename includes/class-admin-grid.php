<?php
/**
 * "Stock & prices" tab: one editable table for all products and variations.
 *
 * Rows are products (simple) and variations (grouped under their parent); columns are
 * the warehouses of the registry with a stock and a price field each. Only changed rows
 * are saved, through SellAI_Stock_Product_Stock::save(), so the WooCommerce stock total,
 * hooks and webhooks behave as everywhere else.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stock & prices table.
 */
final class SellAI_Stock_Admin_Grid {

	const NONCE = 'sellai_stock_grid';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_sellai_stock_grid_save', array( __CLASS__, 'ajax_save' ) );
	}

	/**
	 * Current filters from the query string.
	 *
	 * @return array
	 */
	public static function filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$per_page = isset( $_GET['per_page'] ) ? absint( $_GET['per_page'] ) : 50;
		$filters  = array(
			's'        => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'cat'      => isset( $_GET['product_cat'] ) ? sanitize_title( wp_unslash( $_GET['product_cat'] ) ) : '',
			'has'      => isset( $_GET['has'] ) ? sanitize_key( $_GET['has'] ) : '',
			'paged'    => isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1,
			'per_page' => in_array( $per_page, array( 20, 50, 100 ), true ) ? $per_page : 50,
		);
		// phpcs:enable
		return $filters;
	}

	/**
	 * Parent product IDs (simple or variable) that have warehouse data on themselves or a variation.
	 *
	 * @return int[]
	 */
	private static function ids_with_data() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT IF( p.post_type = 'product_variation', p.post_parent, p.ID )
				FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_type IN ( 'product', 'product_variation' ) AND m.meta_value <> ''",
				SellAI_Stock_Product_Stock::META
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Products for the current page.
	 *
	 * @param array $f Filters.
	 * @return array{ids:int[],total:int,pages:int}
	 */
	public static function query( array $f ) {
		$args = array(
			'post_type'      => 'product',
			'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'posts_per_page' => $f['per_page'],
			'paged'          => $f['paged'],
			'orderby'        => 'title',
			'order'          => 'ASC',
			'fields'         => 'ids',
			'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => 'product_type',
					'field'    => 'slug',
					'terms'    => array( 'simple', 'variable' ),
				),
			),
		);
		if ( '' !== $f['cat'] ) {
			$args['tax_query'][] = array(
				'taxonomy' => 'product_cat',
				'field'    => 'slug',
				'terms'    => array( $f['cat'] ),
			);
		}

		$include = null;
		if ( '' !== $f['s'] ) {
			// Title, content and SKU, variations included (their parents are returned too).
			$include = WC_Data_Store::load( 'product' )->search_products( $f['s'], '', true, true );
			$include = $include ? $include : array( 0 );
		}
		if ( in_array( $f['has'], array( 'yes', 'no' ), true ) ) {
			$with = self::ids_with_data();
			if ( 'yes' === $f['has'] ) {
				$include = null === $include ? ( $with ? $with : array( 0 ) ) : array_values( array_intersect( $include, $with ) );
				$include = $include ? $include : array( 0 );
			} elseif ( $with ) {
				$args['post__not_in'] = $with; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
			}
		}
		if ( null !== $include ) {
			$args['post__in'] = $include;
		}

		$query = new WP_Query( $args );
		return array(
			'ids'   => array_map( 'intval', $query->posts ),
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
		);
	}

	/**
	 * Render the tab.
	 */
	public static function render() {
		if ( ! SellAI_Stock_Warehouses::all() ) {
			echo '<div class="sellai-stock-empty"><strong>' . esc_html__( 'Add a warehouse first.', 'sell-ai-stock' ) . '</strong> ' . esc_html__( 'The table has one stock and one price column per warehouse.', 'sell-ai-stock' ) . ' <a class="button button-primary" href="' . esc_url( SellAI_Stock_Admin::url( 'warehouses' ) ) . '">' . esc_html__( 'Add warehouses', 'sell-ai-stock' ) . '</a></div>';
			return;
		}
		$f          = self::filters();
		$result     = self::query( $f );
		$warehouses = SellAI_Stock_Warehouses::all();
		$tax_label  = wc_tax_enabled() ? ( wc_prices_include_tax() ? __( 'gross', 'sell-ai-stock' ) : __( 'net', 'sell-ai-stock' ) ) : '';
		$cats       = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);
		SellAI_Stock_Admin_CSV::render( $f );
		?>
		<form method="get" class="sellai-stock-grid-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( SellAI_Stock_Admin::PAGE ); ?>">
			<input type="hidden" name="tab" value="stock">
			<label class="screen-reader-text" for="sellai-grid-s"><?php esc_html_e( 'Search', 'sell-ai-stock' ); ?></label>
			<input type="search" id="sellai-grid-s" name="s" value="<?php echo esc_attr( $f['s'] ); ?>" placeholder="<?php esc_attr_e( 'Name or SKU', 'sell-ai-stock' ); ?>">
			<select name="product_cat" aria-label="<?php esc_attr_e( 'Category', 'sell-ai-stock' ); ?>">
				<option value=""><?php esc_html_e( 'All categories', 'sell-ai-stock' ); ?></option>
				<?php foreach ( is_array( $cats ) ? $cats : array() as $cat ) : ?>
					<option value="<?php echo esc_attr( $cat->slug ); ?>" <?php selected( $f['cat'], $cat->slug ); ?>><?php echo esc_html( $cat->name ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="has" aria-label="<?php esc_attr_e( 'Warehouses', 'sell-ai-stock' ); ?>">
				<option value=""><?php esc_html_e( 'All products', 'sell-ai-stock' ); ?></option>
				<option value="yes" <?php selected( $f['has'], 'yes' ); ?>><?php esc_html_e( 'With warehouses', 'sell-ai-stock' ); ?></option>
				<option value="no" <?php selected( $f['has'], 'no' ); ?>><?php esc_html_e( 'Without warehouses', 'sell-ai-stock' ); ?></option>
			</select>
			<select name="per_page" aria-label="<?php esc_attr_e( 'Per page', 'sell-ai-stock' ); ?>">
				<?php foreach ( array( 20, 50, 100 ) as $n ) : ?>
					<option value="<?php echo esc_attr( (string) $n ); ?>" <?php selected( $f['per_page'], $n ); ?>>
						<?php
						/* translators: %d: number of products */
						echo esc_html( sprintf( __( '%d per page', 'sell-ai-stock' ), $n ) );
						?>
					</option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'sell-ai-stock' ); ?></button>
		</form>

		<?php if ( ! $warehouses ) : ?>
			<p><?php esc_html_e( 'No warehouses defined yet.', 'sell-ai-stock' ); ?> <a href="<?php echo esc_url( SellAI_Stock_Admin::url( 'warehouses' ) ); ?>"><?php esc_html_e( 'Add warehouses', 'sell-ai-stock' ); ?></a></p>
			<?php
			return;
		endif;
		?>

		<p class="description">
			<?php esc_html_e( 'Empty stock = the product is not sold from that warehouse. Empty price = the regular product price. Only changed rows are saved; the WooCommerce stock is updated to the warehouse total. Enter moves to the next row.', 'sell-ai-stock' ); ?>
		</p>

		<div class="sellai-stock-grid-wrap">
			<table class="widefat sellai-stock-grid" id="sellai-stock-grid">
				<thead>
					<tr>
						<th rowspan="2" class="sellai-grid-product"><?php esc_html_e( 'Product', 'sell-ai-stock' ); ?></th>
						<th rowspan="2" class="sellai-grid-num"><?php esc_html_e( 'Product price', 'sell-ai-stock' ); ?></th>
						<?php foreach ( $warehouses as $wh ) : ?>
							<th colspan="2" class="sellai-grid-wh<?php echo $wh['enabled'] ? '' : ' is-inactive'; ?>">
								<?php echo esc_html( $wh['name'] ); ?> <code><?php echo esc_html( $wh['id'] ); ?></code>
								<?php echo $wh['enabled'] ? '' : '<br><span class="sellai-stock-muted">' . esc_html__( 'inactive', 'sell-ai-stock' ) . '</span>'; ?>
							</th>
						<?php endforeach; ?>
						<th rowspan="2" class="sellai-grid-num"><?php esc_html_e( 'Total', 'sell-ai-stock' ); ?></th>
					</tr>
					<tr>
						<?php foreach ( $warehouses as $wh ) : ?>
							<th class="sellai-grid-sub"><?php esc_html_e( 'Stock', 'sell-ai-stock' ); ?></th>
							<th class="sellai-grid-sub"><?php echo esc_html( '' !== $tax_label ? sprintf( /* translators: %s: gross or net */ __( 'Price (%s)', 'sell-ai-stock' ), $tax_label ) : __( 'Price', 'sell-ai-stock' ) ); ?></th>
						<?php endforeach; ?>
					</tr>
				</thead>
				<tbody>
					<?php
					if ( ! $result['ids'] ) {
						echo '<tr><td colspan="' . esc_attr( (string) ( 3 + 2 * count( $warehouses ) ) ) . '">' . esc_html__( 'No products found.', 'sell-ai-stock' ) . '</td></tr>';
					}
					foreach ( $result['ids'] as $id ) {
						$product = wc_get_product( $id );
						if ( ! $product ) {
							continue;
						}
						if ( $product->is_type( 'variable' ) ) {
							self::render_parent_row( $product, count( $warehouses ) );
							foreach ( $product->get_children() as $child_id ) {
								$variation = wc_get_product( $child_id );
								if ( $variation ) {
									self::render_row( $variation, $warehouses, true );
								}
							}
						} else {
							self::render_row( $product, $warehouses, false );
						}
					}
					?>
				</tbody>
			</table>
		</div>

		<div class="sellai-stock-grid-bar">
			<?php self::pagination( $f, $result ); ?>
			<span class="sellai-stock-grid-status" id="sellai-stock-grid-status" aria-live="polite"></span>
			<button type="button" class="button button-primary" id="sellai-stock-grid-save" disabled><?php esc_html_e( 'Save changes', 'sell-ai-stock' ); ?></button>
		</div>
		<?php
	}

	/**
	 * Header row of a variable product.
	 *
	 * @param WC_Product $product  Variable product.
	 * @param int        $wh_count Number of warehouses.
	 */
	private static function render_parent_row( $product, $wh_count ) {
		?>
		<tr class="sellai-grid-parent">
			<td colspan="<?php echo esc_attr( (string) ( 3 + 2 * $wh_count ) ); ?>">
				<a href="<?php echo esc_url( get_edit_post_link( $product->get_id() ) ); ?>"><strong><?php echo esc_html( $product->get_name() ); ?></strong></a>
				<?php if ( $product->get_sku() ) : ?>
					<code><?php echo esc_html( $product->get_sku() ); ?></code>
				<?php endif; ?>
				<span class="sellai-stock-muted"><?php esc_html_e( 'variable product', 'sell-ai-stock' ); ?></span>
			</td>
		</tr>
		<?php
	}

	/**
	 * Editable row of a simple product or a variation.
	 *
	 * @param WC_Product $product      Product or variation.
	 * @param array      $warehouses   Registry.
	 * @param bool       $is_variation Indent as a variation.
	 */
	private static function render_row( $product, array $warehouses, $is_variation ) {
		$raw   = SellAI_Stock_Product_Stock::get_raw( $product->get_id() );
		$price = $product->get_regular_price();
		$name  = $is_variation ? wc_get_formatted_variation( $product, true, false, false ) : $product->get_name();
		$edit  = get_edit_post_link( $is_variation ? $product->get_parent_id() : $product->get_id() );
		?>
		<tr class="sellai-grid-row<?php echo $is_variation ? ' is-variation' : ''; ?>" data-id="<?php echo esc_attr( (string) $product->get_id() ); ?>" data-orig="<?php echo esc_attr( (string) wp_json_encode( $raw ) ); ?>">
			<td class="sellai-grid-product">
				<a href="<?php echo esc_url( (string) $edit ); ?>"><?php echo esc_html( '' !== $name ? $name : '#' . $product->get_id() ); ?></a>
				<?php if ( $product->get_sku() ) : ?>
					<br><code><?php echo esc_html( $product->get_sku() ); ?></code>
				<?php endif; ?>
			</td>
			<td class="sellai-grid-num"><?php echo '' !== $price ? wp_kses_post( wc_price( (float) $price ) ) : '—'; ?></td>
			<?php
			foreach ( $warehouses as $wh_id => $wh ) :
				$entry = isset( $raw[ $wh_id ] ) ? $raw[ $wh_id ] : null;
				?>
				<td class="sellai-grid-cell<?php echo $wh['enabled'] ? '' : ' is-inactive'; ?>">
					<input type="number" min="0" step="1" class="sellai-grid-stock" data-wh="<?php echo esc_attr( $wh_id ); ?>" value="<?php echo esc_attr( null !== $entry ? (string) $entry['stock'] : '' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: warehouse, 2: product */ __( 'Stock in %1$s: %2$s', 'sell-ai-stock' ), $wh['name'], wp_strip_all_tags( $name ) ) ); ?>">
				</td>
				<td class="sellai-grid-cell<?php echo $wh['enabled'] ? '' : ' is-inactive'; ?>">
					<input type="text" inputmode="decimal" class="sellai-grid-price" data-wh="<?php echo esc_attr( $wh_id ); ?>" value="<?php echo esc_attr( null !== $entry && null !== $entry['price'] ? wc_format_localized_price( $entry['price'] ) : '' ); ?>" data-default="<?php echo esc_attr( '' !== $price ? wc_format_localized_price( $price ) : '' ); ?>" placeholder="<?php echo esc_attr( null !== $entry && '' !== $price ? wc_format_localized_price( $price ) : '' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: warehouse, 2: product */ __( 'Price in %1$s: %2$s', 'sell-ai-stock' ), $wh['name'], wp_strip_all_tags( $name ) ) ); ?>">
				</td>
			<?php endforeach; ?>
			<td class="sellai-grid-num sellai-grid-total"><?php echo $raw ? esc_html( (string) SellAI_Stock_Product_Stock::total( $raw ) ) : '—'; ?></td>
		</tr>
		<?php
	}

	/**
	 * Page links.
	 *
	 * @param array $f      Filters.
	 * @param array $result Query result.
	 */
	private static function pagination( array $f, array $result ) {
		$base = SellAI_Stock_Admin::url(
			'stock',
			array_filter(
				array(
					's'           => $f['s'],
					'product_cat' => $f['cat'],
					'has'         => $f['has'],
					'per_page'    => 50 === $f['per_page'] ? '' : $f['per_page'],
				)
			)
		);
		echo '<span class="sellai-stock-grid-pages">';
		echo esc_html(
			sprintf(
				/* translators: %d: number of products */
				_n( '%d product', '%d products', $result['total'], 'sell-ai-stock' ),
				$result['total']
			)
		);
		if ( $result['pages'] > 1 ) {
			echo ' &nbsp; ';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'      => add_query_arg( 'paged', '%#%', $base ),
						'format'    => '',
						'current'   => $f['paged'],
						'total'     => $result['pages'],
						'prev_text' => '&laquo;',
						'next_text' => '&raquo;',
					)
				)
			);
		}
		echo '</span>';
	}

	/**
	 * AJAX: save changed rows.
	 *
	 * Request: rows = JSON [ { id, orig: {...}, cells: { WH: { stock: "5"|"", price: "1,5"|"" } } } ].
	 * Response: per row { id, status: saved|unchanged|conflict|error, message, total }.
	 */
	public static function ajax_save() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) || ! current_user_can( SellAI_Stock_Admin::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Please refresh the page.', 'sell-ai-stock' ) ), 403 );
		}
		// Decoded JSON; every value is validated below.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$rows = isset( $_POST['rows'] ) ? json_decode( wp_unslash( $_POST['rows'] ), true ) : null;
		if ( ! is_array( $rows ) || count( $rows ) > 500 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid data.', 'sell-ai-stock' ) ), 400 );
		}

		$registry = SellAI_Stock_Warehouses::all();
		$out      = array();

		foreach ( $rows as $row ) {
			$id = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
			if ( ! $id || ! current_user_can( 'edit_product', wp_get_post_parent_id( $id ) ? wp_get_post_parent_id( $id ) : $id ) ) {
				continue;
			}
			$current = SellAI_Stock_Product_Stock::get_raw( $id );
			$orig    = isset( $row['orig'] ) && is_array( $row['orig'] ) ? SellAI_Stock_Product_Stock::normalize_entries( $row['orig'] ) : array();

			// Someone (API, pull, order) changed this product after the page was loaded.
			if ( $orig !== $current ) {
				$out[] = array(
					'id'      => $id,
					'status'  => 'conflict',
					'message' => __( 'Changed elsewhere after this page was loaded. Reload the page to see the current values.', 'sell-ai-stock' ),
				);
				continue;
			}

			$entries = array();
			$error   = '';
			$cells   = isset( $row['cells'] ) && is_array( $row['cells'] ) ? $row['cells'] : array();
			foreach ( $cells as $wh_id => $cell ) {
				$wh_id = SellAI_Stock_Warehouses::sanitize_id( $wh_id );
				if ( '' === $wh_id || ! isset( $registry[ $wh_id ] ) || ! is_array( $cell ) ) {
					continue;
				}
				$stock = isset( $cell['stock'] ) ? trim( (string) $cell['stock'] ) : '';
				$price = isset( $cell['price'] ) ? trim( (string) $cell['price'] ) : '';
				if ( '' === $stock ) {
					if ( '' !== $price ) {
						/* translators: %s: warehouse name */
						$error = sprintf( __( '%s: enter a stock to set a price.', 'sell-ai-stock' ), $registry[ $wh_id ]['name'] );
					}
					continue;
				}
				$price_dec = SellAI_Stock_Product_Stock::parse_decimal( $price );
				if ( ! is_numeric( $stock ) || (float) $stock < 0 || false === $price_dec || ( '' !== $price_dec && (float) $price_dec < 0 ) ) {
					/* translators: %s: warehouse name */
					$error = sprintf( __( '%s: stock and price must be non-negative numbers.', 'sell-ai-stock' ), $registry[ $wh_id ]['name'] );
					continue;
				}
				$entries[ $wh_id ] = array(
					'stock' => (int) wc_stock_amount( $stock ),
					'price' => '' === $price_dec ? null : (float) $price_dec,
				);
			}
			if ( '' !== $error ) {
				$out[] = array(
					'id'      => $id,
					'status'  => 'error',
					'message' => $error,
				);
				continue;
			}

			// Keep data of warehouses that are no longer in the registry (not shown in the table).
			foreach ( $current as $wh_id => $entry ) {
				if ( ! isset( $registry[ $wh_id ] ) ) {
					$entries[ $wh_id ] = $entry;
				}
			}

			// Values were validated above; save() syncs the WooCommerce stock and fires the usual hooks.
			$changed = SellAI_Stock_Product_Stock::save( $id, $entries, 'admin' );
			$after   = SellAI_Stock_Product_Stock::get_raw( $id );
			$out[]   = array(
				'id'      => $id,
				'status'  => $changed ? 'saved' : 'unchanged',
				'message' => '',
				'total'   => $after ? SellAI_Stock_Product_Stock::total( $after ) : null,
				'orig'    => (object) $after,
			);
		}

		wp_send_json_success( array( 'rows' => $out ) );
	}
}
