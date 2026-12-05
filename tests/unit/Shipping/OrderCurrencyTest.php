<?php
/**
 * The export of an order placed in another currency (#2209): the order stores the buyer's amounts, the carrier is
 * asked in the shop currency, and the rate is the one the order itself keeps.
 *
 * @package Woodev\Tests\Unit
 */

namespace Woodev\Tests\Unit\Shipping;

use Brain\Monkey\Functions;
use Mockery;
use Woodev\Framework\Shipping\Admin\Orders\{Order_Editor, Orders_Registry};
use Woodev\Framework\Shipping\Order\{Carrier_Order_Lines, Order_Currency};
use Woodev\Framework\Shipping\{Carrier_Service, Shipping_Method};
use Woodev\Tests\Unit\TestCase;

require_once __DIR__ . '/ShippingRateCacheTest.php';

/** A carrier with one service priced on the declared value. */
class Woodev_Test_Declared_Service_Method extends Woodev_Test_Shipping_Method_For_Rate_Cache {

	/** @return Carrier_Service[] */
	protected function declare_services(): array {
		return [ new Carrier_Service( 'INSURANCE', 'Страхование', 'value', Carrier_Service::SOURCE_DECLARED_VALUE ) ];
	}
}

/** @coversDefaultClass \Woodev\Framework\Shipping\Order\Order_Currency */
final class OrderCurrencyTest extends TestCase {

	/** @var mixed what a site's `woodev_shipping_order_currency_rate` callback answers; `false` = no callback */
	private $site_rate = false;

