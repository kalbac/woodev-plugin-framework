<?php
/**
 * Unit: the admin order editor and «доставка при получении» (#2311) — a delivery paid on receipt keeps the amount its
 * shipping line holds across an edit: open, refresh the same rate, save unchanged.
 *
 * @package Woodev\Tests\Unit\Shipping\Admin
 */

namespace {

	if ( ! class_exists( 'WC_Order_Item_Shipping', false ) ) {

		/** A shipping line that keeps what it is given: the editor builds a real one, and reads it back. */
		class WC_Order_Item_Shipping {

			/** @var string */
			private $total = '0';

			/** @var string */
			private $method_id = '';

			/** @var int */
			private $instance_id = 0;

			/** @var array<string, mixed> */
			private $meta = [];

			/** @param string $title title. */
			public function set_method_title( $title ): void {
			}

			/** @param string $id method id. */
			public function set_method_id( $id ): void {
				$this->method_id = (string) $id;
			}

			/** @param int $id instance id. */
			public function set_instance_id( $id ): void {
				$this->instance_id = (int) $id;
			}

			/** @param string $total total. */
			public function set_total( $total ): void {
				$this->total = (string) $total;
			}

			/** @return string */
			public function get_total() {
				return $this->total;
			}

			/** @return string */
			public function get_method_id() {
				return $this->method_id;
			}

			/** @return int */
			public function get_instance_id() {
				return $this->instance_id;
			}

			/**
			 * @param string $key    key.
			 * @param mixed  $value  value.
			 * @param bool   $unique unique.
			 */
			public function add_meta_data( $key, $value, $unique = false ): void {
				$this->meta[ $key ] = $value;
			}

			/**
			 * @param string $key   key.
			 * @param mixed  $value value.
			 */
			public function update_meta_data( $key, $value ): void {
				$this->meta[ $key ] = $value;
			}

			/** @param string $key key. */
			public function delete_meta_data( $key ): void {
				unset( $this->meta[ $key ] );
			}

			/**
			 * @param string $key key.
			 * @return mixed
			 */
			public function get_meta( $key ) {
				return $this->meta[ $key ] ?? '';
			}
		}
	}
}

namespace Woodev\Tests\Unit\Shipping\Admin {


use Brain\Monkey\Functions;
use Mockery;
use Woodev\Framework\Shipping\Admin\Orders\{Order_Editor, Order_Payload_Validator, Orders_Registry};
use Woodev\Framework\Shipping\Delivery_On_Receipt;
use Woodev\Framework\Shipping\Fee_Payments;
use Woodev\Framework\Shipping\Order_Amount;
use Woodev\Tests\Unit\Shipping\{Woodev_Test_Collecting_Method, Woodev_Test_Delivery_On_Receipt_Gateway, Woodev_Test_Delivery_On_Receipt_Runtime};
use Woodev\Tests\Unit\TestCase;

// the runtime stand-in, the gateway and the capable carrier of the checkout tests
require_once dirname( __DIR__ ) . '/DeliveryOnReceiptTest.php';

/**
 * @covers \Woodev\Framework\Shipping\Admin\Orders\Order_Editor::apply_shipping_line
 * @covers \Woodev\Framework\Shipping\Delivery_On_Receipt::apply_to_edited_line
 * @covers \Woodev\Framework\Shipping\Delivery_On_Receipt::edit_refusal
 */
final class OrderEditorDeliveryOnReceiptTest extends TestCase {

	private const FEATURE = \Woodev_Payment_Gateway::FEATURE_DELIVERY_ON_RECEIPT;

	/** @var array<string, mixed> options by name. */
	private array $options = [];

	/** @var Woodev_Test_Delivery_On_Receipt_Runtime */
	private Woodev_Test_Delivery_On_Receipt_Runtime $wc;

	/** @var array<string, mixed> the order's own meta. */
	private array $order_meta = [];

	/** @var \WC_Order_Item_Shipping[] the order's shipping lines. */
	private array $lines = [];

	protected function setUp(): void {
		parent::setUp();

		$this->options    = [ 'woocommerce_currency' => 'RUB' ];
		$this->order_meta = [];
		$this->lines      = [];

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

		Order_Amount::use_runtime_for_tests( null, 2 );

		$this->wc = new Woodev_Test_Delivery_On_Receipt_Runtime();

		Delivery_On_Receipt::reset();
		Delivery_On_Receipt::use_runtime_for_tests( $this->wc );
		Fee_Payments::reset();
	}

	protected function tearDown(): void {
		Delivery_On_Receipt::reset();
		Fee_Payments::reset();
		Order_Amount::reset();

		parent::tearDown();
	}

	/**
	 * A capable carrier and a payment method of ours with the switch on.
	 *
	 * @param string $switch the saved switch.
	 * @return void
	 */
	private function enable( string $switch = 'yes' ): void {
		Delivery_On_Receipt::declare_carriers( [ Woodev_Test_Collecting_Method::class ] );

		$settings = [ Delivery_On_Receipt::OPTION_ENABLED => $switch ];

		$this->wc->gateways['tbank'] = new Woodev_Test_Delivery_On_Receipt_Gateway( [ self::FEATURE ], $settings );

		Delivery_On_Receipt::on_option_updated( 'woocommerce_tbank_settings', [], $settings );

		Mockery::mock( 'alias:WC_Shipping_Zones' )->shouldReceive( 'get_shipping_method' )->with( 7 )->andReturn( new Woodev_Test_Collecting_Method() );
	}

