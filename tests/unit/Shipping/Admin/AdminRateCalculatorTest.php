<?php
/**
 * {@see Admin_Rate_Calculator} — rates for a package the admin order wizard built by hand
 * (#965, spec D2).
 *
 * The zone lookup is WooCommerce's (`WC_Shipping_Zones`), so it is stood in for by overriding
 * {@see Admin_Rate_Calculator::resolve_methods()}; everything else — the package, the state code,
 * the per-provider grouping, the rate shape — runs for real.
 *
 * @package Woodev\Tests\Unit\Shipping\Admin
 */

namespace {

	if ( ! class_exists( 'WC_Shipping_Method', false ) ) {
		/**
		 * Minimal WooCommerce shipping method base — `Shipping_Method` extends it, see
		 * ShippingMethodFilterReturnGuardsTest for why it is declared this way.
		 */
		class WC_Shipping_Method {

			/** @var string */
			public $id;

			/** @var array */
			public array $supports = [];

			/** @var array */
			public $instance_form_fields = [];

			/** @var array */
			public $settings = [];

			/** @var string */
			public $title = '';

			/**
			 * @param string $feature feature flag.
			 * @return bool
			 */
			public function supports( $feature ) {
				return in_array( $feature, $this->supports, true );
			}

			/**
			 * @param string $key     option key.
			 * @param mixed  $default fallback.
			 * @return mixed
			 */
			public function get_option( $key, $default = null ) {
				return $this->settings[ $key ] ?? $default;
			}

			/** @return string */
			public function get_title() {
				return $this->title;
			}
		}
	}

	if ( ! class_exists( 'WC_Shipping_Rate', false ) ) {
		/**
		 * The slice of `WC_Shipping_Rate` the calculator reads.
		 */
		class WC_Shipping_Rate {

			/** @var array<string, mixed> */
			private array $data;

			/**
			 * @param array<string, mixed> $data rate fields.
			 */
			public function __construct( array $data ) {
				$this->data = $data;
			}

			/** @return string */
			public function get_id() {
				return $this->data['id'];
			}

			/** @return string */
			public function get_method_id() {
				return $this->data['method_id'];
			}

			/** @return int */
			public function get_instance_id() {
				return $this->data['instance_id'];
			}

			/** @return string */
			public function get_label() {
				return $this->data['label'];
			}

			/** @return string */
			public function get_cost() {
				return $this->data['cost'];
			}

			/** @return array */
			public function get_meta_data() {
				return $this->data['meta'] ?? [];
			}

			/** @return string */
			public function get_delivery_time() {
				return $this->data['delivery_time'] ?? '';
			}

			/** @return string */
			public function get_description() {
				return $this->data['description'] ?? '';
			}
		}
	}
}

namespace Woodev\Tests\Unit\Shipping\Admin {

	use Brain\Monkey\Functions;
	use Mockery;
	use Woodev\Framework\Shipping\Admin\Orders\Admin_Rate_Calculator;
	use Woodev\Framework\Shipping\Admin\Orders\Orders_Provider;
	use Woodev\Framework\Shipping\Admin\Orders\Orders_Registry;
	use Woodev\Framework\Shipping\Fee_Payments;
	use Woodev\Framework\Shipping\Location\Location_Record;
	use Woodev\Framework\Shipping\Location\Location_Service;
	use Woodev\Framework\Shipping\Pickup\Pickup_Handler;
	use Woodev\Framework\Shipping\Order_Amount;
	use Woodev\Framework\Shipping\Shipping_Method;
	use Woodev\Framework\Shipping\Shipping_Plugin;
	use Woodev\Tests\Unit\TestCase;

	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/class-locality-key.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/class-location-record.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/class-shipping-method.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/class-fee-payments.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/class-shipping-rate.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/class-order-amount.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/admin/orders/class-orders-provider.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/pickup/class-constraint-checker.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/admin/orders/class-admin-rate-calculator.php';

	/**
	 * Calculator with the WooCommerce zone lookup replaced by fixed answers.
	 */
	final class Admin_Rate_Calculator_With_Fixed_Zone extends Admin_Rate_Calculator {

		/** @var array<int, Shipping_Method> */
		public array $zone_methods = [];

		/** @var array<string, mixed>|null the package the zone lookup was asked about. */
		public ?array $zone_asked_about = null;

		/** @var array<string, array<string, string>> what `WC()->countries->get_states()` answers per country. */
		public array $states = [];

		/**
		 * @param string $country country code.
		 * @return array<string, string>
		 */
		protected function get_country_states( string $country ): array {
			return $this->states[ $country ] ?? [];
		}

		/**
		 * @param string $postcode postcode as typed.
		 * @param string $country  country code.
		 * @return string
		 */
		protected function format_postcode( string $postcode, string $country ): string {
			return strtoupper( str_replace( ' ', '', $postcode ) );
		}

		/**
		 * @param array<string, mixed> $package WooCommerce package.
		 * @return array{0: object, 1: Shipping_Method[]}
		 */
		protected function resolve_methods( array $package ): array {
			$this->zone_asked_about = $package;

			$zone = Mockery::mock( '\WC_Shipping_Zone' );
			$zone->shouldReceive( 'get_id' )->andReturn( 1 );
			$zone->shouldReceive( 'get_zone_name' )->andReturn( 'Russia' );

			return [ $zone, $this->zone_methods ];
		}
	}

	/**
	 * @coversDefaultClass \Woodev\Framework\Shipping\Admin\Orders\Admin_Rate_Calculator
	 */
	final class AdminRateCalculatorTest extends TestCase {

		/** @var array<string, array<string, string>> what `WC()->countries->get_states()` answers per country. */
		private array $states = [];

		/** @return void */
		protected function setUp(): void {
			parent::setUp();

			// The Settings API handler behind a carrier's order fields (D7) merges its arguments with this.
			Functions\when( 'wp_parse_args' )->alias(
				static function ( $args, $defaults = [] ) {
					return array_merge( (array) $defaults, (array) $args );
				}
			);

			Functions\when( 'wc_sanitize_phone_number' )->alias(
				static function ( string $phone ): string {
					return (string) preg_replace( '/[^\d+]/', '', $phone );
				}
			);

			$this->states = [
				'RU' => [
					'МОСКВА'          => 'Москва',
					'САНКТ-ПЕТЕРБУРГ' => 'Санкт-Петербург',
				],
				'US' => [
					'CA' => 'California',
					'NY' => 'New York',
				],
				'KZ' => [],
			];
		}

