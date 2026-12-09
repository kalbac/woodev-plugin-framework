<?php
/**
 * «Доставка при получении» (#1475, card #2298): the decision, the cache identity, the rate rewrite and the order record.
 *
 * @package Woodev\Tests\Unit
 */

namespace {

	if ( ! class_exists( 'WC_Payment_Gateway', false ) ) {
		class WC_Payment_Gateway {}
	}
}

namespace Woodev\Tests\Unit\Shipping {

	use Brain\Monkey\Functions;
	use Mockery;
	use Woodev\Framework\Shipping\Delivery_On_Receipt;
	use Woodev\Framework\Shipping\Fee_Payments;
	use Woodev\Framework\Shipping\Order_Amount;
	use Woodev\Tests\Unit\TestCase;

	// the method probe and the `WC_Shipping_Method` stub live there; whichever file loads first defines them
	require_once __DIR__ . '/ShippingRateCacheTest.php';

	/** A carrier that collects the delivery price on receipt — everywhere but Belarus. */
	class Woodev_Test_Collecting_Method extends Woodev_Test_Shipping_Method_For_Rate_Cache {

		/** @return bool */
		public static function declares_delivery_on_receipt(): bool {
			return true;
		}

		/**
		 * @param array $package package.
		 * @return bool
		 */
		public function can_collect_delivery_on_receipt( array $package ): bool {
			return parent::can_collect_delivery_on_receipt( $package ) && 'BY' !== ( $package['destination']['country'] ?? '' );
		}
	}

	/** A gateway of ours; the constructor is bypassed, the two WooCommerce readers are answered from arrays. */
	class Woodev_Test_Delivery_On_Receipt_Gateway extends \Woodev_Payment_Gateway {

		/** @var string[] */
		public $supports = [];

		/** @var array<string, mixed> */
		public array $options = [];

		/**
		 * @param string[]             $supports the features the gateway lists.
		 * @param array<string, mixed> $options  its saved settings.
		 */
		public function __construct( array $supports = [], array $options = [] ) {
			$this->supports = $supports;
			$this->options  = $options;
		}

		/**
		 * @param string $feature feature.
		 * @return bool
		 */
		public function supports( $feature ) {
			return in_array( $feature, $this->supports, true );
		}

		/**
		 * @param string $key         option key.
		 * @param mixed  $empty_value fallback.
		 * @return mixed
		 */
		public function get_option( $key, $empty_value = null ) {
			return $this->options[ $key ] ?? $empty_value;
		}

		/** @return array */
		protected function get_method_form_fields() {
			return [];
		}
	}

	/** The stand-in for `WC()`: a session, a cart, the payment gateways and the shipping packages. */
	class Woodev_Test_Delivery_On_Receipt_Runtime {

		/** @var object */
		public $session;

		/** @var object|null */
		public $cart;

		/** @var array<string, object> gateways by id. */
		public array $gateways = [];

		/** @var array<int, array> the cart's shipping packages. */
		public array $packages = [];

		/** @var int how many times the payment gateways were asked for. */
		public int $gateway_reads = 0;

		/** @var array<string, mixed> what the session holds. */
		public array $session_data = [];

		/** @param float|null $goods what the cart's goods cost; `null` for no cart. */
		public function __construct( ?float $goods = 1000.0 ) {

			$this->session = new class( $this->session_data ) {
				/** @var array */
				private array $data;

				/** @param array $data backing array, shared by reference. */
				public function __construct( array &$data ) {
					$this->data = &$data;
				}

				/**
				 * @param string $key key.
				 * @return mixed
				 */
				public function get( $key ) {
					return $this->data[ $key ] ?? null;
				}

				/**
				 * @param string $key   key.
				 * @param mixed  $value value.
				 * @return void
				 */
				public function set( $key, $value ): void {
					$this->data[ $key ] = $value;
				}
			};

			$this->cart = null === $goods ? null : new class( $goods ) {
				/** @var float */
				private float $goods;

				/** @param float $goods goods total. */
				public function __construct( float $goods ) {
					$this->goods = $goods;
				}

				/** @return float */
				public function get_cart_contents_total() {
					return $this->goods;
				}
			};
		}

