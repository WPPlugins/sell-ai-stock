<?php
/**
 * Warehouse stock in the product editor: "Warehouses" tab for simple products and
 * a warehouse table inside every variation.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product and variation panels.
 */
final class SellAI_Stock_Admin_Product {

	const NONCE = 'sellai_stock_product';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ), 20 );

		add_action( 'woocommerce_product_after_variable_attributes', array( __CLASS__, 'variation_panel' ), 20, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation' ), 20, 2 );
	}

	/**
	 * Add the tab for simple products (variations have their own table).
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public static function tab( $tabs ) {
		$tabs['sellai_stock'] = array(
			'label'    => __( 'Warehouses', 'sell-ai-stock' ),
			'target'   => 'sellai_stock_product_data',
			'class'    => array( 'show_if_simple' ),
			'priority' => 25,
		);
		return $tabs;
	}

	/**
	 * Render the simple product panel.
	 */
	public static function panel() {
		global $post;
		$product_id = $post ? (int) $post->ID : 0;
		?>
		<div id="sellai_stock_product_data" class="panel woocommerce_options_panel hidden">
			<?php wp_nonce_field( self::NONCE, 'sellai_stock_product_nonce' ); ?>
			<div class="sellai-stock-product">
				<?php self::render_table( $product_id, 'sellai_stock' ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the table inside a variation.
	 *
	 * @param int     $loop           Variation index.
	 * @param array   $variation_data Variation data (unused).
	 * @param WP_Post $variation      Variation post.
	 */
	public static function variation_panel( $loop, $variation_data, $variation ) {
		$variation_id = $variation instanceof WP_Post ? (int) $variation->ID : 0;
		if ( ! $variation_id ) {
			return;
		}
		?>
		<div class="sellai-stock-product sellai-stock-product--variation form-row form-row-full">
			<?php wp_nonce_field( self::NONCE, 'sellai_stock_variation_nonce[' . $variation_id . ']', false ); ?>
			<h4 class="sellai-stock-variation-title"><?php esc_html_e( 'Warehouses', 'sell-ai-stock' ); ?></h4>
			<?php self::render_table( $variation_id, 'sellai_stock_variation[' . $variation_id . ']' ); ?>
		</div>
		<?php
	}

	/**
	 * Warehouse table for a product or variation.
	 *
	 * @param int    $product_id Product or variation ID.
	 * @param string $prefix     Input name prefix.
	 */
	private static function render_table( $product_id, $prefix ) {
		$raw        = SellAI_Stock_Product_Stock::get_raw( $product_id );
		$registry   = SellAI_Stock_Warehouses::all();
		$product    = wc_get_product( $product_id );
		$base_price = $product ? $product->get_regular_price() : '';
		$tax_label  = wc_tax_enabled() ? ( wc_prices_include_tax() ? __( 'gross', 'sell-ai-stock' ) : __( 'net', 'sell-ai-stock' ) ) : '';
		$synced     = (float) get_post_meta( $product_id, SellAI_Stock_Product_Stock::META_SYNC_TS, true );

		// Registry warehouses first, then IDs only present in the product data.
		$rows = array();
		foreach ( $registry as $id => $wh ) {
			$rows[ $id ] = array(
				'name'    => $wh['name'],
				'enabled' => $wh['enabled'],
				'known'   => true,
			);
		}
		foreach ( array_keys( $raw ) as $id ) {
			if ( ! isset( $rows[ $id ] ) ) {
				$rows[ $id ] = array(
					'name'    => (string) $id,
					'enabled' => false,
					'known'   => false,
				);
			}
		}

		if ( ! $rows ) {
			?>
			<p>
				<?php esc_html_e( 'No warehouses defined yet.', 'sell-ai-stock' ); ?>
				<a href="<?php echo esc_url( SellAI_Stock_Admin::url( 'warehouses' ) ); ?>"><?php esc_html_e( 'Add warehouses', 'sell-ai-stock' ); ?></a>
			</p>
			<?php
			return;
		}
		?>
		<p class="description">
			<?php esc_html_e( 'Tick the warehouses this product is sold from. When at least one is ticked, the WooCommerce stock is managed automatically as the sum of the warehouse stocks. Leave the price empty to use the regular product price.', 'sell-ai-stock' ); ?>
			<?php
			if ( $synced ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: %s: date */
						__( 'Last API sync: %s. Manual changes are overwritten by the next sync.', 'sell-ai-stock' ),
						wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $synced )
					)
				);
			}
			?>
		</p>
		<table class="widefat striped sellai-stock-product-table">
			<thead>
				<tr>
					<th class="sellai-stock-center"><?php esc_html_e( 'Sold from', 'sell-ai-stock' ); ?></th>
					<th><?php esc_html_e( 'Warehouse', 'sell-ai-stock' ); ?></th>
					<th><?php esc_html_e( 'Stock', 'sell-ai-stock' ); ?></th>
					<th>
						<?php
						if ( '' !== $tax_label ) {
							/* translators: 1: currency symbol, 2: "gross" or "net" */
							echo esc_html( sprintf( __( 'Price (%1$s, %2$s)', 'sell-ai-stock' ), get_woocommerce_currency_symbol(), $tax_label ) );
						} else {
							/* translators: %s: currency symbol */
							echo esc_html( sprintf( __( 'Price (%s)', 'sell-ai-stock' ), get_woocommerce_currency_symbol() ) );
						}
						?>
					</th>
					<?php
					/**
					 * Extra column headers of the product warehouse table.
					 *
					 * @since 2.1.0
					 *
					 * @param int $product_id Product or variation ID.
					 */
					do_action( 'sellai_stock_product_table_head', $product_id );
					?>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $rows as $id => $row ) :
					$entry = isset( $raw[ $id ] ) ? $raw[ $id ] : null;
					$key   = $prefix . '[' . $id . ']';
					?>
					<tr>
						<td class="sellai-stock-center"><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[on]" value="1" <?php checked( null !== $entry ); ?> aria-label="<?php echo esc_attr( $row['name'] ); ?>"></td>
						<td>
							<strong><?php echo esc_html( $row['name'] ); ?></strong> <code><?php echo esc_html( $id ); ?></code>
							<?php if ( ! $row['known'] ) : ?>
								<br><span class="sellai-stock-muted"><?php esc_html_e( 'Not in the warehouse registry — hidden from customers.', 'sell-ai-stock' ); ?></span>
							<?php elseif ( ! $row['enabled'] ) : ?>
								<br><span class="sellai-stock-muted"><?php esc_html_e( 'Warehouse inactive — hidden from customers.', 'sell-ai-stock' ); ?></span>
							<?php endif; ?>
						</td>
						<td><input type="number" name="<?php echo esc_attr( $key ); ?>[stock]" value="<?php echo esc_attr( null !== $entry ? (string) $entry['stock'] : '' ); ?>" min="0" step="1" class="short"></td>
						<td><input type="text" name="<?php echo esc_attr( $key ); ?>[price]" value="<?php echo esc_attr( null !== $entry && null !== $entry['price'] ? wc_format_localized_price( $entry['price'] ) : '' ); ?>" class="short" inputmode="decimal" placeholder="<?php echo esc_attr( '' !== $base_price ? wc_format_localized_price( $base_price ) : '' ); ?>"></td>
						<?php
						/**
						 * Extra cells of one warehouse row of the product table. Inputs named
						 * "{$key}[…]" arrive with the product form; the free plugin ignores
						 * fields it does not know.
						 *
						 * @since 2.1.0
						 *
						 * @param string $id         Warehouse ID.
						 * @param string $key        Input name prefix of the row.
						 * @param int    $product_id Product or variation ID.
						 */
						do_action( 'sellai_stock_product_table_cells', (string) $id, $key, $product_id );
						?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( $raw ) : ?>
			<p>
				<?php
				/* translators: %d: total stock */
				echo esc_html( sprintf( __( 'Total stock in active warehouses: %d', 'sell-ai-stock' ), SellAI_Stock_Product_Stock::total( $raw ) ) );
				?>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Turn posted table rows into entries.
	 *
	 * @param mixed $posted Posted rows (unslashed).
	 * @return array
	 */
	private static function parse_rows( $posted ) {
		$entries = array();
		foreach ( is_array( $posted ) ? $posted : array() as $id => $row ) {
			$id = SellAI_Stock_Warehouses::sanitize_id( $id );
			if ( '' === $id || ! is_array( $row ) || empty( $row['on'] ) ) {
				continue;
			}
			$price          = isset( $row['price'] ) ? SellAI_Stock_Product_Stock::parse_decimal( sanitize_text_field( $row['price'] ) ) : '';
			$entries[ $id ] = array(
				'stock' => isset( $row['stock'] ) ? max( 0, (int) $row['stock'] ) : 0,
				'price' => '' === $price || false === $price ? null : (float) $price,
			);
		}
		return $entries;
	}

	/**
	 * Save entries and set the WooCommerce stock on the object being saved
	 * (WooCommerce saves it right after this hook).
	 *
	 * @param WC_Product $product Product or variation being saved.
	 * @param array      $entries Entries.
	 */
	private static function apply( $product, array $entries ) {
		SellAI_Stock_Product_Stock::save( $product->get_id(), $entries, 'admin', false );
		if ( $entries ) {
			$product->set_manage_stock( true );
			$product->set_stock_quantity( SellAI_Stock_Product_Stock::total( SellAI_Stock_Product_Stock::normalize_entries( $entries ) ) );
		}
	}

	/**
	 * Save the simple product panel.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public static function save( $product ) {
		if ( ! isset( $_POST['sellai_stock_product_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['sellai_stock_product_nonce'] ) ), self::NONCE ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_product', $product->get_id() ) || ! $product->is_type( 'simple' ) ) {
			return;
		}
		// Values are sanitised field by field in parse_rows().
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$posted = isset( $_POST['sellai_stock'] ) ? wp_unslash( $_POST['sellai_stock'] ) : array();
		self::apply( $product, self::parse_rows( $posted ) );
	}

	/**
	 * Save the table of one variation (variations are saved over AJAX by WooCommerce).
	 *
	 * @param WC_Product_Variation $variation Variation being saved.
	 * @param int                  $i         Variation index (unused).
	 */
	public static function save_variation( $variation, $i ) {
		$id = (int) $variation->get_id();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$nonce = isset( $_POST['sellai_stock_variation_nonce'][ $id ] ) ? sanitize_key( wp_unslash( $_POST['sellai_stock_variation_nonce'][ $id ] ) ) : '';
		if ( ! $nonce || ! wp_verify_nonce( $nonce, self::NONCE ) || ! current_user_can( 'edit_product', $variation->get_parent_id() ) ) {
			return;
		}
		// Values are sanitised field by field in parse_rows().
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$posted = isset( $_POST['sellai_stock_variation'][ $id ] ) ? wp_unslash( $_POST['sellai_stock_variation'][ $id ] ) : array();
		self::apply( $variation, self::parse_rows( $posted ) );
	}
}
