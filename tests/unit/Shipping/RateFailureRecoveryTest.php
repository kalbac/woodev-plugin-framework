<?php
/**
 * Rate_Failure_Recovery (#2121): a failed carrier call must not stick to the WooCommerce session.
 *
 * WooCommerce is not loaded here, so the shipping method, the session and the rate-cache branch are stand-ins; the
 * sequence against the real ones is `tests/integration/Shipping/RateFailureRecoveryCheckoutTest.php`.
 *
 * Every test runs in its own process: defining `WC()` and the WooCommerce class stubs would leak into the suite.
 *
 * @package Woodev\Tests\Unit\Shipping
 */

namespace Woodev\Tests\Unit\Shipping {

	use Brain\Monkey\Actions;
	use Brain\Monkey\Filters;
	use Brain\Monkey\Functions;
	use Woodev\Framework\Shipping\Rate_Failure_Recovery;
	use Woodev\Tests\Unit\TestCase;

	/**
	 * `WC_Session` as far as the recovery reads it: `set( $key, null )` removes the key.
	 */
	final class Rate_Failure_Session {

		/** @var array<string, mixed> */
		public array $data = [];

		/**
		 * @param string $key session key.
		 * @return mixed
		 */
		public function get( string $key ) {
			return $this->data[ $key ] ?? null;
		}

		/**
		 * @param string $key   session key.
		 * @param mixed  $value value; `null` removes the key.
		 */
		public function set( string $key, $value ): void {
			if ( null === $value ) {
				unset( $this->data[ $key ] );

				return;
			}

			$this->data[ $key ] = $value;
		}
	}

	/**
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	class RateFailureRecoveryTest extends TestCase {

		private const PICKUP  = 'carrier_pickup:1';
		private const COURIER = 'carrier_courier:2';

		private Rate_Failure_Session $session;

		/** @var array<int|string, array<string, mixed>> what `WC()->shipping()->get_packages()` answers. */
		private array $packages = [];

		protected function setUp(): void {
			parent::setUp();

			require_once __DIR__ . '/rate-failure-recovery-stubs.php';
			require_once dirname( __DIR__, 3 ) . '/woodev/shipping-method/class-rate-failure-recovery.php';

			$this->session = new Rate_Failure_Session();

			$shipping = new class( $this->packages ) {
				/** @var array<int|string, mixed> */
				private $packages;

				public function __construct( array &$packages ) {
					$this->packages = &$packages;
				}

				public function get_packages(): array {
					return $this->packages;
				}
			};

			$woocommerce = new class( $this->session, $shipping ) {
				public $session;
				private $shipping;

				public function __construct( $session, $shipping ) {
					$this->session  = $session;
					$this->shipping = $shipping;
				}

				public function shipping() {
					return $this->shipping;
				}
			};

			Functions\when( 'WC' )->justReturn( $woocommerce );
			Functions\when( 'wp_json_encode' )->alias( 'json_encode' );

			Rate_Failure_Recovery::reset();
		}

		private function package( string $city = 'Омск', array $rates = [], int $quantity = 1 ): array {
			return [
				'contents'    => [
					'item-a' => [
						'quantity' => $quantity,
						'data'     => new \stdClass(),
					],
				],
				'destination' => [ 'city' => $city ],
				'rates'       => $rates,
			];
		}

		private function carrier_fails( array $package, string $rate_id = self::PICKUP ): void {
			Rate_Failure_Recovery::remember_failure( new \RuntimeException(), $package, new \Woodev_Rate_Failure_Method( $rate_id ) );
		}

		/** WooCommerce's rate cache key: the package without its rates and the fields it ignores, as WC 11 does. */
		private function wc_hash( array $package ): string {
			unset( $package['rates'], $package['package_name'] );

			foreach ( $package['contents'] as $item_key => $item ) {
				unset( $package['contents'][ $item_key ]['data'] );
			}

			return md5( serialize( $package ) );
		}

		/**
		 * One WooCommerce calculation pass: each list is stored under its package's hash, the finished packages go
		 * through the filter, then the session ends up with `$chosen_after` — what WooCommerce leaves once it has
		 * moved the choices off the rates that are gone.
		 *
		 * @param array<int, array<string, mixed>> $packages     the calculated packages.
		 * @param array<int, string>|null          $chosen_after the choices after the pass; `null` keeps them.
		 */
		private function calculated( array $packages, ?array $chosen_after = null ): void {
			foreach ( $packages as $key => $package ) {
				$this->session->data[ "shipping_for_package_$key" ] = [
					'package_hash' => $this->wc_hash( $package ),
					'rates'        => $package['rates'],
				];
			}

			$this->assertSame( $packages, Rate_Failure_Recovery::mark_failed_package_lists( $packages ) );
			$this->packages = $packages;

			if ( null !== $chosen_after ) {
				$this->session->data['chosen_shipping_methods'] = $chosen_after;
			}
		}