		/** @return Admin_Rate_Calculator_With_Fixed_Zone */
		private function calculator( Orders_Provider ...$providers ): Admin_Rate_Calculator_With_Fixed_Zone {
			$registry = Mockery::mock( Orders_Registry::class );
			$registry->shouldReceive( 'get_providers' )->andReturn( $providers );

			$calculator         = new Admin_Rate_Calculator_With_Fixed_Zone( $registry );
			$calculator->states = $this->states;

			return $calculator;
		}

		/**
		 * @param string   $id         provider id.
		 * @param string[] $method_ids the provider's WooCommerce method ids.
		 * @return Orders_Provider
		 */
		private function provider( string $id, array $method_ids ): Orders_Provider {
			return Orders_Provider::create( $id, strtoupper( $id ) . ' label', '_' . $id . '_marker', $method_ids );
		}

		/**
		 * @param string                        $id    method id.
		 * @param bool                          $pickup whether it is a pickup method.
		 * @param array<int, \WC_Shipping_Rate> $rates what the seam answers.
		 * @return Shipping_Method&\Mockery\MockInterface
		 */
		private function method( string $id, bool $pickup, array $rates ) {
			$method     = Mockery::mock( Shipping_Method::class );
			$method->id = $id;
			$method->shouldReceive( 'is_pickup_shipping' )->andReturn( $pickup );
			$method->shouldReceive( 'get_admin_hidden_reason' )->andReturn( null );
			$method->shouldReceive( 'get_admin_rates_for_package' )->andReturnUsing(
				static function () use ( $rates ) {
					$keyed = [];

					foreach ( $rates as $rate ) {
						$keyed[ $rate->get_id() ] = $rate;
					}

					return $keyed;
				}
			);

			return $method;
		}

		/**
		 * @param array<string, mixed> $overrides fields to override.
		 * @return \WC_Shipping_Rate
		 */
		private function rate( array $overrides = [] ): \WC_Shipping_Rate {
			return new \WC_Shipping_Rate(
				array_merge(
					[
						'id'          => 'test_shipping:3',
						'method_id'   => 'test_shipping',
						'instance_id' => 3,
						'label'       => 'Курьер',
						'cost'        => '250.50',
					],
					$overrides
				)
			);
		}

		/**
		 * @param float $price       the product's own price.
		 * @param bool  $shippable   whether it needs shipping.
		 * @param int   $id          product id.
		 * @param int   $parent_id   parent id (variations).
		 * @param string $weight     the product's weight in the store's unit ('' = none set).
		 * @return \WC_Product&\Mockery\MockInterface
		 */
		private function product( float $price = 100.0, bool $shippable = true, int $id = 12, int $parent_id = 0, string $weight = '' ) {
			$product = Mockery::mock( $parent_id > 0 ? '\WC_Product_Variation' : '\WC_Product' );
			$product->shouldReceive( 'needs_shipping' )->andReturn( $shippable );
			$product->shouldReceive( 'get_price' )->andReturn( (string) $price );
			$product->shouldReceive( 'get_id' )->andReturn( $id );
			$product->shouldReceive( 'get_parent_id' )->andReturn( $parent_id );
			$product->shouldReceive( 'get_weight' )->andReturn( $weight );
			$product->shouldReceive( 'get_variation_attributes' )->andReturn( [ 'attribute_pa_color' => 'red' ] );

			return $product;
		}

		/**
		 * @return Location_Record
		 */
		private function moscow_region_record(): Location_Record {
			return Location_Record::from_array(
				[
					'key'         => 'test:region:moscow',
					'provider_id' => 'test',
					'level'       => Location_Record::LEVEL_REGION,
					'country'     => 'ru',
					'region'      => [
						'name' => 'Москва',
						'type' => 'г',
					],
					'postcode'    => '101000',
					'label'       => 'Москва',
				]
			);
		}

		/* ------------------------------------------------------------------ *
		 * State code (spec D2 «Mine 1b»)
		 * ------------------------------------------------------------------ */

		/**
		 * @covers ::resolve_state_code
		 *
		 * @return void
		 */
		public function test_a_state_label_maps_to_the_woocommerce_code(): void {
			$this->assertSame( 'МОСКВА', $this->calculator()->resolve_state_code( 'RU', 'Москва' ) );
			$this->assertSame( 'МОСКВА', $this->calculator()->resolve_state_code( 'RU', 'москва' ), 'case-insensitive' );
			$this->assertSame( 'CA', $this->calculator()->resolve_state_code( 'US', 'California' ) );
		}

		/**
		 * @covers ::resolve_state_code
		 *
		 * @return void
		 */
		public function test_a_code_the_country_knows_is_kept(): void {
			$this->assertSame( 'МОСКВА', $this->calculator()->resolve_state_code( 'RU', 'МОСКВА' ) );
			$this->assertSame( 'NY', $this->calculator()->resolve_state_code( 'US', 'ny' ), 'a code is matched case-insensitively too' );
		}

		/**
		 * A code WooCommerce's checkout would refuse must not become a made-up zone match.
		 *
		 * @covers ::resolve_state_code
		 *
		 * @return void
		 */
		public function test_an_unknown_state_in_a_country_with_a_list_yields_empty(): void {
			$this->assertSame( '', $this->calculator()->resolve_state_code( 'RU', 'MOW' ) );
		}

		/**
		 * @covers ::resolve_state_code
		 *
		 * @return void
		 */
		public function test_a_country_without_a_state_list_takes_the_value_as_typed(): void {
			$this->assertSame( 'Алматы', $this->calculator()->resolve_state_code( 'KZ', 'Алматы' ) );
			$this->assertSame( 'Somewhere', $this->calculator()->resolve_state_code( 'ZZ', 'Somewhere' ), 'unknown country: no list at all' );
		}

		/**
		 * @covers ::resolve_state_code
		 *
		 * @return void
		 */
		public function test_an_empty_state_stays_empty(): void {
			$this->assertSame( '', $this->calculator()->resolve_state_code( 'RU', '  ' ) );
		}

