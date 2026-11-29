<?php
/**
 * Registry-only stock accounting of a grouped marketplace order (#2050).
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Sync;

use Woodev\Framework\Marketplace\Orders\Order_DTO;
use Woodev\Framework\Marketplace\Orders\Order_Line;
use Woodev\Framework\Marketplace\Orders\Status_Map;
use Woodev\Framework\Marketplace\Price\Money;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Stock_Pusher;
use Woodev\Tests\Unit\Marketplace\Support\Sync_Test_Case;

/**
 * A marketplace that sends one order per unit (Wildberries assembly orders under one cart key) is accounted by its members:
 * every unit takes its own stock, two equal units are two lines, a cancelled member gives back only its own units and makes
 * its article go out again, and the row is finished only when every member is.
 */
final class RegistryStockGroupedAccountingTest extends Sync_Test_Case {
	/**
	 * The cart A+B: the arrival of B takes B and leaves A taken; a repeated refresh changes nothing.
	 *
	 * @return void
	 */
	public function test_each_member_takes_its_own_unit(): void {
		$a = $this->stock_product( 'a', 1001 );
		$b = $this->stock_product( 'b', 1002 );

		$this->accounting()->account( $this->member( 'cart-1', '9001', Status_Map::AWAITING_SHIPMENT, 'a' ), $this->account_now() );
		$this->assertSame( 9, $this->wc_stock( $a ) );
		$this->assertSame( 10, $this->wc_stock( $b ) );

		$this->accounting()->account( $this->member( 'cart-1', '9002', Status_Map::AWAITING_SHIPMENT, 'b' ), $this->account_now() );
		$this->assertSame( 9, $this->wc_stock( $a ), 'the arrival of B must not give A back' );
		$this->assertSame( 9, $this->wc_stock( $b ) );

		$this->accounting()->account( $this->member( 'cart-1', '9002', Status_Map::AWAITING_SHIPMENT, 'b' ), $this->account_now() );
		$this->assertSame( 9, $this->wc_stock( $a ) );
		$this->assertSame( 9, $this->wc_stock( $b ) );

		$row = $this->registry()->find( $this->account_id, 'cart-1' );
		$this->assertFalse( $row['is_terminal'] );
		$this->assertSame( [ '9001', '9002' ], array_map( 'strval', array_keys( $row['members'] ) ) );
		$this->assertSame( [ '9001', '9002' ], array_column( $row['lines'], 'unit' ) );
		$this->assertSame( [ 1, 1 ], array_column( $row['lines'], 'qty_applied' ) );
		$this->assertSame( [], $this->retries );
		$this->assertSame( [], $this->log );
	}

	/**
	 * Two equal units of one cart are two lines: both take stock, and each cancellation gives back exactly one.
	 *
	 * @return void
	 */
	public function test_two_equal_units_are_two_lines(): void {
		$product = $this->stock_product( 'a', 1001 );

		$this->accounting()->account( $this->member( 'cart-2', '9001', Status_Map::AWAITING_SHIPMENT, 'a' ), $this->account_now() );
		$this->accounting()->account( $this->member( 'cart-2', '9002', Status_Map::AWAITING_SHIPMENT, 'a' ), $this->account_now() );
		$this->assertSame( 8, $this->wc_stock( $product ), 'the second equal unit takes its own stock' );

		$this->accounting()->account( $this->member( 'cart-2', '9001', Status_Map::CANCELLED, 'a' ), $this->account_now() );
		$this->assertSame( 9, $this->wc_stock( $product ) );
		$this->assertFalse( $this->registry()->find( $this->account_id, 'cart-2' )['is_terminal'] );

		$this->accounting()->account( $this->member( 'cart-2', '9002', Status_Map::CANCELLED, 'a' ), $this->account_now() );
		$this->assertSame( 10, $this->wc_stock( $product ) );
		$this->assertTrue( $this->registry()->find( $this->account_id, 'cart-2' )['is_terminal'] );
	}

	/**
	 * A cancelled member gives back only its own units; the rest of the cart keeps selling.
	 *
	 * @return void
	 */
	public function test_a_cancelled_member_restores_only_its_own_units(): void {
		$a = $this->stock_product( 'a', 1001 );
		$b = $this->stock_product( 'b', 1002 );

		$this->accounting()->account( $this->member( 'cart-3', '9001', Status_Map::AWAITING_SHIPMENT, 'a' ), $this->account_now() );
		$this->accounting()->account( $this->member( 'cart-3', '9002', Status_Map::AWAITING_SHIPMENT, 'b' ), $this->account_now() );

		$this->accounting()->account( $this->member( 'cart-3', '9001', Status_Map::CANCELLED, 'a' ), $this->account_now() );
		$this->accounting()->account( $this->member( 'cart-3', '9001', Status_Map::CANCELLED, 'a' ), $this->account_now() );

		$this->assertSame( 10, $this->wc_stock( $a ), 'the cancelled unit is restored once' );
		$this->assertSame( 9, $this->wc_stock( $b ), 'the live unit keeps its sale' );
	}

