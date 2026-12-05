<?php
/**
 * A card that only waits for the marketplace leaves its row usable, with its own reset button (#2240).
 *
 * @package Woodev\Tests\Unit\Marketplace\Admin\Products
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Products;

use Brain\Monkey\Functions;
use Woodev\Framework\Admin\Records\Action_Response;
use Woodev\Framework\Admin\Records\Records_Definition;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Activity;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Bulk;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Definition;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Releasing_Lifecycle;

require_once dirname( __DIR__ ) . '/Mappings/wp-term-stub.php';

/**
 * @covers \Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Activity
 * @covers \Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Definition
 */
final class WaitingRowResetTest extends Products_Test_Case {
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'get_terms' )->justReturn( [] );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
	}

	public function test_a_card_that_only_waits_marks_its_process_and_a_queued_one_does_not(): void {
		$this->lifecycle            = new Scripted_Releasing_Lifecycle();
		$this->gateway->task_number = '';

		$id = (int) $this->add_product( [ 'sku' => 'NB-1' ] )->get_id();
		$this->service()->enqueue( $this->account_now(), [ $id ] );

		$this->assertSame( Link_Record::STATE_QUEUED, $this->link_of( $id )->card_state() );

		foreach ( $this->waiting_processes( $id, true ) as $process ) {
			$this->assertArrayNotHasKey( 'keeps_row_open', $process, 'A card still to be sent keeps its row busy.' );
		}

		$this->export_runner()->run( $this->account_id, [ (int) $this->link_of( $id )->link_id() ], 0 );

		$this->assertNotSame( [], $this->waiting_processes( $id, true ) );
		$this->assertContains( true, array_column( $this->waiting_processes( $id, true ), 'keeps_row_open' ) );
		$this->assertSame( [], array_column( $this->waiting_processes( $id, false ), 'keeps_row_open' ), 'An adapter that did not opt in keeps the busy row.' );
	}

	public function test_the_row_button_is_declared_only_on_request(): void {
		$plain   = Records_Definition::from_array( $this->provider()->get_definition( $this->context() ) );
		$waiting = Records_Definition::from_array( Site_Products_Definition::build( [], 'Тестмаркет', [], [], true ) );

		$this->assertNotContains( Site_Products_Bulk::RESET_ROW, $plain->get_row_action_ids() );
		$this->assertContains( Site_Products_Bulk::RESET_ROW, $waiting->get_row_action_ids() );
	}

	public function test_the_row_button_resets_its_one_card_and_counts_nothing(): void {
		$id     = (int) $this->add_product( [ 'sku' => 'NB-1' ] )->get_id();
		$result = $this->provider()->preview( $this->context(), Site_Products_Bulk::RESET_ROW, [ $this->row_id( $id ) ], [] );
		$bulk   = $this->provider()->preview( $this->context(), Site_Products_Bulk::RESET, [ $this->row_id( $id ) ], [] );

		$this->assertTrue( $result['hide_counts'] );
		$this->assertArrayNotHasKey( 'hide_counts', $bulk );
		$this->assertSame( $bulk, array_diff_key( $result, [ 'hide_counts' => true ] ), 'It is the bulk reset of one row.' );
	}

	/**
	 * @param int  $product_id Product.
	 * @param bool $open       Whether the adapter opted in.
	 * @return array<int,array<string,mixed>> The processes of the product's row.
	 */
	private function waiting_processes( int $product_id, bool $open ): array {
		$activity = new Site_Products_Activity( $this->ledger(), $this->db, Sqlite_Tables::table( 'sync_state' ), Sqlite_Tables::table( 'accounts' ), $this->clock(), null, null, $open );
		$link     = $this->link_of( $product_id );
		$offers   = [
			$product_id => [
				'link_id'    => $link->link_id(),
				'card_state' => $link->card_state(),
			],
		];

		return $activity->for_offers( $this->account_id, $offers )[ $product_id ]['processes'];
	}
}