		/* ------------------------------------------------------------------ *
		 * Destination
		 * ------------------------------------------------------------------ */

		/**
		 * @covers ::normalize_destination
		 *
		 * @return void
		 */
		public function test_the_record_fills_what_the_manager_did_not_type(): void {
			$destination = $this->calculator()->normalize_destination( [ 'address' => 'ул Тверская 1' ], $this->moscow_region_record() );

			$this->assertSame(
				[
					'country'   => 'RU',
					'state'     => 'МОСКВА',
					'postcode'  => '101000',
					'city'      => '',
					'address'   => 'ул Тверская 1',
					'address_1' => 'ул Тверская 1',
					'address_2' => '',
				],
				$destination
			);
		}

		/**
		 * @covers ::normalize_destination
		 *
		 * @return void
		 */
		public function test_typed_fields_win_over_the_record_and_the_postcode_is_formatted(): void {
			$destination = $this->calculator()->normalize_destination(
				[
					'country'   => 'us',
					'state'     => 'California',
					'city'      => 'Los Angeles',
					'postcode'  => '90 001',
					'address_2' => 'apt 4',
				],
				$this->moscow_region_record()
			);

			$this->assertSame( 'US', $destination['country'] );
			$this->assertSame( 'CA', $destination['state'] );
			$this->assertSame( 'Los Angeles', $destination['city'] );
			$this->assertSame( '90001', $destination['postcode'] );
			$this->assertSame( 'apt 4', $destination['address_2'] );
		}

		/**
		 * #1636: the recipient's phone is the destination's `phone`, sanitised; WooCommerce's own keys are untouched.
		 *
		 * @covers ::normalize_destination
		 *
		 * @return void
		 */
		public function test_the_recipient_phone_rides_on_the_destination_sanitised(): void {
			$destination = $this->calculator()->normalize_destination( [ 'country' => 'RU', 'phone' => ' +7 (999) 123-45-67 ' ] );

			$this->assertSame( '+79991234567', $destination['phone'] );
			$this->assertSame( 'RU', $destination['country'] );
		}

		/**
		 * #1636: no phone — or one that sanitises to nothing — leaves the key out, and nothing else changes.
		 *
		 * @covers ::normalize_destination
		 *
		 * @return void
		 */
		public function test_a_missing_or_empty_phone_leaves_the_destination_key_out(): void {
			$calculator = $this->calculator();

			$this->assertArrayNotHasKey( 'phone', $calculator->normalize_destination( [ 'country' => 'RU' ] ) );
			$this->assertArrayNotHasKey( 'phone', $calculator->normalize_destination( [ 'country' => 'RU', 'phone' => '  ' ] ) );
			$this->assertArrayNotHasKey( 'phone', $calculator->normalize_destination( [ 'country' => 'RU', 'phone' => 'нет' ] ) );
			$this->assertArrayNotHasKey( 'phone', $calculator->normalize_destination( [ 'country' => 'RU', 'phone' => [ '1' ] ] ) );
		}

		/* ------------------------------------------------------------------ *
		 * Package (spec D2 first bullet, «Mine 2»)
		 * ------------------------------------------------------------------ */

		/**
		 * @covers ::build_package
		 *
		 * @return void
		 */
		public function test_the_package_carries_the_edited_price_and_only_shippable_lines(): void {
			$package = $this->calculator()->build_package(
				[
					[
						'product'  => $this->product( 100.0, true, 12 ),
						'quantity' => 2,
						'price'    => 150.0,
					],
					[
						'product'  => $this->product( 999.0, false, 13 ),
						'quantity' => 1,
						'price'    => null,
					],
					[
						'product'  => $this->product( 40.0, true, 14 ),
						'quantity' => 3,
						'price'    => null,
					],
				],
				[ 'country' => 'RU' ],
				7
			);

			$this->assertCount( 2, $package['contents'], 'a virtual product is not in a shipping package' );

			$totals = array_map(
				static function ( array $line ): array {
					return [ $line['quantity'], $line['line_total'], $line['line_subtotal'] ];
				},
				array_values( $package['contents'] )
			);

			$this->assertSame( [ [ 2, 300.0, 300.0 ], [ 3, 120.0, 120.0 ] ], $totals, 'edited price for the first, own price for the third' );
			$this->assertSame( 420.0, $package['contents_cost'] );
			$this->assertSame( 420.0, $package['cart_subtotal'] );
			$this->assertSame( [], $package['applied_coupons'] );
			$this->assertSame( [ 'ID' => 7 ], $package['user'] );
			$this->assertSame( [ 'country' => 'RU' ], $package['destination'] );
		}

		/**
		 * The wizard sums its lines as floats and sends no coupon and no prepared amount (#1722): `79.90 + 39.90` is
		 * `119.80000000000001` in the package, and the pricing step normalises it to the shop's price decimals
		 * ({@see Order_Amount::normalize()}), so an order AT a threshold or a limit of 119.80 is treated as at it.
		 *
		 * @covers ::build_package
		 *
		 * @return void
		 */
		public function test_the_package_subtotal_is_normalised_to_the_shop_precision_by_the_pricing_step(): void {
			$package = $this->calculator()->build_package(
				[
					[
						'product'  => $this->product( 79.90, true, 12 ),
						'quantity' => 1,
						'price'    => null,
					],
					[
						'product'  => $this->product( 39.90, true, 13 ),
						'quantity' => 1,
						'price'    => null,
					],
				],
				[ 'country' => 'RU' ]
			);

			$this->assertNotSame( 119.8, $package['cart_subtotal'], 'the raw sum carries float noise' );

			Order_Amount::use_runtime_for_tests( null, 2 );

			try {
				$this->assertSame( 119.8, Order_Amount::normalize( $package['cart_subtotal'] ) );
			} finally {
				Order_Amount::reset();
			}
		}

		/**
		 * Mine 2: a package-hash-keyed cache must not see a shopper's package as its own.
		 *
		 * @covers ::build_package
		 *
		 * @return void
		 */
		public function test_the_package_is_marked_as_an_admin_calculator_package(): void {
			$package = $this->calculator()->build_package( [], [] );

			$this->assertTrue( $package[ Admin_Rate_Calculator::PACKAGE_MARKER ] );
		}

