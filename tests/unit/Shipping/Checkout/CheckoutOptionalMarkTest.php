<?php
/**
 * A field the framework requires does not keep a field editor's «optional» mark (issue #2182).
 *
 * Checkout Field Editor 2.2.2 tags a field the merchant made optional with `thwcfd-optional`,
 * and its checkout script shows every such row as «(optional)».
 *
 * @package Woodev\Tests\Unit\Shipping\Checkout
 */

namespace Woodev\Tests\Unit\Shipping\Checkout;

use Brain\Monkey\Functions;
use Woodev\Framework\Shipping\Checkout\{Checkout_Field_Policy, Checkout_Fields, Checkout_Handler, Field};
use Woodev\Tests\Unit\TestCase;

require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-field.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-fields.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-handler.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-field-policy.php';

/**
 * @covers \Woodev\Framework\Shipping\Checkout\Checkout_Field_Policy
 * @covers \Woodev\Framework\Shipping\Checkout\Checkout_Handler::inject
 */
final class CheckoutOptionalMarkTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'apply_filters' )->returnArg( 2 );
	}

	public function test_restoring_a_relaxed_city_drops_the_optional_mark(): void {
		$fields = [
			'billing'  => [ 'billing_city' => $this->editor_optional_field() ],
			'shipping' => [ 'shipping_city' => $this->editor_optional_field() ],
		];

		$out = ( new Checkout_Field_Policy() )->restore_invariants( $fields, [] );

		foreach ( [ 'billing', 'shipping' ] as $section ) {
			$city = $out[ $section ][ $section . '_city' ];

			$this->assertTrue( $city['required'] );
			$this->assertSame( [ 'form-row-wide', 'thwcfd-field-wrapper' ], $city['class'] );
		}
	}

	public function test_restoring_a_removed_city_drops_a_mark_carried_by_the_default_template(): void {
		$out = ( new Checkout_Field_Policy() )->restore_invariants( [ 'billing' => [] ], [ 'city' => $this->editor_optional_field() ] );

		$this->assertSame( [ 'form-row-wide', 'thwcfd-field-wrapper' ], $out['billing']['billing_city']['class'] );
	}

	public function test_inject_drops_the_optional_mark_from_a_field_it_requires(): void {
		$city = $this->inject_city( true );

		$this->assertTrue( $city['required'] );
		$this->assertSame( [ 'form-row-wide', 'thwcfd-field-wrapper' ], $city['class'] );
	}

	public function test_inject_keeps_the_optional_mark_on_a_field_it_does_not_require(): void {
		$city = $this->inject_city( false );

		$this->assertFalse( $city['required'] );
		$this->assertSame( $this->editor_optional_field()['class'], $city['class'] );
	}

	public function test_require_field_does_not_add_a_class_list_to_a_field_without_one(): void {
		$this->assertSame( [ 'required' => true ], Checkout_Field_Policy::require_field( [] ) );
	}

	/**
	 * @return array<string, mixed> a field as the editor leaves it when the merchant made it optional.
	 */
	private function editor_optional_field(): array {
		return [
			'required' => false,
			'class'    => [ 'form-row-wide', 'thwcfd-optional', 'thwcfd-field-wrapper' ],
		];
	}

	/**
	 * @param bool $required whether the carrier's descriptor requires the city.
	 *
	 * @return array<string, mixed> the injected `billing_city` args.
	 */
	private function inject_city( bool $required ): array {
		$field   = Field::create( 'billing_city' )->set_section( 'billing' )->set_required( $required );
		$handler = new class( Checkout_Fields::from_array( [ $field->to_array() ] ), 'carrier' ) extends Checkout_Handler {
			protected function current_country(): string {
				return 'RU';
			}
		};

		return $handler->inject( [ 'billing' => [ 'billing_city' => $this->editor_optional_field() ] ] )['billing']['billing_city'];
	}
}
