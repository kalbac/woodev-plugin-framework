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

		private function package( string $city = 'Омск', array $rates = [] ): array {
			return [
				'contents'    => [ 'item-a' => [] ],
				'destination' => [ 'city' => $city ],
				'rates'       => $rates,
			];
		}

		private function carrier_fails( array $package, string $rate_id = self::PICKUP ): void {
			Rate_Failure_Recovery::remember_failure( new \RuntimeException(), $package, new \Woodev_Rate_Failure_Method( $rate_id ) );
		}

		public function test_it_listens_to_the_failure_action_the_packages_and_both_checkouts(): void {
			Actions\expectAdded( 'woodev_shipping_method_rate_calculation_failed' )->once();
			Filters\expectAdded( 'woocommerce_shipping_packages' )->once()->with( [ Rate_Failure_Recovery::class, 'mark_failed_package_lists' ], PHP_INT_MIN );
			Actions\expectAdded( 'woocommerce_after_checkout_validation' )->once();
			Actions\expectAdded( 'woocommerce_store_api_checkout_update_order_from_request' )->once();

			Rate_Failure_Recovery::register();
		}

		public function test_the_list_is_forgotten_before_woocommerce_saves_the_session(): void {
			Actions\expectAdded( 'shutdown' )->once()->with( [ Rate_Failure_Recovery::class, 'forget_failed_rate_lists' ], 5 );

			$this->carrier_fails( $this->package() );
		}

		public function test_only_the_failed_packages_list_is_forgotten(): void {
			$this->session->data = [
				'shipping_for_package_0' => [ 'rates' => [] ],
				'shipping_for_package_1' => [ 'rates' => [] ],
			];

			$this->carrier_fails( $this->package( 'Омск' ) );
			// other methods answered after the failure: the finished package carries their rates.
			$packages = [
				0 => $this->package( 'Омск', [ self::COURIER => 'rate' ] ),
				1 => $this->package( 'Томск' ),
			];

			$this->assertSame( $packages, Rate_Failure_Recovery::mark_failed_package_lists( $packages ) );
			$this->assertArrayHasKey( 'shipping_for_package_0', $this->session->data, 'the list stays for the rest of the request' );

			Rate_Failure_Recovery::forget_failed_rate_lists();

			$this->assertSame( [ 'shipping_for_package_1' ], array_keys( $this->session->data ) );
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
				$hash    = md5( serialize( $package ) );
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

				Rate_Failure_Recovery::mark_failed_package_lists( [ $this->package( 'Омск', $stored['rates'] ) ] );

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

			$this->session->data['chosen_shipping_methods'] = [ $chosen ];
			$this->packages                                 = [ $this->package( 'Омск', $rates ) ];
			$errors                                         = new \WP_Error();

			Rate_Failure_Recovery::validate_classic_checkout( [ 'shipping_method' => [ $posted ] ], $errors );

			$this->assertCount( $refused ? 1 : 0, $errors->get_error_messages() );
			$this->assertSame( $refused ? true : null, $this->session->get( 'refresh_totals' ) );
		}

		public function test_a_classic_submit_without_a_failure_is_untouched(): void {
			$errors = new \WP_Error();

			Rate_Failure_Recovery::validate_classic_checkout( [ 'shipping_method' => [ self::PICKUP ] ], $errors );

			$this->assertSame( [], $errors->get_error_messages() );
		}

		public function test_a_block_order_of_a_lost_delivery_is_refused_with_the_cart_status(): void {
			$this->session->data['chosen_shipping_methods'] = [ self::PICKUP ];
			$this->carrier_fails( $this->package() );
			$this->session->data['chosen_shipping_methods'] = [ self::COURIER ]; // WooCommerce moved the choice.
			Functions\when( 'esc_html' )->returnArg();

			try {
				Rate_Failure_Recovery::refuse_store_api_order( null, new \Woodev_Rate_Failure_Request( 'POST' ) );
				$this->fail( 'the order must be refused' );
			} catch ( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e ) {
				$this->assertSame( Rate_Failure_Recovery::ERROR_CODE, $e->error_code );
				$this->assertSame( 409, $e->getCode() );
			}
		}

		/** @return array<string, array{0: string, 1: string, 2: string}> */
		public function quiet_block_requests(): array {
			return [
				'a draft save'                      => [ 'PUT', self::PICKUP, self::COURIER ],
				'the choice survived'               => [ 'POST', self::PICKUP, self::PICKUP ],
				'the failed rate was not chosen' => [ 'POST', self::COURIER, self::COURIER ],
			];
		}

		/**
		 * @dataProvider quiet_block_requests
		 *
		 * @param string $verb   request method.
		 * @param string $before the choice when the method failed.
		 * @param string $after  the choice at order time.
		 */
		public function test_a_block_request_that_lost_nothing_passes( string $verb, string $before, string $after ): void {
			$this->session->data['chosen_shipping_methods'] = [ $before ];
			$this->carrier_fails( $this->package() );
			$this->session->data['chosen_shipping_methods'] = [ $after ];

			Rate_Failure_Recovery::refuse_store_api_order( null, new \Woodev_Rate_Failure_Request( $verb ) );

			$this->addToAssertionCount( 1 );
		}
	}
}
