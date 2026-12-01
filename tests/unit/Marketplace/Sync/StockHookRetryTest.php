<?php
/**
 * A refused read or write in the stock hooks (#2111, #2113).
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Sync;

use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Jobs\Retry_Stock_Runner;
use Woodev\Framework\Marketplace\Orders\Order_DTO;
use Woodev\Framework\Marketplace\Orders\Order_Line;
use Woodev\Framework\Marketplace\Orders\Status_Map;
use Woodev\Framework\Marketplace\Price\Money;
use Woodev\Framework\Marketplace\Sync\Stock_Intents;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Stock_Pusher;
use Woodev\Tests\Unit\Marketplace\Support\Sync_Test_Case;

/**
 * A hook whose links cannot be read, or whose number cannot be stored, throws nothing into the request it runs in and is tried
 * again by a job. Inside a stock transaction a refused write is thrown on to the job that opened it.
 *
 * @covers \Woodev\Framework\Marketplace\Sync\Stock_Intents
 * @covers \Woodev\Framework\Marketplace\Jobs\Retry_Stock_Runner
 */
final class StockHookRetryTest extends Sync_Test_Case {
	private const HOOK = 'woodev_fake_seller_retry_stock';

	/**
	 * Hooked recorder.
	 *
	 * @var Stock_Intents
	 */
	private $stock;

	/**
	 * Retry job.
	 *
	 * @var Retry_Stock_Runner
	 */
	private $runner;

	/**
	 * Hooks the recorder with its retry.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->stock  = $this->hook_stock();
		$this->runner = new Retry_Stock_Runner( $this->names(), $this->stock, [ $this, 'log_line' ] );

		$this->runner->register();
	}

	/**
	 * A stock change that could not be recorded reaches the marketplace through the job.
	 *
	 * @return void
	 */
	public function test_a_stock_change_with_unread_links_is_recorded_by_the_retry(): void {
		$product = $this->stock_product( 'a', 1001, 7 );
		$this->set_stock( $product, 7 );
		$this->flush();

		$this->refuse_the_product_read();
		$this->set_stock( $product, 3 );
		$this->flush();

		$this->assertNull( $this->db->fail_read, 'the run reached the read the test loses' );
		$this->assertSame( [ [ 'a' => 7 ] ], $this->market->sent( Scripted_Stock_Pusher::PUSH ), 'nothing was recorded yet' );
		$this->assertSame( [ [ $product, 0 ] ], array_column( $this->scheduler->of( self::HOOK ), 'args' ) );
		$this->assertSame( [ 60 ], array_column( $this->scheduler->of( self::HOOK ), 'delay' ) );
		$this->assertStringContainsString( 'MySQL server has gone away', (string) end( $this->log ) );

		$this->run_the_retry();
		$this->flush();

		$this->assertSame( [ [ 'a' => 7 ], [ 'a' => 3 ] ], $this->market->sent( Scripted_Stock_Pusher::PUSH ) );
	}

	/**
	 * The number a cancellation puts back is sent although the hook of that very write could not read the links.
	 *
	 * @return void
	 */
	public function test_the_cancellation_resend_survives_unread_links_at_the_stock_restore(): void {
		$product    = $this->stock_product( 'a', 1001, 7 );
		$accounting = $this->accounting( null, null, [ $this->stock, 'on_units_cancelled' ] );
		$this->set_stock( $product, 7 );
		$accounting->on_order( $this->member( Status_Map::AWAITING_SHIPMENT ), $this->account_now() );
		$this->flush();

		$this->refuse_the_product_read(); // The announcement looks up by article; the restore's hook reads by product.
		$accounting->on_order( $this->member( Status_Map::CANCELLED ), $this->account_now() );
		$this->flush();

		$this->assertNull( $this->db->fail_read, 'the run reached the read the test loses' );
		$this->assertSame( 7, $this->wc_stock( $product ) );

		$this->run_the_retry();
		$this->flush();

		$sent = $this->market->sent( Scripted_Stock_Pusher::PUSH );

		$this->assertSame( [ 'a' => 7 ], end( $sent ), 'the marketplace ends up with the restored number' );
	}