		/** @return string[] the session keys of the stored lists left after `shutdown`. */
		private function lists_after_shutdown(): array {
			Rate_Failure_Recovery::forget_failed_rate_lists();

			return array_values(
				array_filter(
					array_keys( $this->session->data ),
					static fn( string $key ): bool => 0 === strpos( $key, 'shipping_for_package_' )
				)
			);
		}

		public function test_it_listens_to_the_failure_action_the_packages_and_both_checkouts(): void {
			Actions\expectAdded( 'woodev_shipping_method_rate_calculation_failed' )->once();
			Filters\expectAdded( 'woocommerce_shipping_packages' )->once()->with( [ Rate_Failure_Recovery::class, 'mark_failed_package_lists' ], PHP_INT_MIN );
			Actions\expectAdded( 'woocommerce_after_checkout_validation' )->once();
			Filters\expectAdded( 'rest_request_before_callbacks' )->once();
			Actions\expectAdded( 'woocommerce_store_api_cart_errors' )->once();
			Actions\expectAdded( 'woocommerce_store_api_checkout_update_order_meta' )->once();

			Rate_Failure_Recovery::register();
		}

		public function test_the_list_is_forgotten_before_woocommerce_saves_the_session(): void {
			Actions\expectAdded( 'shutdown' )->once()->with( [ Rate_Failure_Recovery::class, 'forget_failed_rate_lists' ], 5 );

			$this->carrier_fails( $this->package() );
		}

		public function test_only_the_failed_packages_list_is_forgotten(): void {
			$this->carrier_fails( $this->package( 'Омск' ) );

			// other methods answered after the failure: the finished package carries their rates.
			$this->calculated( [ $this->package( 'Омск', [ self::COURIER => 'rate' ] ), $this->package( 'Томск' ) ] );

			$this->assertCount( 2, $this->session->data, 'the lists stay for the rest of the request' );
			$this->assertSame( [ 'shipping_for_package_1' ], $this->lists_after_shutdown() );
		}

		public function test_a_healthy_half_of_a_split_cart_line_keeps_its_list(): void {
			$this->carrier_fails( $this->package( 'Омск', [], 2 ) );
			$this->calculated( [ $this->package( 'Омск', [], 1 ), $this->package( 'Омск', [], 2 ) ] );

			$this->assertSame( [ 'shipping_for_package_0' ], $this->lists_after_shutdown() );
		}

		public function test_a_later_successful_calculation_of_the_same_request_keeps_its_list(): void {
			$with_point = $this->package() + [ 'woodev_pickup' => 'point-1' ];

			$this->carrier_fails( $with_point );
			$this->calculated( [ $with_point ] );
			// the choice moved off pickup, the package changed, and the carrier answered this time.
			$this->calculated( [ $this->package() ] );

			$this->assertSame( [ 'shipping_for_package_0' ], $this->lists_after_shutdown() );
		}

		/** @return array<string, array{0: array<string, string>}> */
		public function changes_woocommerce_does_not_hash(): array {
			return [
				'nothing changed'             => [ [] ],
				'only metadata WC ignores'    => [ [ 'package_name' => 'Parcel 2' ] ],
			];
		}

		/**
		 * WooCommerce serves the failed list again from its cache: it is still the failed one.
		 *
		 * @dataProvider changes_woocommerce_does_not_hash
		 *
		 * @param array<string, string> $change what differs at the second calculation.
		 */
		public function test_a_failed_list_served_again_from_the_cache_is_still_forgotten( array $change ): void {
			$first = $this->package( 'Омск', [ self::COURIER => 1 ] ) + [ 'package_name' => 'Parcel 1' ];

			$this->carrier_fails( $first );
			$this->calculated( [ $first ] );
			$this->calculated( [ $change + $first ] );

			$this->assertSame( [], $this->lists_after_shutdown() );
		}

		public function test_a_later_calculation_that_fails_too_is_the_one_forgotten(): void {
			$with_point = $this->package() + [ 'woodev_pickup' => 'point-1' ];

			$this->carrier_fails( $with_point );
			$this->calculated( [ $with_point ] );
			$this->carrier_fails( $this->package() );
			$this->calculated( [ $this->package() ] );

			$this->assertSame( [], $this->lists_after_shutdown() );
		}

