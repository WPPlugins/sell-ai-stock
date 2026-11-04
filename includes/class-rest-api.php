<?php
/**
 * REST API for integrations (ERP, Baselinker, PIM, custom scripts).
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Routes under /wp-json/sell-ai-stock/v1/.
 *
 * Authentication (deny by default):
 * - API token: "Authorization: Bearer <token>" or "X-SellAI-Stock-Token: <token>".
 * - Or a logged-in user / WordPress application password with the manage_woocommerce capability.
 */
final class SellAI_Stock_REST_API {

	const NAMESPACE_V1 = 'sell-ai-stock/v1';
	const TOKEN_OPTION = 'sellai_stock_api_token';
	const LAST_SYNC    = 'sellai_stock_last_sync';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register routes.
	 */
	public static function register_routes() {
		$auth = array( __CLASS__, 'authorize' );

		register_rest_route(
			self::NAMESPACE_V1,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_status' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/warehouses',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_warehouses' ),
					'permission_callback' => $auth,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'upsert_warehouses' ),
					'permission_callback' => $auth,
					'args'                => array(
						'warehouses' => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'object' ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/stock',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_stock' ),
					'permission_callback' => $auth,
					'args'                => array(
						'sku'        => array( 'type' => 'string' ),
						'product_id' => array( 'type' => 'integer' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'post_stock' ),
					'permission_callback' => $auth,
					'args'                => array(
						'items'                     => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'object' ),
						),
						'create_missing_warehouses' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'dry_run'                   => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		/**
		 * Register additional routes (e.g. an adapter endpoint that accepts an ERP's
		 * native webhook format and calls sellai_stock_sync()).
		 *
		 * Use SellAI_Stock_REST_API::authorize as permission_callback to reuse the token check.
		 *
		 * @param string $namespace REST namespace of the plugin.
		 */
		do_action( 'sellai_stock_rest_register_routes', self::NAMESPACE_V1 );
	}

	/*
	|--------------------------------------------------------------------------
	| Authentication
	|--------------------------------------------------------------------------
	*/

	/**
	 * Permission callback: valid API token or a user with manage_woocommerce.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function authorize( $request ) {
		$token = self::token_from_request( $request );
		$saved = get_option( self::TOKEN_OPTION, array() );

		if ( '' !== $token ) {
			if ( is_array( $saved ) && ! empty( $saved['hash'] ) && hash_equals( (string) $saved['hash'], hash( 'sha256', $token ) ) ) {
				return true;
			}
			return new WP_Error( 'sellai_stock_unauthorized', __( 'Invalid API token.', 'sell-ai-stock' ), array( 'status' => 401 ) );
		}

		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}

		return new WP_Error(
			'sellai_stock_unauthorized',
			__( 'Authentication required. Send the API token in the "Authorization: Bearer" or "X-SellAI-Stock-Token" header.', 'sell-ai-stock' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Read the token from the request headers (never from the URL or body).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return string
	 */
	private static function token_from_request( $request ) {
		$custom = (string) $request->get_header( 'x_sellai_stock_token' );
		if ( '' !== trim( $custom ) ) {
			return trim( $custom );
		}
		$auth = (string) $request->get_header( 'authorization' );
		if ( preg_match( '/^\s*Bearer\s+(\S+)\s*$/i', $auth, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Generate and store a new token. The plain token is returned once and never stored.
	 *
	 * @return string
	 */
	public static function generate_token() {
		$token = 'sais_' . bin2hex( random_bytes( 24 ) );
		update_option(
			self::TOKEN_OPTION,
			array(
				'hash'    => hash( 'sha256', $token ),
				'hint'    => substr( $token, -4 ),
				'created' => time(),
			),
			false
		);
		return $token;
	}

	/**
	 * Revoke the token.
	 */
	public static function revoke_token() {
		delete_option( self::TOKEN_OPTION );
	}

	/**
	 * Token metadata (without the secret).
	 *
	 * @return array{hint:string,created:int}|null
	 */
	public static function token_info() {
		$saved = get_option( self::TOKEN_OPTION, array() );
		if ( ! is_array( $saved ) || empty( $saved['hash'] ) ) {
			return null;
		}
		return array(
			'hint'    => isset( $saved['hint'] ) ? (string) $saved['hint'] : '',
			'created' => isset( $saved['created'] ) ? (int) $saved['created'] : 0,
		);
	}

	/*
	|--------------------------------------------------------------------------
	| Endpoints
	|--------------------------------------------------------------------------
	*/

	/**
	 * GET /status — connection test.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_status() {
		return rest_ensure_response(
			array(
				'ok'             => true,
				'plugin_version' => SELLAI_STOCK_VERSION,
				'api_version'    => 1,
				'warehouses'     => count( SellAI_Stock_Warehouses::all() ),
				'max_batch_size' => self::max_batch(),
			)
		);
	}

	/**
	 * GET /warehouses.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_warehouses() {
		return rest_ensure_response( array( 'warehouses' => array_values( array_map( array( __CLASS__, 'format_warehouse' ), SellAI_Stock_Warehouses::all() ) ) ) );
	}

	/**
	 * POST /warehouses — insert or update warehouses (partial update by ID).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function upsert_warehouses( $request ) {
		$rows = $request->get_param( 'warehouses' );
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return self::invalid( __( 'Field "warehouses" must be a non-empty array.', 'sell-ai-stock' ) );
		}
		$allowed = array( 'id', 'name', 'enabled', 'shipping_info', 'min_order', 'shipping_methods' );
		$clean   = array();
		foreach ( $rows as $i => $row ) {
			if ( ! is_array( $row ) || '' === SellAI_Stock_Warehouses::sanitize_id( isset( $row['id'] ) ? $row['id'] : '' ) ) {
				/* translators: %d: index in the array */
				return self::invalid( sprintf( __( 'Warehouse at index %d needs a valid "id" (letters, digits, "_", "-", ".").', 'sell-ai-stock' ), (int) $i ) );
			}
			$clean[] = array_intersect_key( $row, array_flip( $allowed ) );
		}
		$result = SellAI_Stock_Warehouses::upsert( $clean );
		return rest_ensure_response(
			array(
				'success'    => true,
				'created'    => $result['created'],
				'updated'    => $result['updated'],
				'warehouses' => array_values( array_map( array( __CLASS__, 'format_warehouse' ), SellAI_Stock_Warehouses::all() ) ),
			)
		);
	}

