<?php
/**
 * «Доставка при получении» (#1475, card #2300): the row in the order's totals, the editor row, the two order notes.
 *
 * @package Woodev\Tests\Unit
 */

namespace Woodev\Tests\Unit\Shipping;

use Brain\Monkey\Functions;
use Mockery;
use Woodev\Framework\Shipping\Delivery_On_Receipt;
use Woodev\Framework\Shipping\Delivery_On_Receipt_Display;
use Woodev\Framework\Shipping\Order\Delivery_Status;
use Woodev\Framework\Shipping\Order_Amount;
use Woodev\Tests\Unit\TestCase;

/**
 * @covers \Woodev\Framework\Shipping\Delivery_On_Receipt_Display
 */
final class DeliveryOnReceiptDisplayTest extends TestCase {

	/** @var array<string, mixed> the order meta the doubles share. */
	private array $meta = [];

	/** @var string[] the notes written to the order. */
	private array $notes = [];

	protected function setUp(): void {
		parent::setUp();

		$this->meta  = [];
		$this->notes = [];

		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'woocommerce_currency' === $name ? 'RUB' : $default );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'RUB' );
		Functions\when( 'wc_get_price_decimals' )->justReturn( 2 );
		Functions\when( 'wc_price' )->alias( static fn( $amount, array $args = [] ) => '<span>' . rtrim( rtrim( number_format( (float) $amount, 2, '.', '' ), '0' ), '.' ) . '&nbsp;&#8381;</span>' );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $text ) => trim( strip_tags( (string) $text ) ) );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		} );

		Order_Amount::use_runtime_for_tests( null, 2 );
	}

	protected function tearDown(): void {
		Delivery_On_Receipt::reset();
		Order_Amount::reset();

		parent::tearDown();
	}

	/**
	 * @param string $amount the amount on the line, or '' for a plain delivery line.
	 * @return \WC_Order_Item_Shipping
	 */
	private function line( string $amount ) {
		$line = Mockery::mock( 'WC_Order_Item_Shipping' );
		$line->shouldReceive( 'get_meta' )->andReturnUsing(
			static fn( $key ) => Delivery_On_Receipt::META_AMOUNT === $key ? $amount : ( Delivery_On_Receipt::META_TAX === $key ? '0' : '' )
		);

		return $line;
	}

	/**
	 * @param string[] $amounts one amount per shipping line.
	 * @return \WC_Order
	 */
	private function order( array $amounts ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_shipping_methods' )->andReturn( array_map( fn( $amount ) => $this->line( $amount ), $amounts ) );
		$order->shouldReceive( 'get_currency' )->andReturn( 'RUB' );
		$order->shouldReceive( 'get_id' )->andReturn( 77 );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( fn( $key ) => $this->meta[ $key ] ?? '' );
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing(
			function ( $key, $value ) {
				$this->meta[ $key ] = $value;
			}
		);
		$order->shouldReceive( 'save_meta_data' )->andReturnNull();
		$order->shouldReceive( 'add_order_note' )->andReturnUsing(
			function ( $note ) {
				$this->notes[] = $note;

				return 1;
			}
		);

		return $order;
	}

	/** @return array<string, array<string, string>> the rows WooCommerce builds for an order with a delivery line. */
	private function rows(): array {
		return [
			'cart_subtotal' => [ 'label' => 'Подытог:', 'value' => '1000' ],
			'shipping'      => [ 'label' => 'Доставка:', 'value' => '0' ],
			'order_total'   => [ 'label' => 'Всего:', 'value' => '1000' ],
		];
	}

	// ---- the buyer's rows -------------------------------------------------------------------------------

	/** @return void */
	public function test_the_row_follows_the_delivery_row_and_names_the_amount(): void {
		$rows = Delivery_On_Receipt_Display::add_totals_row( $this->rows(), $this->order( [ '350.00' ] ) );

		$this->assertSame( [ 'cart_subtotal', 'shipping', Delivery_On_Receipt_Display::ROW_KEY, 'order_total' ], array_keys( $rows ) );
		$this->assertSame( 'Доставка (оплата при получении):', $rows[ Delivery_On_Receipt_Display::ROW_KEY ]['label'] );
		$this->assertStringContainsString( '350', $rows[ Delivery_On_Receipt_Display::ROW_KEY ]['value'] );
	}

	/** @return void */
	public function test_the_amount_is_summed_over_every_line_that_carries_it(): void {
		$rows = Delivery_On_Receipt_Display::add_totals_row( $this->rows(), $this->order( [ '350.00', '', '150.50' ] ) );

		$this->assertStringContainsString( '500.5', $rows[ Delivery_On_Receipt_Display::ROW_KEY ]['value'] );
	}

	/** @return void */
	public function test_an_order_without_the_amount_keeps_its_rows(): void {
		$this->assertSame( $this->rows(), Delivery_On_Receipt_Display::add_totals_row( $this->rows(), $this->order( [ '' ] ) ) );
		$this->assertSame( $this->rows(), Delivery_On_Receipt_Display::add_totals_row( $this->rows(), $this->order( [] ) ) );
	}

	/** @return void */
	public function test_a_row_set_without_a_delivery_row_gets_the_row_before_the_total(): void {
		$rows = $this->rows();
		unset( $rows['shipping'] );

		$rows = Delivery_On_Receipt_Display::add_totals_row( $rows, $this->order( [ '350.00' ] ) );

		$this->assertSame( [ 'cart_subtotal', Delivery_On_Receipt_Display::ROW_KEY, 'order_total' ], array_keys( $rows ) );
	}

	/** @return void */
	public function test_a_value_that_is_not_an_order_passes_through_untouched(): void {
		$this->assertSame( $this->rows(), Delivery_On_Receipt_Display::add_totals_row( $this->rows(), null ) );
		$this->assertSame( 'x', Delivery_On_Receipt_Display::add_totals_row( 'x', $this->order( [ '350.00' ] ) ) );
	}

	// ---- the order editor --------------------------------------------------------------------------------

	/** @return void */
	public function test_the_editor_row_is_printed_under_the_delivery_total_only_for_such_an_order(): void {
		Functions\when( 'wc_get_order' )->alias( fn( $id ) => 77 === $id ? $this->order( [ '350.00' ] ) : $this->order( [] ) );

		ob_start();
		Delivery_On_Receipt_Display::print_admin_row( 77 );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Доставка (оплата при получении):', $html );
		$this->assertStringContainsString( '350', $html );
		$this->assertStringContainsString( '<td class="total">', $html );

		ob_start();
		Delivery_On_Receipt_Display::print_admin_row( 78 );
		$this->assertSame( '', trim( (string) ob_get_clean() ) );
	}

	// ---- the note at creation -----------------------------------------------------------------------------

	/** @return void */
	public function test_the_creation_note_names_the_amount_and_the_refusal_risk(): void {
		Delivery_On_Receipt_Display::note_order_created( $this->order( [ '350.00' ] ) );

		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'Доставка 350', $this->notes[0] );
		$this->assertStringContainsString( 'оплачивается покупателем при получении', $this->notes[0] );
		$this->assertStringContainsString( 'эта сумма не будет получена', $this->notes[0] );
		$this->assertStringNotContainsString( '<', $this->notes[0], 'plain text' );
	}

	/** @return void */
	public function test_a_retry_that_rebuilds_the_same_order_adds_no_second_note(): void {
		$order = $this->order( [ '350.00' ] );

		Delivery_On_Receipt_Display::note_order_created( $order );
		Delivery_On_Receipt_Display::note_order_created( $order );

		$this->assertCount( 1, $this->notes );
	}

	/** @return void */
	public function test_an_order_repriced_by_a_retry_is_told_once_more(): void {
		Delivery_On_Receipt_Display::note_order_created( $this->order( [ '350.00' ] ) );
		Delivery_On_Receipt_Display::note_order_created( $this->order( [ '420.00' ] ) );

		$this->assertCount( 2, $this->notes );
		$this->assertStringContainsString( '420', $this->notes[1] );
	}

	/** @return void */
	public function test_an_order_without_the_amount_gets_no_creation_note(): void {
		Delivery_On_Receipt_Display::note_order_created( $this->order( [ '' ] ) );
		Delivery_On_Receipt_Display::note_order_created( null );

		$this->assertSame( [], $this->notes );
	}

	// ---- the note on return --------------------------------------------------------------------------------

	/** @return void */
	public function test_the_return_note_fires_once_whichever_return_state_the_carrier_reports(): void {
		$order = $this->order( [ '350.00' ] );

		Delivery_On_Receipt_Display::note_return( $order, Delivery_Status::IN_TRANSIT, Delivery_Status::RETURNING );
		Delivery_On_Receipt_Display::note_return( $order, Delivery_Status::RETURNING, Delivery_Status::RETURNED );
		Delivery_On_Receipt_Display::note_return( $order, Delivery_Status::RETURNED, Delivery_Status::RETURNED );

		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'Посылка возвращается: доставка 350', $this->notes[0] );
		$this->assertStringContainsString( 'с покупателя не получена', $this->notes[0] );
	}

	/** @return void */
	public function test_a_state_that_is_not_a_return_writes_nothing(): void {
		$order = $this->order( [ '350.00' ] );

		foreach ( [ Delivery_Status::IN_TRANSIT, Delivery_Status::DELIVERED, Delivery_Status::FAILED, Delivery_Status::CANCELLED ] as $state ) {
			Delivery_On_Receipt_Display::note_return( $order, Delivery_Status::CREATED, $state );
		}

		$this->assertSame( [], $this->notes );
	}

	/** @return void */
	public function test_an_ordinary_order_that_comes_back_gets_no_note(): void {
		Delivery_On_Receipt_Display::note_return( $this->order( [ '' ] ), Delivery_Status::IN_TRANSIT, Delivery_Status::RETURNING );

		$this->assertSame( [], $this->notes );
	}

	// ---- the wiring ------------------------------------------------------------------------------------------

	/** @return void */
	public function test_register_wires_the_hooks_once_and_the_shared_register_calls_it(): void {
		Delivery_On_Receipt::register();
		Delivery_On_Receipt::register();

		foreach (
			[
				[ 'filter', 'woocommerce_get_order_item_totals', 'add_totals_row' ],
				[ 'action', 'woocommerce_admin_order_totals_after_shipping', 'print_admin_row' ],
				[ 'action', 'woocommerce_checkout_order_created', 'note_order_created' ],
				[ 'action', 'woocommerce_store_api_checkout_order_processed', 'note_order_created' ],
				[ 'action', 'woodev_shipping_delivery_status_changed', 'note_return' ],
			] as [ $kind, $hook, $method ]
		) {
			$has = 'filter' === $kind ? has_filter( $hook, [ Delivery_On_Receipt_Display::class, $method ] ) : has_action( $hook, [ Delivery_On_Receipt_Display::class, $method ] );
			$this->assertNotFalse( $has, $hook );
		}
	}
}
