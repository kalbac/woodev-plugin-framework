<?php
/**
 * Integration: a failed carrier request does not stick to the checkout, against REAL WooCommerce (#2121).
 *
 * Walks the stand-proven sequence through WooCommerce's own pieces — the session rate cache
 * (`WC_Shipping::calculate_shipping_for_package()`), the chosen-method reset, the 11.2.2+ rule that refuses a
 * posted rate which was not listed, the classic checkout's `update_session()` / `validate_checkout()` and the
 * Store API `POST /checkout`. The carrier is the fixture pickup method with a switch that makes it throw.
 *
 * `shutdown` is not fired inside a test: {@see RateFailureRecoveryCheckoutTest::end_the_request()} asserts the
 * callback is hooked ahead of WooCommerce's session save and calls it.
 *
 * @package Woodev\Tests\Integration\Shipping
 */

namespace Woodev\Tests\Integration\Shipping {

	use Woodev\Framework\Shipping\Rate_Failure_Recovery;
	use Woodev\Tests\Integration\TestCase;

	/**
	 * @covers \Woodev\Framework\Shipping\Rate_Failure_Recovery
	 */
	class RateFailureRecoveryCheckoutTest extends TestCase {

		/** @var \WC_Shipping_Zone */
		private \WC_Shipping_Zone $zone;

		/** @var string the carrier's pickup rate id. */
		private string $pickup_rate = '';

		/** @var string the rate WooCommerce falls back to. */
		private string $flat_rate = '';

		/** @var \WC_Product_Simple */
		private \WC_Product_Simple $product;

		/** @var \Closure */
		private \Closure $methods_filter;

		/** @var \Closure */
		private \Closure $packages_filter;

		/** @var int a part of every package: moving it is a deterministic cache miss. */
		private int $generation = 0;

		/** @var string|null the package name, a field WooCommerce 11+ leaves out of its rate cache hash. */
		private ?string $package_name = null;

		/** @var bool whether the cart ships as two parcels, one per line. */
		private bool $two_parcels = false;

		/** @var array<string, bool> the carrier method ids as the test found them. */
		private array $carrier_ids = [];

		protected function setUp(): void {
			parent::setUp();

			require_once dirname( __DIR__, 2 ) . '/_fixtures/switchable-carrier-method.php';

			\Woodev_Switchable_Carrier_Method::$down  = false;
			\Woodev_Switchable_Carrier_Method::$calls    = 0;
			\Woodev_Switchable_Carrier_Method::$down_for = null;
			$this->two_parcels                           = false;
			$this->package_name                          = null;
			Rate_Failure_Recovery::reset();

			$this->methods_filter = static function ( $methods ) {
				$methods[ \Woodev_Test_Shipping_Method::METHOD_ID ] = \Woodev_Switchable_Carrier_Method::class;

				return $methods;
			};
			add_filter( 'woocommerce_shipping_methods', $this->methods_filter, 99 );

			// This fixture loads its method class after its plugin was built, so the framework's «keep the chosen
			// carrier rate» filter never learned it. Declare it as a shipped carrier's is: below WooCommerce
			// 11.2.2 that filter is what keeps the posted rate on the retry.
			$this->carrier_ids = $this->carrier_ids_property()->getValue();
			$this->carrier_ids_property()->setValue(
				null,
				$this->carrier_ids + [ \Woodev_Test_Shipping_Method::METHOD_ID => true ]
			);

			$this->generation      = 0;
			$this->packages_filter = function ( $packages ) {
				if ( $this->two_parcels && 1 === count( $packages ) ) {
					$whole    = reset( $packages );
					$packages = [];

					foreach ( array_keys( $whole['contents'] ) as $index => $line ) {
						$packages[ $index ]                       = $whole;
						$packages[ $index ]['contents']           = [ $line => $whole['contents'][ $line ] ];
						$packages[ $index ]['woodev_test_parcel'] = 0 === $index ? 'first' : 'second';
					}
				}

				foreach ( array_keys( $packages ) as $key ) {
					$packages[ $key ]['woodev_test_generation'] = $this->generation;
				}

				return $packages;
			};
			add_filter( 'woocommerce_cart_shipping_packages', $this->packages_filter );
			// WooCommerce names the packages after that filter
			add_filter( 'woocommerce_shipping_package_name', [ $this, 'filter_package_name' ] );

			if ( null === WC()->cart ) {
				wc_load_cart();
			}

			update_option( 'woocommerce_shipping_debug_mode', 'no' );
			update_option( 'woocommerce_ship_to_countries', '' );
			update_option( 'woocommerce_bacs_settings', [ 'enabled' => 'yes' ] );
			WC()->payment_gateways()->init();

			$this->zone = new \WC_Shipping_Zone();
			$this->zone->set_zone_name( 'Rate failure zone' );
			$this->zone->add_location( 'RU', 'country' );
			$this->zone->save();

			// the flat rate first: it is what WooCommerce moves the buyer to
			$this->flat_rate   = 'flat_rate:' . $this->zone->add_shipping_method( 'flat_rate' );
			$this->pickup_rate = \Woodev_Test_Shipping_Method::METHOD_ID . ':' . $this->zone->add_shipping_method( \Woodev_Test_Shipping_Method::METHOD_ID );

			\WC_Cache_Helper::get_transient_version( 'shipping', true );
			WC()->shipping()->load_shipping_methods();

			$this->product = new \WC_Product_Simple();
			$this->product->set_name( 'Parcel' );
			$this->product->set_regular_price( '100' );
			$this->product->save();

			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $this->product->get_id() );

