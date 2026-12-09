<?php
/**
 * «Доставка при получении» (#1475, card #2299): the checkout — the delivery row, the buyer notice, the pickup point
 * verdict and the pay-for-order page.
 *
 * @package Woodev\Tests\Unit
 */

namespace Woodev\Tests\Unit\Shipping {

	use Brain\Monkey\Functions;
	use Mockery;
	use Woodev\Framework\Shipping\Delivery_On_Receipt;
	use Woodev\Framework\Shipping\Fee_Payments;
	use Woodev\Framework\Shipping\Order_Amount;
	use Woodev\Framework\Shipping\Pickup\Constraint_Checker;
	use Woodev\Framework\Shipping\Pickup\Pickup_Point;
	use Woodev\Tests\Unit\TestCase;

	// the runtime stand-in, the gateway and the carrier of the foundation's tests
	require_once __DIR__ . '/DeliveryOnReceiptTest.php';

	/**
	 * @coversDefaultClass \Woodev\Framework\Shipping\Delivery_On_Receipt
	 */
	final class DeliveryOnReceiptCheckoutTest extends TestCase {

		private const FEATURE = \Woodev_Payment_Gateway::FEATURE_DELIVERY_ON_RECEIPT;

		/** @var Woodev_Test_Delivery_On_Receipt_Runtime */
		private Woodev_Test_Delivery_On_Receipt_Runtime $wc;

		/** @var array<string, mixed> options by name. */
		private array $options = [];

