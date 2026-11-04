<?php
/**
 * Uninstall: removes plugin data only when the admin opted in.
 *
 * @package SellAI_Stock
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$sellai_stock_settings = get_option( 'sellai_stock_settings', array() );

if ( is_array( $sellai_stock_settings ) && ! empty( $sellai_stock_settings['delete_data_on_uninstall'] ) ) {
	// The Pro add-on removes its own data (data sources, webhooks) when it is deleted.
	delete_option( 'sellai_stock_settings' );
	delete_option( 'sellai_stock_warehouses' );
	delete_option( 'sellai_stock_api_token' );
	delete_option( 'sellai_stock_last_sync' );
	delete_option( 'sellai_stock_db_version' );
	delete_option( 'sellai_stock_look_done' );
	delete_metadata( 'user', 0, 'sellai_stock_start_dismissed', '', true );
	global $wpdb;
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sellai_stock_log, {$wpdb->prefix}sellai_stock_runs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	delete_option( 'sellai_stock_log_db' );
	wp_clear_scheduled_hook( 'sellai_stock_log_cleanup' );

	delete_post_meta_by_key( '_sellai_stock' );
	delete_post_meta_by_key( '_sellai_stock_synced_at' );
	// Order item meta is kept on purpose: past orders must still show their warehouse.
}

// Pending CSV imports are temporary files, never kept.
$sellai_stock_uploads = wp_upload_dir( null, false );
$sellai_stock_tmp     = trailingslashit( $sellai_stock_uploads['basedir'] ) . 'sellai-stock-import';
if ( is_dir( $sellai_stock_tmp ) ) {
	foreach ( (array) scandir( $sellai_stock_tmp ) as $sellai_stock_file ) {
		if ( is_string( $sellai_stock_file ) && is_file( $sellai_stock_tmp . '/' . $sellai_stock_file ) ) {
			wp_delete_file( $sellai_stock_tmp . '/' . $sellai_stock_file );
		}
	}
	rmdir( $sellai_stock_tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}