			foreach ( [ 'billing', 'shipping' ] as $type ) {
				WC()->customer->{"set_{$type}_first_name"}( 'Иван' );
				WC()->customer->{"set_{$type}_last_name"}( 'Иванов' );
				WC()->customer->{"set_{$type}_phone"}( '+7 900 000-00-00' );
				WC()->customer->{"set_{$type}_country"}( 'RU' );
				WC()->customer->{"set_{$type}_state"}( 'Омская область' );
				WC()->customer->{"set_{$type}_city"}( 'Омск' );
				WC()->customer->{"set_{$type}_postcode"}( '644000' );
				WC()->customer->{"set_{$type}_address_1"}( 'ул. Ленина, 1' );
			}
		}

		protected function tearDown(): void {
			remove_filter( 'woocommerce_shipping_methods', $this->methods_filter, 99 );
			remove_filter( 'woocommerce_cart_shipping_packages', $this->packages_filter );
			remove_filter( 'woocommerce_shipping_package_name', [ $this, 'filter_package_name' ] );
			$this->carrier_ids_property()->setValue( null, $this->carrier_ids );
			remove_all_filters( 'woocommerce_store_api_disable_nonce_check' );
			remove_action( 'shutdown', [ Rate_Failure_Recovery::class, 'forget_failed_rate_lists' ], Rate_Failure_Recovery::SHUTDOWN_PRIORITY );

			WC()->cart->empty_cart();
			WC()->session->set( 'chosen_shipping_methods', null );
			WC()->session->set( 'previous_shipping_methods', null );
			WC()->session->set( 'shipping_method_counts', null );
			WC()->session->set( 'shipping_for_package_0', null );
			WC()->session->set( 'shipping_for_package_1', null );
			WC()->session->set( 'chosen_payment_method', null );
			delete_option( 'woocommerce_cod_settings' );
			delete_option( 'woocommerce_bacs_settings' );
			WC()->payment_gateways()->init();
			WC()->session->set( 'refresh_totals', null );
			$this->zone->delete( true );
			Rate_Failure_Recovery::reset();
			\WC_Cache_Helper::get_transient_version( 'shipping', true );
			WC()->shipping()->reset_shipping();

			parent::tearDown();
		}

		/**
		 * @internal Hooked on `woocommerce_shipping_package_name`.
		 *
		 * @param mixed $name WooCommerce's name.
		 * @return mixed
		 */
		public function filter_package_name( $name ) {
			return $this->package_name ?? $name;
		}