	/**
	 * The row is finished only when every member is: a delivered unit does not close the cart while another still sells.
	 *
	 * @return void
	 */
	public function test_the_row_stays_open_until_every_member_is_finished(): void {
		$this->stock_product( 'a', 1001 );
		$this->stock_product( 'b', 1002 );

		$this->accounting()->account( $this->member( 'cart-4', '9001', Status_Map::DELIVERED, 'a' ), $this->account_now() );
		$this->accounting()->account( $this->member( 'cart-4', '9002', Status_Map::AWAITING_SHIPMENT, 'b' ), $this->account_now() );
		$this->assertFalse( $this->registry()->find( $this->account_id, 'cart-4' )['is_terminal'] );

		$this->accounting()->account( $this->member( 'cart-4', '9002', Status_Map::DELIVERED, 'b' ), $this->account_now() );
		$this->assertTrue( $this->registry()->find( $this->account_id, 'cart-4' )['is_terminal'] );
	}

	/**
	 * A member that turns cancelled announces its article once, a unit first seen already cancelled included; a repeated
	 * refresh of a cancelled member announces nothing.
	 *
	 * @return void
	 */
	public function test_a_cancellation_announces_its_article_once(): void {
		$this->stock_product( 'a', 1001 );
		$this->stock_product( 'b', 1002 );
		$announced = [];
		$seam      = function ( int $account_id, array $offer_ids ) use ( &$announced ): void {
			$announced[] = [ $account_id, $offer_ids ];
		};

		$this->accounting( null, null, $seam )->account( $this->member( 'cart-5', '9001', Status_Map::AWAITING_SHIPMENT, 'a' ), $this->account_now() );
		$this->assertSame( [], $announced );

		$this->accounting( null, null, $seam )->account( $this->member( 'cart-5', '9001', Status_Map::CANCELLED, 'a' ), $this->account_now() );
		$this->accounting( null, null, $seam )->account( $this->member( 'cart-5', '9001', Status_Map::CANCELLED, 'a' ), $this->account_now() );
		$this->assertSame( [ [ $this->account_id, [ 'a' ] ] ], $announced );

		$this->accounting( null, null, $seam )->account( $this->member( 'cart-5', '9002', Status_Map::CANCELLED, 'b' ), $this->account_now() );
		$this->assertSame( [ [ $this->account_id, [ 'a' ] ], [ $this->account_id, [ 'b' ] ] ], $announced, 'a unit first seen cancelled announces too' );
	}

	/**
	 * A stale snapshot never revives a cancelled member, and a repeated live one never takes the unit twice.
	 *
	 * @return void
	 */
	public function test_a_stale_snapshot_never_revives_a_cancelled_member(): void {
		$product = $this->stock_product( 'a', 1001 );
		$live    = [ 'updated_at' => gmdate( 'Y-m-d\TH:i:s\Z', $this->now + 10 ) ];
		$dead    = [ 'updated_at' => gmdate( 'Y-m-d\TH:i:s\Z', $this->now + 20 ) ];

		$this->accounting()->account( $this->member( 'cart-6', '9001', Status_Map::AWAITING_SHIPMENT, 'a', $live ), $this->account_now() );
		$this->accounting()->account( $this->member( 'cart-6', '9001', Status_Map::CANCELLED, 'a', $dead ), $this->account_now() );
		$this->assertSame( 10, $this->wc_stock( $product ) );

		// The late «new» of the same unit: older than the cancellation, and a revival even if it were newer.
		$this->accounting()->account( $this->member( 'cart-6', '9001', Status_Map::AWAITING_SHIPMENT, 'a', $live ), $this->account_now() );
		$this->accounting()->account( $this->member( 'cart-6', '9001', Status_Map::AWAITING_SHIPMENT, 'a', $dead ), $this->account_now() );

		$this->assertSame( 10, $this->wc_stock( $product ), 'a cancelled member stays cancelled and takes nothing again' );
		$this->assertSame( Status_Map::CANCELLED, $this->registry()->find( $this->account_id, 'cart-6' )['members']['9001']['status_canonical'] );
	}

