<?php
/**
 * A refused read of the link store during stock accounting (#2088).
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Sync;

use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Orders\Order_Claim_Exception;
use Woodev\Framework\Marketplace\Orders\Order_DTO;
use Woodev\Framework\Marketplace\Orders\Order_Line;
use Woodev\Framework\Marketplace\Orders\Status_Map;
use Woodev\Framework\Marketplace\Price\Money;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Stock_Pusher;
use Woodev\Tests\Unit\Marketplace\Support\Sync_Test_Case;

/**
 * A read of the link store the database refuses is not «no link»: the accounting is queued again instead of finishing a
 * delivered order that took nothing, and a cancellation's resend is not skipped.
 *
 * @covers \Woodev\Framework\Marketplace\Data\Wpdb_Link_Store
 * @covers \Woodev\Framework\Marketplace\Sync\Registry_Stock_Accounting
 * @covers \Woodev\Framework\Marketplace\Sync\Stock_Intents
 */
final class StockLinkReadTest extends Sync_Test_Case {
	/**
	 * A delivered order whose product cannot be looked up stays open and takes its unit on the retry, once.
	 *
	 * @dataProvider reads_of_a_product_lookup
	 *
	 * @param string $read    Start of the statement that is refused.
	 * @param int    $item_id The marketplace's item id of the line; an unknown one makes the lookup go on to the article.
	 * @return void
	 */
	public function test_a_refused_link_read_never_finishes_an_untaken_delivered_order( string $read, int $item_id ): void {
		$product = $this->stock_product( 'a', 1001 );
		$order   = $this->market_order( 'link-1', Status_Map::DELIVERED, [ 'a' => [ $item_id, 1 ] ] );

		$this->refuse_once( $read );
		$this->accounting()->on_order( $order, $this->account_now() );

		$this->assertNull( $this->db->fail_read, 'the run reached the read the test loses' );
		$this->assertSame( [ [ $this->account_id, 'link-1', Order_Claim_Exception::RETRY_SECONDS ] ], $this->retries );
		$this->assertCount( 1, $this->log );
		$this->assertSame( 10, $this->wc_stock( $product ) );
		$this->assertFalse( $this->registry()->find( $this->account_id, 'link-1' )['is_terminal'] );

		$this->accounting()->on_order( $order, $this->account_now() );

		$this->assertSame( 9, $this->wc_stock( $product ) );
		$this->assertTrue( $this->registry()->find( $this->account_id, 'link-1' )['is_terminal'] );
		$this->assertCount( 1, $this->retries, 'the retry succeeds' );
	}

	/**
	 * The reads of one product lookup: by the marketplace's item id (its id, the row, the row's identifiers), then by article.
	 *
	 * @return array<string,array{0:string,1:int}>
	 */
	public static function reads_of_a_product_lookup(): array {
		return [
			'the identifier'  => [ 'SELECT ids.link_id', 1001 ],
			'the row'         => [ 'SELECT * FROM', 1001 ],
			'the identifiers' => [ 'SELECT link_id, id_name', 1001 ],
			'the article'     => [ 'SELECT * FROM', 9999 ],
		];
	}

	/**
	 * A cancellation whose article cannot be looked up is not recorded without its resend: the retry sends the stock again.
	 *
	 * @return void
	 */
	public function test_a_refused_link_read_does_not_skip_the_cancellation_resend(): void {
		$product = $this->stock_product( 'a', 1001, 7 );
		$stock   = $this->hook_stock();
		$this->set_stock( $product, 7 );
		$this->flush();

		$accounting = $this->accounting( null, null, [ $stock, 'on_units_cancelled' ] );
		$accounting->on_order( $this->member( Status_Map::AWAITING_SHIPMENT ), $this->account_now() );

		$this->refuse_once( 'SELECT * FROM' ); // The announcement's lookup is the run's first read of a link.
		$accounting->on_order( $this->member( Status_Map::CANCELLED ), $this->account_now() );

		$this->assertNull( $this->db->fail_read, 'the run reached the read the test loses' );
		$this->assertCount( 1, $this->retries );
		$this->assertSame( 6, $this->wc_stock( $product ), 'the cancellation waits for the retry' );

		$accounting->on_order( $this->member( Status_Map::CANCELLED ), $this->account_now() );
		$this->flush();

		$this->assertSame( 7, $this->wc_stock( $product ) );
		$this->assertSame( [ [ 'a' => 7 ], [ 'a' => 7 ] ], $this->market->sent( Scripted_Stock_Pusher::PUSH ), 'the equal number goes out again' );
	}

	/**
	 * The listener of a WooCommerce order's cancelled units throws too, so the order refresh does not store them as announced.
	 *
	 * @return void
	 */
	public function test_a_refused_link_read_is_not_taken_for_an_unlinked_unit(): void {
		$this->stock_product( 'a', 1001 );
		$stock = $this->hook_stock();
		$this->refuse_once( 'SELECT * FROM' );

		$this->expectException( Persistence_Exception::class );

		$stock->on_units_cancelled( $this->account_id, [ 'a' ] );
	}

	/**
	 * Makes the database refuse the first read of a link that starts the given way, once.
	 *
	 * @param string $start Start of the statement.
	 * @return void
	 */
	private function refuse_once( string $start ): void {
		$this->db->fail_read = function ( string $query ) use ( $start ): bool {
			if ( 0 !== strpos( $query, $start ) || false === strpos( $query, 'link' ) ) {
				return false;
			}

			$this->db->fail_read = null;

			return true;
		};
	}

	/**
	 * The one unit of a grouped order.
	 *
	 * @param string $status Canonical status.
	 * @return Order_DTO
	 */
	private function member( string $status ): Order_DTO {
		$line = new Order_Line( 'a', [ 'item' => 1001 ], 1, Money::from_string( '100.00', 'RUB' ) );

		return new Order_DTO( $this->account_id, '9001', 'cart-1', $status, $status, [ $line ], [], null, [] );
	}
}