		private function carrier_ids_property(): \ReflectionProperty {
			$property = new \ReflectionProperty( \Woodev\Framework\Shipping\Shipping_Plugin::class, 'carrier_method_ids' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}

			return $property;
		}

		/** What `shutdown` does before WooCommerce saves the session; the next call is a new request. */
		private function end_the_request(): void {
			$this->assertSame(
				Rate_Failure_Recovery::SHUTDOWN_PRIORITY,
				has_action( 'shutdown', [ Rate_Failure_Recovery::class, 'forget_failed_rate_lists' ] ),
				'the list is forgotten before the session is saved'
			);

			Rate_Failure_Recovery::forget_failed_rate_lists();
			remove_action( 'shutdown', [ Rate_Failure_Recovery::class, 'forget_failed_rate_lists' ], Rate_Failure_Recovery::SHUTDOWN_PRIORITY );
			Rate_Failure_Recovery::reset();
		}

		/** @return string[] the rate ids of the cart's first package after a calculation. */
		private function calculate(): array {
			WC()->cart->calculate_totals();

			return array_keys( WC()->shipping()->get_packages()[0]['rates'] ?? [] );
		}

		private function choose_pickup(): void {
			$this->assertContains( $this->pickup_rate, $this->calculate(), 'the healthy carrier offers pickup' );

			WC()->session->set( 'chosen_shipping_methods', [ $this->pickup_rate ] );
			$this->calculate();
		}

		/**
		 * A cache miss at the next calculation, with the carrier not answering. Not a shipping cache version
		 * bump: older WooCommerce versions it by the second, so a bump within one test can change nothing.
		 */
		private function take_the_carrier_down(): void {
			\Woodev_Switchable_Carrier_Method::$down = true;
			++$this->generation;
		}

		/**
		 * The classic submit up to the validation verdict: WooCommerce's own protected steps.
		 *
		 * @return \WP_Error
		 */
		private function submit_classic(): \WP_Error {
			$data = [
				'shipping_method'           => [ $this->pickup_rate ],
				'payment_method'            => 'bacs',
				'ship_to_different_address' => false,
				'shipping_country'          => 'RU',
				'billing_country'           => 'RU',
			];

			foreach ( [ 'first_name', 'last_name', 'company', 'email', 'phone', 'address_1', 'address_2', 'city', 'postcode', 'state' ] as $field ) {
				$data[ "billing_$field" ]  = 'email' === $field ? 'buyer@example.org' : (string) WC()->customer->{"get_billing_$field"}();
				$data[ "shipping_$field" ] = 'email' === $field ? '' : (string) WC()->customer->{"get_shipping_$field"}();
			}

			$errors = new \WP_Error();

			$this->checkout_step( 'update_session' )->invokeArgs( WC()->checkout(), [ $data ] );
			$this->checkout_step( 'validate_checkout' )->invokeArgs( WC()->checkout(), [ &$data, &$errors ] );

			return $errors;
		}

		private function checkout_step( string $name ): \ReflectionMethod {
			$method = new \ReflectionMethod( \WC_Checkout::class, $name );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			return $method;
		}

		public function test_without_the_recovery_woocommerce_keeps_the_failed_list(): void {

			// CONTROL: if the failed list were not sticky here, the tests below would prove nothing.
			remove_action( 'woodev_shipping_method_rate_calculation_failed', [ Rate_Failure_Recovery::class, 'remember_failure' ], 10 );

			try {
				$this->choose_pickup();
				$this->take_the_carrier_down();
				$this->assertNotContains( $this->pickup_rate, $this->calculate() );

				\Woodev_Switchable_Carrier_Method::$down  = false;
				\Woodev_Switchable_Carrier_Method::$calls = 0;

				$this->assertNotContains( $this->pickup_rate, $this->calculate() );
				$this->assertSame( 0, \Woodev_Switchable_Carrier_Method::$calls, 'the recovered carrier is never asked' );
			} finally {
				Rate_Failure_Recovery::register();
			}
		}

