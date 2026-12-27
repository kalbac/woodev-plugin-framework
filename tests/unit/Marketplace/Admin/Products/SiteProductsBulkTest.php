<?php
/**
 * The fourteen bulk actions of the «Товары сайта» table: the preview writes nothing, the apply replans and counts what really landed.
 *
 * @package Woodev\Tests\Unit\Marketplace\Admin\Products
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Products;

use Brain\Monkey\Functions;
use Woodev\Framework\Admin\Records\Action_Response;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Bulk;
use Woodev\Framework\Marketplace\Catalog\Validation_Report;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Flows\Link_Detacher;
use Woodev\Framework\Marketplace\Jobs\Link_Scheduler;
use Woodev\Framework\Marketplace\Ledger\Async_Task;
use Woodev\Framework\Marketplace\Settings\Catalog_Value_Fields;
use Woodev\Framework\Marketplace\Stock\Sync_State_Store;
use Woodev\Framework\Marketplace\Sync\Price_Intents;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Catalog_Value_Adapter;

require_once dirname( __DIR__ ) . '/Mappings/wp-term-stub.php';

/**
 * @covers \Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Bulk
 */
final class SiteProductsBulkTest extends Products_Test_Case {
	/**
	 * @param string          $action    Action id.
	 * @param int[]           $offers    Offers.
	 * @param int|null        $warehouse Warehouse.
	 * @return array<string,mixed>
	 */
	private function preview( string $action, array $offers, ?int $warehouse = null ): array {
		return $this->bulk()->preview( $this->account_now(), $action, $offers, array_combine( $offers, $offers ) ?: [], $warehouse );
	}

	/**
	 * @param string          $action    Action id.
	 * @param int[]           $offers    Offers.
	 * @param int|null        $warehouse Warehouse.
	 * @return array<string,mixed>
	 */
	private function apply( string $action, array $offers, ?int $warehouse = null ): array {
		return $this->bulk()->apply( $this->account_now(), $action, $offers, array_combine( $offers, $offers ) ?: [], $warehouse );
	}

	/**
	 * The engine rebuilds an answer from a whitelist and throws away what it does not know; running the answer through it proves
	 * the counts add up and the groups have the shape the browser reads.
	 *
	 * @param array<string,mixed> $result Provider answer of a preview.
	 * @return array<string,mixed>
	 */
	private function through_engine_preview( array $result ): array {
		$action = [
			'id'             => 'x',
			'scope'          => 'selection',
			'scope_sentence' => '',
			'fields'         => [],
			'confirm_label'  => '',
		];

		$body = Action_Response::preview( $action, $result );
		$this->assertIsArray( $body, 'The engine accepts the preview.' );

		return $body;
	}

	public function test_there_are_fourteen_distinct_actions(): void {
		$ids = Site_Products_Bulk::ids();

		$this->assertCount( 14, $ids );
		$this->assertCount( 14, array_unique( $ids ) );
	}

	public function test_a_sync_switch_changes_the_link_and_a_repeat_is_skipped_with_its_reason(): void {
		$product = $this->add_product();
		$link    = $this->add_link( $product, Link_Record::STATE_CREATED );
		$id      = (int) $product->get_id();

		$plan = $this->preview( Site_Products_Bulk::SYNC_STOCK_OFF, [ $id ] );
		$this->through_engine_preview( $plan );

		$this->assertSame( 1, $plan['eligible'] );
		$this->assertTrue( $this->link_of( $id )->sync_stock(), 'A preview writes nothing.' );

		$done = $this->apply( Site_Products_Bulk::SYNC_STOCK_OFF, [ $id ] );

		$this->assertSame( 1, $done['accepted'] );
		$this->assertFalse( $this->link_of( $id )->sync_stock() );
		$this->assertFalse( $done['queued'] );

		$again = $this->apply( Site_Products_Bulk::SYNC_STOCK_OFF, [ $id ] );

		$this->assertSame( 0, $again['accepted'] );
		$this->assertSame( 1, $again['skipped'] );
		$this->assertSame( 'уже настроено так', $again['groups'][0]['reason'] );
		$this->assertSame( 'skipped', $again['groups'][0]['kind'] );
		$this->assertSame( [ 'Товар ' . $id ], $again['groups'][0]['examples'] );
		$this->assertNotNull( $link->link_id() );
	}