	/** @return void */
	protected function setUp(): void {
		parent::setUp();

		$this->site_rate = false;

		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => 'woocommerce_currency' === $name ? 'RUB' : $fallback );
		Functions\when( 'apply_filters' )->alias(
			fn( $tag, $value = null ) => 'woodev_shipping_order_currency_rate' === $tag && false !== $this->site_rate ? $this->site_rate : $value
		);
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'wc_get_price_decimals' )->justReturn( 2 );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	/**
	 * An order in the given currency, holding one line.
	 *
	 * @param string $currency order currency.
	 * @param array  $meta     order meta.
	 * @param string $payment  gateway id.
	 * @param float  $total    the line's total, in the order currency.
	 * @return \Mockery\MockInterface&\WC_Order
	 */
	private function order( string $currency = 'USD', array $meta = [], string $payment = 'bacs', float $total = 25.0 ) {
		$item = $this->item( $total );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_currency' )->andReturn( $currency );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( static fn( $key ) => $meta[ $key ] ?? '' );
		$order->shouldReceive( 'get_payment_method' )->andReturn( $payment );
		$order->shouldReceive( 'get_shipping_methods' )->andReturn( [] );
		$order->shouldReceive( 'get_items' )->with( 'line_item' )->andReturn( [ $item ] );

		return $order;
	}

	/**
	 * @param float $total line total.
	 * @return \Mockery\MockInterface&\WC_Order_Item_Product
	 */
	private function item( float $total ) {
		$product = Mockery::mock( 'WC_Product' );
		$product->shouldReceive( 'needs_shipping' )->andReturn( true );

		$item = Mockery::mock( 'WC_Order_Item_Product' );
		$item->shouldReceive( 'get_product' )->andReturn( $product );
		$item->shouldReceive( 'get_total' )->andReturn( $total );

		return $item;
	}

	/** @return array<string, string> FOX's meta of an order paid in dollars at 0.0125 dollar a rouble. */
	private function fox( string $base = 'RUB' ): array {
		return [
			'_woocs_order_rate'          => '0.0125',
			'_woocs_order_base_currency' => $base,
		];
	}

	/** @return void */
	public function test_the_rate_fox_stored_in_the_order_converts_both_ways(): void {
		$order = $this->order( 'USD', $this->fox() );

		$this->assertSame( 2000.0, Order_Currency::to_shop( $order, 25.0 ) );
		$this->assertSame( 25.0, Order_Currency::from_shop( $order, 2000.0 ) );
	}

	/** @return void */
	public function test_an_order_in_the_shop_currency_is_left_alone(): void {
		$order = $this->order( 'RUB', $this->fox(), 'cod' );

		$this->assertSame( 25.0, Order_Currency::to_shop( $order, 25.0 ) );
		$this->assertNull( Order_Currency::export_refusal( $order ) );
	}

	/** @return void */
	public function test_a_rate_counted_from_another_base_currency_is_not_used(): void {
		$this->assertNull( Order_Currency::rate( $this->order( 'USD', $this->fox( 'EUR' ) ) ) );
	}

	/** @return void */
	public function test_another_plugin_names_the_rate_through_the_filter_and_a_useless_answer_is_unknown(): void {
		$order = $this->order();

		$this->site_rate = '0.02';
		$this->assertSame( 0.02, Order_Currency::rate( $order ) );

		foreach ( [ 0, -1, 'нет', null ] as $answer ) {
			$this->site_rate = $answer;
			$this->assertNull( Order_Currency::rate( $order ) );
		}
	}

	/** @return void */
	public function test_payment_on_receipt_in_another_currency_is_refused_even_with_a_rate(): void {
		$refusal = Order_Currency::export_refusal( $this->order( 'USD', $this->fox(), 'cod' ) );

		$this->assertStringContainsString( 'USD', $refusal );
		$this->assertStringContainsString( 'RUB', $refusal );
		$this->assertStringContainsString( 'оплатой при получении', $refusal );
	}

	/** @return void */
	public function test_a_prepaid_order_in_another_currency_is_not_refused(): void {
		$this->assertNull( Order_Currency::export_refusal( $this->order( 'USD', $this->fox() ) ) );
		$this->assertNull( Order_Currency::export_refusal( $this->order() ), 'without a method nothing asks for converted amounts' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_an_opted_in_method_cannot_export_a_foreign_order_without_a_rate(): void {
		$zones = Mockery::mock( 'alias:WC_Shipping_Zones' );
		$line  = Mockery::mock( 'WC_Order_Item_Shipping' );
		$line->shouldReceive( 'get_instance_id' )->andReturn( 1 );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );
		$order->shouldReceive( 'get_meta' )->andReturn( '' );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'bacs' );
		$order->shouldReceive( 'get_shipping_methods' )->andReturn( [ $line ] );

		$zones->shouldReceive( 'get_shipping_method' )->with( 1 )->andReturn( $this->method( true ) );

		$this->assertStringContainsString( 'курс', Order_Currency::export_refusal( $order ) );
	}

	/** @return void */
	public function test_the_declared_value_and_services_of_an_opted_in_method_are_in_the_shop_currency(): void {
		$method = $this->method( true );
		$order  = $this->order( 'USD', $this->fox() );

		$this->assertSame( 2000.0, $method->resolve_insurance_for_order( $order )['declared_value'] );
		$this->assertSame( 2000.0, $method->resolve_services_for_order( $order )[0]['parameter'] );
		$this->assertSame( 800.0, $method->resolve_services_for_order( $order, [ $this->item( 10.0 ) ] )[0]['parameter'], 'a split shipment' );
	}

	/** @return void */
	public function test_a_quoted_declared_value_is_revalued_from_the_converted_order(): void {
		$snapshot = '{"version":1,"services":[{"code":"INSURANCE","name":"Страхование","parameter":25}]}';
		$line     = Mockery::mock( 'WC_Order_Item_Shipping' );
		$line->shouldReceive( 'get_method_id' )->andReturn( 'test_rate_cache' );
		$line->shouldReceive( 'get_meta' )->andReturn( $snapshot );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( fn( $key ) => $this->fox()[ $key ] ?? '' );
		$order->shouldReceive( 'get_items' )->with( 'line_item' )->andReturn( [ $this->item( 25.0 ) ] );
		$order->shouldReceive( 'get_items' )->with( 'shipping' )->andReturn( [ $line ] );
		$order->shouldReceive( 'get_shipping_methods' )->andReturn( [ $line ] );

		$method     = $this->method( true );
		$method->id = 'test_rate_cache';

		$this->assertSame( 2000.0, (float) $method->resolve_services_for_order( $order )[0]['parameter'] );
	}

	/** @return void */
	public function test_a_method_without_the_opt_in_keeps_the_order_amounts(): void {
		$method = $this->method( false );
		$order  = $this->order( 'USD', $this->fox() );

		$this->assertSame( 25.0, $method->resolve_insurance_for_order( $order )['declared_value'] );
		$this->assertSame( 25.0, $method->resolve_services_for_order( $order )[0]['parameter'] );
	}

	/** @return void */
	public function test_carrier_lines_in_the_shop_currency_add_up_to_the_converted_total(): void {
		$product = Mockery::mock( 'WC_Product' );
		$product->shouldReceive( 'get_sku' )->andReturn( 'SKU' );
		$product->shouldReceive( 'get_tax_status' )->andReturn( 'taxable' );

		$item = Mockery::mock( 'WC_Order_Item_Product' );
		$item->shouldReceive( 'get_quantity' )->andReturn( 3 );
		$item->shouldReceive( 'get_name' )->andReturn( 'Чай' );
		$item->shouldReceive( 'get_product' )->andReturn( $product );
		$item->shouldReceive( 'get_tax_class' )->andReturn( '' );
		$item->shouldReceive( 'get_taxes' )->andReturn( [] );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );
		$order->shouldReceive( 'get_meta' )->andReturnUsing(
			static fn( $key ) => [
				'_woocs_order_rate'          => '0.0123',
				'_woocs_order_base_currency' => 'RUB',
			][ $key ] ?? ''
		);
		$order->shouldReceive( 'get_items' )->with( 'line_item' )->andReturn( [ 1 => $item ] );
		$order->shouldReceive( 'get_items' )->with( 'fee' )->andReturn( [] );
		$order->shouldReceive( 'get_qty_refunded_for_item' )->andReturn( 0 );
		$order->shouldReceive( 'get_item_total' )->andReturn( 4.1 );

		$lines = Carrier_Order_Lines::from_order_in_shop_currency( $order );
		$total = 0;

		foreach ( $lines as $line ) {
			$this->assertSame( $line->get_total_minor(), $line->get_unit_price_minor() * $line->get_quantity() );
			$total += $line->get_total_minor();
		}

		// 3 × 4.10 USD = 12.30 USD = 1000.00 RUB
		$this->assertSame( 100000, $total );
		$this->assertSame( 1230, Carrier_Order_Lines::from_order( $order )[0]->get_total_minor(), 'the unconverted builder is unchanged' );
	}

	/** @return void */
	public function test_the_wizard_prices_a_new_line_of_a_foreign_order_in_its_currency(): void {
		Functions\when( 'wc_get_price_excluding_tax' )->justReturn( 800 );
		Functions\when( 'wc_get_rounding_precision' )->justReturn( 6 );
		Functions\when( 'wc_format_decimal' )->returnArg();

		$item = Mockery::mock( 'WC_Order_Item_Product' );
		$item->shouldReceive( 'get_id' )->andReturn( 0 );
		$item->shouldReceive( 'set_quantity' )->once()->with( 2 );
		$item->shouldReceive( 'set_subtotal' )->once()->with( 20.0 );
		$item->shouldReceive( 'set_total' )->once()->with( 20.0 );

		$method = new \ReflectionMethod( Order_Editor::class, 'price_line' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$method->invoke(
			new Order_Editor( Mockery::mock( Orders_Registry::class ) ),
			$this->order( 'USD', $this->fox() ),
			$item,
			[
				'quantity' => 2,
				'price'    => null,
				'product'  => Mockery::mock( 'WC_Product' ),
			]
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_a_removed_zone_instance_does_not_lift_the_missing_rate_refusal(): void {
		Mockery::mock( 'alias:WC_Shipping_Zones' )->shouldReceive( 'get_shipping_method' )->with( 123 )->andReturn( false );

		$shipping = Mockery::mock();
		$shipping->shouldReceive( 'get_shipping_methods' )->andReturn( [ 'test_rate_cache' => $this->method( true ) ] );
		$woocommerce = Mockery::mock();
		$woocommerce->shouldReceive( 'shipping' )->andReturn( $shipping );
		Functions\when( 'WC' )->justReturn( $woocommerce );

		$line = Mockery::mock( 'WC_Order_Item_Shipping' );
		$line->shouldReceive( 'get_instance_id' )->andReturn( 123 );
		$line->shouldReceive( 'get_method_id' )->andReturn( 'test_rate_cache' );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );
		$order->shouldReceive( 'get_meta' )->andReturn( '' );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'bacs' );
		$order->shouldReceive( 'get_shipping_methods' )->andReturn( [ $line ] );

		$this->assertStringContainsString( 'курс', (string) Order_Currency::export_refusal( $order ) );
	}

	/** @return void */
	public function test_a_requested_conversion_without_a_rate_is_refused_instead_of_guessed(): void {
		$order = $this->order();
		$empty = Mockery::mock( 'WC_Order' );
		$empty->shouldReceive( 'get_currency' )->andReturn( 'USD' );
		$empty->shouldReceive( 'get_meta' )->andReturn( '' );
		$empty->shouldReceive( 'get_items' )->andReturn( [] );

		$conversions = [
			'to_shop'       => static fn() => Order_Currency::to_shop( $order, 25.0 ),
			'from_shop'     => static fn() => Order_Currency::from_shop( $order, 25.0 ),
			'insurance'     => fn() => $this->method( true )->resolve_insurance_for_order( $order ),
			'carrier lines' => static fn() => Carrier_Order_Lines::from_order_in_shop_currency( $empty ),
		];

		foreach ( $conversions as $name => $convert ) {
			try {
				$convert();
				$this->fail( $name . ' answered without a rate' );
			} catch ( \UnexpectedValueException $exception ) {
				$this->assertStringContainsString( 'курс', $exception->getMessage(), $name );
			}
		}

		$this->assertSame( 25.0, $this->method( false )->resolve_insurance_for_order( $order )['declared_value'], 'the legacy path' );
	}

	/** @return void */
	public function test_the_declared_value_is_rounded_once_over_the_lines_as_the_carrier_lines_are(): void {
		$order = $this->order(
			'USD',
			[
				'_woocs_order_rate'          => '0.0123',
				'_woocs_order_base_currency' => 'RUB',
			]
		);
		$items = [ $this->item( 1.01 ), $this->item( 1.01 ) ];

		// 2.02 / 0.0123 = 164.227…; each line rounded on its own gives 82.11 + 82.11
		$this->assertEqualsWithDelta( 164.23, $this->method( true )->resolve_insurance_for_order( $order, $items )['declared_value'], 0.0001 );
	}

	/**
	 * @param bool $opted_in whether it declares {@see Shipping_Method::FEATURE_SHOP_CURRENCY}.
	 * @return Woodev_Test_Declared_Service_Method
	 */
	private function method( bool $opted_in ): Woodev_Test_Declared_Service_Method {
		$method             = new Woodev_Test_Declared_Service_Method();
		$method->supports[] = Shipping_Method::FEATURE_INSURANCE;

		if ( $opted_in ) {
			$method->supports[] = Shipping_Method::FEATURE_SHOP_CURRENCY;
		}

		$method->option_values[ Shipping_Method::OPTION_INSURANCE ] = 'always';
		$method->option_values[ Shipping_Method::OPTION_SERVICES ]  = [ 'INSURANCE' ];

		return $method;
	}
}