		public function test_the_next_calculation_asks_the_recovered_carrier_again(): void {

			$this->choose_pickup();
			$this->take_the_carrier_down();

			$this->assertSame( [ $this->flat_rate ], $this->calculate() );

			$calls_while_failing = \Woodev_Switchable_Carrier_Method::$calls;
			$this->calculate();
			$this->assertSame( $calls_while_failing, \Woodev_Switchable_Carrier_Method::$calls, 'one request does not ask a failing carrier twice' );

			$this->end_the_request();
			\Woodev_Switchable_Carrier_Method::$down = false;

			$this->assertContains( $this->pickup_rate, $this->calculate() );
			$this->assertSame( $calls_while_failing + 1, \Woodev_Switchable_Carrier_Method::$calls );
		}

		public function test_a_change_woocommerce_does_not_hash_leaves_the_failed_list_to_be_forgotten(): void {

			if ( version_compare( WC()->version, '11.0.0', '<' ) ) {
				$this->markTestSkipped( 'This WooCommerce hashes the whole package: no field can change under the same cache key.' );
			}

			$this->package_name = 'Parcel 1';
			$this->choose_pickup();
			$this->take_the_carrier_down();
			$this->calculate();
			// once more: the choice has moved off pickup, and the package settles
			$this->calculate();

			$calls              = \Woodev_Switchable_Carrier_Method::$calls;
			$this->package_name = 'Parcel 2';

			$this->assertSame( [ $this->flat_rate ], $this->calculate() );
			$this->assertSame( 'Parcel 2', WC()->shipping()->get_packages()[0]['package_name'], 'the metadata did change' );
			$this->assertSame( $calls, \Woodev_Switchable_Carrier_Method::$calls, 'WooCommerce served the failed list from its cache' );

			$this->end_the_request();
			\Woodev_Switchable_Carrier_Method::$down = false;

			$this->assertContains( $this->pickup_rate, $this->calculate() );
			$this->assertSame( $calls + 1, \Woodev_Switchable_Carrier_Method::$calls );
		}

		public function test_a_failing_classic_submit_is_explained_and_the_retry_accepts_the_posted_pickup_rate(): void {

			$this->choose_pickup();
			$this->take_the_carrier_down();

			$errors = $this->submit_classic();

			// nothing else stops this order: without the refusal it would be placed with the flat rate
			$this->assertSame( [ Rate_Failure_Recovery::ERROR_CODE ], $errors->get_error_codes() );
			$this->assertTrue( (bool) WC()->session->get( 'refresh_totals' ), 'the order form is told to refresh' );
			$this->assertSame( [ $this->flat_rate ], array_values( WC()->session->get( 'chosen_shipping_methods' ) ) );

			$this->end_the_request();
			WC()->session->set( 'refresh_totals', null );
			\Woodev_Switchable_Carrier_Method::$down = false;

			// the retry from the same, stale page: pickup is posted again
			$errors = $this->submit_classic();

			$this->assertSame( [], $errors->get_error_messages() );
			$this->assertSame( [ $this->pickup_rate ], array_values( WC()->session->get( 'chosen_shipping_methods' ) ) );
		}

		/**
		 * The block checkout's «place order», with the address the cart already holds.
		 *
		 * @param string $payment_method gateway id.
		 * @return array{0: int, 1: array<string, mixed>} status and body.
		 */
		private function submit_block( string $payment_method = 'bacs' ): array {

			if ( ! class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
				$this->markTestSkipped( 'This WooCommerce has no Store API.' );
			}

			add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );

			$address = [
				'first_name' => 'Иван',
				'last_name'  => 'Иванов',
				'address_1'  => 'ул. Ленина, 1',
				'city'       => 'Омск',
				'postcode'   => '644000',
				'country'    => 'RU',
				'state'      => 'Омская область',
			];

