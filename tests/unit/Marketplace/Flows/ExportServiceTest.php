<?php
/**
 * Request-time export: validate, create the offer row, queue.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Flows;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Flows\Card_Created_Seeder;
use Woodev\Framework\Marketplace\Flows\Card_Outcome;
use Woodev\Framework\Marketplace\Flows\Import_Outcome;
use Woodev\Framework\Marketplace\Flows\Initial_Link_Sync_Flags;
use Woodev\Framework\Marketplace\Flows\Initial_Offer_Id_Source;
use Woodev\Framework\Marketplace\Jobs\Export_Not_Scheduled;
use Woodev\Framework\Marketplace\Ledger\Task_Ledger;
use Woodev\Framework\Marketplace\Settings\Catalog_Value_Fields;
use Woodev\Framework\Marketplace\Stock\Sync_State_Store;
use Woodev\Tests\Unit\Marketplace\Support\Export_Test_Case;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Catalog_Value_Adapter;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Export_Facts;

/**
 * @covers \Woodev\Framework\Marketplace\Flows\Export_Service
 */
final class ExportServiceTest extends Export_Test_Case {
	/**
	 * @dataProvider initial_sync_flags
	 */
	public function test_first_sync_follows_the_saved_export_flags( ?array $flags, bool $stock, bool $price ): void {
		if ( null !== $flags ) {
			$this->facts = $this->facts_with_sync_flags( $flags );
		}

		$variation = $this->add_product( [ 'parent_id' => 400, 'sku' => 'size-l' ] );
		$variation->shouldReceive( 'get_stock_quantity' )->andReturn( 7 );
		$id = (int) $variation->get_id();
		$this->add_product( [ 'id' => 400, 'type' => 'variable', 'children' => [ $id ] ] );

		$this->assertSame( [ $id ], $this->service()->enqueue( $this->account_now(), [ 400 ] )['queued'] );
		$link = $this->link_of( $id );
		$this->assertSame( [ $stock, $price ], [ $link->sync_stock(), $link->sync_price() ] );

		$this->finish_export_and_assert_sync( $id, $stock, $price );
	}

	public static function initial_sync_flags(): array {
		return [
			'legacy adapter'       => [ null, true, true ],
			'both omitted'         => [ [], true, true ],
			'both enabled'         => [ [ 'sync_stock' => true, 'sync_price' => true ], true, true ],
			'both disabled'        => [ [ 'sync_stock' => false, 'sync_price' => false ], false, false ],
			'stock only'           => [ [ 'sync_stock' => true, 'sync_price' => false ], true, false ],
			'price only'           => [ [ 'sync_stock' => false, 'sync_price' => true ], false, true ],
			'stock flag omitted'   => [ [ 'sync_price' => false ], true, false ],
			'price flag omitted'   => [ [ 'sync_stock' => false ], false, true ],
		];
	}

	public function test_a_create_race_and_schedule_retry_keep_the_winning_links_flags(): void {
		$product = $this->add_product( [ 'sku' => 'race' ] );
		$product->shouldReceive( 'get_stock_quantity' )->andReturn( 7 );
		$id          = (int) $product->get_id();
		$this->facts = $this->facts_with_sync_flags( [ 'sync_stock' => true, 'sync_price' => true ] );

		$winner = null;
		$guard  = function () use ( $product, &$winner ): void {
			// A second export committed the link after candidate lookup and before the insert.
			$winner ??= $this->add_link( $product, Link_Record::STATE_UNLINKED, [ 'sync_stock' => 0, 'sync_price' => 0 ] );
		};
		$this->scheduler->zero_for['woodev_fake_seller_export_batch'] = true;

		try {
			$this->service()->enqueue( $this->account_now(), [ $id ], $guard );
			$this->fail( 'the refused batch must be reported' );
		} catch ( Export_Not_Scheduled $e ) {
			$this->assertInstanceOf( Link_Record::class, $winner );
			$this->assertSame( [ $winner->link_id() ], $e->link_ids() );
		}

		$saved = $this->link_of( $id );
		$this->assertSame( Link_Record::STATE_UNLINKED, $saved->card_state() );
		$this->assertSame( [ false, false ], [ $saved->sync_stock(), $saved->sync_price() ] );

		unset( $this->scheduler->zero_for['woodev_fake_seller_export_batch'] );
		$this->facts = new class() extends Fake_Export_Facts implements Initial_Link_Sync_Flags {
			public function initial_link_sync_flags( Account $account, \WC_Product $product ): array {
				throw new \LogicException( 'Export must not ask for defaults once the link exists.' );
			}
		};
		$this->assertSame( [ $id ], $this->service()->enqueue( $this->account_now(), [ $id ] )['queued'] );
		$this->assertSame( $saved->link_id(), $this->link_of( $id )->link_id() );
		$this->finish_export_and_assert_sync( $id, false, false );
	}