		/**
		 * #1163: the chosen payment method rides on the package under the key the checkout uses, so a
		 * carrier reads it from the one place ({@see Fee_Payments::PACKAGE_KEY}); none chosen leaves it out.
		 *
		 * @covers ::build_package
		 *
		 * @return void
		 */
		public function test_the_payment_method_travels_on_the_package_under_the_checkout_key(): void {
			$lines = [
				[
					'product'  => $this->product(),
					'quantity' => 1,
					'price'    => null,
				],
			];

			$with = $this->calculator()->build_package( $lines, [], 0, 'cod' );
			$none = $this->calculator()->build_package( $lines, [] );

			$this->assertSame( 'chosen_payment_method', Fee_Payments::PACKAGE_KEY );
			$this->assertSame( 'cod', $with[ Fee_Payments::PACKAGE_KEY ] );
			$this->assertArrayNotHasKey( Fee_Payments::PACKAGE_KEY, $none );
		}

		/**
		 * @covers ::calculate
		 *
		 * @return void
		 */
		public function test_calculate_quotes_every_method_with_the_payment_method_on_the_package(): void {
			$seen   = [];
			$method = Mockery::mock( Shipping_Method::class );

			$method->id = 'test_shipping';
			$method->shouldReceive( 'is_pickup_shipping' )->andReturn( false );
			$method->shouldReceive( 'get_admin_hidden_reason' )->andReturn( null );
			$method->shouldReceive( 'get_admin_rates_for_package' )->andReturnUsing(
				function ( array $package ) use ( &$seen ) {
					$seen[] = $package[ Fee_Payments::PACKAGE_KEY ] ?? null;

					return [];
				}
			);

			$calculator               = $this->calculator( $this->provider( 'test', [ 'test_shipping' ] ) );
			$calculator->zone_methods = [ $method ];
			$lines                    = [
				[
					'product'  => $this->product(),
					'quantity' => 1,
					'price'    => null,
				],
			];

			$calculator->calculate( $lines, [ 'country' => 'RU' ], null, 0, 'cod' );
			$calculator->calculate( $lines, [ 'country' => 'RU' ] );

			$this->assertSame( [ 'cod', null ], $seen, 'a quote without a payment method carries no key' );
		}

		/**
		 * #1818: a carrier with no tariff says why, worded as the checkout hint words it.
		 *
		 * @covers ::calculate
		 * @covers ::format_group
		 *
		 * @return void
		 */
		public function test_a_carrier_with_no_tariff_reports_why_its_methods_refused(): void {
			$calculator               = $this->calculator( $this->provider( 'test', [ 'test_courier', 'test_pickup' ] ) );
			$calculator->zone_methods = [
				$this->refusing_method( 'test_courier', 'Курьер', 'не указан телефон' ),
				$this->refusing_method( 'test_pickup', 'Пункт выдачи', 'не указан телефон' ),
			];

			$group = $calculator->calculate( $this->one_line(), [ 'country' => 'RU' ] )['providers'][0];

			$this->assertSame( [], $group['rates'] );
			$this->assertSame( [ 'Скрыты: «Курьер», «Пункт выдачи» — не указан телефон' ], $group['hidden_reasons'] );
		}

		/**
		 * @covers ::format_group
		 *
		 * @return void
		 */
		public function test_a_carrier_with_a_tariff_carries_no_reasons(): void {
			$calculator               = $this->calculator( $this->provider( 'test', [ 'test_courier', 'test_pickup' ] ) );
			$calculator->zone_methods = [
				$this->method( 'test_courier', false, [ $this->rate() ] ),
				$this->refusing_method( 'test_pickup', 'Пункт выдачи', 'не указан телефон' ),
			];

			$group = $calculator->calculate( $this->one_line(), [ 'country' => 'RU' ] )['providers'][0];

			$this->assertArrayNotHasKey( 'hidden_reasons', $group );
		}

		/**
		 * An order stored in dollars, in a rouble shop.
		 *
		 * @param array<string, string> $meta order meta.
		 * @return \WC_Order&\Mockery\MockInterface
		 */
		private function dollar_order( array $meta ) {
			Functions\when( 'get_option' )->justReturn( 'RUB' );
			Functions\when( 'apply_filters' )->returnArg( 2 );
			Functions\when( 'wc_get_price_decimals' )->justReturn( 2 );
			Functions\when( 'wc_get_rounding_precision' )->justReturn( 6 );

			$order = Mockery::mock( '\WC_Order' );
			$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );
			$order->shouldReceive( 'get_meta' )->andReturnUsing( static fn( $key ) => $meta[ $key ] ?? '' );

			return $order;
		}

		/**
		 * @param string                $id       method id.
		 * @param bool                  $opted_in whether it takes shop-currency amounts.
		 * @param array<string, float>  $seen     filled with the line total each method was asked about.
		 * @return Shipping_Method&\Mockery\MockInterface
		 */
		private function currency_method( string $id, bool $opted_in, array &$seen ) {
			$method     = Mockery::mock( Shipping_Method::class );
			$method->id = $id;
			$method->shouldReceive( 'supports_shop_currency' )->andReturn( $opted_in );
			$method->shouldReceive( 'get_title' )->andReturn( $id );
			$method->shouldReceive( 'is_pickup_shipping' )->andReturn( false );
			$method->shouldReceive( 'get_admin_hidden_reason' )->andReturn( null );
			$method->shouldReceive( 'get_admin_rates_for_package' )->andReturnUsing(
				function ( array $package ) use ( $id, &$seen ) {
					$seen[ $id ] = array_values( $package['contents'] )[0]['line_total'];

					return [
						$this->rate(
							[
								'id'        => $id,
								'method_id' => $id,
								'cost'      => '400',
							]
						),
					];
				}
			);

			return $method;
		}

		/** @return array<int, array<string, mixed>> one line priced 25 in the order's currency. */
		private function dollar_lines(): array {
			return [
				[
					'product'  => $this->product(),
					'quantity' => 1,
					'price'    => 25.0,
				],
			];
		}

