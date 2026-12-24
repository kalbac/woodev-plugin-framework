<?php
/**
 * Unit: `POST woodev/v1/shipping/orders/rates` — the rates route of the admin order wizard
 * (#965, spec D2).
 *
 * Covers: the route registration and its capability gate, the request → calculator hand-off
 * (lines at their edited prices, the parsed record, the customer, the normalized destination), and
 * the declared errors — 422 for an unknown product / customer / missing country, 400 for a
 * malformed location record. The pricing itself is {@see \Woodev\Tests\Unit\Shipping\Admin\AdminRateCalculatorTest}.
 *
 * @package Woodev\Tests\Unit\Shipping\Rest_Api
 */

namespace {

	if ( ! class_exists( 'WP_REST_Server', false ) ) {
		/**
		 * The constants the controllers read.
		 */
		class WP_REST_Server {

			const CREATABLE = 'POST';
			const EDITABLE  = 'POST, PUT, PATCH';
			const READABLE  = 'GET';
		}
	}
}

namespace Woodev\Tests\Unit\Shipping\Rest_Api {

	use Brain\Monkey\Functions;
	use Mockery;
	use Woodev\Framework\Shipping\Admin\Orders\Admin_Rate_Calculator;
	use Woodev\Framework\Shipping\Admin\Orders\Orders_Provider;
	use Woodev\Framework\Shipping\Admin\Orders\Orders_Registry;
	use Woodev\Framework\Shipping\Fee_Payments;
	use Woodev\Framework\Shipping\Location\Location_Record;
	use Woodev\Framework\Shipping\Pickup\Pickup_Handler;
	use Woodev\Framework\Shipping\Rest_Api\Rates_Controller;
	use Woodev\Framework\Shipping\Shipping_Plugin;
	use Woodev\Tests\Unit\TestCase;
	use function Woodev\Tests\Unit\Shipping\Order\pickup_location_service;

	require_once dirname( __DIR__ ) . '/Order/order-persistence-fixtures.php';

	if ( ! class_exists( '\\WP_REST_Controller' ) ) {
		require_once __DIR__ . '/wp-rest-controller-stub.php';
	}

	require_once dirname( __DIR__, 4 ) . '/woodev/rest-api/class-rest-v1-registrar.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/class-locality-key.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/class-location-record.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/class-fee-payments.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/rest-api/class-rates-controller.php';

	/**
	 * @coversDefaultClass \Woodev\Framework\Shipping\Rest_Api\Rates_Controller
	 */
	final class RatesControllerTest extends TestCase {

		/** @var Admin_Rate_Calculator&\Mockery\MockInterface */
		private $calculator;

		/** @return void */
		protected function setUp(): void {
			parent::setUp();

			$this->calculator = Mockery::mock( Admin_Rate_Calculator::class );

			Functions\when( 'rest_ensure_response' )->returnArg();
			Functions\when( 'absint' )->alias(
				static function ( $value ) {
					return abs( (int) $value );
				}
			);
			Functions\when( 'get_userdata' )->alias(
				static function ( $id ) {
					return 7 === (int) $id ? (object) [ 'ID' => 7 ] : false;
				}
			);
		}

		/** @return void */
		protected function tearDown(): void {
			Fee_Payments::use_runtime_for_tests( null );

			parent::tearDown();
		}

		/**
		 * Stands in for `WC()` with the given gateways (id => enabled flag).
		 *
		 * @param array<string, string> $gateways gateway id => 'yes' / 'no'.
		 * @return void
		 */
		private function shop_with_gateways( array $gateways ): void {
			Functions\when( 'wp_strip_all_tags' )->returnArg();

			$objects = [];

			foreach ( $gateways as $id => $enabled ) {
				$objects[ $id ] = new class( $enabled, $id ) {
					/** @var string */
					public $enabled;

					/** @var string */
					private $id;

					/**
					 * @param string $enabled 'yes' / 'no'.
					 * @param string $id      gateway id.
					 */
					public function __construct( string $enabled, string $id ) {
						$this->enabled = $enabled;
						$this->id      = $id;
					}

					/** @return string */
					public function get_title() {
						return 'Title ' . $this->id;
					}

					/** @return string */
					public function get_method_title() {
						return 'Title ' . $this->id;
					}
				};
			}

			$registry = new class( $objects ) {
				/** @var array */
				private $objects;

				/** @param array $objects gateways. */
				public function __construct( array $objects ) {
					$this->objects = $objects;
				}

				/** @return array */
				public function payment_gateways() {
					return $this->objects;
				}
			};

			Fee_Payments::use_runtime_for_tests(
				new class( $registry ) {
					/** @var object */
					private $registry;

					/** @param object $registry the gateways registry. */
					public function __construct( object $registry ) {
						$this->registry = $registry;
					}

					/** @return object */
					public function payment_gateways() {
						return $this->registry;
					}
				}
			);
		}

