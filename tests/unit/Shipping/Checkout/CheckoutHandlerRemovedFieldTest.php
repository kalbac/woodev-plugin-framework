<?php
/**
 * Tests for Checkout_Handler::inject() putting back an address field a field editor removed (#2181).
 *
 * @package Woodev\Tests\Unit\Shipping\Checkout
 */

namespace Woodev\Tests\Unit\Shipping\Checkout;

use Brain\Monkey\Functions;
use Woodev\Framework\Shipping\Checkout\{Checkout_Fields, Checkout_Handler, Field};
use Woodev\Tests\Unit\TestCase;

require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-field.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-fields.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-handler.php';

/**
 * Every test runs in its own process: stubbing `WC()` once would otherwise poison the tests that
 * rely on `function_exists( 'WC' )` being false.
 *
 * @covers \Woodev\Framework\Shipping\Checkout\Checkout_Handler::inject
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CheckoutHandlerRemovedFieldTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'WC' )->justReturn(
			(object) [
				'cart'      => null,
				'customer'  => null,
				'countries' => new class() {
					public function get_default_address_fields(): array {
						return [
							'city'  => [
								'label'    => 'Town / City',
								'class'    => [ 'form-row-wide', 'address-field' ],
								'required' => true,
								'priority' => 70,
							],
							'state' => [
								'type'     => 'state',
								'label'    => 'State / County',
								'class'    => [ 'form-row-wide', 'address-field' ],
								'validate' => [ 'state' ],
								'required' => true,
								'priority' => 80,
							],
						];
					}
				},
			]
		);
	}

	public function test_a_removed_city_comes_back_with_the_stock_priority_and_markup(): void {
		$out = $this->inject( Field::create( 'billing_city' )->set_section( 'billing' ), [ 'billing' => [] ] );

		$city = $out['billing']['billing_city'];
		$this->assertSame( 70, $city['priority'] );
		$this->assertSame( [ 'form-row-wide', 'address-field' ], $city['class'] );
		$this->assertSame( 'Town / City', $city['label'] );
	}

	public function test_a_removed_state_comes_back_in_the_shipping_section_with_its_country_field(): void {
		$out = $this->inject(
			Field::create( 'shipping_state' )->set_type( 'select' )->set_section( 'shipping' ),
			[ 'shipping' => [] ]
		);

		$state = $out['shipping']['shipping_state'];
		$this->assertSame( 80, $state['priority'] );
		$this->assertSame( 'shipping_country', $state['country_field'] );
		$this->assertSame( [ 'state' ], $state['validate'] );
		$this->assertSame( 'select', $state['type'] );
	}

	public function test_putting_a_field_back_does_not_make_it_required(): void {
		$out = $this->inject( Field::create( 'billing_state' )->set_section( 'billing' ), [ 'billing' => [] ] );

		$this->assertArrayNotHasKey( 'required', $out['billing']['billing_state'] );
	}

	public function test_the_descriptor_still_makes_a_restored_field_required(): void {
		$out = $this->inject(
			Field::create( 'billing_city' )->set_section( 'billing' )->set_required( true ),
			[ 'billing' => [] ]
		);

		$this->assertTrue( $out['billing']['billing_city']['required'] );
	}

	public function test_a_field_that_is_still_on_the_checkout_keeps_its_own_args(): void {
		$out = $this->inject(
			Field::create( 'billing_city' )->set_section( 'billing' ),
			[ 'billing' => [ 'billing_city' => [ 'priority' => 15 ] ] ]
		);

		$this->assertSame( 15, $out['billing']['billing_city']['priority'] );
		$this->assertArrayNotHasKey( 'class', $out['billing']['billing_city'] );
	}

	public function test_a_plugin_field_gets_no_stock_args(): void {
		$out = $this->inject( Field::create( 'billing_carrier_note' )->set_section( 'billing' ), [ 'billing' => [] ] );

		$this->assertArrayNotHasKey( 'priority', $out['billing']['billing_carrier_note'] );
	}

	/**
	 * @param array<string, array<string, mixed>> $checkout_fields
	 *
	 * @return array<string, mixed>
	 */
	private function inject( Field $field, array $checkout_fields ): array {
		$handler = new class( Checkout_Fields::from_array( [ $field->to_array() ] ), 'carrier' ) extends Checkout_Handler {
			protected function current_country(): string {
				return 'RU';
			}
		};

		return $handler->inject( $checkout_fields );
	}
}
