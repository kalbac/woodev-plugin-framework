<?php
/**
 * Woodev Shipping Helper
 *
 * Utility methods for the shipping module.
 *
 * @since 1.5.0
 */

namespace Woodev\Framework\Shipping;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\\Woodev\\Framework\\Shipping\\Shipping_Helper' ) ) :

	class Shipping_Helper {
		/**
		 * Package goods value after discounts, excluding taxes, shipping and fees.
		 *
		 * Uses quantity-inclusive line_total values, shared by cart and order adapters. An aggregate
		 * package without contents may supply contents_cost. Negative or non-finite amounts are zero.
		 *
		 * @since 2.0.2
		 *
		 * @param array $package WooCommerce package or an order adapter's equivalent.
		 * @return float Goods value in store currency.
		 */
		public static function get_package_declared_value( array $package ): float {
			$values = [];

			if ( isset( $package['contents'] ) && is_array( $package['contents'] ) ) {
				foreach ( $package['contents'] as $line ) {
					$values[] = is_array( $line ) ? ( $line['line_total'] ?? 0 ) : 0;
				}
			} else {
				$values[] = $package['contents_cost'] ?? 0;
			}

			$total = 0.0;

			foreach ( $values as $value ) {
				if ( is_numeric( $value ) && is_finite( (float) $value ) ) {
					$total += max( 0.0, (float) $value );
				}
			}

			return is_finite( $total ) ? $total : 0.0;
		}

		/**
		 * Converts weight to grams.
		 *
		 * @since 1.5.0
		 *
		 * @param float  $weight weight value
		 * @param string $from_unit source unit (g, kg, lbs, oz), defaults to WC store unit
		 * @return float weight in grams
		 */
		public static function convert_weight_to_grams( float $weight, string $from_unit = '' ): float {

			if ( '' === $from_unit ) {
				$from_unit = get_option( 'woocommerce_weight_unit', 'kg' );
			}

			switch ( strtolower( $from_unit ) ) {
				case 'kg':
					return $weight * 1000;
				case 'lbs':
					return $weight * 453.592;
				case 'oz':
					return $weight * 28.3495;
				case 'g':
				default:
					return $weight;
			}
		}

		/**
		 * Converts dimensions to centimeters.
		 *
		 * @since 1.5.0
		 *
		 * @param float  $dimension dimension value
		 * @param string $from_unit source unit (cm, m, mm, in, yd), defaults to WC store unit
		 * @return float dimension in centimeters
		 */
		public static function convert_dimension_to_cm( float $dimension, string $from_unit = '' ): float {

			if ( '' === $from_unit ) {
				$from_unit = get_option( 'woocommerce_dimension_unit', 'cm' );
			}

			switch ( strtolower( $from_unit ) ) {
				case 'm':
					return $dimension * 100;
				case 'mm':
					return $dimension / 10;
				case 'in':
					return $dimension * 2.54;
				case 'yd':
					return $dimension * 91.44;
				case 'cm':
				default:
					return $dimension;
			}
		}

		/**
		 * Gets the total weight of a shipping package in grams.
		 *
		 * @since 1.5.0
		 *
		 * @param array $package WC shipping package
		 * @return float total weight in grams
		 */
		public static function get_package_weight( array $package ): float {

			$weight = 0;

			if ( ! empty( $package['contents'] ) ) {
				foreach ( $package['contents'] as $item ) {
					/** @var \WC_Product $product */
					$product = $item['data'];
					if ( $product && $product->get_weight() ) {
						$weight += (float) $product->get_weight() * $item['quantity'];
					}
				}
			}

			return self::convert_weight_to_grams( $weight );
		}

		/**
		 * Gets the total value of a shipping package.
		 *
		 * @since 1.5.0
		 *
		 * @param array $package WC shipping package
		 * @return float total package value
		 */
		public static function get_package_total( array $package ): float {

			$total = 0;

			if ( ! empty( $package['contents'] ) ) {
				foreach ( $package['contents'] as $item ) {
					$total += (float) $item['line_total'];
				}
			}

			return $total;
		}

		/**
		 * Gets the shipping destination city from the package.
		 *
		 * @since 1.5.0
		 *
		 * @param array $package WC shipping package
		 * @return string destination city
		 */
		public static function get_package_city( array $package ): string {
			return ! empty( $package['destination']['city'] ) ? $package['destination']['city'] : '';
		}

		/**
		 * Gets the shipping destination postcode from the package.
		 *
		 * @since 1.5.0
		 *
		 * @param array $package WC shipping package
		 * @return string destination postcode
		 */
		public static function get_package_postcode( array $package ): string {
			return ! empty( $package['destination']['postcode'] ) ? $package['destination']['postcode'] : '';
		}

		/**
		 * Gets the shipping destination country code from the package.
		 *
		 * @since 1.5.0
		 *
		 * @param array $package WC shipping package
		 * @return string destination country code
		 */
		public static function get_package_country( array $package ): string {
			return ! empty( $package['destination']['country'] ) ? $package['destination']['country'] : '';
		}

		/**
		 * Rounds the shipping cost based on the given mode.
		 *
		 * @since 1.5.0
		 *
		 * @param float  $cost shipping cost
		 * @param string $mode rounding mode: none|ceil|floor|round
		 * @param int    $precision rounding precision
		 * @return float rounded cost
		 */
		public static function round_cost( float $cost, string $mode = 'none', int $precision = 0 ): float {

			switch ( $mode ) {
				case 'ceil':
					$multiplier = pow( 10, $precision );
					return ceil( $cost * $multiplier ) / $multiplier;
				case 'floor':
					$multiplier = pow( 10, $precision );
					return floor( $cost * $multiplier ) / $multiplier;
				case 'round':
					return self::round_half_up( $cost, $precision );
				case 'none':
				default:
					return $cost;
			}
		}

		/**
		 * Rounds to `$precision` decimals with a half going away from zero, the same on every PHP version.
		 *
		 * PHP 8.4 changed `round()`: `191.585` (stored as `191.58499999…`) gave `191.59` before and `191.58` since.
		 * The float noise is stripped at the sixth decimal of the scaled number and the half is decided here.
		 *
		 * @since 2.1.39
		 *
		 * @param float $amount    amount.
		 * @param int   $precision decimals; may be negative.
		 * @return float
		 */
		public static function round_half_up( float $amount, int $precision = 2 ): float {

			$multiplier = pow( 10, $precision );
			$rounded    = floor( round( abs( $amount ) * $multiplier, 6 ) + 0.5 ) / $multiplier;

			return $amount < 0 ? -$rounded : $rounded;
		}

		/**
		 * Rounds the parts of a per-item cost to kopecks so that they still add up to the rounded total.
		 *
		 * Rounding each part alone can drift from the total by a kopeck (and so step over a maximum cost); the
		 * difference goes to the largest part. A part that is not numeric is left alone.
		 *
		 * @since 2.1.39
		 *
		 * @param array $parts per-item cost, as {@see Shipping_Rate::get_cost()} holds it.
		 * @return array
		 */
		public static function round_cost_parts( array $parts ): array {

			$numeric = array_map( 'floatval', array_filter( $parts, 'is_numeric' ) );

			if ( [] === $numeric ) {
				return $parts;
			}

			$rounded = array_map( [ self::class, 'round_half_up' ], $numeric );
			$drift   = self::round_half_up( self::round_half_up( array_sum( $numeric ) ) - array_sum( $rounded ) );

			if ( 0.0 !== $drift ) {
				$largest             = array_search( max( $rounded ), $rounded, true );
				$rounded[ $largest ] = self::round_half_up( $rounded[ $largest ] + $drift );
			}

			return array_replace( $parts, $rounded );
		}

		/**
		 * Rounds a shipping cost to a step: tens, hundreds or whole units.
		 *
		 * The values are the ones the rounding feature stores ({@see Shipping_Method::FEATURE_ROUNDING}). A cost of 0
		 * or below (a free rate) is returned as is, and so is any cost under an unknown mode. Float noise is stripped
		 * first: `100 * 1.07` is `107.00000000000001`, which `ceil()` would lift to 108.
		 *
		 * @since 2.0.19
		 *
		 * @param float  $cost shipping cost.
		 * @param string $mode `none`, `ceil`, `floor` or `round`.
		 * @param string $step `10`, `100` or `round` (whole units); anything else is 10.
		 * @return float
		 */
		public static function round_cost_to_step( float $cost, string $mode, string $step ): float {

			if ( $cost <= 0 || ! in_array( $mode, [ 'ceil', 'floor', 'round' ], true ) ) {
				return $cost;
			}

			$unit = 'round' === $step ? 1 : ( '100' === $step ? 100 : 10 );

			return self::round_cost( round( $cost, 6 ) / $unit, $mode ) * $unit;
		}

		/**
		 * Applies a fee to the shipping cost.
		 *
		 * @since 1.5.0
		 *
		 * @param float  $cost base shipping cost
		 * @param string $fee fee value (e.g., '250' or '5%')
		 * @param float  $base_for_percent base amount for percentage calculation (order total or shipping cost)
		 * @return float cost with fee applied
		 */
		public static function apply_fee( float $cost, string $fee, float $base_for_percent = 0 ): float {

			$fee = trim( $fee );

			if ( '' === $fee || '0' === $fee ) {
				return $cost;
			}

			if ( \Woodev_Helper::str_ends_with( $fee, '%' ) ) {
				$percent = (float) rtrim( $fee, '%' );
				$base    = $base_for_percent > 0 ? $base_for_percent : $cost;
				return $cost + ( $base * $percent / 100 );
			}

			return $cost + (float) $fee;
		}

		/**
		 * Reads a stored cost limit: a non-negative number, or `null` for «no limit».
		 *
		 * An empty value, anything that is not a number and a negative number are all «no limit» — an
		 * option edited by hand or by an older plugin must never turn into a surprise price. `0` IS a limit
		 * (a maximum of 0 makes every priced rate free).
		 *
		 * @since 2.0.2
		 *
		 * @param mixed $raw the stored option value (`'250'`, `'250,5'`, `''`, `null`).
		 * @return float|null
		 */
		public static function normalize_cost_limit( $raw ): ?float {

			if ( ! is_scalar( $raw ) || is_bool( $raw ) ) {
				return null;
			}

			$raw = str_replace( ',', '.', trim( (string) $raw ) );

			if ( '' === $raw || ! is_numeric( $raw ) || ! is_finite( (float) $raw ) || (float) $raw < 0 ) {
				return null;
			}

			return (float) $raw;
		}

		/**
		 * Limits a calculated shipping cost to `[ $min, $max ]`.
		 *
		 * A limit that is `null` is not applied. When the limits contradict each other (`$min > $max`) the
		 * maximum wins, because the merchant's ceiling is the safer side to be wrong on. A cost of `0` or
		 * below is returned untouched: a free rate (a «free from» rule, a free-shipping coupon) stays free
		 * whatever the minimum says.
		 *
		 * @since 2.0.2
		 *
		 * @param float      $cost calculated cost.
		 * @param float|null $min  lowest cost the customer may pay, or `null`.
		 * @param float|null $max  highest cost the customer may pay, or `null`.
		 * @return float
		 */
		public static function limit_cost( float $cost, ?float $min, ?float $max ): float {

			if ( $cost <= 0 ) {
				return $cost;
			}

			if ( null !== $min && $cost < $min ) {
				$cost = $min;
			}

			if ( null !== $max && $cost > $max ) {
				$cost = $max;
			}

			return $cost;
		}

		/**
		 * Formats delivery time for display.
		 *
		 * @since 1.5.0
		 *
		 * @param int $min_days minimum delivery days
		 * @param int $max_days maximum delivery days (0 = same as min)
		 * @return string formatted delivery time string
		 */
		public static function format_delivery_time( int $min_days, int $max_days = 0 ): string {

			if ( $max_days <= 0 || $max_days === $min_days ) {
				/* translators: %d - number of days */
				return sprintf( _n( '%d day', '%d days', $min_days, 'woodev-plugin-framework' ), $min_days );
			}

			/* translators: %1$d - minimum days, %2$d - maximum days */
			return sprintf( __( '%1$d-%2$d days', 'woodev-plugin-framework' ), $min_days, $max_days );
		}

		/**
		 * Checks if a shipping method ID belongs to a given plugin.
		 *
		 * @since 1.5.0
		 *
		 * @param string $method_id shipping method ID (can include instance suffix like 'method_id:1')
		 * @param string $plugin_method_id base method ID to check against
		 * @return bool
		 */
		public static function is_method_of( string $method_id, string $plugin_method_id ): bool {

			$base_id = strstr( $method_id, ':', true );

			if ( false === $base_id ) {
				$base_id = $method_id;
			}

			return $base_id === $plugin_method_id;
		}

		/**
		 * Gets the WC_Order shipping method item for a given plugin.
		 *
		 * @since 1.5.0
		 *
		 * @param \WC_Order $order WC order
		 * @param string    $method_id method ID to find
		 * @return \WC_Order_Item_Shipping|null shipping item or null
		 */
		public static function get_order_shipping_item( \WC_Order $order, string $method_id ): ?\WC_Order_Item_Shipping {

			foreach ( $order->get_shipping_methods() as $item ) {
				/** @var \WC_Order_Item_Shipping $item */
				if ( self::is_method_of( $item->get_method_id(), $method_id ) ) {
					return $item;
				}
			}

			return null;
		}
	}

endif;