	private function facts_with_sync_flags( array $flags ): Fake_Export_Facts {
		return new class( $flags ) extends Fake_Export_Facts implements Initial_Link_Sync_Flags {
			private array $flags;

			public function __construct( array $flags ) {
				$this->flags = $flags;
			}

			public function initial_link_sync_flags( Account $account, \WC_Product $product ): array {
				return $this->flags;
			}
		};
	}

	private function finish_export_and_assert_sync( int $product_id, bool $stock, bool $price ): void {
		$batch = $this->scheduler->of( 'woodev_fake_seller_export_batch' );
		$this->assertCount( 1, $batch );
		$this->export_runner()->run( ...$batch[0]['args'] );

		$link = $this->link_of( $product_id );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $link->card_state() );
		$this->lifecycle->import[ $link->offer_id() ] = new Import_Outcome( true, Link_Record::STATE_OFFER_VALIDATED, Task_Ledger::ITEM_IMPORTED, '', '', [], [ 'card_ref' => 'c-1' ] );
		$this->lifecycle->cards['c-1'] = new Card_Outcome( Link_Record::STATE_CREATED, true, false, 'created', [ 'card_ref' => 'c-1' ] );

		$poll = $this->scheduler->of( 'woodev_fake_seller_poll_task' );
		$this->assertCount( 1, $poll );
		$seeder = new Card_Created_Seeder( $this->intents(), $this->contexts(), $this->adapter->stock_policy() );
		$this->poll_runner( [ $seeder, 'seed' ] )->run( ...$poll[0]['args'] );