	/**
	 * A shipping line with its meta kept in an array.
	 *
	 * @param string               $total the line's total.
	 * @param array<string, mixed> $meta  its meta.
	 * @return \WC_Order_Item_Shipping
	 */
	private function line( string $total, array $meta = [] ) {
		$line = new \WC_Order_Item_Shipping();
		$line->set_total( $total );
		$line->set_method_id( 'rate-cache-method' );
		$line->set_instance_id( 7 );

		foreach ( $meta as $key => $value ) {
			$line->update_meta_data( $key, $value );
		}

		return $line;
	}

	/**
	 * An order paid with `tbank` for 1000 ₽ of goods, delivered to Russia, holding `$this->lines`.
	 *
	 * @param string $payment the payment method.
	 * @return \WC_Order
	 */
	private function order( string $payment = 'tbank' ) {
		$product = Mockery::mock( 'WC_Order_Item_Product' );
		$product->shouldReceive( 'get_total' )->andReturn( '1000' );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_payment_method' )->andReturn( $payment );
		$order->shouldReceive( 'get_currency' )->andReturn( 'RUB' );
		$order->shouldReceive( 'get_items' )->andReturn( [ $product ] );
		$order->shouldReceive( 'get_shipping_country' )->andReturn( 'RU' );
		$order->shouldReceive( 'get_address' )->andReturn( [ 'country' => 'RU', 'city' => 'Москва', 'address_1' => 'Тверская 1' ] );
		$order->shouldReceive( 'get_shipping_methods' )->andReturnUsing( fn() => $this->lines );
		$order->shouldReceive( 'remove_item' )->andReturnUsing(
			function ( $id ): void {
				unset( $this->lines[ $id ] );
			}
		);
		$order->shouldReceive( 'add_item' )->andReturnUsing(
			function ( $item ): void {
				$this->lines[] = $item;
			}
		);
		$order->shouldReceive( 'get_meta' )->andReturnUsing( fn( $key ) => $this->order_meta[ $key ] ?? '' );
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing(
			function ( $key, $value ): void {
				$this->order_meta[ $key ] = $value;
			}
		);
		$order->shouldReceive( 'delete_meta_data' )->andReturnUsing(
			function ( $key ): void {
				unset( $this->order_meta[ $key ] );
			}
		);

		return $order;
	}

	/**
	 * The order as the manager opened it: a line of 0 ₽ with 350 ₽ to collect on receipt, 50 ₽ of it tax.
	 *
	 * @return \WC_Order
	 */
	private function order_with_collected_line() {
		$this->lines[41] = $this->line(
			'0',
			[
				Delivery_On_Receipt::META_AMOUNT  => '350.00',
				Delivery_On_Receipt::META_TAX     => '50.00',
				Delivery_On_Receipt::META_GATEWAY => 'tbank',
				'tariff'                          => '137',
			]
		);
		$this->order_meta[ Delivery_On_Receipt::ORDER_META_TOTAL ] = '350.00';

		return $this->order();
	}

	/**
	 * What the wizard sends: the rate it refreshed (meta of the ADMIN quote — no amount) at the price it shows.
	 *
	 * @param string               $cost the price on the line.
	 * @param array<string, mixed> $meta the refreshed quote's meta.
	 * @return array<string, mixed>
	 */
	private function payload_line( string $cost, array $meta = [ 'tariff' => '137' ] ): array {
		return [
			'method_id'   => 'rate-cache-method',
			'instance_id' => 7,
			'rate_id'     => 'rate-cache-method:7',
			'label'       => 'СДЭК',
			'cost'        => $cost,
			'meta'        => $meta,
		];
	}