		/** @return object WooCommerce's gateway registry: its `payment_gateways()` lists the gateways by id. */
		public function payment_gateways(): object {
			++$this->gateway_reads;

			return new class( $this->gateways ) {
				/** @var array<string, object> */
				private array $gateways;

				/** @param array<string, object> $gateways gateways by id. */
				public function __construct( array $gateways ) {
					$this->gateways = $gateways;
				}

				/** @return array<string, object> */
				public function payment_gateways(): array {
					return $this->gateways;
				}
			};
		}

		/** @return self */
		public function shipping(): self {
			return $this;
		}

		/** @return array<int, array> */
		public function get_packages(): array {
			return $this->packages;
		}
	}

	/**
	 * @coversDefaultClass \Woodev\Framework\Shipping\Delivery_On_Receipt
	 */
	final class DeliveryOnReceiptTest extends TestCase {

		private const FEATURE = \Woodev_Payment_Gateway::FEATURE_DELIVERY_ON_RECEIPT;

		/** @var array<string, mixed> options by name. */
		private array $options = [];

		/** @var string the buyer's active currency. */
		private string $currency = 'RUB';

		/** @var Woodev_Test_Delivery_On_Receipt_Runtime */
		private Woodev_Test_Delivery_On_Receipt_Runtime $wc;

		/** @return void */
		protected function setUp(): void {
			parent::setUp();

			$this->options  = [ 'woocommerce_currency' => 'RUB' ];
			$this->currency = 'RUB';

			Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
			Functions\when( 'update_option' )->alias(
				function ( $name, $value ) {
					$this->options[ $name ] = $value;

					return true;
				}
			);
			Functions\when( 'delete_option' )->alias(
				function ( $name ) {
					unset( $this->options[ $name ] );

					return true;
				}
			);
			Functions\when( 'get_woocommerce_currency' )->alias( fn() => $this->currency );
			Functions\when( 'wc_get_price_decimals' )->justReturn( 2 );
			Functions\when( 'doing_action' )->justReturn( false );

			Order_Amount::use_runtime_for_tests( null, 2 );

			$this->wc = new Woodev_Test_Delivery_On_Receipt_Runtime();

			Delivery_On_Receipt::reset();
			Delivery_On_Receipt::use_runtime_for_tests( $this->wc );
			Fee_Payments::reset();
		}

		/** @return void */
		protected function tearDown(): void {
			Delivery_On_Receipt::reset();
			Fee_Payments::reset();
			Order_Amount::reset();

			parent::tearDown();
		}

		/**
		 * A gateway of ours that supports the feature, saved with the switch as given, and chosen by the buyer.
		 *
		 * @param string $switch   the saved switch: `yes` or `no`.
		 * @param array  $supports the features the gateway lists.
		 * @return void
		 */
		private function choose_gateway( string $switch = 'yes', array $supports = [ self::FEATURE ] ): void {

			$settings = [ Delivery_On_Receipt::OPTION_ENABLED => $switch ];

			$this->wc->gateways['tbank'] = new Woodev_Test_Delivery_On_Receipt_Gateway( $supports, $settings );
			$this->wc->session->set( 'chosen_payment_method', 'tbank' );

			// the merchant's save, as WordPress reports it
			Delivery_On_Receipt::on_option_updated( 'woocommerce_tbank_settings', [], $settings );
		}

		/** @return void */
		private function declare_carrier(): void {
			Delivery_On_Receipt::declare_carriers( [ Woodev_Test_Collecting_Method::class ] );
		}

		/**
		 * @param array<string, string> $meta the line's meta.
		 * @return \WC_Order_Item_Shipping
		 */
		private function line( array $meta ) {
			$line = Mockery::mock( 'WC_Order_Item_Shipping' );
			$line->shouldReceive( 'get_meta' )->andReturnUsing( static fn( $key ) => $meta[ $key ] ?? '' );

			return $line;
		}

		/**
		 * @param array  $lines   the order's shipping lines.
		 * @param string $payment the order's payment method.
		 * @param string $stored  the derived order meta the order already has.
		 * @return \WC_Order
		 */
		private function order( array $lines, string $payment = 'tbank', string $stored = '' ) {
			$order = Mockery::mock( 'WC_Order' );
			$order->shouldReceive( 'get_shipping_methods' )->andReturn( $lines );
			$order->shouldReceive( 'get_payment_method' )->andReturn( $payment );
			$order->shouldReceive( 'get_meta' )->with( Delivery_On_Receipt::ORDER_META_TOTAL )->andReturn( $stored );

			return $order;
		}

