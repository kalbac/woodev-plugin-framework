<?php
/**
 * «Сбросить состояние» of a card that is on the marketplace: its warning, and what goes with the link (#2252).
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
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Releasing_Lifecycle;

require_once dirname( __DIR__ ) . '/Mappings/wp-term-stub.php';

/**
 * @covers \Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Bulk
 * @covers \Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Provider
 * @covers \Woodev\Framework\Marketplace\Flows\Export_Service
 * @covers \Woodev\Framework\Marketplace\Flows\Link_Detacher
 */
final class ResetCreatedCardTest extends Products_Test_Case {
	private const WARNING = 'Остаток на Тестмаркет останется прежним';
	private const BUSY    = 'сейчас идёт отправка остатков и цен этого аккаунта — повторите через минуту';

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_edit_post_link' )->justReturn( '' );
		Functions\when( 'admin_url' )->returnArg();
	}

	/**
	 * A card that was created keeps being warned of while its update waits or after it failed.
	 *
	 * @return array<string,array{0:string}> Card state.
	 */
	public function states_of_a_created_card(): array {
		return [
			'created'                  => [ Link_Record::STATE_CREATED ],
			'an update that waits'     => [ Link_Record::STATE_SUBMITTED ],
			'an update that failed'    => [ Link_Record::STATE_FAILED ],
			'reset, a blocked export'  => [ Link_Record::STATE_UNLINKED ],
		];
	}

	/**
	 * @dataProvider states_of_a_created_card
	 *
	 * @param string $state Card state.
	 * @return void
	 */
	public function test_the_row_and_the_ticked_reset_of_a_created_card_warn_of_its_stock( string $state ): void {
		$id = $this->linked( $state, true );

		foreach ( [ Site_Products_Bulk::RESET_ROW, Site_Products_Bulk::RESET ] as $action ) {
			$preview = $this->provider()->preview( $this->context(), $action, [ $this->row_id( $id ) ], [] );

			$this->assertSame( 1, $preview['eligible'], $action );
			$this->assertCount( 1, $preview['warnings'], $action );
			$this->assertStringStartsWith( self::WARNING, $preview['warnings'][0], $action );
		}
	}

	/**
	 * Identifiers are no proof of a card: a marketplace hands them out for one it then refuses.
	 *
	 * @return array<string,array{0:string}> Card state.
	 */
	public function states_of_a_card_never_created(): array {
		return [
			'an export that waits'   => [ Link_Record::STATE_SUBMITTED ],
			'an export that failed'  => [ Link_Record::STATE_FAILED ],
			'imported with errors'   => [ Link_Record::STATE_IMPORTED_WITH_ERRORS ],
		];
	}

	/**
	 * @dataProvider states_of_a_card_never_created
	 *
	 * @param string $state Card state.
	 * @return void
	 */
	public function test_the_reset_of_a_link_whose_card_was_never_created_does_not_warn( string $state ): void {
		$id = $this->linked( $state, false );

		foreach ( [ Site_Products_Bulk::RESET_ROW, Site_Products_Bulk::RESET ] as $action ) {
			$preview = $this->provider()->preview( $this->context(), $action, [ $this->row_id( $id ) ], [] );

			$this->assertSame( 1, $preview['eligible'], $action );
			$this->assertArrayNotHasKey( 'warnings', $preview, $action );
		}
	}

	public function test_one_created_card_among_the_ticked_ones_is_enough_to_warn(): void {
		$never   = $this->linked( Link_Record::STATE_FAILED, false, 'NB-1' );
		$created = $this->linked( Link_Record::STATE_CREATED, true, 'NB-2' );

		$preview = $this->provider()->preview( $this->context(), Site_Products_Bulk::RESET, [ $this->row_id( $never ), $this->row_id( $created ) ], [] );

		$this->assertCount( 1, $preview['warnings'] );
	}

	public function test_a_created_card_the_reset_leaves_alone_does_not_warn(): void {
		$never = $this->linked( Link_Record::STATE_FAILED, false, 'NB-1' );
		$clean = $this->add_product( [ 'sku' => 'NB-2' ] );
		$this->add_link( $clean, Link_Record::STATE_UNLINKED, [ 'is_created' => 1 ] );
		$this->shop->product( (int) $clean->get_id(), 'Старинка', 'NB-2', null, null, 'simple' );

		$preview = $this->provider()->preview( $this->context(), Site_Products_Bulk::RESET, [ $this->row_id( $never ), $this->row_id( (int) $clean->get_id() ) ], [] );

		$this->assertSame( 1, $preview['eligible'] );
		$this->assertArrayNotHasKey( 'warnings', $preview );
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
	public function test_a_reset_of_a_releasing_marketplace_ends_the_sync_rows_and_keeps_the_send_history( string $path ): void {
		$this->lifecycle = new Scripted_Releasing_Lifecycle();

		$id      = $this->sent_card();
		$link_id = (int) $this->link_of( $id )->link_id();

		$this->assertSame( 1, $this->reset_by( $path, $id )['accepted'] );

		$link = $this->link_of( $id );
		$this->assertSame( Link_Record::STATE_UNLINKED, $link->card_state() );
		$this->assertSame( 'NB-1', $link->offer_id(), 'A reset keeps the article.' );
		$this->assertSame( [ 'card_ref' => 9001 ], $link->remote_ids(), 'And the identifiers.' );
		$this->assertTrue( $link->is_created() );
		$this->assertSame( 'NB-1', $this->ledger()->sent_offer_id( $link_id ), 'An earlier request still counts.' );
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
	public function test_a_reset_of_a_marketplace_that_keeps_its_imports_keeps_the_history_and_the_sync_rows( string $path ): void {
		$id      = $this->sent_card();
		$link_id = (int) $this->link_of( $id )->link_id();

		$this->assertNotNull( $this->accounts()->claim( $this->account_id, 120 ), 'A sender does not stand in its way.' );
		$this->assertSame( 1, $this->reset_by( $path, $id )['accepted'] );

		$this->assertSame( Link_Record::STATE_UNLINKED, $this->link_of( $id )->card_state() );
		$this->assertSame( 'NB-1', $this->ledger()->sent_offer_id( $link_id ) );
		$this->assertNotNull( $this->sync_row( $link_id, self::WAREHOUSE, Sync_State_Store::KIND_STOCK ) );
		$this->assertNotNull( $this->sync_row( $link_id, 0, Sync_State_Store::KIND_PRICE ) );
	}

	/**
	 * @dataProvider reset_paths
	 *
	 * @param string $path Path.
	 * @return void
	 */
	public function test_a_reset_waits_for_the_sender_of_a_releasing_marketplace( string $path ): void {
		$this->lifecycle = new Scripted_Releasing_Lifecycle();

		$id      = $this->sent_card();
		$link_id = (int) $this->link_of( $id )->link_id();

		$this->assertNotNull( $this->accounts()->claim( $this->account_id, 120 ) );

		$result = $this->reset_by( $path, $id );

		$this->assertSame( 0, $result['accepted'] );
		$this->assertSame( 1, $result['failed'] );
		$this->assertSame( self::BUSY, $result['groups'][0]['reason'] );
		$this->assertSame( 'matching' === $path, $result['busy'] ?? false, 'A run tries its part again.' );
		$this->assertSame( Link_Record::STATE_CREATED, $this->link_of( $id )->card_state() );
		$this->assertSame( 'NB-1', $this->ledger()->sent_offer_id( $link_id ) );
		$this->assertNotNull( $this->sync_row( $link_id, 0, Sync_State_Store::KIND_PRICE ) );
	}

	public function test_a_cleanup_the_database_refuses_resets_nothing_and_can_be_retried(): void {
		$this->lifecycle = new Scripted_Releasing_Lifecycle();

		$id      = $this->sent_card();
		$link_id = (int) $this->link_of( $id )->link_id();

		$this->db->fail_query = static function ( string $query ): bool {
			return 1 === preg_match( '/^DELETE FROM \S*sync_state/', $query );
		};

		$this->assertSame( 0, $this->reset_by( 'ticked', $id )['accepted'] );
		$this->assertSame( Link_Record::STATE_CREATED, $this->link_of( $id )->card_state() );
		$this->assertNotNull( $this->sync_row( $link_id, 0, Sync_State_Store::KIND_PRICE ) );

		$this->db->fail_query = null;

		$this->assertSame( 1, $this->reset_by( 'ticked', $id )['accepted'] );
		$this->assertNull( $this->sync_row( $link_id, 0, Sync_State_Store::KIND_PRICE ) );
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
	 * A created card that an export carried, with a stock and a price waiting to be sent.
	 *
	 * @return int Product id.
	 */
	private function sent_card(): int {
		$id      = $this->linked( Link_Record::STATE_CREATED, true );
		$link_id = (int) $this->link_of( $id )->link_id();
		$task    = $this->ledger()->open( new Async_Task( $this->account_id, Async_Task::KIND_IMPORT ), [] );

		$this->ledger()->add_items( $task, [ $link_id => 'NB-1' ] );
		$this->ledger()->mark_sending( $task, 'hash', [ $link_id ] );
		$this->intents()->record( $this->account_id, $link_id, self::WAREHOUSE, Sync_State_Store::KIND_STOCK, [ 'stock' => 5 ] );
		$this->intents()->record( $this->account_id, $link_id, 0, Sync_State_Store::KIND_PRICE, [ 'price' => '1000.00' ] );

		return $id;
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