			$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body(
				(string) wp_json_encode(
					[
						'billing_address'  => $address + [ 'email' => 'buyer@example.org' ],
						'shipping_address' => $address,
						'payment_method'   => $payment_method,
					]
				)
			);

			$response = rest_do_request( $request );

			return [ $response->get_status(), (array) rest_get_server()->response_to_data( $response, false ) ];
		}

		/**
		 * @param array{0: int, 1: array<string, mixed>} $answer what {@see self::submit_block()} got.
		 */
		private function assert_refused_with_the_cart( array $answer ): void {
			[ $status, $body ] = $answer;
			$seen              = (string) wp_json_encode( [ $body['code'] ?? null, $body['message'] ?? null ] );

			$this->assertSame( 409, $status, $seen );
			$this->assertSame( Rate_Failure_Recovery::ERROR_CODE, $body['code'], $seen );
			$this->assertArrayHasKey( 'cart', $body['data'], $seen );
		}

		public function test_a_failing_block_submit_answers_409_with_the_cart_and_the_next_request_brings_the_rate_back(): void {

			$this->choose_pickup();
			$this->take_the_carrier_down();

			$this->assert_refused_with_the_cart( $this->submit_block() );

			$this->end_the_request();
			\Woodev_Switchable_Carrier_Method::$down = false;

			$this->assertContains( $this->pickup_rate, $this->calculate() );
		}

		public function test_a_block_submit_paying_on_delivery_for_the_lost_pickup_only_is_not_answered_as_a_payment_error(): void {

			update_option(
				'woocommerce_cod_settings',
				[
					'enabled'            => 'yes',
					'enable_for_methods' => [ $this->pickup_rate ],
				]
			);
			WC()->payment_gateways()->init();

			$this->choose_pickup();
			WC()->session->set( 'chosen_payment_method', 'cod' );
			$this->assertArrayHasKey( 'cod', WC()->payment_gateways()->get_available_payment_gateways(), 'cash on delivery is offered with pickup' );
			$this->take_the_carrier_down();

			$this->assert_refused_with_the_cart( $this->submit_block( 'cod' ) );
		}

		public function test_a_rate_that_fails_after_the_cart_validation_is_refused_before_the_payment_method(): void {

			update_option(
				'woocommerce_cod_settings',
				[
					'enabled'            => 'yes',
					'enable_for_methods' => [ $this->pickup_rate ],
				]
			);
			WC()->payment_gateways()->init();

			$this->choose_pickup();
			WC()->session->set( 'chosen_payment_method', 'cod' );

			// the miss comes only once the cart has been validated: the draft order's calculation meets it
			$late = function (): void {
				$this->take_the_carrier_down();
			};
			add_action( 'woocommerce_store_api_cart_errors', $late, PHP_INT_MAX );

			try {
				$this->assert_refused_with_the_cart( $this->submit_block( 'cod' ) );
			} finally {
				remove_action( 'woocommerce_store_api_cart_errors', $late, PHP_INT_MAX );
			}
		}

		public function test_a_block_submit_is_refused_when_one_of_two_parcels_loses_the_delivery_both_chose(): void {

			$second = new \WC_Product_Simple();
			$second->set_name( 'Second parcel' );
			$second->set_regular_price( '200' );
			$second->save();
			WC()->cart->add_to_cart( $second->get_id() );
			$this->two_parcels = true;

			$this->calculate();
			WC()->session->set( 'chosen_shipping_methods', [ $this->pickup_rate, $this->pickup_rate ] );
			$this->calculate();
			$this->assertSame( [ $this->pickup_rate, $this->pickup_rate ], array_values( WC()->session->get( 'chosen_shipping_methods' ) ) );

			\Woodev_Switchable_Carrier_Method::$down_for = 'second';
			$this->take_the_carrier_down();

			$this->assert_refused_with_the_cart( $this->submit_block() );
			$this->assertSame( [ $this->pickup_rate, $this->flat_rate ], array_values( WC()->session->get( 'chosen_shipping_methods' ) ) );
		}
	}
}
