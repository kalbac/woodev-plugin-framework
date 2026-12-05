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

		/** @var \WC_Cart */
		private $cart;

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

			$this->cart = new \WC_Cart();

			$woocommerce = new class( $this->session, $shipping, $this->cart ) {
				public $session;
				public $cart;
				private $shipping;

				public function __construct( $session, $shipping, $cart ) {
					$this->session  = $session;
					$this->shipping = $shipping;
					$this->cart     = $cart;
				}

				public function shipping() {
					return $this->shipping;
				}
			};

			Functions\when( 'WC' )->justReturn( $woocommerce );
			Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
			Functions\when( 'wp_unslash' )->returnArg();
			Functions\when( 'wc_clean' )->returnArg();

			$_POST = [];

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
			Actions\expectAdded( 'woocommerce_checkout_process' )->once()->with( [ Rate_Failure_Recovery::class, 'note_submitted_selection' ], PHP_INT_MIN );
			Actions\expectAdded( 'woocommerce_after_checkout_validation' )->once()->with( [ Rate_Failure_Recovery::class, 'validate_classic_checkout' ], PHP_INT_MIN, 2 );
			Actions\expectAdded( 'woocommerce_checkout_update_order_review' )->once();
			Actions\expectAdded( 'woocommerce_store_api_cart_select_shipping_rate' )->once();
			Actions\expectAdded( 'woocommerce_cart_emptied' )->once();
			Actions\expectAdded( 'wc_ajax_update_shipping_method' )->once()->with( [ Rate_Failure_Recovery::class, 'note_cart_choice' ], 5 );
			Actions\expectAdded( 'woocommerce_cart_item_removed' )->once();
			Actions\expectAdded( 'woocommerce_review_order_after_shipping' )->once()->with( [ Rate_Failure_Recovery::class, 'note_rendered_choices' ] );
			Actions\expectAdded( 'woocommerce_cart_totals_after_shipping' )->once()->with( [ Rate_Failure_Recovery::class, 'note_rendered_choices' ] );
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

		/** Declares the two carrier methods as a shipping plugin's own. */
		private function declare_the_carrier_methods(): void {
			$property = new \ReflectionProperty( \Woodev\Framework\Shipping\Shipping_Plugin::class, 'carrier_method_ids' );

			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}

			$property->setValue(
				null,
				[
					'carrier_pickup'  => true,
					'carrier_courier' => true,
				]
			);
		}

		/**
		 * A classic submit through both of its hooks: `$before` is selected when it starts, the recalculation
		 * leaves `$final` of the offered rates, the form posts `$posted` (`null`: nothing).
		 *
		 * @param string[] $offered the rates on offer after the recalculation.
		 */
		private function recalculating_submit( string $before, ?string $posted, string $final, array $offered ): \WP_Error {
			$this->session->data['chosen_shipping_methods'] = [ $before ];
			Rate_Failure_Recovery::note_submitted_selection();

			$this->packages                                 = [ $this->package( 'Омск', array_fill_keys( $offered, 1 ) ) ];
			$this->session->data['chosen_shipping_methods'] = [ $final ];
			unset( $this->session->data['refresh_totals'], $this->session->data['reload_checkout'] );
			$errors = new \WP_Error();

			Rate_Failure_Recovery::validate_classic_checkout( null === $posted ? [] : [ 'shipping_method' => [ $posted ] ], $errors );

			return $errors;
		}

		/** @return array<string, array{0: string, 1: string|null, 2: string, 3: string[]}> before, posted, final, offered. */
		public function swapped_deliveries(): array {
			return [
				'the new billing city has the pickup alone'  => [ self::COURIER, null, self::PICKUP, [ self::PICKUP ] ],
				'the same, posting an empty value'           => [ self::COURIER, '', self::PICKUP, [ self::PICKUP ] ],
				'a posted rate that is not listed any more'  => [ self::PICKUP, 'carrier_courier:999', self::PICKUP, [ self::PICKUP, self::COURIER ] ],
				'a carrier delivery swapped for a foreign'   => [ self::COURIER, self::COURIER, 'flat_rate:3', [ 'flat_rate:3', self::PICKUP ] ],
				'a foreign delivery swapped for a carrier'   => [ 'flat_rate:3', 'flat_rate:3', self::PICKUP, [ self::PICKUP ] ],
			];
		}

		/**
		 * @dataProvider swapped_deliveries
		 *
		 * @param string      $before  selected before the submit.
		 * @param string|null $posted  the posted rate.
		 * @param string      $final   selected after the recalculation.
		 * @param string[]    $offered offered after it.
		 */
		public function test_a_swapped_delivery_is_refused_while_the_submit_is_repeated_unchanged( string $before, ?string $posted, string $final, array $offered ): void {
			$this->declare_the_carrier_methods();

			$errors = $this->recalculating_submit( $before, $posted, $final, $offered );

			$this->assertSame( [ Rate_Failure_Recovery::ERROR_CODE ], $errors->get_error_codes() );
			$this->assertTrue( $this->session->get( 'refresh_totals' ), 'the rates are redrawn for a new pick' );

			// the delivery the buyer lost: what they posted, or what was selected when they posted nothing
			$lost = null === $posted || '' === $posted ? null : $posted;

			foreach ( [ 2, 3 ] as $click ) {
				Rate_Failure_Recovery::reset();

				$this->assertTrue( $this->recalculating_submit( $final, $lost, $final, $offered )->has_errors(), "click $click" );
			}
		}

		/**
		 * @dataProvider swapped_deliveries
		 *
		 * @param string      $before  selected before the submit.
		 * @param string|null $posted  the posted rate.
		 * @param string      $final   selected after the recalculation.
		 * @param string[]    $offered offered after it.
		 */
		public function test_a_submit_posting_the_replacement_of_a_swapped_delivery_is_the_buyers_pick( string $before, ?string $posted, string $final, array $offered ): void {
			$this->declare_the_carrier_methods();
			$this->assertTrue( $this->recalculating_submit( $before, $posted, $final, $offered )->has_errors() );
			Rate_Failure_Recovery::reset();

			// the refreshed form posts the delivery it now shows
			$errors = $this->recalculating_submit( $final, $final, $final, $offered );

			$this->assertSame( [], $errors->get_error_codes() );
			$this->assertNull( $this->held() );
		}

		/** @return array<string, array{0: string|null, 1: string}> posted on the retry, selected on it. */
		public function retries_that_are_no_pick(): array {
			return [
				'nothing posted'                          => [ null, self::PICKUP ],
				'the lost delivery again'                 => [ self::COURIER, self::PICKUP ],
				'a rate that is not offered'              => [ 'carrier_courier:999', self::PICKUP ],
				'a posted rate that is not selected'      => [ 'flat_rate:3', self::PICKUP ],
			];
		}

		/**
		 * @dataProvider retries_that_are_no_pick
		 *
		 * @param string|null $posted the posted rate.
		 * @param string      $final  selected after the recalculation.
		 */
		public function test_a_retry_that_picks_nothing_shown_is_refused( ?string $posted, string $final ): void {
			$this->declare_the_carrier_methods();
			$offered = [ self::PICKUP, 'flat_rate:3' ];
			$this->assertTrue( $this->recalculating_submit( self::COURIER, null, self::PICKUP, $offered )->has_errors() );
			Rate_Failure_Recovery::reset();

			$errors = $this->recalculating_submit( self::PICKUP, $posted, $final, $offered );

			$this->assertSame( [ Rate_Failure_Recovery::ERROR_CODE ], $errors->get_error_codes() );
			$this->assertNotNull( $this->held() );
		}

		/** @return array<string, array{0: string, 1: string|null, 2: string}> before, posted, final. */
		public function kept_deliveries(): array {
			return [
				'a stable session choice, nothing posted' => [ self::PICKUP, null, self::PICKUP ],
				'a stable session choice, an empty value' => [ self::PICKUP, '', self::PICKUP ],
				'the posted pick, taken'                  => [ self::PICKUP, self::COURIER, self::COURIER ],
				'two foreign rates are not ours to judge' => [ 'flat_rate:3', 'flat_rate:3', 'flat_rate:4' ],
			];
		}

		/**
		 * @dataProvider kept_deliveries
		 *
		 * @param string      $before selected before the submit.
		 * @param string|null $posted the posted rate.
		 * @param string      $final  selected after the recalculation.
		 */
		public function test_a_delivery_that_was_not_swapped_passes( string $before, ?string $posted, string $final ): void {
			$this->declare_the_carrier_methods();

			$errors = $this->recalculating_submit( $before, $posted, $final, [ self::PICKUP, self::COURIER, 'flat_rate:3', 'flat_rate:4' ] );

			$this->assertSame( [], $errors->get_error_codes() );
			$this->assertNull( $this->held() );
		}

		public function test_a_carrier_failure_during_a_swapped_delivery_hold_makes_it_strict(): void {
			$this->declare_the_carrier_methods();
			$this->assertTrue( $this->recalculating_submit( self::COURIER, null, self::PICKUP, [ self::PICKUP ] )->has_errors() );
			Rate_Failure_Recovery::reset();

			$this->lose_the_pickup();
			$this->assertTrue( $this->submit( self::PICKUP, self::COURIER, [ self::COURIER => 1 ] )->has_errors() );
			Rate_Failure_Recovery::reset();

			$this->assertSame(
				[
					'rate'    => self::PICKUP,
					'swapped' => false,
				],
				$this->held()['owed']['item-a']
			);
			$this->assertTrue( $this->submit( self::COURIER, self::COURIER, [ self::COURIER => 1 ] )->has_errors(), 'the lone substitute is not a pick' );
		}

		/** The cart's hold the session carries. */
		private function held(): ?array {
			return $this->session->get( 'woodev_shipping_lost_choices' );
		}

		/** A classic submit of `$posted`; WooCommerce has already selected `$chosen` and listed `$rates`. */
		private function submit( string $posted, string $chosen, array $rates ): \WP_Error {
			$this->packages                                 = [ $this->package( 'Омск', $rates ) ];
			$this->session->data['chosen_shipping_methods'] = [ $chosen ];
			unset( $this->session->data['refresh_totals'], $this->session->data['reload_checkout'] );
			$errors = new \WP_Error();

			Rate_Failure_Recovery::validate_classic_checkout( [ 'shipping_method' => [ $posted ] ], $errors );

			return $errors;
		}

		/** The submit that meets the failure, and the end of its request. */
		private function refuse_the_pickup(): void {
			$this->lose_the_pickup();
			$this->assertTrue( $this->submit( self::PICKUP, self::COURIER, [ self::COURIER => 1 ] )->has_errors() );
			Rate_Failure_Recovery::reset();
		}

		public function test_the_refusal_replaces_woocommerces_payment_error(): void {
			$this->lose_the_pickup();
			$errors = new \WP_Error( 'payment', 'Invalid payment method.' );
			$errors->add( 'terms', 'Terms.' );

			Rate_Failure_Recovery::validate_classic_checkout( [ 'shipping_method' => [ self::PICKUP ] ], $errors );

			$this->assertSame( [ 'terms', Rate_Failure_Recovery::ERROR_CODE ], $errors->get_error_codes() );
		}

		public function test_a_submit_that_is_not_refused_keeps_woocommerces_payment_error(): void {
			$errors = new \WP_Error( 'payment', 'Invalid payment method.' );

			Rate_Failure_Recovery::validate_classic_checkout( [ 'shipping_method' => [ self::PICKUP ] ], $errors );

			$this->assertSame( [ 'payment' ], $errors->get_error_codes() );
		}

		public function test_repeating_the_order_after_the_rate_came_back_is_refused_and_selects_it_again(): void {
			$this->refuse_the_pickup();
			$offered = [
				self::COURIER => 1,
				self::PICKUP  => 1,
			];

			$errors = $this->submit( self::COURIER, self::COURIER, $offered );

			$this->assertSame( [ Rate_Failure_Recovery::ERROR_CODE ], $errors->get_error_codes() );
			$this->assertSame( [ self::PICKUP ], $this->session->get( 'chosen_shipping_methods' ) );
			$this->assertTrue( $this->session->get( 'reload_checkout' ), 'the page must show the restored choice' );
			$this->assertNull( $this->session->get( 'refresh_totals' ), 'a refresh would post the old selection back' );

			$this->assertFalse( $this->submit( self::PICKUP, self::PICKUP, $offered )->has_errors() );
		}

		public function test_the_held_delivery_is_refused_while_the_buyer_does_not_pick_another(): void {
			$this->refuse_the_pickup();
			$offered = [
				self::COURIER => 1,
				self::PICKUP  => 1,
			];

			$this->assertTrue( $this->submit( self::COURIER, self::COURIER, $offered )->has_errors() );
			$this->assertTrue( $this->submit( self::COURIER, self::COURIER, $offered )->has_errors() );
		}

		/** @return array<string, array{0: array<string, int>, 1: string}> */
		public function offers_without_the_lost_rate(): array {
			return [
				'two others to choose from' => [
					[
						self::COURIER => 1,
						'flat_rate:3' => 1,
					],
					'choose it and place the order again',
				],
				'a single one'              => [ [ self::COURIER => 1 ], 'there is no other one to choose' ],
				'none at all'               => [ [], 'there is no other one to choose' ],
			];
		}

		/**
		 * @dataProvider offers_without_the_lost_rate
		 *
		 * @param array<string, int> $offered the rates on offer.
		 * @param string             $says    what the refusal tells the buyer to do.
		 */
		public function test_every_repeat_of_a_delivery_still_unavailable_is_refused( array $offered, string $says ): void {
			$this->refuse_the_pickup();

			foreach ( [ 'second', 'third', 'tenth' ] as $submit ) {
				$errors = $this->submit( self::COURIER, self::COURIER, $offered );

				$this->assertSame( [ Rate_Failure_Recovery::ERROR_CODE ], $errors->get_error_codes(), $submit );
				$this->assertStringContainsString( $says, $errors->get_error_message(), $submit );
				$this->assertTrue( $this->session->get( 'refresh_totals' ), $submit );
				Rate_Failure_Recovery::reset();
			}
		}

		public function test_a_form_still_showing_the_lost_rate_is_never_accepted_as_the_other_one(): void {
			$this->refuse_the_pickup();
			$only_courier = [ self::COURIER => 1 ];

			$this->assertTrue( $this->submit( self::PICKUP, self::COURIER, $only_courier )->has_errors() );
			$this->assertTrue( $this->submit( self::PICKUP, self::COURIER, $only_courier )->has_errors() );
		}

		public function test_the_rate_coming_back_after_refusals_is_selected_again_and_accepted(): void {
			$this->refuse_the_pickup();
			$this->submit( self::COURIER, self::COURIER, [ self::COURIER => 1 ] );
			$offered = [
				self::COURIER => 1,
				self::PICKUP  => 1,
			];

			$errors = $this->submit( self::COURIER, self::COURIER, $offered );

			$this->assertTrue( $errors->has_errors() );
			$this->assertSame( [ self::PICKUP ], $this->session->get( 'chosen_shipping_methods' ) );
			$this->assertFalse( $this->submit( self::PICKUP, self::PICKUP, $offered )->has_errors() );
		}

		public function test_the_substitute_failing_too_does_not_become_the_held_choice(): void {
			$this->refuse_the_pickup();
			$this->session->data['chosen_shipping_methods'] = [ self::COURIER ];
			$this->carrier_fails( $this->package(), self::COURIER );
			$this->calculated( [ $this->package( 'Омск', [ 'flat_rate:3' => 1 ] ) ], [ 'flat_rate:3' ] );

			$this->assertTrue( $this->submit( self::COURIER, 'flat_rate:3', [ 'flat_rate:3' => 1 ] )->has_errors() );
			$this->assertSame( self::PICKUP, $this->held()['owed']['item-a']['rate'] );
		}

		/** @return array<string, array{0: string, 1: string[], 2: bool}> */
		public function posted_to_the_order_review(): array {
			$several = [ self::COURIER, self::PICKUP, 'flat_rate:3' ];

			return [
				'another listed rate: the buyer picked it'     => [ 'flat_rate:3', $several, true ],
				'the selected one: nobody changed the form'    => [ self::COURIER, $several, false ],
				'the lost one: the form was not refreshed yet' => [ self::PICKUP, $several, false ],
				'a rate WooCommerce did not list'              => [ 'flat_rate:9', $several, false ],
				'a lone rate: a hidden input, nothing chosen'  => [ 'flat_rate:3', [ 'flat_rate:3' ], false ],
				'a numeric rate id, listed as an integer'      => [ '7', [ self::COURIER, 7 ], true ],
			];
		}

		/**
		 * @dataProvider posted_to_the_order_review
		 *
		 * @param string   $posted the rate the order review posts.
		 * @param string[] $listed the rates last listed for the package.
		 * @param bool     $ends   whether the hold ends.
		 */
		public function test_a_pick_on_the_classic_form_ends_the_hold( string $posted, array $listed, bool $ends ): void {
			$this->refuse_the_pickup();
			$this->session->data['previous_shipping_methods'] = [ $listed ];
			$_POST['shipping_method']                         = [ $posted ];

			Rate_Failure_Recovery::note_classic_choice();

			$this->assertSame( $ends, null === $this->held() );
		}

		public function test_what_the_order_form_already_showed_is_no_pick(): void {
			$this->refuse_the_pickup();
			$this->session->data['chosen_shipping_methods'] = [ 'flat_rate:3' ];
			Rate_Failure_Recovery::note_rendered_choices();
			$this->assertSame( 'flat_rate:3', $this->held()['shown'][0] );

			// the selection moved on without the form being rendered again
			$this->session->data['chosen_shipping_methods']   = [ self::COURIER ];
			$this->session->data['previous_shipping_methods'] = [ [ self::COURIER, 'flat_rate:3' ] ];
			$_POST['shipping_method']                         = [ 'flat_rate:3' ];

			Rate_Failure_Recovery::note_classic_choice();

			$this->assertNotNull( $this->held() );
		}

		public function test_rendering_the_order_form_without_a_hold_records_nothing(): void {
			Rate_Failure_Recovery::note_rendered_choices();

			$this->assertNull( $this->held() );
		}

		/** @return array<string, array{0: string|null, 1: string, 2: string[], 3: bool}> */
		public function selections_on_the_block_checkout(): array {
			$several = [ self::COURIER, 'flat_rate:3' ];

			return [
				'another rate for the package'    => [ '0', 'flat_rate:3', $several, true ],
				'another rate for every package'  => [ null, 'flat_rate:3', $several, true ],
				'another package'                 => [ '1', 'flat_rate:3', $several, false ],
				'a rate that did not take'        => [ '0', 'flat_rate:9', $several, false ],
				'the one already shown'           => [ '0', self::COURIER, $several, false ],
				'a lone rate: nothing to choose'  => [ '0', 'flat_rate:3', [ 'flat_rate:3' ], false ],
			];
		}

		/**
		 * @dataProvider selections_on_the_block_checkout
		 *
		 * @param string|null $package_id the package selected for.
		 * @param string      $rate_id    the requested rate.
		 * @param string[]    $listed     the rates last listed for the package.
		 * @param bool        $ends       whether the hold ends.
		 */
		public function test_a_pick_on_the_block_checkout_ends_the_hold( ?string $package_id, string $rate_id, array $listed, bool $ends ): void {
			$this->refuse_the_pickup();
			// WooCommerce stores a listed selection before the action; one it ignores leaves the choice as it was
			$this->session->data['chosen_shipping_methods']   = [ in_array( $rate_id, $listed, true ) ? $rate_id : self::COURIER ];
			$this->session->data['previous_shipping_methods'] = [ $listed ];

			Rate_Failure_Recovery::note_block_choice( $package_id, $rate_id );

			$this->assertSame( $ends, null === $this->held() );
		}

		public function test_an_emptied_cart_ends_the_hold(): void {
			$this->refuse_the_pickup();
			$this->assertNotNull( $this->held() );

			Rate_Failure_Recovery::forget_held_choices();

			$this->assertNull( $this->held() );
		}

		/** @return array<string, array{0: bool, 1: bool}> */
		public function cart_page_requests(): array {
			return [
				'WooCommerce will accept it' => [ true, true ],
				'a nonce it will reject'     => [ false, false ],
			];
		}

		public function test_the_cart_page_does_not_mind_what_the_order_form_showed(): void {
			$this->refuse_the_pickup();
			$this->session->data['chosen_shipping_methods']   = [ 'flat_rate:3' ];
			$this->session->data['previous_shipping_methods'] = [ [ self::COURIER, 'flat_rate:3' ] ];
			$_POST['shipping_method']                         = [ self::COURIER ];
			Functions\when( 'check_ajax_referer' )->justReturn( 1 );

			Rate_Failure_Recovery::note_cart_choice();

			$this->assertNull( $this->held() );
		}

		/**
		 * @dataProvider cart_page_requests
		 *
		 * @param bool $nonce whether the nonce holds.
		 * @param bool $ends  whether the hold ends.
		 */
		public function test_a_pick_on_the_classic_cart_page_ends_the_hold( bool $nonce, bool $ends ): void {
			$this->refuse_the_pickup();
			$this->session->data['previous_shipping_methods'] = [ [ self::COURIER, 'flat_rate:3' ] ];
			$_POST['shipping_method']                         = [ 'flat_rate:3' ];
			Functions\expect( 'check_ajax_referer' )->once()->with( 'update-shipping-method', 'security', false )->andReturn( $nonce ? 1 : false );

			Rate_Failure_Recovery::note_cart_choice();

			$this->assertSame( $ends, null === $this->held() );
		}

		public function test_removing_the_last_item_ends_the_hold(): void {
			$this->refuse_the_pickup();

			Rate_Failure_Recovery::note_removed_item( 'item-b', $this->cart );
			$this->assertNotNull( $this->held(), 'the cart still has goods' );

			$this->cart->empty = true;
			Rate_Failure_Recovery::note_removed_item( 'item-a', $this->cart );

			$this->assertNull( $this->held() );
		}

		/** @return array<string, array{0: string[], 1: bool, 2: bool}> */
		public function goods_in_the_cart_now(): array {
			return [
				'the same goods'                   => [ [ 'item-a' ], true, true ],
				'one more beside them: not as was' => [ [ 'item-a', 'item-b' ], true, false ],
				'other goods only: dropped'        => [ [ 'item-b' ], false, false ],
			];
		}

		/**
		 * @dataProvider goods_in_the_cart_now
		 *
		 * @param string[] $lines    the cart item keys in the cart now.
		 * @param bool     $kept     whether the hold still applies.
		 * @param bool     $restored whether the lost rate is selected back.
		 */
		public function test_a_hold_lasts_while_some_of_its_goods_are_in_the_cart( array $lines, bool $kept, bool $restored ): void {
			$this->refuse_the_pickup();
			$offered = [
				self::COURIER => 1,
				self::PICKUP  => 1,
			];
			$this->packages                                 = [ $this->parcel( $lines, $offered ) ];
			$this->session->data['chosen_shipping_methods'] = [ self::COURIER ];

			$errors = $this->validate_posting( self::COURIER );

			$this->assertSame( $kept, $errors->has_errors() );
			$this->assertSame( $kept, null !== $this->held() );
			$this->assertSame( [ $restored ? self::PICKUP : self::COURIER ], $this->session->get( 'chosen_shipping_methods' ) );
		}

		/** @param string[] $lines the cart item keys of one package. */
		private function parcel( array $lines, array $rates ): array {
			return [
				'contents' => array_fill_keys( $lines, [ 'quantity' => 1 ] ),
				'rates'    => $rates,
			];
		}

		/**
		 * The hold of goods that lost the pickup, in parcels of their own, left on the courier.
		 *
		 * @param string[] $lines the cart item keys that lost it, one parcel each.
		 * @param bool     $swapped whether a recalculation took it.
		 */
		private function hold_for_parcels( array $lines = [ 'item-a', 'item-b' ], bool $swapped = false ): void {
			$this->session->data['woodev_shipping_lost_choices'] = [
				'owed'    => array_fill_keys(
					$lines,
					[
						'rate'    => self::PICKUP,
						'swapped' => $swapped,
					]
				),
				'shown'   => array_fill( 0, count( $lines ), self::COURIER ),
				'parcels' => array_map( static fn( string $line ): array => [ $line ], $lines ),
			];
		}

		/** One package per line, all offering the same rates and left on `$chosen`. */
		private function parcels_in_the_cart( array $lines, array $rates, array $chosen ): void {
			$this->packages                                 = array_map( fn( string $line ): array => $this->parcel( [ $line ], $rates ), $lines );
			$this->session->data['chosen_shipping_methods'] = $chosen;
		}

		/** The order review posts `$posted`; WooCommerce had listed the courier and a flat rate for every package. */
		private function post_the_order_review( array $posted ): void {
			$this->session->data['previous_shipping_methods'] = array_fill( 0, count( $posted ), [ self::COURIER, 'flat_rate:3' ] );
			$_POST['shipping_method']                         = $posted;

			Rate_Failure_Recovery::note_classic_choice();
		}

		/** A classic submit posting `$posted`, one delivery per package. */
		private function validate_posting( ...$posted ): \WP_Error {
			$errors = new \WP_Error();

			Rate_Failure_Recovery::validate_classic_checkout( [ 'shipping_method' => $posted ], $errors );

			return $errors;
		}

		public function test_the_hold_survives_a_removed_parcel_and_refuses_the_substitute(): void {
			$this->hold_for_parcels( [ 'item-b' ] );
			// the first parcel is gone: the second one is package 0 now, with only the courier on offer
			$this->parcels_in_the_cart( [ 'item-b' ], [ self::COURIER => 1 ], [ self::COURIER ] );

			$errors = $this->validate_posting( self::COURIER );

			$this->assertSame( [ Rate_Failure_Recovery::ERROR_CODE ], $errors->get_error_codes() );
			$this->assertStringContainsString( 'there is no other one to choose', $errors->get_error_message() );
			$this->assertNotNull( $this->held() );
		}

		public function test_a_pick_after_a_removed_parcel_ends_the_hold_before_the_next_submit(): void {
			$this->hold_for_parcels();
			$this->parcels_in_the_cart( [ 'item-b' ], [ self::COURIER => 1 ], [ self::COURIER ] );
			// the form rendered after the removal
			Rate_Failure_Recovery::note_rendered_choices();

			$this->post_the_order_review( [ 'flat_rate:3' ] );

			$this->session->data['chosen_shipping_methods'] = [ 'flat_rate:3' ];
			$this->assertFalse( $this->validate_posting( 'flat_rate:3' )->has_errors() );
			$this->assertNull( $this->held() );
		}

		public function test_the_lost_rate_is_selected_back_in_a_renumbered_package(): void {
			$this->hold_for_parcels( [ 'item-b' ] );
			$offered = [
				self::COURIER => 1,
				self::PICKUP  => 1,
			];
			$this->parcels_in_the_cart( [ 'item-b' ], $offered, [ self::COURIER ] );

			$this->assertTrue( $this->validate_posting( self::COURIER )->has_errors() );
			$this->assertSame( [ self::PICKUP ], $this->session->get( 'chosen_shipping_methods' ) );
			$this->assertFalse( $this->validate_posting( self::PICKUP )->has_errors() );
		}

		/**
		 * One package per list of lines loses the pickup it had chosen, the buyer presses «Place order», and the
		 * request ends.
		 *
		 * @param string[] ...$parcels the cart item keys of each package.
		 */
		private function refuse_the_pickup_of_parcels( array ...$parcels ): void {
			$this->session->data['chosen_shipping_methods'] = array_fill( 0, count( $parcels ), self::PICKUP );

			$packages = [];

			foreach ( $parcels as $lines ) {
				$this->carrier_fails( $this->parcel( $lines, [] ) );
				$packages[] = $this->parcel( $lines, [ self::COURIER => 1 ] );
			}

			$left = array_fill( 0, count( $parcels ), self::COURIER );
			$this->calculated( $packages, $left );
			$this->assertTrue( $this->validate_posting( ...array_fill( 0, count( $parcels ), self::PICKUP ) )->has_errors() );
			Rate_Failure_Recovery::reset();
		}

		public function test_goods_split_off_after_the_loss_owe_the_lost_delivery_too(): void {
			$this->refuse_the_pickup_of_parcels( [ 'item-a', 'item-b' ] );
			$offered = [
				self::COURIER => 1,
				self::PICKUP  => 1,
			];
			// the original package recovers, the one split off it is left on the substitute
			$this->parcels_in_the_cart( [ 'item-a', 'item-b' ], $offered, [ self::PICKUP, self::COURIER ] );

			$this->assertTrue( $this->validate_posting( self::PICKUP, self::COURIER )->has_errors() );
			$this->assertSame( [ self::PICKUP, self::PICKUP ], $this->session->get( 'chosen_shipping_methods' ) );
			$this->assertFalse( $this->validate_posting( self::PICKUP, self::PICKUP )->has_errors() );
		}

		public function test_a_pick_on_one_parcel_leaves_the_other_one_refused(): void {
			$this->refuse_the_pickup_of_parcels( [ 'item-a' ], [ 'item-b' ] );
			$this->parcels_in_the_cart( [ 'item-a', 'item-b' ], [ self::COURIER => 1 ], [ self::COURIER, self::COURIER ] );

			$this->post_the_order_review( [ 'flat_rate:3', self::COURIER ] );
			$this->session->data['chosen_shipping_methods'] = [ 'flat_rate:3', self::COURIER ];

			$this->assertTrue( $this->validate_posting( 'flat_rate:3', self::COURIER )->has_errors() );
		}

		public function test_picking_the_recovered_rate_in_a_renumbered_package_places_it(): void {
			$this->refuse_the_pickup_of_parcels( [ 'item-a' ], [ 'item-b' ] );
			$offered = [
				self::COURIER => 1,
				self::PICKUP  => 1,
			];
			// the first parcel is removed, the second one is package 0 now; the form renders it
			$this->parcels_in_the_cart( [ 'item-b' ], $offered, [ self::COURIER ] );
			Rate_Failure_Recovery::note_rendered_choices();
			$this->session->data['previous_shipping_methods'] = [ array_keys( $offered ) ];
			$_POST['shipping_method']                         = [ self::PICKUP ];
			Rate_Failure_Recovery::note_classic_choice();
			$this->session->data['chosen_shipping_methods'] = [ self::PICKUP ];

			$this->assertSame( [], $this->validate_posting( self::PICKUP )->get_error_codes() );
			$this->assertNull( $this->held() );
		}

		public function test_a_pick_releases_only_the_package_it_was_made_for(): void {
			$this->hold_for_parcels( [ 'item-a', 'item-b', 'item-c' ] );
			$this->parcels_in_the_cart( [ 'item-a', 'item-b', 'item-c' ], [ self::COURIER => 1 ], [ self::COURIER, self::COURIER, self::COURIER ] );

			$this->post_the_order_review( [ 'flat_rate:3', self::COURIER, self::COURIER ] );

			$this->assertSame( [ 'item-b', 'item-c' ], array_keys( $this->held()['owed'] ) );

			$this->session->data['chosen_shipping_methods'] = [ 'flat_rate:3', self::COURIER, self::COURIER ];
			$this->assertTrue( $this->validate_posting( 'flat_rate:3', self::COURIER, self::COURIER )->has_errors() );

			$this->post_the_order_review( [ 'flat_rate:3', 'flat_rate:3', 'flat_rate:3' ] );

			$this->assertNull( $this->held() );
		}

		public function test_a_block_pick_releases_only_the_package_it_was_made_for(): void {
			$this->hold_for_parcels();
			$this->parcels_in_the_cart( [ 'item-a', 'item-b' ], [ self::COURIER => 1 ], [ self::COURIER, 'flat_rate:3' ] );
			$this->session->data['previous_shipping_methods'] = [ [ self::COURIER, 'flat_rate:3' ], [ self::COURIER, 'flat_rate:3' ] ];

			Rate_Failure_Recovery::note_block_choice( '1', 'flat_rate:3' );

			$this->assertSame( [ 'item-a' ], array_keys( $this->held()['owed'] ) );
		}

		public function test_a_block_pick_is_read_against_the_cart_when_nothing_is_calculated(): void {
			$this->hold_for_parcels();
			$this->cart->shipping_packages                    = [ $this->parcel( [ 'item-b' ], [] ) ];
			$this->session->data['chosen_shipping_methods']   = [ 'flat_rate:3' ];
			$this->session->data['previous_shipping_methods'] = [ [ self::COURIER, 'flat_rate:3' ] ];

			Rate_Failure_Recovery::note_block_choice( '0', 'flat_rate:3' );

			$this->assertSame( [ 'item-a' ], array_keys( $this->held()['owed'] ) );
		}

		public function test_a_resubmitted_swap_releases_only_the_packages_posting_a_new_delivery(): void {
			$this->hold_for_parcels( [ 'item-a', 'item-b' ], true );
			$this->parcels_in_the_cart( [ 'item-a', 'item-b' ], [ self::COURIER => 1 ], [ self::COURIER, self::COURIER ] );

			// the second package posts nothing: it is no pick there
			$this->assertTrue( $this->validate_posting( self::COURIER )->has_errors() );
			$this->assertSame( [ 'item-b' ], array_keys( $this->held()['owed'] ) );

			$this->assertFalse( $this->validate_posting( self::COURIER, self::COURIER )->has_errors() );
			$this->assertNull( $this->held() );
		}

		public function test_a_resubmit_releases_no_goods_the_buyer_was_not_shown_in_the_package(): void {
			$this->hold_for_parcels( [ 'item-a', 'item-b' ], true );
			// the parcels changed places during this very submit
			$this->parcels_in_the_cart( [ 'item-b', 'item-a' ], [ self::COURIER => 1 ], [ self::COURIER, self::COURIER ] );

			$this->assertTrue( $this->validate_posting( self::COURIER, self::COURIER )->has_errors() );
			$this->assertCount( 2, $this->held()['owed'] );
		}

		public function test_a_swap_in_another_package_is_held_beside_the_earlier_loss(): void {
			$this->declare_the_carrier_methods();
			$this->hold_for_parcels( [ 'item-a' ] );
			$this->parcels_in_the_cart( [ 'item-a', 'item-b' ], [ self::COURIER => 1 ], [ self::COURIER, self::COURIER ] );

			$this->assertTrue( $this->validate_posting( self::COURIER, self::PICKUP )->has_errors() );
			$this->assertSame( [ 'item-a', 'item-b' ], array_keys( $this->held()['owed'] ) );
			$this->assertTrue( $this->held()['owed']['item-b']['swapped'] );
			$this->assertFalse( $this->held()['owed']['item-a']['swapped'] );
		}

		public function test_a_swap_in_the_submit_that_met_a_failure_is_held_too(): void {
			$this->declare_the_carrier_methods();
			$this->session->data['chosen_shipping_methods'] = [ self::PICKUP, self::COURIER ];
			$this->carrier_fails( $this->parcel( [ 'item-a' ], [] ) );
			$this->calculated(
				[
					$this->parcel( [ 'item-a' ], [ self::COURIER => 1 ] ),
					$this->parcel( [ 'item-b' ], [ 'flat_rate:3' => 1 ] ),
				],
				[ self::COURIER, 'flat_rate:3' ]
			);

			$this->assertTrue( $this->validate_posting( self::PICKUP, self::COURIER )->has_errors() );
			$this->assertSame( [ 'item-a', 'item-b' ], array_keys( $this->held()['owed'] ) );
			$this->assertTrue( $this->held()['owed']['item-b']['swapped'] );
		}

		public function test_merged_parcels_that_lost_different_deliveries_wait_for_a_pick(): void {
			$this->hold_for_parcels();
			$this->session->data['woodev_shipping_lost_choices']['owed']['item-b']['rate'] = 'flat_rate:9';
			$this->packages = [
				$this->parcel(
					[ 'item-a', 'item-b' ],
					[
						self::COURIER => 1,
						self::PICKUP  => 1,
						'flat_rate:9' => 1,
					]
				),
			];
			$this->session->data['chosen_shipping_methods'] = [ self::PICKUP ];

			$this->assertTrue( $this->validate_posting( self::PICKUP )->has_errors() );
			$this->assertSame( [ self::PICKUP ], $this->session->get( 'chosen_shipping_methods' ) );
		}

		public function test_every_lost_rate_coming_back_in_every_parcel_is_selected_once_and_accepted(): void {
			$this->hold_for_parcels();
			$offered = [
				self::COURIER => 1,
				self::PICKUP  => 1,
			];
			$this->parcels_in_the_cart( [ 'item-a', 'item-b' ], $offered, [ self::PICKUP, self::COURIER ] );

			$this->assertTrue( $this->validate_posting( self::PICKUP, self::COURIER )->has_errors() );
			$this->assertSame( [ self::PICKUP, self::PICKUP ], $this->session->get( 'chosen_shipping_methods' ) );

			foreach ( [ 'next', 'second' ] as $submit ) {
				$this->assertFalse( $this->validate_posting( self::PICKUP, self::PICKUP )->has_errors(), $submit );
				$this->assertNull( $this->held(), $submit );
			}
		}

		public function test_a_hold_stays_while_nothing_is_calculated(): void {
			$this->hold_for_parcels();
			$this->packages = [];

			$this->assertFalse( $this->validate_posting( self::COURIER, self::COURIER )->has_errors() );
			$this->assertNotNull( $this->held() );
		}

		public function test_a_block_selection_is_judged_against_what_stood_selected_before_it(): void {
			$this->refuse_the_pickup();
			$this->assertSame( self::COURIER, $this->held()['shown'][0] );

			// a free-shipping coupon moved the selection on after the refusal; the buyer selects the courier again
			$this->session->data['chosen_shipping_methods'] = [ 'free_shipping:4' ];
			Rate_Failure_Recovery::note_store_api_order( null, [], new \Woodev_Rate_Failure_Request( 'POST', '/wc/store/v1/cart/select-shipping-rate' ) );
			$this->session->data['chosen_shipping_methods']   = [ self::COURIER ];
			$this->session->data['previous_shipping_methods'] = [ [ self::COURIER, 'free_shipping:4' ] ];

			Rate_Failure_Recovery::note_block_choice( '0', self::COURIER );

			$this->assertNull( $this->held() );
		}

		public function test_selecting_what_already_stood_selected_is_no_block_pick(): void {
			$this->refuse_the_pickup();
			$this->session->data['chosen_shipping_methods'] = [ self::COURIER ];
			Rate_Failure_Recovery::note_store_api_order( null, [], new \Woodev_Rate_Failure_Request( 'POST', '/wc/store/v1/cart/select-shipping-rate' ) );
			$this->session->data['previous_shipping_methods'] = [ [ self::COURIER, 'free_shipping:4' ] ];

			Rate_Failure_Recovery::note_block_choice( '0', self::COURIER );

			$this->assertNotNull( $this->held() );
		}

		public function test_a_restored_block_order_answers_with_totals_calculated_for_it(): void {
			$this->request( 'POST' );
			$this->lose_the_pickup();
			Rate_Failure_Recovery::add_store_api_cart_error( new \WP_Error() );
			$this->assertSame( 0, $this->cart->calculations, 'nothing was restored: the totals stand' );
			$offered = [
				self::COURIER => 1,
				self::PICKUP  => 1,
			];

			$this->assertSame( Rate_Failure_Recovery::ERROR_CODE, $this->place_block_order( self::COURIER, $offered ) );
			$this->assertSame( 1, $this->cart->calculations );
			$this->assertSame( self::PICKUP, $this->held()['shown'][0] );
		}

		public function test_the_shown_delivery_is_the_one_the_recalculation_leaves(): void {
			$this->request( 'POST' );
			$this->lose_the_pickup();
			Rate_Failure_Recovery::add_store_api_cart_error( new \WP_Error() );
			$this->cart->on_calculate = function (): void {
				$this->session->data['chosen_shipping_methods'] = [ self::COURIER ];
			};

			$this->place_block_order(
				self::COURIER,
				[
					self::COURIER => 1,
					self::PICKUP  => 1,
				]
			);

			$this->assertSame( self::COURIER, $this->held()['shown'][0] );
		}

		/** A new block order request; returns the code the cart validation refuses it with, `''` when it passes. */
		private function place_block_order( string $chosen, array $rates ): string {
			Rate_Failure_Recovery::reset();
			$this->packages                                 = [ $this->package( 'Омск', $rates ) ];
			$this->session->data['chosen_shipping_methods'] = [ $chosen ];
			$this->request( 'POST' );
			$errors = new \WP_Error();

			Rate_Failure_Recovery::add_store_api_cart_error( $errors );

			return (string) $errors->get_error_code();
		}

		public function test_repeating_a_block_order_never_places_the_other_delivery_while_the_lost_one_is_offered(): void {
			$this->request( 'POST' );
			$this->lose_the_pickup();
			Rate_Failure_Recovery::add_store_api_cart_error( new \WP_Error() );
			$offered = [
				self::COURIER => 1,
				self::PICKUP  => 1,
			];

			$this->assertSame( Rate_Failure_Recovery::ERROR_CODE, $this->place_block_order( self::COURIER, $offered ) );
			$this->assertSame( [ self::PICKUP ], $this->session->get( 'chosen_shipping_methods' ) );
			$this->assertSame( '', $this->place_block_order( self::PICKUP, $offered ) );
		}

		public function test_a_block_order_of_a_rate_the_screen_does_not_show_yet_is_refused(): void {
			$this->request( 'POST' );
			$this->lose_the_pickup();
			Rate_Failure_Recovery::add_store_api_cart_error( new \WP_Error() );
			$offered = [
				self::COURIER => 1,
				self::PICKUP  => 1,
			];

			// WooCommerce selected the returned rate itself: the screen still shows the courier.
			$this->assertSame( Rate_Failure_Recovery::ERROR_CODE, $this->place_block_order( self::PICKUP, $offered ) );
			$this->assertSame( '', $this->place_block_order( self::PICKUP, $offered ) );
		}

		public function test_every_repeat_of_a_block_order_whose_delivery_is_still_unavailable_is_refused(): void {
			$this->request( 'POST' );
			$this->lose_the_pickup();
			Rate_Failure_Recovery::add_store_api_cart_error( new \WP_Error() );
			$only_courier = [ self::COURIER => 1 ];

			foreach ( [ 'second', 'third', 'tenth' ] as $submit ) {
				$this->assertSame( Rate_Failure_Recovery::ERROR_CODE, $this->place_block_order( self::COURIER, $only_courier ), $submit );
			}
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