	public function test_a_product_that_was_never_sent_is_left_out_of_a_link_action_with_the_export_hint(): void {
		$product = $this->add_product();

		$plan = $this->preview( Site_Products_Bulk::SYNC_PRICE_ON, [ (int) $product->get_id() ] );

		$this->assertSame( 0, $plan['eligible'] );
		$this->assertSame( 1, $plan['skipped'] );
		$this->assertStringContainsString( 'сначала экспортируйте', $plan['groups'][0]['reason'] );
	}

	public function test_choosing_a_warehouse_stores_it_and_zero_means_the_account_default(): void {
		$id = $this->stock_product( 'W-0', 9000, 5 );

		$this->assertSame( 1, $this->apply( Site_Products_Bulk::SET_WAREHOUSE, [ $id ], 33 )['accepted'] );
		$this->assertSame( 33, $this->link_of( $id )->warehouse_id() );

		$same = $this->apply( Site_Products_Bulk::SET_WAREHOUSE, [ $id ], 33 );
		$this->assertSame( 'этот склад уже выбран', $same['groups'][0]['reason'] );

		$this->assertSame( 1, $this->apply( Site_Products_Bulk::SET_WAREHOUSE, [ $id ], 0 )['accepted'] );
		$this->assertNull( $this->link_of( $id )->warehouse_id() );
	}

	/**
	 * Choosing a warehouse records the stock for it and zero for the left one (#2034); a repeat records what an interrupted run
	 * left unrecorded.
	 *
	 * @return void
	 */
	public function test_choosing_a_warehouse_sends_the_stock_there_and_zero_to_the_left_one(): void {
		$product = $this->stock_product( 'W-1', 9001, 5 );
		$this->apply( Site_Products_Bulk::SEND_STOCK, [ $product ] );
		$this->flush();

		$this->apply( Site_Products_Bulk::SET_WAREHOUSE, [ $product ], 33 );

		$this->assertSame( 0, $this->stock_row( $product )['pending_payload']['stock'], 'the left warehouse' );
		$this->assertSame( [ 'stock' => 5 ], $this->stock_row( $product, 33 )['pending_payload'] );

		$this->db->query( 'DELETE FROM ' . Sqlite_Tables::table( 'sync_state' ) . ' WHERE warehouse_id = 33' );
		$this->apply( Site_Products_Bulk::SET_WAREHOUSE, [ $product ], 33 );

		$this->assertSame( [ 'stock' => 5 ], $this->stock_row( $product, 33 )['pending_payload'], 'recorded by the retry' );
	}

	/**
	 * The zero of a left warehouse is not a process of the product until it fails: one that waits for a switched-off warehouse
	 * would otherwise stand in the table for good (#2042).
	 *
	 * @return void
	 */
	public function test_a_waiting_zero_of_a_left_warehouse_is_no_process(): void {
		$product = $this->stock_product( 'W-2', 9002, 5 );
		$link_id = (int) $this->link_of( $product )->link_id();
		$offers  = [ $product => [ 'link_id' => $link_id, 'card_state' => Link_Record::STATE_CREATED ] ];
		$this->intents()->record_vacate( $this->account_id, $link_id, 33 );

		$this->assertSame( [], $this->activity()->for_offers( $this->account_id, $offers )[ $product ]['processes'] );

		$this->db->query( 'UPDATE ' . Sqlite_Tables::table( 'sync_state' ) . " SET last_error = 'refused' WHERE warehouse_id = 33" );

		$this->assertSame( 'failed', $this->activity()->for_offers( $this->account_id, $offers )[ $product ]['processes'][0]['state'] );
	}

