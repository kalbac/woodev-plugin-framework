<?php
/**
 * Tests for the method a classic checkout submit is validated against (#1825).
 *
 * WooCommerce builds the order's shipping line from the session after it has recalculated the
 * rates for the posted address, so that final choice — not the post — decides whether a point
 * is required.
 *
 * @package Woodev\Tests\Unit\Shipping\Checkout
 */

namespace Woodev\Tests\Unit\Shipping\Checkout;

use Brain\Monkey\Functions;
use Woodev\Framework\Shipping\Checkout\{Checkout_Fields, Checkout_Handler, Field};
use Woodev\Tests\Unit\TestCase;

require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-field.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-fields.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-condition.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-config.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-handler.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/pickup/class-address-target.php';

/**
 * @covers \Woodev\Framework\Shipping\Checkout\Checkout_Handler::placed_method_id
 * @covers \Woodev\Framework\Shipping\Checkout\Checkout_Handler::handle_checkout_process
 *
 * Each test runs in its own process: stubbing `WC()` defines it for good, and other tests rely
 * on it staying undefined.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CheckoutHandlerPlacedMethodTest extends TestCase {

	/**
	 * Stubs the WordPress and WooCommerce functions the checkout validation reaches.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wc_clean' )->alias( static fn( $value ) => is_string( $value ) ? trim( $value ) : $value );
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wc_ship_to_billing_address_only' )->justReturn( false );
		Functions\when( 'get_option' )->justReturn( 'shipping' );
		Functions\when( 'is_checkout_pay_page' )->justReturn( false );
		$_POST = [];
	}

	/**
	 * Clears the superglobal the tests post into.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_POST = [];
		parent::tearDown();
	}

	/**
	 * Stubs `WC()` with a session holding `$chosen` and a cart.
	 *
	 * @param array<int, mixed> $chosen         the session's `chosen_shipping_methods`.
	 * @param bool              $needs_shipping whether the cart has anything to ship.
	 *
	 * @return void
	 */
	private function stub_wc( array $chosen, bool $needs_shipping = true ): void {
		$session = new class( $chosen ) {
			private array $chosen;

			public function __construct( array $chosen ) {
				$this->chosen = $chosen;
			}

			public function get( $key, $default = null ) {
				return 'chosen_shipping_methods' === $key ? $this->chosen : $default;
			}
		};

		$cart = new class( $needs_shipping ) {
			private bool $needs_shipping;

			public function __construct( bool $needs_shipping ) {
				$this->needs_shipping = $needs_shipping;
			}

			public function needs_shipping(): bool {
				return $this->needs_shipping;
			}
		};

		Functions\when( 'WC' )->justReturn(
			(object) [
				'session' => $session,
				'cart'    => $cart,
			]
		);
	}

	/**
	 * Runs the submit validation of a handler whose pickup slot the carrier's pickup method requires.
	 *
	 * @return void
	 */
	private function submit(): void {
		$handler = new Checkout_Handler(
			Checkout_Fields::from_array( [ Field::create( 'carrier_pvz' )->set_type( 'hidden' )->mark_pickup_slot()->to_array() ] ),
			'carrier'
		);
		$handler->set_requires_pickup_methods( [ 'carrier_pickup' ] );
		$handler->handle_checkout_process();
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function posts_that_do_not_decide(): array {
		return [
			'the posted method, kept'     => [ [ 'shipping_method' => [ 'carrier_pickup:7' ] ] ],
			'no shipping_method key'      => [ [] ],
			'empty value'                 => [ [ 'shipping_method' => [ '' ] ] ],
			'a rate that is not listed'   => [ [ 'shipping_method' => [ 'carrier_courier:999' ] ] ],
			'a courier the city has lost' => [ [ 'shipping_method' => [ 'carrier_courier:8' ] ] ],
		];
	}

	/**
	 * A submit whose final choice is a pickup method is refused without a point, whatever it posted.
	 *
	 * @dataProvider posts_that_do_not_decide
	 *
	 * @param array<string, mixed> $post the submitted data.
	 *
	 * @return void
	 */
	public function test_a_final_pickup_choice_requires_a_point( array $post ): void {
		$this->stub_wc( [ 'carrier_pickup:7' ] );
		$_POST = $post;
		Functions\expect( 'wc_add_notice' )->once();

		$this->submit();
	}

	/**
	 * A final choice that is not a pickup method asks for no point, even when the post named one.
	 *
	 * @return void
	 */
	public function test_a_final_courier_choice_asks_for_no_point(): void {
		$this->stub_wc( [ 'carrier_courier:8' ] );
		$_POST = [ 'shipping_method' => [ 'carrier_pickup:7' ] ];
		Functions\expect( 'wc_add_notice' )->never();

		$this->submit();
	}

	/**
	 * A virtual cart gets no shipping line, so a leftover session choice demands nothing.
	 *
	 * @return void
	 */
	public function test_a_cart_with_nothing_to_ship_ignores_the_session_choice(): void {
		$this->stub_wc( [ 'carrier_pickup:7' ], false );
		Functions\expect( 'wc_add_notice' )->never();

		$this->submit();
	}
}