	/**
	 * A stock change the database would not store stays inside the hook and reaches the marketplace through the job.
	 *
	 * @return void
	 */
	public function test_a_stock_change_the_database_refuses_to_store_is_recorded_by_the_retry(): void {
		$product = $this->stock_product( 'a', 1001, 7 );
		$this->set_stock( $product, 7 );
		$this->flush();

		$this->refuse_the_next_write( '"pending_payload" = ?' );
		$this->set_stock( $product, 3 );
		$this->flush();

		$this->assertNull( $this->db->fail_query, 'the run reached the write the test loses' );
		$this->assertSame( [ [ 'a' => 7 ] ], $this->market->sent( Scripted_Stock_Pusher::PUSH ), 'nothing was recorded yet' );
		$this->assertSame( [ [ $product, 0 ] ], $this->waiting_retries() );
		$this->assertStringContainsString( 'MySQL server has gone away', (string) end( $this->log ) );

		$this->run_the_retry();
		$this->flush();

		$this->assertSame( [ [ 'a' => 7 ], [ 'a' => 3 ] ], $this->market->sent( Scripted_Stock_Pusher::PUSH ) );
	}

	/**
	 * Inside the accounting of an order the same refusal rolls the stock write back: the server may have dropped the whole
	 * transaction, so the order is taken again as a whole.
	 *
	 * @return void
	 */
	public function test_a_write_refused_inside_the_stock_accounting_rolls_the_line_back(): void {
		$product    = $this->stock_product( 'a', 1001, 7 );
		$accounting = $this->accounting();
		$this->set_stock( $product, 7 );
		$this->flush();

		$this->refuse_the_next_write( '"pending_payload" = ?' );
		$accounting->on_order( $this->member( Status_Map::AWAITING_SHIPMENT ), $this->account_now() );

		$this->assertNull( $this->db->fail_query, 'the run reached the write the test loses' );
		$this->assertSame( 7, $this->wc_stock( $product ), 'the stock write went with the refused intent' );
		$this->assertCount( 1, $this->retries );
		$this->assertSame( [], $this->waiting_retries(), 'the order is repeated, not the hook' );

		$accounting->on_order( $this->member( Status_Map::AWAITING_SHIPMENT ), $this->account_now() );

		$this->assertSame( 6, $this->wc_stock( $product ), 'taken once' );
	}

	/**
	 * A cancellation whose resend cannot be stored fails with a typed refusal, so no screen prints the database's text, and the
	 * number goes out when the order is repeated.
	 *
	 * @return void
	 */
	public function test_a_refused_cancellation_resend_keeps_the_database_text_off_screens_and_is_repeated(): void {
		$product    = $this->stock_product( 'a', 1001, 7 );
		$accounting = $this->accounting( null, null, [ $this->stock, 'on_units_cancelled' ] );
		$this->set_stock( $product, 7 );
		$this->flush();

		$this->refuse_the_next_write( 'SET sent_payload = NULL' );

		try {
			$this->stock->on_units_cancelled( $this->account_id, [ 'a' ] );
			$this->fail( 'the caller must not count the units as announced' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'MySQL server has gone away', $e->getMessage(), 'the log gets the text' );
			$this->assertStringNotContainsString( 'MySQL', Persistence_Exception::reason_for_merchant( $e ) );
		}

		$accounting->on_order( $this->member( Status_Map::AWAITING_SHIPMENT ), $this->account_now() );
		$this->flush();
		$this->refuse_the_next_write( 'SET sent_payload = NULL' );
		$accounting->on_order( $this->member( Status_Map::CANCELLED ), $this->account_now() );

		$this->assertCount( 1, $this->retries );

		$accounting->on_order( $this->member( Status_Map::CANCELLED ), $this->account_now() );
		$this->flush();

		$sent = $this->market->sent( Scripted_Stock_Pusher::PUSH );

		$this->assertSame( [ 'a' => 7 ], end( $sent ) );
	}