	public function test_reset_returns_a_card_to_not_linked_and_skips_one_that_already_is(): void {
		$sent = $this->add_product();
		$this->add_link( $sent, Link_Record::STATE_SUBMITTED );
		$clean = $this->add_product();
		$this->add_link( $clean, Link_Record::STATE_UNLINKED );

		$result = $this->apply( Site_Products_Bulk::RESET, [ (int) $sent->get_id(), (int) $clean->get_id() ] );

		$this->assertSame( 1, $result['accepted'] );
		$this->assertSame( 1, $result['skipped'] );
		$this->assertSame( Link_Record::STATE_UNLINKED, $this->link_of( (int) $sent->get_id() )->card_state() );
		$this->assertStringContainsString( 'и так «Не связан»', $result['groups'][0]['reason'] );
	}

	public function test_reset_keeps_a_created_card_linked(): void {
		$waiting = $this->add_product();
		$this->add_link( $waiting, Link_Record::STATE_SUBMITTED, [ 'offer_id' => 'A-1', 'is_created' => 1, 'remote_ids' => [ 'product_id' => 9 ] ] );

		$result = $this->apply( Site_Products_Bulk::RESET, [ (int) $waiting->get_id() ] );

		$link = $this->link_of( (int) $waiting->get_id() );
		$this->assertSame( 1, $result['accepted'] );
		$this->assertSame( Link_Record::STATE_CREATED, $link->card_state() );
		$this->assertSame( (string) $waiting->get_sku(), $link->offer_id() );
		$this->assertSame( 9, $link->remote_id( 'product_id' ) );
	}