	/**
	 * A failure on the line of member B leaves member A accounted; the retry touches only B's line.
	 *
	 * @return void
	 */
	public function test_a_mid_cart_failure_is_retried_on_the_failed_line_only(): void {
		$a = $this->stock_product( 'a', 1001 );
		$b = $this->stock_product( 'b', 1002 );

		$this->accounting()->account( $this->member( 'cart-7', '9001', Status_Map::AWAITING_SHIPMENT, 'a' ), $this->account_now() );

		try {
			$this->accounting(
				static function ( string $point, string $line ): void {
					if ( 'before_line' === $point && 0 === strpos( $line, '9002|' ) ) {
						throw new \RuntimeException( 'Simulated failure of member B' );
					}
				}
			)->account( $this->member( 'cart-7', '9002', Status_Map::AWAITING_SHIPMENT, 'b' ), $this->account_now() );
			$this->fail( 'Member B must fail.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Simulated failure of member B', $e->getMessage() );
		}

		$this->assertSame( 9, $this->wc_stock( $a ) );
		$this->assertSame( 10, $this->wc_stock( $b ) );

		$touched = [];
		$this->accounting(
			static function ( string $point, string $line ) use ( &$touched ): void {
				if ( 'before_line' === $point ) {
					$touched[] = $line;
				}
			}
		)->account( $this->member( 'cart-7', '9002', Status_Map::AWAITING_SHIPMENT, 'b' ), $this->account_now() );

		$this->assertSame( [ '9002|9002|b' ], $touched, 'only the failed member\'s line is written again' );
		$this->assertSame( 9, $this->wc_stock( $a ) );
		$this->assertSame( 9, $this->wc_stock( $b ) );
	}

	/**
	 * A unit ordered and cancelled between two sends changes nothing in the shop's number: the cancellation still makes the
	 * pair go out again, although the number equals the last one accepted.
	 *
	 * @return void
	 */
	public function test_a_cancellation_resends_the_stock_even_when_the_number_is_unchanged(): void {
		$product = $this->stock_product( 'a', 1001, 7 );
		$stock   = $this->hook_stock();
		$this->set_stock( $product, 7 );
		$this->flush();
		$this->assertSame( [ [ 'a' => 7 ] ], $this->market->sent( Scripted_Stock_Pusher::PUSH ) );

		$accounting = $this->accounting( null, null, [ $stock, 'on_units_cancelled' ] );
		$accounting->account( $this->member( 'cart-8', '9001', Status_Map::AWAITING_SHIPMENT, 'a' ), $this->account_now() );
		$this->assertSame( 6, $this->wc_stock( $product ) );

		$accounting->account( $this->member( 'cart-8', '9001', Status_Map::CANCELLED, 'a' ), $this->account_now() );
		$this->assertSame( 7, $this->wc_stock( $product ) );

		$this->flush();
		$this->assertSame( [ [ 'a' => 7 ], [ 'a' => 7 ] ], $this->market->sent( Scripted_Stock_Pusher::PUSH ), 'the equal number goes out again' );
	}

	/**
	 * A unit cancelled before it was ingested took nothing from the shop; its article still goes out, for the marketplace may
	 * hold a reservation the shop never saw.
	 *
	 * @return void
	 */
	public function test_a_unit_cancelled_before_ingestion_resends_the_stock(): void {
		$product = $this->stock_product( 'a', 1001, 4 );
		$stock   = $this->hook_stock();

		$this->accounting( null, null, [ $stock, 'on_units_cancelled' ] )->account( $this->member( 'cart-9', '9001', Status_Map::CANCELLED, 'a' ), $this->account_now() );

		$this->assertSame( 4, $this->wc_stock( $product ) );
		$this->flush();
		$this->assertSame( [ [ 'a' => 4 ] ], $this->market->sent( Scripted_Stock_Pusher::PUSH ) );
	}

	/**
	 * One member of a cart: an assembly order of one unit, the marketplace's item id beside the article.
	 *
	 * @param string               $cart   Group key (the cart).
	 * @param string               $id     Assembly order number.
	 * @param string               $status Canonical status.
	 * @param string               $offer  Article.
	 * @param array<string,string> $dates  ISO 8601 dates.
	 * @return Order_DTO
	 */
	private function member( string $cart, string $id, string $status, string $offer, array $dates = [] ): Order_DTO {
		$line = new Order_Line( $offer, [ 'item' => $id ], 1, Money::from_string( '100.00', 'RUB' ) );

		return new Order_DTO( $this->account_id, $id, $cart, $status, $status, [ $line ], [], null, $dates );
	}
}