	/**
	 * A trashed product whose links were not read is still archived.
	 *
	 * @return void
	 */
	public function test_a_removal_with_unread_links_is_archived_by_the_retry(): void {
		$product = $this->stock_product( 'a', 1001, 7 );

		$this->refuse_the_product_read();
		$this->stock->on_removed( $product );
		$this->post_status[ $product ] = 'trash';
		$this->run_the_retry();

		$this->assertTrue( $this->stock_row( $product )['pending_payload'][ Stock_Intents::ARCHIVE_FLAG ] );
	}

	/**
	 * A product deleted for good is gone when the job runs, and is archived all the same.
	 *
	 * @return void
	 */
	public function test_a_permanent_deletion_with_unread_links_is_archived_by_the_retry(): void {
		$product = $this->stock_product( 'a', 1001, 7 );

		$this->refuse_the_product_read();
		$this->stock->on_removed( $product );
		unset( $this->products[ $product ] );
		$this->run_the_retry();

		$this->assertTrue( $this->stock_row( $product )['pending_payload'][ Stock_Intents::ARCHIVE_FLAG ] );
	}

	/**
	 * A removal taken back before the job ran records the stock, not an archive.
	 *
	 * @return void
	 */
	public function test_a_removal_taken_back_is_not_archived(): void {
		$product = $this->stock_product( 'a', 1001, 7 );

		$this->refuse_the_product_read();
		$this->stock->on_removed( $product );
		$this->run_the_retry();

		$this->assertSame( [ 'stock' => 7 ], $this->stock_row( $product )['pending_payload'] );
	}

	/**
	 * The retry of a stock change never archives: a product trashed since is left to its removal.
	 *
	 * @return void
	 */
	public function test_the_retry_of_a_stock_change_leaves_a_trashed_product_alone(): void {
		$product = $this->stock_product( 'a', 1001, 7 );

		$this->refuse_the_product_read();
		$this->set_stock( $product, 3 );
		$this->post_status[ $product ] = 'trash';
		$this->run_the_retry();

		$this->assertNull( $this->stock_row( $product ) );
	}

	/**
	 * Changes lost one after another during an outage wait in one job.
	 *
	 * @return void
	 */
	public function test_one_waiting_job_covers_the_later_losses_of_a_product(): void {
		$product = $this->stock_product( 'a', 1001, 7 );

		$this->db->fail_reads = true;
		$this->stock->on_stock_change( $this->products[ $product ] );
		$this->stock->on_stock_change( $this->products[ $product ] );

		$this->assertCount( 1, $this->scheduler->of( self::HOOK ) );
	}

	/**
	 * A later attempt that waits covers a new loss too: one product never has two chains.
	 *
	 * @return void
	 */
	public function test_a_waiting_later_attempt_covers_a_new_loss(): void {
		$product = $this->stock_product( 'a', 1001, 7 );

		$this->db->fail_reads = true;
		$this->stock->on_stock_change( $this->products[ $product ] );
		$this->run_the_retry();
		$this->stock->on_stock_change( $this->products[ $product ] );

		$this->assertSame( [ [ $product, 0, 1 ] ], $this->waiting_retries() );
	}

	/**
	 * A try that fails while a newer one waits adds no successor.
	 *
	 * @return void
	 */
	public function test_a_failed_try_adds_no_successor_beside_a_waiting_one(): void {
		$product = $this->stock_product( 'a', 1001, 7 );

		$this->db->fail_reads = true;
		$this->stock->on_stock_change( $this->products[ $product ] );
		$this->scheduler->start_running( self::HOOK );
		$this->stock->on_stock_change( $this->products[ $product ] ); // Lost while the job runs: it may be past its read.
		$this->runner->run( $product, 0 );

		$this->assertSame( [ [ $product, 0 ] ], $this->waiting_retries() );
	}

