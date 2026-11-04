<?php
/**
 * General settings storage.
 *
 * @package SellAI_Stock
 */

defined( 'ABSPATH' ) || exit;

/**
 * Typed access to the `sellai_stock_settings` option.
 */
final class SellAI_Stock_Settings {

	const OPTION = 'sellai_stock_settings';

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		/**
		 * Filters the default settings (add-ons add their own keys).
		 *
		 * @param array $defaults Defaults.
		 */
		return (array) apply_filters( 'sellai_stock_settings_defaults', self::core_defaults() );
	}

	/**
	 * Defaults of the plugin itself.
	 *
	 * @return array
	 */
	private static function core_defaults() {
		return array(
			'split_packages'           => 1,
			'reduce_stock_on_order'    => 1,
			'show_stock_qty'           => 1,
			'loop_picker'              => 1,
			'picker_selectors'         => '',
			'price_selector'           => '.summary .price, .entry-summary .price',
			'auto_assign'              => 'first_in_stock',
			'extra_warehouse_fee'      => 0,
			'accent_color'             => '#2271b1',
			'selector_style'           => 'cards',
			'corner_radius'            => 'rounded',
			'delete_data_on_uninstall' => 0,
			'log_days'                 => 30,
			'dev_mode'                 => 0,
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Single setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Sanitize callback for register_setting().
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$out      = array();

		foreach ( array( 'split_packages', 'reduce_stock_on_order', 'show_stock_qty', 'loop_picker', 'delete_data_on_uninstall', 'dev_mode' ) as $flag ) {
			$out[ $flag ] = empty( $input[ $flag ] ) ? 0 : 1;
		}

		$out['picker_selectors'] = isset( $input['picker_selectors'] ) ? self::sanitize_selector( $input['picker_selectors'] ) : '';
		$out['price_selector']   = isset( $input['price_selector'] ) ? self::sanitize_selector( $input['price_selector'] ) : $defaults['price_selector'];
		if ( '' === $out['price_selector'] ) {
			$out['price_selector'] = $defaults['price_selector'];
		}

		$strategy           = isset( $input['auto_assign'] ) ? sanitize_key( $input['auto_assign'] ) : '';
		$out['auto_assign'] = in_array( $strategy, array( 'first_in_stock', 'cheapest_in_stock' ), true ) ? $strategy : $defaults['auto_assign'];

		$fee                        = isset( $input['extra_warehouse_fee'] ) ? wc_format_decimal( wp_unslash( $input['extra_warehouse_fee'] ) ) : 0;
		$out['extra_warehouse_fee'] = max( 0, (float) $fee );

		$color               = isset( $input['accent_color'] ) ? sanitize_hex_color( wp_unslash( $input['accent_color'] ) ) : '';
		$out['accent_color'] = $color ? $color : $defaults['accent_color'];

		$style                 = isset( $input['selector_style'] ) ? sanitize_key( $input['selector_style'] ) : '';
		$out['selector_style'] = in_array( $style, array( 'cards', 'list', 'pills', 'dropdown', 'minimal' ), true ) ? $style : $defaults['selector_style'];

		$radius               = isset( $input['corner_radius'] ) ? sanitize_key( $input['corner_radius'] ) : '';
		$out['corner_radius'] = isset( self::radius_values()[ $radius ] ) ? $radius : $defaults['corner_radius'];

		// Saving the settings counts as "look chosen" on the Start checklist.
		update_option( 'sellai_stock_look_done', 1, false );

		$out['log_days'] = isset( $input['log_days'] ) ? min( 365, max( 1, absint( $input['log_days'] ) ) ) : $defaults['log_days'];

		/**
		 * Filters the sanitised settings (add-ons sanitise their own keys from $input).
		 *
		 * @param array $out   Sanitised settings.
		 * @param array $input Raw input.
		 */
		return (array) apply_filters( 'sellai_stock_settings_sanitize', $out, $input );
	}

	/**
	 * Corner radius presets (CSS values).
	 *
	 * @return array<string,string>
	 */
	public static function radius_values() {
		return array(
			'square'  => '2px',
			'rounded' => '10px',
			'round'   => '18px',
		);
	}

	/**
	 * Inline CSS custom properties for the current settings.
	 *
	 * @return string
	 */
	public static function css_vars() {
		$all    = self::all();
		$radius = self::radius_values();
		$radius = isset( $radius[ $all['corner_radius'] ] ) ? $radius[ $all['corner_radius'] ] : $radius['rounded'];
		return ':root{--sellai-stock-accent:' . esc_attr( $all['accent_color'] ) . ';--sellai-stock-radius:' . esc_attr( $radius ) . ';}';
	}

	/**
	 * Keep only characters valid in a CSS selector list.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function sanitize_selector( $value ) {
		$value = sanitize_text_field( wp_unslash( (string) $value ) );
		return trim( (string) preg_replace( '/[^A-Za-z0-9_\-\.\#\,\s\[\]\=\"\'\:\>\*]/', '', $value ) );
	}

}