	/**
	 * GET /stock?sku=… or ?product_id=… — current state of one product.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_stock( $request ) {
		$product_id = absint( $request->get_param( 'product_id' ) );
		$sku        = wc_clean( (string) $request->get_param( 'sku' ) );
		if ( ! $product_id && '' !== $sku ) {
			$product_id = (int) wc_get_product_id_by_sku( $sku );
		}
		$product = $product_id ? wc_get_product( $product_id ) : null;
		if ( ! $product ) {
			return new WP_Error( 'sellai_stock_product_not_found', __( 'Product not found.', 'sell-ai-stock' ), array( 'status' => 404 ) );
		}
		$raw        = SellAI_Stock_Product_Stock::get_raw( $product_id );
		$warehouses = array();
		foreach ( $raw as $wh_id => $row ) {
			$warehouses[] = array(
				'warehouse_id' => (string) $wh_id,
				'name'         => SellAI_Stock_Warehouses::name( $wh_id ),
				'enabled'      => SellAI_Stock_Warehouses::is_enabled( $wh_id ),
				'stock'        => $row['stock'],
				'price'        => $row['price'],
			);
		}
		$synced = (float) get_post_meta( $product_id, SellAI_Stock_Product_Stock::META_SYNC_TS, true );
		return rest_ensure_response(
			array(
				'product_id'     => $product_id,
				'sku'            => (string) $product->get_sku(),
				'wc_stock'       => $product->get_manage_stock() ? $product->get_stock_quantity() : null,
				'total_stock'    => SellAI_Stock_Product_Stock::total( $raw ),
				'last_timestamp' => $synced ? gmdate( 'c', (int) $synced ) : null,
				'warehouses'     => $warehouses,
			)
		);
	}

	/**
	 * POST /stock — bulk upsert of stock and prices.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function post_stock( $request ) {
		$items = $request->get_param( 'items' );
		if ( ! is_array( $items ) || empty( $items ) ) {
			return self::invalid( __( 'Field "items" must be a non-empty array.', 'sell-ai-stock' ) );
		}
		if ( count( $items ) > self::max_batch() ) {
			return new WP_Error(
				'sellai_stock_batch_too_large',
				/* translators: %d: maximum number of items */
				sprintf( __( 'Too many items in one request. The maximum is %d.', 'sell-ai-stock' ), self::max_batch() ),
				array( 'status' => 413 )
			);
		}

		$result = SellAI_Stock_Sync_Service::process(
			$items,
			array(
				'create_missing_warehouses' => (bool) $request->get_param( 'create_missing_warehouses' ),
				'dry_run'                   => (bool) $request->get_param( 'dry_run' ),
				'source'                    => 'rest',
			)
		);

		if ( ! $result['dry_run'] ) {
			update_option(
				self::LAST_SYNC,
				array(
					'time'    => time(),
					'summary' => $result['summary'],
				),
				false
			);
		}

		return rest_ensure_response( $result );
	}

	/*
	|--------------------------------------------------------------------------
	| Helpers
	|--------------------------------------------------------------------------
	*/

	/**
	 * Maximum items per POST /stock.
	 *
	 * @return int
	 */
	public static function max_batch() {
		/**
		 * Maximum number of items accepted in one POST /stock request.
		 *
		 * @param int $max Default 500.
		 */
		return max( 1, (int) apply_filters( 'sellai_stock_sync_max_items', 500 ) );
	}

	/**
	 * Warehouse in API format.
	 *
	 * @param array $wh Warehouse.
	 * @return array
	 */
	public static function format_warehouse( $wh ) {
		return array(
			'id'               => $wh['id'],
			'name'             => $wh['name'],
			'enabled'          => (bool) $wh['enabled'],
			'shipping_info'    => $wh['shipping_info'],
			'min_order'        => (float) $wh['min_order'],
			'shipping_methods' => array_values( $wh['shipping_methods'] ),
		);
	}

	/**
	 * 400 error.
	 *
	 * @param string $message Message.
	 * @return WP_Error
	 */
	private static function invalid( $message ) {
		return new WP_Error( 'sellai_stock_invalid_payload', $message, array( 'status' => 400 ) );
	}
}