		$created = $this->link_of( $product_id );
		$this->assertSame( Link_Record::STATE_CREATED, $created->card_state() );
		$this->assertSame( [ $stock, $price ], [ $created->sync_stock(), $created->sync_price() ] );
		$this->assertSame( $stock, null !== $this->intents()->pending_of( $this->account_id, (int) $link->link_id(), self::WAREHOUSE, Sync_State_Store::KIND_STOCK ) );
		$this->assertSame( $price, null !== $this->intents()->pending_of( $this->account_id, (int) $link->link_id(), 0, Sync_State_Store::KIND_PRICE ) );
	}

	public function test_legacy_invalid_catalog_values_block_admission_before_reserving_an_article(): void {
		$this->set_account( [ Catalog_Value_Fields::ACCOUNT_KEY => [ 'channels' => [ '3', '2' ] ] ] );
		$this->facts = new class() extends Fake_Export_Facts implements Initial_Offer_Id_Source {
			public function initial_offer_id( Account $account, \WC_Product $product ): ?string {
				return 'fixture-' . $product->get_id();
			}
		};
		$id        = (int) $this->add_product()->get_id();
		$variation = (int) $this->add_product( [ 'parent_id' => 400 ] )->get_id();
		$this->add_product( [ 'id' => 400, 'type' => 'variable', 'children' => [ $variation ] ] );
		$account = $this->account_now();
		$service = $this->service( new Fake_Catalog_Value_Adapter() );

		$expected = $service->preview( $account, [ $id ] )->report_for( $id )->errors();
		$this->assertSame( [ Fake_Catalog_Value_Adapter::CHANNELS_ERROR ], array_column( $expected, 'message' ) );
		$result = $service->enqueue( $account, [ $id ] );
		$this->assertSame( [], $result['queued'] );
		$this->assertSame( $expected, $result['report']->report_for( $id )->errors() );
		$this->assertSame( $expected, $service->queue( $account, [ 400 ] )->report_for( $variation )->errors() );
		$this->assertNull( $this->links()->find( $this->account_id, $id ) );
		$this->assertNull( $this->links()->find( $this->account_id, $variation ) );
		$this->assertSame( [], $this->scheduler->of( 'woodev_fake_seller_export_batch' ) );
	}

	/**
	 * A valid product gets an offer row, goes to `queued` and one batch is scheduled for it.
	 *
	 * @return void
	 */
	public function test_a_valid_product_is_queued_and_scheduled(): void {
		$product = $this->add_product( [ 'sku' => 'NB-1' ] );

		$result = $this->service()->enqueue( $this->account_for(), [ $product->get_id() ] );

		$link = $this->link_of( (int) $product->get_id() );

		$this->assertSame( [ (int) $product->get_id() ], $result['queued'] );
		$this->assertSame( [], $result['refused'] );
		$this->assertTrue( $result['report']->report_for( (int) $product->get_id() )->is_valid() );
		$this->assertSame( Link_Record::STATE_QUEUED, $link->card_state() );
		$this->assertSame( 'NB-1', $link->offer_id() );
		$this->assertTrue( $link->sync_stock() );
		$this->assertTrue( $link->sync_price() );

		$batches = $this->scheduler->of( 'woodev_fake_seller_export_batch' );
		$this->assertCount( 1, $batches );
		$this->assertSame( [ $this->account_id, [ (int) $link->link_id() ], 0 ], $batches[0]['args'] );
		$this->assertSame( 'woodev-fake-seller', $batches[0]['group'] );
	}

	/**
	 * A product the validator blocks keeps its row with the reason and is not queued.
	 *
	 * @return void
	 */
	public function test_a_blocked_product_keeps_the_reason_and_is_not_queued(): void {
		$product            = $this->add_product();
		$this->rule->blocked = [ (int) $product->get_id() ];

		$result = $this->service()->enqueue( $this->account_for(), [ $product->get_id() ] );
		$link   = $this->link_of( (int) $product->get_id() );

		$this->assertSame( [], $result['queued'] );
		$this->assertSame( [ (int) $product->get_id() ], $result['report']->blocked_ids() );
		$this->assertNotSame( Link_Record::STATE_QUEUED, $link->card_state() );
		$this->assertSame( 'blocked_by_test', $this->links()->last_error( (int) $link->link_id() )['code'] );
		$this->assertSame( [], $this->scheduler->of( 'woodev_fake_seller_export_batch' ) );
	}

	/**
	 * A variable product stands for its variations, and a variation the marketplace does not sell is left out.
	 *
	 * @return void
	 */
	public function test_a_variable_product_expands_to_its_exportable_variations(): void {
		$first   = $this->add_product( [ 'parent_id' => 300 ] );
		$second  = $this->add_product( [ 'parent_id' => 300 ] );
		$digital = $this->add_product( [ 'parent_id' => 300, 'virtual' => true ] );
		$parent  = $this->add_product(
			[
				'id'       => 300,
				'type'     => 'variable',
				'children' => [ $first->get_id(), $second->get_id(), $digital->get_id() ],
			]
		);

		$result = $this->service()->enqueue( $this->account_for(), [ $parent->get_id() ] );

		$this->assertSame( [ (int) $first->get_id(), (int) $second->get_id() ], $result['queued'] );
		$this->assertNull( $this->links()->find( $this->account_id, (int) $digital->get_id() ) );
		$this->assertNull( $this->links()->find( $this->account_id, 300 ) );
	}

	/**
	 * More than one batch's worth of links is split into batches of the scheduler's size.
	 *
	 * @return void
	 */
	public function test_links_are_queued_in_batches(): void {
		$ids = [];
		for ( $i = 0; $i < 101; $i++ ) {
			$ids[] = (int) $this->add_product()->get_id();
		}

		$this->service()->enqueue( $this->account_for(), $ids );

		$batches = $this->scheduler->of( 'woodev_fake_seller_export_batch' );
		$this->assertCount( 2, $batches );
		$this->assertCount( 100, $batches[0]['args'][1] );
		$this->assertCount( 1, $batches[1]['args'][1] );
	}

	/**
	 * The store decides what is queued: a card being submitted is valid but refused.
	 *
	 * @return void
	 */
	public function test_a_submitted_card_is_valid_but_refused(): void {
		$product = $this->add_product();
		$link    = $this->add_link( $product, Link_Record::STATE_SUBMITTED );

		$result = $this->service()->enqueue( $this->account_for(), [ $product->get_id() ] );

		$this->assertSame( [], $result['queued'] );
		$this->assertSame( [ (int) $product->get_id() => Link_Record::STATE_SUBMITTED ], $result['refused'] );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $this->link_of( (int) $link->wc_product_id() )->card_state() );
		$this->assertSame( [], $this->scheduler->of( 'woodev_fake_seller_export_batch' ) );
	}

	/**
	 * The preview reports exactly what the queue would and writes nothing.
	 *
	 * @return void
	 */
	public function test_preview_writes_nothing(): void {
		$ok      = $this->add_product();
		$blocked = $this->add_product();
		$this->rule->blocked = [ (int) $blocked->get_id() ];

		$report = $this->service()->preview( $this->account_for(), [ $ok->get_id(), $blocked->get_id() ] );

		$this->assertSame( [ (int) $ok->get_id() ], $report->valid_ids() );
		$this->assertSame( [ (int) $blocked->get_id() ], $report->blocked_ids() );
		$this->assertNull( $this->links()->find( $this->account_id, (int) $ok->get_id() ) );
		$this->assertSame( [], $this->scheduler->actions );
	}

	/**
	 * A reset puts every link of the selection back to `unlinked`, even a product the marketplace does not sell.
	 *
	 * @return void
	 */
	public function test_reset_reaches_every_link_of_the_selection(): void {
		$sold    = $this->add_product();
		$digital = $this->add_product( [ 'virtual' => true ] );
		$this->add_link( $sold, Link_Record::STATE_FAILED );
		$this->add_link( $digital, Link_Record::STATE_FAILED );

		$reset = $this->service()->reset( $this->account_for(), [ $sold->get_id(), $digital->get_id() ] );

		$this->assertSame( 2, $reset );
		$this->assertSame( Link_Record::STATE_UNLINKED, $this->link_of( (int) $sold->get_id() )->card_state() );
		$this->assertSame( Link_Record::STATE_UNLINKED, $this->link_of( (int) $digital->get_id() )->card_state() );
	}

	/**
	 * A scheduler that cannot store the batch makes the call fail loudly.
	 *
	 * @return void
	 */
	public function test_a_refused_batch_is_an_error(): void {
		$product = $this->add_product();
		$this->scheduler->zero_for['woodev_fake_seller_export_batch'] = true;

		$this->expectException( \RuntimeException::class );

		$this->service()->enqueue( $this->account_for(), [ $product->get_id() ] );
	}

	/**
	 * When Action Scheduler takes the first batch and refuses the second, the links of the second are taken out of the queue (a
	 * `queued` row with no task and no batch is found by nothing), the first batch stays scheduled, and the caller is told.
	 *
	 * @return void
	 */
	public function test_a_refused_second_batch_does_not_strand_its_links(): void {
		$ids = [];
		for ( $i = 0; $i < 101; $i++ ) {
			$ids[] = (int) $this->add_product()->get_id();
		}
		$this->scheduler->zero_after['woodev_fake_seller_export_batch'] = 1;

		try {
			$this->service()->enqueue( $this->account_for(), $ids );
			$this->fail( 'the refused batch must be reported' );
		} catch ( Export_Not_Scheduled $e ) {
			$stranded = $e->link_ids();
		}

		$batches = $this->scheduler->of( 'woodev_fake_seller_export_batch' );
		$this->assertCount( 1, $batches );
		$this->assertCount( 100, $batches[0]['args'][1] );
		$this->assertCount( 1, $stranded );

		$left = $this->links()->get( $stranded[0] );
		$this->assertSame( Link_Record::STATE_UNLINKED, $left->card_state(), 'not left queued' );
		$this->assertNotSame( '', (string) $this->links()->last_error( $stranded[0] )['text'], 'the merchant sees why' );
		$this->assertNotContains( $stranded[0], $batches[0]['args'][1] );

		foreach ( $batches[0]['args'][1] as $scheduled ) {
			$this->assertSame( Link_Record::STATE_QUEUED, $this->links()->get( $scheduled )->card_state() );
		}
	}

	/**
	 * A link goes back to the state it had: a failed one keeps showing a reason, a created card comes back clean.
	 *
	 * @return void
	 */
	public function test_a_refused_batch_restores_the_previous_state(): void {
		$failed  = $this->add_product();
		$created = $this->add_product();
		$this->add_link( $failed, Link_Record::STATE_FAILED );
		$this->add_link( $created, Link_Record::STATE_CREATED );
		$this->scheduler->zero_for['woodev_fake_seller_export_batch'] = true;

		try {
			$this->service()->enqueue( $this->account_for(), [ $failed->get_id(), $created->get_id() ] );
			$this->fail( 'the refused batch must be reported' );
		} catch ( Export_Not_Scheduled $e ) {
			$this->assertCount( 2, $e->link_ids() );
		}

		$this->assertSame( Link_Record::STATE_FAILED, $this->link_of( (int) $failed->get_id() )->card_state() );
		$this->assertNotSame( '', (string) $this->links()->last_error( (int) $this->link_of( (int) $failed->get_id() )->link_id() )['text'] );
		$this->assertSame( Link_Record::STATE_CREATED, $this->link_of( (int) $created->get_id() )->card_state() );
		$this->assertSame( '', (string) $this->links()->last_error( (int) $this->link_of( (int) $created->get_id() )->link_id() )['text'] );
	}

	/**
	 * The account the service works for.
	 *
	 * @return \Woodev\Framework\Marketplace\Account\Account
	 */
	private function account_for() {
		return $this->account_now();
	}
}
