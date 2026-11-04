<?php
/**
 * "Log" tab: the data exchange log in plain language, a run's details product by
 * product, the history of a product, and a box with the latest changes in the
 * product editor.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Log screens.
 */
final class SellAI_Stock_Admin_Log {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'add_meta_boxes_product', array( __CLASS__, 'meta_box' ) );
	}

	/*
	|--------------------------------------------------------------------------
	| Helpers
	|--------------------------------------------------------------------------
	*/

	/**
	 * "5 minutes ago" for today, a date otherwise.
	 *
	 * @param string $gmt MySQL GMT date.
	 * @return string
	 */
	private static function when( $gmt ) {
		$ts = strtotime( $gmt . ' UTC' );
		if ( time() - $ts < DAY_IN_SECONDS ) {
			/* translators: %s: time difference, e.g. "5 mins" */
			return sprintf( __( '%s ago', 'sell-ai-stock' ), human_time_diff( $ts, time() ) );
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}

	/**
	 * Exact date for a title attribute.
	 *
	 * @param string $gmt MySQL GMT date.
	 * @return string
	 */
	private static function exact( $gmt ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) . ':s', strtotime( $gmt . ' UTC' ) );
	}

	/**
	 * One sentence about a run.
	 *
	 * @param array $run Run row.
	 * @return string
	 */
	public static function summary( array $run ) {
		if ( 'running' === $run['status'] ) {
			return __( 'In progress…', 'sell-ai-stock' );
		}
		if ( 'error' === $run['status'] && (int) $run['received'] === 0 ) {
			return __( 'The data could not be fetched, nothing was changed.', 'sell-ai-stock' );
		}
		if ( 0 === (int) $run['received'] ) {
			return __( 'The source sent no products.', 'sell-ai-stock' );
		}
		$parts = array(
			(int) $run['changed']
				/* translators: %s: number of products */
				? sprintf( _n( '%s product changed', '%s products changed', (int) $run['changed'], 'sell-ai-stock' ), number_format_i18n( (int) $run['changed'] ) )
				: __( 'nothing had to change', 'sell-ai-stock' ),
		);
		if ( (int) $run['failed'] ) {
			/* translators: %s: number of products */
			$parts[] = sprintf( _n( '%s with a problem', '%s with a problem', (int) $run['failed'], 'sell-ai-stock' ), number_format_i18n( (int) $run['failed'] ) );
		}
		if ( (int) $run['not_found'] ) {
			/* translators: %s: number of codes */
			$parts[] = sprintf( _n( '%s code not found in the shop', '%s codes not found in the shop', (int) $run['not_found'], 'sell-ai-stock' ), number_format_i18n( (int) $run['not_found'] ) );
		}
		return sprintf(
			/* translators: 1: number of products checked, 2: list like "3 products changed, 1 with a problem" */
			_n( 'Checked %1$s product: %2$s.', 'Checked %1$s products: %2$s.', (int) $run['received'], 'sell-ai-stock' ),
			number_format_i18n( (int) $run['received'] ),
			implode( ', ', $parts )
		);
	}

	/**
	 * Status label.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private static function status_label( $status ) {
		$labels = array(
			'ok'      => __( 'All good', 'sell-ai-stock' ),
			'warning' => __( 'Done, needs a look', 'sell-ai-stock' ),
			'error'   => __( 'Failed', 'sell-ai-stock' ),
			'running' => __( 'In progress', 'sell-ai-stock' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	/**
	 * Product names and edit links for entries.
	 *
	 * @param array $rows Entry rows.
	 * @return array<int,array{name:string,url:string}>
	 */
	private static function products( array $rows ) {
		$out = array();
		foreach ( array_unique( array_map( 'intval', wp_list_pluck( $rows, 'product_id' ) ) ) as $id ) {
			if ( ! $id ) {
				continue;
			}
			$product   = wc_get_product( $id );
			$out[ $id ] = array(
				'name' => $product ? wp_strip_all_tags( $product->get_name() ) : '#' . $id,
				'url'  => $product ? (string) get_edit_post_link( $product->get_parent_id() ? $product->get_parent_id() : $id, 'raw' ) : '',
			);
		}
		return $out;
	}

	/**
	 * "Stock in Warsaw: 5 pcs → 3 pcs".
	 *
	 * @param array $e Entry.
	 */
	private static function change_line( array $e ) {
		?>
		<span class="sellai-log-field"><?php echo esc_html( SellAI_Stock_Fields::label( $e['field'] ) ); ?>:</span>
		<span class="sellai-log-old"><?php echo esc_html( SellAI_Stock_Log::value( $e['field'], $e['old_value'] ) ); ?></span>
		<span aria-hidden="true">&rarr;</span>
		<strong class="sellai-log-new"><?php echo esc_html( SellAI_Stock_Log::value( $e['field'], $e['new_value'] ) ); ?></strong>
		<?php
	}

	/**
	 * Pagination links.
	 *
	 * @param int   $total Total rows.
	 * @param int   $per   Per page.
	 * @param int   $page  Current page.
	 * @param array $args  Query args.
	 */
	private static function pages( $total, $per, $page, array $args ) {
		$pages = (int) ceil( $total / $per );
		if ( $pages < 2 ) {
			return;
		}
		echo '<p class="sellai-log-pages">';
		for ( $i = 1; $i <= $pages && $i <= 50; $i++ ) {
			if ( $i === $page ) {
				echo '<span class="button disabled">' . esc_html( (string) $i ) . '</span> ';
			} else {
				echo '<a class="button" href="' . esc_url( SellAI_Stock_Admin::url( 'log', array_merge( $args, array( 'lp' => $i ) ) ) ) . '">' . esc_html( (string) $i ) . '</a> ';
			}
		}
		echo '</p>';
	}

	/*
	|--------------------------------------------------------------------------
	| Screens
	|--------------------------------------------------------------------------
	*/

	/**
	 * Log tab.
	 */
	public static function render() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$run_id   = isset( $_GET['run'] ) ? absint( $_GET['run'] ) : 0;
		$source   = isset( $_GET['source'] ) ? sanitize_text_field( wp_unslash( $_GET['source'] ) ) : '';
		$problems = ! empty( $_GET['problems'] );
		$search   = isset( $_GET['product'] ) ? sanitize_text_field( wp_unslash( $_GET['product'] ) ) : '';
		$page     = isset( $_GET['lp'] ) ? max( 1, absint( $_GET['lp'] ) ) : 1;
		// phpcs:enable

		if ( $run_id ) {
			self::render_run( $run_id, $page );
			return;
		}
		/**
		 * Filters the sources in the log filter (add-ons add their data sources).
		 *
		 * @param array<string,string> $sources Names keyed by source ID.
		 */
		$sources = apply_filters(
			'sellai_stock_log_sources',
			array(
				'csv'  => __( 'CSV import', 'sell-ai-stock' ),
				'rest' => __( 'API (your system sent the data)', 'sell-ai-stock' ),
			)
		);
		?>
		<p class="description sellai-stock-intro"><?php esc_html_e( 'Every exchange of stock and prices with your other systems: data sources, data sent to the API and CSV imports. Click a run to see exactly what changed, product by product.', 'sell-ai-stock' ); ?></p>
		<form method="get" class="sellai-log-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( SellAI_Stock_Admin::PAGE ); ?>">
			<input type="hidden" name="tab" value="log">
			<select name="source" aria-label="<?php esc_attr_e( 'Source', 'sell-ai-stock' ); ?>">
				<option value=""><?php esc_html_e( 'All sources', 'sell-ai-stock' ); ?></option>
				<?php foreach ( $sources as $id => $name ) : ?>
					<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $source, (string) $id ); ?>><?php echo esc_html( $name ); ?></option>
				<?php endforeach; ?>
			</select>
			<label><input type="checkbox" name="problems" value="1" <?php checked( $problems ); ?>> <?php esc_html_e( 'Only runs that need a look', 'sell-ai-stock' ); ?></label>
			<label class="screen-reader-text" for="sellai-log-product"><?php esc_html_e( 'Product history', 'sell-ai-stock' ); ?></label>
			<input type="search" id="sellai-log-product" name="product" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Product history: name or SKU', 'sell-ai-stock' ); ?>">
			<button type="submit" class="button"><?php esc_html_e( 'Show', 'sell-ai-stock' ); ?></button>
		</form>
		<?php
		if ( '' !== $search ) {
			self::render_product_history( $search, $page );
			return;
		}
		$per  = 20;
		$runs = SellAI_Stock_Log::runs(
			array(
				'source'   => $source,
				'problems' => $problems,
				'page'     => $page,
				'per_page' => $per,
			)
		);
		if ( ! $runs['rows'] ) {
			echo '<p class="sellai-log-empty">' . esc_html__( 'Nothing here yet. Runs of data sources, API syncs and CSV imports will appear here.', 'sell-ai-stock' ) . '</p>';
			return;
		}
		echo '<div class="sellai-log-runs">';
		foreach ( $runs['rows'] as $run ) {
			self::render_run_card( $run, true );
		}
		echo '</div>';
		self::pages( $runs['total'], $per, $page, array_filter( array( 'source' => $source, 'problems' => $problems ? 1 : '' ) ) );
	}

	/**
	 * One run as a card.
	 *
	 * @param array $run  Run row.
	 * @param bool  $link Link to the details.
	 */
	private static function render_run_card( array $run, $link ) {
		$error = (string) $run['message'];
		$hint  = '' !== $error ? SellAI_Stock_Log::hint( $error ) : '';
		?>
		<div class="sellai-run sellai-run--<?php echo esc_attr( $run['status'] ); ?>">
			<span class="sellai-run__status"><?php echo esc_html( self::status_label( $run['status'] ) ); ?></span>
			<div class="sellai-run__body">
				<p class="sellai-run__title">
					<strong><?php echo esc_html( SellAI_Stock_Log::source_label( $run ) ); ?></strong>
					<?php $trigger = SellAI_Stock_Log::trigger_label( $run['trigger_type'] ); ?>
					<?php if ( '' !== $trigger ) : ?>
						<span class="sellai-stock-muted">· <?php echo esc_html( $trigger ); ?></span>
					<?php endif; ?>
					<span class="sellai-stock-muted">· <time datetime="<?php echo esc_attr( $run['started'] ); ?>Z" title="<?php echo esc_attr( self::exact( $run['started'] ) ); ?>"><?php echo esc_html( self::when( $run['started'] ) ); ?></time></span>
				</p>
				<p class="sellai-run__summary"><?php echo esc_html( self::summary( $run ) ); ?></p>
				<?php if ( '' !== $error ) : ?>
					<p class="sellai-run__error"><?php echo esc_html( $error ); ?><?php echo '' !== $hint ? ' <span class="sellai-run__hint">' . esc_html( $hint ) . '</span>' : ''; ?></p>
				<?php endif; ?>
				<?php if ( $link && ( (int) $run['changed'] || (int) $run['failed'] || (int) $run['not_found'] ) ) : ?>
					<p><a href="<?php echo esc_url( SellAI_Stock_Admin::url( 'log', array( 'run' => $run['id'] ) ) ); ?>"><?php esc_html_e( 'Show details', 'sell-ai-stock' ); ?> &rarr;</a></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Details of one run.
	 *
	 * @param int $id   Run ID.
	 * @param int $page Page of entries.
	 */
	private static function render_run( $id, $page ) {
		$run = SellAI_Stock_Log::run( $id );
		echo '<p><a href="' . esc_url( SellAI_Stock_Admin::url( 'log' ) ) . '">&larr; ' . esc_html__( 'Whole log', 'sell-ai-stock' ) . '</a></p>';
		if ( ! $run ) {
			echo '<p>' . esc_html__( 'This run is no longer in the log.', 'sell-ai-stock' ) . '</p>';
			return;
		}
		self::render_run_card( $run, false );

		$per     = 200;
		$entries = SellAI_Stock_Log::entries(
			array(
				'run'      => $id,
				'page'     => $page,
				'per_page' => $per,
			)
		);
		$names   = self::products( $entries['rows'] );
		$errors  = array();
		$changes = array();
		foreach ( $entries['rows'] as $e ) {
			if ( null !== $e['message'] ) {
				$errors[] = $e;
			} else {
				$changes[ $e['product_id'] . '|' . $e['ref'] ][] = $e;
			}
		}
		?>
		<?php if ( $errors ) : ?>
			<h3><?php esc_html_e( 'Problems', 'sell-ai-stock' ); ?></h3>
			<ul class="sellai-log-problems">
				<?php foreach ( $errors as $e ) : ?>
					<li>
						<?php if ( isset( $names[ (int) $e['product_id'] ] ) ) : ?>
							<a href="<?php echo esc_url( $names[ (int) $e['product_id'] ]['url'] ); ?>"><?php echo esc_html( $names[ (int) $e['product_id'] ]['name'] ); ?></a>
						<?php endif; ?>
						<?php if ( '' !== $e['ref'] ) : ?>
							<code><?php echo esc_html( $e['ref'] ); ?></code>
						<?php endif; ?>
						<?php echo esc_html( $e['message'] ); ?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<?php if ( $changes ) : ?>
			<h3><?php esc_html_e( 'What changed', 'sell-ai-stock' ); ?></h3>
			<table class="widefat striped sellai-log-changes">
				<thead><tr><th><?php esc_html_e( 'Product', 'sell-ai-stock' ); ?></th><th><?php esc_html_e( 'Change', 'sell-ai-stock' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $changes as $group ) : ?>
						<?php $first = $group[0]; ?>
						<tr>
							<td>
								<?php if ( isset( $names[ (int) $first['product_id'] ] ) ) : ?>
									<a href="<?php echo esc_url( $names[ (int) $first['product_id'] ]['url'] ); ?>"><?php echo esc_html( $names[ (int) $first['product_id'] ]['name'] ); ?></a>
								<?php endif; ?>
								<?php if ( '' !== $first['ref'] ) : ?>
									<br><code><?php echo esc_html( $first['ref'] ); ?></code>
								<?php endif; ?>
							</td>
							<td>
								<ul class="sellai-log-lines">
									<?php foreach ( $group as $e ) : ?>
										<li><?php self::change_line( $e ); ?></li>
									<?php endforeach; ?>
								</ul>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php self::pages( $entries['total'], $per, $page, array( 'run' => $id ) ); ?>
		<?php endif; ?>

		<?php $unmatched = $run['unmatched'] ? json_decode( $run['unmatched'], true ) : array(); ?>
		<?php if ( $unmatched ) : ?>
			<h3>
				<?php
				/* translators: %d: number of codes */
				echo esc_html( sprintf( __( 'Codes not found in the shop (%d)', 'sell-ai-stock' ), (int) $run['not_found'] ) );
				?>
			</h3>
			<p class="description"><?php esc_html_e( 'The other system has these products, but no product or variation in the shop has this code. If you sell them, add the code (SKU or GTIN) to the product; otherwise you can ignore them.', 'sell-ai-stock' ); ?></p>
			<p class="sellai-stock-unmatched">
				<?php foreach ( (array) $unmatched as $ref ) : ?>
					<code><?php echo esc_html( (string) $ref ); ?></code>
				<?php endforeach; ?>
			</p>
		<?php endif; ?>

		<?php if ( ! $errors && ! $changes && ! $unmatched && 'error' !== $run['status'] ) : ?>
			<p><?php esc_html_e( 'Nothing had to be changed.', 'sell-ai-stock' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * History of products matching a search.
	 *
	 * @param string $search Name or SKU.
	 * @param int    $page   Page.
	 */
	private static function render_product_history( $search, $page ) {
		$ids = WC_Data_Store::load( 'product' )->search_products( $search, '', true, true );
		$ids = array_slice( array_filter( array_map( 'intval', (array) $ids ) ), 0, 200 );
		if ( ! $ids ) {
			echo '<p>' . esc_html__( 'No product matches this search.', 'sell-ai-stock' ) . '</p>';
			return;
		}
		$per     = 100;
		$entries = SellAI_Stock_Log::entries(
			array(
				'product_ids' => $ids,
				'page'        => $page,
				'per_page'    => $per,
			)
		);
		if ( ! $entries['rows'] ) {
			echo '<p>' . esc_html__( 'No changes from your other systems are logged for this product.', 'sell-ai-stock' ) . '</p>';
			return;
		}
		$names = self::products( $entries['rows'] );
		self::render_history_table( $entries['rows'], $names, true );
		self::pages( $entries['total'], $per, $page, array( 'product' => $search ) );
	}

	/**
	 * Table of history entries.
	 *
	 * @param array $rows         Entries.
	 * @param array $names        Product names.
	 * @param bool  $with_product Show the product column.
	 */
	private static function render_history_table( array $rows, array $names, $with_product ) {
		?>
		<table class="widefat striped sellai-log-history">
			<thead>
				<tr>
					<th><?php esc_html_e( 'When', 'sell-ai-stock' ); ?></th>
					<th><?php esc_html_e( 'From', 'sell-ai-stock' ); ?></th>
					<?php if ( $with_product ) : ?>
						<th><?php esc_html_e( 'Product', 'sell-ai-stock' ); ?></th>
					<?php endif; ?>
					<th><?php esc_html_e( 'Change', 'sell-ai-stock' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $e ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( SellAI_Stock_Admin::url( 'log', array( 'run' => $e['run_id'] ) ) ); ?>" title="<?php echo esc_attr( self::exact( $e['started'] ) ); ?>"><?php echo esc_html( self::when( $e['started'] ) ); ?></a></td>
						<td><?php echo esc_html( SellAI_Stock_Log::source_label( $e ) ); ?></td>
						<?php if ( $with_product ) : ?>
							<td><?php echo isset( $names[ (int) $e['product_id'] ] ) ? esc_html( $names[ (int) $e['product_id'] ]['name'] ) : ''; ?></td>
						<?php endif; ?>
						<td>
							<?php if ( null !== $e['message'] ) : ?>
								<span class="sellai-stock-err"><?php echo esc_html( $e['message'] ); ?></span>
							<?php else : ?>
								<?php self::change_line( $e ); ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/*
	|--------------------------------------------------------------------------
	| Product editor
	|--------------------------------------------------------------------------
	*/

	/**
	 * "Latest changes from your systems" box.
	 */
	public static function meta_box() {
		add_meta_box( 'sellai-stock-history', __( 'Stock & prices from your systems', 'sell-ai-stock' ), array( __CLASS__, 'render_meta_box' ), 'product', 'side', 'low' );
	}

	/**
	 * Render the box.
	 *
	 * @param WP_Post $post Product post.
	 */
	public static function render_meta_box( $post ) {
		$rows = SellAI_Stock_Log::product_history( (int) $post->ID, 8 );
		if ( ! $rows ) {
			echo '<p class="description">' . esc_html__( 'No changes from data sources, the API or CSV imports yet.', 'sell-ai-stock' ) . '</p>';
			return;
		}
		$names = self::products( $rows );
		echo '<ul class="sellai-log-box">';
		foreach ( $rows as $e ) {
			echo '<li><span class="sellai-stock-muted">' . esc_html( self::when( $e['started'] ) ) . ' · ' . esc_html( SellAI_Stock_Log::source_label( $e ) ) . '</span><br>';
			if ( (int) $e['product_id'] !== (int) $post->ID && isset( $names[ (int) $e['product_id'] ] ) ) {
				echo esc_html( $names[ (int) $e['product_id'] ]['name'] ) . ': ';
			}
			if ( null !== $e['message'] ) {
				echo '<span class="sellai-stock-err">' . esc_html( $e['message'] ) . '</span>';
			} else {
				self::change_line( $e );
			}
			echo '</li>';
		}
		echo '</ul>';
		$sku = (string) get_post_meta( $post->ID, '_sku', true );
		echo '<p><a href="' . esc_url( SellAI_Stock_Admin::url( 'log', array( 'product' => '' !== $sku ? $sku : get_the_title( $post ) ) ) ) . '">' . esc_html__( 'Full history', 'sell-ai-stock' ) . ' &rarr;</a></p>';
	}
}