		/** @return Rates_Controller */
		private function controller(): Rates_Controller {
			return new Rates_Controller( Mockery::mock( Orders_Registry::class ), $this->calculator );
		}

		/**
		 * @param array<string, mixed> $params request params.
		 * @return \WP_REST_Request
		 */
		private function request( array $params ): \WP_REST_Request {
			return new \WP_REST_Request(
				array_merge(
					[
						'items'       => [
							[
								'product_id' => 12,
								'quantity'   => 2,
							],
						],
						'destination' => [ 'country' => 'RU' ],
					],
					$params
				)
			);
		}

		/**
		 * @param int $id product id.
		 * @return \WC_Product
		 */
		private function product( int $id ): \WC_Product {
			$product = Mockery::mock( '\WC_Product' );
			$product->shouldReceive( 'get_id' )->andReturn( $id );

			return $product;
		}

		/**
		 * An order stored in dollars at 0.0125 dollar a rouble, in a rouble shop.
		 *
		 * @param array<string, string> $meta order meta.
		 * @return void
		 */
		private function foreign_order( array $meta ): void {
			$order = Mockery::mock( '\WC_Order' );
			$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );
			$order->shouldReceive( 'get_meta' )->andReturnUsing( static fn( $key ) => $meta[ $key ] ?? '' );

			Functions\when( 'wc_get_order' )->justReturn( $order );
			Functions\when( 'get_option' )->justReturn( 'RUB' );
		}

		/**
		 * #2209: the lines stay in the order's currency; the calculator gets the order and converts per method.
		 *
		 * @covers ::get_rates
		 *
		 * @return void
		 */
		public function test_an_order_in_another_currency_is_handed_to_the_calculator(): void {
			$this->foreign_order( [] );
			Functions\when( 'wc_get_product' )->justReturn( $this->product( 12 ) );

			$this->calculator->shouldReceive( 'normalize_destination' )->andReturn( [ 'country' => 'RU' ] );
			$this->calculator->shouldReceive( 'calculate' )
				->once()
				->withArgs( static fn( ...$args ): bool => 25.0 === $args[0][0]['price'] && $args[6] instanceof \WC_Order )
				->andReturn( [ 'providers' => [] ] );

			$response = $this->controller()->get_rates(
				$this->request(
					[
						'order_id' => 5,
						'items'    => [
							[
								'product_id' => 12,
								'quantity'   => 1,
								'price'      => 25,
							],
						],
					]
				)
			);

			$this->assertSame( [ 'providers' => [] ], $response );
		}

		/**
		 * @covers ::get_rates_permissions_check
		 *
		 * @return void
		 */
		public function test_the_route_requires_edit_shop_orders(): void {
			Functions\expect( 'current_user_can' )->once()->with( 'edit_shop_orders' )->andReturn( true );
			$this->assertTrue( $this->controller()->get_rates_permissions_check( new \WP_REST_Request() ) );

			Functions\expect( 'current_user_can' )->once()->with( 'edit_shop_orders' )->andReturn( false );
			$this->assertFalse( $this->controller()->get_rates_permissions_check( new \WP_REST_Request() ) );
		}

