<?php
/**
 * Orders: warehouse on order lines and per-warehouse stock reduction.
 *
 * Works with HPOS: only WC_Order / WC_Order_Item APIs are used.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order integration.
 */
final class SellAI_Stock_Orders {

	/** Order item meta keys (hidden: prefixed with "_"). */
	const META_WH_ID    = '_sellai_stock_wh_id';
	const META_WH_NAME  = '_sellai_stock_wh_name';
	const META_REDUCED  = '_sellai_stock_reduced';

	/**
	 * True while wp-admin renders the editable meta of an order line.
	 *
	 * @var bool
	 */
	private static $in_admin_item_meta = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'line_item_meta' ), 10, 3 );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( __CLASS__, 'formatted_meta' ), 10, 2 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hidden_meta' ) );
		add_filter( 'woocommerce_order_item_get_method_title', array( __CLASS__, 'shipping_item_name' ), 10, 2 );

		/*
		 * Warehouse stock follows the quantity WooCommerce itself took from stock
		 * (`_reduced_stock` on each line), so every core path stays consistent:
		 * order placed, cancelled/pending, line quantity edited or removed in wp-admin,
		 * refund with restock, REST order updates.
		 */
		add_action( 'woocommerce_reduce_order_stock', array( __CLASS__, 'reconcile_order' ) );
		add_action( 'woocommerce_restore_order_stock', array( __CLASS__, 'reconcile_order' ) );
		add_action( 'woocommerce_restock_refunded_item', array( __CLASS__, 'on_refund_restock' ), 10, 4 );
		add_action( 'woocommerce_rest_insert_shop_order_object', array( __CLASS__, 'reconcile_order' ) );
		add_action( 'woocommerce_before_delete_order_item', array( __CLASS__, 'before_delete_item' ) );

		// wp-admin order editing.
		add_action( 'woocommerce_before_order_itemmeta', array( __CLASS__, 'admin_meta_start' ) );
		add_action( 'woocommerce_after_order_itemmeta', array( __CLASS__, 'admin_item_selector' ), 10, 2 );
		add_action( 'woocommerce_saved_order_items', array( __CLASS__, 'admin_saved_items' ), 10, 2 );
		add_action( 'woocommerce_ajax_order_items_added', array( __CLASS__, 'admin_items_added' ), 10, 2 );
	}

	/**
	 * Copy the cart warehouse to the order line.
	 *
	 * @param WC_Order_Item_Product $item          Order item.
	 * @param string                $cart_item_key Cart item key.
	 * @param array                 $values        Cart item.
	 */
	public static function line_item_meta( $item, $cart_item_key, $values ) {
		if ( empty( $values[ SellAI_Stock_Cart::ITEM_KEY ] ) ) {
			return;
		}
		$wh_id = (string) $values[ SellAI_Stock_Cart::ITEM_KEY ];
		$item->add_meta_data( self::META_WH_ID, $wh_id, true );
		$item->add_meta_data( self::META_WH_NAME, SellAI_Stock_Warehouses::name( $wh_id ), true );
	}

	/**
	 * Hide the raw meta in wp-admin (the formatted "Warehouse" line is shown instead).
	 *
	 * @param array $keys Hidden meta keys.
	 * @return array
	 */
	public static function hidden_meta( $keys ) {
		return array_merge( (array) $keys, array( self::META_WH_ID, self::META_WH_NAME, self::META_REDUCED ) );
	}

	/**
	 * Show "Warehouse: name" for product and shipping lines (emails, account, admin)
	 * while the raw meta stays hidden.
	 *
	 * @param array         $formatted Formatted meta.
	 * @param WC_Order_Item $item      Order item.
	 * @return array
	 */
	public static function formatted_meta( $formatted, $item ) {
		if ( self::$in_admin_item_meta || ( ! $item instanceof WC_Order_Item_Product && ! $item instanceof WC_Order_Item_Shipping ) ) {
			return $formatted;
		}
		$name = (string) $item->get_meta( self::META_WH_NAME );
		if ( '' === $name ) {
			return $formatted;
		}
		$formatted['sellai_stock_wh'] = (object) array(
			'key'           => 'sellai_stock_warehouse', // Virtual key: the raw meta keys are hidden in wp-admin.
			'value'         => $name,
			'display_key'   => __( 'Warehouse', 'sell-ai-stock' ),
			'display_value' => wpautop( esc_html( $name ) ),
		);
		return $formatted;
	}

	/**
	 * Append the warehouse to shipping line names on the storefront and in emails,
	 * e.g. "Courier (Warehouse Kraków)". Not applied in wp-admin, so editing an
	 * order never stores the suffix, and REST/ERP exports keep the raw method name.
	 *
	 * @param string        $name Item name.
	 * @param WC_Order_Item $item Order item.
	 * @return string
	 */
	public static function shipping_item_name( $name, $item ) {
		if ( ! $item instanceof WC_Order_Item_Shipping ) {
			return $name;
		}
		if ( is_admin() && ! doing_action( 'woocommerce_email_order_details' ) ) {
			return $name;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return $name;
		}
		$wh = (string) $item->get_meta( self::META_WH_NAME );
		if ( '' === $wh || false !== strpos( $name, $wh ) ) {
			return $name;
		}
		/* translators: 1: shipping method name, 2: warehouse name */
		return sprintf( __( '%1$s (%2$s)', 'sell-ai-stock' ), $name, $wh );
	}

	/**
	 * Bring the warehouse stock of every line in line with what WooCommerce took from stock.
	 *
	 * @param WC_Order|int $order Order or order ID.
	 */
	public static function reconcile_order( $order ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$reduced  = false;
		$restored = false;
		foreach ( array_keys( $order->get_items() ) as $item_id ) {
			// Fresh copy: WooCommerce may have saved the line through another instance.
			$item = WC_Order_Factory::get_order_item( $item_id );
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$diff = self::reconcile_item( $item, $order );
			if ( $diff > 0 ) {
				$reduced = true;
			} elseif ( $diff < 0 ) {
				$restored = true;
			}
		}
		if ( $reduced ) {
			/**
			 * Fires after warehouse stock was reduced for an order.
			 *
			 * @param WC_Order $order Order.
			 */
			do_action( 'sellai_stock_order_stock_reduced', $order );
		}
		if ( $restored ) {
			/**
			 * Fires after warehouse stock was restored for an order.
			 *
			 * @param WC_Order $order Order.
			 */
			do_action( 'sellai_stock_order_stock_restored', $order );
		}
	}

	/**
	 * Reconcile one line.
	 *
	 * @param WC_Order_Item_Product $item  Order line.
	 * @param WC_Order|null         $order Order (for notes and the enable filter).
	 * @return int Quantity taken (positive) or given back (negative).
	 */
	public static function reconcile_item( $item, $order = null ) {
		$wh_id = (string) $item->get_meta( self::META_WH_ID );
		if ( '' === $wh_id ) {
			return 0;
		}
		$order   = $order ? $order : $item->get_order();
		$target  = max( 0, (int) wc_stock_amount( $item->get_meta( '_reduced_stock', true ) ) );
		$current = max( 0, (int) $item->get_meta( self::META_REDUCED ) );
		$diff    = $target - $current;
		if ( 0 === $diff || ( $diff > 0 && $order && ! self::enabled( $order ) ) ) {
			return 0;
		}

		$owner = SellAI_Stock_Product_Stock::owner_id( $item->get_product_id(), $item->get_variation_id() );
		$after = SellAI_Stock_Product_Stock::adjust( $owner, $wh_id, -$diff, $diff > 0 ? 'order' : 'restore' );
		if ( null === $after && $diff > 0 ) {
			return 0; // Not offered from that warehouse any more: nothing taken, nothing to give back later.
		}

		if ( $target > 0 ) {
			$item->update_meta_data( self::META_REDUCED, $target );
		} else {
			$item->delete_meta_data( self::META_REDUCED );
		}
		$item->save();

		if ( null !== $after && $order instanceof WC_Order ) {
			$order->add_order_note(
				$diff > 0
					? sprintf(
						/* translators: 1: product name, 2: warehouse name, 3: quantity, 4: new stock */
						__( 'Warehouse stock reduced: %1$s, %2$s −%3$d (now %4$d).', 'sell-ai-stock' ),
						$item->get_name(),
						SellAI_Stock_Warehouses::name( $wh_id ),
						$diff,
						$after
					)
					: sprintf(
						/* translators: 1: product name, 2: warehouse name, 3: quantity, 4: new stock */
						__( 'Warehouse stock restored: %1$s, %2$s +%3$d (now %4$d).', 'sell-ai-stock' ),
						$item->get_name(),
						SellAI_Stock_Warehouses::name( $wh_id ),
						-$diff,
						$after
					)
			);
		}
		return $diff;
	}

	/**
	 * Refund with "restock refunded items".
	 *
	 * @param int      $product_id Product ID.
	 * @param int      $old_stock  Old stock.
	 * @param int      $new_stock  New stock.
	 * @param WC_Order $order      Order.
	 */
	public static function on_refund_restock( $product_id, $old_stock, $new_stock, $order ) {
		self::reconcile_order( $order );
	}

	/**
	 * A line is about to be deleted (wp-admin, REST): WooCommerce has already set its
	 * `_reduced_stock` to 0, so the warehouse gets its stock back. Deleting a whole order
	 * keeps `_reduced_stock`, so nothing changes then.
	 *
	 * @param int $item_id Order item ID.
	 */
	public static function before_delete_item( $item_id ) {
		$item = WC_Order_Factory::get_order_item( $item_id );
		if ( $item instanceof WC_Order_Item_Product ) {
			self::reconcile_item( $item );
		}
	}

	/**
	 * wp-admin is about to render the (editable) meta of an order line: do not add the
	 * virtual "Warehouse" entry there, it would be saved back as a real meta field.
	 */
	public static function admin_meta_start() {
		self::$in_admin_item_meta = true;
	}

	/**
	 * Warehouse line and drop-down for a line in the wp-admin order editor.
	 *
	 * @param int           $item_id Order item ID.
	 * @param WC_Order_Item $item    Order item.
	 */
	public static function admin_item_selector( $item_id, $item ) {
		self::$in_admin_item_meta = false;
		if ( ! $item instanceof WC_Order_Item_Product && ! $item instanceof WC_Order_Item_Shipping ) {
			return;
		}
		$name = (string) $item->get_meta( self::META_WH_NAME );
		if ( '' !== $name ) {
			?>
			<div class="view">
				<table cellspacing="0" class="display_meta"><tr><th><?php esc_html_e( 'Warehouse', 'sell-ai-stock' ); ?>:</th><td><?php echo esc_html( $name ); ?></td></tr></table>
			</div>
			<?php
		}
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return;
		}
		$owner   = SellAI_Stock_Product_Stock::owner_id( $item->get_product_id(), $item->get_variation_id() );
		$list    = SellAI_Stock_Product_Stock::get( $owner );
		$current = (string) $item->get_meta( self::META_WH_ID );
		if ( ! $list && '' === $current ) {
			return;
		}
		?>
		<div class="edit sellai-stock-order-item" style="display:none;">
			<label>
				<?php esc_html_e( 'Warehouse', 'sell-ai-stock' ); ?>
				<select name="sellai_stock_item_wh[<?php echo esc_attr( (string) $item_id ); ?>]">
					<?php if ( '' === $current || ! isset( $list[ $current ] ) ) : ?>
						<option value="<?php echo esc_attr( $current ); ?>" selected><?php echo esc_html( '' === $current ? '—' : SellAI_Stock_Warehouses::name( $current ) ); ?></option>
					<?php endif; ?>
					<?php foreach ( $list as $id => $wh ) : ?>
						<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $current, $id ); ?>>
							<?php
							/* translators: 1: warehouse name, 2: stock */
							echo esc_html( sprintf( __( '%1$s (stock: %2$d)', 'sell-ai-stock' ), $wh['name'], $wh['stock'] ) );
							?>
						</option>
					<?php endforeach; ?>
				</select>
			</label>
		</div>
		<?php
	}

	/**
	 * After wp-admin saved the order lines: apply warehouse changes, then reconcile.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $items    Posted order items (already unslashed by WooCommerce).
	 */
	public static function admin_saved_items( $order_id, $items ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$posted = isset( $items['sellai_stock_item_wh'] ) && is_array( $items['sellai_stock_item_wh'] ) ? $items['sellai_stock_item_wh'] : array();
		foreach ( $posted as $item_id => $wh_id ) {
			$item  = WC_Order_Factory::get_order_item( absint( $item_id ) );
			$wh_id = SellAI_Stock_Warehouses::sanitize_id( sanitize_text_field( (string) $wh_id ) );
			if ( ! $item instanceof WC_Order_Item_Product || (int) $item->get_order_id() !== (int) $order_id || '' === $wh_id ) {
				continue;
			}
			$old = (string) $item->get_meta( self::META_WH_ID );
			if ( $old === $wh_id ) {
				continue;
			}
			$owner = SellAI_Stock_Product_Stock::owner_id( $item->get_product_id(), $item->get_variation_id() );
			if ( ! isset( SellAI_Stock_Product_Stock::get( $owner )[ $wh_id ] ) ) {
				continue;
			}
			// Give the stock back to the old warehouse; reconcile takes it from the new one.
			$reduced = (int) $item->get_meta( self::META_REDUCED );
			if ( '' !== $old && $reduced > 0 ) {
				SellAI_Stock_Product_Stock::adjust( $owner, $old, $reduced, 'restore' );
			}
			$item->delete_meta_data( self::META_REDUCED );
			$item->update_meta_data( self::META_WH_ID, $wh_id );
			$item->update_meta_data( self::META_WH_NAME, SellAI_Stock_Warehouses::name( $wh_id ) );
			$item->save();
			$order->add_order_note(
				sprintf(
					/* translators: 1: product name, 2: old warehouse, 3: new warehouse */
					__( 'Warehouse changed for %1$s: %2$s → %3$s.', 'sell-ai-stock' ),
					$item->get_name(),
					'' === $old ? '—' : SellAI_Stock_Warehouses::name( $old ),
					SellAI_Stock_Warehouses::name( $wh_id )
				),
				false,
				true
			);
		}
		self::reconcile_order( $order );
	}

	/**
	 * Products added to an order in wp-admin get a warehouse automatically.
	 *
	 * @param array    $added_items Item ID => item.
	 * @param WC_Order $order       Order.
	 */
	public static function admin_items_added( $added_items, $order ) {
		foreach ( (array) $added_items as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product || '' !== (string) $item->get_meta( self::META_WH_ID ) ) {
				continue;
			}
			$owner = SellAI_Stock_Product_Stock::owner_id( $item->get_product_id(), $item->get_variation_id() );
			$list  = SellAI_Stock_Product_Stock::get( $owner );
			if ( ! $list ) {
				continue;
			}
			$result = SellAI_Stock_Cart::resolve( $owner, (float) $item->get_quantity() );
			$wh_id  = '' !== $result['id'] ? $result['id'] : (string) key( $list );
			$item->update_meta_data( self::META_WH_ID, $wh_id );
			$item->update_meta_data( self::META_WH_NAME, SellAI_Stock_Warehouses::name( $wh_id ) );
			$item->save();
		}
		if ( $order instanceof WC_Order ) {
			self::reconcile_order( $order );
		}
	}

	/**
	 * Whether per-warehouse stock reduction is enabled.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function enabled( $order ) {
		/**
		 * Whether to reduce per-warehouse stock for an order. Disable it when the ERP is
		 * the only source of truth and pushes the stock back through the API.
		 *
		 * @param bool     $enabled Setting value.
		 * @param WC_Order $order   Order.
		 */
		return (bool) apply_filters( 'sellai_stock_reduce_stock_on_order', (bool) SellAI_Stock_Settings::get( 'reduce_stock_on_order' ), $order );
	}
}