		/**
		 * #2209: only a method that opted in is asked in the shop currency; its neighbour gets what it always got.
		 *
		 * @covers ::calculate
		 *
		 * @return void
		 */
		public function test_a_foreign_order_is_converted_only_for_the_method_that_opted_in(): void {
			$order      = $this->dollar_order(
				[
					'_woocs_order_rate'          => '0.0125',
					'_woocs_order_base_currency' => 'RUB',
				]
			);
			$seen       = [];
			$calculator = $this->calculator( $this->provider( 'test', [ 'asks', 'legacy' ] ) );

			$calculator->zone_methods = [ $this->currency_method( 'asks', true, $seen ), $this->currency_method( 'legacy', false, $seen ) ];

			$rates = $calculator->calculate( $this->dollar_lines(), [ 'country' => 'RU' ], null, 0, '', null, $order )['providers'][0]['rates'];

			$this->assertSame(
				[
					'asks'   => 2000.0,
					'legacy' => 25.0,
				],
				$seen
			);
			$this->assertSame( [ 5.0, 400.0 ], array_column( $rates, 'cost' ) );
		}

		/**
		 * @covers ::calculate
		 *
		 * @return void
		 */
		public function test_without_a_stored_rate_the_opted_in_method_offers_nothing_and_says_why(): void {
			$seen       = [];
			$calculator = $this->calculator( $this->provider( 'asking', [ 'asks' ] ), $this->provider( 'old', [ 'legacy' ] ) );

			$calculator->zone_methods = [ $this->currency_method( 'asks', true, $seen ), $this->currency_method( 'legacy', false, $seen ) ];

			$groups = $calculator->calculate( $this->dollar_lines(), [ 'country' => 'RU' ], null, 0, '', null, $this->dollar_order( [] ) )['providers'];

			$this->assertSame( [ 'legacy' => 25.0 ], $seen );
			$this->assertSame( [], $groups[0]['rates'] );
			$this->assertStringContainsString( 'курс', $groups[0]['hidden_reasons'][0] );
			$this->assertCount( 1, $groups[1]['rates'] );
		}

		/**
		 * @param string $id     method id.
		 * @param string $title  the instance title.
		 * @param string $reason why it offers nothing.
		 * @return Shipping_Method&\Mockery\MockInterface
		 */
		private function refusing_method( string $id, string $title, string $reason ) {
			$method     = Mockery::mock( Shipping_Method::class );
			$method->id = $id;
			$method->shouldReceive( 'get_admin_rates_for_package' )->andReturn( [] );
			$method->shouldReceive( 'get_admin_hidden_reason' )->andReturn(
				[
					'title'   => $title,
					'message' => $reason,
				]
			);

			return $method;
		}

		/**
		 * #1636: the method being quoted reads the recipient's phone from `$package['destination']['phone']`,
		 * for a new order and a saved one alike (both reach the calculator through the same rates route); a
		 * quote without a phone carries no key.
		 *
		 * @covers ::calculate
		 * @covers ::build_package
		 *
		 * @return void
		 */
		public function test_the_method_reads_the_recipient_phone_from_the_package_destination(): void {
			$seen   = [];
			$method = Mockery::mock( Shipping_Method::class );

			$method->id = 'test_shipping';
			$method->shouldReceive( 'is_pickup_shipping' )->andReturn( false );
			$method->shouldReceive( 'get_admin_hidden_reason' )->andReturn( null );
			$method->shouldReceive( 'get_admin_rates_for_package' )->andReturnUsing(
				function ( array $package ) use ( &$seen ) {
					$seen[] = $package['destination']['phone'] ?? null;

					return [];
				}
			);

			$calculator               = $this->calculator( $this->provider( 'test', [ 'test_shipping' ] ) );
			$calculator->zone_methods = [ $method ];

			$calculator->calculate( $this->one_line(), $calculator->normalize_destination( [ 'country' => 'RU', 'phone' => '+7 999 123-45-67' ] ) );
			$calculator->calculate( $this->one_line(), $calculator->normalize_destination( [ 'country' => 'RU' ] ) );

			$this->assertSame( [ '+79991234567', null ], $seen );
		}

		/**
		 * @param Orders_Provider $provider the provider that owns the pickup method.
		 * @param Pickup_Handler|null $handler its plugin's pickup handler.
		 * @return Admin_Rate_Calculator_With_Fixed_Zone
		 */
		private function calculator_with_pickup_handler( Orders_Provider $provider, ?Pickup_Handler $handler ): Admin_Rate_Calculator_With_Fixed_Zone {
			$plugin = Mockery::mock( Shipping_Plugin::class );
			$plugin->shouldReceive( 'get_pickup_handler' )->andReturn( $handler );
			$plugin->shouldReceive( 'get_location_service' )->andReturn( new Location_Service() );

			$registry = Mockery::mock( Orders_Registry::class );
			$registry->shouldReceive( 'get_providers' )->andReturn( [ $provider ] );
			$registry->shouldReceive( 'get_provider_plugin' )->with( $provider->get_id() )->andReturn( $plugin );

			$calculator         = new Admin_Rate_Calculator_With_Fixed_Zone( $registry );
			$calculator->states = $this->states;

			return $calculator;
		}

		/**
		 * @return array<int, array{product: \WC_Product, quantity: int, price: float|null}>
		 */
		private function one_line(): array {
			return [
				[
					'product'  => $this->product(),
					'quantity' => 1,
					'price'    => null,
				],
			];
		}