	/**
	 * Runs the editor's private step the way a save does.
	 *
	 * @param \WC_Order            $order the order.
	 * @param array<string, mixed> $line  the validated shipping line.
	 * @return \WC_Order_Item_Shipping the line the order holds afterwards.
	 */
	private function apply( $order, array $line ) {
		$editor = new Order_Editor( Orders_Registry::instance(), Mockery::mock( Order_Payload_Validator::class ) );
		$step   = new \ReflectionMethod( $editor, 'apply_shipping_line' );

		if ( PHP_VERSION_ID < 80100 ) {
			$step->setAccessible( true );
		}

		$step->invoke( $editor, $order, $line );

		$this->assertCount( 1, $this->lines, 'the order holds exactly the one line the editor wrote' );

		return end( $this->lines );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_a_line_of_zero_with_an_amount_keeps_it_when_the_same_rate_is_refreshed_and_saved_unchanged(): void {
		$this->enable();

		$line = $this->apply( $this->order_with_collected_line(), $this->payload_line( '0' ) );

		$this->assertSame( '0', $line->get_total() );
		$this->assertSame( '350.00', $line->get_meta( Delivery_On_Receipt::META_AMOUNT ) );
		$this->assertSame( '50.00', $line->get_meta( Delivery_On_Receipt::META_TAX ) );
		$this->assertSame( 'tbank', $line->get_meta( Delivery_On_Receipt::META_GATEWAY ) );
		$this->assertSame( '137', $line->get_meta( 'tariff' ), 'the refreshed quote\'s own meta is still written' );
		$this->assertSame( '350.00', $this->order_meta[ Delivery_On_Receipt::ORDER_META_TOTAL ], 'the order record follows the line' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_the_amount_follows_the_payment_method_the_edit_gives_the_order(): void {
		$this->enable();

		// a second gateway of ours with the mode on: the order is now paid by it
		$this->wc->gateways['other'] = new Woodev_Test_Delivery_On_Receipt_Gateway( [ self::FEATURE ], [ Delivery_On_Receipt::OPTION_ENABLED => 'yes' ] );
		Delivery_On_Receipt::on_option_updated( 'woocommerce_other_settings', [], [ Delivery_On_Receipt::OPTION_ENABLED => 'yes' ] );

		$this->order_with_collected_line();
		$line = $this->apply( $this->order( 'other' ), $this->payload_line( '0' ) );

		$this->assertSame( '350.00', $line->get_meta( Delivery_On_Receipt::META_AMOUNT ) );
		$this->assertSame( 'other', $line->get_meta( Delivery_On_Receipt::META_GATEWAY ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_a_new_price_goes_through_the_checkout_rule_the_price_moves_to_the_meta_and_the_line_costs_nothing(): void {
		$this->enable();

		$line = $this->apply( $this->order_with_collected_line(), $this->payload_line( '420' ) );

		$this->assertSame( '0', $line->get_total() );
		$this->assertSame( '420.00', $line->get_meta( Delivery_On_Receipt::META_AMOUNT ) );
		$this->assertSame( '0.00', $line->get_meta( Delivery_On_Receipt::META_TAX ) );
		$this->assertSame( 'tbank', $line->get_meta( Delivery_On_Receipt::META_GATEWAY ) );
		$this->assertSame( '420.00', $this->order_meta[ Delivery_On_Receipt::ORDER_META_TOTAL ] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_another_rate_with_a_price_is_collected_on_receipt_and_the_old_amount_does_not_follow_it(): void {
		$this->enable();

		$order            = $this->order_with_collected_line();
		$payload          = $this->payload_line( '500', [ Delivery_On_Receipt::META_AMOUNT => '350.00' ] );
		$payload['label'] = 'Курьер';

		// a request that carries an amount of its own: the editor decides, the request does not
		$line = $this->apply( $order, $payload );

		$this->assertSame( '0', $line->get_total() );
		$this->assertSame( '500.00', $line->get_meta( Delivery_On_Receipt::META_AMOUNT ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_an_order_without_the_mode_is_written_as_it_was(): void {
		$this->enable();

		// paid with a gateway that has no switch, no amount on the old line
		$this->lines[41] = $this->line( '300' );
		$line            = $this->apply( $this->order( 'cod' ), $this->payload_line( '300', [ 'tariff' => '137', Delivery_On_Receipt::META_AMOUNT => '999.00' ] ) );

		$this->assertSame( '300', $line->get_total() );
		$this->assertSame( '', $line->get_meta( Delivery_On_Receipt::META_AMOUNT ), 'an amount in the request is not trusted' );
		$this->assertSame( '137', $line->get_meta( 'tariff' ) );
		$this->assertArrayNotHasKey( Delivery_On_Receipt::ORDER_META_TOTAL, $this->order_meta );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_a_free_delivery_chosen_on_purpose_carries_no_amount(): void {
		$this->enable();

		// another rate at 0: the rule leaves a free delivery alone, nothing is kept from the old line
		$this->order_with_collected_line();
		$payload              = $this->payload_line( '0' );
		$payload['method_id'] = 'other-method';

		$line = $this->apply( $this->order(), $payload );

		$this->assertSame( '', $line->get_meta( Delivery_On_Receipt::META_AMOUNT ) );
		$this->assertArrayNotHasKey( Delivery_On_Receipt::ORDER_META_TOTAL, $this->order_meta, 'the stale order record is gone' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_an_edit_that_would_lose_the_amount_is_refused_with_a_sentence(): void {
		$this->enable();

		$order = $this->order_with_collected_line();

		$this->assertNull( Delivery_On_Receipt::edit_refusal( $order, $this->payload_line( '0' ), 'tbank' ) );
		$this->assertNull( Delivery_On_Receipt::edit_refusal( $order, $this->payload_line( '420' ), 'cod' ), 'a real price is a plain delivery' );
		$this->assertStringContainsString( 'при получении', (string) Delivery_On_Receipt::edit_refusal( $order, $this->payload_line( '0' ), 'cod' ) );

		// whoever calls the editor's step, the amount is never dropped silently
		$this->expectException( \DomainException::class );
		$this->apply( $this->order( 'cod' ), $this->payload_line( '0' ) );
	}
}
}
