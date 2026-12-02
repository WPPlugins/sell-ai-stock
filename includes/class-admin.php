<?php
/**
 * Admin screens: WooCommerce → Warehouses.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings page with tabs: start, warehouses, stock & prices, data sources, log, settings, API.
 */
final class SellAI_Stock_Admin {

	const PAGE = 'sellai-stock';
	const CAP  = 'manage_woocommerce';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'option_page_capability_sellai_stock_settings', array( __CLASS__, 'capability' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SELLAI_STOCK_FILE ), array( __CLASS__, 'action_links' ) );

		add_action( 'admin_post_sellai_stock_save_warehouses', array( __CLASS__, 'handle_save_warehouses' ) );
		add_action( 'admin_post_sellai_stock_generate_token', array( __CLASS__, 'handle_generate_token' ) );
		add_action( 'admin_post_sellai_stock_revoke_token', array( __CLASS__, 'handle_revoke_token' ) );
	}

	/**
	 * Capability for options.php.
	 *
	 * @return string
	 */
	public static function capability() {
		return self::CAP;
	}

	/**
	 * Admin menu entry under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Sell.AI Stock – Warehouses', 'sell-ai-stock' ),
			__( 'Warehouses', 'sell-ai-stock' ),
			self::CAP,
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * "Settings" link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'sell-ai-stock' ) . '</a>' );
		return $links;
	}

	/**
	 * Register the general settings option.
	 */
	public static function register_settings() {
		register_setting(
			'sellai_stock_settings',
			SellAI_Stock_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'SellAI_Stock_Settings', 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Page URL.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Extra query args.
	 * @return string
	 */
	public static function url( $tab = '', array $args = array() ) {
		$query = array( 'page' => self::PAGE );
		if ( '' !== $tab ) {
			$query['tab'] = $tab;
		}
		return add_query_arg( array_merge( $query, $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Enqueue admin assets on plugin screens and the product editor.
	 *
	 * @param string $hook Screen hook.
	 */
	public static function enqueue( $hook ) {
		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_page = false !== strpos( (string) $hook, self::PAGE );
		$is_prod = $screen && 'product' === $screen->id;
		if ( ! $is_page && ! $is_prod ) {
			return;
		}
		$mtime = 0;
		foreach ( array( 'assets/js/admin.js', 'assets/js/admin-grid.js', 'assets/css/admin.css', 'assets/css/frontend.css' ) as $file ) {
			$mtime = max( $mtime, file_exists( SELLAI_STOCK_DIR . $file ) ? (int) filemtime( SELLAI_STOCK_DIR . $file ) : 0 );
		}
		$ver = SELLAI_STOCK_VERSION . '.' . $mtime;
		wp_enqueue_style( 'sellai-stock-admin', SELLAI_STOCK_URL . 'assets/css/admin.css', array(), $ver );
		if ( $is_page ) {
			// Storefront styles for the selector previews on the settings tab.
			wp_enqueue_style( 'sellai-stock', SELLAI_STOCK_URL . 'assets/css/frontend.css', array(), $ver );
			wp_add_inline_style( 'sellai-stock', SellAI_Stock_Settings::css_vars() );
		}
		wp_enqueue_script( 'sellai-stock-admin', SELLAI_STOCK_URL . 'assets/js/admin.js', array(), $ver, true );
		wp_localize_script(
			'sellai-stock-admin',
			'sellaiStockAdmin',
			array(
				'copied' => __( 'Copied', 'sell-ai-stock' ),
			)
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $is_page && isset( $_GET['tab'] ) && 'stock' === sanitize_key( $_GET['tab'] ) ) {
			wp_enqueue_script( 'sellai-stock-grid', SELLAI_STOCK_URL . 'assets/js/admin-grid.js', array(), $ver, true );
			wp_localize_script(
				'sellai-stock-grid',
				'sellaiStockGrid',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( SellAI_Stock_Admin_Grid::NONCE ),
					'i18n'    => array(
						'save'      => __( 'Save changes', 'sell-ai-stock' ),
						/* translators: %d: number of changed rows */
						'saveCount' => __( 'Save changes (%d)', 'sell-ai-stock' ),
						'saving'    => __( 'Saving…', 'sell-ai-stock' ),
						'saved'     => __( 'All changes saved.', 'sell-ai-stock' ),
						/* translators: %d: number of rows */
						'problems'  => __( '%d rows were not saved (marked red, hover for details).', 'sell-ai-stock' ),
						'error'     => __( 'Something went wrong. Please try again.', 'sell-ai-stock' ),
					),
				)
			);
		}
	}

	/**
	 * Redirect back to a tab with a message code.
	 *
	 * @param string $tab     Tab.
	 * @param string $message Message code.
	 * @param array  $args    Extra args.
	 */
	private static function back( $tab, $message, array $args = array() ) {
		wp_safe_redirect( self::url( $tab, array_merge( array( 'sellai_msg' => $message ), $args ) ) );
		exit;
	}

	/**
	 * Verify capability and nonce for admin-post handlers.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'sell-ai-stock' ), 403 );
		}
		check_admin_referer( $action );
	}

	/*
	|--------------------------------------------------------------------------
	| Handlers
	|--------------------------------------------------------------------------
	*/

	/**
	 * Save the warehouse registry.
	 */
	public static function handle_save_warehouses() {
		self::guard( 'sellai_stock_save_warehouses' );

		// Each field is sanitised in SellAI_Stock_Warehouses::normalize(); nonce verified in guard().
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing
		$rows  = isset( $_POST['warehouses'] ) && is_array( $_POST['warehouses'] ) ? wp_unslash( $_POST['warehouses'] ) : array();
		$clean = array();
		$taken = array_keys( SellAI_Stock_Warehouses::all() );
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && ! empty( $row['id'] ) ) {
				$taken[] = SellAI_Stock_Warehouses::sanitize_id( sanitize_text_field( $row['id'] ) );
			}
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id   = isset( $row['id'] ) ? SellAI_Stock_Warehouses::sanitize_id( sanitize_text_field( $row['id'] ) ) : '';
			$name = isset( $row['name'] ) ? sanitize_text_field( $row['name'] ) : '';
			if ( '' === $id && '' !== trim( $name ) ) {
				// New warehouse typed by name only: make its code from the name.
				$id      = SellAI_Stock_Warehouses::id_from_name( $name, $taken );
				$taken[] = $id;
			}
			$clean[] = array(
				'id'               => $id,
				'name'             => isset( $row['name'] ) ? sanitize_text_field( $row['name'] ) : '',
				'enabled'          => ! empty( $row['enabled'] ),
				'shipping_info'    => isset( $row['shipping_info'] ) ? sanitize_text_field( $row['shipping_info'] ) : '',
				'min_order'        => isset( $row['min_order'] ) ? wc_format_decimal( sanitize_text_field( $row['min_order'] ) ) : 0,
				'shipping_methods' => isset( $row['shipping_methods'] ) ? array_map( 'sanitize_text_field', (array) $row['shipping_methods'] ) : array(),
			);
		}
		SellAI_Stock_Warehouses::save_all( $clean );
		self::back( 'warehouses', 'saved', array( 'purged' => SellAI_Stock_Warehouses::$purged ) );
	}

	/**
	 * Generate a new API token (shown once).
	 */
	public static function handle_generate_token() {
		self::guard( 'sellai_stock_generate_token' );
		$token = SellAI_Stock_REST_API::generate_token();
		set_transient( 'sellai_stock_new_token_' . get_current_user_id(), $token, 5 * MINUTE_IN_SECONDS );
		self::back( 'api', 'token_created' );
	}

	/**
	 * Revoke the API token.
	 */
	public static function handle_revoke_token() {
		self::guard( 'sellai_stock_revoke_token' );
		SellAI_Stock_REST_API::revoke_token();
		self::back( 'api', 'token_revoked' );
	}

	/*
	|--------------------------------------------------------------------------
	| Notices
	|--------------------------------------------------------------------------
	*/

	/**
	 * Messages after redirects.
	 */
	private static function messages() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$code = isset( $_GET['sellai_msg'] ) ? sanitize_key( $_GET['sellai_msg'] ) : '';
		$text = '';
		$type = 'success';
		switch ( $code ) {
			case 'saved':
				$text   = __( 'Warehouses saved.', 'sell-ai-stock' );
				$purged = isset( $_GET['purged'] ) ? absint( $_GET['purged'] ) : 0;
				if ( $purged ) {
					$text .= ' ' . sprintf(
						/* translators: %d: number of products and variations */
						_n( 'The deleted warehouses were removed from %d product.', 'The deleted warehouses were removed from %d products.', $purged, 'sell-ai-stock' ),
						$purged
					);
				}
				break;
			case 'token_created':
				$text = __( 'A new API token has been generated. The previous token no longer works.', 'sell-ai-stock' );
				break;
			case 'token_revoked':
				$text = __( 'The API token has been revoked. Token-based API access is disabled.', 'sell-ai-stock' );
				$type = 'warning';
				break;
		}
		// phpcs:enable
		if ( '' !== $text ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $text ) );
		}
	}

	/*
	|--------------------------------------------------------------------------
	| Rendering
	|--------------------------------------------------------------------------
	*/

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$complete = SellAI_Stock_Admin_Start::complete();
		$tabs     = array(
			'start'      => $complete ? __( 'Start', 'sell-ai-stock' ) : __( 'Start here', 'sell-ai-stock' ),
			'warehouses' => __( 'Warehouses', 'sell-ai-stock' ),
			'stock'      => __( 'Stock & prices', 'sell-ai-stock' ),
			'pull'       => __( 'Data sources', 'sell-ai-stock' ),
			'log'        => __( 'Log', 'sell-ai-stock' ),
			'settings'   => __( 'Settings', 'sell-ai-stock' ),
		);
		if ( self::dev_mode() ) {
			$tabs['api'] = __( 'API & integrations', 'sell-ai-stock' );
		}
		/**
		 * Filters the tabs of the plugin page (add-ons add their own and render them on
		 * the "sellai_stock_admin_tab_{$slug}" action).
		 *
		 * @param array<string,string> $tabs     Labels keyed by slug.
		 * @param bool                 $dev_mode Whether the developer tabs are shown.
		 */
		$tabs    = (array) apply_filters( 'sellai_stock_admin_tabs', $tabs, self::dev_mode() );
		$default = $complete ? 'warehouses' : 'start';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : $default;
		$tab = isset( $tabs[ $tab ] ) ? $tab : $default;
		?>
		<div class="wrap sellai-stock-admin">
			<h1 class="sellai-stock-title"><img class="sellai-stock-logo" src="<?php echo esc_url( SELLAI_STOCK_URL . 'assets/images/icon.png' ); ?>" width="32" height="32" alt=""><?php esc_html_e( 'Sell.AI Stock – Warehouses & suppliers', 'sell-ai-stock' ); ?></h1>
			<?php self::messages(); ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $slug ) ); ?>" class="nav-tab<?php echo $slug === $tab ? ' nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			switch ( $tab ) {
				case 'settings':
					self::render_settings();
					break;
				case 'api':
					self::render_api();
					break;
				case 'stock':
					SellAI_Stock_Admin_Grid::render();
					break;
				case 'log':
					SellAI_Stock_Admin_Log::render();
					break;
				case 'start':
					SellAI_Stock_Admin_Start::render();
					break;
				case 'warehouses':
					self::render_warehouses();
					break;
				default:
					if ( has_action( 'sellai_stock_admin_tab_' . $tab ) ) {
						/**
						 * Renders a tab added by an add-on.
						 */
						do_action( 'sellai_stock_admin_tab_' . $tab );
					} elseif ( 'pull' === $tab ) {
						SellAI_Stock_Admin_Pro::render_data_sources();
					} else {
						self::render_warehouses();
					}
			}
			?>
		</div>
		<?php
	}

	/**
	 * Whether the developer tabs and options are shown: switched on in Settings, or
	 * automatically when an API token or a webhook is already in use.
	 *
	 * @return bool
	 */
	public static function dev_mode() {
		/**
		 * Whether an add-on uses a developer feature (e.g. webhooks), so the developer
		 * tabs stay visible.
		 *
		 * @param bool $in_use Default false.
		 */
		return (bool) SellAI_Stock_Settings::get( 'dev_mode' ) || SellAI_Stock_REST_API::token_info() || apply_filters( 'sellai_stock_dev_features_in_use', false );
	}

	/**
	 * Small "?" with an explanation (hover or keyboard focus).
	 *
	 * @param string $text Explanation.
	 */
	public static function help( $text ) {
		printf(
			'<span class="sellai-help" tabindex="0" role="note" aria-label="%1$s"><span class="sellai-help__icon" aria-hidden="true">?</span><span class="sellai-help__tip" aria-hidden="true">%2$s</span></span>',
			esc_attr( $text ),
			esc_html( $text )
		);
	}

	/**
	 * Shipping method instances (rate ID => label), including disabled ones.
	 *
	 * @return array<string,string>
	 */
	private static function shipping_rate_options() {
		$out = array();
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return $out;
		}
		foreach ( WC_Shipping_Zones::get_zones() as $zone ) {
			foreach ( $zone['shipping_methods'] as $method ) {
				$out[ $method->get_rate_id() ] = $zone['zone_name'] . ' — ' . $method->get_title();
			}
		}
		$rest = new WC_Shipping_Zone( 0 );
		foreach ( $rest->get_shipping_methods( false ) as $method ) {
			$out[ $method->get_rate_id() ] = __( 'Locations not covered by your other zones', 'sell-ai-stock' ) . ' — ' . $method->get_title();
		}
		return $out;
	}

	/**
	 * One registry row.
	 *
	 * @param string $index  Row index.
	 * @param array  $wh     Warehouse.
	 * @param array  $rates  Shipping rate options.
	 * @param bool   $is_new Whether the ID is editable.
	 */
	private static function render_row( $index, array $wh, array $rates, $is_new ) {
		$name = 'warehouses[' . $index . ']';
		?>
		<tr class="sellai-stock-row">
			<td class="sellai-col-id">
				<input type="text" name="<?php echo esc_attr( $name ); ?>[id]" value="<?php echo esc_attr( $wh['id'] ); ?>" class="code sellai-wh-id" maxlength="64" pattern="[A-Za-z0-9_.\-]+" <?php echo $is_new ? 'data-auto="1"' : 'readonly'; ?> placeholder="<?php esc_attr_e( 'automatic', 'sell-ai-stock' ); ?>" aria-label="<?php esc_attr_e( 'Code', 'sell-ai-stock' ); ?>">
			</td>
			<td><input type="text" name="<?php echo esc_attr( $name ); ?>[name]" value="<?php echo esc_attr( $wh['name'] ); ?>" class="regular-text sellai-wh-name" placeholder="<?php esc_attr_e( 'e.g. Main warehouse', 'sell-ai-stock' ); ?>" aria-label="<?php esc_attr_e( 'Name', 'sell-ai-stock' ); ?>"></td>
			<td class="sellai-stock-center"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( ! empty( $wh['enabled'] ) ); ?>></td>
			<td><input type="text" name="<?php echo esc_attr( $name ); ?>[shipping_info]" value="<?php echo esc_attr( $wh['shipping_info'] ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. Ships within 24 h', 'sell-ai-stock' ); ?>"></td>
			<td><input type="number" name="<?php echo esc_attr( $name ); ?>[min_order]" value="<?php echo esc_attr( $wh['min_order'] > 0 ? (string) $wh['min_order'] : '' ); ?>" min="0" step="0.01" class="small-text"></td>
			<td>
				<?php if ( $rates ) : ?>
					<select name="<?php echo esc_attr( $name ); ?>[shipping_methods][]" multiple size="<?php echo esc_attr( (string) min( 5, max( 2, count( $rates ) ) ) ); ?>" class="sellai-stock-methods">
						<?php foreach ( $rates as $rate_id => $label ) : ?>
							<option value="<?php echo esc_attr( $rate_id ); ?>" <?php selected( in_array( (string) $rate_id, $wh['shipping_methods'], true ) ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				<?php else : ?>
					<span class="description"><?php esc_html_e( 'No shipping methods configured.', 'sell-ai-stock' ); ?></span>
				<?php endif; ?>
			</td>
			<td><button type="button" class="button-link sellai-stock-remove-row" aria-label="<?php esc_attr_e( 'Remove warehouse', 'sell-ai-stock' ); ?>"<?php if ( ! $is_new ) : ?> data-remove-confirm="<?php echo esc_attr( sprintf( /* translators: %s: warehouse name */ __( 'Delete warehouse "%s"? After you save, its stock and prices are removed from all products and variations. This cannot be undone.', 'sell-ai-stock' ), $wh['name'] ) ); ?>"<?php endif; ?>>&times;</button></td>
		</tr>
		<?php
	}

	/**
	 * Warehouses tab.
	 */
	private static function render_warehouses() {
		$rates = self::shipping_rate_options();
		$all   = SellAI_Stock_Warehouses::all();
		$blank = SellAI_Stock_Warehouses::normalize( array() );
		?>
		<p class="description sellai-stock-intro">
			<?php esc_html_e( 'Add every place you sell from: your own warehouses, shops or suppliers. Just type the name customers should see. Then enter the stock of each product per warehouse in the "Stock & prices" tab.', 'sell-ai-stock' ); ?>
		</p>
		<?php if ( ! $all ) : ?>
			<div class="sellai-stock-empty">
				<strong><?php esc_html_e( 'No warehouses yet.', 'sell-ai-stock' ); ?></strong>
				<?php esc_html_e( 'Type the name of your first warehouse below (e.g. "Main warehouse") and click "Save warehouses".', 'sell-ai-stock' ); ?>
			</div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="sellai_stock_save_warehouses">
			<?php wp_nonce_field( 'sellai_stock_save_warehouses' ); ?>
			<p class="sellai-stock-ids-toggle">
				<label><input type="checkbox" id="sellai-stock-show-ids" <?php checked( self::dev_mode() ); ?>> <?php esc_html_e( 'Show warehouse codes (needed only for integrations and CSV files)', 'sell-ai-stock' ); ?></label>
			</p>
			<table class="widefat striped sellai-stock-registry<?php echo self::dev_mode() ? ' show-ids' : ''; ?>" id="sellai-stock-registry">
				<thead>
					<tr>
						<th class="sellai-col-id"><?php esc_html_e( 'Code', 'sell-ai-stock' ); ?> <?php self::help( __( 'Short code other systems and CSV files use for this warehouse. Made from the name automatically; it cannot be changed later.', 'sell-ai-stock' ) ); ?></th>
						<th><?php esc_html_e( 'Name (shown to customers)', 'sell-ai-stock' ); ?></th>
						<th class="sellai-stock-center"><?php esc_html_e( 'Active', 'sell-ai-stock' ); ?> <?php self::help( __( 'Untick to hide the warehouse from customers for a while (e.g. stocktaking). Its stock is kept.', 'sell-ai-stock' ) ); ?></th>
						<th><?php esc_html_e( 'Shipping info', 'sell-ai-stock' ); ?> <?php self::help( __( 'Short text shown next to the warehouse on the product page, e.g. "Ships within 24 h" or a pickup address.', 'sell-ai-stock' ) ); ?></th>
						<th><?php echo esc_html( sprintf( /* translators: %s: currency symbol */ __( 'Minimum order (%s, gross)', 'sell-ai-stock' ), get_woocommerce_currency_symbol() ) ); ?> <?php self::help( __( 'Customers cannot check out until products from this warehouse are worth at least this much. Leave empty for no minimum.', 'sell-ai-stock' ) ); ?></th>
						<th><?php esc_html_e( 'Allowed shipping methods', 'sell-ai-stock' ); ?> <?php self::help( __( 'Which delivery options customers can choose for parcels from this warehouse. None selected = all of them.', 'sell-ai-stock' ) ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody id="sellai-stock-rows">
					<?php
					$i = 0;
					foreach ( $all as $wh ) {
						self::render_row( (string) $i++, $wh, $rates, false );
					}
					if ( ! $all ) {
						self::render_row( '0', $blank, $rates, true );
					}
					?>
				</tbody>
			</table>
			<template id="sellai-stock-row-template">
				<?php self::render_row( '__i__', $blank, $rates, true ); ?>
			</template>
			<p>
				<button type="button" class="button" id="sellai-stock-add-row"><?php esc_html_e( '+ Add warehouse', 'sell-ai-stock' ); ?></button>
			</p>
			<p class="description">
				<?php esc_html_e( 'Shipping methods: none selected = all methods allowed. Hold Ctrl (⌘ on Mac) to select several. Deleting a warehouse (×) also removes its stock from all products; to hide it for a while, untick "Active" instead.', 'sell-ai-stock' ); ?>
			</p>
			<?php submit_button( __( 'Save warehouses', 'sell-ai-stock' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Settings tab.
	 */
	private static function render_settings() {
		$s   = SellAI_Stock_Settings::all();
		$opt = SellAI_Stock_Settings::OPTION;
		// WordPress prints these by itself only on the Settings menu pages.
		settings_errors();
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'sellai_stock_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Shipping', 'sell-ai-stock' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[split_packages]" value="1" <?php checked( $s['split_packages'] ); ?>> <?php esc_html_e( 'Separate shipping package (and shipping method choice) per warehouse', 'sell-ai-stock' ); ?></label>
						<?php self::help( __( 'When a customer buys from two warehouses, the order is shipped in two parcels and the customer chooses (and pays for) shipping for each one. Turn it off if you always ship everything together.', 'sell-ai-stock' ) ); ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sellai-stock-fee"><?php esc_html_e( 'Fee per additional warehouse', 'sell-ai-stock' ); ?></label> <?php self::help( __( 'Extra amount added to the cart for every warehouse beyond the first, e.g. to cover packing a second parcel.', 'sell-ai-stock' ) ); ?></th>
					<td>
						<input type="number" id="sellai-stock-fee" name="<?php echo esc_attr( $opt ); ?>[extra_warehouse_fee]" value="<?php echo esc_attr( (string) $s['extra_warehouse_fee'] ); ?>" min="0" step="0.01" class="small-text"> <?php echo esc_html( get_woocommerce_currency_symbol() ); ?>
						<p class="description"><?php esc_html_e( 'Added as a cart fee for every warehouse beyond the first. 0 = off.', 'sell-ai-stock' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Stock', 'sell-ai-stock' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[reduce_stock_on_order]" value="1" <?php checked( $s['reduce_stock_on_order'] ); ?>> <?php esc_html_e( 'Reduce the stock of the chosen warehouse when an order reduces stock, and restore it on cancellation', 'sell-ai-stock' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[show_stock_qty]" value="1" <?php checked( $s['show_stock_qty'] ); ?>> <?php esc_html_e( 'Show exact stock quantities to customers (otherwise "In stock")', 'sell-ai-stock' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sellai-stock-assign"><?php esc_html_e( 'Automatic assignment', 'sell-ai-stock' ); ?></label> <?php self::help( __( 'Which warehouse the shop picks by itself when the customer did not choose one (e.g. "add to cart" on the shop page).', 'sell-ai-stock' ) ); ?></th>
					<td>
						<select id="sellai-stock-assign" name="<?php echo esc_attr( $opt ); ?>[auto_assign]">
							<option value="first_in_stock" <?php selected( $s['auto_assign'], 'first_in_stock' ); ?>><?php esc_html_e( 'First warehouse (registry order) with enough stock', 'sell-ai-stock' ); ?></option>
							<option value="cheapest_in_stock" <?php selected( $s['auto_assign'], 'cheapest_in_stock' ); ?>><?php esc_html_e( 'Cheapest warehouse with enough stock', 'sell-ai-stock' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Used when a product is added without a warehouse choice (product tiles, quick order forms, "order again"). The customer can change it in the cart.', 'sell-ai-stock' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Product tiles', 'sell-ai-stock' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[loop_picker]" value="1" <?php checked( $s['loop_picker'] ); ?>> <?php esc_html_e( 'Open a warehouse picker when a multi-warehouse product is added from a standard WooCommerce product tile', 'sell-ai-stock' ); ?></label>
						<details class="sellai-stock-advanced" <?php echo ( '' !== $s['picker_selectors'] || SellAI_Stock_Settings::defaults()['price_selector'] !== $s['price_selector'] ) ? 'open' : ''; ?>>
							<summary><?php esc_html_e( 'Theme fine-tuning (only if the picker or the price does not react in your theme)', 'sell-ai-stock' ); ?></summary>
							<p>
								<label for="sellai-stock-selectors"><?php esc_html_e( 'Additional add-to-cart button selectors (custom themes):', 'sell-ai-stock' ); ?></label><br>
								<input type="text" id="sellai-stock-selectors" name="<?php echo esc_attr( $opt ); ?>[picker_selectors]" value="<?php echo esc_attr( $s['picker_selectors'] ); ?>" class="large-text code" placeholder=".js-quick-add">
							</p>
							<p class="description"><?php esc_html_e( 'CSS selectors of theme buttons that should open the picker as well. The product ID is read from data-product_id, data-product-id or data-id on the button or its container. Leave empty to auto-assign a warehouse for such buttons.', 'sell-ai-stock' ); ?></p>
							<p>
								<label for="sellai-stock-price-sel"><?php esc_html_e( 'Product page price selector', 'sell-ai-stock' ); ?></label><br>
								<input type="text" id="sellai-stock-price-sel" name="<?php echo esc_attr( $opt ); ?>[price_selector]" value="<?php echo esc_attr( $s['price_selector'] ); ?>" class="large-text code">
							</p>
							<p class="description"><?php esc_html_e( 'Price element updated when the customer picks a warehouse.', 'sell-ai-stock' ); ?> <?php esc_html_e( 'Ask your web designer if you are not sure.', 'sell-ai-stock' ); ?></p>
						</details>
					</td>
				</tr>
				<tr id="sellai-stock-style">
					<th scope="row"><?php esc_html_e( 'Selector style', 'sell-ai-stock' ); ?></th>
					<td>
						<p class="description"><?php esc_html_e( 'How the warehouse choice looks on the product page (the tile picker follows it too). Pick the one closest to your theme, then fine-tune the accent colour and corners.', 'sell-ai-stock' ); ?></p>
						<div class="sellai-stock-style-picker">
							<?php foreach ( SellAI_Stock_Frontend::styles() as $style => $label ) : ?>
								<div class="sellai-stock-style-option<?php echo $style === $s['selector_style'] ? ' is-current' : ''; ?>">
									<label class="sellai-stock-style-option__title">
										<input type="radio" name="<?php echo esc_attr( $opt ); ?>[selector_style]" value="<?php echo esc_attr( $style ); ?>" <?php checked( $s['selector_style'], $style ); ?>>
										<?php echo esc_html( $label ); ?>
									</label>
									<div class="sellai-stock-style-option__preview" aria-hidden="true">
										<?php
										SellAI_Stock_Frontend::render_selector(
											self::preview_entries(),
											array(
												'style' => $style,
												'uid'   => 'preview-' . $style,
												'field' => 'sellai_stock_preview_' . $style,
											)
										);
										?>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sellai-stock-radius"><?php esc_html_e( 'Corners', 'sell-ai-stock' ); ?></label></th>
					<td>
						<select id="sellai-stock-radius" name="<?php echo esc_attr( $opt ); ?>[corner_radius]">
							<option value="square" <?php selected( $s['corner_radius'], 'square' ); ?>><?php esc_html_e( 'Square', 'sell-ai-stock' ); ?></option>
							<option value="rounded" <?php selected( $s['corner_radius'], 'rounded' ); ?>><?php esc_html_e( 'Rounded', 'sell-ai-stock' ); ?></option>
							<option value="round" <?php selected( $s['corner_radius'], 'round' ); ?>><?php esc_html_e( 'Extra round', 'sell-ai-stock' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sellai-stock-accent"><?php esc_html_e( 'Accent colour', 'sell-ai-stock' ); ?></label></th>
					<td>
						<input type="color" id="sellai-stock-accent" name="<?php echo esc_attr( $opt ); ?>[accent_color]" value="<?php echo esc_attr( $s['accent_color'] ); ?>">
						<p class="description"><?php esc_html_e( 'Tip: use your theme\'s button or link colour.', 'sell-ai-stock' ); ?></p>
					</td>
				</tr>
				<?php
				/**
				 * Adds rows to the settings table (add-ons).
				 *
				 * @param array  $s   Current settings.
				 * @param string $opt Option name for the field names.
				 */
				do_action( 'sellai_stock_settings_rows', $s, $opt );
				?>
				<tr>
					<th scope="row"><label for="sellai-stock-log-days"><?php esc_html_e( 'Data exchange log', 'sell-ai-stock' ); ?></label></th>
					<td>
						<?php
						printf(
							/* translators: %s: number input */
							esc_html__( 'Keep the log for %s days', 'sell-ai-stock' ),
							'<input type="number" min="1" max="365" class="small-text" id="sellai-stock-log-days" name="' . esc_attr( $opt ) . '[log_days]" value="' . esc_attr( (string) $s['log_days'] ) . '">'
						);
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'For developers', 'sell-ai-stock' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[dev_mode]" value="1" <?php checked( self::dev_mode() ); ?> <?php disabled( self::dev_mode() && ! $s['dev_mode'] ); ?>> <?php esc_html_e( 'Show the options for developers (API token, webhooks)', 'sell-ai-stock' ); ?></label>
						<p class="description">
							<?php
							echo self::dev_mode() && ! $s['dev_mode']
								? esc_html__( 'Always shown because an API token or a webhook is in use.', 'sell-ai-stock' )
								: esc_html__( 'Only needed when a programmer connects another system to your shop.', 'sell-ai-stock' );
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Uninstall', 'sell-ai-stock' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[delete_data_on_uninstall]" value="1" <?php checked( $s['delete_data_on_uninstall'] ); ?>> <?php esc_html_e( 'Delete all plugin data (warehouses, product stock, settings) when the plugin is deleted', 'sell-ai-stock' ); ?></label></td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Sample entries for the style previews.
	 *
	 * @return array[]
	 */
	private static function preview_entries() {
		$rows = array(
			array( 'A', __( 'Main warehouse', 'sell-ai-stock' ), 12, 49.99, __( 'Ships within 24 h', 'sell-ai-stock' ) ),
			array( 'B', __( 'Supplier', 'sell-ai-stock' ), 3, 47.5, __( 'Ships in 3–5 days', 'sell-ai-stock' ) ),
			array( 'C', __( 'Outlet', 'sell-ai-stock' ), 0, 39, '' ),
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'           => $row[0],
				'name'         => $row[1],
				'stock'        => $row[2],
				'inStock'      => $row[2] > 0,
				'backorders'   => false,
				'priceHtml'    => wc_price( $row[3] ),
				'shippingInfo' => $row[4],
				'stockLabel'   => SellAI_Stock_Frontend::stock_label( $row[2], false ),
			);
		}
		return $out;
	}

	/**
	 * API tab.
	 */
	private static function render_api() {
		$info      = SellAI_Stock_REST_API::token_info();
		$new_token = get_transient( 'sellai_stock_new_token_' . get_current_user_id() );
		if ( $new_token ) {
			delete_transient( 'sellai_stock_new_token_' . get_current_user_id() );
		}
		$base = rest_url( SellAI_Stock_REST_API::NAMESPACE_V1 );
		$last = get_option( SellAI_Stock_REST_API::LAST_SYNC );
		?>
		<h2><?php esc_html_e( 'API token', 'sell-ai-stock' ); ?></h2>
		<?php if ( $new_token ) : ?>
			<div class="notice notice-info inline sellai-stock-token-box">
				<p><strong><?php esc_html_e( 'Copy the token now — it is shown only once and is stored as a hash.', 'sell-ai-stock' ); ?></strong></p>
				<p><code class="sellai-stock-token" id="sellai-stock-token"><?php echo esc_html( $new_token ); ?></code>
				<button type="button" class="button sellai-stock-copy" data-copy-target="sellai-stock-token"><?php esc_html_e( 'Copy', 'sell-ai-stock' ); ?></button></p>
			</div>
		<?php endif; ?>
		<p>
			<?php
			if ( $info ) {
				printf(
					/* translators: 1: last 4 characters of the token, 2: date */
					esc_html__( 'Active token ending in …%1$s, created %2$s.', 'sell-ai-stock' ),
					'<code>' . esc_html( $info['hint'] ) . '</code>',
					esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $info['created'] ) )
				);
			} else {
				esc_html_e( 'No token. The API only accepts logged-in users / application passwords with the "manage_woocommerce" capability.', 'sell-ai-stock' );
			}
			?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sellai-stock-inline-form">
			<input type="hidden" name="action" value="sellai_stock_generate_token">
			<?php wp_nonce_field( 'sellai_stock_generate_token' ); ?>
			<button type="submit" class="button button-primary" <?php echo $info ? 'data-confirm="' . esc_attr__( 'Generate a new token? The current token stops working immediately.', 'sell-ai-stock' ) . '"' : ''; ?>><?php echo $info ? esc_html__( 'Regenerate token', 'sell-ai-stock' ) : esc_html__( 'Generate token', 'sell-ai-stock' ); ?></button>
		</form>
		<?php if ( $info ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sellai-stock-inline-form">
				<input type="hidden" name="action" value="sellai_stock_revoke_token">
				<?php wp_nonce_field( 'sellai_stock_revoke_token' ); ?>
				<button type="submit" class="button button-link-delete" data-confirm="<?php esc_attr_e( 'Revoke the token? Integrations using it will stop working.', 'sell-ai-stock' ); ?>"><?php esc_html_e( 'Revoke token', 'sell-ai-stock' ); ?></button>
			</form>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Endpoints', 'sell-ai-stock' ); ?></h2>
		<table class="widefat striped sellai-stock-endpoints">
			<tbody>
				<tr><td><code>GET</code></td><td><code><?php echo esc_html( $base . '/status' ); ?></code></td><td><?php esc_html_e( 'Connection and authentication test', 'sell-ai-stock' ); ?></td></tr>
				<tr><td><code>GET</code></td><td><code><?php echo esc_html( $base . '/warehouses' ); ?></code></td><td><?php esc_html_e( 'List warehouses', 'sell-ai-stock' ); ?></td></tr>
				<tr><td><code>POST</code></td><td><code><?php echo esc_html( $base . '/warehouses' ); ?></code></td><td><?php esc_html_e( 'Create or update warehouses', 'sell-ai-stock' ); ?></td></tr>
				<tr><td><code>GET</code></td><td><code><?php echo esc_html( $base . '/stock?sku=…' ); ?></code></td><td><?php esc_html_e( 'Read stock and prices of one product', 'sell-ai-stock' ); ?></td></tr>
				<tr><td><code>POST</code></td><td><code><?php echo esc_html( $base . '/stock' ); ?></code></td><td><?php esc_html_e( 'Bulk upsert of stock and prices by SKU or product ID (idempotent)', 'sell-ai-stock' ); ?></td></tr>
				<?php
				/**
				 * Adds rows to the endpoint list (add-ons).
				 *
				 * @param string $base REST base URL.
				 */
				do_action( 'sellai_stock_api_endpoint_rows', $base );
				?>
				<tr><td><code>PUT</code></td><td><code><?php echo esc_html( rest_url( 'wc/v3/products/{id}' ) ); ?></code></td><td><?php esc_html_e( 'WooCommerce REST API: field "sellai_stock" (WooCommerce API keys)', 'sell-ai-stock' ); ?></td></tr>
			</tbody>
		</table>
		<p class="description">
			<?php esc_html_e( 'Send the token in the "X-SellAI-Stock-Token" header (recommended: some hosts strip the Authorization header) or as "Authorization: Bearer <token>". The full payload schema and error codes are described in the plugin README.', 'sell-ai-stock' ); ?>
		</p>
		<h3><?php esc_html_e( 'Example', 'sell-ai-stock' ); ?></h3>
		<pre class="sellai-stock-code"><?php echo esc_html( "curl -X POST '" . $base . "/stock' \\\n  -H 'Content-Type: application/json' \\\n  -H 'X-SellAI-Stock-Token: YOUR_TOKEN' \\\n  -d '{\"items\":[{\"sku\":\"ABC-1\",\"warehouses\":[{\"warehouse_id\":\"WAW\",\"stock\":12,\"price\":49.99}]}]}'" ); ?></pre>

		<?php if ( is_array( $last ) && ! empty( $last['time'] ) ) : ?>
			<h2><?php esc_html_e( 'Last sync', 'sell-ai-stock' ); ?></h2>
			<p>
				<?php
				$sum = isset( $last['summary'] ) && is_array( $last['summary'] ) ? $last['summary'] : array();
				printf(
					/* translators: 1: date, 2: received, 3: updated, 4: unchanged, 5: skipped, 6: failed */
					esc_html__( '%1$s — received %2$d, updated %3$d, unchanged %4$d, skipped %5$d, failed %6$d.', 'sell-ai-stock' ),
					esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'] ) ),
					isset( $sum['received'] ) ? (int) $sum['received'] : 0,
					isset( $sum['updated'] ) ? (int) $sum['updated'] : 0,
					isset( $sum['unchanged'] ) ? (int) $sum['unchanged'] : 0,
					isset( $sum['skipped'] ) ? (int) $sum['skipped'] : 0,
					isset( $sum['failed'] ) ? (int) $sum['failed'] : 0
				);
				?>
			</p>
		<?php endif; ?>
		<?php
	}
}