		/**
		 * #1163: the chosen point is installed around the chosen method's rate call and the carrier reads it
		 * the way Yandex does (the handler's accessor) — here two points price differently and the chosen one wins.
		 *
		 * @covers ::calculate
		 * @covers ::method_rates
		 *
		 * @return void
		 */
		public function test_the_chosen_point_is_what_the_carrier_reads_while_it_quotes(): void {
			$prices  = [
				'market-cod'    => '310',
				'market-second' => '516',
			];
			$current = null;
			$handler = Mockery::mock( Pickup_Handler::class );

			// The handler double stands for the real accessor: the override is visible only inside the callback.
			$handler->shouldReceive( 'with_request_selected_point' )->andReturnUsing(
				static function ( string $method_id, string $point_id, callable $calculation ) use ( &$current ) {
					$current = [ $method_id => $point_id ];

					try {
						return $calculation();
					} finally {
						$current = null;
					}
				}
			);

			$method     = Mockery::mock( Shipping_Method::class );
			$method->id = 'test_pickup';
			$method->shouldReceive( 'is_pickup_shipping' )->andReturn( true );
			$method->shouldReceive( 'get_admin_hidden_reason' )->andReturn( null );
			$method->shouldReceive( 'get_admin_rates_for_package' )->andReturnUsing(
				function () use ( &$current, $prices ) {
					// Like the Yandex trait: the selected point when there is one, else the first point.
					$point = $current['test_pickup'] ?? 'market-cod';

					return [ 'test_pickup:5' => $this->rate( [ 'id' => 'test_pickup:5', 'method_id' => 'test_pickup', 'instance_id' => 5, 'cost' => $prices[ $point ] ] ) ];
				}
			);

			$calculator               = $this->calculator_with_pickup_handler( $this->provider( 'test', [ 'test_pickup' ] ), $handler );
			$calculator->zone_methods = [ $method ];

			$without = $calculator->calculate( $this->one_line(), [ 'country' => 'RU' ], null, 0, 'cod' );
			$chosen  = $calculator->calculate( $this->one_line(), [ 'country' => 'RU' ], null, 0, 'cod', [ 'method_id' => 'test_pickup', 'point_id' => 'market-second' ] );

			$this->assertSame( 310.0, $without['providers'][0]['rates'][0]['cost'], 'no point: the first one, as before' );
			$this->assertSame( 516.0, $chosen['providers'][0]['rates'][0]['cost'], 'the chosen point wins' );
			$this->assertNull( $current, 'and is gone afterwards' );
		}

		/**
		 * #2010: beside the customer's price the answer names what the carrier asks, taken from the rate the method is about
		 * to add; the listener lives only while the method is asked.
		 *
		 * @covers ::calculate
		 * @covers ::method_rates
		 *
		 * @return void
		 */
		public function test_the_carrier_price_is_reported_beside_the_customer_price(): void {
			$listeners = [];

			\Brain\Monkey\Actions\expectAdded( 'woodev_shipping_method_before_add_rate' )->once()->whenHappen(
				static function ( callable $listener ) use ( &$listeners ): void {
					$listeners[] = $listener;
				}
			);
			\Brain\Monkey\Actions\expectRemoved( 'woodev_shipping_method_before_add_rate' )->once();

			$method     = Mockery::mock( Shipping_Method::class );
			$method->id = 'test_courier';
			$method->shouldReceive( 'is_pickup_shipping' )->andReturn( false );
			$method->shouldReceive( 'get_admin_hidden_reason' )->andReturn( null );
			$method->shouldReceive( 'get_admin_rates_for_package' )->andReturnUsing(
				function () use ( &$listeners ): array {
					// What the method does before add_rate(): the rate was quoted at 250, then made free for the customer.
					$listeners[0]( ( new \Woodev\Framework\Shipping\Shipping_Rate( 'test_courier', 'test_courier:3', 'Курьер', 250 ) )->with_cost( 0 ) );

					return [ 'test_courier:3' => $this->rate( [ 'id' => 'test_courier:3', 'method_id' => 'test_courier', 'cost' => '0' ] ) ];
				}
			);

			$calculator               = $this->calculator( $this->provider( 'test', [ 'test_courier' ] ) );
			$calculator->zone_methods = [ $method ];

			$rate = $calculator->calculate( $this->one_line(), [ 'country' => 'RU' ] )['providers'][0]['rates'][0];

			$this->assertSame( 0.0, $rate['cost'] );
			$this->assertSame( 250.0, $rate['carrier_cost'] );
		}

		/**
		 * #1163: a method other than the one the point belongs to is quoted as before — no handler call at all.
		 *
		 * @covers ::method_rates
		 *
		 * @return void
		 */
		public function test_a_method_the_point_does_not_belong_to_is_quoted_without_it(): void {
			$handler = Mockery::mock( Pickup_Handler::class );
			$handler->shouldNotReceive( 'with_request_selected_point' );

			$method = $this->method( 'test_courier', false, [ $this->rate() ] );

			$calculator               = $this->calculator_with_pickup_handler( $this->provider( 'test', [ 'test_courier', 'test_pickup' ] ), $handler );
			$calculator->zone_methods = [ $method ];

			$answer = $calculator->calculate( $this->one_line(), [ 'country' => 'RU' ], null, 0, '', [ 'method_id' => 'test_pickup', 'point_id' => 'P1' ] );

			$this->assertSame( 250.5, $answer['providers'][0]['rates'][0]['cost'] );
		}

		/**
		 * #1163: the refusal goes through the owning carrier's handler, with the package weight in grams
		 * and the payment method; a carrier with no picker has nothing to refuse with.
		 *
		 * @covers ::refuse_pickup
		 * @covers ::pickup_plugin_for
		 *
		 * @return void
		 */
		public function test_refuse_pickup_asks_the_owning_handler_with_the_package_weight(): void {
			$handler = Mockery::mock( Pickup_Handler::class );
			$handler->shouldReceive( 'refuse_request_point' )->once()->with( 'test_pickup', 'P1', 'cod', 2500 )->andReturn( 'too heavy' );

			$line = [
				[
					'product'  => $this->product( 100.0, true, 12, 0, '1.25' ),
					'quantity' => 2,
					'price'    => null,
				],
			];

			// The store keeps kilograms; the conversion authority answers grams.
			Functions\when( 'wc_get_weight' )->alias( static fn( $weight, $unit ) => 'g' === $unit ? (float) $weight * 1000 : $weight );

			$calculator = $this->calculator_with_pickup_handler( $this->provider( 'test', [ 'test_pickup' ] ), $handler );

			$this->assertSame( 'too heavy', $calculator->refuse_pickup( $line, [ 'country' => 'RU' ], 0, 'cod', [ 'method_id' => 'test_pickup', 'point_id' => 'P1' ] ) );
			$this->assertIsString(
				$this->calculator_with_pickup_handler( $this->provider( 'test', [ 'test_pickup' ] ), null )->refuse_pickup( $line, [ 'country' => 'RU' ], 0, '', [ 'method_id' => 'test_pickup', 'point_id' => 'P1' ] ),
				'a carrier with no picker'
			);
			$this->assertIsString(
				$this->calculator( $this->provider( 'test', [ 'test_pickup' ] ) )->refuse_pickup( $line, [ 'country' => 'RU' ], 0, '', [ 'method_id' => 'nobody_owns_this', 'point_id' => 'P1' ] ),
				'a method no carrier owns'
			);
		}

