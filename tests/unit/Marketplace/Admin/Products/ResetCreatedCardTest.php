<?php
/**
 * «Сбросить состояние» of a card that is on the marketplace: it stays linked, and what goes with the link when it is not (#2252, #2265).
 *
 * @package Woodev\Tests\Unit\Marketplace\Admin\Products
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Products;

use Brain\Monkey\Functions;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Bulk;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Ledger\Async_Task;
use Woodev\Framework\Marketplace\Stock\Sync_State_Queue;
use Woodev\Framework\Marketplace\Stock\Sync_State_Store;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Releasing_Lifecycle;

require_once dirname( __DIR__ ) . '/Mappings/wp-term-stub.php';

/**
 * @covers \Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Bulk
 * @covers \Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Provider
 * @covers \Woodev\Framework\Marketplace\Flows\Export_Service
 * @covers \Woodev\Framework\Marketplace\Flows\Link_Detacher
 */
final class ResetCreatedCardTest extends Products_Test_Case {
	private const BUSY    = 'сейчас идёт отправка остатков и цен этого аккаунта — повторите через минуту';

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_edit_post_link' )->justReturn( '' );
		Functions\when( 'admin_url' )->returnArg();
	}

	/**
	 * Where a reset takes a link: a card that was created on the marketplace stays linked, any other goes to `unlinked`.
	 *
	 * @return array<string,array{0:string,1:bool,2:string}> Card state, whether it was created, the state after the reset.
	 */
	public function states_after_a_reset(): array {
		return [
			'an update that waits'        => [ Link_Record::STATE_SUBMITTED, true, Link_Record::STATE_CREATED ],
			'an update that is queued'    => [ Link_Record::STATE_QUEUED, true, Link_Record::STATE_CREATED ],
			'an update in the lifecycle'  => [ Link_Record::STATE_SKU_CREATED, true, Link_Record::STATE_CREATED ],
			'an update that failed'       => [ Link_Record::STATE_FAILED, true, Link_Record::STATE_CREATED ],
			'reset by an older release'   => [ Link_Record::STATE_UNLINKED, true, Link_Record::STATE_CREATED ],
			'an export that waits'        => [ Link_Record::STATE_SUBMITTED, false, Link_Record::STATE_UNLINKED ],
			'an export that failed'       => [ Link_Record::STATE_FAILED, false, Link_Record::STATE_UNLINKED ],
			'imported with errors'        => [ Link_Record::STATE_IMPORTED_WITH_ERRORS, false, Link_Record::STATE_UNLINKED ],
			'an archived card'            => [ Link_Record::STATE_ARCHIVED, true, Link_Record::STATE_ARCHIVED ],
		];
	}

	/**
	 * @dataProvider states_after_a_reset
	 *
	 * @param string $state   Card state.
	 * @param bool   $created Whether the card was created on the marketplace.
	 * @param string $after   The state after the reset.
	 * @return void
	 */
	public function test_a_reset_keeps_a_created_card_linked_and_unlinks_the_rest( string $state, bool $created, string $after ): void {
		foreach ( [ 'row', 'ticked', 'matching' ] as $path ) {
			$id = $this->linked( $state, $created, 'NB-' . $path );
			$this->waiting_for( $id, 7, 'Нет цены.' );

			$this->assertSame( 1, $this->reset_by( $path, $id )['accepted'], $path );

			$link = $this->link_of( $id );
			$this->assertSame( $after, $link->card_state(), $path );
			$this->assertSame( 'NB-' . $path, $link->offer_id(), $path . ': the article stays.' );
			$this->assertSame( [ 'card_ref' => 9001 ], $link->remote_ids(), $path . ': and the identifiers.' );
			$this->assertSame( $created, $link->is_created(), $path );
			$this->assertSame( [ 'code' => '', 'text' => '' ], $this->links()->last_error( (int) $link->link_id() ), $path . ': the error is gone.' );
			$this->assertFalse( $this->links()->advance( (int) $link->link_id(), 7, Link_Record::STATE_CREATED ), $path . ': a late poll of the old task changes nothing.' );
			$this->assertSame( $after, $this->link_of( $id )->card_state(), $path );
		}
	}

	/**
	 * @dataProvider states_after_a_reset
	 *
	 * @param string $state   Card state.
	 * @param bool   $created Whether the card was created on the marketplace.
	 * @return void
	 */
	public function test_the_reset_preview_has_no_stock_warning_for_any_card( string $state, bool $created ): void {
		$id = $this->linked( $state, $created );

		foreach ( [ Site_Products_Bulk::RESET_ROW, Site_Products_Bulk::RESET ] as $action ) {
			$preview = $this->provider()->preview( $this->context(), $action, [ $this->row_id( $id ) ], [] );

			$this->assertArrayNotHasKey( 'warnings', $preview, $action );
		}
	}

	public function test_a_created_card_with_nothing_to_clear_is_left_alone(): void {
		$id = $this->linked( Link_Record::STATE_CREATED, true );

		$preview = $this->provider()->preview( $this->context(), Site_Products_Bulk::RESET, [ $this->row_id( $id ) ], [] );

		$this->assertSame( 0, $preview['eligible'] );
		$result = $this->provider()->apply( $this->context(), Site_Products_Bulk::RESET, [ $this->row_id( $id ) ], [] );
		$this->assertSame( 0, $result['accepted'] );
		$this->assertStringContainsString( 'создана и связана', $result['groups'][0]['reason'] );
		$this->assertSame( Link_Record::STATE_CREATED, $this->link_of( $id )->card_state() );
	}

	public function test_an_archived_card_without_an_error_is_left_alone(): void {
		$id = $this->linked( Link_Record::STATE_ARCHIVED, true );

		$result = $this->provider()->apply( $this->context(), Site_Products_Bulk::RESET, [ $this->row_id( $id ) ], [] );

		$this->assertSame( 0, $result['accepted'] );
		$this->assertStringContainsString( 'в архиве', $result['groups'][0]['reason'] );
		$this->assertSame( Link_Record::STATE_ARCHIVED, $this->link_of( $id )->card_state() );
	}

	public function test_an_archived_card_with_an_error_loses_the_error_stays_archived_and_a_second_reset_changes_nothing(): void {
		$id = $this->linked( Link_Record::STATE_ARCHIVED, true );
		$this->waiting_for( $id, 7, 'Отказ маркетплейса.' );
		$link_id = (int) $this->link_of( $id )->link_id();

		$this->assertSame( 1, $this->reset_by( 'ticked', $id )['accepted'] );

		$link = $this->link_of( $id );
		$this->assertSame( Link_Record::STATE_ARCHIVED, $link->card_state() );
		$this->assertSame( [ 'card_ref' => 9001 ], $link->remote_ids() );
		$this->assertSame( '', $this->links()->last_error( $link_id )['text'] );

		$this->assertSame( 0, $this->reset_by( 'ticked', $id )['accepted'], 'Nothing left to reset.' );
		$this->assertSame( Link_Record::STATE_ARCHIVED, $this->link_of( $id )->card_state() );
	}

	public function test_a_created_card_that_shows_an_error_is_reset_and_stays_linked(): void {
		$id = $this->linked( Link_Record::STATE_CREATED, true );
		$this->waiting_for( $id, 7, 'Отказ маркетплейса.' );

		$this->assertSame( 1, $this->reset_by( 'ticked', $id )['accepted'] );
		$this->assertSame( Link_Record::STATE_CREATED, $this->link_of( $id )->card_state() );
		$this->assertSame( '', $this->links()->last_error( (int) $this->link_of( $id )->link_id() )['text'] );
	}

	public function test_a_never_created_unlinked_row_without_an_error_is_still_skipped(): void {
		$id = $this->add_product( [ 'sku' => 'NB-1' ] );
		$this->add_link( $id, Link_Record::STATE_UNLINKED );
		$this->shop->product( (int) $id->get_id(), 'Старинка', 'NB-1', null, null, 'simple' );

		$preview = $this->provider()->preview( $this->context(), Site_Products_Bulk::RESET, [ $this->row_id( (int) $id->get_id() ) ], [] );

		$this->assertSame( 0, $preview['eligible'] );
	}

	/**
	 * Every way a reset is applied: the row button, the ticked rows and a part of «все по фильтру».
	 *
	 * @return array<string,array{0:string}> Path.
	 */
	public function reset_paths(): array {
		return [
			'the row button' => [ 'row' ],
			'ticked rows'    => [ 'ticked' ],
			'all matching'   => [ 'matching' ],
		];
	}

	/**
	 * @dataProvider reset_paths
	 *
	 * @param string $path Path.
	 * @return void
	 */
	public function test_a_created_card_keeps_its_sync_rows_and_history_whatever_the_marketplace( string $path ): void {
		foreach ( [ new Scripted_Releasing_Lifecycle(), null ] as $lifecycle ) {
			if ( null !== $lifecycle ) {
				$this->lifecycle = $lifecycle;
			}

			$id      = $this->sent_card( Link_Record::STATE_SUBMITTED, true, 'NB-' . $path . ( null === $lifecycle ? 'a' : 'b' ) );
			$link_id = (int) $this->link_of( $id )->link_id();

			$token = $this->accounts()->claim( $this->account_id, 120 );
			$this->assertNotNull( $token );
			$this->assertSame( 1, $this->reset_by( $path, $id )['accepted'], 'A sender does not stand in its way: the rows stay.' );
			$this->accounts()->release_claim( $this->account_id, (string) $token );

			$link = $this->link_of( $id );
			$this->assertSame( Link_Record::STATE_CREATED, $link->card_state() );
			$this->assertSame( $link->offer_id(), $this->ledger()->sent_offer_id( $link_id ), 'An earlier request still counts.' );
			$this->assertNotNull( $this->sync_row( $link_id, self::WAREHOUSE, Sync_State_Store::KIND_STOCK ), 'A stock waiting to be sent still goes.' );
			$this->assertNotNull( $this->sync_row( $link_id, 0, Sync_State_Store::KIND_PRICE ) );
		}
	}

	/**
	 * @dataProvider reset_paths
	 *
	 * @param string $path Path.
	 * @return void
	 */
	public function test_a_reset_of_a_releasing_marketplace_ends_the_sync_rows_of_a_link_it_unlinks( string $path ): void {
		$this->lifecycle = new Scripted_Releasing_Lifecycle();

		$id      = $this->sent_card( Link_Record::STATE_SUBMITTED, false );
		$link_id = (int) $this->link_of( $id )->link_id();

		$this->assertSame( 1, $this->reset_by( $path, $id )['accepted'] );

		$this->assertSame( Link_Record::STATE_UNLINKED, $this->link_of( $id )->card_state() );
		$this->assertSame( 'NB-1', $this->ledger()->sent_offer_id( $link_id ), 'The send history stays.' );
		$this->assertNull( $this->sync_row( $link_id, self::WAREHOUSE, Sync_State_Store::KIND_STOCK ) );
		$this->assertNull( $this->sync_row( $link_id, 0, Sync_State_Store::KIND_PRICE ) );
		$this->assertSame( [], $this->processes_of( $id ), 'No badge stays on an unlinked row.' );
		$this->assertNotNull( $this->accounts()->claim( $this->account_id, 60 ), 'The claim is released.' );
	}

	/**
	 * @dataProvider reset_paths
	 *
	 * @param string $path Path.
	 * @return void
	 */
	public function test_a_reset_that_unlinks_waits_for_the_sender_of_a_releasing_marketplace( string $path ): void {
		$this->lifecycle = new Scripted_Releasing_Lifecycle();

		$id      = $this->sent_card( Link_Record::STATE_SUBMITTED, false );
		$link_id = (int) $this->link_of( $id )->link_id();

		$this->assertNotNull( $this->accounts()->claim( $this->account_id, 120 ) );

		$result = $this->reset_by( $path, $id );

		$this->assertSame( 0, $result['accepted'] );
		$this->assertSame( 1, $result['failed'] );
		$this->assertSame( self::BUSY, $result['groups'][0]['reason'] );
		$this->assertSame( 'matching' === $path, $result['busy'] ?? false, 'A run tries its part again.' );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $this->link_of( $id )->card_state() );
		$this->assertSame( 'NB-1', $this->ledger()->sent_offer_id( $link_id ) );
		$this->assertNotNull( $this->sync_row( $link_id, 0, Sync_State_Store::KIND_PRICE ) );
	}

	public function test_a_cleanup_the_database_refuses_resets_nothing_and_can_be_retried(): void {
		$this->lifecycle = new Scripted_Releasing_Lifecycle();

		$id      = $this->sent_card( Link_Record::STATE_SUBMITTED, false );
		$link_id = (int) $this->link_of( $id )->link_id();

		$this->db->fail_query = static function ( string $query ): bool {
			return 1 === preg_match( '/^DELETE FROM \S*sync_state/', $query );
		};

		$this->assertSame( 0, $this->reset_by( 'ticked', $id )['accepted'] );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $this->link_of( $id )->card_state() );
		$this->assertNotNull( $this->sync_row( $link_id, 0, Sync_State_Store::KIND_PRICE ) );

		$this->db->fail_query = null;

		$this->assertSame( 1, $this->reset_by( 'ticked', $id )['accepted'] );
		$this->assertNull( $this->sync_row( $link_id, 0, Sync_State_Store::KIND_PRICE ) );
	}

	/**
	 * A mixed selection: the created card stays linked and keeps its rows, the never-created one is unlinked.
	 *
	 * @return void
	 */
	public function test_a_mixed_selection_is_reset_each_by_its_own_rule(): void {
		$this->lifecycle = new Scripted_Releasing_Lifecycle();

		$created = $this->sent_card( Link_Record::STATE_SUBMITTED, true, 'NB-1' );
		$never   = $this->linked( Link_Record::STATE_SUBMITTED, false, 'NB-2' );
		$result  = $this->provider()->apply( $this->context(), Site_Products_Bulk::RESET, [ $this->row_id( $created ), $this->row_id( $never ) ], [] );

		$this->assertSame( 2, $result['accepted'] );
		$this->assertSame( Link_Record::STATE_CREATED, $this->link_of( $created )->card_state() );
		$this->assertSame( Link_Record::STATE_UNLINKED, $this->link_of( $never )->card_state() );
		$this->assertNotNull( $this->sync_row( (int) $this->link_of( $created )->link_id(), 0, Sync_State_Store::KIND_PRICE ) );
	}

	/**
	 * The next export of a reset created card goes out for the same card: same article, same identifiers, one request.
	 *
	 * @return void
	 */
	public function test_the_export_after_a_reset_of_a_created_card_updates_the_same_card(): void {
		$this->lifecycle = new Scripted_Releasing_Lifecycle();

		$id      = $this->sent_card( Link_Record::STATE_SUBMITTED, true );
		$link_id = (int) $this->link_of( $id )->link_id();

		$this->assertSame( 1, $this->reset_by( 'ticked', $id )['accepted'] );
		$this->assertSame( [ $id ], $this->service()->enqueue( $this->account_now(), [ $id ] )['queued'] );
		$this->export_runner()->run( $this->account_id, [ $link_id ], 0 );

		$link = $this->link_of( $id );
		$this->assertCount( 1, $this->gateway->submitted );
		$this->assertSame( 'NB-1', $this->gateway->submitted[0][1][ $link_id ]['offer_id'] );
		$this->assertSame( 'NB-1', $link->offer_id() );
		$this->assertSame( [ 'card_ref' => 9001 ], $link->remote_ids() );
		$this->assertTrue( $link->is_created() );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $link->card_state() );
	}

	/**
	 * A first create that is slow to answer may still make the card: the next export looks it up before it creates another.
	 *
	 * @return void
	 */
	public function test_the_export_after_a_reset_of_a_waiting_first_create_finds_its_card(): void {
		$this->lifecycle            = new Scripted_Releasing_Lifecycle();
		$this->gateway->task_number = '';

		$id = (int) $this->add_product( [ 'sku' => 'NB-1' ] )->get_id();
		$this->service()->enqueue( $this->account_now(), [ $id ] );
		$link_id = (int) $this->link_of( $id )->link_id();
		$this->export_runner()->run( $this->account_id, [ $link_id ], 0 );

		$this->assertSame( Link_Record::STATE_SUBMITTED, $this->link_of( $id )->card_state() );
		$this->assertSame( [], $this->link_of( $id )->remote_ids() );
		$this->assertSame( 1, $this->bulk()->apply( $this->account_now(), Site_Products_Bulk::RESET, [ $id ], [ $id => $id ] )['accepted'] );

		$this->skus[ $id ]         = 'NB-2';
		$this->lifecycle->existing = [ 'NB-1' => [ 'card_ref' => 'c-1' ] ];
		$this->lifecycle->reads    = [];
		$this->service()->enqueue( $this->account_now(), [ $id ] );
		$this->export_runner()->run( $this->account_id, [ $link_id ], 0 );

		$link = $this->link_of( $id );
		$this->assertSame( [ [ 'find', [ 'NB-1' ] ] ], $this->lifecycle->reads );
		$this->assertCount( 1, $this->gateway->submitted, 'No second create.' );
		$this->assertSame( 'NB-1', $link->offer_id() );
		$this->assertSame( 'c-1', $link->remote_id( 'card_ref' ) );
		$this->assertSame( Link_Record::STATE_OFFER_VALIDATED, $link->card_state() );
	}

	/**
	 * A product with a link in a state.
	 *
	 * @param string $state   Card state.
	 * @param bool   $created Whether the card was created on the marketplace.
	 * @param string $sku     Article.
	 * @return int Product id.
	 */
	private function linked( string $state, bool $created, string $sku = 'NB-1' ): int {
		$product = $this->add_product( [ 'sku' => $sku ] );
		$link    = $this->add_link(
			$product,
			$state,
			[
				'offer_id'   => $sku,
				'remote_ids' => [ 'card_ref' => 9001 ],
				'is_created' => $created ? 1 : 0,
			]
		);

		// An unlinked row is reset only when it still shows an error.
		if ( Link_Record::STATE_UNLINKED === $state ) {
			$this->links()->record_blocked( (int) $link->link_id(), 'blocked', 'Нет цены.' );
		}

		$product->shouldReceive( 'get_image_id' )->andReturn( 0 );
		$this->shop->product( (int) $product->get_id(), 'Новинка', $sku, null, null, 'simple' );

		return (int) $product->get_id();
	}

	/**
	 * A card an export carried, with a stock and a price waiting to be sent.
	 *
	 * @param string $state   Card state.
	 * @param bool   $created Whether the card was created on the marketplace.
	 * @param string $sku     Article.
	 * @return int Product id.
	 */
	private function sent_card( string $state = Link_Record::STATE_CREATED, bool $created = true, string $sku = 'NB-1' ): int {
		$id      = $this->linked( $state, $created, $sku );
		$link_id = (int) $this->link_of( $id )->link_id();
		$task    = $this->ledger()->open( new Async_Task( $this->account_id, Async_Task::KIND_IMPORT ), [] );

		$this->ledger()->add_items( $task, [ $link_id => $sku ] );
		$this->ledger()->mark_sending( $task, 'hash', [ $link_id ] );
		$this->intents()->record( $this->account_id, $link_id, self::WAREHOUSE, Sync_State_Store::KIND_STOCK, [ 'stock' => 5 ] );
		$this->intents()->record( $this->account_id, $link_id, 0, Sync_State_Store::KIND_PRICE, [ 'price' => '1000.00' ] );

		return $id;
	}

	/**
	 * Makes a link wait for a task and show an error.
	 *
	 * @param int    $id      Product id.
	 * @param int    $task_id Task the link waits for.
	 * @param string $text    Stored error.
	 * @return void
	 */
	private function waiting_for( int $id, int $task_id, string $text ): void {
		$link_id = (int) $this->link_of( $id )->link_id();

		$this->db->query( 'UPDATE ' . Sqlite_Tables::table( 'links' ) . ' SET last_task_id = ' . $task_id . ", last_error_code = 'refused', last_error_text = '" . $text . "' WHERE link_id = " . $link_id );
	}

	/**
	 * @param string $path Path of {@see self::reset_paths()}.
	 * @param int    $id   Product id.
	 * @return array<string,mixed> The answer.
	 */
	private function reset_by( string $path, int $id ): array {
		if ( 'matching' === $path ) {
			return $this->bulk()->run_part(
				$this->account_now(),
				Site_Products_Bulk::RESET,
				[ $id ],
				[ $id => $id ],
				null,
				static function (): bool {
					return true;
				}
			);
		}

		return $this->provider()->apply( $this->context(), 'row' === $path ? Site_Products_Bulk::RESET_ROW : Site_Products_Bulk::RESET, [ $this->row_id( $id ) ], [] );
	}

	/**
	 * @param int    $link_id   Link id.
	 * @param int    $warehouse Warehouse, 0 for the price.
	 * @param string $kind      Kind of the row.
	 * @return mixed The `sync_state` row, or null.
	 */
	private function sync_row( int $link_id, int $warehouse, string $kind ) {
		return $this->queue()->get( Sync_State_Queue::key( $this->account_id, $link_id, $warehouse, $kind ) );
	}

	/**
	 * @param int $product_id Product id.
	 * @return array<int,array<string,mixed>> The processes the table would show on the product's row.
	 */
	private function processes_of( int $product_id ): array {
		$link   = $this->link_of( $product_id );
		$offers = [
			$product_id => [
				'link_id'    => $link->link_id(),
				'card_state' => $link->card_state(),
			],
		];

		return $this->activity()->for_offers( $this->account_id, $offers )[ $product_id ]['processes'];
	}
}
