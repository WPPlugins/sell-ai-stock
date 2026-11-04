<?php
/**
 * CSV export / import screens on the "Stock & prices" tab.
 *
 * Import is two-step: upload → preview (nothing saved) → apply. Between the steps the
 * file is kept in a non-public folder of wp-content/uploads and removed afterwards.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * CSV admin handlers.
 */
final class SellAI_Stock_Admin_CSV {

	const MAX_BYTES = 10485760; // 10 MB.

	/**
	 * Register handlers.
	 */
	public static function init() {
		add_action( 'admin_post_sellai_stock_csv_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_sellai_stock_csv_upload', array( __CLASS__, 'handle_upload' ) );
		add_action( 'admin_post_sellai_stock_csv_apply', array( __CLASS__, 'handle_apply' ) );
		add_action( 'admin_post_sellai_stock_csv_cancel', array( __CLASS__, 'handle_cancel' ) );
	}

	/**
	 * Capability + nonce.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( SellAI_Stock_Admin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'sell-ai-stock' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Transient key of the pending import of the current user.
	 *
	 * @return string
	 */
	private static function key() {
		return 'sellai_stock_csv_' . get_current_user_id();
	}

	/**
	 * Private folder for uploaded files.
	 *
	 * @return string|WP_Error
	 */
	private static function dir() {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return new WP_Error( 'sellai_stock_csv_dir', $uploads['error'] );
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'sellai-stock-import';
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'sellai_stock_csv_dir', __( 'The upload folder is not writable.', 'sell-ai-stock' ) );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		// Remove leftovers older than a day.
		foreach ( (array) glob( $dir . '/*.csv' ) as $old ) {
			if ( is_string( $old ) && filemtime( $old ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $old );
			}
		}
		return $dir;
	}

	/**
	 * One-time notice for the next page load.
	 *
	 * @param string $type error|warning|success.
	 * @param string $text Text.
	 * @param array  $args Extra query args.
	 */
	private static function back( $type, $text, array $args = array() ) {
		set_transient(
			'sellai_stock_notice_' . get_current_user_id(),
			array(
				'type' => $type,
				'text' => $text,
			),
			5 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( SellAI_Stock_Admin::url( 'stock', $args ) );
		exit;
	}

	/**
	 * Forget the pending import and delete its file.
	 */
	private static function discard() {
		$pending = get_transient( self::key() );
		if ( is_array( $pending ) && ! empty( $pending['file'] ) && file_exists( $pending['file'] ) ) {
			wp_delete_file( $pending['file'] );
		}
		delete_transient( self::key() );
	}

	/*
	|--------------------------------------------------------------------------
	| Handlers
	|--------------------------------------------------------------------------
	*/

	/**
	 * Stream the CSV of the products matching the current filters.
	 */
	public static function handle_export() {
		self::guard( 'sellai_stock_csv_export' );
		$f        = SellAI_Stock_Admin_Grid::filters();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified in guard().
		$sep      = isset( $_GET['sep'] ) && ',' === sanitize_text_field( wp_unslash( $_GET['sep'] ) ) ? ',' : ';';
		$filename = 'stock-prices-' . gmdate( 'Y-m-d-His' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$f['per_page'] = 200;
		$f['paged']    = 1;
		$first         = true;
		do {
			$page = SellAI_Stock_Admin_Grid::query( $f );
			SellAI_Stock_CSV::export( $out, $page['ids'], $sep, $first );
			$first = false;
			++$f['paged'];
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( $f['paged'] <= $page['pages'] );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Upload → parse → preview.
	 */
	public static function handle_upload() {
		self::guard( 'sellai_stock_csv_upload' );
		self::discard();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- checked field by field and by wp_handle_upload(); nonce verified in guard().
		$file = isset( $_FILES['csv'] ) && is_array( $_FILES['csv'] ) ? $_FILES['csv'] : null;
		if ( ! $file || UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::back( 'error', __( 'Choose a CSV file to upload.', 'sell-ai-stock' ) );
		}
		$name = sanitize_file_name( wp_unslash( (string) $file['name'] ) );
		if ( ! preg_match( '/\.(csv|txt)$/i', $name ) ) {
			self::back( 'error', __( 'Only .csv files can be imported.', 'sell-ai-stock' ) );
		}
		if ( (int) $file['size'] > self::MAX_BYTES ) {
			self::back( 'error', __( 'The file is larger than 10 MB. Split it into smaller files.', 'sell-ai-stock' ) );
		}

		$dir = self::dir();
		if ( is_wp_error( $dir ) ) {
			self::back( 'error', $dir->get_error_message() );
		}
		// Standard upload handling, but into the private folder under a random name.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$private = static function ( $uploads ) use ( $dir ) {
			$uploads['path']   = $dir;
			$uploads['url']    = '';
			$uploads['subdir'] = '';
			return $uploads;
		};
		add_filter( 'upload_dir', $private );
		$moved = wp_handle_upload(
			$file,
			array(
				'test_form'                => false,
				'mimes'                    => array(
					'csv' => 'text/csv',
					'txt' => 'text/plain',
				),
				'unique_filename_callback' => static function () {
					return wp_generate_password( 32, false ) . '.csv';
				},
			)
		);
		remove_filter( 'upload_dir', $private );
		if ( ! is_array( $moved ) || isset( $moved['error'] ) || empty( $moved['file'] ) ) {
			self::back( 'error', isset( $moved['error'] ) ? (string) $moved['error'] : __( 'The file could not be saved.', 'sell-ai-stock' ) );
		}
		$path = $moved['file'];

		$parsed = SellAI_Stock_CSV::parse( $path );
		if ( is_wp_error( $parsed ) ) {
			wp_delete_file( $path );
			self::back( 'error', $parsed->get_error_message() );
		}
		set_transient(
			self::key(),
			array(
				'file'    => $path,
				'name'    => $name,
				'preview' => SellAI_Stock_CSV::run( $parsed, false ),
				'unknown' => $parsed['unknown'],
				'whs'     => $parsed['warehouses'],
				'cut'     => $parsed['truncated'],
			),
			HOUR_IN_SECONDS
		);
		wp_safe_redirect( SellAI_Stock_Admin::url( 'stock' ) );
		exit;
	}

	/**
	 * Apply the pending import (compared again with the current data).
	 */
	public static function handle_apply() {
		self::guard( 'sellai_stock_csv_apply' );
		$pending = get_transient( self::key() );
		if ( ! is_array( $pending ) || empty( $pending['file'] ) || ! file_exists( $pending['file'] ) ) {
			self::back( 'error', __( 'The import has expired. Upload the file again.', 'sell-ai-stock' ) );
		}
		$parsed = SellAI_Stock_CSV::parse( $pending['file'] );
		$name   = $pending['name'];
		self::discard();
		if ( is_wp_error( $parsed ) ) {
			self::back( 'error', $parsed->get_error_message() );
		}
		$result = SellAI_Stock_CSV::import( $parsed, $name, 'manual' );
		self::back(
			$result['failed'] ? 'warning' : 'success',
			sprintf(
				/* translators: 1: changed products, 2: unchanged, 3: rows with errors */
				__( 'Import finished: %1$d products changed, %2$d unchanged, %3$d rows skipped because of errors.', 'sell-ai-stock' ),
				$result['changed'],
				$result['unchanged'],
				$result['failed']
			)
		);
	}

	/**
	 * Cancel the pending import.
	 */
	public static function handle_cancel() {
		self::guard( 'sellai_stock_csv_cancel' );
		self::discard();
		self::back( 'success', __( 'Import cancelled. Nothing was changed.', 'sell-ai-stock' ) );
	}

	/*
	|--------------------------------------------------------------------------
	| Rendering
	|--------------------------------------------------------------------------
	*/

	/**
	 * Notice, pending import preview and the export / import toolbar.
	 *
	 * @param array $f Current table filters.
	 */
	public static function render( array $f ) {
		$notice = get_transient( 'sellai_stock_notice_' . get_current_user_id() );
		if ( is_array( $notice ) ) {
			delete_transient( 'sellai_stock_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice['type'] ), esc_html( $notice['text'] ) );
		}

		$pending = get_transient( self::key() );
		if ( is_array( $pending ) && ! empty( $pending['preview'] ) ) {
			self::render_preview( $pending );
		}

		$export_args = array_filter(
			array(
				'action'      => 'sellai_stock_csv_export',
				's'           => $f['s'],
				'product_cat' => $f['cat'],
				'has'         => $f['has'],
			)
		);
		?>
		<div class="sellai-stock-csv">
			<form method="get" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sellai-stock-inline-form">
				<?php foreach ( $export_args as $key => $value ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>">
				<?php endforeach; ?>
				<?php wp_nonce_field( 'sellai_stock_csv_export', '_wpnonce', false ); ?>
				<select name="sep" aria-label="<?php esc_attr_e( 'Separator', 'sell-ai-stock' ); ?>">
					<option value=";"><?php esc_html_e( 'Semicolon ; (Excel in Polish and most of Europe)', 'sell-ai-stock' ); ?></option>
					<option value=","><?php esc_html_e( 'Comma , (Excel in English, Google Sheets)', 'sell-ai-stock' ); ?></option>
				</select>
				<button type="submit" class="button">
					<?php echo ( '' !== $f['s'] || '' !== $f['cat'] || '' !== $f['has'] ) ? esc_html__( 'Export CSV (filtered products)', 'sell-ai-stock' ) : esc_html__( 'Export CSV (all products)', 'sell-ai-stock' ); ?>
				</button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="sellai-stock-inline-form">
				<input type="hidden" name="action" value="sellai_stock_csv_upload">
				<?php wp_nonce_field( 'sellai_stock_csv_upload' ); ?>
				<label class="screen-reader-text" for="sellai-stock-csv-file"><?php esc_html_e( 'CSV file', 'sell-ai-stock' ); ?></label>
				<input type="file" id="sellai-stock-csv-file" name="csv" accept=".csv,text/csv" required>
				<button type="submit" class="button"><?php esc_html_e( 'Import CSV (preview first)', 'sell-ai-stock' ); ?></button>
			</form>
			<p class="description"><?php esc_html_e( 'Export, edit in a spreadsheet, import. Products are matched by product_id (or sku). Only warehouse columns present in the file are changed; an empty stock removes the product from that warehouse, an empty price means the regular product price.', 'sell-ai-stock' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Preview of a pending import.
	 *
	 * @param array $pending Pending import.
	 */
	private static function render_preview( array $pending ) {
		$p = $pending['preview'];
		?>
		<div class="notice notice-info sellai-stock-csv-preview">
			<h2>
				<?php
				/* translators: %s: file name */
				echo esc_html( sprintf( __( 'Import preview: %s', 'sell-ai-stock' ), $pending['name'] ) );
				?>
			</h2>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: rows, 2: products to change, 3: unchanged, 4: errors, 5: warehouses */
						__( '%1$d rows: %2$d products will change, %3$d unchanged, %4$d rows with errors (skipped). Warehouses in the file: %5$s.', 'sell-ai-stock' ),
						$p['rows'],
						$p['changed'],
						$p['unchanged'],
						$p['failed'],
						implode( ', ', $pending['whs'] )
					)
				);
				?>
			</p>
			<?php if ( ! empty( $pending['unknown'] ) ) : ?>
				<p class="sellai-stock-err">
					<?php
					/* translators: %s: column names */
					echo esc_html( sprintf( __( 'Ignored columns (warehouse not in the registry): %s', 'sell-ai-stock' ), implode( ', ', $pending['unknown'] ) ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $pending['cut'] ) ) : ?>
				<p class="sellai-stock-err">
					<?php
					/* translators: %d: maximum rows */
					echo esc_html( sprintf( __( 'Only the first %d rows are read. Split the file to import the rest.', 'sell-ai-stock' ), SellAI_Stock_CSV::MAX_ROWS ) );
					?>
				</p>
			<?php endif; ?>

			<?php if ( $p['changes'] ) : ?>
				<details open>
					<summary>
						<?php
						/* translators: %d: number of shown changes */
						echo esc_html( sprintf( __( 'Changes (first %d)', 'sell-ai-stock' ), count( $p['changes'] ) ) );
						?>
					</summary>
					<table class="widefat striped sellai-stock-csv-table">
						<thead><tr><th><?php esc_html_e( 'Line', 'sell-ai-stock' ); ?></th><th><?php esc_html_e( 'Product', 'sell-ai-stock' ); ?></th><th><?php esc_html_e( 'Now', 'sell-ai-stock' ); ?></th><th><?php esc_html_e( 'After import', 'sell-ai-stock' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( $p['changes'] as $c ) : ?>
								<tr>
									<td><?php echo esc_html( (string) $c['line'] ); ?></td>
									<td><?php echo esc_html( '' !== $c['sku'] ? $c['sku'] : '#' . $c['id'] ); ?></td>
									<td><code><?php echo esc_html( $c['before'] ); ?></code></td>
									<td><code><?php echo esc_html( $c['after'] ); ?></code></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</details>
			<?php endif; ?>

			<?php if ( $p['errors'] ) : ?>
				<details <?php echo $p['changed'] ? '' : 'open'; ?>>
					<summary>
						<?php
						/* translators: %d: number of errors */
						echo esc_html( sprintf( __( 'Errors (%d)', 'sell-ai-stock' ), $p['failed'] ) );
						?>
					</summary>
					<ul class="sellai-stock-csv-errors">
						<?php foreach ( $p['errors'] as $e ) : ?>
							<li>
								<?php
								/* translators: 1: line, 2: product reference, 3: message */
								echo esc_html( sprintf( __( 'Line %1$d (%2$s): %3$s', 'sell-ai-stock' ), $e['line'], $e['ref'], $e['message'] ) );
								?>
							</li>
						<?php endforeach; ?>
					</ul>
				</details>
			<?php endif; ?>

			<div class="sellai-stock-csv-actions">
				<?php if ( $p['changed'] ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sellai-stock-inline-form">
						<input type="hidden" name="action" value="sellai_stock_csv_apply">
						<?php wp_nonce_field( 'sellai_stock_csv_apply' ); ?>
						<button type="submit" class="button button-primary">
							<?php
							/* translators: %d: number of products */
							echo esc_html( sprintf( _n( 'Apply import (%d product)', 'Apply import (%d products)', $p['changed'], 'sell-ai-stock' ), $p['changed'] ) );
							?>
						</button>
					</form>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sellai-stock-inline-form">
					<input type="hidden" name="action" value="sellai_stock_csv_cancel">
					<?php wp_nonce_field( 'sellai_stock_csv_cancel' ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Cancel', 'sell-ai-stock' ); ?></button>
				</form>
			</div>
		</div>
		<?php
	}
}