		/**
		 * @covers ::build_package
		 *
		 * @return void
		 */
		public function test_a_variation_line_carries_its_parent_and_attributes(): void {
			$package = $this->calculator()->build_package(
				[
					[
						'product'  => $this->product( 10.0, true, 55, 50 ),
						'quantity' => 1,
						'price'    => null,
					],
				],
				[]
			);

			$line = array_values( $package['contents'] )[0];

			$this->assertSame( 50, $line['product_id'] );
			$this->assertSame( 55, $line['variation_id'] );
			$this->assertSame( [ 'attribute_pa_color' => 'red' ], $line['variation'] );
		}

		/* ------------------------------------------------------------------ *
		 * calculate() — grouping by provider, O12
		 * ------------------------------------------------------------------ */

		/**
		 * @covers ::calculate
		 *
		 * @return void
		 */
		public function test_rates_are_grouped_by_provider_and_only_its_own_methods_count(): void {
			$calculator               = $this->calculator(
				$this->provider( 'test', [ 'test_shipping' ] ),
				$this->provider( 'realistic', [ 'realistic_shipping', 'realistic_pickup_shipping' ] )
			);
			$calculator->zone_methods = [
				$this->method( 'test_shipping', false, [ $this->rate() ] ),
				$this->method(
					'realistic_pickup_shipping',
					true,
					[
						$this->rate(
							[
								'id'            => 'realistic_pickup_shipping:5',
								'method_id'     => 'realistic_pickup_shipping',
								'instance_id'   => 5,
								'label'         => 'ПВЗ',
								'cost'          => '120',
								'delivery_time' => '2-3 дня',
								'description'   => 'Пункт выдачи',
								'meta'          => [ 'tariff_code' => 137 ],
							]
						),
					]
				),
				// A method no provider claims must not surface under any carrier (O12).
				$this->method( 'somebody_elses_method', false, [ $this->rate( [ 'id' => 'somebody_elses_method:9' ] ) ] ),
			];

			$result = $calculator->calculate(
				[
					[
						'product'  => $this->product(),
						'quantity' => 1,
						'price'    => null,
					],
				],
				[ 'country' => 'RU' ]
			);

			$this->assertTrue( $result['needs_shipping'] );
			$this->assertSame( [ 'id' => 1, 'name' => 'Russia' ], $result['zone'] );
			$this->assertSame( [ 'test', 'realistic' ], array_column( $result['providers'], 'id' ) );
			$this->assertSame( [ 'TEST label', 'REALISTIC label' ], array_column( $result['providers'], 'label' ) );

			$this->assertSame(
				[
					[
						'id'            => 'test_shipping:3',
						'method_id'     => 'test_shipping',
						'instance_id'   => 3,
						'label'         => 'Курьер',
						'cost'          => 250.5,
						'delivery_time' => '',
						'description'   => '',
						'is_pickup'     => false,
						'meta'          => [],
						'order_fields'  => [],
					],
				],
				$result['providers'][0]['rates']
			);

			$this->assertSame(
				[
					[
						'id'            => 'realistic_pickup_shipping:5',
						'method_id'     => 'realistic_pickup_shipping',
						'instance_id'   => 5,
						'label'         => 'ПВЗ',
						'cost'          => 120.0,
						'delivery_time' => '2-3 дня',
						'description'   => 'Пункт выдачи',
						'is_pickup'     => true,
						'meta'          => [ 'tariff_code' => 137 ],
						'order_fields'  => [],
					],
				],
				$result['providers'][1]['rates'],
				'rate meta survives to the response'
			);
		}

		/**
		 * D7 (#973): a carrier's own order fields ride on each of its rates, declared per tariff — the
		 * declaration is asked once per method instance with that method's context.
		 *
		 * @covers ::calculate
		 *
		 * @return void
		 */
		public function test_a_rate_carries_the_carriers_order_fields_declared_for_its_tariff(): void {
			$asked    = [];
			$provider = Orders_Provider::create(
				'test',
				'TEST label',
				'_test_marker',
				[ 'test_shipping', 'test_pickup_shipping' ],
				[
					'order_fields' => static function ( array $context ) use ( &$asked ): array {
						$asked[] = [ $context['method_id'], $context['instance_id'], $context['rate_id'], $context['is_pickup'] ];

						$fields = [
							'declared_value' => [
								'meta_key' => '_test_declared_value',
								'control'  => 'number',
								'name'     => 'Объявленная ценность',
							],
						];

						if ( ! $context['is_pickup'] ) {
							$fields['call_before'] = [
								'meta_key' => '_test_call_before',
								'control'  => 'toggle',
								'name'     => 'Позвонить',
							];
						}

						return $fields;
					},
				]
			);

			$courier              = $this->method( 'test_shipping', false, [ $this->rate(), $this->rate( [ 'id' => 'test_shipping:3:express', 'label' => 'Экспресс' ] ) ] );
			$courier->instance_id = 3;
			$pickup               = $this->method( 'test_pickup_shipping', true, [ $this->rate( [ 'id' => 'test_pickup_shipping:5', 'method_id' => 'test_pickup_shipping', 'instance_id' => 5 ] ) ] );
			$pickup->instance_id  = 5;

			$calculator               = $this->calculator( $provider );
			$calculator->zone_methods = [ $courier, $pickup ];

			$rates = $calculator->calculate(
				[ [ 'product' => $this->product(), 'quantity' => 1, 'price' => null ] ],
				[ 'country' => 'RU' ]
			)['providers'][0]['rates'];

			$this->assertCount( 3, $rates );
			$this->assertSame( [ 'declared_value', 'call_before' ], array_column( $rates[0]['order_fields'], 'id' ) );
			$this->assertSame( $rates[0]['order_fields'], $rates[1]['order_fields'], 'every rate of one method carries the same declaration' );
			$this->assertSame( [ 'declared_value' ], array_column( $rates[2]['order_fields'], 'id' ), 'a pickup tariff asks for less' );
			$this->assertSame( 'number', $rates[0]['order_fields'][0]['controlType'] );
			$this->assertSame(
				[ [ 'test_shipping', 3, 'test_shipping:3', false ], [ 'test_pickup_shipping', 5, 'test_pickup_shipping:5', true ] ],
				$asked,
				'asked once per method instance, not once per rate'
			);
		}

