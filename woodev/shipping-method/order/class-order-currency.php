<?php
/**
 * Amounts of an order placed in another currency, brought to the shop currency (#2209).
 *
 * @package Woodev\Framework\Shipping\Order
 */

namespace Woodev\Framework\Shipping\Order;

use Woodev\Framework\Shipping\Shipping_Method;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\\Order_Currency' ) ) :

	/**
	 * An order a buyer paid in their own currency is STORED in it, while a carrier is asked in the shop currency (the
	 * `woocommerce_currency` option). The amounts are converted by the exchange rate the order itself keeps — the one
	 * of the day it was placed, never today's: FOX writes it to the order meta, any other multi-currency plugin answers
	 * `woodev_shipping_order_currency_rate`.
	 *
	 * The rate is how many units of the order currency one unit of the shop currency was worth.
	 *
	 * The cart-side counterpart is {@see \Woodev\Framework\Shipping\Shop_Currency}.
	 *
	 * @since 2.1.42
	 */
	final class Order_Currency {

		/**
		 * The order meta FOX keeps the exchange rate in.
		 */
		private const FOX_RATE_META = '_woocs_order_rate';

		/**
		 * The order meta FOX names the currency that rate is counted from in.
		 */
		private const FOX_BASE_META = '_woocs_order_base_currency';

		/**
		 * The currency the shop stores its prices and settings in.
		 *
		 * @since 2.1.42
		 *
		 * @return string ISO code, `''` when the shop names none.
		 */
		public static function shop(): string {
			return function_exists( 'get_option' ) ? (string) get_option( 'woocommerce_currency', '' ) : '';
		}

		/**
		 * Whether the order is stored in a currency other than the shop's.
		 *
		 * @since 2.1.42
		 *
		 * @param \WC_Order $order the order.
		 * @return bool
		 */
		public static function is_foreign( \WC_Order $order ): bool {
			// The order is not asked while the shop names no currency.
			return '' !== self::shop() && self::is_foreign_code( (string) $order->get_currency() );
		}

		/**
		 * Whether a currency code is another currency than the shop's.
		 *
		 * @since 2.1.43
		 *
		 * @param string $currency ISO code.
		 * @return bool false for an empty code and while the shop names no currency.
		 */
		public static function is_foreign_code( string $currency ): bool {
			$shop = self::shop();

			return '' !== $shop && '' !== $currency && $currency !== $shop;
		}

		/**
		 * The exchange rate a foreign-currency order was placed at.
		 *
		 * @since 2.1.42
		 *
		 * @param \WC_Order $order the order.
		 * @return float|null null for an order in the shop currency and for one that keeps no usable rate.
		 */
		public static function rate( \WC_Order $order ): ?float {

			if ( ! self::is_foreign( $order ) ) {
				return null;
			}

			/**
			 * The exchange rate of an order placed in another currency, for a multi-currency plugin the framework does
			 * not know.
			 *
			 * @since 2.1.42
			 *
			 * @param float|null $rate  units of the order currency per one unit of the shop currency, as it was when the
			 *                          order was placed; null when nothing named it yet. A return that is not a
			 *                          positive number means «unknown».
			 * @param \WC_Order  $order the order.
			 * @param string     $shop  the shop currency.
			 */
			$rate = apply_filters( 'woodev_shipping_order_currency_rate', self::fox_rate( $order ), $order, self::shop() );

			return is_numeric( $rate ) && (float) $rate > 0 ? (float) $rate : null;
		}

		/**
		 * An amount of the order in the shop currency.
		 *
		 * @since 2.1.42
		 *
		 * @param \WC_Order $order  the order.
		 * @param float     $amount amount in the order currency.
		 * @return float not rounded; the amount as it came for an order in the shop currency.
		 * @throws \UnexpectedValueException When the order is in another currency and keeps no usable rate.
		 */
		public static function to_shop( \WC_Order $order, float $amount ): float {
			return $amount / self::conversion_rate( $order );
		}

		/**
		 * A shop-currency amount in the currency of the order.
		 *
		 * @since 2.1.42
		 *
		 * @param \WC_Order $order  the order.
		 * @param float     $amount amount in the shop currency.
		 * @return float not rounded; the amount as it came for an order in the shop currency.
		 * @throws \UnexpectedValueException When the order is in another currency and keeps no usable rate.
		 */
		public static function from_shop( \WC_Order $order, float $amount ): float {
			return $amount * self::conversion_rate( $order );
		}

		/**
		 * The sentence for the merchant when a foreign-currency order keeps no rate to convert by.
		 *
		 * @since 2.1.42
		 *
		 * @param \WC_Order $order the order.
		 * @return string
		 */
		public static function missing_rate_message( \WC_Order $order ): string {
			return sprintf(
				/* translators: 1: the order currency code, 2: the shop currency code. */
				__( 'Заказ оформлен в валюте %1$s, а курс к валюте магазина (%2$s) в нём не сохранён, поэтому перевести суммы нельзя. Оформите отправление в личном кабинете перевозчика.', 'woodev-plugin-framework' ),
				(string) $order->get_currency(),
				self::shop()
			);
		}

		/**
		 * Why an order may not be sent to a carrier because of its currency.
		 *
		 * Payment on receipt in another currency is always refused: the carrier would take the order's numbers from the
		 * recipient as shop-currency money. An order without a rate is refused for a method that takes shop-currency
		 * amounts ({@see Shipping_Method::FEATURE_SHOP_CURRENCY}), which could not be given them.
		 *
		 * The base export asks this itself; a carrier path that creates a shipment around it asks here.
		 *
		 * @since 2.1.42
		 *
		 * @param \WC_Order $order the order.
		 * @return string|null the sentence for the merchant, null when the currency allows the export.
		 */
		public static function export_refusal( \WC_Order $order ): ?string {

			if ( ! self::is_foreign( $order ) ) {
				return null;
			}

			$method = self::delivery_method( $order );

			if ( self::is_paid_on_receipt( $order, $method ) ) {
				return sprintf(
					/* translators: 1: the order currency code, 2: the shop currency code. */
					__( 'Заказ с оплатой при получении нельзя выгрузить: он оформлен в валюте %1$s, а перевозчик получил бы с покупателя эти суммы в валюте магазина (%2$s). Переведите заказ на предоплату или оформите отправление в личном кабинете перевозчика.', 'woodev-plugin-framework' ),
					(string) $order->get_currency(),
					self::shop()
				);
			}

			if ( null !== $method && $method->supports_shop_currency() && null === self::rate( $order ) ) {
				return self::missing_rate_message( $order );
			}

			return null;
		}

		/**
		 * The number the order's amounts are divided by to reach the shop currency.
		 *
		 * @param \WC_Order $order the order.
		 * @return float 1 for an order in the shop currency.
		 * @throws \UnexpectedValueException When the order is in another currency and keeps no usable rate.
		 */
		private static function conversion_rate( \WC_Order $order ): float {

			if ( ! self::is_foreign( $order ) ) {
				return 1.0;
			}

			$rate = self::rate( $order );

			if ( null === $rate ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
				throw new \UnexpectedValueException( self::missing_rate_message( $order ) );
			}

			return $rate;
		}

		/**
		 * FOX's stored rate, when it is counted from the currency that is still the shop's.
		 *
		 * @param \WC_Order $order the order.
		 * @return float|null
		 */
		private static function fox_rate( \WC_Order $order ): ?float {
			$rate = $order->get_meta( self::FOX_RATE_META );

			if ( ! is_numeric( $rate ) || (string) $order->get_meta( self::FOX_BASE_META ) !== self::shop() ) {
				return null;
			}

			return (float) $rate;
		}

		/**
		 * The framework shipping method the order is delivered by: its zone instance, or the registered method of the
		 * shipping line when that instance has since been removed from its zone.
		 *
		 * @since 2.1.43
		 *
		 * @param \WC_Order $order the order.
		 * @return Shipping_Method|null null when no shipping line leads to one.
		 */
		public static function delivery_method( \WC_Order $order ): ?Shipping_Method {
			$lines = $order->get_shipping_methods();

			foreach ( $lines as $line ) {
				$method = self::zone_method( (int) $line->get_instance_id() );

				if ( null !== $method ) {
					return $method;
				}
			}

			foreach ( $lines as $line ) {
				$method = self::registered_method( (string) $line->get_method_id() );

				if ( null !== $method ) {
					return $method;
				}
			}

			return null;
		}

		/**
		 * The framework shipping method behind a chosen rate: its zone instance, or the registered method.
		 *
		 * @since 2.1.43
		 *
		 * @param string $rate_id `method_id:instance_id`, as WooCommerce names a chosen rate.
		 * @return Shipping_Method|null null for a method that is not the framework's.
		 */
		public static function rate_method( string $rate_id ): ?Shipping_Method {
			$parts = explode( ':', $rate_id );

			return self::zone_method( (int) ( $parts[1] ?? 0 ) ) ?? self::registered_method( $parts[0] );
		}

		/**
		 * @param int $instance_id zone instance of a shipping line.
		 * @return Shipping_Method|null
		 */
		private static function zone_method( int $instance_id ): ?Shipping_Method {
			$method = class_exists( '\WC_Shipping_Zones' ) ? \WC_Shipping_Zones::get_shipping_method( $instance_id ) : null;

			return $method instanceof Shipping_Method ? $method : null;
		}

		/**
		 * @param string $method_id method id of a shipping line.
		 * @return Shipping_Method|null
		 */
		private static function registered_method( string $method_id ): ?Shipping_Method {
			$shipping = function_exists( 'WC' ) ? WC()->shipping() : null;
			$method   = $shipping ? ( $shipping->get_shipping_methods()[ $method_id ] ?? null ) : null;

			return $method instanceof Shipping_Method ? $method : null;
		}

		/**
		 * Whether the order is paid when the recipient gets it.
		 *
		 * @param \WC_Order            $order  the order.
		 * @param Shipping_Method|null $method its method, which knows the site's list of such gateways.
		 * @return bool
		 */
		private static function is_paid_on_receipt( \WC_Order $order, ?Shipping_Method $method ): bool {
			$payment = (string) $order->get_payment_method();

			return null === $method ? 'cod' === $payment : $method->is_payment_on_receipt_gateway( $payment );
		}
	}

endif;