		/**
		 * @param string $amount  amount.
		 * @param string $tax     tax.
		 * @param string $gateway gateway id.
		 * @return \WC_Order_Item_Shipping
		 */
		private function due_line( string $amount, string $tax = '0.00', string $gateway = 'tbank' ) {
			return $this->line(
				[
					Delivery_On_Receipt::META_AMOUNT  => $amount,
					Delivery_On_Receipt::META_TAX     => $tax,
					Delivery_On_Receipt::META_GATEWAY => $gateway,
				]
			);
		}

		// ---- the registry -----------------------------------------------------------------------------------

		/** @return void */
		public function test_a_saved_switch_puts_the_gateway_in_the_registry_and_a_cleared_one_takes_it_out(): void {
			Delivery_On_Receipt::on_option_added( 'woocommerce_tbank_settings', [ 'delivery_on_receipt' => 'yes' ] );
			Delivery_On_Receipt::on_option_updated( 'woocommerce_other_settings', [], [ 'delivery_on_receipt' => 'yes' ] );

			$this->assertSame( [ 'tbank' => true, 'other' => true ], $this->options[ Delivery_On_Receipt::REGISTRY_OPTION ] );

			Delivery_On_Receipt::on_option_updated( 'woocommerce_tbank_settings', [], [ 'delivery_on_receipt' => 'no' ] );

			$this->assertSame( [ 'other' => true ], $this->options[ Delivery_On_Receipt::REGISTRY_OPTION ] );

			Delivery_On_Receipt::on_option_deleted( 'woocommerce_other_settings' );

			$this->assertArrayNotHasKey( Delivery_On_Receipt::REGISTRY_OPTION, $this->options, 'an empty registry is deleted' );
		}

		/** @return void */
		public function test_an_option_that_is_not_a_settings_option_or_has_no_switch_writes_nothing(): void {
			Functions\expect( 'update_option' )->never();
			Functions\expect( 'delete_option' )->never();

			Delivery_On_Receipt::on_option_updated( 'blogname', '', [ 'delivery_on_receipt' => 'yes' ] );
			Delivery_On_Receipt::on_option_updated( 'woocommerce_cdek_3_settings', [], [ 'title' => 'CDEK' ] );
			Delivery_On_Receipt::on_option_added( 'woocommerce_tbank_settings', 'not an array' );

			$this->assertFalse( Delivery_On_Receipt::is_used() );
		}

		// ---- the gateway ------------------------------------------------------------------------------------

		/** @return void */
		public function test_a_gateway_of_ours_with_the_feature_and_the_switch_on_is_enabled(): void {
			$this->choose_gateway();

			$this->assertTrue( Delivery_On_Receipt::is_gateway_enabled( 'tbank' ) );
		}

		/** @return void */
		public function test_a_gateway_that_lost_the_feature_or_the_switch_is_not_enabled_though_the_registry_names_it(): void {
			$this->choose_gateway();

			$this->wc->gateways['tbank']->supports = [];
			$this->assertFalse( Delivery_On_Receipt::is_gateway_enabled( 'tbank' ), 'without the feature' );

			$this->wc->gateways['tbank']->supports = [ self::FEATURE ];
			$this->wc->gateways['tbank']->options  = [ Delivery_On_Receipt::OPTION_ENABLED => 'no' ];
			$this->assertFalse( Delivery_On_Receipt::is_gateway_enabled( 'tbank' ), 'with the switch off' );
		}

		/** @return void */
		public function test_a_gateway_that_is_not_ours_is_not_enabled_whatever_its_settings_say(): void {
			Delivery_On_Receipt::on_option_added( 'woocommerce_foreign_settings', [ 'delivery_on_receipt' => 'yes' ] );

			$this->wc->gateways['foreign'] = new class() {
				/** @return bool */
				public function supports() {
					return true;
				}

				/** @return string */
				public function get_option() {
					return 'yes';
				}
			};

			$this->assertFalse( Delivery_On_Receipt::is_gateway_enabled( 'foreign' ) );
		}

		/** @return void */
		public function test_a_gateway_outside_the_registry_is_answered_without_building_the_payment_gateways(): void {
			$this->wc->gateways['cod'] = new Woodev_Test_Delivery_On_Receipt_Gateway( [ self::FEATURE ], [ 'delivery_on_receipt' => 'yes' ] );

			$this->assertFalse( Delivery_On_Receipt::is_gateway_enabled( 'cod' ) );
			$this->assertFalse( Delivery_On_Receipt::is_gateway_enabled( '' ) );
			$this->assertSame( 0, $this->wc->gateway_reads );
		}

