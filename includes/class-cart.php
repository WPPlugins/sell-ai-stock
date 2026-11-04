<?php
/**
 * Cart: warehouse assignment, prices, validation, notices and fees.
 *
 * The logic here works on WC_Cart data only, so a Store API (block cart/checkout)
 * extension can reuse it in stage 2.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Classic cart integration.
 */
final class SellAI_Stock_Cart {

	/** Cart item data key and add-to-cart form field name. */
	const ITEM_KEY = 'sellai_stock_wh';

	/** Nonce action for front-end AJAX. */
	const NONCE = 'sellai_stock_front';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_add_to_cart' ), 20, 5 );
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'add_cart_item_data' ), 10, 4 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( __CLASS__, 'from_session' ), 20, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'apply_prices' ), 10 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'item_data' ), 10, 2 );
		add_action( 'woocommerce_after_cart_item_name', array( __CLASS__, 'change_button' ), 10, 2 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'check_stock' ), 20 );
		add_action( 'woocommerce_before_cart_table', array( __CLASS__, 'cart_notice' ) );
		add_action( 'woocommerce_checkout_before_customer_details', array( __CLASS__, 'checkout_notice' ), 5 );
		add_action( 'woocommerce_cart_calculate_fees', array( __CLASS__, 'extra_warehouse_fee' ) );
		add_filter( 'woocommerce_order_again_cart_item_data', array( __CLASS__, 'order_again' ), 10, 2 );

		add_action( 'wp_ajax_sellai_stock_change_cart_item', array( __CLASS__, 'ajax_change_cart_item' ) );
		add_action( 'wp_ajax_nopriv_sellai_stock_change_cart_item', array( __CLASS__, 'ajax_change_cart_item' ) );
	}

	/*
	|--------------------------------------------------------------------------
	| Warehouse resolution
	|--------------------------------------------------------------------------
	*/

	/**
	 * Warehouse requested in the current add-to-cart request.
	 *
	 * @return string
	 */
	private static function requested_warehouse() {
		// The core add-to-cart form carries no nonce; the value is only matched against known IDs.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
		$raw = isset( $_REQUEST[ self::ITEM_KEY ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ self::ITEM_KEY ] ) ) : '';
		return SellAI_Stock_Warehouses::sanitize_id( $raw );
	}

	/**
	 * Quantity of a product already in the cart from one warehouse.
	 *
	 * @param int    $owner_id     Data owner (product or variation).
	 * @param string $warehouse_id Warehouse ID.
	 * @param string $exclude_key  Cart item key to ignore.
	 * @return float
	 */
	public static function qty_in_cart( $owner_id, $warehouse_id, $exclude_key = '' ) {
		if ( ! WC()->cart ) {
			return 0;
		}
		$qty = 0;
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			if ( $key === $exclude_key || empty( $item[ self::ITEM_KEY ] ) || $item[ self::ITEM_KEY ] !== $warehouse_id ) {
				continue;
			}
			if ( SellAI_Stock_Product_Stock::owner_id( $item['product_id'], $item['variation_id'] ) === (int) $owner_id ) {
				$qty += (float) $item['quantity'];
			}
		}
		return $qty;
	}

	/**
	 * Whether backorders are allowed for the data owner.
	 *
	 * @param int $owner_id Product or variation ID.
	 * @return bool
	 */
	private static function backorders_allowed( $owner_id ) {
		$product = wc_get_product( $owner_id );
		return $product && $product->backorders_allowed();
	}

	/**
	 * Pick the warehouse for an add-to-cart.
	 *
	 * @param int    $owner_id  Product or variation holding the warehouse data.
	 * @param float  $qty       Quantity being added.
	 * @param string $requested Warehouse chosen by the customer ('' = choose automatically).
	 * @return array{id:string,error:string} Empty id when the product has no warehouses.
	 */
	public static function resolve( $owner_id, $qty, $requested = '' ) {
		$list = SellAI_Stock_Product_Stock::get( $owner_id );
		if ( empty( $list ) ) {
			return array(
				'id'    => '',
				'error' => '',
			);
		}

		$backorders = self::backorders_allowed( $owner_id );

		if ( '' !== $requested ) {
			if ( ! isset( $list[ $requested ] ) ) {
				return array(
					'id'    => '',
					'error' => __( 'The selected warehouse is not available for this product.', 'sell-ai-stock' ),
				);
			}
			$wanted = $qty + self::qty_in_cart( $owner_id, $requested );
			if ( ! $backorders && $wanted > $list[ $requested ]['stock'] ) {
				return array(
					'id'    => '',
					'error' => sprintf(
						/* translators: 1: warehouse name, 2: stock in warehouse */
						__( 'Warehouse "%1$s" has only %2$s in stock (including the quantity already in your cart).', 'sell-ai-stock' ),
						$list[ $requested ]['name'],
						wc_format_stock_quantity_for_display( $list[ $requested ]['stock'], wc_get_product( $owner_id ) )
					),
				);
			}
			return array(
				'id'    => $requested,
				'error' => '',
			);
		}

		$candidates = $list;
		if ( 'cheapest_in_stock' === SellAI_Stock_Settings::get( 'auto_assign' ) ) {
			uasort(
				$candidates,
				static function ( $a, $b ) {
					$pa = null === $a['price'] ? PHP_FLOAT_MAX : $a['price'];
					$pb = null === $b['price'] ? PHP_FLOAT_MAX : $b['price'];
					return $pa <=> $pb;
				}
			);
		}

		$chosen = '';
		foreach ( $candidates as $id => $wh ) {
			if ( $qty + self::qty_in_cart( $owner_id, $id ) <= $wh['stock'] ) {
				$chosen = $id;
				break;
			}
		}
		if ( '' === $chosen && $backorders ) {
			$chosen = (string) key( $candidates );
		}

		/**
		 * Filters the automatically assigned warehouse (when the customer did not choose one,
		 * e.g. when adding from a product tile or a quick-order form).
		 *
		 * @param string $chosen   Warehouse ID ('' = none has enough stock).
		 * @param int    $owner_id Product or variation ID.
		 * @param float  $qty      Quantity being added.
		 * @param array  $list     Available warehouses.
		 */
		$chosen = (string) apply_filters( 'sellai_stock_auto_assign_warehouse', $chosen, (int) $owner_id, $qty, $list );

		if ( '' === $chosen || ! isset( $list[ $chosen ] ) ) {
			return array(
				'id'    => '',
				'error' => __( 'None of the warehouses has enough stock for the requested quantity.', 'sell-ai-stock' ),
			);
		}

		return array(
			'id'    => $chosen,
			'error' => '',
		);
	}

	/*
	|--------------------------------------------------------------------------
	| Add to cart
	|--------------------------------------------------------------------------
	*/

	/**
	 * Validate the requested warehouse and its stock.
	 *
	 * @param bool  $passed       Validation result so far.
	 * @param int   $product_id   Product ID.
	 * @param float $quantity     Quantity.
	 * @param int   $variation_id Variation ID.
	 * @return bool
	 */
	public static function validate_add_to_cart( $passed, $product_id, $quantity, $variation_id = 0 ) {
		if ( ! $passed ) {
			return $passed;
		}
		$owner  = SellAI_Stock_Product_Stock::owner_id( $product_id, $variation_id );
		$result = self::resolve( $owner, (float) $quantity, self::requested_warehouse() );
		if ( '' !== $result['error'] ) {
			wc_add_notice( $result['error'], 'error' );
			return false;
		}
		return $passed;
	}

	/**
	 * Store the warehouse in the cart item. Different warehouses of the same product
	 * become separate cart lines because the data is part of the cart item hash.
	 *
	 * @param array $data         Cart item data.
	 * @param int   $product_id   Product ID.
	 * @param int   $variation_id Variation ID.
	 * @param float $quantity     Quantity.
	 * @return array
	 */
	public static function add_cart_item_data( $data, $product_id, $variation_id = 0, $quantity = 1 ) {
		$owner = SellAI_Stock_Product_Stock::owner_id( $product_id, $variation_id );
		$list  = SellAI_Stock_Product_Stock::get( $owner );

		if ( empty( $list ) ) {
			unset( $data[ self::ITEM_KEY ] );
			return $data;
		}

		$requested = isset( $data[ self::ITEM_KEY ] ) ? SellAI_Stock_Warehouses::sanitize_id( $data[ self::ITEM_KEY ] ) : self::requested_warehouse();
		if ( '' !== $requested && isset( $list[ $requested ] ) ) {
			$data[ self::ITEM_KEY ] = $requested;
			return $data;
		}

		$result = self::resolve( $owner, (float) $quantity );
		// Programmatic adds skip validation: fall back to the first warehouse, the cart check will flag stock problems.
		$data[ self::ITEM_KEY ] = '' !== $result['id'] ? $result['id'] : (string) key( $list );

		return $data;
	}

	/**
	 * Re-apply the warehouse price when the cart is loaded from the session.
	 *
	 * @param array $item   Cart item.
	 * @param array $values Session values.
	 * @return array
	 */
	public static function from_session( $item, $values ) {
		if ( ! empty( $values[ self::ITEM_KEY ] ) ) {
			$item[ self::ITEM_KEY ] = (string) $values[ self::ITEM_KEY ];
			self::apply_item_price( $item );
		}
		return $item;
	}

	/**
	 * Set warehouse prices before totals are calculated.
	 *
	 * Iterates the public cart_contents by reference: get_cart() returns a copy.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function apply_prices( $cart ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		foreach ( $cart->cart_contents as &$item ) {
			self::apply_item_price( $item );
		}
		unset( $item );
	}

	/**
	 * Apply the warehouse price to one cart item.
	 *
	 * The product object is cloned first: the same product from two warehouses may share
	 * one WC_Product instance, and set_price() on it would change both lines.
	 *
	 * @param array $item Cart item (by reference).
	 */
	private static function apply_item_price( array &$item ) {
		if ( empty( $item[ self::ITEM_KEY ] ) || ! isset( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
			return;
		}
		$owner = SellAI_Stock_Product_Stock::owner_id( $item['product_id'], isset( $item['variation_id'] ) ? $item['variation_id'] : 0 );
		$price = SellAI_Stock_Product_Stock::price( $owner, $item[ self::ITEM_KEY ] );
		if ( null === $price ) {
			return;
		}
		$item['data'] = clone $item['data'];
		$item['data']->set_price( $price );
	}

	/*
	|--------------------------------------------------------------------------
	| Display
	|--------------------------------------------------------------------------
	*/

	/**
	 * "Warehouse: …" line under the item in the cart, mini cart and checkout.
	 *
	 * @param array $item_data Item data.
	 * @param array $cart_item Cart item.
	 * @return array
	 */
	public static function item_data( $item_data, $cart_item ) {
		if ( empty( $cart_item[ self::ITEM_KEY ] ) ) {
			return $item_data;
		}
		$name        = SellAI_Stock_Warehouses::name( $cart_item[ self::ITEM_KEY ] );
		$item_data[] = array(
			'key'     => __( 'Warehouse', 'sell-ai-stock' ),
			'value'   => $name,
			'display' => esc_html( $name ),
		);
		return $item_data;
	}

	/**
	 * "Change warehouse" button on the cart page.
	 *
	 * @param array  $cart_item     Cart item.
	 * @param string $cart_item_key Cart item key.
	 */
	public static function change_button( $cart_item, $cart_item_key ) {
		if ( ! is_cart() || empty( $cart_item[ self::ITEM_KEY ] ) ) {
			return;
		}
		$owner = SellAI_Stock_Product_Stock::owner_id( $cart_item['product_id'], $cart_item['variation_id'] );
		if ( count( SellAI_Stock_Product_Stock::get( $owner ) ) < 2 ) {
			return;
		}
		$name = $cart_item['data'] instanceof WC_Product ? $cart_item['data']->get_name() : '';
		printf(
			'<button type="button" class="sellai-stock-change-btn" data-cart-key="%1$s" data-product-id="%2$d" data-current="%3$s" data-product-name="%4$s">%5$s</button>',
			esc_attr( $cart_item_key ),
			(int) $owner,
			esc_attr( $cart_item[ self::ITEM_KEY ] ),
			esc_attr( wp_strip_all_tags( $name ) ),
			esc_html__( 'Change warehouse', 'sell-ai-stock' )
		);
	}

	/**
	 * Warehouses present in the cart, in order of appearance.
	 *
	 * @return array<string,string> ID => name.
	 */
	public static function cart_warehouses() {
		$out = array();
		if ( ! WC()->cart ) {
			return $out;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item[ self::ITEM_KEY ] ) && ! isset( $out[ $item[ self::ITEM_KEY ] ] ) ) {
				$out[ $item[ self::ITEM_KEY ] ] = SellAI_Stock_Warehouses::name( $item[ self::ITEM_KEY ] );
			}
		}
		return $out;
	}

	/**
	 * Notice above the cart table when the cart spans several warehouses.
	 */
	public static function cart_notice() {
		self::render_multi_notice( 'cart' );
	}

	/**
	 * Notice above the checkout form.
	 */
	public static function checkout_notice() {
		self::render_multi_notice( 'checkout' );
	}

	/**
	 * Render the multi-warehouse notice.
	 *
	 * @param string $context cart|checkout.
	 */
	private static function render_multi_notice( $context ) {
		$warehouses = self::cart_warehouses();
		$count      = count( $warehouses );
		if ( $count < 2 ) {
			return;
		}
		$split = (bool) SellAI_Stock_Settings::get( 'split_packages' );
		?>
		<div class="sellai-stock-notice sellai-stock-notice--<?php echo esc_attr( $context ); ?>" role="status">
			<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
			<div>
				<strong class="sellai-stock-notice__title"><?php esc_html_e( 'Your order ships from several warehouses', 'sell-ai-stock' ); ?></strong>
				<p class="sellai-stock-notice__text">
					<?php
					if ( $split ) {
						printf(
							/* translators: 1: number of shipments, 2: warehouse names */
							esc_html__( 'Products in your cart come from: %2$s. They will be shipped in %1$d separate parcels.', 'sell-ai-stock' ),
							(int) $count,
							esc_html( implode( ', ', $warehouses ) )
						);
					} else {
						printf(
							/* translators: %s: warehouse names */
							esc_html__( 'Products in your cart come from: %s.', 'sell-ai-stock' ),
							esc_html( implode( ', ', $warehouses ) )
						);
					}
					?>
				</p>
			</div>
		</div>
		<?php
	}

	/*
	|--------------------------------------------------------------------------
	| Validation & fees
	|--------------------------------------------------------------------------
	*/

	/**
	 * Per-warehouse stock check on the cart and checkout.
	 */
	public static function check_stock() {
		if ( ! WC()->cart ) {
			return;
		}
		$groups = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( empty( $item[ self::ITEM_KEY ] ) ) {
				continue;
			}
			$owner = SellAI_Stock_Product_Stock::owner_id( $item['product_id'], $item['variation_id'] );
			$key   = $owner . '|' . $item[ self::ITEM_KEY ];
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'owner' => $owner,
					'wh'    => (string) $item[ self::ITEM_KEY ],
					'qty'   => 0,
					'name'  => $item['data'] instanceof WC_Product ? $item['data']->get_name() : '',
				);
			}
			$groups[ $key ]['qty'] += (float) $item['quantity'];
		}

		foreach ( $groups as $group ) {
			$list = SellAI_Stock_Product_Stock::get( $group['owner'] );
			if ( ! isset( $list[ $group['wh'] ] ) ) {
				wc_add_notice(
					sprintf(
						/* translators: 1: product name, 2: warehouse name */
						__( '"%1$s" is no longer available from warehouse "%2$s". Please change the warehouse or remove the product.', 'sell-ai-stock' ),
						$group['name'],
						SellAI_Stock_Warehouses::name( $group['wh'] )
					),
					'error'
				);
				continue;
			}
			$stock = (int) $list[ $group['wh'] ]['stock'];
			if ( $group['qty'] > $stock && ! self::backorders_allowed( $group['owner'] ) ) {
				wc_add_notice(
					sprintf(
						/* translators: 1: warehouse name, 2: product name, 3: stock, 4: quantity in cart */
						__( 'Warehouse "%1$s" has only %3$d pcs of "%2$s", but your cart contains %4$s. Please change the quantity or the warehouse.', 'sell-ai-stock' ),
						$list[ $group['wh'] ]['name'],
						$group['name'],
						$stock,
						wc_stock_amount( $group['qty'] )
					),
					'error'
				);
			}
		}
	}

	/**
	 * Optional fee for every additional warehouse in the cart.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function extra_warehouse_fee( $cart ) {
		$fee = (float) SellAI_Stock_Settings::get( 'extra_warehouse_fee' );
		if ( $fee <= 0 ) {
			return;
		}
		$extra = max( 0, count( self::cart_warehouses() ) - 1 );
		if ( ! $extra ) {
			return;
		}
		$cart->add_fee(
			sprintf(
				/* translators: %d: number of additional warehouses */
				_n( 'Shipping from %d additional warehouse', 'Shipping from %d additional warehouses', $extra, 'sell-ai-stock' ),
				$extra
			),
			$fee * $extra
		);
	}

	/**
	 * "Order again" keeps the original warehouse when it is still available.
	 *
	 * @param array                 $data Cart item data.
	 * @param WC_Order_Item_Product $item Order item.
	 * @return array
	 */
	public static function order_again( $data, $item ) {
		$wh = $item instanceof WC_Order_Item_Product ? (string) $item->get_meta( SellAI_Stock_Orders::META_WH_ID ) : '';
		if ( '' !== $wh ) {
			$data[ self::ITEM_KEY ] = $wh;
		}
		return $data;
	}

	/*
	|--------------------------------------------------------------------------
	| AJAX: change warehouse of a cart line
	|--------------------------------------------------------------------------
	*/

	/**
	 * Move a cart line to another warehouse, merging with an existing line if needed.
	 * Shared by the classic cart (AJAX) and the cart/checkout blocks (Store API).
	 *
	 * @param string $key Cart item key.
	 * @param string $wh  Target warehouse ID.
	 * @return true|WP_Error
	 */
	public static function move_item( $key, $wh ) {
		$cart = WC()->cart;
		$wh   = SellAI_Stock_Warehouses::sanitize_id( $wh );
		if ( ! $cart || '' === $key || '' === $wh || ! isset( $cart->cart_contents[ $key ] ) ) {
			return new WP_Error( 'sellai_stock_item_not_found', __( 'Cart item not found.', 'sell-ai-stock' ) );
		}

		$item  = $cart->cart_contents[ $key ];
		$owner = SellAI_Stock_Product_Stock::owner_id( $item['product_id'], $item['variation_id'] );
		$list  = SellAI_Stock_Product_Stock::get( $owner );

		if ( ! isset( $list[ $wh ] ) ) {
			return new WP_Error( 'sellai_stock_unavailable', __( 'The selected warehouse is not available for this product.', 'sell-ai-stock' ) );
		}
		if ( isset( $item[ self::ITEM_KEY ] ) && $item[ self::ITEM_KEY ] === $wh ) {
			return true;
		}

		$qty = (float) $item['quantity'];
		if ( ! self::backorders_allowed( $owner ) && $qty + self::qty_in_cart( $owner, $wh, $key ) > $list[ $wh ]['stock'] ) {
			return new WP_Error(
				'sellai_stock_insufficient',
				sprintf(
					/* translators: 1: warehouse name, 2: stock */
					__( 'Warehouse "%1$s" has only %2$d pcs in stock.', 'sell-ai-stock' ),
					$list[ $wh ]['name'],
					(int) $list[ $wh ]['stock']
				)
			);
		}

		// Keep custom data added by other plugins.
		$core = array( 'key', 'product_id', 'variation_id', 'variation', 'quantity', 'data', 'data_hash', 'line_tax_data', 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_tax' );
		$data = array_diff_key( $item, array_flip( $core ) );

		$data[ self::ITEM_KEY ] = $wh;

		$cart->remove_cart_item( $key );
		$new_key = $cart->add_to_cart( $item['product_id'], $qty, $item['variation_id'], isset( $item['variation'] ) ? (array) $item['variation'] : array(), $data );

		if ( ! $new_key ) {
			$cart->restore_cart_item( $key );
			$notices = wc_get_notices( 'error' );
			wc_clear_notices();
			$last = $notices ? end( $notices ) : null;
			return new WP_Error( 'sellai_stock_move_failed', $last ? wp_strip_all_tags( is_array( $last ) ? $last['notice'] : (string) $last ) : __( 'Could not change the warehouse.', 'sell-ai-stock' ) );
		}

		$cart->calculate_totals();
		return true;
	}

	/**
	 * AJAX (classic cart): move a cart line to another warehouse.
	 */
	public static function ajax_change_cart_item() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Please refresh the page.', 'sell-ai-stock' ) ), 403 );
		}
		$key    = isset( $_POST['cart_key'] ) ? sanitize_key( wp_unslash( $_POST['cart_key'] ) ) : '';
		$wh     = isset( $_POST['warehouse'] ) ? sanitize_text_field( wp_unslash( $_POST['warehouse'] ) ) : '';
		$before = WC()->cart && isset( WC()->cart->cart_contents[ $key ][ self::ITEM_KEY ] ) ? WC()->cart->cart_contents[ $key ][ self::ITEM_KEY ] : null;
		$result = self::move_item( $key, $wh );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array( 'reload' => SellAI_Stock_Warehouses::sanitize_id( $wh ) !== $before ) );
	}
}
