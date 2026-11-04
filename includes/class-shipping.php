<?php
/**
 * Shipping: one package per warehouse, per-warehouse methods and minimum order values.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shipping integration.
 */
final class SellAI_Stock_Shipping {

	/** Package keys. */
	const PKG_WH_ID   = 'sellai_stock_wh';
	const PKG_WH_NAME = 'sellai_stock_wh_name';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_cart_shipping_packages', array( __CLASS__, 'split_packages' ), 20 );
		add_filter( 'woocommerce_shipping_package_name', array( __CLASS__, 'package_name' ), 10, 3 );
		add_filter( 'woocommerce_package_rates', array( __CLASS__, 'filter_rates' ), 20, 2 );
		add_action( 'woocommerce_after_shipping_rate', array( __CLASS__, 'pickup_info' ), 10, 2 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'check_minimums' ), 25 );
		add_action( 'woocommerce_checkout_create_order_shipping_item', array( __CLASS__, 'shipping_item_meta' ), 10, 4 );
	}

	/**
	 * Replace the default package with one package per warehouse.
	 *
	 * With exactly one warehouse, products without a warehouse are merged into the
	 * same package so the customer does not get a second, confusing shipping selector.
	 *
	 * @param array $packages Packages.
	 * @return array
	 */
	public static function split_packages( $packages ) {
		if ( ! SellAI_Stock_Settings::get( 'split_packages' ) || ! WC()->cart ) {
			return $packages;
		}

		$by_wh = array();
		$other = array();
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			if ( isset( $item['data'] ) && $item['data'] instanceof WC_Product && ! $item['data']->needs_shipping() ) {
				continue;
			}
			if ( ! empty( $item[ SellAI_Stock_Cart::ITEM_KEY ] ) ) {
				$by_wh[ $item[ SellAI_Stock_Cart::ITEM_KEY ] ][ $key ] = $item;
			} else {
				$other[ $key ] = $item;
			}
		}

		if ( empty( $by_wh ) ) {
			return $packages;
		}

		// Reuse the destination and user data WooCommerce already computed.
		$base = isset( $packages[0] ) && is_array( $packages[0] ) ? $packages[0] : array();
		unset( $base['contents'], $base['contents_cost'] );
		if ( ! isset( $base['applied_coupons'] ) ) {
			$base['applied_coupons'] = WC()->cart->get_applied_coupons();
		}
		if ( ! isset( $base['user'] ) ) {
			$base['user'] = array( 'ID' => get_current_user_id() );
		}
		if ( ! isset( $base['destination'] ) && WC()->customer ) {
			$base['destination'] = array(
				'country'   => WC()->customer->get_shipping_country(),
				'state'     => WC()->customer->get_shipping_state(),
				'postcode'  => WC()->customer->get_shipping_postcode(),
				'city'      => WC()->customer->get_shipping_city(),
				'address'   => WC()->customer->get_shipping_address(),
				'address_1' => WC()->customer->get_shipping_address(),
				'address_2' => WC()->customer->get_shipping_address_2(),
			);
		}

		$single = 1 === count( $by_wh );
		$new    = array();

		foreach ( $by_wh as $wh_id => $contents ) {
			if ( $single && $other ) {
				$contents = $contents + $other;
			}
			$name  = SellAI_Stock_Warehouses::name( $wh_id );
			$new[] = array_merge(
				$base,
				array(
					'contents'        => $contents,
					'contents_cost'   => array_sum( wp_list_pluck( $contents, 'line_total' ) ),
					// Some themes print $package['name'] as the package title.
					'name'            => $name,
					self::PKG_WH_ID   => (string) $wh_id,
					self::PKG_WH_NAME => $name,
				)
			);
		}

		if ( $other && ! $single ) {
			$new[] = array_merge(
				$base,
				array(
					'contents'        => $other,
					'contents_cost'   => array_sum( wp_list_pluck( $other, 'line_total' ) ),
					'name'            => __( 'Other products', 'sell-ai-stock' ),
					self::PKG_WH_ID   => '',
					self::PKG_WH_NAME => '',
				)
			);
		}

		/**
		 * Filters the per-warehouse shipping packages.
		 *
		 * @param array $new      New packages.
		 * @param array $packages Original packages.
		 */
		return apply_filters( 'sellai_stock_shipping_packages', $new, $packages );
	}

	/**
	 * Package title shown above the shipping methods.
	 *
	 * @param string $name    Default name.
	 * @param int    $index   Package index.
	 * @param array  $package Package.
	 * @return string
	 */
	public static function package_name( $name, $index, $package ) {
		if ( ! isset( $package[ self::PKG_WH_ID ] ) ) {
			return $name;
		}
		if ( '' === $package[ self::PKG_WH_ID ] ) {
			return __( 'Other products', 'sell-ai-stock' );
		}
		/* translators: %s: warehouse name */
		return sprintf( __( 'Shipment from: %s', 'sell-ai-stock' ), $package[ self::PKG_WH_NAME ] );
	}

	/**
	 * Keep only the shipping methods allowed for the package's warehouse.
	 *
	 * @param array $rates   Rates keyed by rate ID (e.g. "flat_rate:3").
	 * @param array $package Package.
	 * @return array
	 */
	public static function filter_rates( $rates, $package ) {
		$wh_id = isset( $package[ self::PKG_WH_ID ] ) ? (string) $package[ self::PKG_WH_ID ] : '';
		if ( '' === $wh_id ) {
			return $rates;
		}
		$wh = SellAI_Stock_Warehouses::get( $wh_id );
		if ( ! $wh ) {
			return $rates;
		}

		// Block checkout shows the rate description (WC 9.2+); the classic cart uses pickup_info().
		if ( '' !== $wh['shipping_info'] ) {
			foreach ( $rates as $rate ) {
				if ( $rate instanceof WC_Shipping_Rate && method_exists( $rate, 'set_description' ) && in_array( $rate->get_method_id(), array( 'local_pickup', 'pickup_location' ), true ) && '' === (string) $rate->get_description() ) {
					$rate->set_description( $wh['shipping_info'] );
				}
			}
		}

		if ( empty( $wh['shipping_methods'] ) ) {
			return $rates;
		}
		$allowed = $wh['shipping_methods'];
		$out     = array();
		foreach ( $rates as $rate_id => $rate ) {
			if ( in_array( (string) $rate_id, $allowed, true ) ) {
				$out[ $rate_id ] = $rate;
			}
		}

		/**
		 * Filters the rates allowed for a warehouse package.
		 *
		 * @param array  $out     Allowed rates.
		 * @param array  $rates   All rates.
		 * @param string $wh_id   Warehouse ID.
		 * @param array  $package Package.
		 */
		return apply_filters( 'sellai_stock_package_rates', $out, $rates, $wh_id, $package );
	}

	/**
	 * Warehouse info text under local pickup methods.
	 *
	 * @param WC_Shipping_Rate $rate  Rate.
	 * @param int              $index Package index.
	 */
	public static function pickup_info( $rate, $index ) {
		if ( ! $rate instanceof WC_Shipping_Rate || ! in_array( $rate->get_method_id(), array( 'local_pickup', 'pickup_location' ), true ) ) {
			return;
		}
		$packages = WC()->shipping() ? WC()->shipping()->get_packages() : array();
		$wh_id    = isset( $packages[ $index ][ self::PKG_WH_ID ] ) ? (string) $packages[ $index ][ self::PKG_WH_ID ] : '';
		$wh       = '' !== $wh_id ? SellAI_Stock_Warehouses::get( $wh_id ) : null;
		if ( ! $wh || '' === $wh['shipping_info'] ) {
			return;
		}
		echo '<span class="sellai-stock-rate-info">' . esc_html( $wh['shipping_info'] ) . '</span>';
	}

	/**
	 * Minimum order value per warehouse (gross, after discounts).
	 */
	public static function check_minimums() {
		if ( ! WC()->cart ) {
			return;
		}
		$subtotals = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( empty( $item[ SellAI_Stock_Cart::ITEM_KEY ] ) ) {
				continue;
			}
			$wh_id                = (string) $item[ SellAI_Stock_Cart::ITEM_KEY ];
			$subtotals[ $wh_id ]  = isset( $subtotals[ $wh_id ] ) ? $subtotals[ $wh_id ] : 0.0;
			$subtotals[ $wh_id ] += (float) $item['line_total'] + (float) $item['line_tax'];
		}

		foreach ( $subtotals as $wh_id => $subtotal ) {
			$wh = SellAI_Stock_Warehouses::get( $wh_id );
			if ( ! $wh || $wh['min_order'] <= 0 || $subtotal >= $wh['min_order'] ) {
				continue;
			}
			wc_add_notice(
				sprintf(
					/* translators: 1: warehouse name, 2: minimum value, 3: missing amount */
					__( 'The minimum order value for warehouse "%1$s" is %2$s. Add products worth %3$s more.', 'sell-ai-stock' ),
					esc_html( $wh['name'] ),
					wc_price( $wh['min_order'] ),
					wc_price( $wh['min_order'] - $subtotal )
				),
				'error'
			);
		}
	}

	/**
	 * Save the warehouse on the order shipping line.
	 *
	 * @param WC_Order_Item_Shipping $item        Shipping item.
	 * @param int                    $package_key Package index.
	 * @param array                  $package     Package.
	 */
	public static function shipping_item_meta( $item, $package_key, $package ) {
		if ( ! empty( $package[ self::PKG_WH_ID ] ) ) {
			$item->add_meta_data( SellAI_Stock_Orders::META_WH_ID, (string) $package[ self::PKG_WH_ID ], true );
			$item->add_meta_data( SellAI_Stock_Orders::META_WH_NAME, (string) $package[ self::PKG_WH_NAME ], true );
		}
	}
}
