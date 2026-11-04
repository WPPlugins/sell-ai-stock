<?php
/**
 * "Start" tab: a short checklist that walks a shop owner through the setup, a reminder
 * until it is done.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Setup guide and health checks.
 */
final class SellAI_Stock_Admin_Start {

	const DISMISS = 'sellai_stock_start_dismissed';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_sellai_stock_start_dismiss', array( __CLASS__, 'handle_dismiss' ) );
		add_action( 'admin_post_sellai_stock_look_done', array( __CLASS__, 'handle_look_done' ) );
	}

	/*
	|--------------------------------------------------------------------------
	| Steps
	|--------------------------------------------------------------------------
	*/

	/**
	 * Whether any product has warehouse stock.
	 *
	 * @return bool
	 */
	private static function has_stock() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' LIMIT 1", SellAI_Stock_Product_Stock::META ) );
	}

	/**
	 * Setup steps with their state.
	 *
	 * @return array<string,array{title:string,text:string,done:bool,optional:bool,actions:array}>
	 */
	public static function steps() {
		$warehouses = count( SellAI_Stock_Warehouses::all() );
		$steps      = array(
			'warehouses' => array(
				'title'    => __( 'Add your warehouses or suppliers', 'sell-ai-stock' ),
				'text'     => $warehouses
					/* translators: %d: number of warehouses */
					? sprintf( _n( 'You have %d warehouse.', 'You have %d warehouses.', $warehouses, 'sell-ai-stock' ), $warehouses )
					: __( 'For example "Main warehouse" and "Supplier X". Just type a name – customers see it on the product page.', 'sell-ai-stock' ),
				'done'     => $warehouses > 0,
				'optional' => false,
				'actions'  => array(
					array( __( 'Add warehouses', 'sell-ai-stock' ), SellAI_Stock_Admin::url( 'warehouses' ) ),
				),
			),
			'stock'      => array(
				'title'    => __( 'Enter stock and prices', 'sell-ai-stock' ),
				'text'     => __( 'Type them into one table for all products, or export a CSV file, fill it in Excel and import it back.', 'sell-ai-stock' ),
				'done'     => self::has_stock(),
				'optional' => false,
				'actions'  => array(
					array( __( 'Open the stock table', 'sell-ai-stock' ), SellAI_Stock_Admin::url( 'stock' ) ),
				),
			),
			'look'       => array(
				'title'    => __( 'Choose how the warehouse choice looks in your shop', 'sell-ai-stock' ),
				'text'     => __( 'Five styles with a live preview. Pick the one closest to your theme.', 'sell-ai-stock' ),
				'done'     => (bool) get_option( 'sellai_stock_look_done' ),
				'optional' => false,
				'actions'  => array(
					array( __( 'Choose a style', 'sell-ai-stock' ), SellAI_Stock_Admin::url( 'settings' ) . '#sellai-stock-style' ),
				),
			),
		);
		/**
		 * Filters the steps of the Start checklist (add-ons add optional steps).
		 *
		 * @param array $steps Steps keyed by slug.
		 */
		return (array) apply_filters( 'sellai_stock_start_steps', $steps );
	}

	/**
	 * Required steps done / total.
	 *
	 * @return array{done:int,total:int}
	 */
	public static function progress() {
		$done  = 0;
		$total = 0;
		foreach ( self::steps() as $step ) {
			if ( ! $step['optional'] ) {
				++$total;
				$done += $step['done'] ? 1 : 0;
			}
		}
		return array(
			'done'  => $done,
			'total' => $total,
		);
	}

	/**
	 * Whether the required steps are done.
	 *
	 * @return bool
	 */
	public static function complete() {
		$p = self::progress();
		return $p['done'] >= $p['total'];
	}

	/*
	|--------------------------------------------------------------------------
	| Reminder
	|--------------------------------------------------------------------------
	*/

	/**
	 * Reminder on the Plugins screen (where the plugin was just activated) until the setup
	 * is done or the user hides it. Nowhere else: the Start tab has the checklist.
	 */
	public static function notice() {
		if ( ! current_user_can( SellAI_Stock_Admin::CAP ) || get_user_meta( get_current_user_id(), self::DISMISS, true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->id || self::complete() ) {
			return;
		}
		$p = self::progress();
		printf(
			'<div class="notice notice-info sellai-stock-start-notice"><p><strong>%1$s</strong> %2$s <a class="button button-primary" href="%3$s">%4$s</a> <a href="%5$s">%6$s</a></p></div>',
			esc_html__( 'Sell.AI Stock:', 'sell-ai-stock' ),
			/* translators: 1: steps done, 2: all steps */
			esc_html( sprintf( __( 'finish the setup – %1$d of %2$d steps done.', 'sell-ai-stock' ), $p['done'], $p['total'] ) ),
			esc_url( SellAI_Stock_Admin::url( 'start' ) ),
			esc_html__( 'Continue', 'sell-ai-stock' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sellai_stock_start_dismiss' ), 'sellai_stock_start_dismiss' ) ),
			esc_html__( 'Hide', 'sell-ai-stock' )
		);
	}

	/**
	 * Hide the reminder for the current user.
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( SellAI_Stock_Admin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'sell-ai-stock' ), 403 );
		}
		check_admin_referer( 'sellai_stock_start_dismiss' );
		update_user_meta( get_current_user_id(), self::DISMISS, 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * "The default look is fine" on the Start tab.
	 */
	public static function handle_look_done() {
		if ( ! current_user_can( SellAI_Stock_Admin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'sell-ai-stock' ), 403 );
		}
		check_admin_referer( 'sellai_stock_look_done' );
		update_option( 'sellai_stock_look_done', 1, false );
		wp_safe_redirect( SellAI_Stock_Admin::url( 'start' ) );
		exit;
	}

	/*
	|--------------------------------------------------------------------------
	| Screen
	|--------------------------------------------------------------------------
	*/

	/**
	 * Start tab.
	 */
	public static function render() {
		$steps = self::steps();
		$p     = self::progress();
		$pct   = $p['total'] ? (int) round( 100 * $p['done'] / $p['total'] ) : 100;
		?>
		<div class="sellai-start">
			<?php if ( $p['done'] >= $p['total'] ) : ?>
				<h2><?php esc_html_e( 'All set – your shop sells from several warehouses.', 'sell-ai-stock' ); ?></h2>
				<p><?php esc_html_e( 'Everything below can be changed at any time.', 'sell-ai-stock' ); ?></p>
			<?php else : ?>
				<h2><?php esc_html_e( 'Set up in a few minutes', 'sell-ai-stock' ); ?></h2>
				<p><?php esc_html_e( 'Follow the steps in order. Nothing here can break your shop: products without warehouses keep working as before.', 'sell-ai-stock' ); ?></p>
			<?php endif; ?>
			<div class="sellai-start__progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) $pct ); ?>">
				<span style="width:<?php echo esc_attr( (string) $pct ); ?>%"></span>
			</div>
			<p class="sellai-stock-muted">
				<?php
				/* translators: 1: steps done, 2: all steps */
				echo esc_html( sprintf( __( '%1$d of %2$d steps done', 'sell-ai-stock' ), $p['done'], $p['total'] ) );
				?>
			</p>
			<?php
			/**
			 * Notices at the top of the Start tab (e.g. scheduled runs not working).
			 */
			do_action( 'sellai_stock_start_notices' );
			?>
			<ol class="sellai-start__steps">
				<?php
				$next = null;
				foreach ( $steps as $key => $step ) {
					if ( null === $next && ! $step['done'] ) {
						$next = $key;
					}
				}
				?>
				<?php foreach ( $steps as $key => $step ) : ?>
					<li class="sellai-start__step<?php echo $step['done'] ? ' is-done' : ''; ?><?php echo $key === $next ? ' is-next' : ''; ?>">
						<span class="sellai-start__check" aria-hidden="true"><?php echo $step['done'] ? '&#10003;' : ''; ?></span>
						<div class="sellai-start__body">
							<h3>
								<?php echo esc_html( $step['title'] ); ?>
								<?php if ( $step['done'] ) : ?>
									<span class="screen-reader-text"><?php esc_html_e( '(done)', 'sell-ai-stock' ); ?></span>
								<?php endif; ?>
							</h3>
							<p><?php echo esc_html( $step['text'] ); ?></p>
							<p>
								<?php foreach ( $step['actions'] as $action ) : ?>
									<a class="button<?php echo $key === $next ? ' button-primary' : ''; ?>" href="<?php echo esc_url( $action[1] ); ?>"><?php echo esc_html( $action[0] ); ?></a>
								<?php endforeach; ?>
								<?php if ( 'look' === $key && ! $step['done'] ) : ?>
									<a class="button-link" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sellai_stock_look_done' ), 'sellai_stock_look_done' ) ); ?>"><?php esc_html_e( 'The default look is fine', 'sell-ai-stock' ); ?></a>
								<?php endif; ?>
							</p>
						</div>
					</li>
				<?php endforeach; ?>
			</ol>
			<h3><?php esc_html_e( 'Good to know', 'sell-ai-stock' ); ?></h3>
			<ul class="sellai-start__tips">
				<li><?php esc_html_e( 'When a customer orders, the stock of the warehouse they chose goes down automatically; a cancelled order puts it back.', 'sell-ai-stock' ); ?></li>
				<li><?php esc_html_e( 'The WooCommerce stock of a product is always the sum of its warehouses.', 'sell-ai-stock' ); ?></li>
				<li><?php esc_html_e( 'Everything your other systems change is listed in the Log tab, in plain words.', 'sell-ai-stock' ); ?></li>
			</ul>
		</div>
		<?php
	}
}