		// ---- the plumbing -----------------------------------------------------------------------------------

		/** @return void */
		public function test_the_payment_plumbing_is_on_only_with_both_a_carrier_and_a_saved_switch(): void {
			$this->assertFalse( Fee_Payments::is_used() );

			$this->choose_gateway();
			$this->assertFalse( Fee_Payments::is_used(), 'a switch without a capable carrier' );

			$this->declare_carrier();
			$this->assertTrue( Fee_Payments::is_used() );

			Delivery_On_Receipt::on_option_updated( 'woocommerce_tbank_settings', [], [ 'delivery_on_receipt' => 'no' ] );
			$this->assertFalse( Fee_Payments::is_used(), 'a capable carrier without a switch' );
		}

		/** @return void */
		public function test_a_class_that_does_not_declare_the_capability_is_not_a_carrier(): void {
			Delivery_On_Receipt::declare_carriers( [ Woodev_Test_Shipping_Method_For_Rate_Cache::class, \stdClass::class, 42 ] );

			$this->assertFalse( Delivery_On_Receipt::has_carrier() );

			$this->declare_carrier();

			$this->assertTrue( Delivery_On_Receipt::has_carrier() );
		}

		// ---- the package key --------------------------------------------------------------------------------

		/** @return void */
		public function test_packages_are_untouched_without_a_capable_carrier(): void {
			$this->choose_gateway();

			$packages = [ [ 'contents_cost' => 100 ] ];

			$this->assertSame( $packages, Delivery_On_Receipt::add_switch_state_to_packages( $packages ) );
			$this->assertSame( 0, $this->wc->gateway_reads );
		}

		/** @return void */
		public function test_packages_are_untouched_while_no_payment_method_is_chosen(): void {
			$this->declare_carrier();

			$packages = [ [ 'contents_cost' => 100 ] ];

			$this->assertSame( $packages, Delivery_On_Receipt::add_switch_state_to_packages( $packages ) );
			$this->assertSame( 'not packages', Delivery_On_Receipt::add_switch_state_to_packages( 'not packages' ) );
		}

		/** @return array<string, array{0: string, 1: string[], 2: string}> */
		public function switch_states(): array {
			return [
				'the switch on'       => [ 'yes', [ self::FEATURE ], '1' ],
				'the switch off'      => [ 'no', [ self::FEATURE ], '0' ],
				'without the feature' => [ 'yes', [], '0' ],
			];
		}

		/**
		 * @dataProvider switch_states
		 * @param string   $switch   the saved switch.
		 * @param string[] $supports the gateway's features.
		 * @param string   $expected the package key.
		 * @return void
		 */
		public function test_every_package_carries_the_switch_state_of_the_chosen_gateway( string $switch, array $supports, string $expected ): void {
			$this->declare_carrier();
			$this->choose_gateway( $switch, $supports );

			$packages = Delivery_On_Receipt::add_switch_state_to_packages( [ [ 'contents_cost' => 100 ], [ 'contents_cost' => 50 ] ] );

			$this->assertSame( $expected, $packages[0][ Delivery_On_Receipt::PACKAGE_KEY ] );
			$this->assertSame( $expected, $packages[1][ Delivery_On_Receipt::PACKAGE_KEY ] );
		}

		/** @return void */
		public function test_switching_the_option_off_changes_the_package_so_woocommerce_recalculates(): void {
			$this->declare_carrier();
			$this->choose_gateway();

			$before = Delivery_On_Receipt::add_switch_state_to_packages( [ [ 'contents_cost' => 100 ] ] );

			$this->wc->gateways['tbank']->options = [ Delivery_On_Receipt::OPTION_ENABLED => 'no' ];
			Delivery_On_Receipt::on_option_updated( 'woocommerce_tbank_settings', [], [ 'delivery_on_receipt' => 'no' ] );

			$after = Delivery_On_Receipt::add_switch_state_to_packages( [ [ 'contents_cost' => 100 ] ] );

			$this->assertNotSame( md5( (string) json_encode( $before ) ), md5( (string) json_encode( $after ) ) );
		}

		// ---- the decision -----------------------------------------------------------------------------------

