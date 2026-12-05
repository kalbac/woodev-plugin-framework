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
	 * block checkout alike; paying an existing order (the pay-for-order page, the Store API `checkout/{id}` route)
	 * answers with that order.
	 *
	 * @internal
	 *
	 * @since 2.1.43
	 */
	final class Foreign_Currency_Payments {
		/**
		 * The order the Store API request being dispatched pays, 0 outside such a request.
		 *
		 * @var int
		 */
		private static $store_api_order_id = 0;

		/**
		 * Runs a Store API payment of an existing order, and whatever it dispatches itself, knowing which order is
		 * being paid. Taken from the dispatched request, not the address, so a batched or internal request counts too.
		 *
		 * The callback is run here, on `rest_dispatch_request`, because only that lets a `finally` forget the order:
		 * an exception skips `rest_request_after_callbacks`, and the next request of the same process would pay it.
		 *
		 * @since 2.1.43
		 *
		 * @param mixed                $result  what an earlier filter dispatched; null to run the route.
		 * @param mixed                $request the dispatched REST request.
		 * @param string               $route   unused.
		 * @param array<string, mixed> $handler the matched route handler.
		 * @return mixed
		 */
		public static function dispatch_rest_request( $result, $request, $route, $handler ) {
			$order_id = self::store_api_order_id( $request );

			if ( null !== $result || ( 0 === $order_id && 0 === self::$store_api_order_id ) ) {
				return $result;
			}

			$outer_order_id           = self::$store_api_order_id;
			self::$store_api_order_id = $order_id;

			try {
				// Never null, or the server would run the callback a second time.
				return rest_ensure_response( call_user_func( $handler['callback'], $request ) );
			} finally {
				self::$store_api_order_id = $outer_order_id;
			}
		}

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
		 * @return \WC_Order|null the existing order this request pays, null while the cart is being checked out.
		 */
		private static function order_being_paid(): ?\WC_Order {
			return 0 === self::$store_api_order_id
				? self::pay_page_order()
				: self::order( self::$store_api_order_id );
		}

		/**
		 * The order of the pay-for-order page. The `order-pay` query var comes from the client, so it counts only where
		 * an existing order can be paid, with that order's key and outside a wc-ajax handler: those always work on the
		 * cart.
		 *
		 * @return \WC_Order|null
		 */
		private static function pay_page_order(): ?\WC_Order {

			if ( ! self::is_paying_by_address() || self::is_running_wc_ajax() ) {
				return null;
			}

			$order = self::order( absint( get_query_var( 'order-pay' ) ) );

			return null !== $order && hash_equals( (string) $order->get_order_key(), self::requested_order_key() ) ? $order : null;
		}

		/**
		 * The pay-for-order page, or the `wp` action, where WooCommerce takes the pay form from any address
		 * (`WC_Form_Handler::pay_action()`) and a cart is never checked out.
		 *
		 * @return bool
		 */
		private static function is_paying_by_address(): bool {

			if ( ! function_exists( 'is_checkout_pay_page' ) ) {
				return false;
			}

			return is_checkout_pay_page() || ( is_wc_endpoint_url( 'order-pay' ) && doing_action( 'wp' ) );
		}

		/**
		 * @return string the order key of the address, empty when it names none.
		 */
		private static function requested_order_key(): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared with the order key.
			$key = $_GET['key'] ?? '';

			return is_string( $key ) ? (string) wc_clean( wp_unslash( $key ) ) : '';
		}

		/**
		 * @return bool
		 */
		private static function is_running_wc_ajax(): bool {
			$action = (string) get_query_var( 'wc-ajax' );

			return '' !== $action && doing_action( 'wc_ajax_' . $action );
		}

		/**
		 * @param int $order_id order id.
		 * @return \WC_Order|null
		 */
		private static function order( int $order_id ): ?\WC_Order {
			$order = wc_get_order( $order_id );

			return $order instanceof \WC_Order ? $order : null;
		}

		/**
		 * @param mixed $request the dispatched REST request.
		 * @return int the order a Store API `checkout/{id}` request pays, 0 for any other request.
		 */
		private static function store_api_order_id( $request ): int {
			$route = $request instanceof \WP_REST_Request ? (string) $request->get_route() : '';

			return preg_match( '~^/wc/store(?:/v\d+)?/checkout/(\d+)~i', $route, $matches ) ? (int) $matches[1] : 0;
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
