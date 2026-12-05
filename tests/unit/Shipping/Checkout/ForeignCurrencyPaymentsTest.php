<?php
/**
 * Checkout does not offer payment on receipt for an order the export would refuse because of its currency (#2238).
 *
 * @package Woodev\Tests\Unit\Shipping\Checkout
 */

namespace Woodev\Tests\Unit\Shipping\Checkout;

use Brain\Monkey\Functions;
use Mockery;
use Woodev\Framework\Shipping\Checkout\{Checkout_Handler, Foreign_Currency_Payments};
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

	/** @var array<string, string> the request's query vars */
	private $query_vars = [];

	/** @return void */
	protected function setUp(): void {
		parent::setUp();

		$_POST = [];
		$_GET  = [];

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

	/** @return void */
	public function test_an_order_pay_query_outside_the_checkout_page_leaves_the_cart_check_on(): void {
		$this->pay_page_of( 'RUB' );
		Functions\when( 'is_checkout_pay_page' )->justReturn( false );

		$this->assertSame( [ 'bacs' ], $this->offered() );
	}

	/** @return void */
	public function test_an_order_pay_query_without_that_orders_key_leaves_the_cart_check_on(): void {
		$this->pay_page_of( 'RUB' );
		$_GET['key'] = 'wc_order_forged';

		$this->assertSame( [ 'bacs' ], $this->offered() );
	}

	/** @return void */
	public function test_a_cart_submit_over_wc_ajax_ignores_the_order_pay_query(): void {
		$this->pay_page_of( 'RUB' );
		$this->query_vars['wc-ajax'] = 'checkout';
		Functions\when( 'doing_action' )->alias( static fn( $hook ) => 'wc_ajax_checkout' === $hook );

		$this->assertSame( [ 'bacs' ], $this->offered() );
	}

	/** @return void */
	public function test_the_pay_form_posted_to_another_address_answers_with_the_order(): void {
		$this->buyer_currency = 'RUB';
		$this->chosen         = [];
		$this->pay_page_of( 'USD' );
		Functions\when( 'is_checkout_pay_page' )->justReturn( false );
		Functions\when( 'doing_action' )->alias( static fn( $hook ) => 'wp' === $hook );

		$this->assertSame( [ 'bacs' ], $this->offered() );
	}

	/** @return void */
	public function test_an_array_order_key_is_not_a_key(): void {
		$this->pay_page_of( 'RUB' );
		$_GET['key'] = [ 'forged' ];

		$this->assertSame( [ 'bacs' ], $this->offered() );
	}

	/** @return void */
	public function test_a_store_api_payment_of_a_foreign_order_answers_with_the_order_not_the_cart(): void {
		$this->buyer_currency = 'RUB';
		$this->chosen         = [];
		$this->existing_orders( [ 15 => 'USD' ] );

		$during = $this->dispatch( '/wc/store/v1/checkout/15', fn() => $this->offered() );

		$this->assertSame( [ 'bacs' ], $during );
		$this->assertSame( array_keys( self::GATEWAYS ), $this->offered(), 'the cart answers again afterwards' );
	}

	/** @return void */
	public function test_a_store_api_payment_of_a_shop_currency_order_ignores_a_foreign_cart(): void {
		$this->existing_orders( [ 15 => 'RUB' ] );

		$during = $this->dispatch( '/wc/store/v1/checkout/15', fn() => $this->offered() );

		$this->assertSame( array_keys( self::GATEWAYS ), $during );
	}

	/** @return void */
	public function test_an_order_payment_that_throws_does_not_leave_its_order_behind(): void {
		$this->existing_orders( [ 15 => 'RUB' ] );

		try {
			$this->dispatch(
				'/wc/store/v1/checkout/15',
				static function (): void {
					throw new \RuntimeException( 'a gateway hook failed' );
				}
			);
			$this->fail( 'the exception must reach the caller' );
		} catch ( \RuntimeException $exception ) {
			$next = $this->dispatch( '/wc/store/v1/checkout', fn() => $this->offered() );
		}

		$this->assertNull( $next, 'the cart checkout is dispatched by the server, not here' );
		$this->assertSame( [ 'bacs' ], $this->offered(), 'the foreign cart answers for itself' );
	}

	/** @return void */
	public function test_requests_nested_in_an_order_payment_do_not_change_which_order_it_pays(): void {
		$this->buyer_currency = 'RUB';
		$this->existing_orders(
			[
				15 => 'USD',
				16 => 'RUB',
			]
		);

		$seen = $this->dispatch(
			'/wc/store/v1/checkout/15',
			fn() => [
				'cart'        => $this->dispatch( '/wc/store/v1/checkout', fn() => $this->offered() ),
				'after cart'  => $this->offered(),
				'order'       => $this->dispatch( '/wc/store/v1/checkout/16', fn() => $this->offered() ),
				'after order' => $this->offered(),
			]
		);

		$this->assertSame(
			[
				'cart'        => array_keys( self::GATEWAYS ),
				'after cart'  => [ 'bacs' ],
				'order'       => array_keys( self::GATEWAYS ),
				'after order' => [ 'bacs' ],
			],
			$seen
		);
	}

	/** @return void */
	public function test_a_request_another_filter_dispatched_is_left_alone(): void {
		$request = $this->rest_request( '/wc/store/v1/checkout/15' );
		$handler = [
			'callback' => function (): void {
				$this->fail( 'the route must not run twice' );
			},
		];

		$this->assertSame( 'done', Foreign_Currency_Payments::dispatch_rest_request( 'done', $request, '', $handler ) );
	}

	/** @return void */
	public function test_the_store_api_cart_checkout_still_answers_with_the_cart(): void {
		$this->assertNull( $this->dispatch( '/wc/store/v1/checkout', fn() => 'run here' ) );
		$this->assertSame( [ 'bacs' ], $this->offered() );
	}

	/**
	 * Dispatches a REST request the way `WP_REST_Server` does: the filter first, which may run the route itself.
	 *
	 * @param string   $route    REST route.
	 * @param callable $callback the route.
	 * @return mixed what the filter answered; null when it left the route to the server.
	 */
	private function dispatch( string $route, callable $callback ) {
		Functions\when( 'rest_ensure_response' )->returnArg();

		return Foreign_Currency_Payments::dispatch_rest_request( null, $this->rest_request( $route ), $route, [ 'callback' => $callback ] );
	}

	/**
	 * @param array<string, string> $gateways what WooCommerce resolved.
	 * @return string[] gateway ids left after coordination.
	 */
	private function offered( array $gateways = self::GATEWAYS ): array {
		return array_keys( Checkout_Handler::apply_gateway_coordination( $gateways ) );
	}

	/**
	 * @param string $currency currency of the order on the pay-for-order page, opened with its key.
	 * @return void
	 */
	private function pay_page_of( string $currency ): void {
		$this->existing_orders( [ 15 => $currency ] );
		$this->query_vars = [ 'order-pay' => '15' ];
		$_GET['key']      = 'wc_order_key';

		Functions\when( 'is_wc_endpoint_url' )->alias( static fn( $endpoint ) => 'order-pay' === $endpoint );
		Functions\when( 'is_checkout_pay_page' )->justReturn( true );
		Functions\when( 'get_query_var' )->alias( fn( $name ) => $this->query_vars[ $name ] ?? '' );
		Functions\when( 'absint' )->alias( 'intval' );
	}

	/**
	 * @param array<int, string> $currencies currency of every existing order, each delivered by the framework method.
	 * @return void
	 */
	private function existing_orders( array $currencies ): void {
		$line = Mockery::mock( 'WC_Order_Item_Shipping' );
		$line->shouldReceive( 'get_instance_id' )->andReturn( 0 );
		$line->shouldReceive( 'get_method_id' )->andReturn( 'carrier_courier' );

		$orders = [];

		foreach ( $currencies as $id => $currency ) {
			$orders[ $id ] = Mockery::mock( 'WC_Order' );
			$orders[ $id ]->shouldReceive( 'get_currency' )->andReturn( $currency );
			$orders[ $id ]->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_key' );
			$orders[ $id ]->shouldReceive( 'get_shipping_methods' )->andReturn( [ $line ] );
		}

		Functions\when( 'wc_get_order' )->alias( static fn( $id ) => $orders[ $id ] ?? false );
	}

	/**
	 * @param string $route REST route.
	 * @return \Mockery\MockInterface&\WP_REST_Request
	 */
	private function rest_request( string $route ) {
		$request = Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_route' )->andReturn( $route );

		return $request;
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