	/**
	 * A waiting stock change does not stand for the product's removal, which alone may archive.
	 *
	 * @return void
	 */
	public function test_a_waiting_stock_change_does_not_cover_a_removal(): void {
		$product = $this->stock_product( 'a', 1001, 7 );

		$this->db->fail_reads = true;
		$this->stock->on_stock_change( $this->products[ $product ] );
		$this->run_the_retry();
		$this->stock->on_removed( $product );

		$this->assertSame( [ [ $product, 0, 1 ], [ $product, 1 ] ], $this->waiting_retries() );
	}

	/**
	 * A job that keeps failing waits longer each time and stops after the last attempt.
	 *
	 * @return void
	 */
	public function test_the_job_climbs_the_ladder_and_gives_up(): void {
		$product = $this->stock_product( 'a', 1001, 7 );

		$this->db->fail_reads = true;
		$this->stock->on_restored( $product );

		for ( $run = 0; $run < Retry_Stock_Runner::MAX_ATTEMPTS; $run++ ) {
			$this->run_the_retry();
		}

		$this->assertSame(
			[ [ $product, 0 ], [ $product, 0, 1 ], [ $product, 0, 2 ], [ $product, 0, 3 ], [ $product, 0, 4 ] ],
			array_column( $this->scheduler->of( self::HOOK ), 'args' )
		);
		$this->assertSame( [ 60, 180, 420, 900, 1800 ], array_column( $this->scheduler->of( self::HOOK ), 'delay' ) );
		$this->assertStringContainsString( 'was given up', (string) end( $this->log ) );
	}

	/**
	 * A refused schedule is logged and never reaches the request the hook runs in.
	 *
	 * @return void
	 */
	public function test_a_refused_schedule_is_only_logged(): void {
		$product = $this->stock_product( 'a', 1001, 7 );

		$this->scheduler->zero_for[ self::HOOK ] = true;
		$this->db->fail_reads                    = true;
		$this->stock->on_removed( $product );

		$this->assertStringContainsString( 'was not queued', (string) end( $this->log ) );
	}

	/**
	 * The arguments of the jobs that wait to start.
	 *
	 * @return array<int,int[]>
	 */
	private function waiting_retries(): array {
		$waiting = array_filter(
			$this->scheduler->of( self::HOOK ),
			static function ( array $action ): bool {
				return 'pending' === $action['status'];
			}
		);

		return array_values( array_column( $waiting, 'args' ) );
	}

	/**
	 * Runs the newest queued job the way Action Scheduler would.
	 *
	 * @return void
	 */
	private function run_the_retry(): void {
		$queued = $this->scheduler->of( self::HOOK );

		$this->assertNotSame( [], $queued, 'a job waits' );
		$this->scheduler->start_running( self::HOOK );
		$this->runner->run( ...end( $queued )['args'] );
	}

	/**
	 * Makes the database refuse the next read of a product's links, once.
	 *
	 * @return void
	 */
	private function refuse_the_product_read(): void {
		$this->db->fail_read = function ( string $query ): bool {
			if ( 0 !== strpos( $query, 'SELECT * FROM' ) || false === strpos( $query, 'wc_parent_id' ) ) {
				return false;
			}

			$this->db->fail_read = null;

			return true;
		};
	}

	/**
	 * Makes the database refuse the next statement that holds a fragment, once.
	 *
	 * @param string $fragment Part of the statement.
	 * @return void
	 */
	private function refuse_the_next_write( string $fragment ): void {
		$this->db->fail_query = function ( string $query ) use ( $fragment ): bool {
			if ( false === strpos( $query, $fragment ) ) {
				return false;
			}

			$this->db->fail_query = null;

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