		/**
		 * A provider with nothing in this zone still appears, so the wizard can say so.
		 *
		 * @covers ::calculate
		 *
		 * @return void
		 */
		public function test_a_provider_with_no_method_in_the_zone_appears_with_no_rates(): void {
			$calculator               = $this->calculator( $this->provider( 'test', [ 'test_shipping' ] ) );
			$calculator->zone_methods = [];

			$result = $calculator->calculate(
				[
					[
						'product'  => $this->product(),
						'quantity' => 1,
						'price'    => null,
					],
				],
				[ 'country' => 'RU' ]
			);

			$this->assertSame( [ [ 'id' => 'test', 'label' => 'TEST label', 'rates' => [] ] ], $result['providers'] );
		}

		/**
		 * The wizard hands the pickup routes an explicit weight in GRAMS, so the calculator reports
		 * the package's: line weights times quantities, converted from the store's unit by the same
		 * authority the storefront's cart weight uses.
		 *
		 * @covers ::calculate
		 * @covers ::package_weight_grams
		 *
		 * @return void
		 */
		public function test_it_reports_the_package_weight_in_grams(): void {
			// The store keeps kilograms; the conversion authority answers grams.
			Functions\when( 'wc_get_weight' )->alias(
				static function ( $weight, $unit ) {
					return 'g' === $unit ? (float) $weight * 1000 : $weight;
				}
			);

			$calculator               = $this->calculator( $this->provider( 'test', [ 'test_shipping' ] ) );
			$calculator->zone_methods = [];

			$result = $calculator->calculate(
				[
					[
						'product'  => $this->product( 100.0, true, 12, 0, '1.5' ),
						'quantity' => 2,
						'price'    => null,
					],
					[
						'product'  => $this->product( 50.0, true, 13, 0, '0.25' ),
						'quantity' => 1,
						'price'    => null,
					],
					// Needs no shipping, so it is not in the package and weighs nothing here.
					[
						'product'  => $this->product( 10.0, false, 14, 0, '9' ),
						'quantity' => 1,
						'price'    => null,
					],
				],
				[ 'country' => 'RU' ]
			);

			$this->assertSame( 3250, $result['weight'] );
		}

		/**
		 * @covers ::calculate
		 * @covers ::package_weight_grams
		 *
		 * @return void
		 */
		public function test_a_package_with_no_weights_reports_zero_which_the_pickup_routes_read_as_unknown(): void {
			$calculator               = $this->calculator( $this->provider( 'test', [ 'test_shipping' ] ) );
			$calculator->zone_methods = [];

			$result = $calculator->calculate(
				[
					[
						'product'  => $this->product(),
						'quantity' => 3,
						'price'    => null,
					],
				],
				[ 'country' => 'RU' ]
			);

			$this->assertSame( 0, $result['weight'] );
		}

		/**
		 * @covers ::calculate
		 *
		 * @return void
		 */
		public function test_a_package_with_nothing_to_ship_prices_nothing_and_skips_the_zone_lookup(): void {
			$calculator               = $this->calculator( $this->provider( 'test', [ 'test_shipping' ] ) );
			$calculator->zone_methods = [ $this->method( 'test_shipping', false, [ $this->rate() ] ) ];

			$result = $calculator->calculate(
				[
					[
						'product'  => $this->product( 10.0, false ),
						'quantity' => 1,
						'price'    => null,
					],
				],
				[ 'country' => 'RU' ]
			);

			$this->assertFalse( $result['needs_shipping'] );
			$this->assertNull( $result['zone'] );
			$this->assertNull( $calculator->zone_asked_about, 'no zone lookup for an empty package' );
			$this->assertSame( [], $result['providers'][0]['rates'] );
		}

		/**
		 * The zone is asked about the package the wizard built — with the STATE CODE in it.
		 *
		 * @covers ::calculate
		 *
		 * @return void
		 */
		public function test_the_zone_is_resolved_for_the_built_package(): void {
			$calculator = $this->calculator( $this->provider( 'test', [ 'test_shipping' ] ) );
			$record     = $this->moscow_region_record();

			$calculator->calculate(
				[
					[
						'product'  => $this->product(),
						'quantity' => 1,
						'price'    => 10.0,
					],
				],
				$calculator->normalize_destination( [], $record ),
				$record,
				9
			);

			$this->assertSame( 'МОСКВА', $calculator->zone_asked_about['destination']['state'] );
			$this->assertSame( [ 'ID' => 9 ], $calculator->zone_asked_about['user'] );
			$this->assertSame( 10.0, $calculator->zone_asked_about['contents_cost'] );
		}

		/**
		 * The record reaches the seam (Mine 3) — not just the package.
		 *
		 * @covers ::calculate
		 *
		 * @return void
		 */
		public function test_the_destination_record_is_handed_to_every_method(): void {
			$record = $this->moscow_region_record();

			$method     = Mockery::mock( Shipping_Method::class );
			$method->id = 'test_shipping';
			$method->shouldReceive( 'is_pickup_shipping' )->andReturn( false );
			$method->shouldReceive( 'get_admin_hidden_reason' )->andReturn( null );
			$method->shouldReceive( 'get_admin_rates_for_package' )
				->once()
				->with( Mockery::type( 'array' ), $record )
				->andReturn( [] );

			$calculator               = $this->calculator( $this->provider( 'test', [ 'test_shipping' ] ) );
			$calculator->zone_methods = [ $method ];

			$calculator->calculate(
				[
					[
						'product'  => $this->product(),
						'quantity' => 1,
						'price'    => null,
					],
				],
				[ 'country' => 'RU' ],
				$record
			);
		}
	}
}
