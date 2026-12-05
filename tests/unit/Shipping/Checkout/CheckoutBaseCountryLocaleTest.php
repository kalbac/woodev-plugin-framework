<?php
/**
 * Unit tests for what `Checkout_Field_Policy::filter_country_locale()` does to the shop base country
 * to a settlement field a field editor hid (#2180), and to a region and postcode it hid for
 * buyers outside the base country (#2218).
 *
 * `WC_Countries::get_country_locale()` copies `locale['default']` into the base country only when that
 * country has no entry yet. The policy runs before that copy, so an entry it creates has to start from
 * the same default, or whatever another plugin put there is lost.
 *
 * @package Woodev\Tests\Unit\Shipping\Checkout
 */

namespace Woodev\Tests\Unit\Shipping\Checkout;

use Brain\Monkey\Functions;
use Woodev\Framework\Shipping\Checkout\Checkout_Field_Policy;
use Woodev\Tests\Unit\TestCase;

require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-config.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-field-policy.php';

/**
 * @covers \Woodev\Framework\Shipping\Checkout\Checkout_Field_Policy::filter_country_locale
 * @covers \Woodev\Framework\Shipping\Checkout\Checkout_Field_Policy::locale_contribution
 */
final class CheckoutBaseCountryLocaleTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Checkout_Field_Policy::reset_for_tests();
	}

	protected function tearDown(): void {
		Checkout_Field_Policy::reset_for_tests();
		parent::tearDown();
	}

	/**
	 * A shop based in RU. `woocommerce_get_country_locale_default` plays a field editor that hid
	 * state, city and postcode and made them optional.
	 *
	 * @param string[] $shipping_countries country codes the shop ships to.
	 * @param bool     $required           whether the editor left the hidden fields required.
	 */
	private function stub_shop( array $shipping_countries, bool $required = false ): void {
		Functions\when( 'WC' )->justReturn(
			(object) [
				'customer'  => null,
				'cart'      => null,
				'countries' => new class( $shipping_countries ) {
					private array $shipping_countries;

					public function __construct( array $shipping_countries ) {
						$this->shipping_countries = $shipping_countries;
					}

					public function get_base_country(): string {
						return 'RU';
					}

					public function get_shipping_countries(): array {
						return array_fill_keys( $this->shipping_countries, 'name' );
					}

					public function get_default_address_fields(): array {
						return [
							'state'    => [ 'required' => true ],
							'city'     => [ 'required' => true ],
							'postcode' => [ 'required' => true ],
						];
					}
				},
			]
		);
		Functions\when( 'apply_filters' )->alias(
			static function ( string $tag, $value = null ) use ( $required ) {
				if ( 'woocommerce_get_country_locale_default' === $tag ) {
					foreach ( [ 'state', 'city', 'postcode' ] as $field ) {
						$value[ $field ] = [
							'label'    => 'editor label',
							'hidden'   => true,
							'required' => $required,
						];
					}
				}

				return $value;
			}
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_base_country_without_an_entry_starts_from_the_default_locale(): void {
		$this->stub_shop( [ 'RU', 'KZ' ] );

		$out = Checkout_Field_Policy::instance()->filter_country_locale( [] );

		$this->assertTrue( $out['RU']['state']['hidden'] );
		$this->assertFalse( $out['RU']['state']['required'] );
		$this->assertSame( 'editor label', $out['RU']['state']['label'] );
		$this->assertArrayNotHasKey( 'label', $out['KZ']['state'], 'only the base country inherits the whole default locale' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_base_country_entry_that_already_exists_is_not_replaced(): void {
		$this->stub_shop( [ 'RU' ] );

		$out = Checkout_Field_Policy::instance()->filter_country_locale( [ 'RU' => [ 'state' => [ 'label' => 'Область' ] ] ] );

		$this->assertSame( 'Область', $out['RU']['state']['label'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_base_country_the_shop_does_not_ship_to_gets_no_entry(): void {
		$this->stub_shop( [ 'KZ' ] );

		$out = Checkout_Field_Policy::instance()->filter_country_locale( [] );

		$this->assertArrayNotHasKey( 'RU', $out );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_hidden_region_and_postcode_are_optional_in_every_shipping_country(): void {
		$this->stub_shop( [ 'RU', 'KZ', 'BY' ] );

		$out = Checkout_Field_Policy::instance()->filter_country_locale( [ 'BY' => [ 'state' => [ 'required' => true ] ] ] );

		foreach ( [ 'RU', 'KZ', 'BY' ] as $country ) {
			foreach ( [ 'state', 'postcode' ] as $field ) {
				$this->assertTrue( $out[ $country ][ $field ]['hidden'], "$country $field" );
				$this->assertFalse( $out[ $country ][ $field ]['required'], "$country $field" );
			}
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_country_that_shows_the_field_keeps_its_own_rules(): void {
		$this->stub_shop( [ 'RU', 'VN' ] );

		$postcode = [
			'hidden'   => false,
			'required' => false,
		];

		$out = Checkout_Field_Policy::instance()->filter_country_locale( [ 'VN' => [ 'postcode' => $postcode ] ] );

		$this->assertSame( $postcode, $out['VN']['postcode'] );
		$this->assertTrue( $out['VN']['state']['hidden'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_field_the_default_locale_still_requires_is_not_repeated(): void {
		$this->stub_shop( [ 'RU', 'KZ' ], true );

		$out = Checkout_Field_Policy::instance()->filter_country_locale( [] );

		$this->assertSame( [], $out['KZ']['state'] );
		$this->assertSame( [], $out['KZ']['postcode'] );
	}

	/**
	 * A required field nobody can see is an order nobody can place, so the settlement invariant
	 * shows the city again.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_hidden_city_is_shown_again_in_every_shipping_country(): void {
		$this->stub_shop( [ 'RU', 'KZ' ] );

		$out = Checkout_Field_Policy::instance()->filter_country_locale( [] );

		foreach ( [ 'RU', 'KZ' ] as $country ) {
			$this->assertTrue( $out[ $country ]['city']['required'] );
			$this->assertFalse( $out[ $country ]['city']['hidden'] );
		}
	}

	public function test_a_cart_with_nothing_to_ship_keeps_the_city_as_the_site_set_it(): void {
		$out = Checkout_Field_Policy::locale_contribution( [], [ 'RU' => [ 'city' => [ 'hidden' => true ] ] ], [ 'RU' ], false );

		$this->assertSame( [ 'hidden' => true ], $out['RU']['city'] );
	}
}
