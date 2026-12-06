<?php
/**
 * Verifies #2270: get_payment_currency() on the order-pay page of an order that
 * does not exist (deleted order, stale link from an old mail, a bot guessing
 * order numbers) no longer calls `get_currency()` on the `false` returned by
 * wc_get_order() — a fatal error that took the whole pay page down. The shop
 * currency is the fallback; an existing order still returns its own currency.
 *
 * The guarded path is `enqueue_scripts()` → `is_available()` →
 * `currency_is_accepted()` → `get_payment_currency()`; the test drives the
 * method directly through a testable subclass.
 *
 * @package Woodev\Tests\Unit
 */

namespace {

	if ( ! class_exists( 'WC_Payment_Gateway', false ) ) {
		/**
		 * Minimal WooCommerce gateway base for the gateway test double.
		 */
		class WC_Payment_Gateway {}
	}

	require_once dirname( __DIR__, 2 ) . '/woodev/payment-gateway/class-payment-gateway.php';

	/**
	 * Exposes get_payment_currency() under test with inert collaborators.
	 */
	class Woodev_Testable_Payment_Gateway_Pay_Currency extends \Woodev_Payment_Gateway {

		/**
		 * Skips the real constructor (settings/hooks bootstrap); this test only
		 * needs the currency resolution.
		 *
		 * @since 2.0.2
		 */
		public function __construct() {}

		/**
		 * @return array
		 * @since 2.0.2
		 */
		protected function get_method_form_fields(): array {
			return [];
		}

		/**
		 * @return string
		 * @since 2.0.2
		 */
		public function get_method_title() {
			return 'Test Gateway';
		}

		/**
		 * Public seam for the protected method under test.
		 *
		 * @return string
		 * @since 2.0.2
		 */
		public function payment_currency_public() {
			return $this->get_payment_currency();
		}
	}
}

namespace Woodev\Tests\Unit {

	use Brain\Monkey\Functions;

	/**
	 * @covers \Woodev_Payment_Gateway::get_payment_currency
	 */
	final class PaymentGatewayPayPageCurrencyTest extends TestCase {

		/**
		 * @return void
		 */
		protected function setUp(): void {
			parent::setUp();

			// The pay page URL carries the order number in the `order-pay` query var.
			global $wp;
			$wp = (object) [ 'query_vars' => [ 'order-pay' => '999999' ] ];

			Functions\when( 'get_woocommerce_currency' )->justReturn( 'RUB' );
		}

		/**
		 * An order that exists keeps driving the currency: the pay page of order
		 * #100 priced in USD must be checked against USD, not the shop default.
		 *
		 * @return void
		 */
		public function test_existing_order_keeps_its_own_currency(): void {
			$order = \Mockery::mock();
			$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );

			Functions\when( 'wc_get_order' )->justReturn( $order );

			$gateway = new \Woodev_Testable_Payment_Gateway_Pay_Currency();

			$this->assertSame( 'USD', $gateway->payment_currency_public(), 'an existing order must still pay in its own currency' );
		}

		/**
		 * #2270: the query var names an order that is not there (deleted order, stale
		 * link) — wc_get_order() answers false and `false->get_currency()` used to be
		 * a fatal error on the pay page. The shop currency is the fallback.
		 *
		 * @return void
		 */
		public function test_missing_order_falls_back_to_the_shop_currency(): void {
			Functions\when( 'wc_get_order' )->justReturn( false );

			$gateway = new \Woodev_Testable_Payment_Gateway_Pay_Currency();

			$this->assertSame( 'RUB', $gateway->payment_currency_public(), 'a pay page for a missing order must fall back to the shop currency instead of fataling' );
		}
	}
}