		/**
		 * @covers ::register_routes
		 *
		 * @return void
		 */
		public function test_the_route_is_registered_as_a_post_gated_by_the_permission_check(): void {
			$captured = [];

			Functions\when( 'register_rest_route' )->alias(
				static function ( $namespace, $route, $args ) use ( &$captured ) {
					$captured[] = [ $namespace, $route, $args ];
				}
			);

			$controller = $this->controller();
			$controller->register_routes();

			$this->assertCount( 1, $captured );

			[ $namespace, $route, $args ] = $captured[0];

			$this->assertSame( 'woodev/v1', $namespace );
			$this->assertSame( '/shipping/orders/rates', $route );
			$this->assertSame( 'POST', $args['methods'] );
			$this->assertSame( [ $controller, 'get_rates' ], $args['callback'] );
			$this->assertSame( [ $controller, 'get_rates_permissions_check' ], $args['permission_callback'] );
			$this->assertTrue( $args['args']['items']['required'] );
			$this->assertSame( 'integer', $args['args']['customer_id']['type'] );
		}

		/**
		 * @covers ::get_rates
		 *
		 * @return void
		 */
		public function test_the_lines_the_customer_and_the_destination_reach_the_calculator(): void {
			$product = $this->product( 12 );
			Functions\expect( 'wc_get_product' )->once()->with( 12 )->andReturn( $product );

			$normalized = [
				'country' => 'RU',
				'state'   => 'МОСКВА',
			];

			$this->calculator->shouldReceive( 'normalize_destination' )
				->once()
				->with(
					[
						'country' => 'RU',
						'city'    => 'Москва',
					],
					null
				)
				->andReturn( $normalized );

			$this->calculator->shouldReceive( 'calculate' )
				->once()
				->with(
					[
						[
							'product'  => $product,
							'quantity' => 2,
							'price'    => 150.5,
						],
					],
					$normalized,
					null,
					7,
					'',
					null,
					null
				)
				->andReturn( [ 'providers' => [] ] );

			$response = $this->controller()->get_rates(
				$this->request(
					[
						'items'       => [
							[
								'product_id' => 12,
								'quantity'   => 2,
								'price'      => '150.5',
							],
						],
						'destination' => [
							'country' => 'RU',
							'city'    => 'Москва',
						],
						'customer_id' => 7,
					]
				)
			);

			$this->assertSame( [ 'providers' => [] ], $response );
		}

		/**
		 * A line without a price keeps the product's own; a variation is looked up by ITS id.
		 *
		 * @covers ::get_rates
		 *
		 * @return void
		 */
		public function test_a_missing_price_is_null_and_a_variation_is_resolved_by_its_own_id(): void {
			$variation = $this->product( 55 );
			Functions\expect( 'wc_get_product' )->once()->with( 55 )->andReturn( $variation );

			$this->calculator->shouldReceive( 'normalize_destination' )->andReturn( [ 'country' => 'RU' ] );
			$this->calculator->shouldReceive( 'calculate' )
				->once()
				->with(
					[
						[
							'product'  => $variation,
							'quantity' => 1,
							'price'    => null,
						],
					],
					Mockery::type( 'array' ),
					null,
					0,
					'',
					null,
					null
				)
				->andReturn( [] );

			$this->controller()->get_rates(
				$this->request(
					[
						'items' => [
							[
								'product_id'   => 50,
								'variation_id' => 55,
								'quantity'     => 1,
							],
						],
					]
				)
			);
		}

