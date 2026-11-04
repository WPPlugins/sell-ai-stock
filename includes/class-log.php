<?php
/**
 * Data exchange log: every run of a data source, every API sync and every CSV import,
 * with the changes product by product, written for shop owners (not developers).
 *
 * Two tables:
 * - {prefix}sellai_stock_runs: one row per run (source, trigger, counts, error, unmatched codes).
 * - {prefix}sellai_stock_log:  one row per changed field or error of a product.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Log.
 */
final class SellAI_Stock_Log {

	const DB_VERSION  = '1';
	const CLEANUP     = 'sellai_stock_log_cleanup';
	const MAX_ENTRIES = 5000;

	/**
	 * Entries written per run in this request.
	 *
	 * @var array<int,int>
	 */
	private static $written = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( self::CLEANUP, array( __CLASS__, 'cleanup' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Daily cleanup event.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CLEANUP ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP );
		}
	}

	/**
	 * Table names.
	 *
	 * @return array{runs:string,log:string}
	 */
	public static function tables() {
		global $wpdb;
		return array(
			'runs' => $wpdb->prefix . 'sellai_stock_runs',
			'log'  => $wpdb->prefix . 'sellai_stock_log',
		);
	}

	/**
	 * Create or update the tables.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t       = self::tables();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$t['runs']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				started datetime NOT NULL,
				channel varchar(20) NOT NULL DEFAULT '',
				source_id varchar(64) NOT NULL DEFAULT '',
				source_name varchar(191) NOT NULL DEFAULT '',
				trigger_type varchar(20) NOT NULL DEFAULT '',
				status varchar(10) NOT NULL DEFAULT 'running',
				received int(10) unsigned NOT NULL DEFAULT 0,
				changed int(10) unsigned NOT NULL DEFAULT 0,
				unchanged int(10) unsigned NOT NULL DEFAULT 0,
				failed int(10) unsigned NOT NULL DEFAULT 0,
				not_found int(10) unsigned NOT NULL DEFAULT 0,
				seconds float NOT NULL DEFAULT 0,
				message text NULL,
				unmatched longtext NULL,
				PRIMARY KEY  (id),
				KEY started (started),
				KEY source_id (source_id)
			) $charset;
			CREATE TABLE {$t['log']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				run_id bigint(20) unsigned NOT NULL,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				ref varchar(191) NOT NULL DEFAULT '',
				field varchar(191) NOT NULL DEFAULT '',
				old_value varchar(191) NOT NULL DEFAULT '',
				new_value varchar(191) NOT NULL DEFAULT '',
				message text NULL,
				PRIMARY KEY  (id),
				KEY run_id (run_id),
				KEY product_id (product_id)
			) $charset;"
		);
		update_option( 'sellai_stock_log_db', self::DB_VERSION, false );
	}

	/**
	 * Make sure the tables exist (runs can start from cron or REST before any admin visit).
	 *
	 * @return bool
	 */
	private static function ready() {
		if ( self::DB_VERSION !== get_option( 'sellai_stock_log_db' ) ) {
			self::install();
		}
		return true;
	}

	/*
	|--------------------------------------------------------------------------
	| Writing
	|--------------------------------------------------------------------------
	*/

	/**
	 * Start a run.
	 *
	 * @param string $channel     source|api|csv.
	 * @param string $source_id   Data source ID or API channel (rest, cli, php…).
	 * @param string $source_name Human name.
	 * @param string $trigger     manual|schedule|api|cli.
	 * @return int Run ID (0 when logging is off).
	 */
	public static function start( $channel, $source_id, $source_name, $trigger ) {
		/**
		 * Whether to log a run.
		 *
		 * @param bool   $log       Default true.
		 * @param string $channel   source|api|csv.
		 * @param string $source_id Source.
		 */
		if ( ! apply_filters( 'sellai_stock_log_enabled', true, $channel, $source_id ) || ! self::ready() ) {
			return 0;
		}
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::tables()['runs'],
			array(
				'started'      => current_time( 'mysql', true ),
				'channel'      => substr( (string) $channel, 0, 20 ),
				'source_id'    => substr( (string) $source_id, 0, 64 ),
				'source_name'  => substr( (string) $source_name, 0, 191 ),
				'trigger_type' => substr( (string) $trigger, 0, 20 ),
				'status'       => 'running',
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Changed fields of one product.
	 *
	 * @param int    $run        Run ID.
	 * @param int    $product_id Product or variation ID.
	 * @param string $ref        Code from the source (SKU…).
	 * @param array  $changes    [ [ field key, before, after ], … ].
	 */
	public static function changes( $run, $product_id, $ref, array $changes ) {
		foreach ( $changes as $c ) {
			self::write( $run, $product_id, $ref, (string) $c[0], (string) $c[1], (string) $c[2], null );
		}
	}

	/**
	 * Error of one product.
	 *
	 * @param int    $run        Run ID.
	 * @param int    $product_id Product ID (0 when unknown).
	 * @param string $ref        Code from the source.
	 * @param string $message    Message.
	 */
	public static function error( $run, $product_id, $ref, $message ) {
		self::write( $run, $product_id, $ref, '', '', '', (string) $message );
	}

	/**
	 * Field-level changes between two warehouse entry sets.
	 *
	 * @param int    $run        Run ID.
	 * @param int    $product_id Product ID.
	 * @param string $ref        Code.
	 * @param array  $old        Old entries.
	 * @param array  $new        New entries.
	 */
	public static function entries_diff( $run, $product_id, $ref, array $old, array $new ) {
		self::changes( $run, $product_id, $ref, self::diff( $old, $new ) );
	}

	/**
	 * [ field, before, after ] rows between two warehouse entry sets.
	 *
	 * @param array $old Old entries.
	 * @param array $new New entries.
	 * @return array
	 */
	public static function diff( array $old, array $new ) {
		$out = array();
		foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) ) as $wh_id ) {
			$b = isset( $old[ $wh_id ] ) ? $old[ $wh_id ] : null;
			$a = isset( $new[ $wh_id ] ) ? $new[ $wh_id ] : null;
			if ( ( $b ? $b['stock'] : null ) !== ( $a ? $a['stock'] : null ) ) {
				$out[] = array( 'wh_stock:' . $wh_id, $b ? $b['stock'] : '—', $a ? $a['stock'] : '—' );
			}
			$bp = $b ? $b['price'] : null;
			$ap = $a ? $a['price'] : null;
			if ( $a && $bp !== $ap ) {
				$out[] = array( 'wh_price:' . $wh_id, null === $bp ? '—' : $bp, null === $ap ? '—' : $ap );
			}
		}
		return $out;
	}

	/**
	 * Insert one entry.
	 *
	 * @param int         $run        Run ID.
	 * @param int         $product_id Product ID.
	 * @param string      $ref        Code.
	 * @param string      $field      Field key.
	 * @param string      $old        Before.
	 * @param string      $new        After.
	 * @param string|null $message    Error message.
	 */
	private static function write( $run, $product_id, $ref, $field, $old, $new, $message ) {
		$run = (int) $run;
		if ( ! $run ) {
			return;
		}
		self::$written[ $run ] = isset( self::$written[ $run ] ) ? self::$written[ $run ] + 1 : 1;
		if ( self::$written[ $run ] > self::MAX_ENTRIES ) {
			return;
		}
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::tables()['log'],
			array(
				'run_id'     => $run,
				'product_id' => (int) $product_id,
				'ref'        => substr( (string) $ref, 0, 191 ),
				'field'      => substr( $field, 0, 191 ),
				'old_value'  => substr( $old, 0, 191 ),
				'new_value'  => substr( $new, 0, 191 ),
				'message'    => $message,
			)
		);
	}

	/**
	 * Finish a run.
	 *
	 * @param int    $run       Run ID.
	 * @param array  $summary   received, updated, unchanged, failed, not_found.
	 * @param float  $seconds   Duration.
	 * @param string $error     Error that stopped the run ('' = none).
	 * @param array  $unmatched Codes not found in the shop.
	 */
	public static function finish( $run, array $summary, $seconds, $error = '', array $unmatched = array() ) {
		if ( ! $run ) {
			return;
		}
		$num    = static function ( $key ) use ( $summary ) {
			return isset( $summary[ $key ] ) ? (int) $summary[ $key ] : 0;
		};
		$status = '' !== $error ? 'error' : ( $num( 'failed' ) || $num( 'not_found' ) ? 'warning' : 'ok' );
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::tables()['runs'],
			array(
				'status'    => $status,
				'received'  => $num( 'received' ),
				'changed'   => $num( 'updated' ),
				'unchanged' => $num( 'unchanged' ),
				'failed'    => $num( 'failed' ),
				'not_found' => $num( 'not_found' ),
				'seconds'   => (float) $seconds,
				'message'   => '' !== $error ? $error : null,
				'unmatched' => $unmatched ? wp_json_encode( array_slice( array_values( $unmatched ), 0, 500 ) ) : null,
			),
			array( 'id' => (int) $run )
		);
	}

	/**
	 * Delete runs older than the retention setting.
	 */
	public static function cleanup() {
		global $wpdb;
		self::ready();
		$t    = self::tables();
		$days = max( 1, (int) SellAI_Stock_Settings::get( 'log_days' ) );
		$date = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE run_id IN ( SELECT id FROM %i WHERE started < %s )', $t['log'], $t['runs'], $date ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE started < %s', $t['runs'], $date ) );
		// Runs that never finished (e.g. PHP stopped) are closed after a day.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'error', message = %s WHERE status = 'running' AND started < %s", $t['runs'], __( 'The run did not finish (the server stopped it).', 'sell-ai-stock' ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		// phpcs:enable
	}

	/*
	|--------------------------------------------------------------------------
	| Reading
	|--------------------------------------------------------------------------
	*/

	/**
	 * Runs, newest first.
	 *
	 * @param array $args source, status (problems), page, per_page.
	 * @return array{rows:array,total:int}
	 */
	public static function runs( array $args ) {
		global $wpdb;
		self::ready();
		$t        = self::tables();
		$source   = empty( $args['source'] ) ? '' : (string) $args['source'];
		$problems = empty( $args['problems'] ) ? 0 : 1;
		$per      = max( 1, (int) $args['per_page'] );
		$off      = max( 0, ( (int) $args['page'] - 1 ) * $per );
		// Empty source = all sources; problems = 1 keeps only runs that need a look.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE ( %s = '' OR source_id = %s ) AND ( %d = 0 OR status IN ( 'warning', 'error' ) )", $t['runs'], $source, $source, $problems ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE ( %s = '' OR source_id = %s ) AND ( %d = 0 OR status IN ( 'warning', 'error' ) ) ORDER BY id DESC LIMIT %d OFFSET %d", $t['runs'], $source, $source, $problems, $per, $off ), ARRAY_A );
		// phpcs:enable
		return array(
			'rows'  => $rows ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * One run.
	 *
	 * @param int $id Run ID.
	 * @return array|null
	 */
	public static function run( $id ) {
		global $wpdb;
		self::ready();
		$t = self::tables();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $t['runs'], $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Entries of a run, or of products (history).
	 *
	 * @param array $args run, product_ids, page, per_page.
	 * @return array{rows:array,total:int}
	 */
	public static function entries( array $args ) {
		global $wpdb;
		self::ready();
		$t   = self::tables();
		$per = max( 1, (int) $args['per_page'] );
		$off = max( 0, ( (int) $args['page'] - 1 ) * $per );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! empty( $args['run'] ) ) {
			$run   = (int) $args['run'];
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %d', $t['log'], $run ) );
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT l.*, r.started, r.source_id, r.source_name, r.channel FROM %i l INNER JOIN %i r ON r.id = l.run_id WHERE l.run_id = %d ORDER BY l.message IS NULL, l.product_id, l.id DESC LIMIT %d OFFSET %d', $t['log'], $t['runs'], $run, $per, $off ), ARRAY_A );
		} elseif ( ! empty( $args['product_ids'] ) ) {
			// Product history: the IDs are compared in PHP-built "IN" lists of %d placeholders.
			$ids   = array_map( 'absint', (array) $args['product_ids'] );
			$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %d placeholders, one per ID.
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE product_id IN ( $in )", array_merge( array( $t['log'] ), $ids ) ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %d placeholders, one per ID.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.*, r.started, r.source_id, r.source_name, r.channel FROM %i l INNER JOIN %i r ON r.id = l.run_id WHERE l.product_id IN ( $in ) ORDER BY l.message IS NULL, l.product_id, l.id DESC LIMIT %d OFFSET %d", array_merge( array( $t['log'], $t['runs'] ), $ids, array( $per, $off ) ) ), ARRAY_A );
		} else {
			return array(
				'rows'  => array(),
				'total' => 0,
			);
		}
		// phpcs:enable
		if ( empty( $args['run'] ) ) {
			usort(
				$rows,
				static function ( $a, $b ) {
					return (int) $b['id'] - (int) $a['id'];
				}
			);
		}
		return array(
			'rows'  => $rows ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Latest entries of a product and its variations (product editor).
	 *
	 * @param int $product_id Product ID.
	 * @param int $limit      Rows.
	 * @return array
	 */
	public static function product_history( $product_id, $limit = 10 ) {
		global $wpdb;
		self::ready();
		$product = wc_get_product( $product_id );
		$ids     = array( (int) $product_id );
		if ( $product && $product->is_type( 'variable' ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $product->get_children() ) );
		}
		$t  = self::tables();
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %d placeholders, one per ID.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.*, r.started, r.source_id, r.source_name, r.channel FROM %i l INNER JOIN %i r ON r.id = l.run_id WHERE l.product_id IN ($in) ORDER BY l.id DESC LIMIT %d", array_merge( array( $t['log'], $t['runs'] ), $ids, array( (int) $limit ) ) ), ARRAY_A );
		return $rows ? $rows : array();
	}

	/*
	|--------------------------------------------------------------------------
	| Plain language
	|--------------------------------------------------------------------------
	*/

	/**
	 * Value for people: "5 pcs", "99,99 zł", "—".
	 *
	 * @param string $field Field key.
	 * @param string $value Stored value.
	 * @return string
	 */
	public static function value( $field, $value ) {
		if ( '—' === $value || '' === $value ) {
			return '—';
		}
		$kind = SellAI_Stock_Fields::kind( $field );
		if ( 'price' === $kind && is_numeric( $value ) ) {
			return html_entity_decode( wp_strip_all_tags( wc_price( (float) $value ) ), ENT_QUOTES, 'UTF-8' );
		}
		if ( 'stock' === $kind && is_numeric( $value ) ) {
			/* translators: %s: quantity */
			return sprintf( __( '%s pcs', 'sell-ai-stock' ), wc_stock_amount( $value ) );
		}
		return (string) $value;
	}

	/**
	 * Name of the channel / source of a run.
	 *
	 * @param array $run Run row.
	 * @return string
	 */
	public static function source_label( array $run ) {
		if ( 'source' === $run['channel'] || 'csv' === $run['channel'] ) {
			return '' !== $run['source_name'] ? $run['source_name'] : $run['source_id'];
		}
		/**
		 * Filters the names of the log channels (add-ons name their own).
		 *
		 * @param array<string,string> $labels Labels keyed by source ID.
		 */
		$labels = apply_filters(
			'sellai_stock_log_source_labels',
			array(
				'rest'    => __( 'API (your system sent the data)', 'sell-ai-stock' ),
				'wc-rest' => __( 'WooCommerce REST API', 'sell-ai-stock' ),
				'cli'     => __( 'WP-CLI command', 'sell-ai-stock' ),
				'php'     => __( 'Integration (PHP)', 'sell-ai-stock' ),
			)
		);
		return isset( $labels[ $run['source_id'] ] ) ? (string) $labels[ $run['source_id'] ] : $run['source_id'];
	}

	/**
	 * How a run was started.
	 *
	 * @param string $trigger Trigger.
	 * @return string
	 */
	public static function trigger_label( $trigger ) {
		$labels = array(
			'manual'   => __( 'started by hand', 'sell-ai-stock' ),
			'schedule' => __( 'on schedule', 'sell-ai-stock' ),
			'api'      => __( 'by an API call', 'sell-ai-stock' ),
			'cli'      => __( 'by a server command', 'sell-ai-stock' ),
		);
		return isset( $labels[ $trigger ] ) ? $labels[ $trigger ] : '';
	}

	/**
	 * What the owner can do about a connection error.
	 *
	 * @param string $message Error message.
	 * @return string
	 */
	public static function hint( $message ) {
		$message = (string) $message;
		/**
		 * Filters the plain-language hint for a connection error (add-ons explain their
		 * own services' errors).
		 *
		 * @param string $hint    Hint ('' = none).
		 * @param string $message Error message.
		 */
		return (string) apply_filters( 'sellai_stock_log_hint', self::generic_hint( $message ), $message );
	}

	/**
	 * Hint for common HTTP and network errors.
	 *
	 * @param string $message Error message.
	 * @return string
	 */
	private static function generic_hint( $message ) {
		if ( preg_match( '/HTTP (\d{3})/', $message, $m ) ) {
			$code = (int) $m[1];
			if ( 401 === $code || 403 === $code ) {
				return __( 'The system refused the login data. Check the API key / password in the source settings.', 'sell-ai-stock' );
			}
			if ( 404 === $code ) {
				return __( 'The address does not exist. Check the address in the source settings.', 'sell-ai-stock' );
			}
			if ( 429 === $code ) {
				return __( 'The system limits how often it can be asked. Run the source less often.', 'sell-ai-stock' );
			}
			if ( $code >= 500 ) {
				return __( 'The other system has a temporary problem. The next run will try again; if it repeats, contact its administrator.', 'sell-ai-stock' );
			}
		}
		if ( false !== stripos( $message, 'cURL error 28' ) || false !== stripos( $message, 'timed out' ) ) {
			return __( 'The system did not answer in time. It may be overloaded or the file is very large; try again later.', 'sell-ai-stock' );
		}
		if ( false !== stripos( $message, 'cURL error 6' ) || false !== stripos( $message, 'resolve host' ) ) {
			return __( 'The server name cannot be found. Check the address.', 'sell-ai-stock' );
		}
		if ( false !== stripos( $message, 'valid' ) ) {
			return __( 'The data has a different format than expected. Open the source and fetch a sample to check it.', 'sell-ai-stock' );
		}
		return '';
	}
}
