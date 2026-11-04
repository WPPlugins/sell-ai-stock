<?php
/**
 * WP-CLI commands: `wp sellai-stock …`.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage Sell.AI Stock from the command line.
 */
final class SellAI_Stock_CLI {

	/**
	 * Apply a JSON file in the POST /stock format ({ "items": [...] } or a plain list).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the JSON file.
	 *
	 * [--dry-run]
	 * : Validate without saving.
	 *
	 * [--create-missing-warehouses]
	 * : Create unknown warehouse IDs.
	 *
	 * @param array $args       File.
	 * @param array $assoc_args Flags.
	 */
	public function sync( $args, $assoc_args ) {
		$file = isset( $args[0] ) ? $args[0] : '';
		if ( ! is_readable( $file ) ) {
			WP_CLI::error( 'File not readable: ' . $file );
		}
		$data  = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$items = isset( $data['items'] ) ? $data['items'] : $data;
		if ( ! is_array( $items ) ) {
			WP_CLI::error( 'Invalid JSON.' );
		}
		$result = SellAI_Stock_Sync_Service::process(
			$items,
			array(
				'dry_run'                   => ! empty( $assoc_args['dry-run'] ),
				'create_missing_warehouses' => ! empty( $assoc_args['create-missing-warehouses'] ),
				'source'                    => 'cli',
			)
		);
		foreach ( $result['results'] as $r ) {
			if ( 'error' === $r['status'] ) {
				WP_CLI::log( sprintf( '  ! #%d %s: %s', $r['index'], $r['code'], $r['message'] ) );
			}
		}
		WP_CLI::success( (string) wp_json_encode( $result['summary'] ) );
	}

	/**
	 * Export warehouse stock and prices to CSV (same format as the admin export).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Output file. Use "-" for standard output.
	 *
	 * [--delimiter=<delimiter>]
	 * : ";" (default, decimal comma) or "," (decimal dot).
	 *
	 * [--has=<has>]
	 * : Only products with ("yes") or without ("no") warehouse data.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sellai-stock export stock.csv
	 *     wp sellai-stock export - --delimiter=, --has=yes
	 *
	 * @param array $args       File.
	 * @param array $assoc_args Flags.
	 */
	public function export( $args, $assoc_args ) {
		require_once SELLAI_STOCK_DIR . 'includes/class-admin-grid.php';
		$file = isset( $args[0] ) ? $args[0] : '';
		$sep  = isset( $assoc_args['delimiter'] ) && ',' === $assoc_args['delimiter'] ? ',' : ';';
		$out  = '-' === $file ? fopen( 'php://stdout', 'w' ) : fopen( $file, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $out ) {
			WP_CLI::error( 'File not writable: ' . $file );
		}
		$f = array(
			's'        => '',
			'cat'      => '',
			'has'      => isset( $assoc_args['has'] ) ? sanitize_key( $assoc_args['has'] ) : '',
			'paged'    => 1,
			'per_page' => 200,
		);
		$count = 0;
		do {
			$page = SellAI_Stock_Admin_Grid::query( $f );
			SellAI_Stock_CSV::export( $out, $page['ids'], $sep, 1 === $f['paged'] );
			$count += count( $page['ids'] );
			++$f['paged'];
		} while ( $f['paged'] <= $page['pages'] );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( '-' !== $file ) {
			WP_CLI::success( sprintf( 'Exported %d products to %s.', $count, $file ) );
		}
	}

	/**
	 * Import warehouse stock and prices from CSV (export format).
	 *
	 * Products are matched by product_id, or sku when product_id is empty. Only the
	 * warehouse columns present in the file are changed.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : CSV file.
	 *
	 * [--dry-run]
	 * : Show what would change without saving.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sellai-stock import stock.csv --dry-run
	 *     wp sellai-stock import stock.csv
	 *
	 * @param array $args       File.
	 * @param array $assoc_args Flags.
	 */
	public function import( $args, $assoc_args ) {
		$file = isset( $args[0] ) ? $args[0] : '';
		if ( ! is_readable( $file ) ) {
			WP_CLI::error( 'File not readable: ' . $file );
		}
		$parsed = SellAI_Stock_CSV::parse( $file );
		if ( is_wp_error( $parsed ) ) {
			WP_CLI::error( $parsed->get_error_message() );
		}
		if ( $parsed['unknown'] ) {
			WP_CLI::warning( 'Ignored columns: ' . implode( ', ', $parsed['unknown'] ) );
		}
		if ( $parsed['truncated'] ) {
			WP_CLI::warning( sprintf( 'Only the first %d rows were read.', SellAI_Stock_CSV::MAX_ROWS ) );
		}
		$dry    = ! empty( $assoc_args['dry-run'] );
		$result = $dry ? SellAI_Stock_CSV::run( $parsed, false ) : SellAI_Stock_CSV::import( $parsed, basename( $file ), 'cli' );
		foreach ( $result['changes'] as $c ) {
			WP_CLI::log( sprintf( '  line %d #%d %s: %s -> %s', $c['line'], $c['id'], $c['sku'], $c['before'], $c['after'] ) );
		}
		foreach ( $result['errors'] as $e ) {
			WP_CLI::log( sprintf( '  ! line %d (%s): %s', $e['line'], $e['ref'], $e['message'] ) );
		}
		$summary = sprintf( '%d rows: %d changed, %d unchanged, %d errors%s.', $result['rows'], $result['changed'], $result['unchanged'], $result['failed'], $dry ? ' [dry run]' : '' );
		if ( $result['failed'] ) {
			WP_CLI::warning( $summary );
			WP_CLI::halt( 1 );
		}
		WP_CLI::success( $summary );
	}
}
