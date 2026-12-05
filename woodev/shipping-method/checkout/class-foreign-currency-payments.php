<?php
/**
 * No payment on receipt for an order the export would refuse because of its currency (#2238).
 *
 * @package Woodev\Framework\Shipping\Checkout
 */

namespace Woodev\Framework\Shipping\Checkout;

use Woodev\Framework\Shipping\Order\Order_Currency;
use Woodev\Framework\Shipping\Shipping_Method;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\\Foreign_Currency_Payments' ) ) :

	/**
	 * The checkout side of {@see Order_Currency::export_refusal()}: a carrier would take the numbers of a
	 * foreign-currency order from the recipient as shop-currency money, so a framework delivery method is not offered
	 * together with payment on receipt while the order is, or is about to be, in another currency.
	 *
	 * The cart answers with the buyer's active currency and the delivery chosen in the session — the classic and the
	 * block checkout alike; the pay-for-order screen answers with the order being paid.
	 *
	 * @internal
	 *
	 * @since 2.1.43
	 */
	final class Foreign_Currency_Payments {
		/**
		 * The gateways without those that are payment on receipt for a foreign-currency delivery.
		 *
		 * @since 2.1.43
		 *
		 * @param array<string, \WC_Payment_Gateway> $gateways available gateways, keyed by gateway id.
		 * @return array<string, \WC_Payment_Gateway>
		 */
		public static function filter( array $gateways ): array {

			if ( [] === $gateways ) {
				return $gateways;
			}

			foreach ( self::foreign_deliveries() as $method ) {
				foreach ( array_keys( $gateways ) as $gateway_id ) {
					if ( $method->is_payment_on_receipt_gateway( (string) $gateway_id ) ) {
						unset( $gateways[ $gateway_id ] );
					}
				}
			}

			return $gateways;
		}

		/**
		 * The framework delivery methods of what is being paid for, when that is in a foreign currency.
		 *
		 * @return Shipping_Method[] empty for a shop-currency payment and for a delivery the framework does not export.
		 */
		private static function foreign_deliveries(): array {
			$order = self::order_being_paid();

			return null === $order ? self::foreign_cart_deliveries() : self::foreign_order_deliveries( $order );
		}

		/**
		 * @return \WC_Order|null the order of the pay-for-order screen, null anywhere else.
		 */
		private static function order_being_paid(): ?\WC_Order {

			if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) ) {
				return null;
			}

			$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );

			return $order instanceof \WC_Order ? $order : null;
		}

		/**
		 * @param \WC_Order $order the order being paid.
		 * @return Shipping_Method[]
		 */
		private static function foreign_order_deliveries( \WC_Order $order ): array {

			if ( ! Order_Currency::is_foreign( $order ) ) {
				return [];
			}

			$method = Order_Currency::delivery_method( $order );

			return null === $method ? [] : [ $method ];
		}

		/**
		 * The order WooCommerce would create from the cart takes the active currency and the session's chosen rates.
		 *
		 * @return Shipping_Method[]
		 */
		private static function foreign_cart_deliveries(): array {
			$rate_ids = self::chosen_rate_ids();

			if ( [] === $rate_ids || ! self::is_buyer_currency_foreign() ) {
				return [];
			}

			return array_values( array_filter( array_map( [ Order_Currency::class, 'rate_method' ], $rate_ids ) ) );
		}

		/**
		 * @return string[] the session's chosen rate of every package; empty for a cart with nothing to ship.
		 */
		private static function chosen_rate_ids(): array {
			$session = function_exists( 'WC' ) ? ( WC()->session ?? null ) : null;

			if ( ! $session || ! Checkout_Config::cart_needs_shipping() ) {
				return [];
			}

			return array_filter( (array) $session->get( 'chosen_shipping_methods' ), 'is_string' );
		}

		/**
		 * @return bool whether an order placed now would be stored in another currency than the shop's.
		 */
		private static function is_buyer_currency_foreign(): bool {
			return function_exists( 'get_woocommerce_currency' )
				&& Order_Currency::is_foreign_code( (string) get_woocommerce_currency() );
		}
	}

endif;
