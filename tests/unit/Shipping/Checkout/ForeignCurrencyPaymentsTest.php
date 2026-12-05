<?php
/**
 * Checkout does not offer payment on receipt for an order the export would refuse because of its currency (#2238).
 *
 * @package Woodev\Tests\Unit\Shipping\Checkout
 */

namespace Woodev\Tests\Unit\Shipping\Checkout;

use Brain\Monkey\Functions;
use Mockery;
use Woodev\Framework\Shipping\Checkout\Checkout_Handler;
use Woodev\Tests\Unit\TestCase;

require_once __DIR__ . '/CheckoutHandlerGatewayCoordinationTest.php';

/**
 * @covers \Woodev\Framework\Shipping\Checkout\Foreign_Currency_Payments
 * @covers \Woodev\Framework\Shipping\Order\Order_Currency::rate_method
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ForeignCurrencyPaymentsTest extends TestCase {

	private const GATEWAYS = [
		'cod'          => 'Cash on delivery',
		'card_on_door' => 'Card to the courier',
		'bacs'         => 'Bank transfer',
	];

	/** @var string the buyer's active currency; the shop stores RUB */
	private $buyer_currency = 'USD';

	/** @var string[] the session's chosen rate of every package */
	private $chosen = [ 'carrier_courier:3' ];

	/** @var bool */
	private $needs_shipping = true;

	/** @var array<string, mixed> what a site hooked to `woodev_shipping_available_payment_gateways` adds */
	private $added_by_site = [];

	/** @return void */
	protected function setUp(): void {
		parent::setUp();

		$_POST = [];

		Functions\when( 'wc_clean' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => 'woocommerce_currency' === $name ? 'RUB' : $fallback );
		Functions\when( 'get_woocommerce_currency' )->alias( fn() => $this->buyer_currency );
		Functions\when( 'WC' )->alias( fn() => $this->woocommerce() );
		Functions\when( 'apply_filters' )->alias(
			function ( $tag, $value = null ) {
				if ( 'woodev_shipping_insurance_cod_gateways' === $tag ) {
					return [ 'cod', 'card_on_door' ];
				}

				return 'woodev_shipping_available_payment_gateways' === $tag ? $value + $this->added_by_site : $value;
			}
		);
	}

	/** @return void */
	public function test_payment_on_receipt_is_not_offered_in_another_currency(): void {
		$this->assertSame( [ 'bacs' ], $this->offered() );
	}

	/** @return void */
	public function test_a_shop_currency_cart_keeps_every_gateway(): void {
		$this->buyer_currency = 'RUB';

		$this->assertSame( array_keys( self::GATEWAYS ), $this->offered() );
	}

	/** @return void */
	public function test_a_delivery_the_framework_does_not_export_keeps_every_gateway(): void {
		$this->chosen = [ 'flat_rate:1' ];

		$this->assertSame( array_keys( self::GATEWAYS ), $this->offered() );
	}

	/** @return void */
	public function test_a_framework_delivery_of_a_second_package_counts(): void {
		$this->chosen = [ 'flat_rate:1', 'carrier_courier:3' ];

		$this->assertSame( [ 'bacs' ], $this->offered() );
	}

	/** @return void */
	public function test_a_cart_with_nothing_to_ship_keeps_every_gateway(): void {
		$this->needs_shipping = false;

		$this->assertSame( array_keys( self::GATEWAYS ), $this->offered() );
	}

	/** @return void */
	public function test_a_site_filter_cannot_offer_payment_on_receipt_again(): void {
		$this->added_by_site = [ 'cod' => 'Cash on delivery' ];

		$this->assertSame( [ 'bacs' ], $this->offered( [ 'bacs' => 'Bank transfer' ] ) );
	}

	/** @return void */
	public function test_the_pay_page_of_a_foreign_order_answers_with_the_order(): void {
		$this->buyer_currency = 'RUB';
		$this->chosen         = [];
		$this->pay_page_of( 'USD' );

		$this->assertSame( [ 'bacs' ], $this->offered() );
	}

	/** @return void */
	public function test_the_pay_page_of_a_shop_currency_order_ignores_the_buyers_currency(): void {
		$this->pay_page_of( 'RUB' );

		$this->assertSame( array_keys( self::GATEWAYS ), $this->offered() );
	}

	/**
	 * @param array<string, string> $gateways what WooCommerce resolved.
	 * @return string[] gateway ids left after coordination.
	 */
	private function offered( array $gateways = self::GATEWAYS ): array {
		return array_keys( Checkout_Handler::apply_gateway_coordination( $gateways ) );
	}

	/**
	 * @param string $currency currency of the order on the pay-for-order screen.
	 * @return void
	 */
	private function pay_page_of( string $currency ): void {
		$line = Mockery::mock( 'WC_Order_Item_Shipping' );
		$line->shouldReceive( 'get_instance_id' )->andReturn( 0 );
		$line->shouldReceive( 'get_method_id' )->andReturn( 'carrier_courier' );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_currency' )->andReturn( $currency );
		$order->shouldReceive( 'get_shipping_methods' )->andReturn( [ $line ] );

		Functions\when( 'is_wc_endpoint_url' )->alias( static fn( $endpoint ) => 'order-pay' === $endpoint );
		Functions\when( 'get_query_var' )->justReturn( '15' );
		Functions\when( 'absint' )->alias( 'intval' );
		Functions\when( 'wc_get_order' )->justReturn( $order );
	}

	/** @return object `WC()` with one framework method, a session and a cart. */
	private function woocommerce(): object {
		$shipping = Mockery::mock();
		$shipping->shouldReceive( 'get_shipping_methods' )->andReturn(
			[ 'carrier_courier' => new Coordination_Fake_Shipping_Method( 'carrier_courier', false ) ]
		);

		$session = Mockery::mock();
		$session->shouldReceive( 'get' )->with( 'chosen_shipping_methods' )->andReturn( $this->chosen );

		// A real method: `cart_needs_shipping()` asks `method_exists()`.
		$cart = new class( $this->needs_shipping ) {
			private bool $needs;

			public function __construct( bool $needs ) {
				$this->needs = $needs;
			}

			public function needs_shipping(): bool {
				return $this->needs;
			}
		};

		$woocommerce          = Mockery::mock();
		$woocommerce->session = $session;
		$woocommerce->cart    = $cart;
		$woocommerce->shouldReceive( 'shipping' )->andReturn( $shipping );

		return $woocommerce;
	}
}