	public function test_detach_forgets_a_card_but_not_one_that_is_being_submitted(): void {
		$created = $this->add_product();
		$this->add_link( $created, Link_Record::STATE_CREATED, [ 'offer_id' => 'A-1' ] );
		$submitted = $this->add_product();
		$this->add_link( $submitted, Link_Record::STATE_SUBMITTED );
		$none = $this->add_product();
		$this->add_link( $none, Link_Record::STATE_UNLINKED );
		$ids = [ (int) $created->get_id(), (int) $submitted->get_id(), (int) $none->get_id() ];

		$result = $this->apply( Site_Products_Bulk::DETACH, $ids );

		$this->assertSame( 1, $result['accepted'] );
		$this->assertSame( 2, $result['skipped'] );
		$this->assertSame( Link_Record::STATE_UNLINKED, $this->link_of( $ids[0] )->card_state() );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $this->link_of( $ids[1] )->card_state() );
		$this->assertContains( 'связи нет — снимать нечего', array_column( $result['groups'], 'reason' ) );
	}

	public function test_detach_changes_nothing_while_the_sender_holds_the_account(): void {
		$product = $this->add_product();
		$this->add_link( $product, Link_Record::STATE_CREATED );
		$id = (int) $product->get_id();

		$this->assertNotNull( $this->accounts()->claim( $this->account_id, 60 ) );

		$result = $this->apply( Site_Products_Bulk::DETACH, [ $id ] );

		$this->assertSame( 0, $result['accepted'] );
		$this->assertSame( 1, $result['failed'] );
		$this->assertSame( 'failed', $result['groups'][0]['kind'] );
		$this->assertStringContainsString( 'повторите через минуту', $result['groups'][0]['reason'] );
		$this->assertSame( Link_Record::STATE_CREATED, $this->link_of( $id )->card_state() );
	}

	public function test_a_card_with_an_open_export_task_is_neither_exported_nor_detached(): void {
		$busy = $this->add_product();
		$link = $this->add_link( $busy, Link_Record::STATE_CREATED, [ 'offer_id' => 'A-1' ] );
		$free = $this->add_product();
		$this->add_link( $free, Link_Record::STATE_CREATED, [ 'offer_id' => 'A-2' ] );
		$task = $this->ledger()->open( new Async_Task( $this->account_id, Async_Task::KIND_IMPORT ), [] );
		$this->ledger()->add_items( $task, [ (int) $link->link_id() => 'A-1' ] );
		$this->ledger()->mark_sending( $task, 'hash', [ (int) $link->link_id() ] );
		$ids = [ (int) $busy->get_id(), (int) $free->get_id() ];

		foreach ( [ Site_Products_Bulk::EXPORT, Site_Products_Bulk::DETACH ] as $action ) {
			$plan = $this->preview( $action, $ids );

			$this->assertSame( 1, $plan['eligible'], $action );
			$this->assertSame( 'карточка сейчас отправляется на маркетплейс — дождитесь результата', $plan['groups'][0]['reason'], $action );
		}

		$this->assertSame( 1, $this->apply( Site_Products_Bulk::DETACH, $ids )['accepted'] );
		$this->assertSame( Link_Record::STATE_CREATED, $this->link_of( (int) $busy->get_id() )->card_state(), 'The open task still owns it.' );
		$this->assertSame( Link_Record::STATE_UNLINKED, $this->link_of( (int) $free->get_id() )->card_state() );
		$this->assertSame( 1, $this->preview( Site_Products_Bulk::SYNC_STOCK_OFF, [ (int) $busy->get_id() ] )['eligible'], 'Local switches do not wait for a task.' );
	}

	public function test_a_detach_race_reports_how_many_were_kept_without_naming_the_wrong_cards(): void {
		$first  = $this->add_product();
		$second = $this->add_product();
		$this->add_link( $first, Link_Record::STATE_CREATED );
		$this->add_link( $second, Link_Record::STATE_CREATED );
		$second_link = (int) $this->link_of( (int) $second->get_id() )->link_id();
		$db          = $this->db;

		// Between the plan and the write, the second card goes out to the marketplace.
		$db->before_query_pattern = '/WHERE link_id = ' . $second_link . ' AND account_id/';
		$db->before_query         = function () use ( $second_link ): void {
			$this->links()->set_state( $second_link, Link_Record::STATE_SUBMITTED );
		};

		$result = $this->apply( Site_Products_Bulk::DETACH, [ (int) $first->get_id(), (int) $second->get_id() ] );

		$this->assertSame( 1, $result['accepted'] );
		$this->assertSame( 1, $result['failed'] );
		$this->assertSame( 1, $result['groups'][0]['count'] );
		$this->assertSame( [], $result['groups'][0]['examples'], 'The detacher says how many it kept, not which.' );
	}

	public function test_archive_records_the_intent_for_created_cards_only(): void {
		$created = $this->add_product();
		$this->add_link( $created, Link_Record::STATE_CREATED );
		$queued = $this->add_product();
		$this->add_link( $queued, Link_Record::STATE_QUEUED );

		$result = $this->apply( Site_Products_Bulk::ARCHIVE, [ (int) $created->get_id(), (int) $queued->get_id() ] );

		$this->assertSame( 1, $result['accepted'] );
		$this->assertSame( 1, $result['skipped'] );
		$this->assertTrue( $result['queued'], 'The sender archives later: the answer says queued.' );
		$this->assertSame( 'на маркетплейсе нет созданной карточки этого товара', $result['groups'][0]['reason'] );

		$row = $this->db->get_row( 'SELECT pending_payload FROM ' . Sqlite_Tables::table( 'sync_state' ) . ' WHERE link_id = ' . (int) $this->link_of( (int) $created->get_id() )->link_id() . ' AND kind = \'' . Sync_State_Store::KIND_STOCK . '\'', 'ARRAY_A' );
		$this->assertStringContainsString( '"archive":true', (string) $row['pending_payload'] );
	}

	public function test_sending_stock_marks_the_intent_and_names_what_blocks_the_rest(): void {
		$ready   = $this->stock_product( 'S-1', 9001, 5 );
		$switch  = $this->stock_product( 'S-2', 9002, 5, [ 'sync_stock' => false ] );
		$managed = $this->stock_product( 'S-3', 9003, 5, [ 'manage_stock' => false ] );
		$pending = $this->stock_product( 'S-4', 9004, 5, [ 'state' => Link_Record::STATE_QUEUED ] );

		$result = $this->apply( Site_Products_Bulk::SEND_STOCK, [ $ready, $switch, $managed, $pending ] );
		$reasons = array_column( $result['groups'], 'reason' );

		$this->assertSame( 1, $result['accepted'] );
		$this->assertSame( 3, $result['skipped'] );
		$this->assertContains( 'синхронизация остатков выключена', $reasons );
		$this->assertContains( 'для товара не ведётся учёт остатков', $reasons );
		$this->assertContains( 'карточка ещё не создана на маркетплейсе', $reasons );
		$this->assertNotNull( $this->stock_row( $ready ) );
		$this->assertNull( $this->stock_row( $managed ) );
	}

	public function test_stock_is_not_sent_when_the_account_does_not_push_it(): void {
		$product = $this->stock_product( 'S-1', 9001, 5 );
		$this->set_account( [ 'stock_mode' => 'marketplace' ] );

		$plan = $this->preview( Site_Products_Bulk::SEND_STOCK, [ $product ] );

		$this->assertSame( 0, $plan['eligible'] );
		$this->assertSame( 'в настройках аккаунта остатки не отправляются на маркетплейс', $plan['groups'][0]['reason'] );
	}

	public function test_sending_a_price_needs_a_created_card_a_switch_and_a_price(): void {
		$ok = $this->add_product( [ 'price' => '1500' ] );
		$this->add_link( $ok, Link_Record::STATE_CREATED );
		$off = $this->add_product();
		$this->add_link( $off, Link_Record::STATE_CREATED, [ 'sync_price' => 0 ] );
		$free = $this->add_product( [ 'price' => '' ] );
		$this->add_link( $free, Link_Record::STATE_CREATED );
		$ids = [ (int) $ok->get_id(), (int) $off->get_id(), (int) $free->get_id() ];

		$plan = $this->preview( Site_Products_Bulk::SEND_PRICE, $ids );
		$this->assertSame( 1, $plan['eligible'] );

		$result  = $this->apply( Site_Products_Bulk::SEND_PRICE, $ids );
		$reasons = array_column( $result['groups'], 'reason' );

		$this->assertSame( 1, $result['accepted'] );
		$this->assertContains( 'синхронизация цен выключена', $reasons );
		$this->assertContains( 'у товара нет цены, которую можно отправить', $reasons );
		$this->assertTrue( $result['queued'] );
	}

	public function test_a_card_being_updated_is_not_called_not_created_when_sending_prices_or_stock(): void {
		$updating = $this->add_product( [ 'price' => '1500' ] );
		$this->add_link( $updating, Link_Record::STATE_SUBMITTED, [ 'is_created' => 1 ] );
		$new = $this->add_product( [ 'price' => '1500' ] );
		$this->add_link( $new, Link_Record::STATE_SUBMITTED );

		foreach ( [ Site_Products_Bulk::SEND_PRICE, Site_Products_Bulk::SEND_STOCK ] as $action ) {
			$reasons = array_column( $this->preview( $action, [ (int) $updating->get_id() ] )['groups'], 'reason' );
			$this->assertSame( [ 'карточка сейчас обновляется на маркетплейсе — дождитесь результата' ], $reasons, $action );

			$reasons = array_column( $this->preview( $action, [ (int) $new->get_id() ] )['groups'], 'reason' );
			$this->assertSame( [ 'карточка ещё не создана на маркетплейсе' ], $reasons, $action );
		}
	}

	public function test_prices_are_not_sent_when_the_account_does_not_push_them(): void {
		$product = $this->add_product();
		$this->add_link( $product, Link_Record::STATE_CREATED );
		$this->set_account( [ 'price_direction' => 'from_marketplace' ] );

		$plan = $this->preview( Site_Products_Bulk::SEND_PRICE, [ (int) $product->get_id() ] );

		$this->assertSame( 'в настройках аккаунта цены на маркетплейс не отправляются', $plan['groups'][0]['reason'] );
	}

	public function test_export_queues_what_validates_and_reports_the_rest_by_reason(): void {
		$good = $this->add_product( [ 'sku' => 'G-1' ] );
		$bad  = $this->add_product( [ 'sku' => 'B-1' ] );
		$this->rule->blocked = [ (int) $bad->get_id() ];
		$digital             = $this->add_product( [ 'virtual' => true ] );
		$busy                = $this->add_product();
		$this->add_link( $busy, Link_Record::STATE_SUBMITTED );
		$ids = [ (int) $good->get_id(), (int) $bad->get_id(), (int) $digital->get_id(), (int) $busy->get_id() ];

		$plan = $this->preview( Site_Products_Bulk::EXPORT, $ids );
		$this->through_engine_preview( $plan );

		$this->assertSame( 4, $plan['requested'] );
		$this->assertSame( 1, $plan['eligible'] );
		$this->assertSame( 3, $plan['skipped'] );
		$this->assertSame( [], $this->scheduler->of( 'woodev_fake_seller_export_batch' ), 'A preview queues nothing.' );

		$result = $this->apply( Site_Products_Bulk::EXPORT, $ids );

		$this->assertSame( 1, $result['accepted'] );
		$this->assertTrue( $result['queued'] );
		$this->assertCount( 1, $this->scheduler->of( 'woodev_fake_seller_export_batch' ) );
		$this->assertSame( Link_Record::STATE_QUEUED, $this->link_of( (int) $good->get_id() )->card_state() );

		$reasons = array_column( $plan['groups'], 'reason' );
		$this->assertContains( 'карточка сейчас отправляется на маркетплейс — дождитесь результата', $reasons );
		$this->assertContains( 'этот товар не продаётся на маркетплейсе (например, виртуальный или скачиваемый)', $reasons );
	}

	public function test_bulk_export_counts_a_legacy_invalid_collection_only_as_skipped(): void {
		$this->set_account( [ Catalog_Value_Fields::ACCOUNT_KEY => [ 'channels' => [ '3', '2' ] ] ] );
		$id   = (int) $this->add_product()->get_id();
		$bulk = $this->bulk( new Fake_Catalog_Value_Adapter() );

		$result = $bulk->apply( $this->account_now(), Site_Products_Bulk::EXPORT, [ $id ], [ $id => $id ] );

		$this->assertSame( 1, $result['requested'] );
		$this->assertSame( 1, $result['skipped'] );
		$this->assertSame( 0, $result['failed'] );
		$this->assertSame( 0, $result['accepted'] );
		$this->assertFalse( $result['queued'] );
		$this->assertContains( Fake_Catalog_Value_Adapter::CHANNELS_ERROR, array_column( $result['groups'], 'reason' ) );
		$this->assertNull( $this->links()->find( $this->account_id, $id ) );
		$this->assertSame( [], $this->scheduler->of( 'woodev_fake_seller_export_batch' ) );
	}

	public function test_export_does_not_reach_a_product_the_user_may_not_edit(): void {
		$product          = $this->add_product();
		$this->forbidden = [ (int) $product->get_id() ];

		$result = $this->apply( Site_Products_Bulk::EXPORT, [ (int) $product->get_id() ] );

		$this->assertSame( 0, $result['accepted'] );
		$this->assertSame( 1, $result['skipped'] );
		$this->assertSame( 'у вас нет прав менять этот товар', $result['groups'][0]['reason'] );
		$this->assertNull( $this->links()->find( $this->account_id, (int) $product->get_id() ) );
	}

	public function test_a_variation_is_judged_by_its_parents_edit_right(): void {
		$variation = $this->add_product( [ 'parent_id' => 300 ] );
		$this->add_link( $variation, Link_Record::STATE_CREATED );
		$id = (int) $variation->get_id();
		$this->forbidden = [ 300 ];

		$result = $this->bulk()->apply( $this->account_now(), Site_Products_Bulk::SYNC_STOCK_OFF, [ $id ], [ $id => 300 ] );

		$this->assertSame( 0, $result['accepted'] );
		$this->assertSame( 'у вас нет прав менять этот товар', $result['groups'][0]['reason'] );
		$this->assertTrue( $this->link_of( $id )->sync_stock() );
	}

	public function test_linking_by_article_covers_the_whole_account_and_says_so(): void {
		$plan = $this->preview( Site_Products_Bulk::LINK_BY_ARTICLE, [] );

		$this->assertSame( 7, $plan['requested'] );
		$this->assertSame( 7, $plan['eligible'] );
		$this->assertSame( 0, $plan['skipped'] );
		$this->assertStringContainsString( '7 товаров', $plan['scope_sentence'] );

		$done = $this->apply( Site_Products_Bulk::LINK_BY_ARTICLE, [] );

		$this->assertSame( 7, $done['accepted'] );
		$this->assertTrue( $done['queued'] );
		$this->assertCount( 1, $this->scheduler->of( ( new Link_Scheduler( $this->names() ) )->link_hook() ) );
	}

	public function test_linking_one_category_counts_that_category_names_it_and_queues_it(): void {
		Functions\when( 'get_term' )->alias( [ $this, 'term' ] );

		$plan = $this->bulk()->preview( $this->account_now(), Site_Products_Bulk::LINK_BY_ARTICLE, [], [], null, 7 );

		$this->assertSame( [ 7 ], $this->candidates_asked );
		$this->assertSame( 3, $plan['eligible'] );
		$this->assertStringContainsString( '3 товара', $plan['scope_sentence'] );
		$this->assertStringContainsString( 'Категория «Обувь» и её подкатегории', $plan['scope_sentence'] );
		$this->assertStringContainsString( 'связываются только товары этой категории', $plan['scope_sentence'] );
		$this->assertStringNotContainsString( 'по всему магазину', $plan['scope_sentence'] );

		$done = $this->bulk()->apply( $this->account_now(), Site_Products_Bulk::LINK_BY_ARTICLE, [], [], null, 7 );

		$this->assertSame( 3, $done['accepted'] );
		$queued = $this->scheduler->of( ( new Link_Scheduler( $this->names() ) )->link_hook() );
		$this->assertCount( 1, $queued );
		$this->assertSame( [ $this->account_id, 7, 0 ], $queued[0]['args'], 'The job gets the account, the category and the first page.' );
	}

	public function test_linking_the_whole_shop_queues_category_zero_and_asks_for_no_category(): void {
		$this->preview( Site_Products_Bulk::LINK_BY_ARTICLE, [] );
		$this->apply( Site_Products_Bulk::LINK_BY_ARTICLE, [] );

		$this->assertSame( [ null, null ], $this->candidates_asked );
		$queued = $this->scheduler->of( ( new Link_Scheduler( $this->names() ) )->link_hook() );
		$this->assertSame( [ $this->account_id, 0, 0 ], $queued[0]['args'] );
	}

	/**
	 * A category as `get_term()` returns it: term 7 «Обувь».
	 *
	 * @param int $term_id Term.
	 * @return \WP_Term|null
	 */
	public function term( int $term_id ) {
		if ( 7 !== $term_id ) {
			return null;
		}

		$term          = new \WP_Term();
		$term->term_id = 7;
		$term->name    = 'Обувь';

		return $term;
	}

	public function test_the_linking_preview_follows_what_linking_will_send(): void {
		$plain = $this->preview( Site_Products_Bulk::LINK_BY_ARTICLE, [] )['scope_sentence'];

		$this->assertStringContainsString( 'На маркетплейсе ничего не записывается.', $plain );

		$this->sync_on_link( true );
		$this->set_account( [ 'stock_mode' => 'site', 'price_direction' => 'to_marketplace' ] );
		$sends = $this->preview( Site_Products_Bulk::LINK_BY_ARTICLE, [] )['scope_sentence'];

		$this->assertStringContainsString( 'могут быть отправлены остатки и цены с сайта', $sends );
		$this->assertStringNotContainsString( 'ничего не записывается', $sends );

		$this->sync_on_link( false );
		$this->assertStringContainsString( 'На маркетплейсе ничего не записывается.', $this->preview( Site_Products_Bulk::LINK_BY_ARTICLE, [] )['scope_sentence'] );
	}

	public function test_the_apply_never_trusts_the_preview(): void {
		$product = $this->add_product();
		$this->add_link( $product, Link_Record::STATE_CREATED );
		$id = (int) $product->get_id();

		$this->assertSame( 1, $this->preview( Site_Products_Bulk::DETACH, [ $id ] )['eligible'] );

		$this->links()->set_state( (int) $this->link_of( $id )->link_id(), Link_Record::STATE_SUBMITTED );

		$result = $this->apply( Site_Products_Bulk::DETACH, [ $id ] );

		$this->assertSame( 0, $result['accepted'] );
		$this->assertSame( 1, $result['skipped'] );
	}

	/**
	 * Keeps the unused import honest: the account is the one the harness created.
	 *
	 * @return void
	 */
	public function test_the_harness_account_is_the_one_the_actions_run_for(): void {
		$this->assertInstanceOf( Account::class, $this->account_now() );
	}
}