		/** @return void */
		protected function setUp(): void {
			parent::setUp();

			$this->options = [];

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
			Functions\when( 'get_woocommerce_currency' )->justReturn( 'RUB' );
			Functions\when( 'wc_get_price_decimals' )->justReturn( 2 );
			Functions\when( 'wc_price' )->alias( static fn( $amount ) => '<span class="amount">' . number_format( (float) $amount, 0, '', '' ) . ' ₽</span>' );
			Functions\when( 'apply_filters' )->returnArg( 2 );
			Functions\when( 'number_format_i18n' )->alias( static fn( $number, $decimals = 0 ) => number_format( (float) $number, $decimals ) );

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
		 * One payment method of ours with the switch on and the buyer's notice text, chosen by the buyer, and a
		 * capable carrier.
		 *
		 * @param string $notice the saved notice text.
		 * @return void
		 */
		private function enable( string $notice = '' ): void {

			Delivery_On_Receipt::declare_carriers( [ Woodev_Test_Collecting_Method::class ] );

			$settings = [
				Delivery_On_Receipt::OPTION_ENABLED => 'yes',
				Delivery_On_Receipt::OPTION_NOTICE  => $notice,
			];

			$this->wc->gateways['tbank'] = new Woodev_Test_Delivery_On_Receipt_Gateway( [ self::FEATURE ], $settings );
			$this->wc->session->set( 'chosen_payment_method', 'tbank' );

			Delivery_On_Receipt::on_option_updated( 'woocommerce_tbank_settings', [], $settings );
		}

		/**
		 * @param string[] $meta the rate's meta.
		 * @return \WC_Shipping_Rate
		 */
		private function rate( array $meta ) {
			$rate = Mockery::mock( '\WC_Shipping_Rate' );
			$rate->shouldReceive( 'get_meta_data' )->andReturn( $meta );

			return $rate;
		}

		/**
		 * @param string $amount  the amount on the rate.
		 * @param string $gateway the gateway it was priced for.
		 * @return \WC_Shipping_Rate
		 */
		private function collected_rate( string $amount = '350.00', string $gateway = 'tbank' ) {
			return $this->rate(
				[
					Delivery_On_Receipt::META_AMOUNT  => $amount,
					Delivery_On_Receipt::META_TAX     => '0.00',
					Delivery_On_Receipt::META_GATEWAY => $gateway,
				]
			);
		}

		/**
		 * The cart has these packages and the buyer has chosen the first rate of each.
		 *
		 * @param array<int, \WC_Shipping_Rate> $rates one rate per package.
		 * @return void
		 */
		private function choose_rates( array $rates ): void {

			$chosen = [];

			foreach ( $rates as $key => $rate ) {
				$this->wc->packages[ $key ] = [ 'rates' => [ 'cdek:1' => $rate ] ];
				$chosen[ $key ]             = 'cdek:1';
			}

			$this->wc->session->set( 'chosen_shipping_methods', $chosen );
		}

		/**
		 * @param array $meta the line's meta.
		 * @return \WC_Order
		 */
		private function order_with_line( array $meta ) {
			$line = Mockery::mock( 'WC_Order_Item_Shipping' );
			$line->shouldReceive( 'get_meta' )->andReturnUsing( static fn( $key ) => $meta[ $key ] ?? '' );

			$order = Mockery::mock( 'WC_Order' );
			$order->shouldReceive( 'get_shipping_methods' )->andReturn( [ $line ] );

			return $order;
		}

		// ---- the amount the cart owes -----------------------------------------------------------------------

		/** @return void */
		public function test_the_cart_amount_is_the_sum_of_the_chosen_rates_priced_for_the_gateway(): void {
			$this->enable();
			$this->choose_rates( [ $this->collected_rate( '350.00' ), $this->collected_rate( '120.50' ), $this->collected_rate( '999.00', 'cod' ) ] );

			$this->assertSame( 470.5, Delivery_On_Receipt::cart_amount( 'tbank' ) );
			$this->assertSame( 1469.5, Delivery_On_Receipt::cart_amount() );
		}

		/** @return void */
		public function test_a_request_without_calculated_packages_reads_the_rates_the_session_keeps(): void {
			$this->enable();

			// a REST call: nothing calculated, but WooCommerce kept the rates of the last calculation
			$this->wc->session->set( 'chosen_shipping_methods', [ 0 => 'cdek:1' ] );
			$this->wc->session->set( 'shipping_for_package_0', [ 'rates' => [ 'cdek:1' => $this->collected_rate( '350.00' ) ] ] );

			$this->assertSame( 350.0, Delivery_On_Receipt::cart_amount( 'tbank' ) );
			$this->assertTrue( Delivery_On_Receipt::applies_to_chosen_rates( 'tbank' ) );
		}

		/** @return void */
		public function test_a_rate_without_the_amount_or_not_chosen_owes_nothing(): void {
			$this->enable();
			$this->choose_rates( [ $this->rate( [] ) ] );
			// another rate, never chosen, carries an amount
			$this->wc->packages[0]['rates']['cdek:2'] = $this->collected_rate();

			$this->assertSame( 0.0, Delivery_On_Receipt::cart_amount( 'tbank' ) );
			$this->assertFalse( Delivery_On_Receipt::applies_to_chosen_rates( 'tbank' ) );
		}

		/** @return void */
		public function test_the_mode_applies_to_the_chosen_rates_only_for_the_gateway_they_were_priced_for(): void {
			$this->enable();
			$this->choose_rates( [ $this->collected_rate() ] );

			$this->assertTrue( Delivery_On_Receipt::applies_to_chosen_rates( 'tbank' ) );
			$this->assertFalse( Delivery_On_Receipt::applies_to_chosen_rates( 'cod' ) );
			$this->assertFalse( Delivery_On_Receipt::applies_to_chosen_rates( '' ) );
		}

		/** @return void */
		public function test_without_a_capable_carrier_nothing_applies(): void {
			$this->choose_rates( [ $this->collected_rate() ] );

			$this->assertFalse( Delivery_On_Receipt::applies_to_chosen_rates( 'tbank' ) );
		}

		// ---- the delivery row -------------------------------------------------------------------------------

		/** @return void */
		public function test_a_collected_rate_shows_its_amount_in_the_delivery_row(): void {
			$label = Delivery_On_Receipt::add_amount_to_rate_label( 'СДЭК — до пункта выдачи', $this->collected_rate( '350.00' ) );

			$this->assertSame( 'СДЭК — до пункта выдачи: <span class="amount">350 ₽</span> при получении', $label );
		}

		/** @return void */
		public function test_a_rate_without_an_amount_keeps_its_label(): void {
			$this->assertSame( 'Курьер', Delivery_On_Receipt::add_amount_to_rate_label( 'Курьер', $this->rate( [] ) ) );
			$this->assertSame( 'Курьер', Delivery_On_Receipt::add_amount_to_rate_label( 'Курьер', $this->collected_rate( '0' ) ) );
			$this->assertSame( 'Курьер', Delivery_On_Receipt::add_amount_to_rate_label( 'Курьер', new \stdClass() ) );
		}

		// ---- the buyer notice -------------------------------------------------------------------------------

		/** @return void */
		public function test_the_notice_fills_the_amount_into_the_saved_text(): void {
			$this->enable( 'К оплате при получении: {сумма доставки}.' );
			$this->choose_rates( [ $this->collected_rate( '350.00' ) ] );

			$this->assertSame( 'К оплате при получении: <span class="amount">350 ₽</span>.', Delivery_On_Receipt::notice_html( 'tbank' ) );
		}

		/** @return void */
		public function test_an_empty_saved_text_falls_back_to_the_default(): void {
			$this->enable( '  ' );
			$this->choose_rates( [ $this->collected_rate( '350.00' ) ] );

			$notice = Delivery_On_Receipt::notice_html( 'tbank' );

			$this->assertStringContainsString( 'Сейчас вы оплачиваете заказ без учёта доставки.', $notice );
			$this->assertStringContainsString( '350 ₽', $notice );
			$this->assertStringNotContainsString( '{сумма доставки}', $notice );
		}

		/** @return void */
		public function test_the_merchant_text_is_escaped_but_the_amount_keeps_its_markup(): void {
			$this->enable( '<b>Платить</b> {сумма доставки}' );
			$this->choose_rates( [ $this->collected_rate( '350.00' ) ] );

			$this->assertSame( '&lt;b&gt;Платить&lt;/b&gt; <span class="amount">350 ₽</span>', Delivery_On_Receipt::notice_html( 'tbank' ) );
		}

		/** @return void */
		public function test_there_is_no_notice_when_the_mode_does_not_apply(): void {
			$this->enable();

			// the buyer chose a delivery the carrier cannot collect: its rate carries no amount (K9)
			$this->choose_rates( [ $this->rate( [] ) ] );
			$this->assertSame( '', Delivery_On_Receipt::notice_html( 'tbank' ) );

			// a rate priced for another payment method
			$this->choose_rates( [ $this->collected_rate( '350.00', 'cod' ) ] );
			$this->assertSame( '', Delivery_On_Receipt::notice_html( 'tbank' ) );

			// a gateway without the switch
			$this->choose_rates( [ $this->collected_rate() ] );
			$this->assertSame( '', Delivery_On_Receipt::notice_html( 'cod' ) );
		}

		/** @return void */
		public function test_the_notice_sums_the_packages_it_applied_to(): void {
			$this->enable( '{сумма доставки}' );
			$this->choose_rates( [ $this->collected_rate( '350.00' ), $this->collected_rate( '100.00' ) ] );

			$this->assertSame( '<span class="amount">450 ₽</span>', Delivery_On_Receipt::notice_html( 'tbank' ) );
		}

		// ---- the pay-for-order page -------------------------------------------------------------------------

		/**
		 * @param array|null $meta the shipping line's meta; `null` for «not on the pay-for-order page».
		 * @return void
		 */
		private function on_pay_page( ?array $meta ): void {

			Functions\when( 'is_wc_endpoint_url' )->alias( static fn( $endpoint = '' ) => null !== $meta && 'order-pay' === $endpoint );
			Functions\when( 'get_query_var' )->justReturn( 41 );
			Functions\when( 'absint' )->alias( static fn( $value ) => abs( (int) $value ) );
			Functions\when( 'wc_get_order' )->alias( fn() => null === $meta ? false : $this->order_with_line( $meta ) );
		}

		/** @return void */
		public function test_an_order_with_the_delivery_due_may_be_paid_only_by_gateways_with_the_switch(): void {
			$this->enable();
			$this->on_pay_page(
				[
					Delivery_On_Receipt::META_AMOUNT  => '350.00',
					Delivery_On_Receipt::META_GATEWAY => 'tbank',
				]
			);

			$offered = Delivery_On_Receipt::narrow_gateways_for_order_to_pay( [ 'cod' => 1, 'tbank' => 2, 'bacs' => 3 ] );

			$this->assertSame( [ 'tbank' => 2 ], $offered );
		}

		/** @return void */
		public function test_an_order_without_a_due_delivery_keeps_every_gateway(): void {
			$this->enable();
			$this->on_pay_page( [] );

			$all = [ 'cod' => 1, 'tbank' => 2 ];

			$this->assertSame( $all, Delivery_On_Receipt::narrow_gateways_for_order_to_pay( $all ) );
		}

		/** @return void */
		public function test_outside_the_pay_for_order_page_nothing_is_narrowed(): void {
			$this->enable();
			$this->on_pay_page( null );

			$all = [ 'cod' => 1, 'tbank' => 2 ];

			$this->assertSame( $all, Delivery_On_Receipt::narrow_gateways_for_order_to_pay( $all ) );
		}

		/** @return void */
		public function test_the_pay_for_order_page_names_the_amount_the_order_carries(): void {
			$this->enable( 'Ещё {сумма доставки}' );
			$this->on_pay_page(
				[
					Delivery_On_Receipt::META_AMOUNT  => '350.00',
					Delivery_On_Receipt::META_GATEWAY => 'tbank',
				]
			);

			$this->assertSame( 'Ещё <span class="amount">350 ₽</span>', Delivery_On_Receipt::notice_html( 'tbank' ) );
		}

		// ---- the pickup point (K4) --------------------------------------------------------------------------

		/**
		 * @param array $extra extra point fields.
		 * @return Pickup_Point
		 */
		private function point( array $extra = [] ): Pickup_Point {
			return Pickup_Point::from_array(
				array_merge(
					[
						'id'      => 'P1',
						'name'    => 'Точка',
						'lat'     => 55.75,
						'lng'     => 37.61,
						'address' => 'Москва',
						'type'    => [
							'code'  => 'PVZ',
							'label' => 'ПВЗ',
						],
					],
					$extra
				)
			);
		}

		/** @return void */
		public function test_a_point_without_cash_is_blocked_while_the_delivery_is_paid_on_receipt(): void {
			$this->enable();
			$this->choose_rates( [ $this->collected_rate() ] );

			$verdict = ( new Constraint_Checker() )->check( $this->point( [ 'accepts_cod' => false ] ), 'tbank', 0 );

			$this->assertFalse( $verdict['allowed'] );
			$this->assertSame(
				'В этом пункте нельзя оплатить доставку при получении. Выберите другой пункт или другой способ оплаты.',
				$verdict['reason']
			);
		}

		/** @return void */
		public function test_a_point_with_cash_or_of_unknown_cash_stays_open(): void {
			$this->enable();
			$this->choose_rates( [ $this->collected_rate() ] );

			$this->assertTrue( ( new Constraint_Checker() )->check( $this->point( [ 'accepts_cod' => true ] ), 'tbank', 0 )['allowed'] );
			$this->assertTrue( ( new Constraint_Checker() )->check( $this->point(), 'tbank', 0 )['allowed'] );
		}

		/** @return void */
		public function test_a_point_without_cash_stays_open_when_there_is_nothing_to_collect(): void {
			$this->enable();

			// free delivery or a delivery the carrier cannot collect: the rate carries no amount
			$this->choose_rates( [ $this->rate( [] ) ] );

			$point = $this->point( [ 'accepts_cod' => false ] );

			$this->assertTrue( ( new Constraint_Checker() )->check( $point, 'tbank', 0 )['allowed'] );
			// another payment method than the one the rate was priced for
			$this->choose_rates( [ $this->collected_rate() ] );
			$this->assertTrue( ( new Constraint_Checker() )->check( $point, 'bacs', 0 )['allowed'] );
		}

		// ---- the hooks --------------------------------------------------------------------------------------

		/** @return void */
		public function test_the_delivery_row_filter_is_wired(): void {
			$hooks = [];

			Functions\when( 'add_action' )->justReturn( true );
			Functions\when( 'add_filter' )->alias(
				static function ( $hook, $callback ) use ( &$hooks ) {
					$hooks[] = [ $hook, $callback[1] ];
				}
			);

			Delivery_On_Receipt::register();

			$this->assertContains( [ 'woocommerce_cart_shipping_method_full_label', 'add_amount_to_rate_label' ], $hooks );
		}
	}
}