		/** @return array<string, array{0: string, 1: string, 2: string, 3: float|null, 4: bool}> */
		public function decisions(): array {
			return [
				'everything holds'            => [ 'yes', 'RU', 'RUB', 1000.0, true ],
				'the switch is off'           => [ 'no', 'RU', 'RUB', 1000.0, false ],
				'the carrier cannot collect'  => [ 'yes', 'BY', 'RUB', 1000.0, false ],
				'the buyer pays in tenge'     => [ 'yes', 'RU', 'KZT', 1000.0, false ],
				'the goods are free'          => [ 'yes', 'RU', 'RUB', 0.0, false ],
				'there is no cart (admin)'    => [ 'yes', 'RU', 'RUB', null, false ],
			];
		}

		/**
		 * @dataProvider decisions
		 * @param string     $switch   the saved switch.
		 * @param string     $country  the destination country.
		 * @param string     $currency the buyer's currency.
		 * @param float|null $goods    the cart's goods total, `null` for no cart.
		 * @param bool       $expected the decision.
		 * @return void
		 */
		public function test_the_mode_applies_only_when_every_condition_holds( string $switch, string $country, string $currency, ?float $goods, bool $expected ): void {
			$this->wc = new Woodev_Test_Delivery_On_Receipt_Runtime( $goods );
			Delivery_On_Receipt::use_runtime_for_tests( $this->wc );

			$this->declare_carrier();
			$this->choose_gateway( $switch );
			$this->currency = $currency;

			$package = [ 'destination' => [ 'country' => $country ] ];

			$this->assertSame( $expected, Delivery_On_Receipt::applies( new Woodev_Test_Collecting_Method(), $package ) );
		}

		/** @return void */
		public function test_a_method_that_did_not_declare_the_capability_never_applies(): void {
			$this->declare_carrier();
			$this->choose_gateway();

			$this->assertFalse( Delivery_On_Receipt::applies( new Woodev_Test_Shipping_Method_For_Rate_Cache(), [] ) );
		}

		/** @return void */
		public function test_the_payment_method_on_the_package_wins_over_the_session(): void {
			$this->declare_carrier();
			$this->choose_gateway();

			$method = new Woodev_Test_Collecting_Method();

			$this->assertTrue( Delivery_On_Receipt::applies( $method, [] ), 'the session names the gateway' );
			$this->assertFalse( Delivery_On_Receipt::applies( $method, [ 'chosen_payment_method' => 'cod' ] ) );
		}

		// ---- the rate rewrite -------------------------------------------------------------------------------