		/**
		 * A silently smaller package would price the wrong parcel.
		 *
		 * @covers ::get_rates
		 *
		 * @return void
		 */
		public function test_an_unknown_product_is_a_422_not_a_skipped_line(): void {
			Functions\when( 'wc_get_product' )->justReturn( false );
			$this->calculator->shouldNotReceive( 'calculate' );

			$result = $this->controller()->get_rates( $this->request( [] ) );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'woodev_rates_unknown_product', $result->code );
			$this->assertSame( 422, $result->data['status'] );
		}

		/**
		 * @covers ::get_rates
		 *
		 * @return void
		 */
		public function test_an_unknown_customer_is_a_422(): void {
			$this->calculator->shouldNotReceive( 'calculate' );

			$result = $this->controller()->get_rates( $this->request( [ 'customer_id' => 99 ] ) );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'woodev_rates_unknown_customer', $result->code );
			$this->assertSame( 422, $result->data['status'] );
		}

		/**
		 * @covers ::get_rates
		 *
		 * @return void
		 */
		public function test_a_destination_without_a_country_is_a_422(): void {
			Functions\when( 'wc_get_product' )->justReturn( $this->product( 12 ) );

			$this->calculator->shouldReceive( 'normalize_destination' )->andReturn( [ 'country' => '' ] );
			$this->calculator->shouldNotReceive( 'calculate' );

			$result = $this->controller()->get_rates( $this->request( [ 'destination' => [] ] ) );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'woodev_rates_no_country', $result->code );
			$this->assertSame( 422, $result->data['status'] );
		}

		/**
		 * @covers ::get_rates
		 *
		 * @return void
		 */
		public function test_a_malformed_location_is_a_400(): void {
			$this->calculator->shouldNotReceive( 'calculate' );

			$result = $this->controller()->get_rates( $this->request( [ 'location' => [ 'key' => '' ] ] ) );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'woodev_location_invalid_record', $result->code );
			$this->assertSame( 400, $result->data['status'] );
		}

		/**
		 * The parsed record is handed on (Mine 3) and also fills the destination.
		 *
		 * @covers ::get_rates
		 *
		 * @return void
		 */
		public function test_a_valid_location_is_parsed_and_handed_to_the_calculator(): void {
			Functions\when( 'wc_get_product' )->justReturn( $this->product( 12 ) );

			$record = [
				'key'         => 'test:region:moscow',
				'provider_id' => 'test',
				'level'       => 'region',
				'country'     => 'RU',
				'label'       => 'Москва',
			];

			$this->calculator->shouldReceive( 'normalize_destination' )
				->once()
				->with( Mockery::type( 'array' ), Mockery::type( Location_Record::class ) )
				->andReturn( [ 'country' => 'RU' ] );

			$this->calculator->shouldReceive( 'calculate' )
				->once()
				->with( Mockery::type( 'array' ), [ 'country' => 'RU' ], Mockery::type( Location_Record::class ), 0, '', null, null )
				->andReturn( [] );

			$this->controller()->get_rates( $this->request( [ 'location' => $record ] ) );
		}

		/**
		 * The payment method the manager chose on step ⑤ reaches the calculation (#1163).
		 *
		 * @covers ::get_rates
		 * @covers ::resolve_payment_method
		 *
		 * @return void
		 */
		public function test_a_chosen_payment_method_is_handed_to_the_calculator(): void {
			$this->shop_with_gateways( [ 'cod' => 'yes', 'bacs' => 'yes' ] );
			Functions\when( 'wc_get_product' )->justReturn( $this->product( 12 ) );

			$this->calculator->shouldReceive( 'normalize_destination' )->andReturn( [ 'country' => 'RU' ] );
			$this->calculator->shouldReceive( 'calculate' )
				->once()
				->with( Mockery::type( 'array' ), [ 'country' => 'RU' ], null, 0, 'cod', null, null )
				->andReturn( [] );

			$this->controller()->get_rates( $this->request( [ 'payment_method' => ' cod ' ] ) );
		}

		/**
		 * A gateway the shop does not offer (unknown, or switched off) is a 422, never priced.
		 *
		 * @covers ::get_rates
		 * @covers ::resolve_payment_method
		 *
		 * @return void
		 */
		public function test_a_payment_method_the_shop_does_not_offer_is_a_422(): void {
			$this->shop_with_gateways( [ 'cod' => 'yes', 'cheque' => 'no' ] );
			$this->calculator->shouldNotReceive( 'calculate' );

			foreach ( [ 'nonexistent', 'cheque' ] as $gateway ) {
				$result = $this->controller()->get_rates( $this->request( [ 'payment_method' => $gateway ] ) );

				$this->assertInstanceOf( \WP_Error::class, $result, $gateway );
				$this->assertSame( 'woodev_rates_unknown_payment_method', $result->code );
				$this->assertSame( 422, $result->data['status'] );
			}
		}

		/**
		 * The chosen pickup point reaches the calculation after the calculator accepted it (#1163).
		 *
		 * @covers ::get_rates
		 * @covers ::resolve_pickup
		 *
		 * @return void
		 */
		public function test_a_chosen_pickup_point_is_validated_then_handed_to_the_calculator(): void {
			$this->shop_with_gateways( [ 'cod' => 'yes' ] );
			Functions\when( 'wc_get_product' )->justReturn( $this->product( 12 ) );
			Functions\when( 'wc_clean' )->returnArg();
			Functions\when( 'wp_unslash' )->returnArg();

			$pickup = [
				'method_id' => 'yandex_pickup',
				'point_id'  => 'market-second',
			];

			$this->calculator->shouldReceive( 'normalize_destination' )->andReturn( [ 'country' => 'RU' ] );
			$this->calculator->shouldReceive( 'refuse_pickup' )->once()->with( Mockery::type( 'array' ), [ 'country' => 'RU' ], 0, 'cod', $pickup, null )->andReturn( null );
			$this->calculator->shouldReceive( 'calculate' )->once()->with( Mockery::type( 'array' ), [ 'country' => 'RU' ], null, 0, 'cod', $pickup, null )->andReturn( [] );

			$this->controller()->get_rates( $this->request( [ 'payment_method' => 'cod', 'method_id' => 'yandex_pickup', 'pickup_point' => ' market-second ' ] ) );
		}

		/**
		 * @covers ::get_rates
		 * @covers ::resolve_pickup
		 * @dataProvider pickup_localities
		 */
		public function test_pickup_is_checked_in_the_order_locality( array $params, bool $allowed, ?array $storefront_data ): void {
			$product = $this->product( 12 );
			$product->shouldReceive( 'needs_shipping' )->andReturn( false );
			Functions\when( 'wc_get_product' )->justReturn( $product );
			Functions\when( 'wc_clean' )->returnArg();
			Functions\when( 'wp_unslash' )->returnArg();

			$storefront = null !== $storefront_data ? Location_Record::from_array( $storefront_data ) : null;
			$service    = pickup_location_service( $storefront );
			$handler = Mockery::mock( Pickup_Handler::class );
			$handler->shouldReceive( 'refuse_request_point' )->once()->with( 'test_pickup', 'P1', '', 0 )->andReturnUsing(
				static function () use ( $service ): ?string {
					$record = $service->get_customer_record()['record'] ?? null;

					return null !== $record && 'test:moscow' === (string) $record->key() ? null : 'Point does not belong to this locality.';
				}
			);

			$provider = Orders_Provider::create( 'test', 'Test', '_test_marker', [ 'test_pickup' ] );
			$plugin = Mockery::mock( Shipping_Plugin::class );
			$plugin->shouldReceive( 'get_location_service' )->andReturn( $service );
			$plugin->shouldReceive( 'get_pickup_handler' )->andReturn( $handler );
			$registry = Mockery::mock( Orders_Registry::class );
			$registry->shouldReceive( 'get_providers' )->andReturn( [ $provider ] );
			$registry->shouldReceive( 'get_provider_plugin' )->with( 'test' )->andReturn( $plugin );

			$calculator = Mockery::mock( Admin_Rate_Calculator::class, [ $registry ] )->makePartial();
			$calculator->shouldReceive( 'normalize_destination' )->andReturn( [ 'country' => 'RU' ] );
			$calculator->shouldReceive( 'calculate' )->times( (int) $allowed )->andReturn( [ 'needs_shipping' => true ] );
			$controller = new Rates_Controller( $registry, $calculator );
			$result = $controller->get_rates( $this->request( [ 'method_id' => 'test_pickup', 'pickup_point' => 'P1' ] + $params ) );

			if ( null !== $storefront ) {
				$this->assertSame( $storefront, $service->get_customer_record()['record'] );
			}

			if ( $allowed ) {
				$this->assertSame( [ 'needs_shipping' => true ], $result );
				return;
			}

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'woodev_rates_pickup_point_refused', $result->code );
			$this->assertSame( 422, $result->data['status'] );
		}

		/** @return array<string,array{array,bool,array|null}> */
		public static function pickup_localities(): array {
			$record = [
				'key'         => 'test:moscow',
				'provider_id' => 'test',
				'level'       => Location_Record::LEVEL_SETTLEMENT,
				'country'     => 'RU',
				'settlement'  => [ 'name' => 'Москва', 'type' => 'г' ],
			];

			$foreign = array_replace(
				$record,
				[
					'key'        => 'test:tver',
					'settlement' => [ 'name' => 'Тверь', 'type' => 'г' ],
				]
			);

			return [
				'valid point without a session'                => [ [ 'location' => $record ], true, null ],
				'valid point with another storefront locality' => [ [ 'location' => $record ], true, $foreign ],
				'point matches only the storefront'            => [ [ 'location' => $foreign ], false, $record ],
				'explicit null with a matching storefront'     => [ [ 'location' => null ], false, $record ],
				'omitted locality with a matching storefront'  => [ [], false, $record ],
			];
		}

		/**
		 * A point the carrier refuses, or one with no method to belong to, is a 422 and is never priced (#1163).
		 *
		 * @covers ::get_rates
		 * @covers ::resolve_pickup
		 *
		 * @return void
		 */
		public function test_a_refused_pickup_point_is_a_422(): void {
			Functions\when( 'wc_get_product' )->justReturn( $this->product( 12 ) );
			Functions\when( 'wc_clean' )->returnArg();
			Functions\when( 'wp_unslash' )->returnArg();

			$this->calculator->shouldReceive( 'normalize_destination' )->andReturn( [ 'country' => 'RU' ] );
			$this->calculator->shouldReceive( 'refuse_pickup' )->once()->andReturn( 'This pickup point does not accept cash on delivery.' );
			$this->calculator->shouldNotReceive( 'calculate' );

			$refused = $this->controller()->get_rates( $this->request( [ 'method_id' => 'yandex_pickup', 'pickup_point' => 'P1' ] ) );
			$bare    = $this->controller()->get_rates( $this->request( [ 'pickup_point' => 'P1' ] ) );

			foreach ( [ $refused, $bare ] as $result ) {
				$this->assertInstanceOf( \WP_Error::class, $result );
				$this->assertSame( 'woodev_rates_pickup_point_refused', $result->code );
				$this->assertSame( 422, $result->data['status'] );
			}

			$this->assertSame( 'This pickup point does not accept cash on delivery.', $refused->get_error_message() );
		}

		/**
		 * No point, no pickup context: the quote is the one the route always made (#1163).
		 *
		 * @covers ::resolve_pickup
		 *
		 * @return void
		 */
		public function test_no_pickup_point_means_no_pickup_context(): void {
			Functions\when( 'wc_get_product' )->justReturn( $this->product( 12 ) );
			Functions\when( 'wc_clean' )->returnArg();
			Functions\when( 'wp_unslash' )->returnArg();

			$this->calculator->shouldReceive( 'normalize_destination' )->andReturn( [ 'country' => 'RU' ] );
			$this->calculator->shouldNotReceive( 'refuse_pickup' );
			$this->calculator->shouldReceive( 'calculate' )->once()->with( Mockery::type( 'array' ), [ 'country' => 'RU' ], null, 0, '', null, null )->andReturn( [] );

			// A method id alone names no point.
			$this->controller()->get_rates( $this->request( [ 'method_id' => 'yandex_pickup' ] ) );
		}

		/**
		 * @covers ::register_routes
		 *
		 * @return void
		 */
		public function test_the_route_declares_an_optional_string_payment_method(): void {
			$captured = [];

			Functions\when( 'register_rest_route' )->alias(
				static function ( $namespace, $route, $args ) use ( &$captured ) {
					$captured = $args;
				}
			);

			$this->controller()->register_routes();

			$this->assertSame( 'string', $captured['args']['payment_method']['type'] );
			$this->assertArrayNotHasKey( 'required', $captured['args']['payment_method'] );

			foreach ( [ 'method_id', 'pickup_point' ] as $arg ) {
				$this->assertSame( 'string', $captured['args'][ $arg ]['type'], $arg );
				$this->assertArrayNotHasKey( 'required', $captured['args'][ $arg ], $arg );
			}
		}
	}
}
