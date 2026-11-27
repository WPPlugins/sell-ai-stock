<?php
/**
 * Storefront: product page selector, product tile picker, assets and AJAX.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Front-end integration through standard WooCommerce hooks (theme independent).
 */
final class SellAI_Stock_Frontend {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'woocommerce_before_add_to_cart_button', array( __CLASS__, 'product_selector' ), 5 );
		add_filter( 'woocommerce_loop_add_to_cart_args', array( __CLASS__, 'loop_button_args' ), 20, 2 );

		add_action( 'wp_ajax_sellai_stock_product', array( __CLASS__, 'ajax_product' ) );
		add_action( 'wp_ajax_nopriv_sellai_stock_product', array( __CLASS__, 'ajax_product' ) );
		add_action( 'wp_ajax_sellai_stock_add_to_cart', array( __CLASS__, 'ajax_add_to_cart' ) );
		add_action( 'wp_ajax_nopriv_sellai_stock_add_to_cart', array( __CLASS__, 'ajax_add_to_cart' ) );
	}

	/**
	 * Enqueue CSS/JS.
	 */
	public static function enqueue() {
		$settings = SellAI_Stock_Settings::all();
		$needed   = is_product() || is_cart() || is_checkout() || ! empty( $settings['loop_picker'] ) || '' !== $settings['picker_selectors'];

		/**
		 * Whether to load the front-end assets on the current page.
		 *
		 * @param bool $needed Default decision.
		 */
		if ( ! apply_filters( 'sellai_stock_enqueue_assets', $needed ) || empty( SellAI_Stock_Warehouses::all( true ) ) ) {
			return;
		}

		wp_enqueue_style( 'sellai-stock', SELLAI_STOCK_URL . 'assets/css/frontend.css', array(), self::asset_version( 'assets/css/frontend.css' ) );
		wp_add_inline_style( 'sellai-stock', SellAI_Stock_Settings::css_vars() );

		wp_enqueue_script( 'sellai-stock', SELLAI_STOCK_URL . 'assets/js/frontend.js', array(), self::asset_version( 'assets/js/frontend.js' ), true );
		wp_localize_script(
			'sellai-stock',
			'sellaiStock',
			array(
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'nonce'           => wp_create_nonce( SellAI_Stock_Cart::NONCE ),
				'priceSelector'   => (string) $settings['price_selector'],
				'pickerSelectors' => (string) $settings['picker_selectors'],
				'showStockQty'    => (bool) $settings['show_stock_qty'],
				'style'           => self::style(),
				'i18n'            => array(
					'chooseWarehouse' => __( 'Choose a warehouse', 'sell-ai-stock' ),
					'close'           => __( 'Close', 'sell-ai-stock' ),
					'quantity'        => __( 'Quantity', 'sell-ai-stock' ),
					'decrease'        => __( 'Decrease quantity', 'sell-ai-stock' ),
					'increase'        => __( 'Increase quantity', 'sell-ai-stock' ),
					'addToCart'       => __( 'Add to cart', 'sell-ai-stock' ),
					'added'           => __( 'Added to cart', 'sell-ai-stock' ),
					'changeWarehouse' => __( 'Change warehouse', 'sell-ai-stock' ),
					'outOfStock'      => __( 'Out of stock', 'sell-ai-stock' ),
					/* translators: %s: quantity */
					'inStockQty'      => __( '%s pcs', 'sell-ai-stock' ),
					'inStock'         => __( 'In stock', 'sell-ai-stock' ),
					/* translators: %s: quantity */
					'stockText'       => __( '%s in stock', 'sell-ai-stock' ),
					/* translators: %s: formatted minimum order value */
					'minOrder'        => __( 'Minimum order value from this warehouse: %s', 'sell-ai-stock' ),
					'multiNotice'     => __( 'Orders from several warehouses are shipped as separate parcels.', 'sell-ai-stock' ),
					'error'           => __( 'Something went wrong. Please try again.', 'sell-ai-stock' ),
				),
			)
		);
	}

	/**
	 * Cache-busting version for an asset.
	 *
	 * @param string $relative Path relative to the plugin dir.
	 * @return string
	 */
	private static function asset_version( $relative ) {
		$file = SELLAI_STOCK_DIR . $relative;
		return SELLAI_STOCK_VERSION . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' );
	}

	/**
	 * Public data for one warehouse entry (used by JS).
	 *
	 * @param WC_Product $product Product.
	 * @param array      $wh      Warehouse entry.
	 * @return array
	 */
	public static function public_entry( $product, array $wh ) {
		$price = null === $wh['price'] ? (float) $product->get_price() : (float) $wh['price'];
		$entry = array(
			'id'           => $wh['id'],
			'name'         => $wh['name'],
			'stock'        => (int) $wh['stock'],
			'inStock'      => $wh['stock'] > 0 || $product->backorders_allowed(),
			'backorders'   => $product->backorders_allowed(),
			'priceHtml'    => wc_price( wc_get_price_to_display( $product, array( 'price' => $price ) ) ),
			'shippingInfo' => $wh['shipping_info'],
			'minOrderHtml' => $wh['min_order'] > 0 ? wc_price( $wh['min_order'] ) : '',
		);

		/**
		 * Filters the public data of one warehouse of a product (product page selector,
		 * tile picker, cart). Add-ons may change "shippingInfo" (plain text) and set
		 * "shippingEta" (string or array, printed as the data-sellai-eta attribute next
		 * to the shipping text so a script can keep it up to date on cached pages).
		 *
		 * @since 2.1.0
		 *
		 * @param array      $entry   Entry.
		 * @param WC_Product $product Product or variation.
		 * @param array      $wh      Warehouse data of the product (id, name, stock, price, shipping_info, min_order).
		 */
		return (array) apply_filters( 'sellai_stock_public_entry', $entry, $product, $wh );
	}

	/**
	 * Attribute with the add-on data of the shipping text (see sellai_stock_public_entry).
	 *
	 * @param array $wh Entry.
	 * @return string Attribute with a leading space, or "".
	 */
	private static function eta_attr( array $wh ) {
		if ( empty( $wh['shippingEta'] ) ) {
			return '';
		}
		$value = is_string( $wh['shippingEta'] ) ? $wh['shippingEta'] : (string) wp_json_encode( $wh['shippingEta'] );
		return ' data-sellai-eta="' . esc_attr( $value ) . '"';
	}

	/**
	 * Available selector styles.
	 *
	 * @return array<string,string> Style => label.
	 */
	public static function styles() {
		return array(
			'cards'    => __( 'Cards', 'sell-ai-stock' ),
			'list'     => __( 'Compact list', 'sell-ai-stock' ),
			'pills'    => __( 'Buttons', 'sell-ai-stock' ),
			'dropdown' => __( 'Drop-down', 'sell-ai-stock' ),
			'minimal'  => __( 'Minimal (theme look)', 'sell-ai-stock' ),
		);
	}

	/**
	 * Current selector style.
	 *
	 * @return string
	 */
	public static function style() {
		$style = (string) SellAI_Stock_Settings::get( 'selector_style' );
		return isset( self::styles()[ $style ] ) ? $style : 'cards';
	}

	/**
	 * Stock label for a warehouse.
	 *
	 * @param int  $stock      Stock.
	 * @param bool $backorders Backorders allowed.
	 * @return string
	 */
	public static function stock_label( $stock, $backorders ) {
		if ( $stock <= 0 ) {
			return $backorders ? __( 'On backorder', 'sell-ai-stock' ) : __( 'Out of stock', 'sell-ai-stock' );
		}
		if ( SellAI_Stock_Settings::get( 'show_stock_qty' ) ) {
			/* translators: %s: quantity */
			return sprintf( __( '%s pcs', 'sell-ai-stock' ), wc_stock_amount( $stock ) );
		}
		return __( 'In stock', 'sell-ai-stock' );
	}

	/**
	 * Display entries for the selector of one product or variation.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array[]
	 */
	public static function view_entries( $product ) {
		$out = array();
		foreach ( SellAI_Stock_Product_Stock::get( $product->get_id() ) as $wh ) {
			$entry               = self::public_entry( $product, $wh );
			$entry['stockLabel'] = self::stock_label( $entry['stock'], $entry['backorders'] );
			$out[]               = $entry;
		}
		return $out;
	}

	/**
	 * Render a warehouse selector.
	 *
	 * Entries need: id, name, stock, inStock, backorders, priceHtml, shippingInfo, stockLabel.
	 *
	 * @param array $entries Entries.
	 * @param array $args    {
	 *     @type string $style    Selector style (see styles()).
	 *     @type string $uid      Unique suffix for element IDs.
	 *     @type string $field    Input name. Default the add-to-cart field.
	 *     @type bool   $disabled Render all inputs disabled (variations waiting for a choice).
	 * }
	 */
	public static function render_selector( array $entries, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'style'    => self::style(),
				'uid'      => 'p',
				'field'    => SellAI_Stock_Cart::ITEM_KEY,
				'disabled' => false,
			)
		);
		if ( empty( $entries ) ) {
			return;
		}
		$style = $args['style'];
		$uid   = sanitize_html_class( (string) $args['uid'] );

		if ( 1 === count( $entries ) ) {
			$wh = reset( $entries );
			?>
			<div class="sellai-stock-single sellai-stock-style-<?php echo esc_attr( $style ); ?>" data-sellai-stock-selector>
				<input type="hidden" name="<?php echo esc_attr( $args['field'] ); ?>" value="<?php echo esc_attr( $wh['id'] ); ?>" <?php disabled( $args['disabled'] ); ?>>
				<span class="sellai-stock-single__icon" aria-hidden="true">
					<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
				</span>
				<span class="sellai-stock-single__label"><?php esc_html_e( 'Ships from:', 'sell-ai-stock' ); ?></span>
				<span class="sellai-stock-single__body">
					<span class="sellai-stock-single__name"><?php echo esc_html( $wh['name'] ); ?></span>
					<?php if ( '' !== $wh['shippingInfo'] ) : ?>
						<span class="sellai-stock-single__shipping"<?php echo self::eta_attr( $wh ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in eta_attr(). ?>><?php echo esc_html( $wh['shippingInfo'] ); ?></span>
					<?php endif; ?>
				</span>
				<span class="sellai-stock-badge <?php echo $wh['stock'] > 0 ? 'is-in' : 'is-out'; ?>"><?php echo esc_html( $wh['stockLabel'] ); ?></span>
			</div>
			<?php
			return;
		}

		// Preselect the first warehouse with stock.
		$selected = '';
		foreach ( $entries as $wh ) {
			if ( $wh['inStock'] ) {
				$selected = $wh['id'];
				break;
			}
		}
		$current = null;
		foreach ( $entries as $wh ) {
			if ( $wh['id'] === $selected ) {
				$current = $wh;
			}
		}
		$details = $current ? self::details_text( $current ) : '';

		if ( 'dropdown' === $style ) {
			$select_id = 'sellai-stock-select-' . $uid;
			?>
			<div class="sellai-stock-selector sellai-stock-style-dropdown" data-sellai-stock-selector>
				<label class="sellai-stock-selector__label" for="<?php echo esc_attr( $select_id ); ?>"><?php esc_html_e( 'Availability — choose where to order from:', 'sell-ai-stock' ); ?></label>
				<select id="<?php echo esc_attr( $select_id ); ?>" name="<?php echo esc_attr( $args['field'] ); ?>" class="sellai-stock-select" <?php disabled( $args['disabled'] ); ?>>
					<?php foreach ( $entries as $wh ) : ?>
						<option value="<?php echo esc_attr( $wh['id'] ); ?>" <?php selected( $wh['id'], $selected ); ?> <?php disabled( ! $wh['inStock'] ); ?> <?php self::data_attrs( $wh ); ?>>
							<?php echo esc_html( $wh['name'] . ' — ' . self::plain_price( $wh['priceHtml'] ) . ' — ' . $wh['stockLabel'] ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<p class="sellai-stock-selector__details" aria-live="polite"><?php echo esc_html( $details ); ?></p>
			</div>
			<?php
			return;
		}
		?>
		<fieldset class="sellai-stock-selector sellai-stock-style-<?php echo esc_attr( $style ); ?>" data-sellai-stock-selector>
			<legend class="sellai-stock-selector__label"><?php esc_html_e( 'Availability — choose where to order from:', 'sell-ai-stock' ); ?></legend>
			<div class="sellai-stock-selector__grid">
				<?php
				foreach ( $entries as $wh ) :
					$is_sel   = $wh['id'] === $selected;
					$input_id = 'sellai-stock-wh-' . $uid . '-' . sanitize_html_class( $wh['id'] );
					?>
					<label class="sellai-stock-card<?php echo $is_sel ? ' is-selected' : ''; ?><?php echo $wh['inStock'] ? '' : ' is-unavailable'; ?>" for="<?php echo esc_attr( $input_id ); ?>" <?php self::data_attrs( $wh ); ?>>
						<input type="radio" class="sellai-stock-card__input" id="<?php echo esc_attr( $input_id ); ?>" name="<?php echo esc_attr( $args['field'] ); ?>" value="<?php echo esc_attr( $wh['id'] ); ?>" data-available="<?php echo $wh['inStock'] ? '1' : '0'; ?>" <?php checked( $is_sel ); ?> <?php disabled( $args['disabled'] || ! $wh['inStock'] ); ?>>
						<span class="sellai-stock-card__radio" aria-hidden="true"></span>
						<span class="sellai-stock-card__info">
							<span class="sellai-stock-card__name"><?php echo esc_html( $wh['name'] ); ?></span>
							<span class="sellai-stock-card__price"><?php echo wp_kses_post( $wh['priceHtml'] ); ?></span>
							<?php if ( '' !== $wh['shippingInfo'] ) : ?>
								<span class="sellai-stock-card__shipping"<?php echo self::eta_attr( $wh ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in eta_attr(). ?>><?php echo esc_html( $wh['shippingInfo'] ); ?></span>
							<?php endif; ?>
						</span>
						<span class="sellai-stock-badge <?php echo $wh['stock'] > 0 ? 'is-in' : 'is-out'; ?>"><?php echo esc_html( $wh['stockLabel'] ); ?></span>
					</label>
				<?php endforeach; ?>
			</div>
			<?php if ( 'pills' === $style ) : ?>
				<p class="sellai-stock-selector__details" aria-live="polite"><?php echo esc_html( $details ); ?></p>
			<?php endif; ?>
		</fieldset>
		<?php
	}

	/**
	 * Data attributes read by the front-end script.
	 *
	 * @param array $wh Entry.
	 */
	private static function data_attrs( array $wh ) {
		printf(
			'data-stock="%1$s" data-backorders="%2$s" data-price-html="%3$s" data-details="%4$s"',
			esc_attr( (string) $wh['stock'] ),
			$wh['backorders'] ? '1' : '0',
			esc_attr( $wh['priceHtml'] ),
			esc_attr( self::details_text( $wh ) )
		);
		echo self::eta_attr( $wh ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in eta_attr().
	}

	/**
	 * "Shipping info · stock" line used by the compact styles.
	 *
	 * @param array $wh Entry.
	 * @return string
	 */
	private static function details_text( array $wh ) {
		return implode( ' · ', array_filter( array( $wh['shippingInfo'], $wh['stockLabel'] ) ) );
	}

	/**
	 * Plain-text price from wc_price() markup.
	 *
	 * @param string $html Price HTML.
	 * @return string
	 */
	private static function plain_price( $html ) {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, get_bloginfo( 'charset' ) ) );
	}

	/**
	 * Warehouse selector on the product page, before the add-to-cart button.
	 * Works without JavaScript for simple products (inputs posted with the form).
	 * Variable products get one pre-rendered selector per variation, shown by the
	 * script when the customer picks a variation.
	 */
	public static function product_selector() {
		global $product;
		if ( ! $product instanceof WC_Product || $product->is_type( array( 'grouped', 'external' ) ) ) {
			return;
		}

		if ( $product->is_type( 'variable' ) ) {
			$blocks = array();
			foreach ( $product->get_children() as $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( ! $variation || ! $variation->variation_is_visible() ) {
					continue;
				}
				$entries = self::view_entries( $variation );
				if ( $entries ) {
					$blocks[ $variation_id ] = $entries;
				}
			}
			if ( ! $blocks ) {
				return;
			}
			echo '<div class="sellai-stock-variations" data-sellai-stock-variations>';
			foreach ( $blocks as $variation_id => $entries ) {
				echo '<div class="sellai-stock-variation" data-variation-id="' . esc_attr( (string) $variation_id ) . '" hidden>';
				self::render_selector(
					$entries,
					array(
						'uid'      => (string) $variation_id,
						'disabled' => true,
					)
				);
				echo '</div>';
			}
			echo '</div>';
			return;
		}

		self::render_selector( self::view_entries( $product ), array( 'uid' => (string) $product->get_id() ) );
	}

	/**
	 * Mark loop add-to-cart buttons of multi-warehouse products so the JS opens the picker.
	 *
	 * @param array      $args    Button args.
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public static function loop_button_args( $args, $product ) {
		if ( ! SellAI_Stock_Settings::get( 'loop_picker' ) || ! $product instanceof WC_Product || ! $product->is_type( 'simple' ) ) {
			return $args;
		}
		if ( count( SellAI_Stock_Product_Stock::get( $product->get_id() ) ) < 2 ) {
			return $args;
		}
		$args['class']                                  = trim( ( isset( $args['class'] ) ? $args['class'] : '' ) . ' sellai-stock-picker' );
		$args['attributes']['data-sellai-stock-picker'] = '1';
		return $args;
	}

	/**
	 * AJAX: public warehouse data for a product (used by the tile picker and the cart).
	 */
	public static function ajax_product() {
		// Read-only, public catalogue data: no nonce required.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$product_id = isset( $_GET['product_id'] ) ? absint( $_GET['product_id'] ) : 0;
		$product    = $product_id ? wc_get_product( $product_id ) : null;

		$post_id = $product && $product->is_type( 'variation' ) ? $product->get_parent_id() : $product_id;
		if ( ! $product || 'publish' !== get_post_status( $post_id ) || post_password_required( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Product not found.', 'sell-ai-stock' ) ), 404 );
		}

		$entries = array();
		foreach ( SellAI_Stock_Product_Stock::get( $product->get_id() ) as $wh ) {
			$entries[] = self::public_entry( $product, $wh );
		}

		wp_send_json_success(
			array(
				'productId'   => $product->get_id(),
				'name'        => wp_strip_all_tags( $product->get_name() ),
				'purchasable' => $product->is_purchasable() && $product->is_type( 'simple' ),
				'warehouses'  => $entries,
			)
		);
	}

	/**
	 * AJAX: add a simple product to the cart from a chosen warehouse (tile picker).
	 */
	public static function ajax_add_to_cart() {
		if ( ! check_ajax_referer( SellAI_Stock_Cart::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Please refresh the page.', 'sell-ai-stock' ) ), 403 );
		}

		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		$quantity   = isset( $_POST['quantity'] ) ? wc_stock_amount( sanitize_text_field( wp_unslash( $_POST['quantity'] ) ) ) : 1;
		$quantity   = $quantity > 0 ? $quantity : 1;
		$product    = $product_id ? wc_get_product( $product_id ) : null;

		if ( ! $product || ! $product->is_type( 'simple' ) || ! $product->is_purchasable() ) {
			wp_send_json_error( array( 'message' => __( 'This product cannot be purchased.', 'sell-ai-stock' ) ) );
		}

		// The chosen warehouse is read from $_POST[ sellai_stock_wh ] by the cart validation.
		// The same WooCommerce core hook its own add-to-cart runs, so other plugins' checks apply here too.
		$passed = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, $quantity ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$key    = $passed ? WC()->cart->add_to_cart( $product_id, $quantity ) : false;

		if ( ! $key ) {
			$notices = wc_get_notices( 'error' );
			wc_clear_notices();
			$last    = $notices ? end( $notices ) : null;
			$message = $last ? wp_strip_all_tags( is_array( $last ) ? $last['notice'] : (string) $last ) : __( 'Could not add the product to the cart.', 'sell-ai-stock' );
			wp_send_json_error( array( 'message' => $message ) );
		}

		wc_clear_notices();

		/** This action is documented in woocommerce/includes/class-wc-ajax.php */
		do_action( 'woocommerce_ajax_added_to_cart', $product_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.

		ob_start();
		woocommerce_mini_cart();
		$mini_cart = ob_get_clean();

		wp_send_json_success(
			array(
				/** This filter is documented in woocommerce/includes/class-wc-ajax.php */
				'fragments' => apply_filters(
					'woocommerce_add_to_cart_fragments', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
					array( 'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content">' . $mini_cart . '</div>' )
				),
				'cart_hash' => WC()->cart->get_cart_hash(),
			)
		);
	}
}
