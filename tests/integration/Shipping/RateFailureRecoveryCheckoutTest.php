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

	use Woodev\Framework\Shipping\Location\Location_Provider_Registry;
	use Woodev\Framework\Shipping\Location\Location_Record;
	use Woodev\Framework\Shipping\Pickup\Pickup_Selection_Service;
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

		/** @var \WC_Order|null the order the last submit reached WooCommerce's «order processed» with. */
		private ?\WC_Order $placed = null;

		protected function setUp(): void {
			parent::setUp();

			require_once dirname( __DIR__, 2 ) . '/_fixtures/switchable-carrier-method.php';

			\Woodev_Switchable_Carrier_Method::$down  = false;
			\Woodev_Switchable_Carrier_Method::$calls    = 0;
			\Woodev_Switchable_Carrier_Method::$down_for = null;
			$this->two_parcels                           = false;
			$this->package_name                          = null;
			Rate_Failure_Recovery::reset();
			$this->placed = null;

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
			WC()->cart->cart_context = 'shortcode';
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
			WC()->session->set( 'reload_checkout', null );
			WC()->session->set( 'order_awaiting_payment', null );
			WC()->session->set( 'store_api_draft_order', null );
			wc_clear_notices();
			$_POST    = [];
			$_REQUEST = [];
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

		public function test_a_posted_rate_that_is_not_listed_never_places_the_selected_one(): void {

			$this->drop_the_fixtures_checkout_rules();
			$this->choose_pickup();

			$answer = $this->place_classic_order( \Woodev_Test_Shipping_Method::METHOD_ID . ':999' );

			$this->assert_refused_by_the_framework_alone( $answer );
			$this->next_request();

			$this->assert_refused_by_the_framework_alone( $this->place_classic_order( \Woodev_Test_Shipping_Method::METHOD_ID . ':999' ) );
			$this->next_request();

			$shown = $this->selected();
			$this->assert_placed_with( $shown, $this->place_classic_order( $shown ) );
		}

		public function test_a_new_billing_city_offering_another_delivery_only_is_never_ordered_unasked(): void {

			$this->drop_the_fixtures_checkout_rules();
			update_option( 'woocommerce_ship_to_destination', 'billing_only' );

			$this->zone->set_zone_order( 10 );
			$this->zone->save();

			$pickup_only = new \WC_Shipping_Zone();
			$pickup_only->set_zone_name( 'Pickup only zone' );
			$pickup_only->add_location( '101000', 'postcode' );
			$pickup_only->save();
			$new_pickup = \Woodev_Test_Shipping_Method::METHOD_ID . ':' . $pickup_only->add_shipping_method( \Woodev_Test_Shipping_Method::METHOD_ID );

			\WC_Cache_Helper::get_transient_version( 'shipping', true );

			try {
				$this->calculate();
				WC()->session->set( 'chosen_shipping_methods', [ $this->flat_rate ] );
				$this->calculate();

				$moved = [ 'billing_postcode' => '101000' ];

				$this->assert_refused_by_the_framework_alone( $this->place_classic_order( [], 'bacs', $moved ) );
				$this->assertSame( $new_pickup, $this->selected() );
				$this->next_request();

				$this->assert_refused_by_the_framework_alone( $this->place_classic_order( [], 'bacs', $moved ) );
				$this->next_request();

				// the one delivery left, shown on the refreshed form and posted by it
				$this->assert_placed_with( $new_pickup, $this->place_classic_order( $new_pickup, 'bacs', $moved ) );
			} finally {
				$pickup_only->delete( true );
				delete_option( 'woocommerce_ship_to_destination' );
			}
		}

		/**
		 * The fixture plugin's own required field, locality and pickup point rules are not what most of these tests
		 * are about, and their orders must go through without a point. The hook table is restored after the test;
		 * {@see self::test_a_confirmed_pickup_point_survives_the_recovery_with_the_checkout_rules_on()} keeps them.
		 */
		private function drop_the_fixtures_checkout_rules(): void {
			remove_all_actions( 'woocommerce_checkout_process' );
			remove_all_actions( 'woocommerce_after_checkout_validation' );
			Rate_Failure_Recovery::register(); // the recovery's own listeners went with the fixture's
			remove_all_actions( 'woocommerce_store_api_checkout_update_order_from_request' );
			remove_all_actions( 'woocommerce_store_api_checkout_order_processed' );
			remove_all_actions( 'woocommerce_checkout_validate_order_before_payment' );
		}

		/** Cash on delivery for the carrier's pickup only, chosen with it. */
		private function choose_pickup_paying_on_delivery(): void {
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
		}

		/** The delivery selected for the cart's first package — what a refreshed order form shows. */
		private function selected(): string {
			return (string) ( WC()->session->get( 'chosen_shipping_methods' )[0] ?? '' );
		}

		/**
		 * Runs one of WooCommerce's AJAX checkout handlers and returns the JSON it answers with.
		 *
		 * @param callable $handler `process_checkout` or `update_order_review`.
		 * @return array<string, mixed>
		 */
		private function ajax( callable $handler ): array {
			$die   = static function () {
				return static function (): void {
					throw new \Error( 'woodev ajax answer' );
				};
			};
			$level = ob_get_level();

			add_filter( 'wp_doing_ajax', '__return_true' );
			add_filter( 'wp_die_ajax_handler', $die );
			ob_start();

			try {
				$handler();
				$this->fail( 'the handler did not answer' );
			} catch ( \Error $e ) {
				if ( 'woodev ajax answer' !== $e->getMessage() ) {
					throw $e;
				}

				return (array) json_decode( (string) ob_get_contents(), true );
			} finally {
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}

				remove_filter( 'wp_doing_ajax', '__return_true' );
				remove_filter( 'wp_die_ajax_handler', $die );
			}

			return [];
		}

		/**
		 * The classic order form's refresh (`update_order_review`), posting the delivery it currently shows.
		 *
		 * @param string|string[] $shipping_method the delivery posted for the package, or for each of them.
		 * @return string the order table the form is redrawn with.
		 */
		private function refresh_classic( $shipping_method, string $payment_method = 'bacs' ): string {
			$_POST = [
				'security'         => wp_create_nonce( 'update-order-review' ),
				'shipping_method'  => (array) $shipping_method,
				'payment_method'   => $payment_method,
				'country'          => WC()->customer->get_billing_country(),
				'state'            => WC()->customer->get_billing_state(),
				'postcode'         => WC()->customer->get_billing_postcode(),
				'city'             => WC()->customer->get_billing_city(),
				'address'          => WC()->customer->get_billing_address_1(),
				'has_full_address' => '1',
			];

			$_REQUEST = $_POST;

			$answer = $this->ajax( [ \WC_AJAX::class, 'update_order_review' ] );

			return (string) ( $answer['fragments']['.woocommerce-checkout-review-order-table'] ?? '' );
		}

		/**
		 * The classic «place order», through the whole of `WC_Checkout::process_checkout()`. An order that gets
		 * through is stopped before its payment, and is in {@see self::$placed}.
		 *
		 * @param string|string[]       $shipping_method the delivery posted for the package, or for each of them.
		 * @param array<string, string> $fields          further posted fields.
		 * @return array<string, mixed> the AJAX answer of a refused order; empty for a placed one.
		 */
		private function place_classic_order( $shipping_method, string $payment_method = 'bacs', array $fields = [] ): array {
			$_POST = [
				'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ),
				'shipping_method'                    => (array) $shipping_method,
				'payment_method'                     => $payment_method,
			];

			foreach ( [ 'first_name', 'last_name', 'phone', 'address_1', 'city', 'postcode', 'state', 'country' ] as $field ) {
				$_POST[ "billing_$field" ] = (string) WC()->customer->{"get_billing_$field"}();
			}

			$_POST['billing_email'] = 'buyer@example.org';
			$_POST                  = array_merge( $_POST, $fields );
			$_REQUEST               = $_POST;
			$this->placed           = null;

			wc_clear_notices();

			return $this->until_an_order_is_processed(
				'woocommerce_checkout_order_processed',
				function (): array {
					return $this->ajax( [ WC()->checkout(), 'process_checkout' ] );
				}
			);
		}

		/**
		 * Runs a submit, stopping an order that gets through at `$hook` — before its payment and e-mails.
		 *
		 * @param string   $hook   WooCommerce's «order processed» action of this checkout.
		 * @param callable $submit the submit.
		 * @return array<mixed> the submit's answer; empty when an order was processed.
		 */
		private function until_an_order_is_processed( string $hook, callable $submit ): array {
			$stop = function ( $first, $second = null, $third = null ): void {
				$order        = $first instanceof \WC_Order ? $first : $third;
				$this->placed = $order;

				throw new \Error( 'woodev order processed' );
			};
			add_action( $hook, $stop, PHP_INT_MAX, 3 );

			try {
				return $submit();
			} catch ( \Error $e ) {
				if ( 'woodev order processed' !== $e->getMessage() ) {
					throw $e;
				}

				return [];
			} finally {
				remove_action( $hook, $stop, PHP_INT_MAX );
			}
		}

		/** @param array<string, mixed> $answer a refused classic order. */
		private function assert_refused_by_the_framework_alone( array $answer ): void {
			$this->assertNull( $this->placed, 'no order is placed' );
			$this->assertSame( 'failure', $answer['result'] ?? null );

			// a reload keeps the notices for the new page; otherwise they are printed into the answer
			$said = $answer['reload'] ? array_column( wc_get_notices( 'error' ), 'notice' ) : [ (string) $answer['messages'] ];
			$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( implode( ' ', $said ) ) ) );

			// one sentence, the framework's: whatever else WooCommerce says would be part of the text
			$this->assertMatchesRegularExpression( '/^(The cost of the chosen delivery method|Your chosen delivery method is)[^.]*\.[^.]*\.$/', $text );
		}

		private function assert_placed_with( string $rate_id, array $answer ): void {
			$this->assertInstanceOf( \WC_Order::class, $this->placed, (string) wp_json_encode( $answer ) );

			$shipping = array_values( $this->placed->get_shipping_methods() );

			$this->assertSame( $rate_id, $shipping[0]->get_method_id() . ':' . $shipping[0]->get_instance_id() );
		}

		/** Ends a request that may or may not have met a failing carrier. */
		private function next_request(): void {
			if ( false === has_action( 'shutdown', [ Rate_Failure_Recovery::class, 'forget_failed_rate_lists' ] ) ) {
				Rate_Failure_Recovery::reset();

				return;
			}

			$this->end_the_request();
		}

		/** The stand's sequence up to the second click: refused, the carrier recovers, the form refreshes. */
		private function lose_the_pickup_on_a_classic_submit(): void {
			$this->drop_the_fixtures_checkout_rules();
			$this->choose_pickup_paying_on_delivery();
			$this->take_the_carrier_down();

			$answer = $this->place_classic_order( $this->pickup_rate, 'cod' );

			// card #2126, item 1: the framework's sentence instead of «Invalid payment method», not after it
			$this->assert_refused_by_the_framework_alone( $answer );
			$this->assertTrue( $answer['refresh'] );
			$this->assertSame( $this->flat_rate, $this->selected() );

			$this->next_request();
		}

		public function test_an_unchanged_second_classic_submit_does_not_place_the_other_delivery(): void {

			$this->lose_the_pickup_on_a_classic_submit();
			\Woodev_Switchable_Carrier_Method::$down = false;
			// the refresh the refusal asks for, from the form as it was: WooCommerce keeps the courier selected
			$this->refresh_classic( $this->pickup_rate );
			$this->next_request();

			if ( version_compare( WC()->version, '11.2.2', '<' ) ) {
				// this WooCommerce takes the posted rate back without asking whether it was listed
				$this->assertSame( $this->pickup_rate, $this->selected() );
				$this->assert_placed_with( $this->pickup_rate, $this->place_classic_order( $this->selected(), 'cod' ) );

				return;
			}

			$this->assertSame( $this->flat_rate, $this->selected() );
			$answer = $this->place_classic_order( $this->selected() );

			$this->assert_refused_by_the_framework_alone( $answer );
			$this->assertTrue( $answer['reload'], 'the page is reloaded to show the restored choice' );
			$this->assertSame( $this->pickup_rate, $this->selected() );
			$this->next_request();

			// the reloaded page refreshes itself, then the buyer repeats the order
			$this->refresh_classic( $this->pickup_rate, 'cod' );
			$this->next_request();

			$this->assert_placed_with( $this->pickup_rate, $this->place_classic_order( $this->pickup_rate, 'cod' ) );
		}

		public function test_a_carrier_recovering_after_the_form_refresh_still_does_not_lose_the_pickup(): void {

			$this->lose_the_pickup_on_a_classic_submit();
			$this->refresh_classic( $this->pickup_rate );
			$this->next_request();
			\Woodev_Switchable_Carrier_Method::$down = false;

			$answer = $this->place_classic_order( $this->flat_rate );

			$this->assert_refused_by_the_framework_alone( $answer );
			$this->assertTrue( $answer['reload'] );
			$this->assertSame( $this->pickup_rate, $this->selected() );
		}

		public function test_reselecting_pickup_before_the_second_classic_submit_places_it(): void {

			$this->lose_the_pickup_on_a_classic_submit();
			\Woodev_Switchable_Carrier_Method::$down = false;
			$this->refresh_classic( $this->pickup_rate );
			$this->next_request();

			// the buyer picks pickup again
			$this->refresh_classic( $this->pickup_rate, 'cod' );
			$this->assertSame( $this->pickup_rate, $this->selected() );
			$this->next_request();

			$this->assert_placed_with( $this->pickup_rate, $this->place_classic_order( $this->pickup_rate, 'cod' ) );
		}

		public function test_a_delivery_the_buyer_then_picks_themselves_is_placed(): void {

			$this->lose_the_pickup_on_a_classic_submit();
			\Woodev_Switchable_Carrier_Method::$down = false;
			$this->refresh_classic( $this->pickup_rate );
			$this->next_request();
			$this->assert_refused_by_the_framework_alone( $this->place_classic_order( $this->flat_rate ) );
			$this->next_request();

			// the reloaded page shows pickup; the buyer clicks the courier
			$this->refresh_classic( $this->pickup_rate, 'cod' );
			$this->next_request();
			$this->refresh_classic( $this->flat_rate );
			$this->next_request();

			$this->assert_placed_with( $this->flat_rate, $this->place_classic_order( $this->flat_rate ) );
		}

		public function test_while_the_carrier_stays_down_every_unchanged_classic_repeat_is_refused(): void {

			$this->lose_the_pickup_on_a_classic_submit();
			$this->refresh_classic( $this->pickup_rate );
			$this->next_request();

			foreach ( [ 'second', 'third', 'fourth' ] as $submit ) {
				$answer = $this->place_classic_order( $this->flat_rate );

				$this->assert_refused_by_the_framework_alone( $answer );
				$this->assertTrue( $answer['refresh'], $submit );
				$this->assertSame( $this->flat_rate, $this->selected(), $submit );
				$this->next_request();
				$this->refresh_classic( $this->flat_rate );
				$this->next_request();
			}
		}

		public function test_another_delivery_picked_while_the_carrier_stays_down_is_the_one_ordered(): void {

			$other = 'flat_rate:' . $this->zone->add_shipping_method( 'flat_rate' );

			$this->lose_the_pickup_on_a_classic_submit();
			$this->refresh_classic( $this->pickup_rate );
			$this->next_request();
			$answer = $this->place_classic_order( $this->flat_rate );
			$this->assert_refused_by_the_framework_alone( $answer );
			$this->assertStringContainsString( 'choose it and place the order again', (string) $answer['messages'] );
			$this->next_request();
			$this->refresh_classic( $this->flat_rate );
			$this->next_request();

			// the buyer clicks the other radio
			$this->refresh_classic( $other );
			$this->next_request();

			$this->assert_placed_with( $other, $this->place_classic_order( $other ) );
		}

		/**
		 * A lone rate is a hidden input: the form posts it with every change, and none of those is a pick. The way
		 * on is another cart — or the lost delivery coming back.
		 */
		public function test_a_lone_remaining_delivery_is_never_taken_as_a_pick_on_the_classic_form(): void {

			$this->lose_the_pickup_on_a_classic_submit();
			$table = $this->refresh_classic( $this->pickup_rate );
			$this->next_request();
			$this->assertStringContainsString( 'type="hidden" name="shipping_method[0]"', $table, 'nothing for the buyer to click' );

			// the buyer edits the address and the payment method: the form posts the hidden delivery each time
			WC()->customer->set_billing_address_1( 'ул. Мира, 7' );
			WC()->customer->set_shipping_address_1( 'ул. Мира, 7' );
			$this->refresh_classic( $this->flat_rate, '' );
			$this->next_request();
			$this->refresh_classic( $this->flat_rate );
			$this->next_request();

			foreach ( [ 'second', 'third' ] as $submit ) {
				$answer = $this->place_classic_order( $this->flat_rate );

				$this->assert_refused_by_the_framework_alone( $answer );
				$this->assertStringContainsString( 'remove all items from the cart and add them again', (string) $answer['messages'], $submit );
				$this->next_request();
			}

			$this->empty_the_cart_and_fill_it_again();
			$this->refresh_classic( $this->flat_rate );
			$this->next_request();

			$this->assert_placed_with( $this->flat_rate, $this->place_classic_order( $this->flat_rate ) );
		}

		/** The buyer removes every item, one by one as the cart page does, and adds the goods again. */
		private function empty_the_cart_and_fill_it_again(): void {

			foreach ( array_keys( WC()->cart->get_cart() ) as $line ) {
				WC()->cart->remove_cart_item( $line );
			}

			$this->next_request();
			WC()->cart->add_to_cart( $this->product->get_id() );
			$this->calculate();
			$this->next_request();
		}

		/** @param array{0: int, 1: array<string, mixed>} $answer a refused block order. */
		private function selected_in_the_answer( array $answer ): array {
			$body     = (array) json_decode( (string) wp_json_encode( $answer[1] ), true );
			$selected = [];

			foreach ( $body['data']['cart']['shipping_rates'][0]['shipping_rates'] ?? [] as $rate ) {
				if ( $rate['selected'] ) {
					$selected[] = $rate['rate_id'];
				}
			}

			return $selected;
		}

		/**
		 * The block «place order» that may get through: stopped before its payment, as the classic one is.
		 *
		 * @return array{0: int, 1: array<string, mixed>}|array{} a refusal; empty when the order was processed.
		 */
		private function place_block_order( string $payment_method ): array {
			$this->placed = null;

			return $this->until_an_order_is_processed(
				'woocommerce_store_api_checkout_order_processed',
				function () use ( $payment_method ): array {
					return $this->submit_block( $payment_method );
				}
			);
		}

		/** The stand's sequence on the block checkout up to the second click. */
		private function lose_the_pickup_on_a_block_submit(): void {
			$this->drop_the_fixtures_checkout_rules();
			$this->choose_pickup_paying_on_delivery();
			$this->take_the_carrier_down();

			$this->assert_refused_with_the_cart( $this->place_block_order( 'cod' ) );
			$this->assertSame( $this->flat_rate, $this->selected() );

			$this->next_request();
		}

		public function test_an_unchanged_second_block_submit_does_not_place_the_other_delivery(): void {

			// a price of its own, so that totals left over from the other delivery show
			update_option(
				'woocommerce_flat_rate_' . explode( ':', $this->flat_rate )[1] . '_settings',
				[
					'title'      => 'Flat',
					'cost'       => '10',
					'tax_status' => 'none',
				]
			);
			$this->lose_the_pickup_on_a_block_submit();
			\Woodev_Switchable_Carrier_Method::$down = false;

			// the form shows the courier, so cash on delivery is gone from it
			$answer = $this->place_block_order( 'bacs' );

			$this->assertNull( $this->placed, 'no order is placed' );
			$this->assert_refused_with_the_cart( $answer );
			$this->assertSame( [ $this->pickup_rate ], $this->selected_in_the_answer( $answer ), 'the cart answers with pickup selected' );
			$this->assert_the_answered_totals_include_the_selected_delivery( $answer );
			$this->next_request();

			$this->assert_placed_with( $this->pickup_rate, $this->place_block_order( 'cod' ) );
		}

		/** The block checkout's rate selection, a request of its own. */
		private function select_block_rate( string $rate_id ): void {
			add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );

			$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/select-shipping-rate' );
			$request->set_param( 'package_id', 0 );
			$request->set_param( 'rate_id', $rate_id );

			$this->assertSame( 200, rest_do_request( $request )->get_status() );
			$this->assertSame( $rate_id, $this->selected() );
			$this->next_request();
		}

		public function test_reselecting_pickup_before_the_second_block_submit_places_it(): void {

			$this->lose_the_pickup_on_a_block_submit();
			\Woodev_Switchable_Carrier_Method::$down = false;
			$this->calculate();

			$this->select_block_rate( $this->pickup_rate );

			$this->assert_placed_with( $this->pickup_rate, $this->place_block_order( 'cod' ) );
		}

		public function test_a_rate_the_buyer_then_selects_on_the_block_checkout_is_placed(): void {

			$this->lose_the_pickup_on_a_block_submit();
			\Woodev_Switchable_Carrier_Method::$down = false;
			$this->assert_refused_with_the_cart( $this->place_block_order( 'bacs' ) );
			$this->next_request();

			$this->select_block_rate( $this->flat_rate );

			$this->assert_placed_with( $this->flat_rate, $this->place_block_order( 'bacs' ) );
		}

		public function test_while_the_carrier_stays_down_every_unchanged_block_repeat_is_refused(): void {

			$this->lose_the_pickup_on_a_block_submit();

			foreach ( [ 'second', 'third', 'fourth' ] as $submit ) {
				$answer = $this->place_block_order( 'bacs' );

				$this->assertNull( $this->placed, $submit );
				$this->assert_refused_with_the_cart( $answer );
				$this->next_request();
			}
		}

		public function test_another_rate_selected_while_the_carrier_stays_down_is_the_one_ordered_on_the_block_checkout(): void {

			$other = 'flat_rate:' . $this->zone->add_shipping_method( 'flat_rate' );

			$this->lose_the_pickup_on_a_block_submit();
			$this->assert_refused_with_the_cart( $this->place_block_order( 'bacs' ) );
			$this->next_request();

			$this->select_block_rate( $other );

			$this->assert_placed_with( $other, $this->place_block_order( 'bacs' ) );
		}

		public function test_selecting_the_lone_remaining_rate_again_is_no_pick_on_the_block_checkout(): void {

			$this->lose_the_pickup_on_a_block_submit();
			$this->select_block_rate( $this->flat_rate );

			foreach ( [ 'second', 'third' ] as $submit ) {
				$answer = $this->place_block_order( 'bacs' );

				$this->assertNull( $this->placed, $submit );
				$this->assert_refused_with_the_cart( $answer );
				$this->assertStringContainsString( 'remove all items from the cart and add them again', (string) $answer[1]['message'], $submit );
				$this->next_request();
			}

			$this->empty_the_cart_and_fill_it_again();

			$this->assert_placed_with( $this->flat_rate, $this->place_block_order( 'bacs' ) );
		}

		/** @param array{0: int, 1: array<string, mixed>} $answer a refused block order. */
		private function assert_the_answered_totals_include_the_selected_delivery( array $answer ): void {
			$cart   = ( (array) json_decode( (string) wp_json_encode( $answer[1] ), true ) )['data']['cart'];
			$totals = $cart['totals'];
			$price  = null;

			foreach ( $cart['shipping_rates'][0]['shipping_rates'] as $rate ) {
				if ( $rate['selected'] ) {
					$price = (int) $rate['price'];
				}
			}

			$this->assertNotSame( 1000, $price, 'the two deliveries cost differently' );
			$this->assertSame( $price, (int) $totals['total_shipping'] );
			$this->assertSame( (int) $totals['total_items'] + $price + (int) $totals['total_tax'], (int) $totals['total_price'] );
		}

		/**
		 * The classic cart page's delivery radios: WooCommerce's AJAX action with the framework on it. Core's own
		 * handler is replayed rather than run: it defines `WOOCOMMERCE_CART`, which would make every later test of
		 * the run a cart page.
		 */
		private function select_on_the_cart_page( string $rate_id ): void {
			$core = [ \WC_AJAX::class, 'update_shipping_method' ];

			$this->assertSame( 10, has_action( 'wc_ajax_update_shipping_method', $core ), 'core stores the pick after the framework has seen it' );
			remove_action( 'wc_ajax_update_shipping_method', $core );

			$replay = static function (): void {
				check_ajax_referer( 'update-shipping-method', 'security' );

				$chosen = WC()->session->get( 'chosen_shipping_methods' );

				foreach ( wc_clean( wp_unslash( $_POST['shipping_method'] ) ) as $key => $value ) {
					if ( ! method_exists( '\Automattic\WooCommerce\Utilities\ShippingUtil', 'is_shipping_rate_listed' ) || \Automattic\WooCommerce\Utilities\ShippingUtil::is_shipping_rate_listed( $key, $value ) ) {
						$chosen[ $key ] = $value;
					}
				}

				WC()->session->set( 'chosen_shipping_methods', $chosen );
				WC()->cart->calculate_totals();
			};
			add_action( 'wc_ajax_update_shipping_method', $replay );

			$_POST    = [
				'security'        => wp_create_nonce( 'update-shipping-method' ),
				'shipping_method' => [ $rate_id ],
			];
			$_REQUEST = $_POST;

			do_action( 'wc_ajax_update_shipping_method' );

			$this->assertSame( $rate_id, $this->selected() );
			$this->next_request();
		}

		public function test_a_delivery_picked_on_the_cart_page_is_the_one_ordered(): void {

			$other = 'flat_rate:' . $this->zone->add_shipping_method( 'flat_rate' );

			$this->lose_the_pickup_on_a_classic_submit();
			\Woodev_Switchable_Carrier_Method::$down = false;
			$this->refresh_classic( $this->pickup_rate );
			$this->next_request();

			$this->select_on_the_cart_page( $other );

			$this->assert_placed_with( $other, $this->place_classic_order( $other ) );
		}

		/** @return array<string, array{0: bool}> */
		public function carts_that_are_another_purchase(): array {
			return [
				'the last item removed, then the same product added' => [ true ],
				'the goods replaced by another product'              => [ false ],
			];
		}

		/**
		 * @dataProvider carts_that_are_another_purchase
		 *
		 * @param bool $emptied whether the old goods leave before the new ones arrive.
		 */
		public function test_a_lost_delivery_does_not_follow_the_buyer_into_another_purchase( bool $emptied ): void {

			$this->lose_the_pickup_on_a_classic_submit();
			\Woodev_Switchable_Carrier_Method::$down = false;
			$old = array_keys( WC()->cart->get_cart() );

			if ( $emptied ) {
				WC()->cart->remove_cart_item( $old[0] );
				WC()->cart->add_to_cart( $this->product->get_id() );
			} else {
				$next = new \WC_Product_Simple();
				$next->set_name( 'Another purchase' );
				$next->set_regular_price( '300' );
				$next->save();
				WC()->cart->add_to_cart( $next->get_id() );
				WC()->cart->remove_cart_item( $old[0] );
			}

			$this->calculate();
			$this->next_request();
			$this->refresh_classic( $this->flat_rate );
			$this->next_request();

			$this->assert_placed_with( $this->flat_rate, $this->place_classic_order( $this->flat_rate ) );
		}

		public function test_a_confirmed_pickup_point_survives_the_recovery_with_the_checkout_rules_on(): void {

			// the buyer's town, picked from the suggestions: what a confirmed point is remembered under
			update_option( 'woocommerce_default_country', 'RU' );
			// a token only makes the provider answer for its records; nothing here asks it anything
			update_option( 'woodev_location_token', 'test-integration-token' );
			Location_Provider_Registry::instance()->reset_for_tests();
			Location_Provider_Registry::instance()->declare_needed();
			Location_Provider_Registry::instance()->collect();

			$handler = woodev_test_shipping_method_plugin()->get_pickup_handler();
			$source  = new \ReflectionProperty( $handler, 'source' );
			if ( PHP_VERSION_ID < 80100 ) {
				$source->setAccessible( true );
			}
			$original = $source->getValue( $handler );
			$points   = new \Woodev_Test_Bulk_Point_Source();
			$source->setValue( $handler, $points );

			try {
				foreach ( [ 'billing', 'shipping' ] as $type ) {
					WC()->customer->{"set_{$type}_state"}( 'Москва' );
					WC()->customer->{"set_{$type}_city"}( 'Москва' );
				}

				// the return value only says whether a guest's session cookie will outlive the request
				woodev_test_shipping_method_plugin()->get_location_service()->set_customer_record(
					Location_Record::from_array(
						[
							'key'         => 'dadata:fias-1',
							'provider_id' => 'dadata',
							'level'       => 'settlement',
							'country'     => 'RU',
							'settlement'  => [
								'name' => 'Москва',
								'type' => 'г',
							],
							'label'       => 'г Москва',
						]
					)
				);

				$this->choose_pickup_paying_on_delivery();

				$verdict = Pickup_Selection_Service::confirm(
					$points->fetch_details( 'FIX-BULK-1' ),
					[
						'field_id'       => 'carrier_pickup_point',
						'method_id'      => \Woodev_Test_Shipping_Method::METHOD_ID,
						'payment_method' => 'cod',
						'cart_weight'    => 0,
					]
				);
				$this->assertTrue( $verdict['allowed'] );
				$this->assertSame( 'FIX-BULK-1', $handler->selected_point_for_method( \Woodev_Test_Shipping_Method::METHOD_ID ) );
				$this->calculate();

				// the form keeps posting the point's hidden field whatever delivery is selected
				$form = [
					'billing_address_2'    => 'Москва',
					'carrier_pickup_point' => 'FIX-BULK-1',
				];

				$this->take_the_carrier_down();
				$this->assert_refused_by_the_framework_alone( $this->place_classic_order( $this->pickup_rate, 'cod', $form ) );
				$this->end_the_request();

				\Woodev_Switchable_Carrier_Method::$down = false;
				$this->refresh_classic( $this->pickup_rate );
				$this->next_request();

				// below 11.2.2 the refresh itself takes the posted pickup back
				if ( version_compare( WC()->version, '11.2.2', '>=' ) ) {
					$answer = $this->place_classic_order( $this->selected(), 'bacs', $form );
					$this->assert_refused_by_the_framework_alone( $answer );
					$this->assertTrue( $answer['reload'] );
					$this->next_request();

					// the reloaded page
					$this->refresh_classic( $this->pickup_rate, 'cod' );
					$this->next_request();
				}

				$this->assertSame( $this->pickup_rate, $this->selected() );
				$this->assertSame( 'FIX-BULK-1', $handler->selected_point_for_method( \Woodev_Test_Shipping_Method::METHOD_ID ), 'the point is kept' );

				$this->assert_placed_with( $this->pickup_rate, $this->place_classic_order( $this->pickup_rate, 'cod', $form ) );

				$order = wc_get_order( $this->placed->get_id() );

				$this->assertSame( 'cod', $order->get_payment_method() );
				$this->assertSame( 'FIX-BULK-1', $order->get_meta( 'carrier_pickup_point' ), 'the point is on the order' );
			} finally {
				$source->setValue( $handler, $original );
				WC()->session->set( 'woodev_customer_location', null );
				WC()->session->set( 'woodev_test_provider_pickup_selection', null );
				Location_Provider_Registry::instance()->reset_for_tests();
			}
		}

		/** A second product, shipped as a parcel of its own, and both parcels choosing the carrier's pickup. */
		private function two_parcels_choosing_pickup(): void {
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
		}

		/** Whether the cart's hold is set. */
		private function is_held(): bool {
			return null !== WC()->session->get( 'woodev_shipping_lost_choices' );
		}

		/**
		 * The second parcel loses its pickup and the first one's goods leave the cart: the second parcel is package
		 * 0 now, with the carrier still down.
		 */
		private function lose_the_second_parcel_then_remove_the_first(): void {
			$this->drop_the_fixtures_checkout_rules();
			$this->two_parcels_choosing_pickup();
			$lines = array_keys( WC()->cart->get_cart() );

			\Woodev_Switchable_Carrier_Method::$down_for = 'second';
			$this->take_the_carrier_down();
			$this->refuse_the_first_submit();
			$this->assertTrue( $this->is_held() );
			$this->next_request();

			// the splitter now names the remaining goods the first parcel, so the carrier is down for all
			\Woodev_Switchable_Carrier_Method::$down_for = null;
			WC()->cart->remove_cart_item( $lines[0] );
			$this->calculate();
			$this->next_request();

			$this->assertSame( 1, count( WC()->cart->get_cart() ) );
			$this->assertSame( $this->flat_rate, $this->selected() );
		}

		/** @var string the checkout under test, `classic` or `block` */
		private string $first_submit = 'classic';

		private function refuse_the_first_submit(): void {

			if ( 'classic' === $this->first_submit ) {
				$this->assert_refused_by_the_framework_alone( $this->place_classic_order( [ $this->pickup_rate, $this->pickup_rate ] ) );
			} else {
				$this->assert_refused_with_the_cart( $this->place_block_order( 'bacs' ) );
			}
		}

		public function test_a_classic_hold_follows_its_goods_when_the_other_parcel_is_removed(): void {

			$this->lose_the_second_parcel_then_remove_the_first();

			// the pickup is still unavailable and the courier is what the form shows: nothing was picked
			$answer = $this->place_classic_order( $this->flat_rate );

			$this->assert_refused_by_the_framework_alone( $answer );
			$this->assertTrue( $this->is_held() );
		}

		public function test_a_classic_pick_after_the_other_parcel_is_removed_is_the_one_ordered(): void {

			$other = 'flat_rate:' . $this->zone->add_shipping_method( 'flat_rate' );
			$this->lose_the_second_parcel_then_remove_the_first();
			// the checkout page drawn for the one parcel left: the remaining goods are package 0 now
			$this->refresh_classic( $this->flat_rate );
			$this->next_request();

			// the buyer clicks the other radio before pressing the button again
			$this->refresh_classic( $other );
			$this->next_request();

			$this->assert_placed_with( $other, $this->place_classic_order( $other ) );
		}

		public function test_a_block_hold_follows_its_goods_when_the_other_parcel_is_removed(): void {

			$this->first_submit = 'block';
			$this->lose_the_second_parcel_then_remove_the_first();

			$this->assert_refused_with_the_cart( $this->place_block_order( 'bacs' ) );
			$this->assertNull( $this->placed, 'no order is placed' );
			$this->assertTrue( $this->is_held() );
		}

		public function test_a_block_pick_after_the_other_parcel_is_removed_is_the_one_ordered(): void {

			$other = 'flat_rate:' . $this->zone->add_shipping_method( 'flat_rate' );
			$this->first_submit = 'block';
			$this->lose_the_second_parcel_then_remove_the_first();

			$this->select_block_rate( $other );

			$this->assert_placed_with( $other, $this->place_block_order( 'bacs' ) );
		}

		public function test_goods_split_into_two_parcels_after_the_loss_stay_refused_until_each_parcel_gets_a_pick(): void {

			$other = 'flat_rate:' . $this->zone->add_shipping_method( 'flat_rate' );
			$this->drop_the_fixtures_checkout_rules();
			$second = new \WC_Product_Simple();
			$second->set_name( 'Second parcel' );
			$second->set_regular_price( '200' );
			$second->save();
			WC()->cart->add_to_cart( $second->get_id() );

			// one parcel at first: it loses the pickup
			$this->choose_pickup();
			$this->take_the_carrier_down();
			$this->assert_refused_by_the_framework_alone( $this->place_classic_order( $this->pickup_rate ) );
			$this->next_request();

			// the shipment is split in two, and nothing was picked
			$this->two_parcels = true;
			$this->calculate();
			$this->next_request();
			$this->assertCount( 2, WC()->shipping()->get_packages() );

			$this->assert_refused_by_the_framework_alone( $this->place_classic_order( [ $this->flat_rate, $this->flat_rate ] ) );
			$this->next_request();
			$this->assert_refused_by_the_framework_alone( $this->place_classic_order( [ $this->flat_rate, $this->flat_rate ] ) );
			$this->next_request();

			// a pick on one parcel answers for that parcel alone (#2129)
			$this->refresh_classic( [ $other, $this->flat_rate ] );
			$this->next_request();
			$this->assert_refused_by_the_framework_alone( $this->place_classic_order( [ $other, $this->flat_rate ] ) );
			$this->next_request();

			$this->refresh_classic( [ $other, $other ] );
			$this->next_request();

			$this->assert_placed_with( $other, $this->place_classic_order( [ $other, $other ] ) );
		}

		public function test_a_rate_selected_after_a_coupon_moved_the_selection_is_a_pick_on_the_block_checkout(): void {

			$free = 'free_shipping:' . $this->zone->add_shipping_method( 'free_shipping' );
			update_option(
				'woocommerce_free_shipping_' . explode( ':', $free )[1] . '_settings',
				[
					'title'    => 'Free',
					'requires' => 'coupon',
				]
			);
			$coupon = new \WC_Coupon();
			$coupon->set_code( 'freeship' );
			$coupon->set_discount_type( 'fixed_cart' );
			$coupon->set_amount( 0 );
			$coupon->set_free_shipping( true );
			$coupon->save();

			$this->lose_the_pickup_on_a_block_submit();
			$this->assertSame( $this->flat_rate, $this->selected() );

			// the coupon brings free shipping in, and WooCommerce selects it for the buyer
			$this->assertTrue( WC()->cart->apply_coupon( 'freeship' ) );
			$this->calculate();
			$this->assertSame( $free, $this->selected() );
			$this->next_request();

			// the buyer chooses the rate the refusal had left them on
			$this->select_block_rate( $this->flat_rate );

			$this->assert_placed_with( $this->flat_rate, $this->place_block_order( 'bacs' ) );
		}
	}
}
