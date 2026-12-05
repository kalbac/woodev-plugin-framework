<?php
/**
 * Package amounts brought back to the shop currency (#2183).
 *
 * @package Woodev\Framework\Shipping
 */

namespace Woodev\Framework\Shipping;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\\Shop_Currency' ) ) :

	/**
	 * A multi-currency plugin that lets the buyer pay in their own currency puts THAT currency's numbers on the
	 * shipping package, while everything the method compares them with — the free-shipping threshold, the
	 * order-amount limits, the carrier's price — is in the shop currency. The same plugin converts the finished rate
	 * to the buyer's currency afterwards, so the method's own checks read the shop-currency package, and so does a
	 * carrier that declared {@see Shipping_Method::FEATURE_SHOP_CURRENCY}.
	 *
	 * A package is converted only while the active currency (`get_woocommerce_currency()`, which such a plugin
	 * filters) differs from the one the shop stores (the `woocommerce_currency` option). WooCommerce has no exchange
	 * rates of its own, so the amount comes from the plugin: FOX through the `woocs_back_convert_price` filter it
	 * publishes (a no-op without it), any other through `woodev_shipping_amount_in_shop_currency`.
	 *
	 * @since 2.1.40
	 */
	final class Shop_Currency {

		/**
		 * The back-conversion filter FOX publishes.
		 */
		private const FOX_FILTER = 'woocs_back_convert_price';

		/**
		 * The framework's own filter for any other multi-currency plugin.
		 */
		private const SITE_FILTER = 'woodev_shipping_amount_in_shop_currency';

		/**
		 * The money keys of a package itself.
		 */
		private const PACKAGE_AMOUNTS = [ 'contents_cost', 'cart_subtotal', Order_Amount::PACKAGE_KEY ];

		/**
		 * The money keys of one line of the package contents.
		 */
		private const LINE_AMOUNTS = [ 'line_total', 'line_tax', 'line_subtotal', 'line_subtotal_tax' ];

		/**
		 * A copy of `$package` with its amounts in the shop currency.
		 *
		 * The products on the lines are left as they are: their prices still answer in the active currency.
		 *
		 * @since 2.1.40
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return array the same package while the buyer pays in the shop currency.
		 */
		public static function package( array $package ): array {

			if ( ! self::has_converter() || ! self::is_foreign_currency_active() ) {
				return $package;
			}

			$package = self::convert_keys( $package, self::PACKAGE_AMOUNTS );

			if ( isset( $package['contents'] ) && is_array( $package['contents'] ) ) {
				foreach ( $package['contents'] as $key => $line ) {
					if ( is_array( $line ) ) {
						$package['contents'][ $key ] = self::convert_keys( $line, self::LINE_AMOUNTS );
					}
				}
			}

			return $package;
		}

		/**
		 * The money values of a package and of its lines, for the rate-cache key.
		 *
		 * @since 2.1.40
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return array{package: array<string, mixed>, lines: array<int|string, array<string, mixed>>} lines in key order.
		 */
		public static function money_values( array $package ): array {
			$lines    = [];
			$contents = isset( $package['contents'] ) && is_array( $package['contents'] ) ? $package['contents'] : [];

			foreach ( $contents as $key => $line ) {
				if ( is_array( $line ) ) {
					$lines[ $key ] = array_intersect_key( $line, array_flip( self::LINE_AMOUNTS ) );
				}
			}

			ksort( $lines );

			return [
				'package' => array_intersect_key( $package, array_flip( self::PACKAGE_AMOUNTS ) ),
				'lines'   => $lines,
			];
		}

		/**
		 * Whether anything is hooked that can convert an amount; without it there is nothing to ask about.
		 *
		 * @return bool
		 */
		private static function has_converter(): bool {
			return function_exists( 'has_filter' )
				&& ( has_filter( self::FOX_FILTER ) || has_filter( self::SITE_FILTER ) );
		}

		/**
		 * Whether the buyer's currency is not the one the shop stores its prices and settings in.
		 *
		 * @return bool
		 */
		private static function is_foreign_currency_active(): bool {

			if ( ! function_exists( 'get_woocommerce_currency' ) ) {
				return false;
			}

			$shop = (string) get_option( 'woocommerce_currency', '' );

			return '' !== $shop && (string) get_woocommerce_currency() !== $shop;
		}

		/**
		 * Converts the numeric values under `$keys`; a missing or non-numeric one is left alone.
		 *
		 * @param array    $values a package or one of its lines.
		 * @param string[] $keys   the money keys.
		 * @return array
		 */
		private static function convert_keys( array $values, array $keys ): array {

			foreach ( $keys as $key ) {
				if ( isset( $values[ $key ] ) && is_numeric( $values[ $key ] ) ) {
					$values[ $key ] = self::amount( (float) $values[ $key ] );
				}
			}

			return $values;
		}

		/**
		 * One amount of the active currency in the shop currency.
		 *
		 * @param float $amount amount in the active currency.
		 * @return float the amount as it came when no plugin converts it.
		 */
		private static function amount( float $amount ): float {

			// FOX's own filter; `true` keeps the amount as it is while FOX only displays other currencies
			$converted = self::number_or( apply_filters( self::FOX_FILTER, $amount, true ), $amount );

			/**
			 * A package amount in the shop currency, for a multi-currency plugin the framework does not know.
			 *
			 * Runs only while the active currency differs from the shop currency, over every package amount a
			 * shipping method calculates with. A return that is not a number is discarded.
			 *
			 * @since 2.1.40
			 *
			 * @param float $converted     the amount in the shop currency; equal to `$buyer_amount` when nothing converted it yet.
			 * @param float $buyer_amount  the amount as the package carried it, in the active currency.
			 */
			return self::number_or( apply_filters( 'woodev_shipping_amount_in_shop_currency', $converted, $amount ), $converted );
		}

		/**
		 * A filter's answer as a number, `$fallback` when it is not one.
		 *
		 * @param mixed $value    filtered value.
		 * @param float $fallback the value before the filter.
		 * @return float
		 */
		private static function number_or( $value, float $fallback ): float {
			return is_numeric( $value ) ? (float) $value : $fallback;
		}
	}

endif;