		/**
		 * The failed-then-recovered sequence through WooCommerce's cache decision: reuse the stored list while the
		 * package hashes the same.
		 */
		public function test_the_retry_asks_the_carrier_again_and_gets_the_pickup_rate(): void {
			$calls = 0;
			$down  = true;

			$calculate = function () use ( &$calls, &$down ): array {
				$package = $this->package();
				$hash    = $this->wc_hash( $package );
				$stored  = $this->session->get( 'shipping_for_package_0' );

				if ( ! is_array( $stored ) || $stored['package_hash'] !== $hash ) {
					++$calls;
					$rates = [ self::COURIER => 'rate' ];

					if ( $down ) {
						$this->carrier_fails( $package );
					} else {
						$rates[ self::PICKUP ] = 'rate';
					}

					$stored = [
						'package_hash' => $hash,
						'rates'        => $rates,
					];
					$this->session->set( 'shipping_for_package_0', $stored );
				}

				$this->calculated( [ $this->package( 'Омск', $stored['rates'] ) ] );

				return array_keys( $stored['rates'] );
			};

			$this->assertSame( [ self::COURIER ], $calculate() );
			$down = false;
			$this->assertSame( [ self::COURIER ], $calculate(), 'the same request reuses the failed list' );
			$this->assertSame( 1, $calls );

			Rate_Failure_Recovery::forget_failed_rate_lists(); // shutdown.
			Rate_Failure_Recovery::reset();

			$this->assertSame( [ self::COURIER, self::PICKUP ], $calculate() );
			$this->assertSame( 2, $calls, 'the retry asked the carrier again' );
		}

		public function test_without_a_session_nothing_is_recorded(): void {
			Functions\when( 'WC' )->justReturn( new \stdClass() );
			Actions\expectAdded( 'shutdown' )->never();

			$this->carrier_fails( $this->package() );
			Rate_Failure_Recovery::forget_failed_rate_lists();
		}

		/** @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: bool}> */
		public function classic_submits(): array {
			return [
				'the posted rate failed and the choice moved'         => [ self::PICKUP, self::COURIER, [ self::COURIER => 1 ], true ],
				'a suffixed rate of the failed method'                => [ self::PICKUP . ':fast', self::COURIER, [ self::COURIER => 1 ], true ],
				'the rate came back but the choice had already moved' => [ self::PICKUP, self::COURIER, [ self::PICKUP => 1 ], true ],
				'still chosen but not on offer'                       => [ self::PICKUP, self::PICKUP, [], true ],
				'brought back and kept chosen'                        => [ self::PICKUP, self::PICKUP, [ self::PICKUP => 1 ], false ],
				'the buyer posted a delivery that did not fail'       => [ self::COURIER, self::COURIER, [ self::COURIER => 1 ], false ],
				'a rate of another instance with the same prefix'     => [ 'carrier_pickup:12', 'carrier_pickup:12', [ 'carrier_pickup:12' => 1 ], false ],
			];
		}

		/**
		 * @dataProvider classic_submits
		 *
		 * @param string               $posted  the posted rate.
		 * @param string               $chosen  the choice the session ends up with.
		 * @param array<string, mixed> $rates   the rates finally on offer.
		 * @param bool                 $refused whether the submit is refused.
		 */
		public function test_a_classic_submit_of_a_lost_delivery_is_refused_and_refreshes_the_form( string $posted, string $chosen, array $rates, bool $refused ): void {
			$this->carrier_fails( $this->package() );
			$this->calculated( [ $this->package( 'Омск', $rates ) ], [ $chosen ] );
			$errors = new \WP_Error();

			Rate_Failure_Recovery::validate_classic_checkout( [ 'shipping_method' => [ $posted ] ], $errors );

			$this->assertCount( $refused ? 1 : 0, $errors->get_error_messages() );
			$this->assertSame( $refused ? true : null, $this->session->get( 'refresh_totals' ) );
		}

		public function test_a_classic_submit_without_a_failure_is_untouched(): void {
			$errors = new \WP_Error();

			Rate_Failure_Recovery::validate_classic_checkout( [ 'shipping_method' => [ self::PICKUP ] ], $errors );

			$this->assertSame( [], $errors->get_error_messages() );
		}

		private function request( string $verb, string $route = '/wc/store/v1/checkout' ): void {
			$response = Rate_Failure_Recovery::note_store_api_order( 'untouched', [], new \Woodev_Rate_Failure_Request( $verb, $route ) );

			$this->assertSame( 'untouched', $response );
		}

		/** The pickup of package 0 is chosen, its carrier fails, and WooCommerce moves the choice to the courier. */
		private function lose_the_pickup(): void {
			$this->session->data['chosen_shipping_methods'] = [ self::PICKUP ];
			$this->carrier_fails( $this->package() );
			$this->calculated( [ $this->package( 'Омск', [ self::COURIER => 1 ] ) ], [ self::COURIER ] );
		}

