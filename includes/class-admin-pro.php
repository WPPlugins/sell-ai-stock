<?php
/**
 * Sell.AI Stock Pro: what the add-on adds and how to get it. Shown in the "Data sources"
 * tab and the settings when the add-on is not installed, not active or not licensed.
 * The add-on itself replaces these screens with its own.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Information about the Pro add-on.
 */
final class SellAI_Stock_Admin_Pro {

	const PLUGIN  = 'sell-ai-stock-pro/sell-ai-stock-pro.php';
	const BUY_URL = 'https://trysellai.com/magazyny-woocommerce';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'sellai_stock_settings_rows', array( __CLASS__, 'settings_row' ), 100 );
	}

	/**
	 * State of the add-on: missing, inactive, locked (no valid licence) or active.
	 *
	 * @return string
	 */
	public static function state() {
		/**
		 * State of Sell.AI Stock Pro, reported by the add-on: "active" or "locked".
		 *
		 * @param string $state Default "".
		 */
		$state = (string) apply_filters( 'sellai_stock_pro_state', '' );
		if ( '' !== $state ) {
			return $state;
		}
		return file_exists( WP_PLUGIN_DIR . '/' . self::PLUGIN ) ? 'inactive' : 'missing';
	}

	/**
	 * What to do next: [ label, url, opens in a new tab ].
	 *
	 * @return array{0:string,1:string,2:bool}
	 */
	private static function action() {
		switch ( self::state() ) {
			case 'inactive':
				return array( __( 'Activate Sell.AI Stock Pro', 'sell-ai-stock' ), admin_url( 'plugins.php?plugin_status=inactive' ), false );
			case 'locked':
				/**
				 * Address of the licence screen of the add-on.
				 *
				 * @param string $url URL.
				 */
				return array( __( 'Enter your licence key', 'sell-ai-stock' ), (string) apply_filters( 'sellai_stock_pro_license_url', SellAI_Stock_Admin::url( 'settings' ) ), false );
			default:
				return array( __( 'Get Sell.AI Stock Pro', 'sell-ai-stock' ), self::BUY_URL, true );
		}
	}

	/**
	 * Button leading to the add-on.
	 *
	 * @param string $class Extra CSS class.
	 */
	private static function button( $class = 'button button-primary' ) {
		$action = self::action();
		printf(
			'<a class="%1$s" href="%2$s"%3$s>%4$s</a>',
			esc_attr( $class ),
			esc_url( $action[1] ),
			$action[2] ? ' target="_blank" rel="noopener noreferrer"' : '',
			esc_html( $action[0] )
		);
	}

	/**
	 * "Data sources" tab without the add-on.
	 */
	public static function render_data_sources() {
		$features = array(
			array(
				__( 'Base (Baselinker)', 'sell-ai-stock' ),
				__( 'Paste the API token, choose the catalog, and next to every Base warehouse and price group pick where it goes in the shop. Stock and prices update by themselves.', 'sell-ai-stock' ),
			),
			array(
				__( 'A file link from a wholesaler', 'sell-ai-stock' ),
				__( 'XML, CSV or JSON from your supplier: paste the link, say which field is what on one example product, and the shop checks the file every hour.', 'sell-ai-stock' ),
			),
			array(
				__( 'Keep the official Base integration', 'sell-ai-stock' ),
				__( 'Already sending stock to WooCommerce with another integration? Its stock becomes one warehouse and your other warehouses are added on top.', 'sell-ai-stock' ),
			),
			array(
				__( 'Delivery date at every warehouse', 'sell-ai-stock' ),
				__( '"Ships today – order within 2 h" or "Ships tomorrow, delivery Thursday", counted from your cut-off hour, working days and public holidays. Shown on the product page, in the cart and in the order e-mail.', 'sell-ai-stock' ),
			),
			array(
				__( 'Webhooks', 'sell-ai-stock' ),
				__( 'Stock changes and orders with their warehouse sent to your other systems as they happen.', 'sell-ai-stock' ),
			),
		);
		?>
		<div class="sellai-pro">
			<h2><?php esc_html_e( 'Let stock and prices update by themselves', 'sell-ai-stock' ); ?></h2>
			<p class="sellai-pro__lead"><?php esc_html_e( 'Sell.AI Stock Pro connects your shop to Base and to your wholesalers, so you do not type stock by hand. Everything you set up here keeps working with all free features.', 'sell-ai-stock' ); ?></p>
			<?php if ( 'locked' === self::state() ) : ?>
				<p class="sellai-pro__state"><?php esc_html_e( 'Sell.AI Stock Pro is installed, but its licence is not active (or the trial has ended).', 'sell-ai-stock' ); ?></p>
			<?php elseif ( 'inactive' === self::state() ) : ?>
				<p class="sellai-pro__state"><?php esc_html_e( 'Sell.AI Stock Pro is installed but not activated.', 'sell-ai-stock' ); ?></p>
			<?php endif; ?>
			<div class="sellai-pro__grid">
				<?php foreach ( $features as $feature ) : ?>
					<div class="sellai-pro__card">
						<strong><?php echo esc_html( $feature[0] ); ?></strong>
						<span><?php echo esc_html( $feature[1] ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>
			<p class="sellai-pro__price">
				<?php esc_html_e( '299 PLN once, licence for 1 shop. 14-day free trial. Lifetime updates, priority e-mail support.', 'sell-ai-stock' ); ?>
			</p>
			<p><?php self::button(); ?></p>
			<p class="description"><?php esc_html_e( 'Without Pro you can still enter stock in the "Stock & prices" table, import a CSV file or send it through the REST API.', 'sell-ai-stock' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Settings row about keeping another integration, when the add-on does not show its own.
	 */
	public static function settings_row() {
		if ( 'active' === self::state() ) {
			return;
		}
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Another integration updates the WooCommerce stock', 'sell-ai-stock' ); ?> <span class="sellai-pro__badge">Pro</span></th>
			<td>
				<p class="description"><?php esc_html_e( 'With Sell.AI Stock Pro you can keep the official Base integration (or another plugin that writes the WooCommerce stock): its stock becomes one warehouse and your other warehouses are added on top.', 'sell-ai-stock' ); ?></p>
				<p><?php self::button( 'button' ); ?></p>
			</td>
		</tr>
		<?php
	}
}