		/**
		 * @param float $cost   the rate's cost.
		 * @param array $taxes  the rate's taxes.
		 * @param int   $instance the rate's zone instance.
		 * @return \Mockery\MockInterface
		 */
		private function rate( float $cost, array $taxes = [], int $instance = 7 ) {
			$rate = Mockery::mock( '\WC_Shipping_Rate' );
			$rate->shouldReceive( 'get_cost' )->andReturn( (string) $cost );
			$rate->shouldReceive( 'get_taxes' )->andReturn( $taxes );
			$rate->shouldReceive( 'get_method_id' )->andReturn( 'rate-cache-method' );
			$rate->shouldReceive( 'get_instance_id' )->andReturn( $instance );

			return $rate;
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 *
		 * @return void
		 */
		public function test_a_collected_rate_costs_nothing_and_carries_the_amount_with_tax_in_its_meta(): void {
			$this->declare_carrier();
			$this->choose_gateway();

			Mockery::mock( 'alias:WC_Shipping_Zones' )->shouldReceive( 'get_shipping_method' )->with( 7 )->andReturn( new Woodev_Test_Collecting_Method() );

			$rate = $this->rate( 350.0, [ 1 => '50', 2 => '20.005' ] );
			$rate->shouldReceive( 'add_meta_data' )->once()->with( Delivery_On_Receipt::META_AMOUNT, '420.01' );
			$rate->shouldReceive( 'add_meta_data' )->once()->with( Delivery_On_Receipt::META_TAX, '70.01' );
			$rate->shouldReceive( 'add_meta_data' )->once()->with( Delivery_On_Receipt::META_GATEWAY, 'tbank' );
			$rate->shouldReceive( 'set_cost' )->once()->with( 0 );
			$rate->shouldReceive( 'set_taxes' )->once()->with( [] );

			$rates = [ 'rate-cache-method:7' => $rate ];

			$this->assertSame( $rates, Delivery_On_Receipt::move_cost_to_rate_meta( $rates, [ 'destination' => [ 'country' => 'RU' ] ] ) );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 *
		 * @return void
		 */
		public function test_a_free_rate_a_foreign_rate_and_a_rate_the_carrier_cannot_collect_are_left_alone(): void {
			$this->declare_carrier();
			$this->choose_gateway();

			$zones = Mockery::mock( 'alias:WC_Shipping_Zones' );
			$zones->shouldReceive( 'get_shipping_method' )->with( 7 )->andReturn( new Woodev_Test_Collecting_Method() );
			// a method of another plugin, and one of ours that did not declare the capability
			$zones->shouldReceive( 'get_shipping_method' )->with( 8 )->andReturn( new \stdClass() );
			$zones->shouldReceive( 'get_shipping_method' )->with( 9 )->andReturn( new Woodev_Test_Shipping_Method_For_Rate_Cache() );

			$rates = [
				'free'       => $this->rate( 0.0 ),
				'foreign'    => $this->rate( 300.0, [], 8 ),
				'undeclared' => $this->rate( 300.0, [], 9 ),
				'not a rate' => new \stdClass(),
			];

			foreach ( [ 'free', 'foreign', 'undeclared' ] as $key ) {
				$rates[ $key ]->shouldNotReceive( 'set_cost' );
				$rates[ $key ]->shouldNotReceive( 'add_meta_data' );
			}

			Delivery_On_Receipt::move_cost_to_rate_meta( $rates, [ 'destination' => [ 'country' => 'RU' ] ] );

			// Belarus: the carrier narrows the capability by the package
			$belarus = $this->rate( 300.0 );
			$belarus->shouldNotReceive( 'set_cost' );

			Delivery_On_Receipt::move_cost_to_rate_meta( [ $belarus ], [ 'destination' => [ 'country' => 'BY' ] ] );
		}

		/** @return void */
		public function test_rates_are_not_looked_at_while_the_chosen_gateway_has_no_switch(): void {
			$this->declare_carrier();
			$this->choose_gateway( 'no' );

			// no expectation at all: any call on the rate fails the test
			$rate = Mockery::mock( '\WC_Shipping_Rate' );

			Delivery_On_Receipt::move_cost_to_rate_meta( [ $rate ], [] );

			$this->assertSame( 'not rates', Delivery_On_Receipt::move_cost_to_rate_meta( 'not rates', [] ) );
		}

		// ---- the order --------------------------------------------------------------------------------------

		/** @return void */
		public function test_the_due_amount_is_summed_over_the_shipping_lines_that_carry_it(): void {
			$first  = $this->due_line( '350.50', '58.42' );
			$second = $this->due_line( '120.00' );
			$order  = $this->order( [ $first, $this->line( [] ), $second ] );

			$due = Delivery_On_Receipt::due( $order );

			$this->assertSame( 470.5, $due['amount'] );
			$this->assertSame( 58.42, $due['tax'] );
			$this->assertCount( 2, $due['lines'] );
			$this->assertSame( $first, $due['lines'][0]['line'] );
			$this->assertSame( [ 120.0, 0.0, 'tbank' ], [ $due['lines'][1]['amount'], $due['lines'][1]['tax'], $due['lines'][1]['gateway'] ] );
		}

		/** @return void */
		public function test_an_order_without_such_a_line_owes_nothing(): void {
			$due = Delivery_On_Receipt::due( $this->order( [ $this->line( [] ) ] ) );

			$this->assertSame( [ 'amount' => 0.0, 'tax' => 0.0, 'lines' => [] ], $due );
		}

		/** @return void */
		public function test_an_order_build_writes_the_derived_total_from_the_lines(): void {
			$order = $this->order( [ $this->due_line( '350.00' ), $this->due_line( '120.5' ) ] );
			$order->shouldReceive( 'update_meta_data' )->once()->with( Delivery_On_Receipt::ORDER_META_TOTAL, '470.50' );
			$order->shouldNotReceive( 'save' );

			Delivery_On_Receipt::on_checkout_create_order( $order );
		}

		/** @return void */
		public function test_a_retry_without_the_mode_deletes_the_derived_total(): void {
			$order = $this->order( [ $this->line( [] ) ], 'cod', '470.50' );
			$order->shouldReceive( 'delete_meta_data' )->once()->with( Delivery_On_Receipt::ORDER_META_TOTAL );

			Delivery_On_Receipt::on_checkout_create_order( $order );
		}

		/** @return void */
		public function test_an_order_that_never_had_the_mode_is_not_written_to(): void {
			$order = $this->order( [ $this->line( [] ) ], 'cod' );
			$order->shouldNotReceive( 'update_meta_data' );
			$order->shouldNotReceive( 'delete_meta_data' );
			$order->shouldNotReceive( 'save' );

			Delivery_On_Receipt::on_checkout_create_order( $order );
			Delivery_On_Receipt::on_store_api_order_processed( $order );
			Delivery_On_Receipt::on_checkout_create_order( 'not an order' );
		}

		/** @return void */
		public function test_the_block_checkout_saves_the_order_only_when_the_record_changed(): void {
			$changed = $this->order( [ $this->due_line( '350.00' ) ] );
			$changed->shouldReceive( 'update_meta_data' )->once()->with( Delivery_On_Receipt::ORDER_META_TOTAL, '350.00' );
			$changed->shouldReceive( 'save' )->once();

			Delivery_On_Receipt::on_store_api_order_processed( $changed );

			$same = $this->order( [ $this->due_line( '350.00' ) ], 'tbank', '350.00' );
			$same->shouldNotReceive( 'update_meta_data' );
			$same->shouldNotReceive( 'save' );

			Delivery_On_Receipt::on_store_api_order_processed( $same );
		}

		/** @return void */
		public function test_an_order_paid_by_another_gateway_than_its_delivery_was_priced_for_is_stopped(): void {
			$this->wc->packages     = [ 0 => [], 1 => [] ];
			$this->wc->session_data = [
				'shipping_for_package_0' => [ 'package_hash' => 'a' ],
				'shipping_for_package_1' => [ 'package_hash' => 'b' ],
			];

			$order = $this->order( [ $this->due_line( '350.00' ) ], 'cod' );
			$order->shouldNotReceive( 'update_meta_data' );

			try {
				Delivery_On_Receipt::on_checkout_create_order( $order );
				$this->fail( 'the order was built' );
			} catch ( \Exception $exception ) {
				$this->assertStringContainsString( 'refresh the page', $exception->getMessage() );
			}

			// the next request prices the delivery again
			$this->assertNull( $this->wc->session->get( 'shipping_for_package_0' ) );
			$this->assertNull( $this->wc->session->get( 'shipping_for_package_1' ) );
			$this->assertTrue( $this->wc->session->get( 'refresh_totals' ) );
		}

		/** @return void */
		public function test_register_wires_the_hooks_once_however_many_plugins_call_it(): void {
			$hooks = [];

			Functions\when( 'add_action' )->alias(
				static function ( $hook, $callback ) use ( &$hooks ) {
					$hooks[] = [ $hook, $callback[1] ];
				}
			);
			Functions\when( 'add_filter' )->alias(
				static function ( $hook, $callback ) use ( &$hooks ) {
					$hooks[] = [ $hook, $callback[1] ];
				}
			);

			Delivery_On_Receipt::register();
			Delivery_On_Receipt::register();

			$this->assertSame(
				[
					[ 'added_option', 'on_option_added' ],
					[ 'updated_option', 'on_option_updated' ],
					[ 'deleted_option', 'on_option_deleted' ],
					[ 'woocommerce_cart_shipping_packages', 'add_switch_state_to_packages' ],
					[ 'woocommerce_package_rates', 'move_cost_to_rate_meta' ],
					[ 'woocommerce_cart_shipping_method_full_label', 'add_amount_to_rate_label' ],
					// the classic PRE-save hook: `woocommerce_checkout_order_processed` runs after the order is stored
					[ 'woocommerce_checkout_create_order', 'on_checkout_create_order' ],
					[ 'woocommerce_store_api_checkout_order_processed', 'on_store_api_order_processed' ],
					// the order-side views and notes (#2300) ride on the same single wiring
					[ 'woocommerce_get_order_item_totals', 'add_totals_row' ],
					[ 'woocommerce_admin_order_totals_after_shipping', 'print_admin_row' ],
					[ 'woocommerce_checkout_order_created', 'note_order_created' ],
					[ 'woocommerce_store_api_checkout_order_processed', 'note_order_created' ],
					[ 'woodev_shipping_delivery_status_changed', 'note_return' ],
				],
				$hooks
			);
		}
	}
}