		public function test_a_block_order_of_a_lost_delivery_is_refused_once_at_the_cart_validation(): void {
			$this->request( 'POST' );
			$this->lose_the_pickup();
			$errors = new \WP_Error();

			Rate_Failure_Recovery::add_store_api_cart_error( $errors );

			$this->assertSame( Rate_Failure_Recovery::ERROR_CODE, $errors->get_error_code() );

			// the 409 answer builds the cart, which validates it again.
			$again = new \WP_Error();
			Rate_Failure_Recovery::add_store_api_cart_error( $again );
			Rate_Failure_Recovery::refuse_store_api_order();

			$this->assertSame( [], $again->get_error_messages() );
		}

		public function test_a_delivery_lost_after_the_cart_validation_is_refused_with_the_cart_status(): void {
			$this->request( 'POST', '/wc/store/checkout' );
			$errors = new \WP_Error();
			Rate_Failure_Recovery::add_store_api_cart_error( $errors );
			$this->lose_the_pickup();
			Functions\when( 'esc_html' )->returnArg();

			$this->assertSame( [], $errors->get_error_messages() );

			try {
				Rate_Failure_Recovery::refuse_store_api_order();
				$this->fail( 'the order must be refused' );
			} catch ( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e ) {
				$this->assertSame( Rate_Failure_Recovery::ERROR_CODE, $e->error_code );
				$this->assertSame( 409, $e->getCode() );
			}
		}

		public function test_one_of_two_packages_with_the_same_choice_losing_it_is_refused(): void {
			$this->request( 'POST' );
			$this->session->data['chosen_shipping_methods'] = [ self::PICKUP, self::PICKUP ];
			$this->carrier_fails( $this->package( 'Томск' ) );
			$this->calculated(
				[
					$this->package( 'Омск', [ self::PICKUP => 1 ] ),
					$this->package( 'Томск', [ self::COURIER => 1 ] ),
				],
				[ self::PICKUP, self::COURIER ]
			);
			$errors = new \WP_Error();

			Rate_Failure_Recovery::add_store_api_cart_error( $errors );

			$this->assertSame( Rate_Failure_Recovery::ERROR_CODE, $errors->get_error_code() );
		}

		public function test_a_failure_in_a_package_that_chose_something_else_passes_the_block_order(): void {
			$this->request( 'POST' );
			$this->session->data['chosen_shipping_methods'] = [ self::PICKUP, self::COURIER ];
			$this->carrier_fails( $this->package( 'Томск' ) );
			$this->calculated(
				[
					$this->package( 'Омск', [ self::PICKUP => 1 ] ),
					$this->package( 'Томск', [ self::COURIER => 1 ] ),
				]
			);
			$errors = new \WP_Error();

			Rate_Failure_Recovery::add_store_api_cart_error( $errors );

			$this->assertSame( [], $errors->get_error_messages() );
		}

		/** @return array<string, array{0: string, 1: string}> */
		public function requests_that_place_no_order(): array {
			return [
				'a draft save'          => [ 'PUT', '/wc/store/v1/checkout' ],
				'the draft read'        => [ 'GET', '/wc/store/v1/checkout' ],
				'a cart update'         => [ 'POST', '/wc/store/v1/cart/update-customer' ],
				'paying an old order'   => [ 'POST', '/wc/store/v1/checkout/15' ],
			];
		}

		/**
		 * @dataProvider requests_that_place_no_order
		 *
		 * @param string $verb  request method.
		 * @param string $route request route.
		 */
		public function test_a_request_that_places_no_order_is_left_alone( string $verb, string $route ): void {
			$this->request( $verb, $route );
			$this->lose_the_pickup();
			$errors = new \WP_Error();

			Rate_Failure_Recovery::add_store_api_cart_error( $errors );
			Rate_Failure_Recovery::refuse_store_api_order();

			$this->assertSame( [], $errors->get_error_messages() );
		}

		public function test_a_block_order_whose_delivery_came_back_chosen_passes(): void {
			$this->request( 'POST' );
			$this->session->data['chosen_shipping_methods'] = [ self::PICKUP ];
			$this->carrier_fails( $this->package() );
			$this->calculated( [ $this->package( 'Омск', [ self::PICKUP => 1 ] ) ] );
			$errors = new \WP_Error();

			Rate_Failure_Recovery::add_store_api_cart_error( $errors );
			Rate_Failure_Recovery::refuse_store_api_order();

			$this->assertSame( [], $errors->get_error_messages() );
		}
	}
}
